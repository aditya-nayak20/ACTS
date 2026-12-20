<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/../models/user.php';

function acts_admin_access_overview($db,array $session): ?array
{
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'admin.status.view') ||
            mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user
                WHERE id=? AND id=user AND role='admin' AND status=1",[$session['acts_user_id']]))===null) {
            mysqli_rollback($db); return null;
        }
        $counts=['user'=>['active'=>0,'inactive'=>0],'admin'=>['active'=>0,'inactive'=>0]];
        foreach (Users($db,['role_counts'=>true]) as $row) {
            $counts[$row['role']][(int)$row['status']===1?'active':'inactive']+=(int)$row['total'];
        }
        $matrix=['user'=>array_fill_keys(acts_permission_keys(),false),'admin'=>array_fill_keys(acts_permission_keys(),false)];
        $mappings=RolePermissions($db,['role_overview'=>true]);
        if (count($mappings)>100) { throw new RuntimeException('Role overview requires review.'); }
        foreach ($mappings as $row) {
            if (array_key_exists($row['permission_key'],$matrix[$row['role']]) && (int)$row['status']===1) {
                $matrix[$row['role']][$row['permission_key']]=true;
            }
        }
        mysqli_commit($db);
        return ['counts'=>$counts,'matrix'=>$matrix];
    } catch (Throwable $e) {
        mysqli_rollback($db); throw $e;
    }
}
