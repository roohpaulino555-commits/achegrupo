<?php
// Pedido nº 160: varredura COMPLETA das fotos — sonda de novo, pelo link
// de convite, TODOS os grupos aprovados que estao sem foto e grava a
// foto real de cada um (a mesma sonda do cadastro, probe_invite).
// Grupo que de verdade nao tem foto no WhatsApp (a pagina do convite so
// expoe o icone generico) fica com a letra e entra na conta sem_foto.
// Rode UMA vez apos o deploy: php fix-fotos.php (CLI) ou abra no
// navegador com a chave cron_key. A home tambem avanca a mesma varredura
// em lotes (maybe_backfill_photos_160) e o cron cobre grupos novos.
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard(); // pedido nº 35: script interno nao fica aberto na web

$checados = 0; $corrigidos = 0; $semFoto = 0; $after = 0;
do {
    $r = backfill_missing_photos(50, $after);
    $after = $r['ultimo_id'];
    $checados += $r['checados']; $corrigidos += $r['corrigidos']; $semFoto += $r['sem_foto'];
} while ($r['checados'] > 0);
echo "ok varredura_fotos checados=$checados corrigidos=$corrigidos sem_foto_no_whatsapp=$semFoto\n";
