<?php
// Webhook de pagamentos (pedido nº 109: checkout proprio com Pix; pedido
// nº 111: checkout transparente pela Orders API): o provedor avisa aqui,
// o site confirma na API e ativa/renova o destaque na hora, sem nenhuma
// acao manual do dono. E o segundo caminho de confirmacao — o primeiro
// e a consulta de status da propria pagina do Pix (?p=pix-status,
// payment_sync_status() em lib.php).
// Pedido nº 35 (item 7): nada e ativado so pelo aviso — a confirmacao
// reconsulta o pagamento/order na API oficial do MP, exige o status de
// pago, valor >= valor da linha e external_reference batendo com a linha.
declare(strict_types=1);
require __DIR__ . '/lib.php';
security_headers();

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '{}', true) ?: [];
$type = $_GET['type'] ?? ($data['type'] ?? ($data['topic'] ?? ''));
$mpId = $_GET['data.id'] ?? ($data['data']['id'] ?? ($_GET['id'] ?? ''));

// Pedido nº 111: notificacao de ORDER (Orders API). O topico de orders e
// assinado no painel "Suas integracoes" do MP (Webhooks > evento de
// Order) apontando pra esta mesma URL; o corpo/query traz data.id no
// formato ORD... A confirmacao e confirm_order_payment(): GET
// /v1/orders/{id}, so ativa com status processed/accredited.
$isOrder = ($type === 'order' || strpos((string)$type, 'order.') === 0 || strpos((string)$mpId, 'ORD') === 0);
if ($isOrder && $mpId !== '') {
    $ord = mp_api('GET', '/v1/orders/' . urlencode((string)$mpId));
    if ($ord) {
        $ref = (string)($ord['external_reference'] ?? '');
        $rowId = 0;
        if ($ref !== '' && is_numeric($ref)) {
            $rowId = (int)$ref;
        } else {
            $st = db()->prepare("SELECT id FROM payments WHERE mp_order_id = ? LIMIT 1");
            $st->execute([(string)$mpId]);
            $rowId = (int)($st->fetchColumn() ?: 0);
        }
        if ($rowId > 0) confirm_order_payment($rowId, (string)$mpId);
    }
    http_response_code(200);
    echo 'ok';
    return;
}

if (($type === 'payment' || $type === 'payment.updated') && $mpId && is_numeric((string)$mpId)) {
    $pay = mp_api('GET', '/v1/payments/' . urlencode((string)$mpId));
    $ref = $pay['external_reference'] ?? '';
    if ($ref !== '' && is_numeric($ref)) {
        confirm_payment((int)$ref, (string)$mpId);
    }
}
http_response_code(200);
echo 'ok';
