<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/paper_policy.php';
foreach (['', 'live', 'LIVE', 'sandbox', 'paper'] as $mode) {
    $result = acts_execution_policy($mode);
    $expected = $mode === 'paper' ? 'PAPER_EXECUTION_NOT_IMPLEMENTED' : 'NON_PAPER_MODE_DISABLED';
    if ($result !== ['allowed' => false, 'reason' => $expected]) {
        fwrite(STDERR, "Unexpected mode result\n");
        exit(1);
    }
}
echo "PASS: unimplemented paper execution and all other modes deny orders.\n";
