<?php

/**
 * Checks the client half of appwrite/appwrite#16246: a native platform's app
 * ID is no longer a trusted web hostname.
 *
 * Appwrite used to add each native platform's app ID (an Android package, an
 * Apple bundle ID, a Windows or Linux app ID) to the hostnames it trusts for
 * credentialed CORS and the origin (CSRF) check. Read as a DNS name, an app ID
 * such as `com.example.app` is a public domain anyone can register, so a page
 * served from there could read and act as a signed-in user. The fix trusts web
 * platforms' hostnames only.
 *
 * What these tests check against `tests/stub-server.php`:
 *
 * - `https://<appId>` gets `403 general_unknown_origin` and no CORS headers,
 *   for every native kind, including an app registered after the project was
 *   set up;
 * - native SDKs keep working: `appwrite-android://<appId>` and the other
 *   native schemes are accepted by scheme alone;
 * - web platforms' hostnames are still trusted, with credentialed CORS;
 * - a request with an API key, which is what the playground sends, is not
 *   origin-checked at all;
 * - an app ID registered as a web hostname on purpose is still trusted, and
 *   `nativeAppIds()` in `global.inc.php` reports it;
 * - a key without the platform scopes gets `401` from `reviewNativeAppIds()`
 *   instead of an empty review.
 *
 * The first point is also run against `STUB_ORIGIN_PRE_16246`, which replays
 * the old hostname list. That run proves the assertions can fail.
 *
 * It cannot prove the server builds the list this way; the unit and e2e tests
 * in appwrite/appwrite do that. It checks the answers a caller sees.
 *
 * Usage: php tests/native-app-ids.php
 */

declare(strict_types=1);

use Appwrite\AppwriteException;
use Appwrite\Client;
use Appwrite\Services\Project;

$root = \dirname(__DIR__);

if (!\is_file($root . '/vendor/autoload.php')) {
    \fwrite(STDERR, "vendor/autoload.php is missing — run `composer install` first\n");
    exit(1);
}

require $root . '/global.inc.php';
require __DIR__ . '/stub.php';

/**
 * Must match `SEEDED_PLATFORMS` in the stub: one app of each native kind, by
 * the app ID its platform carries.
 */
const NATIVE_APP_IDS = [
    'android' => 'com.example.app',
    'apple' => 'com.example.ios',
    'windows' => 'com.example.windows',
    'linux' => 'com.example.linux',
];

/**
 * Must match the web platform in `SEEDED_PLATFORMS`.
 */
const WEB_HOSTNAME = 'app.example.com';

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

function keyedProject(Stub $stub): Project
{
    return new Project(
        (new Client())
            ->setEndpoint($stub->endpoint)
            ->setProject('playground')
            ->setKey('playground-api-key')
    );
}

/**
 * Make a request the way a browser page would: with an `Origin` and the user's
 * session, not with a key. `GET /v1/account` is the read an attacker's page
 * wants. The origin check covers every method, so a read shows it as well as a
 * write.
 *
 * @return array{status: int, type: string, allowOrigin: ?string, allowCredentials: ?string}
 */
function fromOrigin(Stub $stub, string $origin, bool $withKey = false): array
{
    $headers = [
        'Origin: ' . $origin,
        'X-Appwrite-Project: playground',
        'Cookie: a_session_playground=playground-session-secret',
    ];

    if ($withKey) {
        $headers[] = 'X-Appwrite-Key: playground-api-key';
    }

    $received = [];
    $curl = \curl_init($stub->endpoint . '/account');
    \curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
            $parts = \explode(':', $line, 2);

            if (\count($parts) === 2) {
                $received[\strtolower(\trim($parts[0]))] = \trim($parts[1]);
            }

            return \strlen($line);
        },
    ]);

    $body = (string) \curl_exec($curl);
    $status = (int) \curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    $decoded = \json_decode($body, true);

    return [
        'status' => $status,
        'type' => \is_array($decoded) ? (string) ($decoded['type'] ?? '') : '',
        'allowOrigin' => $received['access-control-allow-origin'] ?? null,
        'allowCredentials' => $received['access-control-allow-credentials'] ?? null,
    ];
}

/**
 * Refused the way appwrite/appwrite#16246 refuses it: `403` and no CORS header
 * that would let the page read the answer.
 *
 * @param array{status: int, type: string, allowOrigin: ?string, allowCredentials: ?string} $answer
 */
function refused(array $answer): bool
{
    return $answer['status'] === 403
        && $answer['type'] === 'general_unknown_origin'
        && $answer['allowOrigin'] === null;
}

$stub = Stub::start();

