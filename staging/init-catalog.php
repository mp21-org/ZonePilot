<?php
declare(strict_types=1);
// Explicit, rerunnable initialization against the fixed, isolated staging stack.
require __DIR__.'/../src/bootstrap.php';

use ZonePilot\ApiError;
use ZonePilot\PowerDns;

function stagingZone(PowerDns $api, string $name): ?array
{
    try {
        return $api->zone($name);
    } catch (ApiError $e) {
        if ($e->status !== 404) {
            throw $e;
        }
        return null;
    }
}

try {
    if (env('PDNS_URL') !== 'http://primary:8081' || env('PDNS_CATALOG') !== 'catalog.staging.test.') {
        throw new RuntimeException('Run only in the staging Compose stack.');
    }
    $name = 'catalog.staging.test.';
    $primary = pdns();
    $catalog = new PowerDns('http://catalog:8081', env('CATALOG_API_KEY'));
    $producer = stagingZone($primary, $name);
    $consumer = stagingZone($catalog, $name);
    // Reject conflicting existing zones before writing anything.
    if ($producer !== null && ($producer['kind'] ?? '') !== 'Producer') {
        throw new RuntimeException('Existing primary catalog is not a Producer.');
    }
    if ($consumer !== null && (($consumer['kind'] ?? '') !== 'Consumer' ||
        ($consumer['masters'] ?? []) !== ['172.30.245.10'])) {
        throw new RuntimeException('Existing secondary catalog is not the expected Consumer.');
    }
    if ($producer === null) {
        $primary->request('POST', '/zones', ['name' => $name, 'kind' => 'Producer', 'nameservers' => ['invalid.']]);
    }
    $primary->metadata($name, 'ALLOW-AXFR-FROM', ['172.30.245.12']);
    $primary->metadata($name, 'ALSO-NOTIFY', ['172.30.245.12']);
    if ($consumer === null) {
        $catalog->request('POST', '/zones', ['name' => $name, 'kind' => 'Consumer', 'masters' => ['172.30.245.10']]);
    }
    $catalog->retrieve($name);
    echo "Staging catalog ready.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
