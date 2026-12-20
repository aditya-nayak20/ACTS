<?php
declare(strict_types=1);
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ACTS Status</title><link rel="stylesheet" href="status.css"></head>
<body><main><p class="badge">PAPER ONLY</p><h1>ACTS</h1><p>Phase 1 development foundation</p><dl><dt>Live trading</dt><dd>Disabled</dd><dt>Paper execution</dt><dd>Not implemented</dd></dl><p>This status page does not connect to an exchange or place orders.</p><p><a href="account.php">Open local demo login</a></p></main></body></html>
