<?php
// Pedido nº 170: passada UNICA de otimizacao nas imagens pesadas que ja
// estao no site (uploads/): re-encoda pra WebP leve no tamanho maximo
// real de cada tipo e atualiza as referencias no banco. Idempotente —
// imagem ja otimizada nao entra de novo. Rode uma vez apos o deploy:
// php optimize-images.php (CLI) ou abra no navegador com a chave
// cron_key. O cron tambem avanca a mesma passada em lotes de 20.
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard(); // script interno nao fica aberto na web
$total = ['checados' => 0, 'otimizados' => 0, 'economia_kb' => 0];
do {
    $r = optimize_existing_images(50);
    $total['checados'] += $r['checados'];
    $total['otimizados'] += $r['otimizados'];
    $total['economia_kb'] += $r['economia_kb'];
} while ($r['checados'] > 0);
echo "ok otimizacao checados={$total['checados']} otimizados={$total['otimizados']} economia_kb={$total['economia_kb']}\n";
