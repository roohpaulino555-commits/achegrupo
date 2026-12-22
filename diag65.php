<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';
$token = (string)($_GET['t'] ?? '');
if (!hash_equals('3c9c799bf760c6e45f75ee9f564b2ee2ac960b34d51cab52', $token)) { http_response_code(403); echo "forbidden\n"; exit; }
header('Content-Type: application/json; charset=utf-8');
$out = [];
$out['admin_email_cfg'] = admin_email();
$out['now'] = time();
try {
    $users = db()->query("SELECT id, name, email, is_admin, banned, created_at, LENGTH(pass_hash) AS hash_len FROM users ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $out['users_count'] = count($users);
    $out['users'] = $users;
} catch (Throwable $e) { $out['users_error'] = $e->getMessage(); }
try {
    $rows = db()->query("SELECT throttle_key, fails, locked_until FROM login_attempts ORDER BY locked_until DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out['login_attempts_count'] = count($rows);
    $out['login_attempts'] = array_map(fn($r) => ['key8' => substr((string)$r['throttle_key'],0,8), 'fails' => (int)$r['fails'], 'locked_until' => (int)$r['locked_until'], 'locked_now' => (int)$r['locked_until'] > time()], $rows);
} catch (Throwable $e) { $out['login_attempts_error'] = $e->getMessage(); }
foreach (['admin_pass_hash','admin_fail_count','admin_locked_until','admin_pass_reset_64_done','admin_reset_expires'] as $k) {
    $v = setting_get($k);
    $out['settings'][$k] = $k === 'admin_pass_hash' ? ($v === null ? null : ['empty' => $v === '', 'len' => strlen((string)$v)]) : $v;
}
if (($_GET['fix'] ?? '') === '1') {
    $fix = [];
    try { db()->exec("DELETE FROM login_attempts"); $fix[] = 'login_attempts_cleared'; } catch (Throwable $e) { $fix[] = 'login_attempts_error:' . $e->getMessage(); }
    try { setting_set('admin_fail_count', '0'); setting_set('admin_locked_until', '0'); $fix[] = 'admin_lock_cleared'; } catch (Throwable $e) { $fix[] = 'admin_lock_error:' . $e->getMessage(); }
    // Pedido 65: login da conta passa a achar o dono sem depender de maiusculas/espacos ja gravados:
    // normaliza o e-mail gravado da conta dona (trim + minusculas) pra busca exata do login funcionar.
    try {
        $st = db()->prepare("SELECT id, email FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?))");
        $st->execute([admin_email()]);
        $rowsU = $st->fetchAll(PDO::FETCH_ASSOC);
        $out['owner_accounts_matched_lower'] = $rowsU;
        foreach ($rowsU as $ru) {
            $norm = mb_strtolower(trim((string)$ru['email']));
            if ($norm !== (string)$ru['email']) { db()->prepare("UPDATE users SET email = ? WHERE id = ?")->execute([$norm, (int)$ru['id']]); $fix[] = 'owner_email_normalized_id_' . (int)$ru['id']; }
        }
    } catch (Throwable $e) { $fix[] = 'owner_norm_error:' . $e->getMessage(); }
    $out['fix_applied'] = $fix;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
