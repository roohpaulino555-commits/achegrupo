<?php
// Cron diario (opcional): tira do destaque o que venceu.
// O site tambem faz isso sozinho a cada visita (expire_highlights), entao o cron e so reforco.
declare(strict_types=1);
require __DIR__ . '/lib.php';
expire_highlights();
echo "ok\n";
