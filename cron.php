<?php
// Cron periodico: tira do destaque o que venceu e revalida os links de convite
// (pedido nº 2: destaque a cada 6h, demais a cada 24h). Link que cai na
// revalidacao notifica o anunciante na hora (pedido nº 3: painel + e-mail).
// O site tambem revalida, de forma limitada, durante as visitas
// (revalidate_due_links em index.php).
declare(strict_types=1);
require __DIR__ . '/lib.php';
expire_highlights();
$n = revalidate_due_links(200);
echo "ok revalidados=$n\n";
