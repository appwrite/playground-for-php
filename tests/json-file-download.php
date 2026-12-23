<?php

/**
 * Checks the client half of appwrite/appwrite#16888: reading back a stored
 * file whose MIME type is `application/json`.
 *
 * Storage serves every file with the MIME type it was stored with. The
 * server's migration client decoded any `application/json` answer, so copying a
 * project failed on its first JSON file ("File::setData(): Argument #1 ($data)
 * must be of type string, array given"), and a JSON file holding a bare scalar
 * would have been rewritten. The fix reads downloads as raw bytes.
 *
 * The PHP SDK's `Client::call()` makes the same decision on the same header,
 * so `Storage::getFileDownload()` and `getFileView()` — both declared to return
 * `string` — cannot return a JSON file. What these tests pin down against
 * `tests/stub-server.php`:
 *
 * - `downloadFileBytes()` (in `global.inc.php`, used by the playground) returns
 *   every JSON file byte for byte — objects, arrays, numbers, booleans, `null`
 *   and strings, whitespace and `\u` escapes included — from `/download` and
 *   `/view` alike, and a non-JSON file too;
 * - it sends what the SDK sends: the project and the API key;
 * - an error still surfaces as an `AppwriteException` with the server's code
 *   and type, not as the error document's bytes;
 * - the SDK's own download still decodes those files (a `TypeError`, or for a
 *   JSON string a silently different value). That is the reason the helper
 *   exists; when this check fails, the SDK reads bytes and the helper can go.
 *
 * Usage: php tests/json-file-download.php
 */

declare(strict_types=1);

use Appwrite\AppwriteException;
use Appwrite\Client;
use Appwrite\InputFile;
use Appwrite\Services\Storage;

$root = \dirname(__DIR__);

if (!\is_file($root . '/vendor/autoload.php')) {
    \fwrite(STDERR, "vendor/autoload.php is missing — run `composer install` first\n");
    exit(1);
}

require $root . '/global.inc.php';
require __DIR__ . '/stub.php';

const BUCKET_ID = 'playground-bucket';

/**
 * The id the stub gives every upload.
 */
const FILE_ID = 'playground-file';

/**
 * JSON files of every shape the decode turns into something other than their
 * bytes.
 */
const JSON_FILES = [
    'object' => "{\n    \"title\": \"Spider Man\",\n    \"rating\": 4.50,\n    \"tags\": [\"\\u00e9t\\u00e9\"]\n}\n",
    'array' => '[1, 2, 3]',
    'zero' => '0',
    'decimal' => '1.50',
    'boolean' => 'true',
    'null' => 'null',
    'string' => '"été"',
];

$failures = [];

function check(string $what, bool $ok): void
{
    global $failures;

    if ($ok) {
        echo "  ok    {$what}\n";

        return;
    }

    echo "  FAIL  {$what}\n";
    $failures[] = $what;
}

function keyedClient(Stub $stub): Client
{
    return (new Client())
        ->setEndpoint($stub->endpoint)
        ->setProject('playground')
        ->setKey('playground-api-key');
}

function upload(Stub $stub, string $bytes, string $mimeType, string $name): void
{
    (new Storage(keyedClient($stub)))->createFile(
        BUCKET_ID,
        fileId: FILE_ID,
        file: InputFile::withData($bytes, $mimeType, $name),
    );
}

/**
 * What the SDK's own download makes of the stored file: the string it
 * returned, or the error it raised.
 */
function sdkDownload(Stub $stub): string|\Throwable
{
    try {
        return (new Storage(keyedClient($stub)))->getFileDownload(BUCKET_ID, FILE_ID);
    } catch (\Throwable $e) {
        return $e;
    }
}

$stub = Stub::start();

try {
    echo "JSON files read as bytes\n";

    $sdkDecodedEvery = true;

    foreach (JSON_FILES as $shape => $bytes) {
        upload($stub, $bytes, 'application/json', "{$shape}.json");

        $client = keyedClient($stub);
        check(
            "a JSON {$shape} comes back from /download byte for byte",
            downloadFileBytes($client, $stub->endpoint, BUCKET_ID, FILE_ID) === $bytes
        );
        check(
            "a JSON {$shape} comes back from /view byte for byte",
            downloadFileBytes($client, $stub->endpoint, BUCKET_ID, FILE_ID, view: true) === $bytes
        );

        $sdk = sdkDownload($stub);
        $sdkDecodedEvery = $sdkDecodedEvery && $sdk !== $bytes;

        if ($sdk instanceof \Throwable && !$sdk instanceof \TypeError) {
            check("the SDK's download of a JSON {$shape} fails only on the decode (" . $sdk::class . ')', false);
        }
    }

    check(
        "the SDK's getFileDownload() still decodes JSON files, which is why downloadFileBytes() exists"
            . ' (if this fails, the SDK reads bytes and the helper can go)',
        $sdkDecodedEvery
    );

    $string = sdkDownload($stub);
    check(
        "the SDK turns a JSON string file into a different string, with no error to notice",
        \is_string($string) && $string !== JSON_FILES['string'] && $string === 'été'
    );

    echo "Other files\n";

    $text = (string) \file_get_contents($root . '/test.txt');
    upload($stub, $text, 'text/plain', 'test.txt');
    check(
        'a text file comes back byte for byte',
        downloadFileBytes(keyedClient($stub), $stub->endpoint, BUCKET_ID, FILE_ID) === $text
    );
    check("the SDK's own download agrees on a text file", sdkDownload($stub) === $text);

    echo "The request\n";

    $downloads = \array_values(\array_filter(
        $stub->requests(),
        static fn (array $request): bool => $request['method'] === 'GET'
            && \str_starts_with($request['path'], '/v1/storage/buckets/' . BUCKET_ID . '/files/' . FILE_ID . '/')
    ));
    check('every download reached the stub', $downloads !== []);
    check(
        'every download carried the project',
        \array_filter($downloads, static fn (array $r): bool => $r['project'] !== 'playground') === []
    );
    check(
        'every download carried the API key',
        \array_filter($downloads, static fn (array $r): bool => $r['keyed'] !== true) === []
    );

    echo "Errors\n";

    (new Storage(keyedClient($stub)))->deleteFile(BUCKET_ID, FILE_ID);

    try {
        downloadFileBytes(keyedClient($stub), $stub->endpoint, BUCKET_ID, FILE_ID);
        check('a missing file raises an AppwriteException', false);
    } catch (AppwriteException $e) {
        check('a missing file raises an AppwriteException with code 404', $e->getCode() === 404);
        check('it carries the server\'s error type', $e->getType() === 'storage_file_not_found');
        check('it carries the server\'s message', $e->getMessage() === 'The requested file could not be found.');
    }

    if ($failures !== []) {
        \fwrite(STDERR, '--- stub server log ---' . "\n" . $stub->errorLog() . "\n");
    }
} finally {
    $stub->stop();
}

if ($failures !== []) {
    \fwrite(STDERR, "FAILED\n");

    foreach ($failures as $failure) {
        \fwrite(STDERR, "  - {$failure}\n");
    }

    exit(1);
}

echo "OK — a JSON file is read back as its bytes, as appwrite/appwrite#16888 does for migrations\n";
