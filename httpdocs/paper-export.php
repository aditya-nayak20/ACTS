<?php
declare(strict_types=1);
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/local_session.php';
require __DIR__ . '/../private/services/paper_report.php';

acts_local_session();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { header('Allow: GET'); http_response_code(405); exit('Read only.'); }
if (!isset($_SESSION['acts_user_id'])) { http_response_code(401); exit('Sign in first.'); }
try {
    $db=acts_app_db();
    $report=acts_paper_report($db,$_SESSION,$_GET);
    mysqli_close($db);
    if ($report===null) { http_response_code(403); exit('Access denied.'); }
    // Prepare the entire small export before setting download headers, so failures are explicit.
    $csv=fopen('php://temp','w+b');
    if ($csv===false) { throw new RuntimeException('CSV buffer unavailable.'); }
    acts_paper_write_csv($csv,$report['lines']);
    rewind($csv);
} catch (InvalidArgumentException $e) {
    http_response_code(400); exit($e->getMessage());
} catch (LengthException $e) {
    http_response_code(422); exit($e->getMessage());
} catch (Throwable $e) {
    http_response_code(503); exit('Paper export unavailable.');
}
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="'.$report['filename'].'"');
fpassthru($csv);
fclose($csv);
