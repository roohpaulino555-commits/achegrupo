<?php
// Pedido nº 249: VIGIA DE NOVOS INSCRITOS — endpoint da fila externa.
// A Central de Sites consome esta fila pra entregar o aviso do novo
// inscrito na conversa principal e no WhatsApp do dono. Protegido pela
// MESMA trava dos scripts internos (pedido nº 35): so CLI ou web com a
// cron_key do config.php (header X-Cron-Key ou ?key=). Sem a chave, 403
// e nada vaza (nenhum dado de inscrito sai sem autenticacao).
// Acoes:
//   GET  ?action=pending  -> roda a varredura (autocorrecao) e devolve
//                            os avisos pendentes de entrega externa.
//   POST ?action=ack      -> corpo JSON {"ids":[1,2]} ou ids=1,2 —
//                            confirma a entrega; so ai a pendencia baixa.
//   GET  ?action=scan     -> so roda a varredura e devolve o resumo.
// Enquanto nao houver ack, o aviso CONTINUA na fila: nenhum inscrito
// fica sem aviso, e cada inscrito aparece UMA vez (user_id UNIQUE).
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard();

$action = (string)($_GET['action'] ?? 'pending');
header('Content-Type: application/json; charset=utf-8');

if ($action === 'ack') {
    $raw = (string)file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true) ?: [];
    $ids = $data['ids'] ?? ($_POST['ids'] ?? ($_GET['ids'] ?? []));
    if (is_string($ids)) $ids = array_filter(array_map('intval', explode(',', $ids)));
    if (!is_array($ids)) $ids = [];
    $n = signup_watch249_ack(array_map('intval', $ids));
    echo json_encode(['ok' => true, 'site' => signup_watch249_site_name(), 'acked' => $n], JSON_UNESCAPED_UNICODE);
    return;
}

$scan = signup_watch249_scan(200); // autocorrecao a cada consumo da fila
if ($action === 'scan') {
    echo json_encode(['ok' => true, 'site' => signup_watch249_site_name(), 'scan' => $scan], JSON_UNESCAPED_UNICODE);
    return;
}

echo json_encode([
    'ok' => true,
    'site' => signup_watch249_site_name(),
    'site_url' => (string)(cfg()['site_url'] ?? ''),
    'generated_at' => date('c'),
    'scan' => $scan,
    'pending' => signup_watch249_pending(100),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
