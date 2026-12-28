<?php
// Pedido nº 371: popula o AcheGrupo com a SEXTA leva de 50 grupos garimpados
// (divulgacao gratuita, igual as levas 1 a 5; garimpados FIXOS,
// pedido nº 37). Rode UMA vez apos o deploy: php seed-garimpados6.php (CLI)
// ou abra no navegador com a chave. A home tambem dispara o seed uma vez
// (maybe_seed_garimpados6). Idempotente e com trava propria: o marcador
// data/garimpados6-seeded.txt impede rodar de novo; o seed em si tambem
// barra duplicado de link e convite que falhar na revalidacao.
declare(strict_types=1);
require __DIR__ . '/lib.php';
internal_script_guard(); // pedido nº 35: seed nao fica aberto na web

$marker = __DIR__ . '/data/garimpados6-seeded.txt';
if (file_exists($marker)) {
    echo "seed6 ja executado em " . trim((string)file_get_contents($marker)) . " — nada a fazer.\n";
    exit;
}
[$n, $pulados] = seed_garimpados6();
if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
file_put_contents($marker, date('c') . " inseridos=$n pulados=$pulados\n");
$total = (int)db()->query("SELECT COUNT(*) FROM groups_whats WHERE source='garimpado'")->fetchColumn();
echo "ok inseridos_agora=$n pulados=$pulados total_garimpados=$total\n";
