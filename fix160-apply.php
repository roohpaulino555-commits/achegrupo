<?php
// TEMPORARIO (pedido 160): grava fotos reais sondadas externamente.
// Protegido por token; so preenche grupo aprovado que esta SEM foto.
// Apagar apos o uso.
declare(strict_types=1);
if (($_GET['t'] ?? '') !== 'd160-9f3k7') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
$raw = file_get_contents('php://input');
$data = json_decode((string)$raw, true);
$items = is_array($data['items'] ?? null) ? $data['items'] : [];
$pdo = db();
$upd = $pdo->prepare("UPDATE groups_whats SET photo_url=? WHERE id=? AND status='approved' AND (photo_url IS NULL OR photo_url='')");
$ok = 0; $ign = 0;
foreach ($items as $it) {
    $id = (int)($it['id'] ?? 0);
    $ph = trim((string)($it['photo'] ?? ''));
    if ($id > 0 && $ph !== '' && preg_match('#^https://#i', $ph) && !str_contains($ph, 'static.whatsapp.net')) {
        $upd->execute([$ph, $id]);
        if ($upd->rowCount() > 0) $ok++; else $ign++;
    } else $ign++;
}
$rest = (int)$pdo->query("SELECT COUNT(*) FROM groups_whats WHERE status='approved' AND (photo_url IS NULL OR photo_url='')")->fetchColumn();
echo json_encode(['gravados' => $ok, 'ignorados' => $ign, 'restam_sem_foto' => $rest]);
