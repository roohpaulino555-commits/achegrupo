<?php
// Cron periodico: processa a oferta automatica de extensao (pedido nº 7:
// aviso pro plano pago faltando 2 dias; lembrete final de plano vencido sai
// dentro de expire_highlights), tira do destaque o que venceu, processa o
// expiracao gratis DESLIGADA pelo pedido nº 201 (process_free_expiry e no-op;
// grupos aprovados ficam no ar, vende-se so o destaque) e revalida os links
// de convite (pedido nº 2). Link que cai na revalidacao notifica o
// anunciante na hora (pedido nº 3: painel + e-mail).
// Pedido nº 154 (CENTRAL AUTONOMA): cada etapa roda ISOLADA via
// autonomia_retry() — se uma etapa falhar, ela tenta de novo 1x, o erro
// fica registrado em autonomia_log e as OUTRAS etapas continuam (antes,
// uma excecao no meio do cron matava o resto: destaques nao venciam,
// links nao revalidavam e o backup nao saia — a fila parava em silencio).
// No fim, autonomia_run() destrava pagamentos pending ressincronizando
// na API, revalida fila parada e grava o marcador de saude do ciclo.
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard(); // pedido nº 35: cron nao fica aberto na web (so CLI ou chave cron_key)
[$ok1, $ofertas] = autonomia_retry(fn() => process_expiry_offers(200), 'process_expiry_offers');
autonomia_retry(fn() => expire_highlights(), 'expire_highlights');
[$ok2, $avisos] = autonomia_retry(fn() => process_free_expiry(200), 'process_free_expiry');
[$ok3, $n] = autonomia_retry(fn() => revalidate_due_links(200), 'revalidate_due_links');
[$ok6, $fotos] = autonomia_retry(fn() => backfill_missing_photos(30), 'backfill_missing_photos'); // pedido nº 160: foto real de grupo que entrou sem foto
[$ok4, $cliques] = autonomia_retry(fn() => notify_daily_clicks(), 'notify_daily_clicks'); // pedido nº 29: resumo diario de cliques pro sininho
[$ok5, $backup] = autonomia_retry(fn() => make_daily_backup(), 'make_daily_backup'); // pedido nº 35: backup diario do banco (1x/dia)
[$ok7, $img170] = autonomia_retry(fn() => optimize_existing_images(20), 'optimize_existing_images'); // pedido nº 170: passada de otimizacao nas imagens ja publicadas (idempotente)
[$ok8, $fb172] = autonomia_retry(fn() => fb_promo_sync_172(100), 'fb_promo_sync_172'); // pedido nº 172: mantem a fila de divulgacao no Facebook dos destaques ativos em dia
[$ok9, $ben222] = autonomia_retry(fn() => benefits222_verify_and_restore('cron222'), 'benefits222_verify'); // pedido nº 222: cofre dos assinantes conferido/restaurado a cada cron
[$ok10, $vigia249] = autonomia_retry(fn() => signup_watch249_scan(200), 'vigia249_novos_inscritos'); // pedido nº 249: vigia de novos inscritos — varredura pega quem o gatilho do cadastro nao pegou e reentrega canal que falhou; pendencia externa so baixa com ack da Central
if ($ok9) autonomia_retry(fn() => benefits222_snapshot_all('cron222'), 'benefits222_snapshot');
$auto = autonomia_run(20); // pedido nº 154: diagnostico + autocorrecao + registro interno
echo "ok revalidados=" . (int)($n ?? 0) . " avisos_gratis=" . (int)($avisos ?? 0) . " ofertas_pago=" . (int)($ofertas ?? 0) . " avisos_cliques=" . (int)($cliques ?? 0) . " backup=" . (string)($backup ?? 'falhou') . " autonomia_pagamentos=" . $auto['pagamentos_corrigidos'] . "/" . $auto['pagamentos_checados'] . " facebook_fila=" . (int)($fb172 ?? 0) . " fotos_corrigidas=" . (int)($fotos['corrigidos'] ?? 0) . "/" . (int)($fotos['checados'] ?? 0) . " beneficios222_restaurados=" . (int)(($ben222['restored_highlight'] ?? 0) + ($ben222['restored_balance'] ?? 0)) . " duplicidades223=" . (int)($auto['duplicidades223'] ?? 0) . " vigia249_novos=" . (int)($vigia249['novos'] ?? 0) . " vigia249_pendentes_externos=" . (int)($vigia249['pendentes_externos'] ?? 0) . "\n"; // nº 223: varredura de cobranca duplicada roda dentro de autonomia_run
