<?php
// Pedido nº 6: popula o AcheGrupo com os 13 grupos garimpados (divulgacao
// gratuita). Rode UMA vez apos o deploy: php seed-garimpados.php (CLI) ou
// abra no navegador. Idempotente e com trava: o marcador
// data/garimpados-seeded.txt impede rodar de novo (apagar o marcador e
// rodar de novo so marca como garimpado quem ja esta cadastrado; nunca
// duplica nem renova o dia gratis de quem ja venceu).
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard(); // pedido nº 35: seed nao fica aberto na web

$marker = __DIR__ . '/data/garimpados-seeded.txt';
if (file_exists($marker)) {
    echo "seed ja executado em " . trim((string)file_get_contents($marker)) . " — nada a fazer.\n";
    exit;
}
$n = seed_garimpados(true);
if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
file_put_contents($marker, date('c') . " inseridos=$n\n");
$total = (int)db()->query("SELECT COUNT(*) FROM groups_whats WHERE source='garimpado'")->fetchColumn();
echo "ok inseridos_agora=$n total_garimpados=$total\n";
