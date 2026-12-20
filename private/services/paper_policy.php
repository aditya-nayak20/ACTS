<?php
declare(strict_types=1);

/* Deliberately non-executable: the foundation has no order adapter. */
function acts_execution_policy(string $mode): array
{
    if ($mode !== 'paper') {
        return ['allowed' => false, 'reason' => 'NON_PAPER_MODE_DISABLED'];
    }
    return ['allowed' => false, 'reason' => 'PAPER_EXECUTION_NOT_IMPLEMENTED'];
}
