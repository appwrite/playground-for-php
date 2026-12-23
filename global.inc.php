<?php
require_once __DIR__ . '/vendor/autoload.php';

if (!\defined('ENDPOINT')) {
    \define('ENDPOINT', 'https://localhost/v1');
}

if (!\defined('PROJECT_ID')) {
    \define('PROJECT_ID', '<Your Project ID />');
}

if (!\defined('API_KEY')) {
    \define('API_KEY', '<Your Project Secret Api key />');
}

// Helper functions

/**
 * Download a stored file's bytes exactly as they were uploaded.
 *
 * Use this instead of `Storage::getFileDownload()` / `getFileView()` for any
 * file whose type you do not control. Storage serves each file with its own
 * MIME type, and the SDK's `Client::call()` runs `json_decode()` on every
 * response whose `Content-Type` starts with `application/json` — a download
 * included. So a JSON file does not come back as its bytes: an object, array,
 * number, boolean or `null` turns into a PHP value and the method's `string`
 * return type throws a `TypeError`, and a JSON string comes back unquoted and
 * unescaped, i.e. silently altered. That is the bug
 * [appwrite/appwrite#16888](https://github.com/appwrite/appwrite/pull/16888)
 * fixed in the server's own migration client (a project migration failed on
 * every `application/json` file); the SDK has the same decode and no switch to
 * turn it off.
 *
 * The request is the one the SDK would send — same route, and the project, key
 * and SDK headers taken from `$client` — only the answer is read as bytes. Errors
 * are still raised as `AppwriteException`, with the server's code and type.
 *
 * @param string $endpoint the endpoint `$client` was given (the SDK does not
 *                         expose it), e.g. `ENDPOINT`
 * @throws \Appwrite\AppwriteException
 */
function downloadFileBytes(
    \Appwrite\Client $client,
    string $endpoint,
    string $bucketId,
    string $fileId,
    bool $view = false
): string {
    $url = \rtrim($endpoint, '/')
        . '/storage/buckets/' . \rawurlencode($bucketId)
        . '/files/' . \rawurlencode($fileId)
        . ($view ? '/view' : '/download');

    $headers = [];

    // The SDK adds the project to each call rather than to the client's headers.
    $request = [
        'accept' => '*/*',
        'X-Appwrite-Project' => (string) $client->getConfig('project'),
    ] + $client->getHeaders();

    foreach ($request as $name => $value) {
        if (\strtolower($name) === 'content-type') {
            continue;
        }

        $headers[] = $name . ': ' . \implode(',', (array) $value);
    }

    $curl = \curl_init($url);
    \curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    $body = \curl_exec($curl);

    if ($body === false) {
        throw new \Appwrite\AppwriteException(\curl_error($curl), \curl_errno($curl));
    }

    $status = (int) \curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($status >= 400) {
        // An error is a JSON document whatever the file was, so this is the one
        // answer that is decoded.
        $error = \json_decode($body, true);

        if (\is_array($error)) {
            throw new \Appwrite\AppwriteException(
                (string) ($error['message'] ?? 'Download failed'),
                $status,
                (string) ($error['type'] ?? ''),
                $body
            );
        }

        throw new \Appwrite\AppwriteException($body, $status, '', $body);
    }

    return $body;
}

/**
 * Helper method to output debug data for all passed variables,
 * uses `print_r()` for arrays and objects, `var_dump()` otherwise.
 */
function appwriteDebug()
{
    echo "<pre>";

    $args = \func_get_args();
    $length = \count($args);

    if ($length === 0) {
        echo "ERROR: No arguments provided.<hr>";
    } else {
        foreach ($args as $i => $iValue) {
            $arg = $iValue;

            echo "<h2>Argument {$i} (" . \gettype($arg) . ")</h2>";

            if (\is_array($arg) || \is_object($arg)) {
                \print_r($arg);
            } else {
                \var_dump($arg);
            }

            echo "<hr>";
        }
    }

    $backtrace = \debug_backtrace();

    // output call location to help finding these debug outputs again
    echo "appwriteDebug() called in {$backtrace[0]['file']} on line {$backtrace[0]['line']}";
    echo "</pre>";

    exit;
}
