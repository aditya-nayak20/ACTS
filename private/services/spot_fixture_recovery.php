<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/coindcx_spot_fixture.php';
require_once __DIR__.'/live_order_journal.php';

function acts_spot_fixture_recover($db,int $owner,string $client,string $operation,int $http,string $raw): array
{
    if (!acts_live_journal_fixture_allowed($db)) { throw new RuntimeException('Spot fixture only.'); }
    $intent=LiveOrderIntent($db,$owner,$client);
    if ($intent===null) { throw new RuntimeException('Intent unavailable.'); }
    $observation=acts_spot_fixture_observation($operation,$intent,$http,$raw);
    // Any failed/ambiguous response is unknown, not a rejection, and never enables retry.
    return acts_live_journal_observe($db,$owner,$client,$observation);
}
