<?php

/**
 * Checks the client half of appwrite/appwrite#17545 (HS-1475550): what
 * switching a domain's nameservers through Appwrite leaves the registry
 * holding, as far as a caller can see it.
 *
 * `Domains::updateNameservers()` hands the registrar a nameserver set — Appwrite's
 * when the caller names none — and `Domains::verifyNameservers()` looks up the
 * live NS records and answers `nameservers: Appwrite` only when they are
 * exactly Appwrite's set. The OpenSRS registrar used to send that update as
 * `op_type=add_remove` with only `add_ns`, which adds to the registry's set,
 * so a domain transferred in kept its previous registrar's nameservers beside
 * Appwrite's and never verified. It now sends `op_type=assign`, which
 * replaces the set.
 *
 * What a caller has to hold up, and what these tests pin down against
 * `tests/stub-server.php`:
 *
 * - a domain switched to Appwrite's nameservers verifies on them, even when
 *   another registrar's nameservers were listed before;
 * - the update's own answer is decided from what was asked for, so it reads
 *   `Appwrite` before and after the fix alike — only verification tells the
 *   two apart, which is why the playground reads both;
 * - naming other nameservers replaces Appwrite's just as completely, and
 *   switching back to Appwrite's verifies again;
 * - a domain registered elsewhere is refused with `400` and nothing changes.
 *
 * The switch is run twice: once against the stub as the fix leaves it, and
 * once against `STUB_NAMESERVERS_PRE_HS1475550`, which replays the
 * `add_remove` update and under which verification keeps failing. That second
 * run is what proves the assertions above are able to fail.
 *
 * It cannot prove what OpenSRS is sent — that is what the registrar unit tests
 * in appwrite/appwrite assert. It proves the answers a caller sees are the ones
 * a replaced set produces, and that the SDK surfaces them.
 *
 * Usage: php tests/domain-nameservers.php
 */

declare(strict_types=1);

use Appwrite\AppwriteException;
use Appwrite\Client;
use Appwrite\Models\Domain;
use Appwrite\Services\Domains;

$root = \dirname(__DIR__);

if (!\is_file($root . '/vendor/autoload.php')) {
    \fwrite(STDERR, "vendor/autoload.php is missing — run `composer install` first\n");
    exit(1);
}

require $root . '/vendor/autoload.php';
require __DIR__ . '/stub.php';

/**
 * Must match `DOMAIN_ID`, `EXTERNAL_DOMAIN_ID` and `APPWRITE_NAMESERVERS` in
 * the stub: a domain registered through Appwrite that still lists its previous
 * registrar's nameservers, one registered elsewhere, and Appwrite's own set.
 */
const DOMAIN_ID = 'playground-domain';
const EXTERNAL_DOMAIN_ID = 'external-domain';
const APPWRITE_NAMESERVERS = ['ns1.appwrite.zone', 'ns2.appwrite.zone'];

/**
 * Nameservers of the caller's own, to switch the domain away from Appwrite's.
 */
const OWN_NAMESERVERS = ['ns1.own-dns.example', 'ns2.own-dns.example'];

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

function keyedDomains(Stub $stub): Domains
{
    return new Domains(
        (new Client())
            ->setEndpoint($stub->endpoint)
            ->setProject('playground')
            ->setKey('playground-api-key')
    );
}

/**
 * Whether a `Domain` answer says it is on Appwrite's nameservers. The server
 * stores `Appwrite`; the model documents `appwrite`.
 */
function onAppwrite(Domain $domain): bool
{
    return \strcasecmp($domain->nameservers, 'appwrite') === 0;
}

/**
 * The code a call was refused with, or 0 when it was not refused.
 */
function refusedWith(callable $call): int
{
    try {
        $call();
    } catch (AppwriteException $e) {
        return $e->getCode();
    }

    return 0;
}

function dumpStubLog(Stub $stub): void
{
    global $failures;

    if ($failures !== []) {
        \fwrite(STDERR, '--- stub server log ---' . "\n" . $stub->errorLog() . "\n");
    }
}

$stub = Stub::start();

try {
    $domains = keyedDomains($stub);

    echo "Switching a transferred domain to Appwrite's nameservers\n";

    check(
        'the domain starts off Appwrite, its previous registrar still listed',
        !onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );

    $requested = $domains->updateNameservers(domainId: DOMAIN_ID);

    check('the update answers that Appwrite was requested', onAppwrite($requested));
    check(
        'and verification finds only Appwrite\'s nameservers live',
        onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );
    check(
        'which is what reading the domain back reports',
        onAppwrite($domains->get(domainId: DOMAIN_ID))
    );

    echo "Naming other nameservers replaces Appwrite's just as completely\n";

    check(
        'the update answers that Appwrite was not requested',
        !onAppwrite($domains->updateNameservers(domainId: DOMAIN_ID, nameservers: OWN_NAMESERVERS))
    );
    check(
        'and verification no longer finds the domain on Appwrite',
        !onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );

    $domains->updateNameservers(domainId: DOMAIN_ID, nameservers: APPWRITE_NAMESERVERS);

    check(
        'switching back by naming Appwrite\'s set verifies again',
        onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );

    echo "A domain registered elsewhere\n";

    check(
        'is refused with 400: there is no registrar of ours to update',
        refusedWith(static fn () => $domains->updateNameservers(domainId: EXTERNAL_DOMAIN_ID)) === 400
    );
    check(
        'and is left as it was',
        !onAppwrite($domains->verifyNameservers(domainId: EXTERNAL_DOMAIN_ID))
    );
    check(
        'an unknown domain is a 404',
        refusedWith(static fn () => $domains->updateNameservers(domainId: 'no-such-domain')) === 404
    );

    dumpStubLog($stub);
} finally {
    $stub->stop();
}

/**
 * And the same switch before the fix: the registrar added Appwrite's
 * nameservers beside the previous registrar's, so the update claimed success
 * and verification never agreed.
 */
$stub = Stub::start(['STUB_NAMESERVERS_PRE_HS1475550' => '1']);

try {
    $domains = keyedDomains($stub);

    echo "Before HS-1475550, the switch added to the set instead of replacing it\n";

    check(
        'the update still answered that Appwrite was requested',
        onAppwrite($domains->updateNameservers(domainId: DOMAIN_ID))
    );
    check(
        'but verification found the previous registrar\'s nameservers still live',
        !onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );

    $domains->updateNameservers(domainId: DOMAIN_ID);

    check(
        'and sending it again did not help',
        !onAppwrite($domains->verifyNameservers(domainId: DOMAIN_ID))
    );

    dumpStubLog($stub);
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

echo "OK — a nameserver switch replaces the registry's set, as appwrite/appwrite#17545 intends\n";
