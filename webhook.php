<?php
// Webhook do Mercado Pago: o MP avisa aqui, o site confirma na API do MP
// e ativa/renova o destaque na hora, sem nenhuma acao manual do dono.
declare(strict_types=1);
require __DIR__ . '/lib.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '{}', true) ?: [];
$type = $_GET['type'] ?? ($data['type'] ?? '');
$mpId = $_GET['data.id'] ?? ($data['data']['id'] ?? ($_GET['id'] ?? ''));

if (($type === 'payment' || $type === 'payment.updated') && $mpId) {
    $pay = mp_api('GET', '/v1/payments/' . urlencode((string)$mpId));
    $ref = $pay['external_reference'] ?? '';
    if ($ref !== '' && is_numeric($ref)) {
        confirm_payment((int)$ref, (string)$mpId);
    }
}
http_response_code(200);
echo 'ok';
