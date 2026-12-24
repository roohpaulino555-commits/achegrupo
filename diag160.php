<?php
// TEMPORARIO (pedido nº 160): diagnostico + varredura completa das fotos.
// Roda a sonda neste servidor sobre um link conhecido, executa a
// varredura inteira e mostra os totais em JSON. APAGAR apos o uso.
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
$out = [];
$p = probe_invite('https://chat.whatsapp.com/C10k7zADR1zDI8wzZ7JkNx'); // Cupom Expresso
$out['sonda_cupom_expresso'] = ['verdict' => $p['verdict'], 'name' => $p['name'], 'photo_url' => $p['photo_url'], 'foto_real' => is_real_invite_photo((string)$p['photo_url'])];
$checados = 0; $corrigidos = 0; $semFoto = 0; $after = 0;
do {
    $r = backfill_missing_photos(50, $after);
    $after = $r['ultimo_id'];
    $checados += $r['checados']; $corrigidos += $r['corrigidos']; $semFoto += $r['sem_foto'];
} while ($r['checados'] > 0);
$out['varredura'] = ['checados' => $checados, 'corrigidos' => $corrigidos, 'sem_foto' => $semFoto];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
