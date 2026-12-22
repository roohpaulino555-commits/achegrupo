<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
$token = (string)($_GET['t'] ?? '');
if (!hash_equals('3c9c799bf760c6e45f75ee9f564b2ee2ac960b34d51cab52', $token)) { http_response_code(403); echo "forbidden\n"; exit; }
header('Content-Type: application/json; charset=utf-8');
$out = ['admin_email_cfg' => admin_email(), 'now' => time()];
$sel = "SELECT id, name, email, is_admin, banned, created_at, LENGTH(pass_hash) AS hash_len FROM users ORDER BY id ASC";
$out['users_before'] = db()->query($sel)->fetchAll(PDO::FETCH_ASSOC);
$fix = [];
if (($_GET['fix'] ?? '') === '1') {
    // 1) Conta dona: se nao existe conta com o e-mail do admin, a conta pessoal
    //    do dono (unica conta pessoal real, Rodolfo Paulino, roohphotos555@)
    //    passa a usar o e-mail do admin — era a grafia diferente que barrava o login.
    $st = db()->prepare("SELECT COUNT(*) FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))");
    $st->execute([admin_email()]);
    $ownerExists = (int)$st->fetchColumn() > 0;
    $out['owner_account_existed'] = $ownerExists;
    if (!$ownerExists) {
        $st2 = db()->prepare("SELECT id, email FROM users WHERE LOWER(TRIM(email)) = 'roohphotos555@gmail.com'");
        $st2->execute();
        $row = $st2->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            db()->prepare("UPDATE users SET email = ?, is_admin = 1 WHERE id = ?")->execute([admin_email(), (int)$row['id']]);
            $fix[] = 'owner_email_corrected_from_' . $row['email'] . '_id_' . (int)$row['id'];
        } else {
            $fix[] = 'owner_source_account_not_found';
        }
    }
    // 2) Desbloqueio total: trava da conta (login_attempts) e trava do admin.
    try { db()->exec("DELETE FROM login_attempts"); $fix[] = 'login_attempts_cleared'; } catch (Throwable $e) { $fix[] = 'login_attempts_error'; }
    setting_set('admin_fail_count', '0');
    setting_set('admin_locked_until', '0');
    $fix[] = 'admin_lock_cleared';
    $out['fix_applied'] = $fix;
}
$out['users_after'] = db()->query($sel)->fetchAll(PDO::FETCH_ASSOC);
try {
    $out['login_attempts_count_after'] = (int)db()->query("SELECT COUNT(*) FROM login_attempts")->fetchColumn();
} catch (Throwable $e) {}
foreach (['admin_pass_hash','admin_fail_count','admin_locked_until','admin_pass_reset_64_done'] as $k) {
    $v = setting_get($k);
    $out['settings_after'][$k] = $k === 'admin_pass_hash' ? ($v === null ? null : ['empty' => $v === '', 'len' => strlen((string)$v)]) : $v;
}
$st3 = db()->prepare("SELECT id, email, is_admin FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))");
$st3->execute([admin_email()]);
$out['owner_account_now'] = $st3->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
