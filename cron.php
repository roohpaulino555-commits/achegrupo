<?php
// Cron periodico: processa a oferta automatica de extensao (pedido nº 7:
// aviso pro plano pago faltando 2 dias; lembrete final de plano vencido sai
// dentro de expire_highlights), tira do destaque o que venceu, processa o
// dia gratis de 24h (pedido nº 5: avisos de "acabando" nas ultimas 6h e de
// "saiu do ar", ja no formato da oferta do pedido nº 7) e revalida os links
// de convite (pedido nº 2). Link que cai na revalidacao notifica o
// anunciante na hora (pedido nº 3: painel + e-mail).
declare(strict_types=1);
require __DIR__ . '/lib.php';
$ofertas = process_expiry_offers(200);
expire_highlights();
$avisos = process_free_expiry(200);
$n = revalidate_due_links(200);
$cliques = notify_daily_clicks(); // pedido nº 29: resumo diario de cliques pro sininho
echo "ok revalidados=$n avisos_gratis=$avisos ofertas_pago=$ofertas avisos_cliques=$cliques\n";
