<?php
// Cron periodico: tira do destaque o que venceu, processa o dia gratis de
// 24h (pedido nº 5: avisos de "acabando" nas ultimas 6h e de "saiu do ar";
// a saida do ar em si e automatica pela regra de visibilidade em lib.php) e
// revalida os links de convite (pedido nº 2). Link que cai na revalidacao
// notifica o anunciante na hora (pedido nº 3: painel + e-mail).
declare(strict_types=1);
require __DIR__ . '/lib.php';
expire_highlights();
$avisos = process_free_expiry(200);
$n = revalidate_due_links(200);
echo "ok revalidados=$n avisos_gratis=$avisos\n";
