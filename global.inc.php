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
 * The field that holds a native platform's app ID, by platform type, as
 * `Project::listPlatforms()` returns it.
 */
const NATIVE_APP_ID_FIELDS = [
    'android' => 'applicationId',
    'apple' => 'bundleIdentifier',
    'windows' => 'packageIdentifierName',
    'linux' => 'packageName',
];

/**
 * The project's native app IDs, and which of them are also registered as web
 * hostnames.
 *
 * Appwrite used to trust every native platform's app ID as a web hostname too:
 * an Android package `com.acme.app` made `https://com.acme.app` an allowed
 * origin for credentialed CORS and the origin (CSRF) check. Read as a DNS name
 * that is a public domain (`.app` is a real TLD) that anyone can register, so a
 * page served from it could read a signed-in user's account.
 * [appwrite/appwrite#16246](https://github.com/appwrite/appwrite/pull/16246)
 * trusts web platforms' hostnames only. Native SDKs are unaffected: they send
 * their app ID on their own scheme (`appwrite-android://com.acme.app`), which is
 * accepted by scheme alone.
 *
 * A web platform registered with an app ID as its hostname still trusts that
 * origin, because someone asked for it. That is the one way to keep the old
 * hole open, so it is returned separately: it is right only if you control that
 * domain.
 *
 * @param array<int, array<string, mixed>> $platforms the `platforms` of `Project::listPlatforms()`
 * @return array{appIds: list<array{platformId: string, type: string, appId: string}>, alsoWebHostnames: list<string>}
 */
function nativeAppIds(array $platforms): array
{
    $appIds = [];
    $webHostnames = [];

    foreach ($platforms as $platform) {
        $type = \strtolower((string) ($platform['type'] ?? ''));

        if ($type === 'web') {
            $webHostnames[] = \strtolower((string) ($platform['hostname'] ?? ''));
            continue;
        }

        $field = NATIVE_APP_ID_FIELDS[$type] ?? null;
        $appId = $field === null ? '' : (string) ($platform[$field] ?? '');

        if ($appId !== '') {
            $appIds[] = [
                'platformId' => (string) ($platform['$id'] ?? ''),
                'type' => $type,
                'appId' => $appId,
            ];
        }
    }

    $alsoWebHostnames = [];

    foreach ($appIds as $native) {
        $appId = \strtolower($native['appId']);

        if (\in_array($appId, $webHostnames, true) && !\in_array($appId, $alsoWebHostnames, true)) {
            $alsoWebHostnames[] = $appId;
        }
    }

    return ['appIds' => $appIds, 'alsoWebHostnames' => $alsoWebHostnames];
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
