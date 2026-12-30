<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_wallet.php';
function legacy_expect(bool $value,string $why):void { if (!$value) { throw new RuntimeException($why); } }
legacy_expect(acts_fixed_paper_fixture_context('test','acts_test')&&acts_fixed_paper_fixture_context('test','acts_test_stage')&&
    !acts_fixed_paper_fixture_context('test','acts_dev')&&!acts_fixed_paper_fixture_context('local','acts_test')&&
    !acts_fixed_paper_fixture_context('test','acts_test;DROP')&&!acts_fixed_paper_fixture_context('test',false),
    'Fixed synthetic fixture context is not properly isolated.');
putenv('ACTS_ENV=local');putenv('ACTS_DB_NAME=acts_dev');
legacy_expect(!acts_paper_open_wallet(null,[])&&acts_paper_simulate(null,[],1,'buy',1,str_repeat('a',32))['reason']==='FIXED_FIXTURE_DISABLED',
    'Local fixed-price calls did not refuse before accessing DB.');
echo "PASS: fixed synthetic wallet and price cannot enter local runtime.\n";
