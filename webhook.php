<?php
// Webhook de pagamentos (pedido nº 109: checkout proprio com Pix): o
// provedor avisa aqui, o site confirma na API e ativa/renova o destaque
// na hora, sem nenhuma acao manual do dono. E o segundo caminho de
// confirmacao — o primeiro e a consulta de status da propria pagina do
// Pix (?p=pix-status, payment_sync_status() em lib.php).
// Pedido nº 35 (item 7): nada e ativado so pelo aviso — confirm_payment()
// reconsulta o pagamento na API oficial do MP, exige status approved,
// valor >= valor da linha e external_reference batendo com a linha.
declare(strict_types=1);
require __DIR__ . '/lib.php';
security_headers();

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '{}', true) ?: [];
$type = $_GET['type'] ?? ($data['type'] ?? '');
$mpId = $_GET['data.id'] ?? ($data['data']['id'] ?? ($_GET['id'] ?? ''));

if (($type === 'payment' || $type === 'payment.updated') && $mpId && is_numeric((string)$mpId)) {
    $pay = mp_api('GET', '/v1/payments/' . urlencode((string)$mpId));
    $ref = $pay['external_reference'] ?? '';
    if ($ref !== '' && is_numeric($ref)) {
        confirm_payment((int)$ref, (string)$mpId);
    }
}
http_response_code(200);
echo 'ok';
