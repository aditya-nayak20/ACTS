<?php
declare(strict_types=1);
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/local_session.php';
require __DIR__.'/../private/services/system_audit.php';
acts_local_session();
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
try {
    $db=acts_app_db(); $rows=acts_system_audit_history($db,$_SESSION); mysqli_close($db);
    if ($rows===null) { http_response_code(403); exit('Access denied.'); }
} catch (Throwable $e) { http_response_code(503); exit('Audit unavailable.'); }
function acts_audit_html(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ACTS Paper Control Audit</title><link rel="stylesheet" href="status.css"></head><body><main>
<p class="badge">LOCAL DEMO · PAPER ONLY</p><h1>Paper control audit history</h1>
<p>Latest 50 recorded changes; actor IDs and UTC times only. History is append-only through ACTS; a database administrator is still able to alter database records. Historical changes from before this migration are not included.</p>
<?php if (!$rows): ?><p>No events recorded yet.</p><?php else: ?><ul>
<?php foreach ($rows as $row): ?><li><?=acts_audit_html($row['created'])?> UTC · Actor <?=acts_audit_html($row['actor'])?> · <?=acts_audit_html($row['event_type'])?></li><?php endforeach; ?>
</ul><?php endif; ?>
<p>Emergency stop can still pause paper entries when audit storage fails; such a pause may be absent from this history.</p>
<p><a href="risk.php">Back to paper controls</a></p></main></body></html>