try {
    echo "A native app ID is not a web origin\n";

    foreach (NATIVE_APP_IDS as $type => $appId) {
        check(
            "https://{$appId} ({$type} app ID) is refused 403 with no CORS headers",
            refused(fromOrigin($stub, "https://{$appId}"))
        );
    }

    check(
        'nor is it over plain http',
        refused(fromOrigin($stub, 'http://' . NATIVE_APP_IDS['android']))
    );
    check(
        'nor from a browser extension with that ID as its host',
        refused(fromOrigin($stub, 'chrome-extension://' . NATIVE_APP_IDS['android']))
    );

    echo "Native SDKs still get in on their own scheme\n";

    check(
        'appwrite-android://<applicationId> is accepted',
        fromOrigin($stub, 'appwrite-android://' . NATIVE_APP_IDS['android'])['status'] === 200
    );
    check(
        'appwrite-ios://<bundleIdentifier> is accepted',
        fromOrigin($stub, 'appwrite-ios://' . NATIVE_APP_IDS['apple'])['status'] === 200
    );
    check(
        'appwrite-windows:// and appwrite-linux:// are accepted',
        fromOrigin($stub, 'appwrite-windows://' . NATIVE_APP_IDS['windows'])['status'] === 200
            && fromOrigin($stub, 'appwrite-linux://' . NATIVE_APP_IDS['linux'])['status'] === 200
    );

    echo "Web platforms are still trusted\n";

    $web = fromOrigin($stub, 'https://' . WEB_HOSTNAME);
    check('https://' . WEB_HOSTNAME . ' is accepted', $web['status'] === 200);
    check(
        'with credentialed CORS for that origin',
        $web['allowOrigin'] === 'https://' . WEB_HOSTNAME && $web['allowCredentials'] === 'true'
    );
    check(
        'an origin no platform names is refused',
        refused(fromOrigin($stub, 'https://attacker.example'))
    );

    echo "A server with an API key is not origin-checked\n";

    check(
        'a keyed request from https://<appId> goes through',
        fromOrigin($stub, 'https://' . NATIVE_APP_IDS['android'], withKey: true)['status'] === 200
    );

    $project = keyedProject($stub);
    $registered = $project->listPlatforms();
    check(
        'the SDK lists all six seeded platforms',
        $registered->total === 6 && \count($registered->platforms) === 6
    );

    echo "Registering a native app adds no web origin\n";

    $added = $project->createAndroidPlatform(
        platformId: 'new-android-app',
        name: 'New Android app',
        applicationId: 'com.example.newapp'
    );
    check('createAndroidPlatform() hydrates PlatformAndroid', $added->applicationId === 'com.example.newapp');
    check(
        'appwrite-android://com.example.newapp is accepted',
        fromOrigin($stub, 'appwrite-android://com.example.newapp')['status'] === 200
    );
    check(
        'https://com.example.newapp is refused',
        refused(fromOrigin($stub, 'https://com.example.newapp'))
    );

    $review = nativeAppIds($project->listPlatforms()->platforms);
    check(
        'nativeAppIds() lists every native app ID',
        \array_column($review['appIds'], 'appId')
            === [...\array_values(NATIVE_APP_IDS), 'com.example.newapp']
    );
    check('and finds none also registered as a web hostname', $review['alsoWebHostnames'] === []);

    $project->deletePlatform('new-android-app');
    check(
        'after deletePlatform(), its scheme is still trusted for the other Android app',
        fromOrigin($stub, 'appwrite-android://' . NATIVE_APP_IDS['android'])['status'] === 200
    );

    if ($failures !== []) {
        \fwrite(STDERR, '--- stub server log ---' . "\n" . $stub->errorLog() . "\n");
    }
} finally {
    $stub->stop();
}

/**
 * An app ID registered as a web hostname on purpose is still trusted. That is
 * the only way the old behaviour comes back, so the review reports it.
 */
$stub = Stub::start(['STUB_APP_ID_AS_WEB_HOST' => '1']);

try {
    echo "An app ID registered as a web hostname is trusted, and reported\n";

    $answer = fromOrigin($stub, 'https://' . NATIVE_APP_IDS['android']);
    check('https://<appId> is accepted, as for any web hostname', $answer['status'] === 200);

    $review = nativeAppIds(keyedProject($stub)->listPlatforms()->platforms);
    check(
        'nativeAppIds() reports it',
        $review['alsoWebHostnames'] === [NATIVE_APP_IDS['android']]
    );
} finally {
    $stub->stop();
}

/**
 * A key without the platform scopes cannot read the list.
 */
$stub = Stub::start(['STUB_NO_PLATFORM_SCOPE' => '1']);

try {
    echo "A key without platforms.read gets 401\n";

    try {
        keyedProject($stub)->listPlatforms();
        check('listPlatforms() is refused', false);
    } catch (AppwriteException $e) {
        check('listPlatforms() is refused 401', $e->getCode() === 401);
    }
} finally {
    $stub->stop();
}

/**
 * The same requests before the fix. The app IDs were in the hostname list, so
 * the origin check passed and CORS echoed the origin with credentials.
 */
$stub = Stub::start(['STUB_ORIGIN_PRE_16246' => '1']);

try {
    echo "Before the fix, https://<appId> could read the account\n";

    foreach (NATIVE_APP_IDS as $type => $appId) {
        $answer = fromOrigin($stub, "https://{$appId}");
        check(
            "https://{$appId} ({$type} app ID) was accepted with credentialed CORS",
            $answer['status'] === 200
                && $answer['allowOrigin'] === "https://{$appId}"
                && $answer['allowCredentials'] === 'true'
        );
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

echo "OK — native app IDs are not trusted as web origins, as appwrite/appwrite#16246 intends\n";
