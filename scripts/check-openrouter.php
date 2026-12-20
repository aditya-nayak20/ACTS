<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__ . '/../private/services/openrouter_probe.php';
if ($argc!==2 || $argv[1]!=='--probe') {
    fwrite(STDERR,"Usage: php scripts/check-openrouter.php --probe\nThis sends one synthetic free request only if locally configured.\n");
    exit(64);
}
$result=acts_openrouter_probe();
echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
exit($result['state']==='free_reply_verified' ? 0 : 1);
