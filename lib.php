<?php
declare(strict_types=1);

// Pedido nº 131: HORARIO DO SITE = horario de Brasilia (America/Sao_Paulo,
// UTC-3, o mesmo de Fortaleza). Antes nenhum fuso era definido e o PHP
// usava o fuso do servidor da hospedagem (registro aparecia 2h na frente
// no admin). Este arquivo e carregado por TODOS os pontos de entrada
// (index, cron, webhook, sitemap, seeds), entao definir aqui vale pro
// site inteiro: todo date()/strtotime() passa a gravar e exibir na hora
// local certa. O banco acompanha em db() (SET time_zone no MySQL).
date_default_timezone_set('America/Sao_Paulo');

function cfg(): array {
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/config.php';
        $c = file_exists($f) ? require $f : require __DIR__ . '/config.example.php';
    }
    return $c;
}

// ---------- Pedido nº 35: SEGURANCA contra hackers ----------
// Cabecalhos de seguranca em TODA resposta dinamica + remove a assinatura
// da versao do PHP. HSTS so sobre HTTPS (site forcado pra HTTPS no
// .htaccess e na CDN da Hostinger).
function security_headers(): void {
    if (headers_sent()) return;
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    // Pedido nº 52: liberar a previa ao vivo dentro da Central de Sites.
    // Paginas publicas podem ser exibidas embutidas (iframe) por origens
    // HTTPS — e o caso da Central — entao NAO recebem X-Frame-Options e o
    // CSP usa frame-ancestors 'self' https:. A area administrativa
    // (?p=admin) continua FECHADA pra embutir: X-Frame-Options SAMEORIGIN
    // + frame-ancestors 'self', como no pacote do pedido nº 35.
    $isAdminArea = (($_GET['p'] ?? '') === 'admin');
    if ($isAdminArea) {
        header('X-Frame-Options: SAMEORIGIN');
    }
    // Pedido nº 56: areas dinamicas/autenticadas (admin e painel) NUNCA podem
    // vir de cache do navegador/CDN — era isso que deixava as Analises
    // "paradas", mostrando uma leitura antiga. Sem cache, cada abertura e
    // cada atualizacao automatica leem os contadores atuais do banco.
    // Pedido nº 248: RANKING tambem entra nas areas SEM CACHE — os cliques
    // dele tem que ser SEMPRE os reais do banco na abertura da pagina,
    // nunca uma copia congelada do navegador/CDN.
    if ($isAdminArea || in_array(($_GET['p'] ?? ''), ['painel', 'ranking'], true)) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    $frameAncestors = $isAdminArea ? "'self'" : "'self' https:";
    // Pedido nº 109: checkout PROPRIO com Pix — nenhum formulario posta pra
    // fora do site, entao o form-action volta a ser so 'self'.
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; font-src 'self' data:; frame-ancestors {$frameAncestors}; base-uri 'self'; form-action 'self'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}
// Scripts internos (cron/seed/backup): so CLI, ou web com a chave cron_key
// do config.php (comparacao em tempo constante). Sem chave configurada,
// web fica fechado — o cron da Hostinger roda via CLI.
function internal_script_guard(): void {
    if (PHP_SAPI === 'cli') return;
    $key = trim((string)(cfg()['cron_key'] ?? ''));
    $given = (string)($_GET['key'] ?? ($_SERVER['HTTP_X_CRON_KEY'] ?? ''));
    if ($key !== '' && $given !== '' && hash_equals($key, $given)) return;
    http_response_code(403);
    echo "forbidden\n";
    exit;
}
// Trava de login de USUARIO (o admin ja tinha a dele, pedido nº 34):
// 5 erros seguidos do mesmo e-mail+IP bloqueiam por 15 minutos.
function login_throttle_key(string $email): string {
    return hash('sha256', mb_strtolower(trim($email)) . '|' . (string)($_SERVER['REMOTE_ADDR'] ?? ''));
}
function login_is_locked(string $email): bool {
    try {
        $st = db()->prepare("SELECT locked_until FROM login_attempts WHERE throttle_key = ?");
        $st->execute([login_throttle_key($email)]);
        $v = $st->fetchColumn();
        return $v !== false && (int)$v > time();
    } catch (Throwable $e) { return false; }
}
function login_register_fail(string $email): void {
    try {
        $k = login_throttle_key($email);
        $st = db()->prepare("SELECT fails FROM login_attempts WHERE throttle_key = ?");
        $st->execute([$k]); $cur = $st->fetchColumn();
        $fails = ($cur === false ? 0 : (int)$cur) + 1;
        $locked = $fails >= 5 ? time() + 15 * 60 : 0;
        if ($fails >= 5) $fails = 0;
        $isMy = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $sql = $isMy
            ? "INSERT INTO login_attempts (throttle_key, fails, locked_until) VALUES (?,?,?) ON DUPLICATE KEY UPDATE fails=VALUES(fails), locked_until=VALUES(locked_until)"
            : "INSERT INTO login_attempts (throttle_key, fails, locked_until) VALUES (?,?,?) ON CONFLICT(throttle_key) DO UPDATE SET fails=excluded.fails, locked_until=excluded.locked_until";
        db()->prepare($sql)->execute([$k, $fails, $locked]);
    } catch (Throwable $e) { /* a trava nunca derruba o login */ }
}
function login_clear_fails(string $email): void {
    try { db()->prepare("DELETE FROM login_attempts WHERE throttle_key = ?")->execute([login_throttle_key($email)]); } catch (Throwable $e) {}
}
// Backup diario do banco (pedido nº 35, item 8): chamado pelo cron.php,
// roda no maximo 1x por dia (marcador), guarda em data/backups (pasta
// negada pro navegador no .htaccess) e mantem os ultimos 7 dias.
function make_daily_backup(): string {
    try {
        $dir = __DIR__ . '/data/backups';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        $marker = $dir . '/last-backup.txt';
        if (file_exists($marker) && trim((string)file_get_contents($marker)) === date('Y-m-d')) return 'ja feito hoje';
        $pdo = db();
        $stamp = date('Y-m-d_His');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if ($isSqlite) {
            $src = __DIR__ . '/data/achegrupo.sqlite';
            if (is_file($src)) @copy($src, $dir . '/backup-' . $stamp . '.sqlite');
        }
        $tables = $isSqlite
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN)
            : $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $out = "-- AcheLinks Grupos WhatsApp backup " . date('c') . "\n";
        foreach ($tables as $t) {
            $tq = '"' . str_replace('"', '', (string)$t) . '"';
            $rows = $pdo->query("SELECT * FROM $tq")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $cols = implode(', ', array_map(fn($c) => '"' . str_replace('"', '', (string)$c) . '"', array_keys($r)));
                $vals = implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($r)));
                $out .= "INSERT INTO $tq ($cols) VALUES ($vals);\n";
            }
        }
        $file = $dir . '/backup-' . $stamp . '.sql.gz';
        if (function_exists('gzencode')) file_put_contents($file, gzencode($out, 6)); else file_put_contents($dir . '/backup-' . $stamp . '.sql', $out);
        file_put_contents($marker, date('Y-m-d'));
        $files = glob($dir . '/backup-*') ?: [];
        sort($files);
        while (count($files) > 14) { @unlink(array_shift($files)); }
        return 'ok';
    } catch (Throwable $e) { return 'falhou'; }
}

// ---------- Pedido nº 154: CENTRAL AUTONOMA ----------
// Regra do dono (2026-12-24): a Central resolve SOZINHA tudo que conseguir,
// sem supervisao dele. Na pratica, neste site:
// 1) Diagnostica: pagamentos travados em 'pending', destaques vencidos,
//    links sem revalidar e saude do banco a cada ciclo.
// 2) Corrige e tenta de novo mudando a abordagem: pagamento travado e
//    RESSINCRONIZADO na API oficial (payment_sync_status) — se o webhook
//    falhou, a consulta direta destrava; etapa que falha e repetida 1x e,
//    se falhar de novo, NAO trava as outras etapas (o cron segue).
// 3) Registra internamente tudo em autonomia_log (o que achou, o que fez,
//    o que falhou) e no marcador data/autonomia-last.json.
// 4) SO chama o dono no que SO ele resolve — nunca executa sozinha:
//    captcha/login, gastar dinheiro, trocar dominio, apagar algo e
//    decisao de gosto/negocio. Esses casos sao apenas REGISTRADOS como
//    'escalar_dono' por autonomia_human_only(); nenhuma acao destrutiva,
//    financeira ou de dominio existe nestas funcoes.
function autonomia_log(string $event, string $detail = ''): void {
    try {
        $isMy = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $pk = $isMy ? 'id INTEGER PRIMARY KEY AUTO_INCREMENT' : 'id INTEGER PRIMARY KEY AUTOINCREMENT';
        db()->exec("CREATE TABLE IF NOT EXISTS autonomia_log (
            $pk, event TEXT NOT NULL DEFAULT '',
            detail TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        db()->prepare("INSERT INTO autonomia_log (event, detail, created_at) VALUES (?,?,?)")
            ->execute([$event, mb_substr($detail, 0, 900), date('Y-m-d H:i:s')]);
    } catch (Throwable $e) { /* o registro nunca derruba o site */ }
}
function autonomia_human_only(string $reason): void {
    // Apenas registra a necessidade; quem resolve e o dono, no chat.
    autonomia_log('escalar_dono', $reason);
}
function autonomia_retry(callable $fn, string $label): array {
    // Tenta, e se falhar tenta de novo UMA vez; devolve [ok, resultado, erro].
    // Quem chama segue pras proximas etapas mesmo se esta falhar: uma etapa
    // quebrada nunca mais para a fila inteira (era a causa de pedido travado).
    try { return [true, $fn(), '']; }
    catch (Throwable $e1) {
        autonomia_log('etapa_falhou_tentativa1', $label . ': ' . $e1->getMessage());
        try { return [true, $fn(), '']; }
        catch (Throwable $e2) {
            autonomia_log('etapa_falhou', $label . ': ' . $e2->getMessage());
            return [false, null, $e2->getMessage()];
        }
    }
}
function autonomia_run(int $limit = 20): array {
    $res = ['pagamentos_checados' => 0, 'pagamentos_corrigidos' => 0, 'revalidacao' => 0, 'facebook_fila' => 0];
    // 1) Pagamentos travados: pending ha mais de 15 min e menos de 7 dias.
    //    Webhook que se perdeu nao deixa destaque pago sem ativar: a
    //    ressincronizacao consulta a API e confirma/cancela de verdade.
    try {
        $st = db()->prepare("SELECT id, status FROM payments WHERE status = 'pending' AND created_at <= ? AND created_at >= ? ORDER BY id ASC LIMIT " . (int)$limit);
        $st->execute([date('Y-m-d H:i:s', time() - 900), date('Y-m-d H:i:s', time() - 7 * 86400)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $pay) {
            $res['pagamentos_checados']++;
            [$ok, $newStatus] = autonomia_retry(fn() => payment_sync_status((int)$pay['id']), 'payment_sync_status#' . (int)$pay['id']);
            if ($ok && is_string($newStatus) && $newStatus !== 'pending') {
                $res['pagamentos_corrigidos']++;
                autonomia_log('pagamento_destravado', 'payment ' . (int)$pay['id'] . ' pending -> ' . $newStatus);
            }
        }
    } catch (Throwable $e) { autonomia_log('autonomia_pagamentos_falhou', $e->getMessage()); }
    // 2) Destaques vencidos fora do ar (idempotente, seguro repetir).
    autonomia_retry(fn() => expire_highlights(), 'expire_highlights');
    // 3) Fila de revalidacao de links parada: se ha grupo aprovado sem
    //    checagem ha mais de 24h, roda a revalidacao normal do site.
    try {
        $n = (int)(db()->query("SELECT COUNT(*) FROM groups_whats WHERE status = 'approved' AND (link_checked_at IS NULL OR link_checked_at < '" . date('Y-m-d H:i:s', time() - 86400) . "')")->fetchColumn() ?: 0);
        if ($n > 0) {
            [$ok, $done] = autonomia_retry(fn() => revalidate_due_links(min($limit, 50)), 'revalidate_due_links');
            if ($ok && is_int($done)) $res['revalidacao'] = $done;
        }
    } catch (Throwable $e) { autonomia_log('autonomia_revalidacao_falhou', $e->getMessage()); }
    // 4) Pedido nº 172: fila de divulgacao no Facebook em dia — todo
    //    destaque ativo fora da fila entra, pendente vencido sai.
    try { $res['facebook_fila'] = fb_promo_sync_172(50); } catch (Throwable $e) { autonomia_log('autonomia_fb172_falhou', $e->getMessage()); }
    // 5c) Pedido nº 223: varredura de cobranca duplicada a cada ciclo —
    //     reembolsa o que ficou pendente de devolucao e trata pares
    //     aprovados coexistentes que tenham escapado da confirmacao.
    try {
        $res['duplicidades223'] = duplicate_scan223(50);
        if ($res['duplicidades223'] > 0) autonomia_log('duplicidade223_ciclo', $res['duplicidades223'] . ' duplicidade(s) tratada(s) no ciclo');
    } catch (Throwable $e) { autonomia_log('autonomia_duplicidade223_falhou', $e->getMessage()); $res['duplicidades223'] = 0; }
    // 5b) Pedido nº 222: conferencia do cofre de beneficios pagos a cada
    // ciclo — restaura destaque/saldo afetado por acidente (com
    // compensacao) e protege os beneficios novos que surgiram.
    try {
        $v222 = benefits222_verify_and_restore('autonomia222');
        $res['beneficios222_restaurados'] = (int)($v222['restored_highlight'] ?? 0) + (int)($v222['restored_balance'] ?? 0);
        benefits222_snapshot_all('autonomia222');
    } catch (Throwable $e) { autonomia_log('autonomia_beneficio222_falhou', $e->getMessage()); $res['beneficios222_restaurados'] = 0; }
    // 5) Saude basica: banco responde e marcador do ciclo fica gravado.
    try {
        db()->query("SELECT 1");
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        @file_put_contents($dir . '/autonomia-last.json', json_encode(['at' => date('c'), 'result' => $res]));
    } catch (Throwable $e) { autonomia_log('autonomia_saude_falhou', $e->getMessage()); }
    autonomia_log('ciclo', json_encode($res) ?: '');
    return $res;
}
function autonomia_maybe_trigger(): void {
    // Gatilho leve nas visitas (mesmo padrao de expire_highlights no index):
    // se o cron da hospedagem parar, o site se recupera sozinho. No maximo
    // 1 ciclo a cada 30 min, lote pequeno, trava nao-bloqueante e marcador
    // gravado ANTES de rodar (sem enxurrada). Nunca lanca erro pra pagina.
    try {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $marker = $dir . '/autonomia-trigger.txt';
        if (file_exists($marker) && (time() - (int)@filemtime($marker)) < 1800) return;
        $lock = @fopen($dir . '/autonomia-trigger.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return; }
        @touch($marker);
        try { autonomia_run(5); } catch (Throwable $e) { autonomia_log('trigger_falhou', $e->getMessage()); }
        flock($lock, LOCK_UN); fclose($lock);
    } catch (Throwable $e) { /* autonomia nunca derruba uma pagina */ }
}

// ---------- Pedido nº 249: VIGIA DE NOVOS INSCRITOS (Central de Sites) ----------
// Ordem do dono (2026-12-25 13:19): vigiar os paineis de TODOS os sites da
// Central e, SEMPRE que uma pessoa nova se inscrever/virar cliente em
// qualquer site, avisar o dono com um relatoriozinho: QUAL site, o NOME
// da pessoa e os dados basicos do cadastro. Vale pra todo site atual e
// pros que nascerem: site novo da Central ja nasce com ESTE MESMO modulo
// (tabela signup_watch249 + varredura + fila externa + endpoint
// signup-watch.php protegido pela cron_key) — e o molde da familia.
// Como funciona NESTE site (AcheLinks Grupos WhatsApp):
// 1) DETECCAO REAL: a fonte e a tabela users (o cadastro de verdade).
//    Nada e inventado: so entra no vigia quem criou conta de verdade.
// 2) UM AVISO POR PESSOA, SEM REPETIR: a tabela signup_watch249 e o
//    livro-caixa do vigia (user_id UNIQUE). Quem ja esta no livro nunca
//    gera aviso de novo, mesmo se a varredura rodar mil vezes.
// 3) LINHA DE BASE: na primeira execucao, o vigia marca o maior id de
//    usuario existente como baseline (setting signup_watch249_baseline_
//    uid) — cliente ANTIGO nao gera enxurrada de avisos; so conta quem
//    se inscreve DEPOIS que o vigia ligou.
// 4) AVISO IMEDIATO: o cadastro (criar-conta e entrar-conta>register)
//    chama signup_watch249_on_register() — o aviso sai na hora, sem
//    esperar o cron: (a) notificacao no sininho da conta do dono
//    (tabela notifications, type='new_signup249'); (b) e-mail completo
//    pro admin_email (notify_email, a mesma infraestrutura dos demais
//    avisos do site); (c) a linha fica PENDENTE na fila externa
//    (external_status='pending') ate a Central confirmar a entrega
//    (conversa principal + WhatsApp do dono) pelo endpoint
//    signup-watch.php?action=ack com a cron_key.
// 5) AUTOCORRECAO (autonomia da Central): o cron roda
//    signup_watch249_scan() a cada ciclo via autonomia_retry — quem o
//    gatilho imediato nao pegou (falha, queda, cadastro por outro
//    caminho) a varredura pega; canal que falhou (e-mail/sininho) e
//    tentado de novo nas varreduras seguintes (attempts/last_error
//    registrados); pendencia externa NUNCA some sozinha: so sai da fila
//    com a confirmacao (ack) da Central. Nada fica sem aviso.
// 6) FORA DO VIGIA: a conta do dono (is_admin / admin_email) e as
//    contas-sistema (@achegrupo.store, ex.: garimpados) nao sao
//    "inscrito novo" e nunca geram aviso.
function signup_watch249_site_name(): string { return 'AcheLinks Grupos WhatsApp'; }
function signup_watch249_ensure(int $excludeUid = 0): void {
    static $done249 = false;
    if ($done249) return;
    $pdo = db();
    $ai = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS signup_watch249 (
        id $ai, user_id INTEGER NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '',
        email TEXT NOT NULL DEFAULT '', user_created_at TEXT NOT NULL DEFAULT '',
        groups_count INTEGER NOT NULL DEFAULT 0, report TEXT NOT NULL DEFAULT '',
        admin_notified INTEGER NOT NULL DEFAULT 0, email_sent INTEGER NOT NULL DEFAULT 0,
        external_status TEXT NOT NULL DEFAULT 'pending', external_acked_at TEXT DEFAULT NULL,
        attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT NULL)");
    if (setting_get('signup_watch249_baseline_uid') === null) {
        $st = $pdo->prepare("SELECT COALESCE(MAX(id),0) FROM users WHERE id <> ?");
        $st->execute([$excludeUid]);
        setting_set('signup_watch249_baseline_uid', (string)(int)$st->fetchColumn());
        setting_set('signup_watch249_started_at', date('Y-m-d H:i:s'));
    }
    $done249 = true;
}
function signup_watch249_baseline(): int {
    signup_watch249_ensure();
    return (int)(setting_get('signup_watch249_baseline_uid') ?? 0);
}
function signup_watch249_is_system(array $u): bool {
    if (!empty($u['is_admin'])) return true;
    $email = mb_strtolower(trim((string)($u['email'] ?? '')));
    if ($email === '') return true;
    if ($email === mb_strtolower(admin_email())) return true;
    if (str_ends_with($email, '@achegrupo.store')) return true; // contas-sistema (garimpados etc.)
    return false;
}
function signup_watch249_admin_uid(): int {
    try {
        $st = db()->query("SELECT id FROM users WHERE is_admin = 1 ORDER BY id ASC LIMIT 1");
        $id = $st ? $st->fetchColumn() : false;
        if ($id) return (int)$id;
        $ae = admin_email();
        if ($ae !== '') {
            $st2 = db()->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $st2->execute([$ae]);
            $id2 = $st2->fetchColumn();
            if ($id2) return (int)$id2;
        }
    } catch (Throwable $e) { /* sem conta admin ainda: o e-mail cobre o aviso */ }
    return 0;
}
function signup_watch249_report(array $u, int $groupsCount, string $firstGroup = ''): array {
    $rep = [
        'site' => signup_watch249_site_name(),
        'site_url' => (string)(cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br'),
        'user_id' => (int)$u['id'],
        'name' => (string)($u['name'] ?? ''),
        'email' => (string)($u['email'] ?? ''),
        'created_at' => (string)($u['created_at'] ?? ''),
        'groups_count' => $groupsCount,
        'first_group' => $firstGroup,
    ];
    $when = $rep['created_at'] !== '' ? date('d/m/Y H:i', strtotime($rep['created_at'])) : '';
    $rep['text'] = "Novo inscrito na Central de Sites\n"
        . "Site: {$rep['site']} ({$rep['site_url']})\n"
        . "Nome: {$rep['name']}\n"
        . "E-mail: {$rep['email']}\n"
        . ($when !== '' ? "Cadastro: {$when}\n" : '')
        . "Grupos cadastrados: {$groupsCount}"
        . ($firstGroup !== '' ? " (primeiro: {$firstGroup})" : '')
        . "\nConta nº: {$rep['user_id']}";
    return $rep;
}
// Entrega os canais INTERNOS (sininho do dono + e-mail) de uma linha do
// livro-caixa. Retorna [adminOk, emailOk, erro]. Idempotente por canal:
// canal ja entregue nao e reenviado (flags na propria linha).
function signup_watch249_deliver(int $watchId): array {
    $st = db()->prepare("SELECT * FROM signup_watch249 WHERE id = ?");
    $st->execute([$watchId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [false, false, 'linha inexistente'];
    $adminOk = !empty($row['admin_notified']);
    $emailOk = !empty($row['email_sent']);
    $err = '';
    $rep = json_decode((string)$row['report'], true) ?: [];
    $text = (string)($rep['text'] ?? '');
    if (!$adminOk) {
        try {
            $adminUid = signup_watch249_admin_uid();
            if ($adminUid > 0 && $adminUid !== (int)$row['user_id']) {
                db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?, 0, 'new_signup249', 'vigia249', ?, ?)")
                    ->execute([$adminUid, 'Novo inscrito: ' . (string)$row['name'], $text]);
            }
            $adminOk = true; // sem conta admin no banco, o e-mail abaixo e o canal do dono
        } catch (Throwable $e) { $err = 'sininho: ' . $e->getMessage(); }
    }
    if (!$emailOk) {
        try {
            $ae = admin_email();
            if ($ae !== '' && filter_var($ae, FILTER_VALIDATE_EMAIL)) {
                $emailOk = notify_email($ae, 'Novo inscrito: ' . (string)$row['name'] . ' — ' . signup_watch249_site_name(), $text . "\n");
                if (!$emailOk) $err = trim($err . ' e-mail nao enviado (ver data/mail.log)');
            } else {
                $emailOk = true; // sem admin_email configurado nao ha canal de e-mail a entregar
            }
        } catch (Throwable $e) { $err = trim($err . ' e-mail: ' . $e->getMessage()); }
    }
    db()->prepare("UPDATE signup_watch249 SET admin_notified = ?, email_sent = ?, attempts = attempts + 1, last_error = ?, updated_at = ? WHERE id = ?")
        ->execute([$adminOk ? 1 : 0, $emailOk ? 1 : 0, mb_substr($err, 0, 300), date('Y-m-d H:i:s'), $watchId]);
    return [$adminOk, $emailOk, $err];
}
// Varredura do vigia: cadastra no livro-caixa todo inscrito real posterior
// a baseline que ainda nao esta la (UM aviso por pessoa) e reentrega os
// canais internos que falharam. A pendencia EXTERNA (Central: conversa
// principal + WhatsApp) so baixa com o ack do endpoint — nunca sozinha.
function signup_watch249_scan(int $limit = 200): array {
    signup_watch249_ensure();
    $res = ['novos' => 0, 'entregues' => 0, 'pendentes_externos' => 0, 'falhas' => 0];
    $baseline = signup_watch249_baseline();
    $st = db()->prepare("SELECT * FROM users WHERE id > ? ORDER BY id ASC LIMIT " . (int)$limit);
    $st->execute([$baseline]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        if (signup_watch249_is_system($u)) continue;
        $chk = db()->prepare("SELECT id FROM signup_watch249 WHERE user_id = ? LIMIT 1");
        $chk->execute([(int)$u['id']]);
        if ($chk->fetch()) continue; // ja avisado: nunca repete
        $gq = db()->prepare("SELECT COUNT(*) FROM groups_whats WHERE user_id = ?");
        $gq->execute([(int)$u['id']]);
        $groupsCount = (int)$gq->fetchColumn();
        $firstGroup = '';
        if ($groupsCount > 0) {
            $gf = db()->prepare("SELECT name FROM groups_whats WHERE user_id = ? ORDER BY id ASC LIMIT 1");
            $gf->execute([(int)$u['id']]);
            $firstGroup = (string)($gf->fetchColumn() ?: '');
        }
        $rep = signup_watch249_report($u, $groupsCount, $firstGroup);
        try {
            db()->prepare("INSERT INTO signup_watch249 (user_id, name, email, user_created_at, groups_count, report) VALUES (?,?,?,?,?,?)")
                ->execute([(int)$u['id'], $rep['name'], $rep['email'], $rep['created_at'], $groupsCount, json_encode($rep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '']);
        } catch (Throwable $e) { continue; } // UNIQUE estourou = outra varredura pegou primeiro
        $wid = (int)db()->lastInsertId();
        $res['novos']++;
        [$aOk, $eOk] = signup_watch249_deliver($wid);
        if ($aOk && $eOk) $res['entregues']++; else $res['falhas']++;
    }
    // Autocorrecao: canal interno que falhou em rodada anterior tenta de novo.
    try {
        $retry = db()->query("SELECT id FROM signup_watch249 WHERE (admin_notified = 0 OR email_sent = 0) AND attempts < 20 ORDER BY id ASC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($retry as $wid) { signup_watch249_deliver((int)$wid); }
    } catch (Throwable $e) { autonomia_log('vigia249_retry_falhou', $e->getMessage()); }
    try {
        $res['pendentes_externos'] = (int)db()->query("SELECT COUNT(*) FROM signup_watch249 WHERE external_status = 'pending'")->fetchColumn();
    } catch (Throwable $e) { /* contagem e so informativa */ }
    if ($res['novos'] > 0 || $res['falhas'] > 0) {
        autonomia_log('vigia249_ciclo', json_encode($res) ?: '');
    }
    return $res;
}
// Gatilho imediato do cadastro: chamado pelas telas de criar conta logo
// apos o INSERT em users. NUNCA derruba o cadastro (tudo em try/catch) —
// e se ele falhar, a varredura do cron pega o inscrito do mesmo jeito.
function signup_watch249_on_register(int $userId): void {
    try {
        signup_watch249_ensure($userId); // baseline nunca engole o inscrito que chamou
        signup_watch249_scan(50);
    } catch (Throwable $e) {
        try { autonomia_log('vigia249_gatilho_falhou', 'user ' . $userId . ': ' . $e->getMessage()); } catch (Throwable $e2) {}
    }
}
// Fila externa: o que a Central ainda precisa entregar (conversa principal
// + WhatsApp do dono). Consumida por signup-watch.php (cron_key).
function signup_watch249_pending(int $limit = 100): array {
    signup_watch249_ensure();
    $st = db()->prepare("SELECT * FROM signup_watch249 WHERE external_status = 'pending' ORDER BY id ASC LIMIT " . (int)$limit);
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rep = json_decode((string)$r['report'], true) ?: [];
        $out[] = [
            'watch_id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'site' => (string)($rep['site'] ?? signup_watch249_site_name()),
            'site_url' => (string)($rep['site_url'] ?? ''),
            'name' => (string)$r['name'],
            'email' => (string)$r['email'],
            'created_at' => (string)$r['user_created_at'],
            'groups_count' => (int)$r['groups_count'],
            'report' => (string)($rep['text'] ?? ''),
        ];
    }
    return $out;
}
// Confirmacao da Central: so com o ack a pendencia externa baixa — e a
// garantia de que nenhum inscrito fica sem o aviso externo.
function signup_watch249_ack(array $watchIds): int {
    signup_watch249_ensure();
    $n = 0;
    $st = db()->prepare("UPDATE signup_watch249 SET external_status = 'acked', external_acked_at = ?, updated_at = ? WHERE id = ? AND external_status = 'pending'");
    foreach ($watchIds as $wid) {
        $st->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int)$wid]);
        $n += $st->rowCount();
    }
    return $n;
}
function signup_watch249_recent(int $limit = 100): array {
    signup_watch249_ensure();
    $st = db()->prepare("SELECT * FROM signup_watch249 ORDER BY id DESC LIMIT " . (int)$limit);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- Pedido nº 222: SEGURANCA DOS ASSINANTES ----------
// Regra do dono (2026-12-24): NENHUMA alteracao no site pode cancelar
// assinatura nem tirar beneficio ja pago. Na pratica:
// (1) COFRE SEPARADO: os direitos pagos vivem tambem em tabelas proprias
//     (benefit_highlight_ledger222 / benefit_balance_ledger222), separadas
//     de groups_whats.highlight_until e de users.affiliate_balance_minutes
//     — o que uma edicao/migracao/configuracao mexe no site NAO apaga o
//     cofre, e e o cofre que manda na conferencia.
//     - destaque: highlight_until protegido por grupo (+ foto/nome/status/
//       snapshot JSON do grupo, pra poder ressuscitar a linha apagada);
//     - saldo 'Compartilhe e ganhe': minutos protegidos por usuario.
// (2) ANTES/DEPOIS: benefits222_guard() e save_plans_config() salvam o
//     estado de TODOS os beneficios ativos antes da alteracao e conferem
//     um por um depois (benefits222_verify_and_restore). A Central
//     Autonoma (autonomia_run/cron) repete a conferencia a cada ciclo.
// (3) RESTAURO AUTOMATICO: beneficio encurtado/apagado e restaurado pro
//     valor do cofre SEM o cliente reclamar, com COMPENSACAO do tempo
//     perdido (janela desde a ultima conferencia, teto 24h) somada ao
//     novo vencimento do destaque. Tudo registrado em autonomia_log.
// (4) PLANO/PRECO NOVO SO PRA COMPRA NOVA: plans_config/save_plans_config
//     so escrevem site_settings (plan_*); pagamento ja feito guarda
//     amount + plan_hours no checkout (nº 25/109) e activate vale pela
//     duracao COMPRADA — mudar preco/plano nunca encurta highlight_until
//     de quem ja pagou, e a conferencia pos-salvamento prova isso.
// Uso LEGITIMO que baixa o cofre (e nao e acidente): gastar o saldo em
// affiliate_use_balance (baixa com forceExact apos o uso) e o vencimento
// NATURAL do destaque (ledger vencido nao e restaurado: quem venceu,
// venceu — expire_highlights segue valendo).
function benefits222_ensure_tables(?PDO $pdo = null): void {
    try {
        $p = $pdo ?: db();
        $ai = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $p->exec("CREATE TABLE IF NOT EXISTS benefit_highlight_ledger222 (
            id $ai, group_id INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0,
            highlight_until TEXT DEFAULT NULL, group_status TEXT NOT NULL DEFAULT '',
            group_name TEXT NOT NULL DEFAULT '', group_snapshot TEXT NOT NULL DEFAULT '',
            last_payment_id INTEGER NOT NULL DEFAULT 0,
            protected_at TEXT DEFAULT NULL, last_verified_at TEXT DEFAULT NULL,
            restore_count INTEGER NOT NULL DEFAULT 0, compensated_seconds INTEGER NOT NULL DEFAULT 0)");
        try { $p->exec("CREATE UNIQUE INDEX idx_bhl222_group ON benefit_highlight_ledger222(group_id)"); } catch (Throwable $e) {}
        $p->exec("CREATE TABLE IF NOT EXISTS benefit_balance_ledger222 (
            id $ai, user_id INTEGER NOT NULL DEFAULT 0,
            balance_minutes INTEGER NOT NULL DEFAULT 0,
            protected_at TEXT DEFAULT NULL, last_verified_at TEXT DEFAULT NULL,
            restore_count INTEGER NOT NULL DEFAULT 0)");
        try { $p->exec("CREATE UNIQUE INDEX idx_bbl222_user ON benefit_balance_ledger222(user_id)"); } catch (Throwable $e) {}
    } catch (Throwable $e) { /* cofre tenta de novo na proxima carga */ }
}
function benefits222_snapshot_highlight(int $groupId, string $source = '', bool $forceExact = false): void {
    if ($groupId <= 0) return;
    try {
        benefits222_ensure_tables();
        $st = db()->prepare("SELECT * FROM groups_whats WHERE id=?"); $st->execute([$groupId]);
        $g = $st->fetch(PDO::FETCH_ASSOC); if (!$g) return;
        $until = !empty($g['highlight_until']) ? (string)$g['highlight_until'] : null;
        if ($until === null && !$forceExact) return; // sem destaque, nada a proteger
        $payId = 0;
        try { $ps = db()->prepare("SELECT id FROM payments WHERE group_id=? AND status='approved' ORDER BY id DESC LIMIT 1"); $ps->execute([$groupId]); $payId = (int)($ps->fetchColumn() ?: 0); } catch (Throwable $e) {}
        $snap = json_encode(['name'=>(string)($g['name']??''),'category'=>(string)($g['category']??''),'description'=>(string)($g['description']??''),'invite_url'=>(string)($g['invite_url']??''),'photo_url'=>(string)($g['photo_url']??''),'is_adult'=>(int)($g['is_adult']??0),'status'=>(string)($g['status']??''),'user_id'=>(int)($g['user_id']??0)]) ?: '';
        $now = date('Y-m-d H:i:s');
        $ex = db()->prepare("SELECT * FROM benefit_highlight_ledger222 WHERE group_id=?"); $ex->execute([$groupId]); $row = $ex->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            db()->prepare("INSERT INTO benefit_highlight_ledger222 (group_id,user_id,highlight_until,group_status,group_name,group_snapshot,last_payment_id,protected_at,last_verified_at) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$groupId,(int)($g['user_id']??0),$until,(string)($g['status']??''),(string)($g['name']??''),$snap,$payId,$now,$now]);
        } else {
            // Monotonico por padrao: o cofre nunca anda pra tras sozinho.
            $keep = $forceExact ? $until : ((($row['highlight_until'] ?? null) && (!$until || strtotime((string)$row['highlight_until']) > strtotime((string)$until))) ? (string)$row['highlight_until'] : $until);
            db()->prepare("UPDATE benefit_highlight_ledger222 SET user_id=?, highlight_until=?, group_status=?, group_name=?, group_snapshot=?, last_payment_id=?, last_verified_at=? WHERE group_id=?")
                ->execute([(int)($g['user_id']??0),$keep,(string)($g['status']??''),(string)($g['name']??''),$snap,$payId,$now,$groupId]);
        }
        if ($source !== '') autonomia_log('beneficio222_protegido', 'grupo ' . $groupId . ' ate ' . (string)$until . ' (' . $source . ')');
    } catch (Throwable $e) { /* protecao nunca derruba o fluxo normal */ }
}
function benefits222_snapshot_balance(int $userId, string $source = '', bool $forceExact = false): void {
    if ($userId <= 0) return;
    try {
        benefits222_ensure_tables();
        $bal = affiliate_balance_minutes($userId);
        $now = date('Y-m-d H:i:s');
        $ex = db()->prepare("SELECT * FROM benefit_balance_ledger222 WHERE user_id=?"); $ex->execute([$userId]); $row = $ex->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            db()->prepare("INSERT INTO benefit_balance_ledger222 (user_id,balance_minutes,protected_at,last_verified_at) VALUES (?,?,?,?)")->execute([$userId,$bal,$now,$now]);
        } else {
            $keep = $forceExact ? $bal : max((int)$row['balance_minutes'], $bal);
            db()->prepare("UPDATE benefit_balance_ledger222 SET balance_minutes=?, last_verified_at=? WHERE user_id=?")->execute([$keep,$now,$userId]);
        }
    } catch (Throwable $e) { /* idem */ }
}
function benefits222_snapshot_all(string $source = 'snapshot_all'): int {
    $n = 0;
    try {
        benefits222_ensure_tables();
        $rows = db()->query("SELECT id FROM groups_whats WHERE highlight_until IS NOT NULL AND highlight_until > '" . date('Y-m-d H:i:s') . "'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) { benefits222_snapshot_highlight((int)$r['id'], $source); $n++; }
        $us = db()->query("SELECT id FROM users WHERE COALESCE(affiliate_balance_minutes,0) > 0")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($us as $u) { benefits222_snapshot_balance((int)$u['id'], $source); $n++; }
    } catch (Throwable $e) { autonomia_log('beneficio222_snapshot_falhou', $e->getMessage()); }
    return $n;
}
function benefits222_verify_and_restore(string $source = 'verify'): array {
    $res = ['checked' => 0, 'restored_highlight' => 0, 'restored_balance' => 0, 'compensated_seconds' => 0];
    try {
        benefits222_ensure_tables();
        $now = time(); $nowS = date('Y-m-d H:i:s', $now);
        $led = db()->query("SELECT * FROM benefit_highlight_ledger222 WHERE highlight_until IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($led as $row) {
            $res['checked']++;
            $ledgerUntil = strtotime((string)$row['highlight_until']); if ($ledgerUntil === false) continue;
            if ($ledgerUntil <= $now) { // vencimento NATURAL: nao restaura
                try { db()->prepare("UPDATE benefit_highlight_ledger222 SET last_verified_at=? WHERE id=?")->execute([$nowS,(int)$row['id']]); } catch (Throwable $e) {}
                continue;
            }
            $gid = (int)$row['group_id'];
            $st = db()->prepare("SELECT * FROM groups_whats WHERE id=?"); $st->execute([$gid]); $g = $st->fetch(PDO::FETCH_ASSOC);
            $lastCheck = !empty($row['last_verified_at']) ? (strtotime((string)$row['last_verified_at']) ?: $now) : $now;
            $comp = max(0, min(86400, $now - $lastCheck)); // tempo perdido desde a ultima conferencia, teto 24h
            if (!$g) {
                // Grupo apagado por acidente: ressuscita do snapshot do cofre.
                $snap = json_decode((string)($row['group_snapshot'] ?? ''), true);
                if (is_array($snap) && !empty($snap['invite_url'])) {
                    $restored = date('Y-m-d H:i:s', $ledgerUntil + $comp);
                    try {
                        db()->prepare("INSERT INTO groups_whats (id,user_id,name,category,description,invite_url,photo_url,is_adult,status,highlight_until,expired_at) VALUES (?,?,?,?,?,?,?,?, 'approved',?,NULL)")
                            ->execute([$gid,(int)($snap['user_id']??$row['user_id']),(string)($snap['name']??$row['group_name']),(string)($snap['category']??''),(string)($snap['description']??''),(string)$snap['invite_url'],(string)($snap['photo_url']??''),(int)($snap['is_adult']??0),$restored]);
                        db()->prepare("UPDATE benefit_highlight_ledger222 SET highlight_until=?, restore_count=restore_count+1, compensated_seconds=compensated_seconds+?, last_verified_at=? WHERE id=?")->execute([$restored,$comp,$nowS,(int)$row['id']]);
                        $res['restored_highlight']++; $res['compensated_seconds'] += $comp;
                        autonomia_log('beneficio222_restaurado', 'grupo ' . $gid . ' ressuscitado ate ' . $restored . ' comp=' . $comp . 's (' . $source . ')');
                    } catch (Throwable $e) { autonomia_log('beneficio222_restauro_falhou', 'grupo ' . $gid . ': ' . $e->getMessage()); }
                }
                continue;
            }
            $curUntil = !empty($g['highlight_until']) ? strtotime((string)$g['highlight_until']) : 0;
            if ($curUntil >= $ledgerUntil) {
                if ($curUntil > $ledgerUntil) { try { db()->prepare("UPDATE benefit_highlight_ledger222 SET highlight_until=?, last_verified_at=? WHERE id=?")->execute([date('Y-m-d H:i:s',$curUntil),$nowS,(int)$row['id']]); } catch (Throwable $e) {} }
                else { try { db()->prepare("UPDATE benefit_highlight_ledger222 SET last_verified_at=? WHERE id=?")->execute([$nowS,(int)$row['id']]); } catch (Throwable $e) {} }
                continue;
            }
            // Encurtado/apagado por acidente: restaura + compensa.
            $restored = date('Y-m-d H:i:s', $ledgerUntil + $comp);
            db()->prepare("UPDATE groups_whats SET highlight_until=?, highlight_warned_at=NULL, highlight_expired_notified_at=NULL, expired_at=NULL WHERE id=?")->execute([$restored,$gid]);
            db()->prepare("UPDATE benefit_highlight_ledger222 SET highlight_until=?, restore_count=restore_count+1, compensated_seconds=compensated_seconds+?, last_verified_at=? WHERE id=?")->execute([$restored,$comp,$nowS,(int)$row['id']]);
            $res['restored_highlight']++; $res['compensated_seconds'] += $comp;
            autonomia_log('beneficio222_restaurado', 'grupo ' . $gid . ' destaque restaurado ate ' . $restored . ' comp=' . $comp . 's (' . $source . ')');
            try { fb_promo_enqueue_172($gid); } catch (Throwable $e) {}
        }
        $bals = db()->query("SELECT * FROM benefit_balance_ledger222")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bals as $row) {
            $res['checked']++;
            $uid = (int)$row['user_id']; $want = (int)$row['balance_minutes'];
            $st = db()->prepare("SELECT affiliate_balance_minutes FROM users WHERE id=?"); $st->execute([$uid]); $cur = $st->fetchColumn();
            if ($cur === false) continue; // conta apagada: so registra, nao inventa conta
            $cur = (int)$cur;
            if ($cur < $want) {
                db()->prepare("UPDATE users SET affiliate_balance_minutes=? WHERE id=?")->execute([$want,$uid]);
                db()->prepare("UPDATE benefit_balance_ledger222 SET restore_count=restore_count+1, last_verified_at=? WHERE id=?")->execute([$nowS,(int)$row['id']]);
                $res['restored_balance']++;
                autonomia_log('beneficio222_restaurado', 'usuario ' . $uid . ' saldo restaurado pra ' . $want . ' min (' . $source . ')');
            } else {
                if ($cur > $want) { try { db()->prepare("UPDATE benefit_balance_ledger222 SET balance_minutes=?, last_verified_at=? WHERE id=?")->execute([$cur,$nowS,(int)$row['id']]); } catch (Throwable $e) {} }
                else { try { db()->prepare("UPDATE benefit_balance_ledger222 SET last_verified_at=? WHERE id=?")->execute([$nowS,(int)$row['id']]); } catch (Throwable $e) {} }
            }
        }
    } catch (Throwable $e) { autonomia_log('beneficio222_conferencia_falhou', $e->getMessage()); }
    return $res;
}
function benefits222_guard(callable $fn, string $label) {
    benefits222_snapshot_all('antes:' . $label);
    $r = $fn();
    benefits222_verify_and_restore('depois:' . $label);
    benefits222_snapshot_all('depois:' . $label);
    return $r;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = cfg();
    if (!empty($c['db_name'])) {
        $dsn = "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    } else {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $pdo = new PDO('sqlite:' . $dir . '/achegrupo.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }
    // Pedido nº 131: banco no mesmo fuso da aplicacao (America/Sao_Paulo,
    // UTC-3 fixo desde 2019, sem horario de verao). Sem isto, os campos
    // com DEFAULT CURRENT_TIMESTAMP (created_at de grupos, clientes,
    // pagamentos, denuncias etc.) nasceriam na hora do servidor MySQL.
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        try { $pdo->exec("SET time_zone = '-03:00'"); } catch (Throwable $e) { /* sem permissao: a aplicacao ja esta no fuso certo */ }
    }
    // Pedido nº 35: tabela da trava de login de usuario (login_attempts).
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        throttle_key TEXT PRIMARY KEY, fails INTEGER NOT NULL DEFAULT 0, locked_until INTEGER NOT NULL DEFAULT 0)");
    // Pedido nº 66: tokens de redefinicao de senha da CONTA (uso unico, 1h,
    // guardados so como hash) — o esqueci-senha da conta nem existia.
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_reset_tokens (
        token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, expires INTEGER NOT NULL DEFAULT 0)");
    // Pedido nº 106: tokens do 'manter conectado' do ADMIN (30 dias).
    // No banco vai SO o hash SHA-256 do token; o token cru vai SO no
    // cookie httpOnly do aparelho do dono. Um token por aparelho.
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_remember_tokens (
        token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, expires INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0)");
    // Pedido nº 118: tokens do 'manter conectado' do CLIENTE (30 dias),
    // mesmo desenho do nº 106 do admin, mas em tabela e cookie proprios.
    // No banco vai SO o hash SHA-256 do token; o token cru vai SO no
    // cookie httpOnly do aparelho do cliente. Um token por aparelho.
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_remember_tokens (
        token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, expires INTEGER NOT NULL DEFAULT 0, created_at INTEGER NOT NULL DEFAULT 0)");
    $ai = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id $ai, name TEXT NOT NULL, email TEXT UNIQUE NOT NULL,
        pass_hash TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Pedido nº 125: AFILIADOS 'Compartilhe e ganhe' — tabela de convites.
    $pdo->exec("CREATE TABLE IF NOT EXISTS referrals125 (
        id $ai, referrer_user_id INTEGER NOT NULL DEFAULT 0,
        referred_user_id INTEGER NOT NULL DEFAULT 0, ref_code TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'registered', reward_minutes INTEGER NOT NULL DEFAULT 0,
        bonus_hours INTEGER NOT NULL DEFAULT 0, first_group_id INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, rewarded_at TEXT DEFAULT NULL)");
    try { $pdo->exec("CREATE UNIQUE INDEX idx_ref125_referred ON referrals125(referred_user_id)"); } catch (Throwable $e) {}
    ensure_column($pdo, 'users', 'affiliate_code', "TEXT DEFAULT ''");
    ensure_column($pdo, 'users', 'affiliate_balance_minutes', "INTEGER NOT NULL DEFAULT 0");
    // Pedido nº 245: afiliado novo — saldo em IMPULSOS de 1h (conta do
    // usuario, nao por grupo), migracao do saldo antigo em minutos e
    // antifraude de aparelho (device id + fingerprint do navegador).
    ensure_column($pdo, 'users', 'affiliate_impulses245', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'users', 'affiliate_imp_migrated245', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'users', 'device_id245', "TEXT DEFAULT ''");
    ensure_column($pdo, 'users', 'device_fp245', "TEXT DEFAULT ''");
    ensure_column($pdo, 'referrals125', 'device_fraud245', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'referrals125', 'referred_device245', "TEXT DEFAULT ''");
    // Pedido nº 240: SALDO DE IMPULSOS do cliente (pacote pronto ou montado
    // vira saldo, SEM validade, usavel em qualquer grupo dele).
    ensure_column($pdo, 'users', 'impulse_balance240', "INTEGER NOT NULL DEFAULT 0");
    // Pedido nº 244: SALDO DE IMPULSOS POR GRUPO — cada grupo tem o seu
    // saldo (groups_whats.impulse_balance244), sem validade. Compra feita
    // a partir de um grupo credita NESTE grupo; o saldo geral antigo
    // (users.impulse_balance240) segue guardado e usavel como reserva
    // (nº 222: beneficio pago nunca se perde).
    ensure_column($pdo, 'groups_whats', 'impulse_balance244', "INTEGER NOT NULL DEFAULT 0");
    
    ensure_column($pdo, 'users', 'referred_by', "INTEGER NOT NULL DEFAULT 0");
    // Pedido nº 224: CPF do pagador GUARDADO na conta (so digitos, so no
    // servidor, ligado ao usuario). Nunca exibido por inteiro: a tela do
    // checkout mostra so a versao mascarada (cpf_mask_224()).
    ensure_column($pdo, 'users', 'payer_cpf', "TEXT DEFAULT ''");
    $pdo->exec("CREATE TABLE IF NOT EXISTS groups_whats (
        id $ai, user_id INTEGER NOT NULL, name TEXT NOT NULL,
        category TEXT NOT NULL, description TEXT NOT NULL, invite_url TEXT NOT NULL,
        photo_url TEXT DEFAULT '', is_adult INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending', block_reason TEXT DEFAULT '',
        clicks INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0, highlight_until TEXT DEFAULT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
        id $ai, group_id INTEGER NOT NULL, reason TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
        id $ai, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        plan_days INTEGER NOT NULL, amount REAL NOT NULL, mp_preference_id TEXT DEFAULT '',
        mp_payment_id TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, paid_at TEXT DEFAULT NULL)");
    // Pedido nº 222: cofre dos beneficios pagos (tabelas separadas acima).
    benefits222_ensure_tables($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS analytics (
        day TEXT NOT NULL, kind TEXT NOT NULL, total INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (day, kind))");
    // Migracao pedido nº 25: configuracoes do site salvas no banco (planos
    // configuraveis pelo dono no admin). Chave/valor simples; os planos
    // nascem com os valores padrao na primeira leitura (plans_config()).
    $pdo->exec("CREATE TABLE IF NOT EXISTS site_settings (
        skey TEXT PRIMARY KEY, svalue TEXT NOT NULL DEFAULT '')");
    // Migracao pedido nº 32: banners RETANGULARES do dono na pagina inicial
    // (carrossel embaixo das categorias, antes dos grupos). O dono gerencia
    // tudo em ?p=admin: enviar, trocar, editar, apagar e definir a ordem.
    // Salvou no admin, aparece na inicial na hora (leitura a cada pagina).
    $pdo->exec("CREATE TABLE IF NOT EXISTS home_banners (
        id $ai, image_url TEXT NOT NULL DEFAULT '', link_url TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL DEFAULT '', sort_order INTEGER NOT NULL DEFAULT 0,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Duracao EXATA comprada (em horas), gravada no checkout: se o dono
    // mudar a configuracao depois, o pagamento ja feito vale pelo que foi
    // comprado, nao pelo valor novo.
    ensure_column($pdo, 'payments', 'plan_hours', "INTEGER DEFAULT NULL");
    // Pedido nº 240: quantos IMPULSOS esta compra credita no saldo (NULL/
    // 0 = compra antiga/comum, que segue aplicando direto no grupo).
    ensure_column($pdo, 'payments', 'impulse_qty240', "INTEGER DEFAULT NULL");
    // Migracao pedido nº 109: checkout proprio com Pix — o QR Code e o
    // codigo copia e cola gerados na criacao do pagamento ficam guardados
    // na linha, pra pagina de pagamento do site poder mostrar de novo
    // (recarregar/voltar) sem gerar outro Pix.
    ensure_column($pdo, 'payments', 'pix_qr_base64', "TEXT DEFAULT ''");
    ensure_column($pdo, 'payments', 'pix_copy_paste', "TEXT DEFAULT ''");
    ensure_column($pdo, 'payments', 'pix_expires_at', "TEXT DEFAULT NULL");
    // Migracao pedido nº 111: checkout transparente pela Orders API — a
    // order do provedor (ORD...) fica guardada na linha, separada do id da
    // transacao de pagamento (PAY.../id numerico do fluxo antigo).
    ensure_column($pdo, 'payments', 'mp_order_id', "TEXT DEFAULT ''");
    // Migracao pedido nº 223 (complemento do nº 222): NUNCA cobrar duplicado.
    // checkout_key = identificacao UNICA da compra (usuario+grupo+plano+
    // duracao+valor): enquanto um Pix dessa compra estiver aguardando, o
    // checkout REUSA a mesma linha/Pix em vez de criar outro. activation_
    // count trava a ativacao em exatamente 1 por pagamento. duplicate_*:
    // registro da duplicidade detectada (de qual pagamento, reembolso).
    ensure_column($pdo, 'payments', 'checkout_key', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'payments', 'activation_count', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'payments', 'duplicate_of', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'payments', 'duplicate_refund_id', "TEXT DEFAULT ''");
    ensure_column($pdo, 'payments', 'duplicate_at', "TEXT DEFAULT NULL");
    // paid_db_at223: instante da ativacao no RELOGIO DO BANCO (CURRENT_
    // TIMESTAMP no claim), pra deteccao de coexistencia do nº 223 comparar
    // created_at x ativacao no MESMO relogio (paid_at e relogio PHP local
    // e o CURRENT_TIMESTAMP do banco pode ser UTC — misturar os dois
    // quebraria a deteccao).
    ensure_column($pdo, 'payments', 'paid_db_at223', "TEXT DEFAULT NULL");
    // Migracao pedido nº 49: denuncia de grupo +18 tem ANALISE PRIORITARIA
    // (priority=1) e a denuncia guarda se o grupo era adulto (is_adult);
    // usuario BANIDO (users.banned=1) nao entra nem cadastra grupo — usado
    // na remocao imediata por suspeita envolvendo menor.
    ensure_column($pdo, 'reports', 'priority', "INTEGER NOT NULL DEFAULT 0");
    // Pedido nº 76 (Fase 2 SaaS): denuncia resolvida pelo dono no admin.
    ensure_column($pdo, 'reports', 'resolved_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'reports', 'is_adult', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'users', 'banned', "INTEGER NOT NULL DEFAULT 0");
    // Migracao pedido nº 210: orientacao do grupo adulto (gay, hetero,
    // lesbica, bi, trans ou geral), classificada por palavras-chave do
    // nome/descricao no cadastro (adult_orientation_210). Vazia = ainda
    // nao classificada; a area +18 classifica na leitura (backfill).
    ensure_column($pdo, 'groups_whats', 'adult_orientation', "TEXT DEFAULT ''");
    // Migracao pedido nº 1: banner, regras, cidade/estado no cadastro do grupo.
    ensure_column($pdo, 'groups_whats', 'banner_url', "TEXT DEFAULT ''");
    ensure_column($pdo, 'groups_whats', 'rules', "TEXT DEFAULT ''");
    ensure_column($pdo, 'groups_whats', 'city', "TEXT DEFAULT ''");
    ensure_column($pdo, 'groups_whats', 'state', "TEXT DEFAULT ''");
    // Migracao pedido nº 2: status do link de convite (funcionando ou nao).
    ensure_column($pdo, 'groups_whats', 'link_status', "TEXT DEFAULT 'unknown'");
    ensure_column($pdo, 'groups_whats', 'link_checked_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'link_down_since', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'link_reports_broken', "INTEGER NOT NULL DEFAULT 0");
    ensure_column($pdo, 'groups_whats', 'link_reports_ok', "INTEGER NOT NULL DEFAULT 0");
    $pdo->exec("CREATE TABLE IF NOT EXISTS link_reports (
        id $ai, group_id INTEGER NOT NULL, vote TEXT NOT NULL,
        voter_hash TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Migracao pedido nº 3: notificacoes do anunciante (painel + e-mail) de link quebrado.
    $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
        id $ai, user_id INTEGER NOT NULL, group_id INTEGER NOT NULL,
        type TEXT NOT NULL DEFAULT 'link_broken', source TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL, body TEXT NOT NULL,
        is_read INTEGER NOT NULL DEFAULT 0, resolved_at TEXT DEFAULT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Pedido nº 209: CURTIR e SALVAR na pagina do grupo. Uma linha por
    // pessoa/grupo: curtida identifica logado (user_key 'u<id>') ou
    // visitante (user_key 'v<hash ip+ua>', mesmo criterio dos votos de
    // link); salvo e so de conta logada (mora no painel de quem salvou).
    // Contadores sao sempre COUNT(*) destas tabelas — numero real.
    $pdo->exec("CREATE TABLE IF NOT EXISTS group_likes209 (
        id $ai, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL DEFAULT 0,
        user_key TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    try { $pdo->exec("CREATE UNIQUE INDEX idx_likes209_gk ON group_likes209(group_id, user_key)"); } catch (Throwable $e) {}
    $pdo->exec("CREATE TABLE IF NOT EXISTS group_saves209 (
        id $ai, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    try { $pdo->exec("CREATE UNIQUE INDEX idx_saves209_gu ON group_saves209(group_id, user_id)"); } catch (Throwable $e) {}
    // Migracao pedido nº 103: marcacao INTERNA de revisao posterior da
    // antifraude (sinal fraco/duvidoso publica, mas fica marcado pro admin).
    ensure_column($pdo, 'groups_whats', 'review_note', "TEXT DEFAULT ''");
    // Migracao pedido nº 5: gratis so por 1 dia (24h) a partir da aprovacao.
    // Migracao pedido nº 6: origem do grupo ('garimpado' = garimpado de diretorios parceiros, gratis).
    ensure_column($pdo, 'groups_whats', 'source', "TEXT DEFAULT ''");
    ensure_column($pdo, 'groups_whats', 'free_expires_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'free_warned_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'free_expired_notified_at', "TEXT DEFAULT NULL");
    // Migracao pedido nº 7: oferta automatica quando o prazo do plano pago esta acabando.
    ensure_column($pdo, 'groups_whats', 'highlight_warned_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'highlight_expired_notified_at', "TEXT DEFAULT NULL");
    // Migracao pedido nº 11: quando o prazo (gratis ou plano) acaba, guarda
    // QUANDO o grupo saiu da vitrine, pro painel mostrar "Expirado desde ...".
    // O grupo NUNCA e apagado: so sai da vitrine publica (ver is_expired_group).
    ensure_column($pdo, 'groups_whats', 'expired_at', "TEXT DEFAULT NULL");
    // Migracao pedido nº 20: contador de VISUALIZACOES da pagina do grupo
    // (quantas pessoas viram o anuncio), alem do contador de cliques.
    ensure_column($pdo, 'groups_whats', 'views', "INTEGER NOT NULL DEFAULT 0");
    // Migracao pedido nº 27: IMPRESSOES (quantas vezes o cartao do grupo foi
    // exibido nas listas) + estatisticas DIARIAS por grupo, pra aba Analises
    // do painel mostrar numeros reais por grupo, no total e por dia.
    ensure_column($pdo, 'groups_whats', 'impressions', "INTEGER NOT NULL DEFAULT 0");
    $pdo->exec("CREATE TABLE IF NOT EXISTS group_daily_stats (
        group_id INTEGER NOT NULL, day TEXT NOT NULL,
        impressions INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0, clicks INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (group_id, day))");
    // Pedido nº 57: EVENTOS de clique (1 linha por clique no Entrar), base
    // das analises profundas do admin: ORIGEM interna do clique (inicial,
    // categoria, busca, pagina do grupo, relacionados), HORARIO do clique
    // (pico por hora) e categoria no momento do clique. Os contadores antigos
    // (groups_whats.clicks, group_daily_stats, analytics) seguem valendo pros
    // totais historicos; origem/hora so existem a partir desta atualizacao.
    $pdo->exec("CREATE TABLE IF NOT EXISTS click_events (
        id $ai, group_id INTEGER NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '',
        origin TEXT NOT NULL DEFAULT 'direto', day TEXT NOT NULL DEFAULT '', hour INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Migracao pedido nº 15: o grupo garimpado semeado com emoji no nome
    // ("Brawl Stars" + bandeira) passa a "Brawl Stars BR" — nenhum emoji na interface.
    try { $pdo->exec("UPDATE groups_whats SET name = 'Brawl Stars BR' WHERE name LIKE 'Brawl Stars %' AND source = 'garimpado' AND name != 'Brawl Stars BR'"); } catch (Throwable $e) { /* segue */ }
    // Migracao pedido nº 10 (SUBSTITUI o nº 9): registro PERMANENTE de quem ja
    // usou o dia gratis, com a DATA do uso (used_at). O link cadastrado fica
    // salvo aqui e identifica o grupo inteiro: mesmo grupo so divulga de
    // graca de novo depois de 7 dias (ver find_free_reuse/register_free_use).
    $pdo->exec("CREATE TABLE IF NOT EXISTS free_trial_registry (
        invite_code TEXT PRIMARY KEY, group_id INTEGER NOT NULL DEFAULT 0,
        user_id INTEGER NOT NULL DEFAULT 0, owner_email TEXT DEFAULT '',
        name_norm TEXT DEFAULT '', photo_url TEXT DEFAULT '',
        used_at TEXT DEFAULT NULL)");
    ensure_column($pdo, 'free_trial_registry', 'used_at', "TEXT DEFAULT NULL");
    try {
        // Backfill: grupos ja aprovados entram no registro com used_at = data
        // do cadastro original (created_at), sem sobrescrever quem ja esta la.
        $bf = $pdo->query("SELECT id, user_id, name, invite_url, photo_url, created_at FROM groups_whats WHERE status='approved'")->fetchAll(PDO::FETCH_ASSOC);
        $isMy = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $ins = $pdo->prepare($isMy
            ? "INSERT IGNORE INTO free_trial_registry (invite_code, group_id, user_id, owner_email, name_norm, photo_url, used_at) VALUES (?,?,?,?,?,?,?)"
            : "INSERT OR IGNORE INTO free_trial_registry (invite_code, group_id, user_id, owner_email, name_norm, photo_url, used_at) VALUES (?,?,?,?,?,?,?)");
        foreach ($bf as $row) {
            $code = invite_code((string)$row['invite_url']);
            if ($code === '') continue;
            try { $ins->execute([$code, (int)$row['id'], (int)$row['user_id'], '', normalize_group_name((string)$row['name']), (string)($row['photo_url'] ?? ''), (string)($row['created_at'] ?? date('Y-m-d H:i:s'))]); } catch (Throwable $e) {}
        }
        // Registros antigos sem data ganham a data do grupo ligado.
        $pdo->exec("UPDATE free_trial_registry SET used_at = (SELECT created_at FROM groups_whats WHERE groups_whats.id = free_trial_registry.group_id) WHERE (used_at IS NULL OR used_at = '') AND group_id > 0");
    } catch (Throwable $e) { /* backfill tenta de novo na proxima carga */ }
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec("UPDATE groups_whats SET free_expires_at = '9999-12-31 23:59:59' WHERE free_expires_at IS NULL AND status='approved'");
        } else {
            $pdo->exec("UPDATE groups_whats SET free_expires_at = '9999-12-31 23:59:59' WHERE free_expires_at IS NULL AND status='approved'");
        }
    } catch (Throwable $e) { /* backfill tenta de novo na proxima carga */ }
    // Migracao pedido nº 37 (decisao do dono em 2026-12-22): grupos GARIMPADOS
    // ficam FIXOS no site, SEM o prazo de 24h do gratis normal. Fixa os que ja
    // estao cadastrados (as duas levas, 63 grupos): vencimento gratis vira a
    // data fixa distante e qualquer marca de expirado e limpa, pra eles
    // seguirem visiveis no feed, nas categorias e na busca. Grupo gratis de
    // cadastro normal (source diferente de 'garimpado') NAO e tocado aqui.
    try { $pdo->exec("UPDATE groups_whats SET free_expires_at = '9999-12-31 23:59:59', expired_at = NULL WHERE source = 'garimpado' AND status = 'approved'"); } catch (Throwable $e) { /* segue */ }
    // Pedido nº 201 (2026-12-24, fase inicial): expiracao de 24h DESLIGADA.
    // Todo grupo aprovado FICA no ar como normal; grupos gratis ja expirados
    // pela regra antiga voltam ao ar (free_expires_at fixo, expired_at limpo).
    // O que se vende agora e o DESTAQUE (highlight_until), nao a permanencia.
    try { $pdo->exec("UPDATE groups_whats SET free_expires_at = '9999-12-31 23:59:59', expired_at = NULL WHERE status = 'approved'"); } catch (Throwable $e) { /* segue */ }
    // Pedido nº 222: backfill do cofre — todo destaque ativo e todo saldo
    // existente na primeira carga ja nasce protegido (monotonico).
    try { benefits222_snapshot_all('backfill_db'); } catch (Throwable $e) { /* tenta na proxima */ }
    ensure_column($pdo, 'groups_whats', 'released_by_owner_230', "INTEGER DEFAULT 0"); // pedido nº 230
    dedupe_figurin_infinita_146($pdo); // pedido nº 146: tira o duplicado de Figurinhas do ar
    cleanup_test_data_246($pdo); // pedido nº 246: limpeza unica dos dados de TESTE (grupos e contas), preservando garimpados e reais
    return $pdo;
}

function ensure_column(PDO $pdo, string $table, string $col, string $def): void {
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $st = $pdo->query("SHOW COLUMNS FROM $table LIKE '$col'");
            if (!$st->fetch()) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
        } else {
            $cols = $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $c) if ($c['name'] === $col) return;
            $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
        }
    } catch (Throwable $e) { /* coluna ja existe ou sem permissao: segue */ }
}

function rules_options(): array {
    return ['Proibido conteúdo adulto','Proibido palavrões','Proibido links externos',
        'Proibido menor de idade','Proibido números estrangeiros','Proibido spam e divulgação fora do tema',
        'Proibido brigas e ofensas','Proibido vendas fora do tema do grupo'];
}

function uf_list(): array {
    return ['AC','AL','AM','AP','BA','CE','DF','ES','GO','MA','MG','MS','MT','PA','PB','PE','PI','PR','RJ','RN','RO','RR','RS','SC','SE','SP','TO'];
}

// Pedido nº 2: classifica a pagina oficial do convite do WhatsApp.
// 'ok' = convite ativo; 'broken' = revogado/expirado/grupo lotado/inexistente;
// 'unknown' = nao deu pra concluir (rede/bloqueio) — nunca marca quebrado sem prova.
function classify_invite_html($html, int $httpCode): string {
    
    if (!is_string($html) || $html === '') return 'unknown';
    $low = mb_strtolower($html);
    $brokenPhrases = ["doesn't exist", 'does not exist', 'link was reset', 'link has expired', 'invite link expired',
        'no longer valid', 'group is full', 'this group is full', 'não existe', 'nao existe', 'link redefinido',
        'link expirado', 'convite expirado', 'grupo lotado', 'grupo está cheio', 'grupo esta cheio'];
    if ($httpCode >= 200 && $httpCode < 400) foreach ($brokenPhrases as $ph) if (str_contains($low, $ph)) return 'broken';
    if ($httpCode >= 200 && $httpCode < 400) {
        if (str_contains($low, 'og:title') || str_contains($low, 'chat.whatsapp.com') || str_contains($low, 'whatsapp group invite') || str_contains($low, 'convite')) return 'ok';
        return 'ok';
    }
    return 'unknown';
}

// Pedido nº 119: limpa a descricao crua que a pagina oficial do WhatsApp
// expoe (og:description / meta description) e devolve SO a descricao real
// do grupo/comunidade/canal — ou '' quando o WhatsApp nao expoe nenhuma.
// Formatos reais conferidos em links de verdade (2026-12-23):
//  - Canal: "Channel • 1.9K followers • <descricao>" (a descricao vem
//    depois do segundo •; sem descricao, a pagina traz so o contador ou
//    o texto generico "Follow this WhatsApp Channel...").
//  - Grupo/comunidade (chat.whatsapp.com): og:description generico
//    "WhatsApp Group Invite" — nesses casos NAO ha descricao exposta e
//    o retorno e '' (o campo fica vazio pro cliente escrever).
//  - Se um dia o grupo/comunidade expor no mesmo formato de marcador
//    ("Group • N members • <descricao>" / "Community • ... • <descricao>"),
//    o mesmo corte pelo ultimo marcador vale.
function clean_invite_description(string $raw, string $name = ''): string {
    $d = trim(preg_replace('/\s+/u', ' ', html_entity_decode($raw, ENT_QUOTES, 'UTF-8')));
    if ($d === '') return '';
    $generic = ['whatsapp group invite', 'whatsapp channel', 'whatsapp group', 'whatsapp',
        'follow this whatsapp channel for the latest updates directly on whatsapp.',
        'follow this whatsapp channel for the latest updates directly on whatsapp',
        'convite de grupo do whatsapp', 'canal do whatsapp'];
    if (in_array(mb_strtolower($d), $generic, true)) return '';
    // Formato com marcadores: "<Tipo> • <contador> • <descricao>".
    if (preg_match('/^(?:channel|canal|group|grupo|community|comunidade)(?:\s+chat)?\s*•\s*(.+)$/iu', $d, $m)) {
        $rest = trim($m[1]);
        if (preg_match('/^[^•]+•\s*(.+)$/u', $rest, $m2)) {
            $d = trim($m2[1]);
        } elseif (preg_match('/^[\d.,]+\s*[kmb]?\s*(?:followers|seguidores|members|membros|inscritos)?$/iu', $rest)) {
            return ''; // so o contador, sem descricao nenhuma
        } else {
            $d = $rest;
        }
    }
    $d = trim($d);
    if ($d === '') return '';
    if (in_array(mb_strtolower($d), $generic, true)) return '';
    if ($name !== '' && mb_strtolower($d) === mb_strtolower(trim($name))) return '';
    if (mb_strlen($d) > 1000) $d = trim(mb_substr($d, 0, 1000));
    return $d;
}

// Busca a pagina do convite uma vez e devolve [veredito, nome, foto, descricao].
function probe_invite(string $url): array {
    $name = ''; $photo = ''; $description = ''; $verdict = 'unknown';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: pt-BR,pt;q=0.9,en;q=0.8']]);
        $html = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_string($html) && $html !== '') {
            if (preg_match('/property="og:title"\s+content="([^"]+)"/i', $html, $m)) $name = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (preg_match('/property="og:image"\s+content="([^"]+)"/i', $html, $m)) $photo = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $name = trim(str_replace(['| WhatsApp', 'WhatsApp'], '', $name));
            if ($photo && !preg_match('#^https://#', $photo)) $photo = '';
            // Pedido nº 119: descricao exposta pela pagina oficial —
            // og:description primeiro; meta description como reserva.
            $rawDesc = '';
            if (preg_match('/property="og:description"\s+content="([^"]+)"/i', $html, $m)) $rawDesc = $m[1];
            if (clean_invite_description($rawDesc, $name) === '' && preg_match('/name="description"\s+content="([^"]+)"/i', $html, $m)) $rawDesc = $m[1];
            $description = clean_invite_description($rawDesc, $name);
        }
        $verdict = classify_invite_html(is_string($html) ? $html : '', $code);
    }
    return ['verdict' => $verdict, 'name' => $name, 'photo_url' => $photo, 'description' => $description];
}

// Etapa 1: valida o link e busca nome/foto do grupo na pagina oficial do convite.
function normalize_invite_url(string $raw): string { $s = trim($raw); if ($s === '') return ''; if (preg_match('#(?:https?://)?chat\.whatsapp\.com/(?:invite/)?([A-Za-z0-9_-]{10,30})#i', $s, $m)) return 'https://chat.whatsapp.com/' . $m[1]; if (preg_match('#(?:https?://)?(?:www\.)?whatsapp\.com/channel/([A-Za-z0-9_-]{10,40})#i', $s, $m)) return 'https://whatsapp.com/channel/' . $m[1]; return ''; }  function fetch_invite_meta(string $url): array {
    $url = trim($url);
    $canonical = normalize_invite_url($url); if ($canonical === '') {
        return ['ok' => false, 'error' => 'Link inválido: use o link oficial do WhatsApp — chat.whatsapp.com do grupo/comunidade ou whatsapp.com/channel do canal.'];
    }
    $probe = probe_invite($canonical);
    if (false) { // Pedido 33: a sonda so tenta nome/foto; bloqueio do WhatsApp nunca rejeita o link.
        return ['ok' => false, 'error' => 'Este link de convite não está funcionando (revogado, expirado ou grupo lotado). Gere um link novo no WhatsApp e tente de novo.'];
    }
    // Pedido nº 119: junto de nome/foto, a sonda devolve tambem a DESCRICAO
    // exposta pela pagina oficial ('' quando o WhatsApp nao expoe nenhuma).
    return ['ok' => true, 'invite_url' => $canonical, 'name' => $probe['name'], 'photo_url' => $probe['photo_url'],
        'description' => $probe['description'] ?? '',
        'link_status' => $probe['verdict'] === 'ok' ? 'ok' : 'unknown'];
}

// Pedido nº 140: esta funcao NUNCA e chamada direto a partir de um
// voto/denuncia de visitante — antes dela o site TESTA o link
// (report_broken_link_test_first) e ela so dispara com o link provado
// quebrado. Chamadas diretas restantes sao da revalidacao (que ja e o
// proprio teste) e deste fluxo pos-teste.
// Pedido nº 3: NOTIFICA o anunciante na hora em que o link quebra —
// aviso persistente dentro do painel (tabela notifications) + e-mail pro
// cadastro dele, pedindo um link de convite novo no WhatsApp e a atualizacao
// no painel. Anti-spam: enquanto houver uma notificacao de link quebrado
// ABERTA (nao resolvida) pra este grupo, nao cria outra nem reenvia e-mail;
// quando o link volta a funcionar, a notificacao e resolvida sozinha e um
// problema novo volta a notificar normalmente.
// $source: 'visitante' (alguem marcou "o link nao funcionou") ou
// 'revalidacao' (a checagem automatica detectou o link caido).
// Retorna true se criou notificacao nova (e enviou o e-mail) nesta chamada.
function notify_owner_link_broken(array $g, string $source): bool {
    $gid = (int)$g['id'];
    $open = db()->prepare("SELECT id FROM notifications WHERE group_id=? AND type='link_broken' AND resolved_at IS NULL LIMIT 1");
    $open->execute([$gid]);
    if ($open->fetch()) return false; // ja avisado e ainda nao resolvido: nao repete
    $st = db()->prepare("SELECT u.id, u.email, u.name FROM users u JOIN groups_whats gw ON gw.user_id=u.id WHERE gw.id=?");
    $st->execute([$gid]);
    $owner = $st->fetch(PDO::FETCH_ASSOC);
    if (!$owner) return false;
    // Pedido nº 139 (complemento do nº 138): a notificacao traz a acao
    // CORRIGIR LINK — o link direto pra correcao DESTE grupo no painel
    // (?p=painel&corrigir=<id>#corrigir-<id>), usado no e-mail abaixo e
    // renderizado como botao na caixinha do sininho (index.php, layout).
    $panelUrl = (cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br') . '/?p=painel&corrigir=' . $gid . '#corrigir-' . $gid;
    // Pedido nº 206: a NOTIFICACAO (balaozinho do sino) e CURTA; o texto
    // completo e as instrucoes detalhadas vao SO no e-mail ($mailBody).
    if ($source === 'visitante') {
        $title = 'Seu link foi reportado';
        $body = "Um visitante avisou que o link do grupo \"{$g['name']}\" não funcionou. Gere um link novo no WhatsApp e toque em CORRIGIR LINK.";
        $mailTitle = 'Um visitante avisou: o link do seu grupo não funcionou';
        $mailBody = "Um visitante do AcheLinks Grupos WhatsApp marcou \"o link não funcionou\" no grupo \"{$g['name']}\". "
            . 'Confira o link de convite: se ele não estiver funcionando, gere um link de convite novo no WhatsApp e toque em CORRIGIR LINK nesta notificação pra ir direto pra edição deste grupo e trocar o link quebrado pelo novo, sem custo — ao salvar, o site valida o link novo na hora e, estando válido, o grupo volta ao normal e este aviso some sozinho.';
    } else {
        $title = 'O link do seu grupo caiu';
        $body = "O link do grupo \"{$g['name']}\" não está funcionando e ele saiu das listas. Gere um link novo no WhatsApp e toque em CORRIGIR LINK.";
        $mailTitle = 'O link do seu grupo caiu no AcheLinks Grupos WhatsApp';
        $mailBody = "Detectamos que o link de convite do grupo \"{$g['name']}\" não está funcionando (revogado, expirado ou grupo lotado) e o grupo saiu das listas do AcheLinks Grupos WhatsApp. "
            . 'Gere um link de convite novo no WhatsApp e toque em CORRIGIR LINK nesta notificação pra ir direto pra edição deste grupo e trocar o link quebrado pelo novo, sem custo — ao salvar, o site valida o link novo na hora e, estando válido, o grupo volta ao normal e este aviso some sozinho.';
    }
    db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?, 'link_broken', ?, ?, ?)")
        ->execute([(int)$owner['id'], $gid, $source, $title, $body]);
    notify_email($owner['email'], $mailTitle,
        "Olá, {$owner['name']}!\n\n{$mailBody}\n\nCORRIGIR LINK: {$panelUrl}\n");
    return true;
}

// Pedido nº 3: o link voltou a funcionar (revalidacao OK ou dono atualizou o
// link pelo painel): da baixa sozinho nas notificacoes abertas do grupo.
function resolve_link_notifications(int $groupId): void {
    db()->prepare("UPDATE notifications SET resolved_at=?, is_read=1 WHERE group_id=? AND type='link_broken' AND resolved_at IS NULL")
        ->execute([date('Y-m-d H:i:s'), $groupId]);
}

function unread_notifications_count(int $userId): int {
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0 AND resolved_at IS NULL");
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

function user_notifications(int $userId, int $limit = 20): array {
    $st = db()->prepare("SELECT n.*, g.name AS group_name FROM notifications n LEFT JOIN groups_whats g ON g.id=n.group_id WHERE n.user_id=? ORDER BY (n.resolved_at IS NULL) DESC, n.is_read ASC, n.created_at DESC LIMIT " . (int)$limit);
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- Pedido nº 209: CURTIR / SALVAR ----------
function like_key_209(): string {
    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($uid > 0) return 'u' . $uid;
    // Visitante: cookie proprio de 30 dias (identidade estavel neste
    // aparelho/navegador, pro estado 'curtido' aparecer em visitas
    // futuras); sem cookie ainda, gera um e usa o hash IP+UA so como
    // reserva ate o cookie voltar na proxima requisicao.
    static $anon209 = null;
    if ($anon209 !== null) return $anon209;
    $ck = (string)($_COOKIE['achegrupo_like209'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $ck)) { $anon209 = 'v' . $ck; return $anon209; }
    try {
        $raw = bin2hex(random_bytes(16));
        if (!headers_sent()) setcookie('achegrupo_like209', $raw, ['expires' => time() + 30 * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'httponly' => true]);
        $anon209 = 'v' . $raw;
        return $anon209;
    } catch (Throwable $e) {
        $anon209 = 'v' . hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        return $anon209;
    }
}
function group_like_count_209(int $gid): int {
    try { $st = db()->prepare("SELECT COUNT(*) FROM group_likes209 WHERE group_id=?"); $st->execute([$gid]); return (int)$st->fetchColumn(); } catch (Throwable $e) { return 0; }
}
function group_save_count_209(int $gid): int {
    try { $st = db()->prepare("SELECT COUNT(*) FROM group_saves209 WHERE group_id=?"); $st->execute([$gid]); return (int)$st->fetchColumn(); } catch (Throwable $e) { return 0; }
}
function group_user_liked_209(int $gid): bool {
    try { $st = db()->prepare("SELECT id FROM group_likes209 WHERE group_id=? AND user_key=? LIMIT 1"); $st->execute([$gid, like_key_209()]); return (bool)$st->fetch(); } catch (Throwable $e) { return false; }
}
function group_user_saved_209(int $gid, int $uid): bool {
    if ($uid <= 0) return false;
    try { $st = db()->prepare("SELECT id FROM group_saves209 WHERE group_id=? AND user_id=? LIMIT 1"); $st->execute([$gid, $uid]); return (bool)$st->fetch(); } catch (Throwable $e) { return false; }
}
function saved_groups_209(int $uid): array {
    if ($uid <= 0) return [];
    try {
        $st = db()->prepare("SELECT g.* FROM group_saves209 s JOIN groups_whats g ON g.id=s.group_id WHERE s.user_id=? AND g.status='approved' ORDER BY s.created_at DESC, s.id DESC");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}
// Notificacao CURTA no sininho do dono: 'Alguém curtiu seu grupo'.
// Anti-spam: no maximo 1 aviso por grupo por hora (curtidas seguintes
// dentro da hora contam no contador, sem encher o sininho).
function notify_owner_group_liked_209(array $g): void {
    try {
        $owner = (int)($g['user_id'] ?? 0);
        $liker = (int)($_SESSION['uid'] ?? 0);
        if ($owner <= 0 || ($liker > 0 && $liker === $owner)) return;
        $dup = db()->prepare("SELECT id FROM notifications WHERE group_id=? AND type='group_liked' AND created_at>=? LIMIT 1");
        $dup->execute([(int)$g['id'], date('Y-m-d H:i:s', time() - 3600)]);
        if ($dup->fetch()) return;
        db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?, 'group_liked', 'visitante', ?, ?)")
            ->execute([$owner, (int)$g['id'], 'Alguém curtiu seu grupo', 'Alguém curtiu seu grupo "' . (string)($g['name'] ?? '') . '".']);
    } catch (Throwable $e) { /* curtida nunca falha por causa do aviso */ }
}
// Salvar pendente de quem tocou em SALVAR deslogado: depois de entrar/
// cadastrar, o grupo e salvo sozinho e a pessoa volta pra pagina dele.
function apply_pending_save_209(): int {
    $gid = (int)($_SESSION['pending_save_209'] ?? 0);
    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($gid <= 0 || $uid <= 0) return 0;
    unset($_SESSION['pending_save_209']);
    try {
        $st = db()->prepare("SELECT id FROM groups_whats WHERE id=? AND status='approved'"); $st->execute([$gid]);
        if (!$st->fetch()) return 0;
        db()->prepare("INSERT INTO group_saves209 (group_id, user_id) VALUES (?,?)")->execute([$gid, $uid]);
    } catch (Throwable $e) { /* ja salvo: segue */ }
    return $gid;
}

// Pedido nº 2: revalida UM grupo agora e grava o resultado.
// Transicao pra quebrado zera os votos "ok", marca desde quando caiu e
// notifica o anunciante (pedido nº 3: painel + e-mail, uma vez por queda).
// Pedido nº 140: $notifySource diz quem originou a checagem ('visitante'
// quando veio de voto/denuncia de link quebrado, 'revalidacao' no resto);
// a notificacao so sai no veredito 'broken' comprovado pela sonda.
function revalidate_group_link(array $g, bool $notifyOwner = true, string $notifySource = 'revalidacao'): string {
    $probe = probe_invite(trim($g['invite_url']));
    $verdict = $probe['verdict'];
    $now = date('Y-m-d H:i:s');
    if ($verdict === 'unknown') {
        // Sem prova, so registra a tentativa; nao muda o selo.
        db()->prepare("UPDATE groups_whats SET link_checked_at=? WHERE id=?")->execute([$now, (int)$g['id']]);
        return 'unknown';
    }
    if ($verdict === 'broken') {
        db()->prepare("UPDATE groups_whats SET link_status='broken', link_checked_at=?, link_down_since=COALESCE(link_down_since,?), link_reports_ok=0 WHERE id=?")
            ->execute([$now, $now, (int)$g['id']]);
        if ($notifyOwner) notify_owner_link_broken($g, $notifySource === 'visitante' ? 'visitante' : 'revalidacao');
        return 'broken';
    }
    db()->prepare("UPDATE groups_whats SET link_status='ok', link_checked_at=?, link_down_since=NULL, link_reports_broken=0 WHERE id=?")
        ->execute([$now, (int)$g['id']]);
    resolve_link_notifications((int)$g['id']); // pedido nº 3: selo voltou, baixa a notificacao sozinha
    return 'ok';
}

// Pedido nº 140 (complemento dos nºs 138/139, exigencia do dono em
// 2026-12-23 21:57): visitante avisou que o link NAO esta funcionando
// (voto "o link nao funcionou" ou denuncia de link quebrado) — ANTES de
// qualquer aviso ao dono, o proprio site TESTA o link denunciado: entra
// no convite e confere se ele abre/resolve como convite valido do
// WhatsApp (probe_invite + classify_invite_html, a mesma sonda do nº 2).
//  - Veredito 'ok' (link ABRINDO normalmente): NAO notifica o dono —
//    a denuncia/voto fica so registrada por dentro (link_reports /
//    reports), pra nao incomodar o cliente com aviso falso; o selo
//    segue/volta pra "Link funcionando".
//  - Veredito 'broken' (link REALMENTE nao abre: revogado, expirado,
//    grupo lotado ou inexistente): so ai dispara a notificacao pro dono
//    (sininho + e-mail), que traz o botao CORRIGIR LINK do nº 139.
//  - Veredito 'unknown' (nao deu pra concluir: rede/bloqueio): sem prova
//    nao notifica nem marca quebrado — a denuncia fica so registrada.
// Retorna o veredito do teste ('ok' | 'broken' | 'unknown').
function report_broken_link_test_first(array $g, string $source = 'visitante'): string {
    return revalidate_group_link($g, true, $source);
}

// Pedido nº 2 + nº 4: revalidacao periodica automatica com PRIORIDADE pra quem paga.
// Grupos em destaque sao revalidados a cada 6h e vem primeiro na fila; os gratis, a cada 24h.
// Roda no cron (todos os vencidos) e, limitada, durante visitas normais do site.
function revalidate_due_links(int $limit = 100): int {
    $now = time();
    $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' ORDER BY (highlight_until IS NOT NULL AND highlight_until > ?) DESC, link_checked_at ASC LIMIT " . (int)$limit);
    $st->execute([date('Y-m-d H:i:s')]);
    $done = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $highlighted = !empty($g['highlight_until']) && strtotime($g['highlight_until']) > $now;
        $ttl = $highlighted ? 6 * 3600 : 24 * 3600;
        $last = !empty($g['link_checked_at']) ? strtotime($g['link_checked_at']) : 0;
        if ($last && ($now - $last) < $ttl) continue;
        revalidate_group_link($g);
        $done++;
    }
    return $done;
}

function link_badge(array $g, bool $withDate = true): string {
    $status = $g['link_status'] ?? 'unknown';
    $when = '';
    if ($withDate && !empty($g['link_checked_at'])) {
        $when = ' <span class="link-when">verificado em ' . e(date('d/m/Y H:i', strtotime($g['link_checked_at']))) . '</span>';
    }
    if ($status === 'ok') return '<span class="badge-link badge-link-ok">' . icon_svg('check') . ' Link funcionando</span>' . $when;
    if ($status === 'broken') return '<span class="badge-link badge-link-broken">' . icon_svg('x') . ' Link não está funcionando</span>' . $when;
    return '<span class="badge-link badge-link-unknown">Link ainda não verificado</span>' . $when;
}

// Upload de imagem — Pedido nº 170: OTIMIZADOR AUTOMATICO de imagens.
// Toda imagem enviada em qualquer ponto do site (foto e banner do grupo
// no cadastro/painel, banners da inicial no admin e demais envios) passa
// por aqui e e otimizada SOZINHA no envio: reduz pro tamanho maximo real
// de onde ela vai aparecer (sem ampliar imagem pequena), comprime
// mantendo a qualidade visual (q82) e converte pra WebP quando o
// servidor suporta (fallback JPG), preservando transparencia. O dono
// pode enviar imagem de QUALQUER tamanho: o teto do app e 25 MB e o
// .user.ini do site sobe o limite do PHP pra 32 MB — nada falha por
// tamanho dentro do uso real; acima disso o erro explica o motivo.
function image_kind_box(string $kind): array {
    // [largura max, altura max, recortar pra preencher a caixa?]
    if ($kind === 'banner') return [1200, 600, true];       // banner do grupo 2:1
    if ($kind === 'homebanner') return [1200, 400, true];   // banner da inicial 3:1 (nº 32)
    if ($kind === 'photo') return [512, 512, true];         // foto do grupo (exibida <=176px, retina 512)
    if ($kind === 'logo') return [512, 512, false];         // logo: mantem proporcao, sem recorte
    return [1200, 1200, false];
}
function image_reencode($src, int $w, int $h, string $kind, string $dest): bool {
    [$tw, $th, $crop] = image_kind_box($kind);
    if ($crop) {
        $targetRatio = $tw / $th; $ratio = $w / $h;
        if ($ratio > $targetRatio) { $cw = (int)round($h * $targetRatio); $chh = $h; $cx = (int)(($w - $cw) / 2); $cy = 0; }
        else { $cw = $w; $chh = (int)round($w / $targetRatio); $cx = 0; $cy = (int)(($h - $chh) / 2); }
        $scale = min(1.0, $tw / max(1, $cw), $th / max(1, $chh)); // nunca amplia
        $ow = max(1, (int)round($cw * $scale)); $oh = max(1, (int)round($chh * $scale));
    } else {
        $cw = $w; $chh = $h; $cx = 0; $cy = 0;
        $scale = min(1.0, $tw / max(1, $w), $th / max(1, $h));
        $ow = max(1, (int)round($w * $scale)); $oh = max(1, (int)round($h * $scale));
    }
    $out = imagecreatetruecolor($ow, $oh);
    if (!$out) return false;
    $useWebp = str_ends_with($dest, '.webp') && function_exists('imagewebp');
    if ($useWebp) { imagealphablending($out, false); imagesavealpha($out, true); }
    else { $white = imagecolorallocate($out, 255, 255, 255); imagefill($out, 0, 0, $white); }
    imagecopyresampled($out, $src, 0, 0, $cx, $cy, $ow, $oh, $cw, $chh);
    $ok = $useWebp ? imagewebp($out, $dest, 82) : imagejpeg($out, $dest, 82);
    imagedestroy($out);
    return (bool)$ok;
}
function image_load_any(string $path, int $type) {
    if ($type === IMAGETYPE_JPEG) return @imagecreatefromjpeg($path);
    if ($type === IMAGETYPE_PNG) return @imagecreatefrompng($path);
    if ($type === IMAGETYPE_GIF) return function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : null;
    if ($type === IMAGETYPE_WEBP) return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null;
    return null;
}
function process_image_upload(array $file, string $kind): array {
    $max = 25 * 1024 * 1024; // pedido nº 170: teto unico alto; a otimizacao deixa o arquivo leve
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return ['ok' => false, 'error' => 'A imagem passou do limite maximo do servidor (32 MB). Envie uma um pouco menor.'];
    if ($err !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'Falha no envio da imagem. Tente de novo.'];
    if (($file['size'] ?? 0) > $max) return ['ok' => false, 'error' => 'Imagem grande demais (máximo 25 MB).'];
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
        return ['ok' => false, 'error' => 'Arquivo inválido: envie uma imagem JPG, PNG, WebP ou GIF.'];
    }
    // Pedido nº 35: teto de dimensoes (anti imagem-bomba de descompressao).
    if ((int)$info[0] > 8000 || (int)$info[1] > 8000) {
        return ['ok' => false, 'error' => 'Imagem grande demais nas dimensões (máximo 8000px por lado).'];
    }
    if (!extension_loaded('gd')) return ['ok' => false, 'error' => 'Não foi possível processar essa imagem. Tente outra JPG, PNG, WebP ou GIF.'];
    $src = image_load_any($file['tmp_name'], (int)$info[2]);
    if (!$src) return ['ok' => false, 'error' => 'Não foi possível processar essa imagem. Tente outra JPG, PNG, WebP ou GIF.'];
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $ext = function_exists('imagewebp') ? 'webp' : 'jpg'; // nº 170: WebP quando possivel
    $name = $kind . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    $saved = image_reencode($src, imagesx($src), imagesy($src), $kind, $dest);
    imagedestroy($src);
    if (!$saved) { @unlink($dest); return ['ok' => false, 'error' => 'Não foi possível salvar a imagem. Tente de novo.']; }
    return ['ok' => true, 'path' => 'uploads/' . $name];
}

// Pedido nº 170: passada UNICA nas imagens pesadas que ja estao no site.
// Varre uploads/: arquivo local de grupo/banner maior que 60 KB, fora do
// tamanho maximo da sua caixa ou em JPG/PNG e re-encodado pra WebP leve
// no mesmo padrao do upload; as referencias no banco (foto/banner do
// grupo e banners da inicial) sao atualizadas pro novo caminho e o
// arquivo antigo sai. Idempotente: imagem ja otimizada nao entra de
// novo, entao rodar de novo nao muda nada. Retorna contadores.
function optimize_existing_images(int $limit = 20): array {
    $r = ['checados' => 0, 'otimizados' => 0, 'economia_kb' => 0];
    if (!extension_loaded('gd') || !function_exists('imagewebp')) return $r;
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) return $r;
    foreach (glob($dir . '/*') ?: [] as $f) {
        if ($r['checados'] >= $limit) break;
        if (!is_file($f)) continue;
        $base = basename($f);
        if (!preg_match('/^(photo|banner|homebanner|logo)-[a-f0-9]+\.(jpg|jpeg|png|webp)$/i', $base, $m)) continue;
        $kind = strtolower($m[1]); $extAntiga = strtolower($m[2]);
        $size = (int)@filesize($f);
        $info = @getimagesize($f);
        if (!$info) continue;
        [$tw, $th] = image_kind_box($kind);
        $pesada = $size > 60 * 1024 || (int)$info[0] > $tw || (int)$info[1] > $th || $extAntiga !== 'webp';
        if (!$pesada) continue;
        $r['checados']++;
        $src = image_load_any($f, (int)$info[2]);
        if (!$src) continue;
        $novoNome = pathinfo($base, PATHINFO_FILENAME) . '.webp';
        $novo = $dir . '/' . $novoNome;
        $tmp = $novo . '.tmp.webp';
        $ok = image_reencode($src, imagesx($src), imagesy($src), $kind, $tmp);
        imagedestroy($src);
        if (!$ok || !is_file($tmp)) { @unlink($tmp); continue; }
        // So troca se ficou menor (ou se mudou o formato pra WebP).
        if ((int)@filesize($tmp) >= $size && $extAntiga === 'webp') { @unlink($tmp); continue; }
        rename($tmp, $novo);
        $r['economia_kb'] += max(0, (int)round(($size - (int)@filesize($novo)) / 1024));
        if ($novoNome !== $base) {
            try {
                db()->prepare("UPDATE groups_whats SET photo_url = REPLACE(photo_url, ?, ?), banner_url = REPLACE(banner_url, ?, ?) WHERE photo_url LIKE ? OR banner_url LIKE ?")
                    ->execute(['uploads/' . $base, 'uploads/' . $novoNome, 'uploads/' . $base, 'uploads/' . $novoNome, '%uploads/' . $base, '%uploads/' . $base]);
                db()->prepare("UPDATE home_banners SET image_url = REPLACE(image_url, ?, ?) WHERE image_url LIKE ?")
                    ->execute(['uploads/' . $base, 'uploads/' . $novoNome, '%uploads/' . $base]);
            } catch (Throwable $e) { /* referencia antiga continua valida ate a proxima rodada */ }
            @unlink($f);
        }
        $r['otimizados']++;
    }
    return $r;
}

// ---------- Pedido nº 66: envio de e-mail DE VERDADE ----------
// Diagnostico (2026-12-22, DNS publico de achegrupo.store):
//   TXT  = "v=spf1 -all"  -> NENHUM servidor autorizado a enviar pelo
//          dominio: todo e-mail de @achegrupo.store reprova no SPF.
//   _dmarc = "v=DMARC1; p=reject" -> quem reprova em SPF/DKIM e REJEITADO.
//   Sem registro DKIM, sem MX util (MX "0 .") e sem caixa postal do
//   dominio. Resultado: o mail() antigo (so um From cru, sem envelope,
//   sem Message-ID/Date e sem autenticacao) era aceito localmente pelo
//   PHP ("enviado" falso do nº 51) e rejeitado/descartado pelo Gmail e
//   pelos demais provedores — por isso NENHUM e-mail chegava.
// Correcao neste codigo:
//   1) Se o config.php tiver SMTP autenticado (mail_smtp_host/user/pass,
//      ver config.example.php — caixa no-reply@achegrupo.store criada no
//      hPanel da Hostinger, que publica SPF/DKIM compativeis), o envio e
//      por SMTP autenticado (SSL/TLS), que e o caminho que PASSA em
//      SPF/DKIM/DMARC e chega na caixa de entrada.
//   2) Sem SMTP configurado, o mail() vai COMPLETO: envelope sender (-f),
//      From com nome codificado, Reply-To, Message-ID, Date, MIME e
//      assunto codificado em UTF-8 — e o resultado REAL fica gravado.
//   3) Nada de "enviado" falso: o retorno e o transporte e o motivo da
//      falha ficam em data/mail.log (sem corpo, sem link, sem token) e
//      as telas de redefinicao mostram erro quando o envio falha.
//   4) mail_dns_status() confere SPF/DKIM/DMARC/MX ao vivo e o admin
//      mostra o diagnostico + botao de e-mail de teste pro dono.
function mail_from_address(): string {
    $f = trim((string)(cfg()['mail_from'] ?? ''));
    return ($f !== '' && filter_var($f, FILTER_VALIDATE_EMAIL)) ? $f : 'no-reply@achegrupo.store';
}
function mail_from_name(): string {
    $n = trim((string)(cfg()['mail_from_name'] ?? ''));
    return $n !== '' ? $n : 'AcheLinks Grupos WhatsApp';
}
function mail_smtp_config(): array {
    $c = cfg();
    return [
        'host' => trim((string)($c['mail_smtp_host'] ?? '')),
        'port' => (int)($c['mail_smtp_port'] ?? 465),
        'user' => trim((string)($c['mail_smtp_user'] ?? '')),
        'pass' => (string)($c['mail_smtp_pass'] ?? ''),
        'secure' => strtolower(trim((string)($c['mail_smtp_secure'] ?? 'ssl'))), // ssl | tls | none
    ];
}
function mail_log(string $status, string $to, string $subject, string $detail = ''): void {
    $dir = __DIR__ . '/data'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $detail = trim(preg_replace('/\s+/', ' ', $detail));
    @file_put_contents($dir . '/mail.log', date('c') . " STATUS:$status TO:$to SUBJECT:$subject" . ($detail !== '' ? " DETAIL:" . mb_substr($detail, 0, 300) : '') . "\n", FILE_APPEND);
}
function mail_mime_encode(string $s): string {
    if (preg_match('/^[\x20-\x7E]*$/', $s)) return $s;
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}
function mail_build_headers(string $to, string $subject): array {
    $from = mail_from_address();
    $domain = substr(strrchr($from, '@') ?: '@achegrupo.store', 1);
    return [
        'From: ' . mail_mime_encode(mail_from_name()) . ' <' . $from . '>',
        'Reply-To: ' . $from,
        'To: ' . $to,
        'Subject: ' . mail_mime_encode($subject),
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: AcheLinks Grupos WhatsApp',
    ];
}
function mail_smtp_send(string $to, string $subject, string $body, array $smtp): array {
    $host = $smtp['host']; $port = $smtp['port'] > 0 ? $smtp['port'] : 465;
    $secure = in_array($smtp['secure'], ['ssl', 'tls', 'none'], true) ? $smtp['secure'] : 'ssl';
    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return [false, "conexao SMTP falhou: $errstr ($errno)"];
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 512)) !== false) {
            $data .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') break;
            if (strlen($line) < 4) break;
        }
        return $data;
    };
    $cmd = function (string $c, array $expect) use ($fp, $read): array {
        fwrite($fp, $c . "\r\n");
        $r = $read();
        return [in_array((int)substr($r, 0, 3), $expect, true), trim($r)];
    };
    $fail = function (string $why) use ($fp): array { @fwrite($fp, "QUIT\r\n"); fclose($fp); return [false, $why]; };
    $greet = $read();
    if ((int)substr($greet, 0, 3) !== 220) return $fail('saudacao SMTP inesperada: ' . trim($greet));
    $ehloHost = (string)($_SERVER['HTTP_HOST'] ?? 'achegrupo.store');
    [$ok, $r] = $cmd('EHLO ' . preg_replace('/[^a-z0-9.\-]/i', '', $ehloHost), [250]);
    if (!$ok) return $fail('EHLO recusado: ' . $r);
    if ($secure === 'tls') {
        [$ok, $r] = $cmd('STARTTLS', [220]);
        if (!$ok) return $fail('STARTTLS recusado: ' . $r);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return $fail('STARTTLS falhou ao ativar criptografia');
        [$ok, $r] = $cmd('EHLO ' . preg_replace('/[^a-z0-9.\-]/i', '', $ehloHost), [250]);
        if (!$ok) return $fail('EHLO pos-TLS recusado: ' . $r);
    }
    [$ok, $r] = $cmd('AUTH LOGIN', [334]);
    if (!$ok) return $fail('AUTH LOGIN recusado: ' . $r);
    [$ok, $r] = $cmd(base64_encode($smtp['user']), [334]);
    if (!$ok) return $fail('usuario SMTP recusado: ' . $r);
    [$ok, $r] = $cmd(base64_encode($smtp['pass']), [235]);
    if (!$ok) return $fail('senha SMTP recusada (conferir a caixa e a senha no config.php): ' . $r);
    $from = $smtp['user'] !== '' && filter_var($smtp['user'], FILTER_VALIDATE_EMAIL) ? $smtp['user'] : mail_from_address();
    [$ok, $r] = $cmd('MAIL FROM:<' . $from . '>', [250]);
    if (!$ok) return $fail('MAIL FROM recusado: ' . $r);
    [$ok, $r] = $cmd('RCPT TO:<' . $to . '>', [250, 251]);
    if (!$ok) return $fail('RCPT TO recusado: ' . $r);
    [$ok, $r] = $cmd('DATA', [354]);
    if (!$ok) return $fail('DATA recusado: ' . $r);
    $headers = mail_build_headers($to, $subject);
    // From da mensagem acompanha a conta autenticada (alinhamento DMARC).
    $headers[0] = 'From: ' . mail_mime_encode(mail_from_name()) . ' <' . $from . '>';
    $headers[1] = 'Reply-To: ' . $from;
    $msg = implode("\r\n", $headers) . "\r\n\r\n" . preg_replace('/^\./m', '..', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)));
    fwrite($fp, $msg . "\r\n.\r\n");
    $r = trim($read());
    if (!in_array((int)substr($r, 0, 3), [250], true)) return $fail('mensagem recusada pelo servidor de e-mail: ' . $r);
    @fwrite($fp, "QUIT\r\n"); fclose($fp);
    return [true, 'smtp ' . $host . ':' . $port . ' ' . $r];
}
function send_site_mail(string $to, string $subject, string $body): bool {
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) { mail_log('invalid_recipient', (string)$to, $subject); return false; }
    $smtp = mail_smtp_config();
    if ($smtp['host'] !== '' && $smtp['user'] !== '' && $smtp['pass'] !== '') {
        [$ok, $detail] = mail_smtp_send($to, $subject, $body, $smtp);
        mail_log($ok ? 'sent_smtp' : 'failed_smtp', $to, $subject, $detail);
        return $ok;
    }
    $from = mail_from_address();
    $headers = mail_build_headers($to, $subject);
    // mail_build_headers inclui To/Subject/Date/Message-ID; o mail() do PHP
    // recebe To/Subject a parte — aqui vao so os demais cabecalhos.
    $extra = [];
    foreach ($headers as $h) {
        if (preg_match('/^(From|Reply-To|MIME-Version|Content-Type|Content-Transfer-Encoding|X-Mailer):/', $h)) $extra[] = $h;
    }
    $ok = @mail($to, mail_mime_encode($subject), $body, implode("\r\n", $extra), '-f' . $from);
    $err = $ok ? '' : trim((string)(error_get_last()['message'] ?? 'mail() retornou false'));
    mail_log($ok ? 'sent_mail' : 'failed_mail', $to, $subject, $ok ? 'via mail() do servidor (sem SMTP autenticado configurado)' : $err);
    return (bool)$ok;
}
function notify_email(string $to, string $subject, string $body): bool {
    return send_site_mail($to, $subject, $body);
}
function mail_dns_status(): array {
    $domain = 'achegrupo.store';
    $txt = [];
    foreach ((array)(@dns_get_record($domain, DNS_TXT) ?: []) as $r) $txt[] = (string)($r['txt'] ?? (isset($r['entries']) ? implode('', (array)$r['entries']) : ''));
    $spf = '';
    foreach ($txt as $t) if (stripos($t, 'v=spf1') === 0) $spf = $t;
    $mx = (array)(@dns_get_record($domain, DNS_MX) ?: []);
    $dmarc = '';
    foreach ((array)(@dns_get_record('_dmarc.' . $domain, DNS_TXT) ?: []) as $r) $dmarc = (string)($r['txt'] ?? (isset($r['entries']) ? implode('', (array)$r['entries']) : $dmarc));
    $dkim = '';
    foreach (['default', 'dkim', 'hostinger', 'mail', 's1', 'selector1'] as $sel) {
        foreach ((array)(@dns_get_record($sel . '._domainkey.' . $domain, DNS_TXT) ?: []) as $r) {
            $dkimTxt = (string)($r['txt'] ?? (isset($r['entries']) ? implode('', (array)$r['entries']) : ''));
            if ($dkimTxt !== '') { $dkim = $sel . ': ' . $dkimTxt; break 2; }
        }
    }
    $issues = [];
    if ($spf === '' ) $issues[] = 'Sem registro SPF: provedores nao sabem quem pode enviar pelo dominio.';
    elseif (preg_match('/[~\-]all/', $spf)) $issues[] = 'SPF atual ("' . $spf . '") NAO autoriza nenhum servidor: todo e-mail do dominio reprova no SPF. Ativar o e-mail da Hostinger (ou incluir o servidor de envio no SPF) corrige.';
    if ($dkim === '') $issues[] = 'Sem DKIM publicado: ative o DKIM da caixa de e-mail no hPanel da Hostinger.';
    if ($mx === [] || (($mx[0]['target'] ?? '') === '.' )) $issues[] = 'MX vazio/nulo: o dominio nao tem servico de e-mail ativo. Crie a caixa no-reply@achegrupo.store no hPanel (E-mails) — a Hostinger publica MX/SPF/DKIM.';
    if (stripos($dmarc, 'p=reject') !== false && ($dkim === '' || preg_match('/[~\-]all/', $spf))) $issues[] = 'DMARC esta em p=reject: enquanto SPF/DKIM nao passarem, o e-mail e REJEITADO (nem na caixa de spam ele fica).';
    $smtp = mail_smtp_config();
    $transport = ($smtp['host'] !== '' && $smtp['user'] !== '' && $smtp['pass'] !== '')
        ? 'SMTP autenticado (' . $smtp['host'] . ':' . $smtp['port'] . ', usuario ' . $smtp['user'] . ')'
        : 'mail() do servidor, SEM SMTP autenticado configurado no config.php';
    return ['spf' => $spf, 'dkim' => $dkim, 'dmarc' => $dmarc, 'mx_count' => count($mx), 'issues' => $issues, 'transport' => $transport];
}
// Tokens de redefinicao da CONTA (pedido nº 66): uso unico, validade 1h,
// guardados so como hash — mesmo padrao da redefinicao do admin (nº 34).
function user_create_reset_token(int $userId): string {
    try { db()->exec("CREATE TABLE IF NOT EXISTS user_reset_tokens (token_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, expires INTEGER NOT NULL DEFAULT 0)"); } catch (Throwable $e) {}
    db()->prepare("DELETE FROM user_reset_tokens WHERE user_id = ?")->execute([$userId]);
    $raw = bin2hex(random_bytes(32));
    db()->prepare("INSERT INTO user_reset_tokens (token_hash, user_id, expires) VALUES (?,?,?)")
        ->execute([hash('sha256', $raw), $userId, time() + 3600]);
    return $raw;
}
function user_reset_token_user(string $raw): ?array {
    if ($raw === '') return null;
    $st = db()->prepare("SELECT u.* FROM user_reset_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.expires > ?");
    $st->execute([hash('sha256', $raw), time()]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}
function user_clear_reset_token(string $raw): void {
    try { db()->prepare("DELETE FROM user_reset_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]); } catch (Throwable $e) {}
}

function categories(): array {
    // Pedido nº 135: +26 categorias aprovadas pelo dono em 2026-12-23
    // (44 no total). As 18 originais NAO mudam de nome nem de ordem e o
    // 'Adulto 18+' segue por ultimo nesta lista (no carrossel da inicial
    // ele mantem a posicao combinada do nº 54). Duplicadas de Namoro e
    // de Vendas NAO entram, como o dono decidiu.
    return ['Figurinhas','Amizade','Namoro','Vagas de Emprego','Promoções e Cupons','Achadinhos',
        'Vendas','Esportes','Futebol','Jogos','Tecnologia','Música','Filmes e Séries',
        'Educação e Cursos','Academia e Fitness','Cidades','Divulgação',
        'Desenhos','Memes e Zoeira','Carros e Motos','Concursos','Emagrecimento','Eventos',
        'Fãs','Frases e Mensagens','Imobiliária','Investimentos','Links','Moda e Beleza',
        'Negócios','Notícias','Outros','Pets e Animais','Política','Profissões','Receitas',
        'Redes Sociais','Religião','Shitpost','TV','Viagem e Turismo','Vídeos','Ganhar Dinheiro',
        'Adulto 18+'];
}


// ---------- Agente de SEO (rodada 2026-12-22) ----------
function site_base(): string {
    $u = trim((string)(cfg()['site_url'] ?? ''));
    // Correcao SEO: config de exemplo (example.com) ou ausente nao pode vazar
    // para canonical, sitemap e CSS. Nesse caso usa o dominio real do pedido.
    if ($u === '' || str_contains($u, 'example.com')) {
        $host = $_SERVER['HTTP_HOST'] ?? 'gruposwhatsapp.achelinks.com.br';
        $u = 'https://' . preg_replace('/[^a-z0-9.\-:]/i', '', $host);
    }
    return rtrim($u, '/');
}
function slugify(string $t): string {
    $t = mb_strtolower(trim($t));
    $map = ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','+'=>'mais'];
    $t = strtr($t,$map);
    $t = preg_replace('/[^a-z0-9]+/','-', $t);
    return trim($t,'-');
}
function category_from_slug(string $slug): ?string { foreach(categories() as $c){ if(slugify($c)===$slug) return $c; } return null; }
function category_url(string $c): string { return site_base().'/categoria/'.slugify($c).'/'; }
function group_url(array $g): string { return site_base().'/grupo/'.(int)$g['id'].'-'.slugify($g['name']).'/'; }
function category_seo(string $c): array {
    $d = [
     'Figurinhas'=>['Grupos de WhatsApp de Figurinhas: baixe e troque figurinhas todo dia','figurinhas novas para WhatsApp, pacotes de stickers, memes e figurinhas animadas para baixar, trocar e colecionar'],
     'Amizade'=>['Grupos de WhatsApp de Amizade: conheça gente nova e faça amigos','grupos de amizade no WhatsApp para conversar, conhecer pessoas de todo o Brasil e fazer novas amizades todos os dias'],
     'Namoro'=>['Grupos de WhatsApp de Namoro: encontre solteiros e solteiras','grupos de namoro e paquera no WhatsApp para conhecer solteiros, conversar e quem sabe encontrar um relacionamento'],
     'Vagas de Emprego'=>['Grupos de WhatsApp de Vagas de Emprego: vagas novas todo dia','vagas de emprego divulgadas em grupos de WhatsApp: oportunidades, concursos, trabalho remoto e vagas na sua cidade'],
     'Promoções e Cupons'=>['Grupos de WhatsApp de Promoções e Cupons: ofertas e desconto','promoções, cupons de desconto e achadinhos em grupos de WhatsApp: ofertas da Shopee, Amazon e lojas com preço baixo'],
     'Achadinhos'=>['Grupos de WhatsApp de Achadinhos: produtos baratos e ofertas','achadinhos da internet em grupos de WhatsApp: produtos úteis, baratos e em oferta, selecionados todos os dias'],
     'Vendas'=>['Grupos de WhatsApp de Vendas: compre, venda e desapegue','grupos de vendas no WhatsApp para comprar, vender, desapegar e anunciar produtos na sua região'],
     'Esportes'=>['Grupos de WhatsApp de Esportes: notícias, jogos e debate','grupos de esportes no WhatsApp: notícias, resultados, debates e tudo sobre o seu esporte favorito'],
     'Futebol'=>['Grupos de WhatsApp de Futebol: torcidas, notícias e resenha','grupos de futebol no WhatsApp: torcidas, notícias do seu time, resultados, memes e resenha da rodada'],
     'Jogos'=>['Grupos de WhatsApp de Jogos: games, dicas e squads','grupos de jogos no WhatsApp para gamers: dicas, notícias, squads, trocas e conversa sobre games'],
     'Tecnologia'=>['Grupos de WhatsApp de Tecnologia: notícias, dicas e ofertas tech','grupos de tecnologia no WhatsApp: notícias, dicas de celular e informática, ofertas tech e suporte'],
     'Música'=>['Grupos de WhatsApp de Música: lançamentos, fãs e playlists','grupos de música no WhatsApp: lançamentos, playlists, fãs e conversa sobre seus artistas favoritos'],
     'Filmes e Séries'=>['Grupos de WhatsApp de Filmes e Séries: dicas e lançamentos','grupos de filmes e séries no WhatsApp: dicas do que assistir, lançamentos, debates e indicações sem spoiler combinado'],
     'Educação e Cursos'=>['Grupos de WhatsApp de Educação e Cursos: estudar junto','grupos de educação e cursos no WhatsApp: estudos, concursos, ENEM, cursos gratuitos e material compartilhado'],
     'Academia e Fitness'=>['Grupos de WhatsApp de Academia e Fitness: treino e dieta','grupos de academia e fitness no WhatsApp: treinos, dieta, motivação e evolução com quem treina todo dia'],
     'Cidades'=>['Grupos de WhatsApp de Cidades: notícias e vizinhos da sua cidade','grupos de WhatsApp da sua cidade: notícias locais, classificados, avisos e conversa entre moradores'],
     'Divulgação'=>['Grupos de WhatsApp de Divulgação: divulgue e ganhe membros','grupos de divulgação no WhatsApp para trocar divulgação, ganhar membros e crescer seu grupo'],
     'Desenhos'=>['Grupos de WhatsApp de Desenhos: desenhar, colorir e compartilhar arte','grupos de desenhos no WhatsApp para quem desenha, colore e compartilha arte, dicas e desafios de desenho'],
     'Memes e Zoeira'=>['Grupos de WhatsApp de Memes e Zoeira: humor todo dia','grupos de memes e zoeira no WhatsApp: memes novos, humor, resenha e figurinhas engraçadas todo dia'],
     'Carros e Motos'=>['Grupos de WhatsApp de Carros e Motos: dicas, peças e encontros','grupos de carros e motos no WhatsApp: dicas de mecânica, peças, compra e venda de veículos e encontros'],
     'Concursos'=>['Grupos de WhatsApp de Concursos: editais, estudos e aprovados','grupos de concursos no WhatsApp: editais, material de estudo, simulados e conversa entre concurseiros'],
     'Emagrecimento'=>['Grupos de WhatsApp de Emagrecimento: apoio, dieta e evolução','grupos de emagrecimento no WhatsApp: apoio mútuo, dieta, reeducação alimentar e evolução com quem tem o mesmo objetivo'],
     'Eventos'=>['Grupos de WhatsApp de Eventos: festas, shows e encontros','grupos de eventos no WhatsApp: festas, shows, encontros e rolês na sua cidade, com divulgação e organização'],
     'Fãs'=>['Grupos de WhatsApp de Fãs: fandoms, artistas e ídolos','grupos de fãs no WhatsApp: fandoms de artistas, bandas, séries e ídolos, com notícias e conversa entre fãs'],
     'Frases e Mensagens'=>['Grupos de WhatsApp de Frases e Mensagens: bom dia e motivação','grupos de frases e mensagens no WhatsApp: mensagens de bom dia, boa noite, motivação e frases para compartilhar'],
     'Imobiliária'=>['Grupos de WhatsApp de Imobiliária: aluguel, compra e venda de imóveis','grupos de imobiliária no WhatsApp: casas e apartamentos para alugar, comprar e vender, direto com corretores e donos'],
     'Investimentos'=>['Grupos de WhatsApp de Investimentos: bolsa, renda e educação financeira','grupos de investimentos no WhatsApp para educação financeira, bolsa, renda fixa e conversa entre investidores (sem promessa de lucro garantido)'],
     'Links'=>['Grupos de WhatsApp de Links: troca e divulgação de links de grupos','grupos de links no WhatsApp para trocar e divulgar links de grupos e canais de todos os temas'],
     'Moda e Beleza'=>['Grupos de WhatsApp de Moda e Beleza: looks, maquiagem e dicas','grupos de moda e beleza no WhatsApp: looks, maquiagem, cabelo, unhas, achadinhos de beleza e dicas'],
     'Negócios'=>['Grupos de WhatsApp de Negócios: empreendedorismo e parcerias','grupos de negócios no WhatsApp: empreendedorismo, vendas, parcerias e networking entre empreendedores'],
     'Notícias'=>['Grupos de WhatsApp de Notícias: notícias do Brasil e da sua cidade','grupos de notícias no WhatsApp: notícias do Brasil, da sua cidade e do mundo, atualizadas todo dia'],
     'Outros'=>['Grupos de WhatsApp de Outros temas: encontre de tudo','grupos de WhatsApp de outros temas que não se encaixam nas demais categorias do AcheLinks Grupos WhatsApp'],
     'Pets e Animais'=>['Grupos de WhatsApp de Pets e Animais: cuidados, adoção e fofura','grupos de pets e animais no WhatsApp: cuidados com cachorro e gato, adoção responsável, dicas de veterinário e muita fofura'],
     'Política'=>['Grupos de WhatsApp de Política: notícias e debate com respeito','grupos de política no WhatsApp: notícias, debate e conversa sobre política com respeito entre os membros'],
     'Profissões'=>['Grupos de WhatsApp de Profissões: vagas, dicas e colegas de área','grupos de profissões no WhatsApp: colegas da mesma profissão trocando dicas, vagas, cursos e experiência'],
     'Receitas'=>['Grupos de WhatsApp de Receitas: receitas fáceis todo dia','grupos de receitas no WhatsApp: receitas fáceis, bolo, airfryer, marmita e dicas de cozinha todo dia'],
     'Redes Sociais'=>['Grupos de WhatsApp de Redes Sociais: crescimento e engajamento','grupos de redes sociais no WhatsApp: crescimento no Instagram, TikTok e outras redes, engajamento e troca de dicas'],
     'Religião'=>['Grupos de WhatsApp de Religião: fé, oração e estudo','grupos de religião no WhatsApp: fé, oração, estudo bíblico e mensagens de reflexão com respeito a todas as crenças'],
     'Shitpost'=>['Grupos de WhatsApp de Shitpost: humor aleatório e memes','grupos de shitpost no WhatsApp: humor aleatório, memes sem sentido e zoeira sem limite de tema'],
     'TV'=>['Grupos de WhatsApp de TV: novelas, reality e programas','grupos de TV no WhatsApp: novelas, reality shows, programas de TV, audiência e comentários ao vivo'],
     'Viagem e Turismo'=>['Grupos de WhatsApp de Viagem e Turismo: destinos, dicas e promoções','grupos de viagem e turismo no WhatsApp: destinos, dicas de viagem, passagens e pacotes em promoção e roteiros'],
     'Vídeos'=>['Grupos de WhatsApp de Vídeos: vídeos engraçados e virais','grupos de vídeos no WhatsApp: vídeos engraçados, virais e interessantes para assistir e compartilhar'],
     'Ganhar Dinheiro'=>['Grupos de WhatsApp de Ganhar Dinheiro: renda extra com segurança','grupos de ganhar dinheiro no WhatsApp sobre renda extra e trabalho honesto — sem golpe, sem dinheiro fácil e sem promessa de lucro garantido, que são bloqueados no AcheLinks Grupos WhatsApp'],
     'Adulto 18+'=>['Grupos de WhatsApp Adulto 18+: área separada para maiores','área adulto 18+ do AcheLinks Grupos WhatsApp, separada e com confirmação de maioridade, para grupos destinados só a maiores de 18 anos'],
    ];
    [$title,$kw] = $d[$c] ?? ["Grupos de WhatsApp de $c: encontre e entre agora","grupos de WhatsApp de ".mb_strtolower($c)." para entrar pelo link oficial de convite"];
    return ['title'=>$title,
      // Pedido nº 175 (SEO 100%): descricao da categoria dentro do limite
      // que o Google exibe (~160 caracteres) — a versao anterior passava
      // de 230 e era cortada na busca. As palavras-chave seguem no titulo,
      // no H1 e no texto 'intro' da pagina.
      'description'=>"Encontre grupos de WhatsApp de $c com link verificado: entre em 1 clique pelo convite oficial ou divulgue o seu grupo grátis no AcheLinks Grupos WhatsApp.",
      'intro'=>"Nesta página você encontra os grupos de WhatsApp de $c publicados no AcheLinks Grupos WhatsApp. Cada grupo mostra o selo de link funcionando, pra você entrar com confiança pelo convite oficial. Toque em Entrar para abrir o convite oficial no WhatsApp. Tem um grupo de $c? Divulgue grátis e alcance quem está procurando exatamente esse tema."];
}
function guides(): array {
 return [
  'como-entrar-em-grupo-de-whatsapp'=>['Como entrar em um grupo de WhatsApp pelo link de convite','Aprenda como entrar em grupo de WhatsApp pelo link: passo a passo no celular, o que fazer quando o link não funciona e como sair de um grupo.','<h2>Passo a passo para entrar pelo link</h2><p>1. Encontre o grupo que você quer no AcheLinks Grupos WhatsApp, usando a busca ou as categorias. 2. Toque em <strong>Entrar</strong>: você é levado ao link oficial de convite (chat.whatsapp.com). 3. Na tela do WhatsApp, toque em <strong>Entrar no grupo</strong>. Pronto: você já é membro e pode ler as regras fixadas.</p><h2>O link não funcionou. E agora?</h2><p>Links podem ser revogados pelo dono do grupo, expirar ou o grupo pode lotar (máximo de 1.024 membros). No AcheLinks Grupos WhatsApp cada grupo mostra o selo <strong>Link funcionando</strong> com a data da última verificação, e você pode avisar na página do grupo se o link falhar: o dono é notificado e o selo é atualizado sozinho.</p><h2>Como sair de um grupo</h2><p>Abra a conversa do grupo no WhatsApp, toque no nome do grupo no topo e depois em <strong>Sair do grupo</strong>. Você pode sair a qualquer momento, sem avisar ninguém além do registro na conversa.</p>'],
  'como-divulgar-grupo-de-whatsapp'=>['Como divulgar seu grupo de WhatsApp e ganhar membros','Divulgue seu grupo de WhatsApp grátis no AcheLinks Grupos WhatsApp: como cadastrar, usar o banner e destacar o grupo para ganhar membros mais rápido.','<h2>Divulgar grátis em 2 etapas</h2><p>No AcheLinks Grupos WhatsApp, quem divulga cria uma conta grátis e cadastra o grupo: cola o link de convite oficial (o site busca nome e foto sozinho), envia o <strong>banner do grupo</strong> (opcional — imagem horizontal 2:1), escolhe a categoria e escreve a descrição com objetivo e regras.</p><h2>Seu grupo no ar grátis, sem prazo de 24 horas</h2><p>Cadastrado, seu grupo já aparece nas listas, na busca e na categoria do AcheLinks Grupos WhatsApp, ganha visibilidade pra quem procura exatamente esse tema e fica no ar grátis, sem sair do ar em 24 horas. Conteúdo adulto fica só na área 18+.</p><h2>Por que destacar no AcheLinks Grupos WhatsApp?</h2><p>1) <strong>Sem anúncios atrapalhando:</strong> este site não é cheio de propaganda — navegação limpa e rápida, e as pessoas preferem usar aqui.</p><p>2) <strong>Visibilidade:</strong> quem destaca aparece primeiro — na home e no topo das categorias e da busca.</p><p>3) <strong>Pessoas reais:</strong> público de verdade procurando grupo, só com grupos de verdade, num ambiente limpo e organizado.</p><h2>Quer aparecer primeiro?</h2><p>Só depois dos benefícios, os planos: com o destaque pago (Pix aqui no site, com ativação automática), seu grupo fica Premium pelo prazo do plano escolhido — carrossel Premium, topo da busca, da categoria e dos relacionados, com selo dourado. Acabou o destaque, ele continua no ar como grupo normal.</p>'],
  'como-criar-grupo-de-whatsapp'=>['Como criar um grupo de WhatsApp: passo a passo completo','Como criar grupo no WhatsApp passo a passo: criar, colocar foto e descrição, gerar o link de convite, definir admins e regras para o grupo crescer organizado.','<h2>Criando o grupo</h2><p>No WhatsApp, toque em nova conversa &gt; <strong>Novo grupo</strong>, escolha pelo menos um contato, defina o nome (até 100 caracteres), a foto e a descrição. Depois, em Dados do grupo &gt; Convidar via link, gere o <strong>link de convite</strong>: é esse link (chat.whatsapp.com/...) que você divulga no AcheLinks Grupos WhatsApp.</p><h2>Regras que evitam bagunça</h2><p>Grupos que crescem têm regras claras desde o primeiro dia: proibido spam e links fora do tema, nada de conteúdo adulto fora de grupos 18+, respeito nas discussões e horários para divulgação, se houver. Escreva as regras na descrição: o AcheLinks Grupos WhatsApp mostra as regras na página do seu grupo.</p><h2>Depois de criar, divulgue</h2><p>Grupo novo sem divulgação não ganha membros sozinho. Cadastre o link no AcheLinks Grupos WhatsApp na categoria certa, com banner e descrição completa: é assim que quem pesquisa o tema no Google encontra o seu grupo.</p>'],
  'seguranca-em-grupos-de-whatsapp'=>['Segurança em grupos de WhatsApp: como não cair em golpe','Dicas de segurança para grupos de WhatsApp: reconheça golpes de Pix, links falsos e promoções impossíveis, proteja seu número e denuncie grupos suspeitos.','<h2>Sinais de golpe</h2><p>Desconfie de promessa de dinheiro fácil, Pix em dobro, lucro garantido, promoção boa demais e pedido de código de verificação do WhatsApp. Nenhuma empresa séria pede sua senha ou código por mensagem.</p><h2>Proteja sua conta</h2><p>Ative a <strong>confirmação em duas etapas</strong> do WhatsApp (Ajustes &gt; Conta), limite quem vê sua foto de perfil e não compartilhe documentos ou dados bancários em grupos com desconhecidos.</p><h2>No AcheLinks Grupos WhatsApp</h2><p>Aqui cada grupo mostra o selo de link funcionando e qualquer visitante pode <strong>denunciar</strong> um grupo na página dele. Conteúdo adulto fica em área separada 18+.</p>'],
 'grupos-de-whatsapp-de-figurinhas'=>['Grupos de WhatsApp de figurinhas: como encontrar, baixar e trocar stickers','Encontre grupos de WhatsApp de figurinhas: pacotes de stickers, figurinhas animadas e memes para baixar e trocar, com links verificados no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de figurinhas no AcheLinks Grupos WhatsApp</h2><p>Para encontrar grupos de figurinhas, abra a categoria Figurinhas do AcheLinks Grupos WhatsApp e escolha um grupo com o tema que você procura, como figurinhas engraçadas, figurinhas animadas ou memes.</p><h2>Como baixar pacotes de stickers</h2><p>Ao entrar no grupo, veja as mensagens fixadas e os pacotes de stickers compartilhados pelos membros. Toque no pacote para adicionar as figurinhas ao seu WhatsApp e baixar os stickers que você gostou.</p><h2>Como trocar figurinhas com outros membros</h2><p>Troque figurinhas com outros membros enviando seus pacotes e pedindo os que faltam na sua coleção. Respeite as regras do grupo, não envie spam e não compartilhe figurinhas ofensivas.</p>'],
     'grupos-de-whatsapp-de-vagas-de-emprego'=>['Grupos de WhatsApp de vagas de emprego: como encontrar vagas todo dia','Grupos de WhatsApp de vagas de emprego com oportunidades novas todo dia: como encontrar, entrar com segurança e não cair em golpe de vaga falsa.','<h2>Como encontrar vagas de emprego no AcheLinks Grupos WhatsApp</h2><p>Para encontrar vagas, abra a categoria Vagas de Emprego do AcheLinks Grupos WhatsApp e escolha um grupo da sua cidade ou de vagas remotas. Novos grupos com vagas aparecem todo dia.</p><h2>Tipos de vagas nos grupos</h2><p>Nos grupos você encontra vagas de emprego remoto, vagas na sua cidade, vagas temporárias e concursos. Leia a descrição da vaga, veja os requisitos e candidate-se somente pelos canais oficiais da empresa.</p><h2>Alerta de segurança: vaga de verdade nunca cobra taxa</h2><p>Desconfie de qualquer vaga que pede pagamento para liberar a entrevista ou o emprego. Emprego de verdade nunca cobra taxa nem pede Pix para liberar vaga. Nunca envie dinheiro, senhas ou códigos de verificação para desconhecidos.</p>'],
     'grupos-de-whatsapp-de-promocoes-e-cupons'=>['Grupos de WhatsApp de promoções e cupons: como encontrar ofertas todo dia','Encontre grupos de WhatsApp de promoções e cupons: ofertas, achadinhos e cupons de desconto da Shopee, Amazon e outras lojas, com link verificado.','<h2>Como encontrar grupos de promoções e cupons no AcheLinks Grupos WhatsApp</h2><p>Para encontrar ofertas, abra a categoria <a href="' . category_url('Promoções e Cupons') . '">Promoções e Cupons</a> do AcheLinks Grupos WhatsApp e escolha um grupo com o tema que você procura, como ofertas da Shopee, da Amazon ou de lojas da sua cidade. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>Que tipo de oferta aparece nos grupos</h2><p>Nos grupos você encontra promoções relâmpago, cupons de desconto, achadinhos com preço baixo e avisos de queda de preço. Oferta boa acaba rápido: compare o preço final na página oficial da loja, já com frete, antes de comprar, e confira a validade do cupom — muitos têm prazo curto ou quantidade limitada.</p><h2>Como aproveitar cupom sem cair em golpe</h2><p>Cupom de verdade é aplicado no carrinho ou no checkout do site ou aplicativo oficial da loja, nunca por Pix para desconhecido. Desconfie de promoção boa demais, de pedido de senha ou código de verificação e de link que leva para página parecida com a da loja: confira o endereço antes de pagar. Achou um grupo suspeito? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
     'grupos-de-whatsapp-de-futebol'=>['Grupos de WhatsApp de futebol: como encontrar torcidas, notícias e resenha','Encontre grupos de WhatsApp de futebol: torcidas, notícias do seu time, resultados e resenha da rodada, com links verificados no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de futebol no AcheLinks Grupos WhatsApp</h2><p>Para encontrar grupos de futebol, abra a categoria <a href="' . category_url('Futebol') . '">Futebol</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu time ou de futebol em geral. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de futebol</h2><p>Nos grupos você encontra notícias do seu time, escalações, resultados e tabela, memes e a resenha antes e depois dos jogos. Cada grupo tem suas regras: respeite a torcida rival, evite spam e links fora do tema e siga o combinado sobre spoilers de jogos.</p><h2>Futebol é resenha, não aposta</h2><p>Os grupos de futebol do AcheLinks Grupos WhatsApp são para torcer, debater e acompanhar o time. Grupos de casa de aposta, palpites pagos e promessa de lucro com jogo são bloqueados no AcheLinks Grupos WhatsApp e não entram no ar: desconfie de quem promete ganho garantido com aposta e nunca envie dinheiro para liberar palpite ou prêmio.</p>'],
      'grupos-de-whatsapp-de-namoro'=>['Grupos de WhatsApp de namoro: como conhecer solteiros e solteiras','Encontre grupos de WhatsApp de namoro: conheça solteiros e solteiras, converse, paquere e comece um relacionamento, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de namoro no AcheLinks Grupos WhatsApp</h2><p>Para conhecer gente nova, abra a categoria <a href="' . category_url('Namoro') . '">Namoro</a> do AcheLinks Grupos WhatsApp e escolha um grupo com o perfil que combina com você, como namoro na sua cidade, solteiros e solteiras ou paquera. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>Como conversar e paquerar com respeito</h2><p>Entre, leia a descrição e as regras fixadas, apresente-se com educação e puxe conversa sobre interesses em comum. Respeito é a regra número um: sem insistência depois de um não, sem flood de mensagens e sem expor prints ou conversas de ninguém. Quem trata bem se destaca naturalmente.</p><h2>Segurança ao conhecer alguém online</h2><p>Nunca compartilhe endereço, documentos, dados bancários ou códigos de verificação, desconfie de pedido de Pix, de presente caro ou de promessa boa demais e só marque encontro em lugar público, avisando alguém de confiança. Menores de idade não entram em grupos de namoro. Achou golpe, spam ou perfil falso? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
      'grupos-de-whatsapp-de-jogos'=>['Grupos de WhatsApp de jogos: como encontrar squads, dicas e novidades','Encontre grupos de WhatsApp de jogos: squads, dicas, novidades de games, trocas e conversa com outros gamers, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de jogos no AcheLinks Grupos WhatsApp</h2><p>Para jogar junto, abra a categoria <a href="' . category_url('Jogos') . '">Jogos</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu jogo ou plataforma, como Free Fire, Roblox, Minecraft, FIFA ou jogos de celular e PC. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de jogos</h2><p>Nos grupos você encontra squads e times para jogar junto, dicas e estratégias, novidades e lançamentos, trocas de itens dentro das regras de cada jogo e conversa com quem joga o mesmo que você. Cada grupo tem suas regras: respeite os outros jogadores, evite spam e links fora do tema.</p><h2>Jogue limpo: sem golpe e sem aposta</h2><p>Desconfie de quem vende conta, diamante ou item por Pix fora das plataformas oficiais, pede sua senha ou código de verificação ou promete lucro com jogo. Grupos de casa de aposta e de dinheiro fácil são bloqueados no AcheLinks Grupos WhatsApp. Achou algo suspeito? Denuncie na página do grupo.</p>'],
      'grupos-de-whatsapp-de-amizade'=>['Grupos de WhatsApp de amizade: como conhecer gente nova e fazer amigos','Encontre grupos de WhatsApp de amizade: conheça gente nova, faça amigos e converse sobre os seus temas favoritos, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de amizade no AcheLinks Grupos WhatsApp</h2><p>Para conhecer gente nova, abra a categoria <a href="' . category_url('Amizade') . '">Amizade</a> do AcheLinks Grupos WhatsApp e escolha um grupo com o tema que combina com você, como amizade na sua cidade, amizade para conversar ou grupos por interesse em comum. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>Como se apresentar e fazer amigos de verdade</h2><p>Entre, leia a descrição e as regras fixadas, apresente-se com educação e participe das conversas sem floodar figurinhas nem links. Amizade boa nasce de conversa constante: comente, responda e respeite o ritmo do grupo.</p><h2>Segurança ao conhecer gente nova</h2><p>Nunca compartilhe endereço, documentos, dados bancários ou códigos de verificação com desconhecidos, desconfie de pedido de Pix e de promessa boa demais e nunca marque encontro sem avisar alguém de confiança. Grupo com golpe, spam ou conteúdo adulto fora da área 18+ é bloqueado no AcheLinks Grupos WhatsApp: achou algo errado, denuncie na página do grupo.</p>'],
      'grupos-de-whatsapp-de-tecnologia'=>['Grupos de WhatsApp de tecnologia: como encontrar dicas, notícias e suporte','Encontre grupos de WhatsApp de tecnologia: notícias, dicas de celular e informática, ofertas tech e suporte, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de tecnologia no AcheLinks Grupos WhatsApp</h2><p>Para acompanhar tecnologia, abra a categoria <a href="' . category_url('Tecnologia') . '">Tecnologia</a> do AcheLinks Grupos WhatsApp e escolha um grupo com o tema que combina com você, como dicas de celular, informática, Android, iPhone, inteligência artificial ou ofertas tech. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de tecnologia</h2><p>Nos grupos você encontra notícias e lançamentos, dicas de aplicativos e configurações, ajuda com problemas de celular e computador, comparativos antes de comprar e avisos de ofertas de eletrônicos. Cada grupo tem suas regras: respeite quem está aprendendo, evite spam e links fora do tema e confirme a fonte antes de repassar notícia.</p><h2>Tecnologia sem golpe: confira antes de clicar</h2><p>Desconfie de link que promete celular grátis, Pix em dobro, aplicativo que paga para assistir vídeo ou suporte que pede senha, código de verificação ou pagamento antecipado por Pix. Suporte oficial nunca pede sua senha do WhatsApp nem código por mensagem. Achou grupo suspeito ou link falso? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
            'grupos-de-whatsapp-de-musica'=>['Grupos de WhatsApp de música: como encontrar fãs, novidades e playlists','Encontre grupos de WhatsApp de música: sertanejo, funk, gospel, rock e MPB, novidades, playlists e conversa com fãs, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de música no AcheLinks Grupos WhatsApp</h2><p>Para ouvir e conversar sobre música, abra a categoria <a href="' . category_url('Música') . '">Música</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu estilo, como sertanejo, funk, gospel, rock, MPB ou grupos de um artista específico. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de música</h2><p>Nos grupos você encontra lançamentos e novidades, playlists e indicações de músicas e shows, conversa entre fãs, pedidos de música e troca de áudios e clipes dentro das regras de cada grupo. Cada grupo tem suas regras: respeite quem tem gosto diferente, evite spam e links fora do tema e nada de flood de áudio.</p><h2>Música sem golpe: cuidado com download falso</h2><p>Desconfie de link que promete baixar música ou aplicativo de streaming grátis pedindo senha, código de verificação ou pagamento por Pix: prefira os aplicativos oficiais de música. Grupo que vende ingresso falso ou cobra por playlist é golpe. Achou algo suspeito? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
      'grupos-de-whatsapp-de-educacao-e-cursos'=>['Grupos de WhatsApp de educação e cursos: como estudar com ajuda todo dia','Encontre grupos de WhatsApp de educação e cursos: estudos, ENEM, concursos, cursos gratuitos e ajuda com matérias, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de educação e cursos no AcheLinks Grupos WhatsApp</h2><p>Para estudar com ajuda, abra a categoria <a href="' . category_url('Educação e Cursos') . '">Educação e Cursos</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu objetivo, como ENEM, concursos, idiomas, reforço de matemática ou cursos gratuitos. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de estudos</h2><p>Nos grupos você encontra colegas com o mesmo objetivo, tira-dúvidas de matérias, materiais e resumos compartilhados, cronogramas de estudo, avisos de inscrição de cursos e provas e motivação para manter a rotina. Cada grupo tem suas regras: respeite quem está aprendendo, evite spam e links fora do tema e confirme a fonte do material antes de estudar por ele.</p><h2>Curso de verdade não pede Pix para liberar certificado</h2><p>Desconfie de curso que promete diploma rápido, certificado garantido sem estudar ou que pede pagamento por Pix para liberar vaga gratuita. Curso sério tem página oficial, conteúdo programático e canal de suporte. Nunca compartilhe documentos, senha ou código de verificação em grupo. Achou golpe ou spam? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
      'grupos-de-whatsapp-de-academia-e-fitness'=>['Grupos de WhatsApp de academia e fitness: como treinar com companhia e constância','Encontre grupos de WhatsApp de academia e fitness: treino, musculação, corrida, dieta e motivação para não desistir, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de academia e fitness no AcheLinks Grupos WhatsApp</h2><p>Para treinar com companhia, abra a categoria <a href="' . category_url('Academia e Fitness') . '">Academia e Fitness</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu foco, como musculação, corrida, funcional, emagrecimento ou treino em casa. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de treino</h2><p>Nos grupos você encontra fichas e dicas de treino, parceiros de academia da sua cidade, desafios de constância, receitas e ideias de alimentação e motivação nos dias difíceis. Cada grupo tem suas regras: respeite o nível de cada um, evite spam e links fora do tema e nada de vender produto sem permissão dos admins.</p><h2>Saúde não é milagre: cuidado com promessa falsa</h2><p>Desconfie de quem promete emagrecer muitos quilos em poucos dias, vende suplemento ou remédio milagroso por Pix ou passa dieta e treino como se fosse receita médica. Resultado vem de constância, e orientação de treino e alimentação de verdade é com profissional de educação física e nutricionista. Achou grupo vendendo promessa falsa? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
'grupos-de-whatsapp-de-filmes-e-series'=>['Grupos de WhatsApp de filmes e séries: como encontrar dicas e lançamentos','Encontre grupos de WhatsApp de filmes e séries: dicas do que assistir, lançamentos, debates e indicações, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de filmes e séries no AcheLinks Grupos WhatsApp</h2><p>Para descobrir o que assistir, abra a categoria <a href="' . category_url('Filmes e Séries') . '">Filmes e Séries</a> do AcheLinks Grupos WhatsApp e escolha um grupo do seu streaming ou gênero favorito, como ação, comédia, dorama, anime ou séries para maratonar. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de filmes e séries</h2><p>Nos grupos você encontra indicações do que assistir, lançamentos da semana, calendários de estreia, debates de episódios e listas por gênero e por streaming. Combine a regra de spoiler do grupo: avisar antes de revelar final, usar aviso de spoiler e respeitar quem ainda não assistiu. Evite spam e links fora do tema.</p><h2>Assista com segurança e sem pirataria</h2><p>Prefira os serviços oficiais de streaming e desconfie de link que promete filme grátis pedindo cadastro com cartão, senha ou pagamento por Pix: isso é golpe e pirataria. Nunca compartilhe senha de streaming com desconhecidos. Achou grupo com golpe ou link suspeito? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
      'grupos-de-whatsapp-de-cidades'=>['Grupos de WhatsApp de cidades: como encontrar grupos da sua cidade e do seu bairro','Encontre grupos de WhatsApp de cidades: notícias locais, classificados, vagas, avisos do bairro e conversa com vizinhos, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos da sua cidade no AcheLinks Grupos WhatsApp</h2><p>Para encontrar gente perto de você, abra a categoria <a href=\"' . category_url('Cidades') . '\">Cidades</a> do AcheLinks Grupos WhatsApp e escolha um grupo com o nome da sua cidade ou do seu bairro. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de cidade</h2><p>Nos grupos você encontra notícias locais, classificados e desapegos, vagas de emprego da região, avisos de serviços e de trânsito, eventos, achados e perdidos e conversa entre vizinhos. Cada grupo tem suas regras: respeite quem mora perto, evite spam e links fora do tema e nada de corrente ou fake news sem conferir a fonte.</p><h2>Segurança nos grupos da sua cidade</h2><p>Nunca compartilhe seu endereço completo, documentos ou dados bancários em grupo, desconfie de classificado bom demais que pede Pix antecipado para segurar o produto e marque compra, venda ou encontro sempre em lugar público e movimentado. Grupo de cidade não é canal oficial da prefeitura nem de empresa: confirme avisos importantes nos canais oficiais. Achou golpe ou spam? Denuncie na página do grupo no AcheLinks Grupos WhatsApp.</p>'],
      'grupos-de-whatsapp-de-esportes'=>['Grupos de WhatsApp de esportes: como encontrar notícias, resultados e debate','Encontre grupos de WhatsApp de esportes: notícias, resultados, debates e torcida de todas as modalidades, com link verificado no AcheLinks Grupos WhatsApp.','<h2>Como encontrar grupos de esportes no AcheLinks Grupos WhatsApp</h2><p>Para acompanhar seu esporte favorito, abra a categoria <a href=\"' . category_url('Esportes') . '\">Esportes</a> do AcheLinks Grupos WhatsApp e escolha um grupo da sua modalidade, como corrida, ciclismo, lutas, Fórmula 1, vôlei, basquete, natação ou esportes em geral. Confira o selo de link funcionando e toque em Entrar para abrir o convite oficial no WhatsApp.</p><h2>O que rola nos grupos de esportes</h2><p>Nos grupos você encontra notícias e resultados, calendário de jogos e provas, debates sobre desempenho e escalações, dicas de treino e equipamento e companhia para praticar junto na sua cidade. Cada grupo tem suas regras: respeite torcidas e opiniões rivais, evite spam e links fora do tema e siga o combinado sobre spoilers de resultados.</p><h2>Esporte é torcida e prática, não aposta</h2><p>Os grupos de esportes do AcheLinks Grupos WhatsApp são para torcer, debater e praticar. Grupos de casa de aposta, palpites pagos e promessa de lucro com jogo são bloqueados no AcheLinks Grupos WhatsApp e não entram no ar: desconfie de quem promete ganho garantido com aposta e nunca envie dinheiro para liberar palpite ou prêmio. Achou algo suspeito? Denuncie na página do grupo.</p>'],
 ];
}
function faq_home(): array {
 return [
  ['Como entrar em um grupo de WhatsApp pelo AcheLinks Grupos WhatsApp?','Encontre o grupo pela busca ou pela categoria, toque em Entrar e confirme na tela do WhatsApp. O botão usa o link oficial de convite (chat.whatsapp.com) de cada grupo.'],
  ['Divulgar meu grupo é grátis?','Sim. O cadastro é grátis e o grupo fica no ar, sem sair do ar em 24 horas, aparecendo nas listas, na busca e na categoria. ' . plan_benefits_text() . ' Pra aparecer em destaque — no topo, no carrossel Premium, na categoria, nos relacionados e na busca — há os planos de destaque com Pix aqui no site, com ativação automática: ' . expiry_plans_text() . '.' . (express_active() ? ' E há o Impulso de 24h: seu grupo Premium por 24 horas por R$ ' . number_format(express_price(), 2, ',', '.') . ', a opção mais barata pra ir pro topo rápido. Acabou o destaque, o grupo continua no ar como normal.' : '')],
  ['Como sei se o link do grupo está funcionando?','Cada grupo mostra o selo Link funcionando com a data da última verificação. O site revalida os links periodicamente e a comunidade pode avisar na página do grupo quando um link falha.'],
  ['Quais grupos não são aceitos?','Grupos de casa de aposta são bloqueados, assim como golpe e spam. Conteúdo adulto só é aceito na área separada Adulto 18+, com confirmação de maioridade.'],
 ];
}

// ---------- Pedido nº 232 (item 1) + CORREÇÃO nº 233: SÓ o FAQ ----------
// Decisão do dono em 2026-12-24 19:14 (nº 233): do pacote SEO do nº 232,
// entra SOMENTE este bloco de perguntas "Como fazer no WhatsApp" no FIM
// da inicial, nas mesmas caixinhas expansíveis do FAQ que o site já tem
// (.faq-box), sem mexer no design nem na estrutura aprovados.
// Os outros itens do nº 232 (textinho nas categorias, nome/alt das fotos
// e regeneração do sitemap a cada publicação) NÃO entram agora: foram
// retirados nesta correção e ficam só registrados como ideia.
function faq_como232(): array {
 return [
  ['Como criar um grupo de WhatsApp?','No WhatsApp, toque em Nova conversa e depois em Novo grupo, escolha pelo menos um contato, defina o nome, a foto e a descrição do grupo e confirme. Depois, em Dados do grupo > Convidar via link, gere o link de convite: é esse link oficial (chat.whatsapp.com) que você divulga pra ganhar membros.'],
  ['Como entrar em um grupo de WhatsApp pelo link de convite?','Abra o link de convite e, na tela do WhatsApp, toque em Entrar no grupo. Aqui no AcheLinks é ainda mais fácil: encontre o grupo pela busca ou pela categoria, toque em Entrar e confirme no WhatsApp. Não precisa de cadastro pra entrar.'],
  ['Como sair de um grupo de WhatsApp?','Abra a conversa do grupo no WhatsApp, toque no nome do grupo no topo da tela, role até o fim e toque em Sair do grupo. Você pode sair a qualquer momento; os outros membros veem apenas um aviso na conversa de que você saiu.'],
  ['Como excluir um grupo de WhatsApp?','Um grupo só some de vez quando todos saem dele. Se você é membro: saia do grupo e, na lista de conversas, toque em Apagar grupo. Se você é admin e quer encerrar o grupo: remova todos os participantes em Dados do grupo, saia do grupo e depois toque em Apagar grupo.'],
  ['Como adicionar alguém a um grupo de WhatsApp?','Sendo admin, abra Dados do grupo e toque em Adicionar participantes, escolhendo os contatos; ou use Convidar via link e compartilhe o link de convite com quem você quer adicionar. Quem recebe o link entra tocando nele, sem precisar do seu número salvo.'],
  ['Como divulgar meu grupo de WhatsApp?','Cadastre o seu grupo grátis aqui no AcheLinks Grupos WhatsApp: crie a conta, cole o link oficial de convite e escolha a categoria. Aprovado, ele aparece na busca, nas categorias e nas listas pra quem procura exatamente esse tema — e, se quiser aparecer primeiro, dá pra destacar com Pix aqui no site, com ativação automática.'],
 ];
}

// ---------- Pedido nº 25: planos CONFIGURAVEIS no admin do dono ----------
// Nada de preco/duracao fixo no codigo: os 3 planos de destaque e a
// prorrogacao expressa vivem na tabela site_settings e o dono altera
// preco, duracao e ativo/inativo em ?p=admin. Salvou no admin, plans(),
// express_price()/express_hours() e o checkout passam a usar o valor novo
// na hora (leitura a cada requisicao, sem cache entre paginas).
function setting_get(string $key): ?string {
    try {
        $st = db()->prepare("SELECT svalue FROM site_settings WHERE skey = ?");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) { return null; }
}
function setting_set(string $key, string $value): void {
    $isMy = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $sql = $isMy
        ? "INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)"
        : "INSERT INTO site_settings (skey, svalue) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET svalue = excluded.svalue";
    db()->prepare($sql)->execute([$key, $value]);
}

// ---------- Pedido nº 74: Estrategia Shopee TRANSPARENTE no botao Entrar ----------
// Decisao do dono em 2026-12-22 (substitui os antigos nº 60/61, versao
// silenciosa): ao tocar em ENTRAR NO GRUPO, em vez de ir direto pro
// WhatsApp, abre uma TELA DE PASSAGEM rapida e transparente com o grupo
// escolhido e DOIS botoes claros: "Ver ofertas na Shopee" (abre a Shopee
// GERAL pelo link de afiliado configurado, nao um produto) e "Continuar
// pro grupo" (grande, vai pro convite e conta o clique como sempre).
// Nada escondido, nada abre sozinho: so acontece o que a pessoa tocar.
// Configuracao em site_settings, editavel pelo dono no admin (aba Shopee):
//   shopee_passage_enabled = '1' liga, qualquer outro valor desliga;
//   shopee_affiliate_link  = link GERAL de afiliado da Shopee (sub_id achegrupo).
// Estrategia desligada OU campo vazio/invalido = Entrar direto pro WhatsApp,
// exatamente como antes.
function shopee_passage_enabled(): bool {
    return (string)(setting_get('shopee_passage_enabled') ?? '') === '1';
}
function shopee_affiliate_link(): string {
    $s = trim((string)(setting_get('shopee_affiliate_link') ?? ''));
    if ($s === '' || !preg_match('#^https://#i', $s)) return '';
    if (filter_var($s, FILTER_VALIDATE_URL) === false) return '';
    return $s;
}
function shopee_passage_active(): bool {
    return shopee_passage_enabled() && shopee_affiliate_link() !== '';
}
// ---------- Pedido nº 77: Shopee em 2 cliques (SUBSTITUI a tela de passagem do nº 74) ----------
// Decisao NOVA do dono em 2026-12-23: SEM tela de passagem.
// 1o clique em ENTRAR NO GRUPO: abre a Shopee pelo LINK DE APLICATIVO
// (formato que abre direto no app da Shopee, nao na web), plantando o
// rastreio de afiliado (sub_id achegrupo); a pessoa volta e continua NA
// MESMA PAGINA do AcheLinks Grupos WhatsApp. 2o clique: vai pro convite do grupo e conta
// o clique do grupo. Marcacao por cookie 'achegrupo_shopee' com validade
// configuravel no admin (padrao 24h): dentro da validade, todo clique vai
// direto pro grupo. Desligado ou link vazio = Entrar direto, como antes.
// O link novo fica em shopee_app_link; se estiver vazio, vale o link ja
// salvo pelo nº 74 em shopee_affiliate_link (nada se perde na troca).
function shopee_app_link(): string {
    $s = trim((string)(setting_get('shopee_app_link') ?? ''));
    if ($s !== '') {
        if (preg_match('#^shopeeid://#i', $s)) return $s;
        if (preg_match('#^https://#i', $s) && filter_var($s, FILTER_VALIDATE_URL) !== false) return $s;
        return '';
    }
    return shopee_affiliate_link();
}
function shopee_cookie_hours(): int {
    $h = (int)(setting_get('shopee_cookie_hours') ?? 24);
    if ($h < 1) $h = 24;
    if ($h > 8760) $h = 8760;
    return $h;
}
function shopee_strategy_active(): bool {
    return shopee_passage_enabled() && shopee_app_link() !== '';
}
// Pedido nº 93: a marcacao guarda a DATA/HORA do 1o clique (timestamp)
// dentro do valor do cookie — nao mais um simples '1'. A validade e
// conferida pela IDADE da marcacao contra o intervalo ATUAL do admin
// (shopee_cookie_hours): cookie antigo, cookie herdado de um intervalo
// maior antigo ou cookie no formato velho ('1', sem data) NAO valem —
// a Shopee reaparece e a marcacao renova. Antes (nº 77/78) bastava o
// cookie EXISTIR: encurtar o intervalo no admin nao valia pra quem ja
// tinha a marcacao, e a reexibicao depois do vencimento falhava.
function shopee_cookie_valid(): bool {
    $ts = (int)($_COOKIE['achegrupo_shopee'] ?? 0);
    if ($ts <= 0) return false; // sem marcacao ou formato antigo sem data = vencida
    return (time() - $ts) < shopee_cookie_hours() * 3600;
}
function shopee_set_cookie(): void {
    $now = time();
    $exp = $now + shopee_cookie_hours() * 3600;
    setcookie('achegrupo_shopee', (string)$now, ['expires' => $exp, 'path' => '/', 'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'httponly' => false]);
    $_COOKIE['achegrupo_shopee'] = (string)$now;
}

// ---------- Pedido nº 78: link de APLICATIVO oficial pro nº 77 ----------
// Link gerado pelo dono na conta de afiliado Shopee dele (portal oficial,
// Link personalizado, sub_id achegrupo, destino = pagina inicial da
// Shopee). Ele entra como VALOR INICIAL do campo do link (Admin > Shopee)
// ja com a estrategia LIGADA, pra o fluxo de 2 cliques funcionar sem o
// dono colar nada. Aplicacao UNICA (one-time, mesmo padrao dos nº 64/67):
// na primeira pagina aberta apos esta publicacao, grava o link novo em
// shopee_app_link e shopee_affiliate_link (substituindo o link antigo do
// nº 77), liga shopee_passage_enabled e marca shopee_link_78_done no
// proprio banco. Depois disso o campo segue 100% editavel pelo dono no
// admin: edicao posterior dele NUNCA e sobrescrita por esta migracao.
function shopee_default_app_link_78(): string {
    return 'https://s.shopee.com.br/1LiK6NLNNU';
}
function shopee_apply_link_78(): void {
    static $ran = false;
    if ($ran) return;
    $ran = true;
    try {
        if ((string)(setting_get('shopee_link_78_done') ?? '') !== '') return;
        $link = shopee_default_app_link_78();
        setting_set('shopee_app_link', $link);
        setting_set('shopee_affiliate_link', $link);
        setting_set('shopee_passage_enabled', '1');
        setting_set('shopee_link_78_done', (string)time());
    } catch (Throwable $e) { /* sem marcar a chave, a proxima pagina aberta tenta de novo */ }
}

// ---------- Pedido nº 34: senha do ADMIN criada pelo proprio dono ----------
// No PRIMEIRO acesso a ?p=admin, o site pede pro dono criar a senha dele ali
// mesmo, direto na pagina (a senha NUNCA passa pelo chat nem por terceiros).
// A senha fica guardada SO como hash forte (password_hash) na tabela
// site_settings (chave admin_pass_hash) — nunca em texto puro e nenhuma
// senha padrao fraca existe no codigo. Sem a senha, ninguem abre o admin.
// Protecoes: bloqueio temporario de 15 min apos 5 tentativas erradas
// seguidas, sessao do admin com prazo de 2h e token CSRF nos formularios.
// Redefinicao SO pelo e-mail do dono (admin_email do config): o site gera
// um token de uso unico (guardado como hash, validade de 1h) e manda o link
// pra esse e-mail; sem o token recebido no e-mail, nao redefine.
function admin_email(): string {
    $e = trim((string)(cfg()['admin_email'] ?? ''));
    return $e !== '' ? $e : 'roohpaulino555@gmail.com';
}

// Pedido nº 44 (URGENTE seguranca): SO o dono abre o admin. Dono = conta
// comum logada cujo e-mail e EXATAMENTE o admin_email configurado.
// Qualquer outra conta ou visitante NAO e dono, mesmo com a sessao antiga.
function is_owner_user(): bool {
    $u = current_user();
    if (!$u) return false;
    $ae = admin_email();
    if ($ae === '') return false;
    return mb_strtolower(trim((string)($u['email'] ?? ''))) === mb_strtolower($ae);
}

function admin_pass_hash(): string {
    return (string)(setting_get('admin_pass_hash') ?? '');
}
function admin_password_error(string $pw, string $confirm): string {
    if (strlen($pw) < 10) return 'A senha precisa ter pelo menos 10 caracteres.';
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) return 'Use letras e números na senha, pra ela ficar forte.';
    if ($pw !== $confirm) return 'A confirmação não bate com a senha. Digite a mesma senha nos dois campos.';
    return '';
}
function admin_locked_until(): int {
    return (int)(setting_get('admin_locked_until') ?? 0);
}
function admin_is_locked(): bool {
    return admin_locked_until() > time();
}
function admin_register_fail(): void {
    if (admin_is_locked()) return;
    $n = (int)(setting_get('admin_fail_count') ?? 0) + 1;
    if ($n >= 5) {
        setting_set('admin_locked_until', (string)(time() + 15 * 60));
        setting_set('admin_fail_count', '0');
    } else {
        setting_set('admin_fail_count', (string)$n);
    }
}
function admin_clear_fails(): void {
    setting_set('admin_fail_count', '0');
    setting_set('admin_locked_until', '0');
}
// Pedido nº 51: confere a senha contra o hash LIDO DE NOVO do banco (ida e
// volta completa). Se a gravacao falhar/truncar, a criacao/redefinicao NAO
// finge sucesso: quem chamou mostra erro em vez de trancar o dono pra fora.
function admin_verify_stored(string $pw): bool {
    $h = admin_pass_hash();
    return $h !== '' && password_verify($pw, $h);
}
// Pedido nº 51: depois de um reset valido pelo e-mail do dono, o link ja
// provou que e o dono — entao o site ja deixa a CONTA dele logada (a mesma
// do e-mail admin), pra ele cair direto na tela da senha do admin sem
// depender do login da conta (que pode estar travado pela trava da conta).
function admin_login_owner_user(): void {
    try {
        $st = db()->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?)");
        $st->execute([admin_email()]);
        $id = $st->fetchColumn();
        if ($id !== false) $_SESSION['uid'] = (int)$id;
    } catch (Throwable $e) { /* sem conta ligada, o reset da senha do admin continua valendo */ }
}
function admin_session_ok(): bool {
    if (!is_owner_user()) return false;
    if (empty($_SESSION['admin_ok']) || empty($_SESSION['admin_at'])) return false;
    if (time() - (int)$_SESSION['admin_at'] > 2 * 3600) {
        unset($_SESSION['admin_ok'], $_SESSION['admin_at']);
        return false;
    }
    return true;
}
function admin_session_start(): void {
    if (!is_owner_user()) return;
    session_regenerate_id(true);
    $_SESSION['admin_ok'] = true;
    $_SESSION['admin_at'] = time();
    // Pedido nº 106: logou no admin = fica logado neste aparelho por
    // ate 30 dias (cookie proprio de 'manter conectado', abaixo).
    admin_remember_issue();
}
function admin_session_end(bool $forgetDevice = true): void {
    unset($_SESSION['admin_ok'], $_SESSION['admin_at']);
    // Pedido nº 106: o Sair encerra NA HORA — revoga o token deste
    // aparelho e apaga o cookie, sem esperar os 30 dias.
    if ($forgetDevice) admin_remember_revoke_current();
}
// ---------- Pedido nº 106: sessao longa do ADMIN (manter conectado) ----------
// O dono nao digita a senha do admin a cada visita: ao entrar, o site
// emite um token aleatorio proprio (64 hex), guarda SO o hash dele na
// tabela admin_remember_tokens (validade 30 dias) e entrega o token cru
// num cookie httpOnly + Secure (no HTTPS) + SameSite=Lax, so do admin.
// Numa visita nova sem sessao, admin_remember_try() confere o cookie
// contra o hash, exige que a conta seja a do dono (admin_email) e reabre
// a sessao do admin — renovando (girando) o token quando faltam menos
// de 15 dias pra vencer (a validade volta pra 30 dias). Trocar/redefinir
// a senha revoga TODOS os tokens; o botao Sair revoga o deste aparelho.
// A trava por tentativas erradas da tela de login NAO muda.
function admin_remember_ttl(): int { return 30 * 24 * 3600; }
function admin_remember_cookie_name(): string { return 'achegrupo_admin_remember'; }
function admin_remember_is_https(): bool { return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function admin_remember_set_cookie(string $raw, int $expires): void {
    if (headers_sent()) return;
    setcookie(admin_remember_cookie_name(), $raw, ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => admin_remember_is_https()]);
}
function admin_remember_clear_cookie(): void {
    if (headers_sent()) return;
    setcookie(admin_remember_cookie_name(), '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => admin_remember_is_https()]);
}
function admin_owner_user_id(): int {
    try {
        $st = db()->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(?)");
        $st->execute([admin_email()]);
        $id = $st->fetchColumn();
        return $id === false ? 0 : (int)$id;
    } catch (Throwable $e) { return 0; }
}
function admin_remember_issue(): void {
    try {
        $uid = !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : admin_owner_user_id();
        if ($uid <= 0) return;
        db()->prepare("DELETE FROM admin_remember_tokens WHERE expires <= ?")->execute([time()]);
        $raw = bin2hex(random_bytes(32));
        $exp = time() + admin_remember_ttl();
        db()->prepare("INSERT INTO admin_remember_tokens (token_hash, user_id, expires, created_at) VALUES (?,?,?,?)")
            ->execute([hash('sha256', $raw), $uid, $exp, time()]);
        admin_remember_set_cookie($raw, $exp);
    } catch (Throwable $e) { /* sem token, o login normal da sessao continua valendo */ }
}
function admin_remember_revoke_current(): void {
    try {
        $raw = (string)($_COOKIE[admin_remember_cookie_name()] ?? '');
        if ($raw !== '') db()->prepare("DELETE FROM admin_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
    } catch (Throwable $e) {}
    admin_remember_clear_cookie();
}
function admin_remember_revoke_all(): void {
    try {
        $uid = admin_owner_user_id();
        if ($uid > 0) db()->prepare("DELETE FROM admin_remember_tokens WHERE user_id = ?")->execute([$uid]);
    } catch (Throwable $e) {}
}
function admin_remember_try(): bool {
    try {
        $raw = (string)($_COOKIE[admin_remember_cookie_name()] ?? '');
        if ($raw === '' || !preg_match('/^[a-f0-9]{64}$/', $raw)) return false;
        // Sessao aberta com OUTRA conta: nao troca de conta sozinho.
        if (!empty($_SESSION['uid']) && !is_owner_user()) return false;
        $st = db()->prepare("SELECT user_id, expires FROM admin_remember_tokens WHERE token_hash = ?");
        $st->execute([hash('sha256', $raw)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { admin_remember_clear_cookie(); return false; }
        if ((int)$row['expires'] <= time()) {
            db()->prepare("DELETE FROM admin_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            admin_remember_clear_cookie();
            return false;
        }
        $st = db()->prepare("SELECT id, email, banned FROM users WHERE id = ?");
        $st->execute([(int)$row['user_id']]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || !empty($u['banned']) || mb_strtolower(trim((string)$u['email'])) !== mb_strtolower(admin_email())) {
            db()->prepare("DELETE FROM admin_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            admin_remember_clear_cookie();
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['admin_ok'] = true;
        $_SESSION['admin_at'] = time();
        // Renovacao: faltando menos de 15 dias, gira o token e a
        // validade volta a ser de 30 dias a partir de agora.
        if ((int)$row['expires'] - time() < 15 * 24 * 3600) {
            db()->prepare("DELETE FROM admin_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            admin_remember_issue();
        }
        return true;
    } catch (Throwable $e) { return false; }
}
// ---------- Pedido nº 118: sessao longa do CLIENTE (manter conectado) ----------
// Mesmo mecanismo do nº 106 (admin), agora pra conta do cliente
// (anunciante): ao entrar/criar conta, o site emite um token aleatorio
// proprio (64 hex), guarda SO o hash dele na tabela user_remember_tokens
// (validade 30 dias) e entrega o token cru num cookie httpOnly + Secure
// (no HTTPS) + SameSite=Lax, separado do cookie do admin.
// Numa visita nova sem sessao PHP, user_remember_try() confere o cookie
// contra o hash, exige conta existente e nao banida e reabre a sessao
// (uid) — renovando (girando) o token quando faltam menos de 15 dias
// pra vencer (a validade volta pra 30 dias). Trocar/redefinir a senha
// revoga TODOS os tokens da conta; o botao Sair revoga o deste aparelho.
// A trava por tentativas erradas da tela de login NAO muda.
function user_remember_ttl(): int { return 30 * 24 * 3600; }
function user_remember_cookie_name(): string { return 'achegrupo_user_remember'; }
function user_remember_set_cookie(string $raw, int $expires): void {
    if (headers_sent()) return;
    setcookie(user_remember_cookie_name(), $raw, ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => admin_remember_is_https()]);
}
function user_remember_clear_cookie(): void {
    if (headers_sent()) return;
    setcookie(user_remember_cookie_name(), '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => admin_remember_is_https()]);
}
function user_remember_issue(int $uid = 0): void {
    try {
        if ($uid <= 0) $uid = !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : 0;
        if ($uid <= 0) return;
        db()->prepare("DELETE FROM user_remember_tokens WHERE expires <= ?")->execute([time()]);
        $raw = bin2hex(random_bytes(32));
        $exp = time() + user_remember_ttl();
        db()->prepare("INSERT INTO user_remember_tokens (token_hash, user_id, expires, created_at) VALUES (?,?,?,?)")
            ->execute([hash('sha256', $raw), $uid, $exp, time()]);
        user_remember_set_cookie($raw, $exp);
    } catch (Throwable $e) { /* sem token, o login normal da sessao continua valendo */ }
}
function user_remember_revoke_current(): void {
    try {
        $raw = (string)($_COOKIE[user_remember_cookie_name()] ?? '');
        if ($raw !== '') db()->prepare("DELETE FROM user_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
    } catch (Throwable $e) {}
    user_remember_clear_cookie();
}
function user_remember_revoke_all(int $uid): void {
    try {
        if ($uid > 0) db()->prepare("DELETE FROM user_remember_tokens WHERE user_id = ?")->execute([$uid]);
    } catch (Throwable $e) {}
}
function user_remember_try(): bool {
    try {
        if (!empty($_SESSION['uid'])) return true;
        $raw = (string)($_COOKIE[user_remember_cookie_name()] ?? '');
        if ($raw === '' || !preg_match('/^[a-f0-9]{64}$/', $raw)) return false;
        $st = db()->prepare("SELECT user_id, expires FROM user_remember_tokens WHERE token_hash = ?");
        $st->execute([hash('sha256', $raw)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { user_remember_clear_cookie(); return false; }
        if ((int)$row['expires'] <= time()) {
            db()->prepare("DELETE FROM user_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            user_remember_clear_cookie();
            return false;
        }
        $st = db()->prepare("SELECT id, banned FROM users WHERE id = ?");
        $st->execute([(int)$row['user_id']]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || !empty($u['banned'])) {
            db()->prepare("DELETE FROM user_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            user_remember_clear_cookie();
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        // Renovacao: faltando menos de 15 dias, gira o token e a
        // validade volta a ser de 30 dias a partir de agora.
        if ((int)$row['expires'] - time() < 15 * 24 * 3600) {
            db()->prepare("DELETE FROM user_remember_tokens WHERE token_hash = ?")->execute([hash('sha256', $raw)]);
            user_remember_issue((int)$u['id']);
        }
        return true;
    } catch (Throwable $e) { return false; }
}
function admin_csrf_token(): string {
    if (empty($_SESSION['admin_csrf'])) $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['admin_csrf'];
}
function admin_csrf_ok(): bool {
    return !empty($_POST['admin_csrf']) && !empty($_SESSION['admin_csrf'])
        && hash_equals((string)$_SESSION['admin_csrf'], (string)$_POST['admin_csrf']);
}
// ---------- Pedido nº 181: CSRF GERAL (pacote-base de seguranca) ----------
// Ate aqui so os formularios do ADMIN tinham token CSRF; os formularios
// do cliente/visitante contavam so com o cookie de sessao SameSite=Lax.
// O pacote-base obrigatorio (nº 181, ver PACOTE-SEGURANCA.md) exige CSRF
// em TODOS os formularios, entao o index.php chama csrf_guard() em todo
// POST: vale o token da sessao (campo csrf_token, gerado por csrf_field()
// e aceito tambem no cabecalho X-CSRF-Token das chamadas fetch/AJAX do
// proprio site) OU o token do admin (admin_csrf) OU — defesa em
// profundidade pros formularios antigos ainda sem o campo — a origem da
// requisicao (Origin, ou Referer na falta dele) batendo com o host do
// site. POST vindo de outro site (origem diferente) e recusado com 403.
// O webhook.php NAO passa por aqui: ele e outro ponto de entrada e se
// protege reconsultando o pagamento na API oficial do Mercado Pago.
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['csrf_token'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}
function csrf_token_ok(): bool {
    $given = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    return $given !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals((string)$_SESSION['csrf_token'], $given);
}
function csrf_guard(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    if (csrf_token_ok() || admin_csrf_ok()) return;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $src = $origin !== '' ? $origin : $referer;
    if ($src !== '' && $host !== '') {
        $srcHost = parse_url($src, PHP_URL_HOST);
        if (is_string($srcHost) && $srcHost !== '') {
            $srcPort = parse_url($src, PHP_URL_PORT);
            if ($srcPort) $srcHost .= ':' . $srcPort;
            if (strcasecmp($srcHost, $host) === 0) return;
        }
        http_response_code(403);
        echo "forbidden\n";
        exit;
    }
    // Sem Origin/Referer (cliente nao-navegador): o cookie de sessao
    // SameSite=Lax nao acompanha POST cross-site de navegador, e as
    // acoes sensiveis exigem sessao/papel mesmo assim — nao bloqueia.
}
function admin_create_reset_token(): string {
    $raw = bin2hex(random_bytes(32));
    setting_set('admin_reset_token_hash', hash('sha256', $raw));
    setting_set('admin_reset_expires', (string)(time() + 3600));
    return $raw;
}
function admin_reset_token_valid(string $raw): bool {
    $h = (string)(setting_get('admin_reset_token_hash') ?? '');
    $exp = (int)(setting_get('admin_reset_expires') ?? 0);
    return $h !== '' && $exp > time() && hash_equals($h, hash('sha256', $raw));
}
function admin_clear_reset_token(): void {
    setting_set('admin_reset_token_hash', '');
    setting_set('admin_reset_expires', '0');
}

// ---------- Pedido nº 64: senha do admin criada DIRETO na tela ----------
// Substitui o nº 55: NENHUMA senha vem de fora, do chat ou de cofre. Este reset
// unico (one-time) apenas LIMPA o hash atual que o dono nao consegue
// usar, junto com a trava de tentativas e qualquer token de e-mail
// pendente. Ele roda uma unica vez, no primeiro acesso a ?p=admin apos
// a publicacao: a chave admin_pass_reset_64_done, gravada no proprio
// banco, impede que ele rode de novo.
function admin_apply_one_time_reset_64(): void {
    static $ran = false;
    if ($ran) return;
    $ran = true;
    try {
        if ((string)(setting_get('admin_pass_reset_64_done') ?? '') !== '') return;
        setting_set('admin_pass_hash', '');
        setting_set('admin_fail_count', '0');
        setting_set('admin_locked_until', '0');
        setting_set('admin_reset_token_hash', '');
        setting_set('admin_reset_expires', '0');
        setting_set('admin_pass_reset_64_done', (string)time());
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['admin_ok'], $_SESSION['admin_at']);
        }
    } catch (Throwable $e) { /* sem marcar a chave, a proxima visita ao admin tenta de novo */ }
}

// ---------- Pedido nº 67: dono define a senha da CONTA com CODIGO UNICO ----------
// O e-mail de redefinicao (nº 66) nao chega, entao o dono ganha UM caminho
// unico e seguro: um codigo curto de 8 caracteres, criado so pra conta dona
// (admin_email). No codigo-fonte vai SO o hash SHA-256 do codigo — o codigo
// em si nunca fica no repositorio, nunca e a senha dele e so aparece na
// nota de conclusao do pedido nº 67 na Central de Sites. O site "arma" o
// codigo na primeira abertura da tela ?p=definir-senha-codigo apos a
// publicacao: a partir dai ele vale por 30 minutos, tem no maximo 5
// tentativas e, usado ou vencido, morre (a chave owner_code_67_issued
// impede que ele seja rearmado).
function owner_code_67_expected_hash(): string {
    return 'bf3835ab018aad31626e2761dffd42b08129ba5334101d9c371aefd01c68ab9e';
}
function owner_code_67_arm(): void {
    static $ran = false;
    if ($ran) return;
    $ran = true;
    try {
        if ((string)(setting_get('owner_code_67_issued') ?? '') !== '') return;
        setting_set('owner_code_67_hash', owner_code_67_expected_hash());
        setting_set('owner_code_67_expires', (string)(time() + 1800));
        setting_set('owner_code_67_attempts', '0');
        setting_set('owner_code_67_issued', (string)time());
    } catch (Throwable $e) { /* sem gravar, a proxima abertura tenta de novo */ }
}
function owner_code_67_active(): bool {
    $h = (string)(setting_get('owner_code_67_hash') ?? '');
    $exp = (int)(setting_get('owner_code_67_expires') ?? 0);
    return $h !== '' && $exp > time();
}
function owner_code_67_check(string $code): bool {
    $h = (string)(setting_get('owner_code_67_hash') ?? '');
    $exp = (int)(setting_get('owner_code_67_expires') ?? 0);
    if ($h === '' || $exp <= time()) return false;
    $norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    return $norm !== '' && hash_equals($h, hash('sha256', $norm));
}
function owner_code_67_register_fail(): void {
    $n = (int)(setting_get('owner_code_67_attempts') ?? 0) + 1;
    setting_set('owner_code_67_attempts', (string)$n);
    if ($n >= 5) owner_code_67_kill(false);
}
function owner_code_67_kill(bool $used): void {
    setting_set('owner_code_67_hash', '');
    setting_set('owner_code_67_expires', '0');
    if ($used) setting_set('owner_code_67_used', (string)time());
}

// Configuracao completa (inclusive planos desativados, pro admin editar).
// Chaves: plan1/plan2/plan3 (duracao em DIAS) e express (duracao em HORAS).
function plans_config(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $defs = [
        'plan1'   => ['label' => 'Plano 1', 'days' => 7,  'price' => 9.90,  'active' => 1],
        'plan2'   => ['label' => 'Plano 2', 'days' => 20, 'price' => 19.90, 'active' => 1],
        'plan3'   => ['label' => 'Plano 3', 'days' => 30, 'price' => 29.90, 'active' => 1],
        'express' => ['label' => 'Impulso 24h — Premium por 24 horas', 'hours' => 24, 'price' => 2.90, 'active' => 1],
    ];
    foreach ($defs as $k => $d) {
        $durKey = $k === 'express' ? 'hours' : 'days';
        $dv = setting_get("plan_{$k}_{$durKey}");
        if ($dv !== null && (int)$dv > 0) $defs[$k][$durKey] = (int)$dv;
        $pv = setting_get("plan_{$k}_price");
        if ($pv !== null && (float)$pv > 0) $defs[$k]['price'] = (float)$pv;
        $av = setting_get("plan_{$k}_active");
        if ($av !== null) $defs[$k]['active'] = ((int)$av === 1) ? 1 : 0;
    }
    $cache = $defs;
    return $cache;
}
// ---------- Pedido nº 239: MOTOR DE PRECO UNICO dos IMPULSOS ----------
// Um so valor-mestre: o preco das 12h de Premium (setting
// impulse_master_price, comeca em R$ 2,90). Cada pacote pronto e definido
// SO por quantidade de impulsos + desconto em % (settings impulse_packN_*);
// o sistema calcula preco do pacote, preco por impulso, "De R$" (sem
// desconto) e o Economize %. Mudou o valor-mestre, TODOS os precos mudam
// juntos (pagina de planos, Monte seu pacote e checkout leem daqui).
// 1 impulso = 12h de Premium. Compras ja feitas NAO sao tocadas (nº 222):
// este motor so escreve site_settings impulse_*; pagamento antigo guarda
// amount + plan_hours no checkout e vale pela duracao comprada.
function impulse_master_price(): float {
    $v = setting_get('impulse_master_price');
    $f = ($v !== null && (float)$v > 0) ? (float)$v : 2.90;
    return round($f, 2);
}
function impulse_packages_config(): array {
    $defs = [
        'pack1' => ['qty' => 10, 'discount' => 15.0, 'active' => 1],
        'pack2' => ['qty' => 30, 'discount' => 30.0, 'active' => 1],
        'pack3' => ['qty' => 60, 'discount' => 40.0, 'active' => 1],
    ];
    foreach ($defs as $k => $d) {
        $q = setting_get("impulse_{$k}_qty");
        if ($q !== null && (int)$q > 0) $defs[$k]['qty'] = (int)$q;
        $dc = setting_get("impulse_{$k}_discount");
        if ($dc !== null && is_numeric($dc)) $defs[$k]['discount'] = max(0.0, min(90.0, (float)$dc));
        $av = setting_get("impulse_{$k}_active");
        if ($av !== null) $defs[$k]['active'] = ((int)$av === 1) ? 1 : 0;
    }
    return $defs;
}
function impulse_package_calc(int $qty, float $discount, ?float $master = null): array {
    $m = $master === null ? impulse_master_price() : round($master, 2);
    $qty = max(1, $qty);
    $discount = max(0.0, min(90.0, $discount));
    $full = round($m * $qty, 2);
    $price = round($full * (1 - $discount / 100), 2);
    return [
        'qty' => $qty, 'discount' => $discount, 'master' => $m,
        'full' => $full, 'price' => $price,
        'per' => round($price / $qty, 2),
        'hours' => $qty * 12,
        'days_label' => impulse_hours_label($qty * 12),
        'warn' => ($price / $qty) >= $m - 0.00001,
    ];
}
function impulse_hours_label(int $hours): string {
    if ($hours % 24 === 0) { $d = intdiv($hours, 24); return $hours . 'h = ' . $d . ($d === 1 ? ' dia' : ' dias'); }
    $d = $hours / 24;
    return $hours . 'h = ' . number_format($d, 1, ',', '.') . ' dias';
}
function impulse_active_packages(): array {
    $out = [];
    foreach (impulse_packages_config() as $k => $p) {
        if (empty($p['active'])) continue;
        $c = impulse_package_calc((int)$p['qty'], (float)$p['discount']);
        $c['key'] = $k;
        $out[] = $c;
    }
    usort($out, fn($a, $b) => $a['qty'] <=> $b['qty']);
    return $out;
}
function save_impulse_config(float $master, array $packs): void {
    benefits222_snapshot_all('antes:save_impulse_config239');
    setting_set('impulse_master_price', number_format(round($master, 2), 2, '.', ''));
    foreach (['pack1', 'pack2', 'pack3'] as $k) {
        if (!isset($packs[$k])) continue;
        setting_set("impulse_{$k}_qty", (string)max(1, (int)$packs[$k]['qty']));
        setting_set("impulse_{$k}_discount", number_format(max(0.0, min(90.0, (float)$packs[$k]['discount'])), 2, '.', ''));
        setting_set("impulse_{$k}_active", !empty($packs[$k]['active']) ? '1' : '0');
    }
    benefits222_verify_and_restore('depois:save_impulse_config239');
}
// ---------- Pedido nº 240: SALDO DE IMPULSOS (sem validade) ----------
// Impulsos comprados (pacote pronto do nº 239 ou Monte seu pacote) NAO
// aplicam mais direto num grupo: viram SALDO na conta do cliente
// (users.impulse_balance240), SEM validade. Ele usa quando quiser, em
// qualquer grupo dele: 1 impulso = 12h de Premium naquele grupo, e o
// tempo SOMA se ja houver destaque ativo (mesma regra do impulso).
function impulse_balance240(int $uid): int {
    if ($uid <= 0) return 0;
    try { $st = db()->prepare("SELECT impulse_balance240 FROM users WHERE id=?"); $st->execute([$uid]); return max(0, (int)($st->fetchColumn() ?: 0)); } catch (Throwable $e) { return 0; }
}
function impulse_credit240(int $uid, int $qty, int $paymentId = 0): bool {
    if ($uid <= 0 || $qty <= 0) return false;
    try {
        db()->prepare("UPDATE users SET impulse_balance240 = COALESCE(impulse_balance240,0) + ? WHERE id=?")->execute([$qty, $uid]);
        try { db()->prepare("INSERT INTO notifications (user_id,group_id,type,source,title,body) VALUES (?,?, 'impulse_credit240','sistema',?,?)")
            ->execute([$uid, 0, 'Você ganhou ' . $qty . ($qty === 1 ? ' impulso' : ' impulsos') . ' de saldo!',
                'Sua compra foi confirmada e ' . $qty . ($qty === 1 ? ' impulso entrou' : ' impulsos entraram') . ' no seu saldo do Meu Painel, sem validade. Use quando quiser: 1 impulso = 12h de Premium em qualquer grupo seu.']); } catch (Throwable $e) {}
        return true;
    } catch (Throwable $e) { return false; }
}
// ---------- Pedido nº 244: SALDO DE IMPULSOS POR GRUPO ----------
function impulse_group_balance244(int $groupId): int {
    if ($groupId <= 0) return 0;
    try { $st = db()->prepare("SELECT impulse_balance244 FROM groups_whats WHERE id=?"); $st->execute([$groupId]); return max(0, (int)($st->fetchColumn() ?: 0)); } catch (Throwable $e) { return 0; }
}
function impulse_group_credit244(int $uid, int $groupId, int $qty, int $paymentId = 0): bool {
    if ($uid <= 0 || $groupId <= 0 || $qty <= 0) return false;
    try {
        $st = db()->prepare("SELECT name FROM groups_whats WHERE id=? AND user_id=?");
        $st->execute([$groupId, $uid]); $gname = (string)($st->fetchColumn() ?: '');
        if ($gname === '') return false;
        db()->prepare("UPDATE groups_whats SET impulse_balance244 = COALESCE(impulse_balance244,0) + ? WHERE id=?")->execute([$qty, $groupId]);
        try { db()->prepare("INSERT INTO notifications (user_id,group_id,type,source,title,body) VALUES (?,?, 'impulse_credit244','sistema',?,?)")
            ->execute([$uid, $groupId, 'Você ganhou ' . $qty . ($qty === 1 ? ' impulso' : ' impulsos') . ' no grupo ' . $gname . '!',
                'Sua compra foi confirmada e ' . $qty . ($qty === 1 ? ' impulso entrou' : ' impulsos entraram') . ' no saldo do grupo "' . $gname . '", sem validade. Use quando quiser nele: 1 impulso = 12h de Premium, somando ao destaque ativo.']); } catch (Throwable $e) {}
        return true;
    } catch (Throwable $e) { return false; }
}
function impulse_group_use244(int $uid, int $groupId, int $qty = 1): bool {
    if ($uid <= 0 || $groupId <= 0 || $qty <= 0) return false;
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'");
    $st->execute([$groupId, $uid]); $g = $st->fetch(PDO::FETCH_ASSOC); if (!$g) return false;
    $gBal = impulse_group_balance244($groupId);
    $uBal = impulse_balance240($uid);
    if ($gBal + $uBal < $qty) return false;
    // Debita PRIMEIRO o saldo do grupo; o restante (se houver) sai do
    // saldo geral antigo, pra nenhum beneficio pago se perder (nº 222).
    $fromGroup = min($qty, $gBal); $fromUser = $qty - $fromGroup;
    if ($fromGroup > 0) {
        $up = db()->prepare("UPDATE groups_whats SET impulse_balance244 = impulse_balance244 - " . (int)$fromGroup . " WHERE id=? AND COALESCE(impulse_balance244,0) >= " . (int)$fromGroup);
        $up->execute([$groupId]); if ($up->rowCount() < 1) return false;
    }
    if ($fromUser > 0) {
        $up2 = db()->prepare("UPDATE users SET impulse_balance240 = impulse_balance240 - " . (int)$fromUser . " WHERE id=? AND COALESCE(impulse_balance240,0) >= " . (int)$fromUser);
        $up2->execute([$uid]);
        if ($up2->rowCount() < 1) { if ($fromGroup > 0) { try { db()->prepare("UPDATE groups_whats SET impulse_balance244 = impulse_balance244 + ? WHERE id=?")->execute([$fromGroup, $groupId]); } catch (Throwable $e) {} } return false; }
    }
    $secs = $qty * 12 * 3600;
    $base = (!empty($g['highlight_until']) && strtotime($g['highlight_until']) > time()) ? strtotime($g['highlight_until']) : time();
    $until = date('Y-m-d H:i:s', $base + $secs);
    db()->prepare("UPDATE groups_whats SET highlight_until = ?, highlight_warned_at = NULL, highlight_expired_notified_at = NULL, expired_at = NULL WHERE id = ?")->execute([$until, $groupId]);
    benefits222_snapshot_highlight($groupId, 'impulse_group_use244');
    try { fb_promo_enqueue_172($groupId); } catch (Throwable $e) {}
    return true;
}
// Retorna a quantidade creditada (0 = compra comum, nao e de impulsos).
function activate_impulse_credit_if_any240(array $row): int {
    $qty = (int)($row['impulse_qty240'] ?? 0);
    if ($qty <= 0) return 0;
    // Pedido nº 244: a compra nasce amarrada a um grupo (payments.group_id)
    // e o saldo cai NAQUELE grupo. Sem grupo valido, cai no saldo geral
    // antigo (reserva), pra compra paga nunca se perder.
    $gid244 = (int)($row['group_id'] ?? 0);
    if ($gid244 > 0 && impulse_group_credit244((int)$row['user_id'], $gid244, $qty, (int)$row['id'])) return $qty;
    return impulse_credit240((int)$row['user_id'], $qty, (int)$row['id']) ? $qty : 0;
}
function impulse_use240(int $uid, int $groupId, int $qty = 1): bool {
    if ($uid <= 0 || $groupId <= 0 || $qty <= 0) return false;
    if (impulse_balance240($uid) < $qty) return false;
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'");
    $st->execute([$groupId, $uid]); $g = $st->fetch(PDO::FETCH_ASSOC); if (!$g) return false;
    // Baixa ATOMICA do saldo: so debita se o saldo ainda cobre a qtd.
    // $qty/$uid sao int tipados da assinatura: vao interpolados como
    // NUMERO (bind de string no SQLite quebraria o >= da comparacao).
    $up = db()->prepare("UPDATE users SET impulse_balance240 = impulse_balance240 - " . (int)$qty . " WHERE id=? AND COALESCE(impulse_balance240,0) >= " . (int)$qty);
    $up->execute([$uid]); if ($up->rowCount() < 1) return false;
    $secs = $qty * 12 * 3600;
    $base = (!empty($g['highlight_until']) && strtotime($g['highlight_until']) > time()) ? strtotime($g['highlight_until']) : time();
    $until = date('Y-m-d H:i:s', $base + $secs);
    db()->prepare("UPDATE groups_whats SET highlight_until = ?, highlight_warned_at = NULL, highlight_expired_notified_at = NULL, expired_at = NULL WHERE id = ?")->execute([$until, $groupId]);
    benefits222_snapshot_highlight($groupId, 'impulse_use240');
    try { fb_promo_enqueue_172($groupId); } catch (Throwable $e) {}
    return true;
}
// Melhor pacote pronto (menor preco por impulso) — base da frase de
// economia do pop-up do Monte seu pacote (nº 240).
function impulse_best_package240(): ?array {
    $best = null;
    foreach (impulse_active_packages() as $pl) { if ($best === null || (float)$pl['per'] < (float)$best['per']) $best = $pl; }
    return $best;
}
function save_plans_config(array $cfg): void {
    // Pedido nº 222: ANTES de mexer em plano/preco, salva o cofre de todos
    // os beneficios ativos; DEPOIS, confere um por um e restaura se algo
    // tiver sido afetado. So site_settings plan_* muda aqui: preco novo
    // vale pra compra nova, nunca encurta quem ja pagou.
    benefits222_snapshot_all('antes:save_plans_config222');
    foreach (['plan1', 'plan2', 'plan3'] as $k) {
        setting_set("plan_{$k}_days", (string)max(2, (int)$cfg[$k]['days']));
        setting_set("plan_{$k}_price", number_format((float)$cfg[$k]['price'], 2, '.', ''));
        setting_set("plan_{$k}_active", !empty($cfg[$k]['active']) ? '1' : '0');
    }
    setting_set("plan_express_hours", (string)max(1, (int)$cfg['express']['hours']));
    setting_set("plan_express_price", number_format((float)$cfg['express']['price'], 2, '.', ''));
    setting_set("plan_express_active", !empty($cfg['express']['active']) ? '1' : '0');
    benefits222_verify_and_restore('depois:save_plans_config222'); // nº 222: conferencia pos-alteracao de planos
}
// ---------- Pedido nº 125: AFILIADOS 'Compartilhe e ganhe' ----------
// Premio CONFIGURAVEL pelo dono no admin (site_settings affiliate_reward_minutes,
// padrao 20 min) por convidado que publicar o PRIMEIRO grupo aprovado.
// Convidado nao paga nada e ganha +6h no primeiro anuncio gratis.
// Teto de ganho do afiliado: 48h/mes (2880 min). Saldo em minutos fica em
// users.affiliate_balance_minutes, acumula no Meu Painel e e usado quando
// o dono do saldo quiser, como tempo de destaque do grupo dele.
function affiliate_reward_minutes(): int { $v=(int)(setting_get('affiliate_reward_minutes') ?? 20); if($v<1)$v=20; if($v>1440)$v=1440; return $v; }
function affiliate_bonus_hours(): int { return 6; }
function affiliate_cap_minutes(): int { return 48*60; }
function affiliate_fmt_minutes(int $m): string { if($m<=0) return '0 min'; $h=intdiv($m,60); $r=$m%60; if($h>0 && $r>0) return $h.'h '.$r.'min'; if($h>0) return $h.'h'; return $m.' min'; }
function affiliate_code_for_user(int $uid): string {
    if($uid<=0) return '';
    try { $st=db()->prepare("SELECT affiliate_code FROM users WHERE id=?"); $st->execute([$uid]); $c=trim((string)($st->fetchColumn() ?: '')); if($c!=='') return $c;
        $c='AG'.strtoupper(substr(hash('sha256','achegrupo-aff-'.$uid.'-'.bin2hex(random_bytes(4))),0,6)).$uid;
        db()->prepare("UPDATE users SET affiliate_code=? WHERE id=?")->execute([$c,$uid]); return $c;
    } catch(Throwable $e){ return 'AG'.$uid; }
}
function affiliate_link_for_user(int $uid): string { $code=affiliate_code_for_user($uid); return site_base().'/?p=criar-conta&ref='.urlencode($code); }
function affiliate_user_by_code(string $code): ?array { $code=trim($code); if($code==='') return null; try{$st=db()->prepare("SELECT * FROM users WHERE affiliate_code=?"); $st->execute([$code]); $u=$st->fetch(PDO::FETCH_ASSOC); return $u?:null;}catch(Throwable $e){return null;} }
function affiliate_balance_minutes(int $uid): int { try{$st=db()->prepare("SELECT affiliate_balance_minutes FROM users WHERE id=?"); $st->execute([$uid]); return max(0,(int)($st->fetchColumn()?:0));}catch(Throwable $e){return 0;} }
function affiliate_month_earned(int $uid): int { try{$st=db()->prepare("SELECT COALESCE(SUM(reward_minutes),0) FROM referrals125 WHERE referrer_user_id=? AND status='rewarded' AND rewarded_at>=?"); $st->execute([$uid,date('Y-m-01 00:00:00')]); return (int)$st->fetchColumn();}catch(Throwable $e){return 0;} }
function affiliate_stats(int $uid): array { $out=['invited'=>0,'published'=>0,'earned_total'=>0]; try{$st=db()->prepare("SELECT COUNT(*) c, COALESCE(SUM(CASE WHEN status='rewarded' THEN 1 ELSE 0 END),0) pub, COALESCE(SUM(reward_minutes),0) earn FROM referrals125 WHERE referrer_user_id=?"); $st->execute([$uid]); $r=$st->fetch(PDO::FETCH_ASSOC); if($r){$out=['invited'=>(int)$r['c'],'published'=>(int)$r['pub'],'earned_total'=>(int)$r['earn']];}}catch(Throwable $e){} return $out; }
function affiliate_register_referral(int $referrerId, int $referredId, string $code): void {
    if($referrerId<=0||$referredId<=0||$referrerId===$referredId) return;
    // Pedido nº 245: ANTIFRAUDE DE APARELHO — convidado no MESMO
    // navegador/celular de quem convidou NAO gera premio. Sinais: (a) o
    // cookie de aparelho (achegrupo_dev245) gravado no clique do convite
    // e mantido no cadastro e igual ao aparelho conhecido de quem
    // convidou; (b) fingerprint (navegador+idioma) igual E mesmo IP.
    $fraud245 = 0; $dev245 = trim((string)($_COOKIE['achegrupo_dev245'] ?? ''));
    try {
        $ru = db()->prepare("SELECT device_id245, device_fp245 FROM users WHERE id=?"); $ru->execute([$referrerId]); $rrow = $ru->fetch(PDO::FETCH_ASSOC) ?: [];
        $refDev = trim((string)($rrow['device_id245'] ?? '')); $refFp = trim((string)($rrow['device_fp245'] ?? ''));
        $clickDev = trim((string)($_COOKIE['achegrupo_refdev245'] ?? ''));
        $myFp = device_fp245();
        if ($dev245 !== '' && (($refDev !== '' && hash_equals($refDev, $dev245)) || ($clickDev !== '' && hash_equals($clickDev, $dev245) && $refDev !== '' && hash_equals($refDev, $clickDev)))) $fraud245 = 1;
        if (!$fraud245 && $refFp !== '' && $myFp !== '' && hash_equals($refFp, $myFp)) {
            $ipRef = trim((string)($_SESSION['aff_ref_ip245'] ?? '')); $ipMe = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
            if ($ipRef !== '' && $ipMe !== '' && $ipRef === $ipMe) $fraud245 = 1;
        }
        // Guarda o aparelho DESTA conta (serve de referencia pros convites dela).
        if ($dev245 !== '') db()->prepare("UPDATE users SET device_id245=?, device_fp245=? WHERE id=?")->execute([$dev245, $myFp, $referredId]);
    } catch (Throwable $e) {}
    try{ db()->prepare("INSERT INTO referrals125 (referrer_user_id,referred_user_id,ref_code,status,device_fraud245,referred_device245) VALUES (?,?,?, ?, ?, ?)")->execute([$referrerId,$referredId,$code, $fraud245 ? 'fraud245' : 'registered', $fraud245, $dev245]);
        db()->prepare("UPDATE users SET referred_by=? WHERE id=?")->execute([$referrerId,$referredId]);
    }catch(Throwable $e){}
}
// Pedido nº 245: fingerprint simples do navegador (UA + idioma) e o
// aparelho atual do usuario logado, registrado a cada visita logada.
function device_fp245(): string { return hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')); }
function device_touch245(int $uid): void {
    if ($uid <= 0) return;
    $dev = trim((string)($_COOKIE['achegrupo_dev245'] ?? '')); if ($dev === '') return;
    try { $st = db()->prepare("SELECT device_id245 FROM users WHERE id=?"); $st->execute([$uid]); $cur = trim((string)($st->fetchColumn() ?: ''));
        if ($cur !== $dev) db()->prepare("UPDATE users SET device_id245=?, device_fp245=? WHERE id=?")->execute([$dev, device_fp245(), $uid]);
    } catch (Throwable $e) {}
}
function affiliate_on_first_group(int $referredId, int $groupId): void {
    // So o PRIMEIRO grupo aprovado do convidado rende premio e bonus.
    try{
        $cnt=db()->prepare("SELECT COUNT(*) FROM groups_whats WHERE user_id=? AND status='approved'"); $cnt->execute([$referredId]); if((int)$cnt->fetchColumn()!==1) return;
        $st=db()->prepare("SELECT * FROM referrals125 WHERE referred_user_id=?"); $st->execute([$referredId]); $ref=$st->fetch(PDO::FETCH_ASSOC); if(!$ref||($ref['status']??'')==='rewarded') return;
        $referrerId=(int)$ref['referrer_user_id']; if($referrerId<=0) return;
        // Pedido nº 245: antifraude de aparelho — mesmo navegador/celular
        // de quem convidou: convite marcado, NENHUM dos dois ganha.
        if ((int)($ref['device_fraud245'] ?? 0) === 1 || ($ref['status'] ?? '') === 'fraud245') return;
        // Pedido nº 245: PREMIO NOVO (substitui os minutos do nº 125 e o
        // bonus direto de +6h do nº 201): QUEM CONVIDOU e O CONVIDADO
        // ganham IMPULSOS DE 1 HORA (1 impulso = 1h de destaque), na
        // quantidade configurada pelo dono no admin (Afiliados). O premio
        // cai no SALDO DE IMPULSOS do afiliado (users.affiliate_impulses245)
        // dos dois e e usado pelo pop-up 'Usar meu saldo'.
        $per245 = affiliate_reward_hours245();
        $remainingImp245 = intdiv(affiliate_cap_minutes(), 60) - intdiv(affiliate_month_earned($referrerId), 60); if($remainingImp245<0)$remainingImp245=0;
        $rewardImp245 = min($per245, $remainingImp245);
        db()->prepare("UPDATE referrals125 SET status='rewarded', reward_minutes=?, bonus_hours=?, first_group_id=?, rewarded_at=? WHERE id=?")->execute([$rewardImp245*60,$per245,$groupId,date('Y-m-d H:i:s'),(int)$ref['id']]);
        if($rewardImp245>0){ affiliate_impulses_credit245($referrerId,$rewardImp245);
            try{ db()->prepare("INSERT INTO notifications (user_id,group_id,type,source,title,body) VALUES (?,?, 'affiliate_reward','sistema',?,?)")->execute([$referrerId,$groupId,'Você ganhou '.$rewardImp245.($rewardImp245===1?' impulso':' impulsos').' de 1 hora!','Um convidado seu publicou o primeiro grupo e você ganhou '.$rewardImp245.($rewardImp245===1?' impulso':' impulsos').' de 1 hora no Compartilhe e ganhe. Use quando quiser pelo botão Usar meu saldo.']); }catch(Throwable $e){}
        }
        if($per245>0){ affiliate_impulses_credit245($referredId,$per245);
            try{ db()->prepare("INSERT INTO notifications (user_id,group_id,type,source,title,body) VALUES (?,?, 'affiliate_reward','sistema',?,?)")->execute([$referredId,$groupId,'Você ganhou '.$per245.($per245===1?' impulso':' impulsos').' de 1 hora!','Você publicou seu primeiro grupo pelo convite de um afiliado e ganhou '.$per245.($per245===1?' impulso':' impulsos').' de 1 hora de destaque. Use quando quiser pelo botão Usar meu saldo, na página Compartilhe e ganhe.']); }catch(Throwable $e){}
        }
    }catch(Throwable $e){}
}
function affiliate_use_balance(int $uid, int $groupId, int $minutes): bool {
    if($minutes<=0) return false; $bal=affiliate_balance_minutes($uid); if($bal<$minutes) return false;
    $st=db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'"); $st->execute([$groupId,$uid]); $g=$st->fetch(PDO::FETCH_ASSOC); if(!$g) return false;
    $secs=$minutes*60;
    if(is_highlight($g)){ $until=date('Y-m-d H:i:s',strtotime($g['highlight_until'])+$secs); db()->prepare("UPDATE groups_whats SET highlight_until=?, expired_at=NULL WHERE id=?")->execute([$until,$groupId]); }
    elseif(!empty($g['highlight_until']) && strtotime($g['highlight_until'])<=time()){ $until=date('Y-m-d H:i:s',time()+$secs); db()->prepare("UPDATE groups_whats SET highlight_until=?, highlight_warned_at=NULL, highlight_expired_notified_at=NULL, expired_at=NULL WHERE id=?")->execute([$until,$groupId]); }
    else { $until=date('Y-m-d H:i:s',time()+$secs); db()->prepare("UPDATE groups_whats SET highlight_until=?, expired_at=NULL WHERE id=?")->execute([$until,$groupId]); } // nº 201: saldo vira DESTAQUE a partir de agora
    db()->prepare("UPDATE users SET affiliate_balance_minutes=affiliate_balance_minutes-? WHERE id=?")->execute([$minutes,$uid]);
    // Pedido nº 222: uso LEGITIMO do saldo — o cofre acompanha a baixa
    // (forceExact) e o novo destaque entra protegido; sem isto a
    // conferencia confundiria gasto voluntario com perda por acidente.
    benefits222_snapshot_balance($uid, 'affiliate_use_balance222', true);
    benefits222_snapshot_highlight($groupId, 'affiliate_use_balance222');
    return true;
}
// ---------- Pedido nº 245: SALDO DE IMPULSOS DE 1H DO AFILIADO ----------
// Quantidade de impulsos de 1h do premio, editavel pelo dono no admin
// (aba Afiliados): site_settings affiliate_reward_hours245, padrao 1.
function affiliate_reward_hours245(): int { $v=(int)(setting_get('affiliate_reward_hours245') ?? 1); if($v<1)$v=1; if($v>48)$v=48; return $v; }
// Saldo em impulsos de 1h. MIGRACAO (uma vez por usuario): o saldo
// antigo em minutos NAO se perde — cada 60 min viram 1 impulso e o
// resto (<60 min) continua em affiliate_balance_minutes, usavel pelo
// caminho antigo. A baixa dos minutos convertidos e registrada no
// cofre do nº 222 com forceExact, pra conferencia nao 'restaurar'
// minuto ja convertido em impulso.
function affiliate_impulses_balance245(int $uid): int {
    if ($uid <= 0) return 0;
    try {
        $st = db()->prepare("SELECT affiliate_impulses245, affiliate_imp_migrated245, affiliate_balance_minutes FROM users WHERE id=?"); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); if (!$r) return 0;
        if ((int)($r['affiliate_imp_migrated245'] ?? 0) !== 1) {
            $mins = max(0, (int)($r['affiliate_balance_minutes'] ?? 0)); $conv = intdiv($mins, 60);
            if ($conv > 0) {
                db()->prepare("UPDATE users SET affiliate_impulses245 = COALESCE(affiliate_impulses245,0) + ?, affiliate_balance_minutes = affiliate_balance_minutes - ?, affiliate_imp_migrated245 = 1 WHERE id=?")->execute([$conv, $conv * 60, $uid]);
                benefits222_snapshot_balance($uid, 'affiliate245_migracao_minutos', true);
            } else {
                db()->prepare("UPDATE users SET affiliate_imp_migrated245 = 1 WHERE id=?")->execute([$uid]);
            }
            $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC) ?: $r;
        }
        return max(0, (int)($r['affiliate_impulses245'] ?? 0));
    } catch (Throwable $e) { return 0; }
}
function affiliate_impulses_credit245(int $uid, int $qty): bool {
    if ($uid <= 0 || $qty <= 0) return false;
    affiliate_impulses_balance245($uid); // garante a migracao antes de somar
    try { db()->prepare("UPDATE users SET affiliate_impulses245 = COALESCE(affiliate_impulses245,0) + ? WHERE id=?")->execute([$qty, $uid]); return true; } catch (Throwable $e) { return false; }
}
// Usa impulsos de 1h do afiliado em VARIOS grupos de uma vez (pop-up
// 'Usar meu saldo'): $alloc = [group_id => qtd]. Debito atomico do
// total; cada impulso soma 1h no highlight_until do grupo (por cima do
// destaque ativo, se houver). Tudo ou nada.
function affiliate_impulses_use245(int $uid, array $alloc): bool {
    if ($uid <= 0 || !$alloc) return false;
    $total = 0; foreach ($alloc as $q) { $q = (int)$q; if ($q < 0) return false; $total += $q; }
    if ($total <= 0) return false;
    if (affiliate_impulses_balance245($uid) < $total) return false;
    $groups = [];
    foreach ($alloc as $gid => $q) {
        $q = (int)$q; if ($q <= 0) continue;
        $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'"); $st->execute([(int)$gid, $uid]); $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return false; $groups[(int)$gid] = [$g, $q];
    }
    if (!$groups) return false;
    $up = db()->prepare("UPDATE users SET affiliate_impulses245 = affiliate_impulses245 - " . (int)$total . " WHERE id=? AND COALESCE(affiliate_impulses245,0) >= " . (int)$total);
    $up->execute([$uid]); if ($up->rowCount() < 1) return false;
    foreach ($groups as $gid => [$g, $q]) {
        $base = (!empty($g['highlight_until']) && strtotime($g['highlight_until']) > time()) ? strtotime($g['highlight_until']) : time();
        $until = date('Y-m-d H:i:s', $base + $q * 3600);
        db()->prepare("UPDATE groups_whats SET highlight_until=?, highlight_warned_at=NULL, highlight_expired_notified_at=NULL, expired_at=NULL WHERE id=?")->execute([$until, $gid]);
        benefits222_snapshot_highlight($gid, 'affiliate_impulses_use245');
        try { fb_promo_enqueue_172($gid); } catch (Throwable $e) {}
    }
    return true;
}
// ---------- Pedido nº 32: carrossel de BANNERS na inicial + gestao no admin ----------
// Banners do PROPRIO dono (avisos e anuncios dele): retangulares, largos e
// baixos (1200x400, 3:1, recorte automatico no upload), num carrossel que
// fica EMBAIXO das categorias da pagina inicial, antes dos grupos. O
// carrossel passa sozinho e a pessoa tambem passa com o dedo (rolagem com
// snap). Banner pode ter LINK opcional (quando e anuncio). A gestao completa
// (enviar, trocar a imagem, editar titulo/link/ordem/ativo, apagar e
// reordenar) fica em ?p=admin e vale na hora, sem cache entre paginas.
function home_banners(bool $onlyActive = false): array {
    try {
        $sql = "SELECT * FROM home_banners" . ($onlyActive ? " WHERE is_active = 1" : "") . " ORDER BY sort_order ASC, id ASC";
        return db()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
}
function banner_valid_link(string $raw): ?string {
    $s = trim($raw);
    if ($s === '') return '';
    if (!preg_match('#^https?://#i', $s)) return null;
    if (filter_var($s, FILTER_VALIDATE_URL) === false) return null;
    return $s;
}
function banner_delete_file(string $path): void {
    if (preg_match('#^uploads/homebanner-[a-f0-9]+\.(jpg|webp)$#', $path)) {
        $f = __DIR__ . '/' . $path;
        if (is_file($f)) @unlink($f);
    }
}
function home_banners_html(): string {
    $rows = home_banners(true);
    if (!$rows) return '';
    $n = count($rows);
    $real = []; $dots = '';
    foreach ($rows as $i => $b) {
        $img = '<img width="1200" height="400" src="' . e(site_base() . '/' . ltrim((string)$b['image_url'], '/')) . '" alt="' . e((string)($b['title'] ?? '') !== '' ? (string)$b['title'] : 'Aviso do AcheLinks Grupos WhatsApp') . '" loading="' . ($i === 0 ? 'eager' : 'lazy') . '" decoding="async"' . ($i === 0 ? ' fetchpriority="high"' : '') . '>';
        $link = trim((string)($b['link_url'] ?? ''));
        $real[] = $link !== ''
            ? '<a class="bc-slide" href="' . e($link) . '" target="_blank" rel="noopener sponsored">' . $img . '</a>'
            : '<span class="bc-slide">' . $img . '</span>';
        if ($n > 1) $dots .= '<button type="button" class="bc-dot' . ($i === 0 ? ' on' : '') . '" data-i="' . $i . '" aria-label="Banner ' . ($i + 1) . '"></button>';
    }
    if ($n === 1) {
        return '<section class="banner-carousel" aria-label="Avisos e anúncios"><div class="bc-track" id="bcTrack">' . $real[0] . '</div></section>';
    }
    // Pedido nº 71: carrossel INFINITO. Os banners sao renderizados 3 vezes
    // (copia, conjunto real, copia). A rolagem comeca no conjunto do meio e,
    // quando o visitante (no dedo ou no automatico) entra numa das copias, o
    // script recentraliza SEM animacao pro slide equivalente do conjunto do
    // meio: o ciclo 1,2,1,2... nunca chega num fim e nunca volta bruscamente
    // pro comeco. Copias marcadas aria-hidden e fora da tabulacao.
    $clone = function (string $html): string {
        $html = preg_replace('/^<a /', '<a aria-hidden="true" tabindex="-1" ', $html, 1);
        return preg_replace('/^<span /', '<span aria-hidden="true" ', $html, 1);
    };
    $slides = '';
    foreach ($real as $s) $slides .= $clone($s);
    foreach ($real as $s) $slides .= $s;
    foreach ($real as $s) $slides .= $clone($s);
    $h = '<section class="banner-carousel" aria-label="Avisos e anúncios"><div class="bc-track" id="bcTrack">' . $slides . '</div>';
    $h .= '<div class="bc-dots" id="bcDots">' . $dots . '</div>'
        . '<script>(function(){var t=document.getElementById("bcTrack"),d=document.getElementById("bcDots");if(!t)return;var n=' . $n . ',idx=0,lastTouch=0,settle=null;'
        . 'function W(){return Math.max(1,t.clientWidth);}'
        . 'function raw(){return Math.round(t.scrollLeft/W());}'
        . 'function real(r){return ((r%n)+n)%n;}'
        . 'function paint(){if(!d)return;var ri=real(raw());for(var j=0;j<d.children.length;j++)d.children[j].classList.toggle("on",j===ri);}'
        . 'function jump(r){var ri=real(r),target=n+ri;if(target===r)return;var st=t.style.scrollSnapType;t.style.scrollSnapType="none";t.scrollTo({left:W()*target,behavior:"auto"});void t.offsetWidth;t.style.scrollSnapType=st;paint();}'
        . 'function go(r){t.scrollTo({left:W()*r,behavior:"smooth"});}'
        . 'function recenter(){jump(raw());}'
        . 't.style.scrollSnapType="none";t.scrollTo({left:W()*n,behavior:"auto"});void t.offsetWidth;t.style.scrollSnapType="";paint();'
        . 't.addEventListener("scroll",function(){paint();if(settle)clearTimeout(settle);settle=setTimeout(recenter,140);},{passive:true});'
        . 'if("onscrollend" in window)t.addEventListener("scrollend",recenter);'
        . 't.addEventListener("pointerdown",function(){lastTouch=Date.now();},{passive:true});'
        . 't.addEventListener("touchstart",function(){lastTouch=Date.now();},{passive:true});'
        . 'window.addEventListener("resize",function(){recenter();});'
        . 'if(d){for(var k=0;k<d.children.length;k++)(function(k){d.children[k].addEventListener("click",function(){lastTouch=Date.now();go(n+k);});})(k);}'
        . 'setInterval(function(){if(document.hidden)return;if(Date.now()-lastTouch<8000)return;go(raw()+1);},5000);})();</script>';
    return $h . '</section>';
}

// Planos de destaque ATIVOS, no formato [dias => preco] usado no site todo.
function plans(): array {
    $out = [];
    foreach (['plan1', 'plan2', 'plan3'] as $k) {
        $p = plans_config()[$k];
        if (!empty($p['active']) && (float)$p['price'] > 0) $out[(int)$p['days']] = (float)$p['price'];
    }
    ksort($out);
    return $out;
}
function parse_brl_price(string $raw): ?float {
    $s = trim(str_replace(['R$', ' '], '', $raw));
    if ($s === '') return null;
    if (str_contains($s, ',')) $s = str_replace('.', '', $s); // milhar com ponto
    $s = str_replace(',', '.', $s);
    if (!is_numeric($s)) return null;
    $v = (float)$s;
    return ($v > 0 && $v <= 100000) ? round($v, 2) : null;
}

// ---------- Pedido nº 7: oferta automatica quando o prazo esta acabando ----------
// Quando o prazo esta PERTO DE ACABAR (gratis: faltando 6h ou menos; pago:
// faltando 2 dias ou menos), o sistema oferece a extensao pro anunciante sem
// atendimento: aviso no painel (tabela notifications) + e-mail, com a
// pergunta "Quer que seu grupo fique mais tempo?", os CLIQUES que o grupo ja
// recebeu (pra pessoa ver o valor antes de decidir) e os planos pra continuar
// (7 dias R$ 9,90 · 20 dias R$ 19,90 · 30 dias R$ 29,90, alem da prorrogacao
// expressa do pedido nº 8), com botoes diretos pro checkout proprio com
// Pix do site (pedido nº 109) no painel. Quando o prazo ACABA, vai um lembrete final com o mesmo convite
// pra reativar. Cada aviso sai UMA vez por ciclo de prazo: os marcadores
// *_warned_at / *_expired_notified_at sao limpos quando um pagamento novo
// e ativado (activate_paid_period), entao a renovacao rearma os avisos.
/* Pedido nº 28: benefícios SEMPRE antes dos planos/preços. */ function plan_benefits_text(): string { return "Por que destacar no AcheLinks Grupos WhatsApp?
1) Sem anúncios atrapalhando: este site não é cheio de propaganda — navegação limpa e rápida, e as pessoas preferem usar aqui.
2) Visibilidade: quem destaca aparece primeiro — na home e no topo das categorias e da busca.
3) Pessoas reais: público de verdade procurando grupo, só com grupos de verdade, num ambiente limpo e organizado.
4) Topo da categoria: seu grupo no topo da categoria dele — quando alguém clica na categoria do seu grupo, ele aparece primeiro, lá em destaque no topo daquela categoria, com o selo Premium.
5) Divulgação no Facebook: seu grupo divulgado também no Facebook — a página Ache Grupos publica um post com a foto do seu grupo e o link dele aqui no AcheLinks Grupos WhatsApp, pra mais gente conhecer e entrar."; } function plan_benefits_list_html(): string { return '<strong>Por que destacar no AcheLinks Grupos WhatsApp?</strong><br>1) <strong>Sem anúncios atrapalhando:</strong> este site não é cheio de propaganda — navegação limpa e rápida, e as pessoas preferem usar aqui.<br>2) <strong>Visibilidade:</strong> quem destaca aparece primeiro — na home e no topo das categorias e da busca.<br>3) <strong>Pessoas reais:</strong> público de verdade procurando grupo, só com grupos de verdade, num ambiente limpo e organizado.<br>4) <strong>Topo da categoria:</strong> seu grupo no topo da categoria dele — quando alguém clica na categoria do seu grupo, ele aparece primeiro, lá em destaque no topo daquela categoria, com o selo Premium.<br>5) <strong>Divulgação no Facebook:</strong> seu grupo divulgado também no Facebook — a página Ache Grupos publica um post com a foto do seu grupo e o link dele aqui no AcheLinks Grupos WhatsApp, pra mais gente conhecer e entrar.'; } function plan_benefits_html(): string { return '<div class="box plan-benefits"><h3>Por que destacar no AcheLinks Grupos WhatsApp?</h3><p>1) <strong>Sem anúncios atrapalhando:</strong> este site não é cheio de propaganda — navegação limpa e rápida, e as pessoas preferem usar aqui.</p><p>2) <strong>Visibilidade:</strong> quem destaca aparece primeiro — na home e no topo das categorias e da busca.</p><p>3) <strong>Pessoas reais:</strong> público de verdade procurando grupo, só com grupos de verdade, num ambiente limpo e organizado.</p><p>4) <strong>Topo da categoria:</strong> seu grupo no topo da categoria dele — quando alguém clica na categoria do seu grupo, ele aparece primeiro, lá em destaque no topo daquela categoria, com o selo Premium.</p><p>5) <strong>Divulgação no Facebook:</strong> seu grupo divulgado também no Facebook — a página Ache Grupos publica um post com a foto do seu grupo e o link dele aqui no AcheLinks Grupos WhatsApp, pra mais gente conhecer e entrar.</p></div>'; }
/* Pedido nº 199: versao RECOLHIDA da caixa de beneficios, SO pro checkout:
   titulo + 3 primeiros motivos visiveis; motivos 4 e 5 ficam escondidos
   atras do botao Expandir/Recolher, pra caixa nao empurrar o CPF e o
   botao de pagamento pra baixo. */
function plan_benefits_collapsed_html_199(): string { return '<div class="box plan-benefits plan-benefits-199"><h3>Por que destacar no AcheLinks Grupos WhatsApp?</h3><p>1) <strong>Sem anúncios atrapalhando:</strong> este site não é cheio de propaganda — navegação limpa e rápida, e as pessoas preferem usar aqui.</p><p>2) <strong>Visibilidade:</strong> quem destaca aparece primeiro — na home e no topo das categorias e da busca.</p><p>3) <strong>Pessoas reais:</strong> público de verdade procurando grupo, só com grupos de verdade, num ambiente limpo e organizado.</p><div id="pbMore199" hidden><p>4) <strong>Topo da categoria:</strong> seu grupo no topo da categoria dele — quando alguém clica na categoria do seu grupo, ele aparece primeiro, lá em destaque no topo daquela categoria, com o selo Premium.</p><p>5) <strong>Divulgação no Facebook:</strong> seu grupo divulgado também no Facebook — a página Ache Grupos publica um post com a foto do seu grupo e o link dele aqui no AcheLinks Grupos WhatsApp, pra mais gente conhecer e entrar.</p></div><button type="button" id="pbBtn199" aria-expanded="false" aria-controls="pbMore199" style="background:#e9fbf0;color:#0a7a42;border:1px solid #bfe8cd;border-radius:999px;padding:8px 16px;font-weight:800;font-size:.9rem;cursor:pointer;margin-top:4px">Expandir &#9662;</button><script>(function(){var b=document.getElementById("pbBtn199"),m=document.getElementById("pbMore199");if(!b||!m)return;b.addEventListener("click",function(){var open=m.hidden;m.hidden=!open;b.setAttribute("aria-expanded",open?"true":"false");b.innerHTML=open?"Recolher &#9652;":"Expandir &#9662;";});})();</script></div>'; }
 /* Pedido nº 94: grupos REAIS publicados recentemente (prova social do checkout). So aprovados, visiveis, sem link quebrado e fora da area adulta. */
function checkout_recent_groups_94(): array {
    try {
        $st = db()->query("SELECT id, name, category, photo_url, is_adult, created_at FROM groups_whats WHERE status='approved' AND is_adult = 0 AND (link_status IS NULL OR link_status != 'broken') AND " . visible_sql() . " ORDER BY created_at DESC LIMIT 8");
        return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) { return []; }
}
function checkout_photo_url_94(array $g): string {
    $ph = trim(public_photo($g));
    if ($ph === '') return '';
    if (str_starts_with($ph, 'http://') || str_starts_with($ph, 'https://') || str_starts_with($ph, 'data:')) return $ph;
    return site_base() . '/' . ltrim($ph, '/');
}
/* Pedido nº 94: carrossel de avaliacoes (slides, passa sozinho) + notificacoes 'Novo grupo publicado' com foto e nome de grupos reais recentes. Cartao discreto, entra e sai sozinho, pointer-events none e acima da barra inferior: nao cobre o botao de pagar. */
function checkout_social_html_94(): string {
    $reviews = [
        ['Esse site me ajudou muito a divulgar meu grupo', 'Mariana S.'],
        ['Esse site tem muito alcance', 'Carlos E.'],
        ['Muita gente está clicando e entrando no meu grupo por causa desse site', 'Fernanda L.'],
        ['Divulgar aqui foi muito fácil, em poucos minutos meu grupo já estava no ar', 'Juliana R.'],
        ['Depois que destaquei, os cliques no meu grupo aumentaram bastante', 'Rafael M.'],
        ['Todo dia entra gente nova no meu grupo vindo desse site', 'Patrícia A.'],
        ['Valeu muito a pena, meu grupo cresceu depois que anunciei aqui', 'Diego F.'],
        ['O alcance é ótimo, meu grupo aparece pra muita gente', 'Camila T.'],
        ['Recebi muitos cliques e novos membros sem precisar ficar divulgando o link por aí', 'Lucas P.'],
    ];
    $slides = ''; $dots = '';
    foreach ($reviews as $i => $r) {
        $slides .= '<div class="chk94-slide"><div class="chk94-stars" aria-label="5 de 5 estrelas">&#9733;&#9733;&#9733;&#9733;&#9733;</div><p class="chk94-quote">&ldquo;' . e($r[0]) . '&rdquo;</p><p class="chk94-author">' . e($r[1]) . ' <span>&middot; anunciante no AcheLinks Grupos WhatsApp</span></p></div>';
        $dots .= '<button type="button" class="chk94-dot' . ($i === 0 ? ' on' : '') . '" data-i="' . $i . '" aria-label="Avaliação ' . ($i + 1) . '"></button>';
    }
    $recent = [];
    foreach (checkout_recent_groups_94() as $g) {
        $recent[] = ['name' => (string)$g['name'], 'category' => (string)($g['category'] ?? ''), 'photo' => checkout_photo_url_94($g)];
    }
    $json = json_encode($recent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';
    $h = '<style>'
        . '.chk94-reviews{margin:18px 0 6px;background:#fff;border:1px solid #e2e8e5;border-radius:16px;padding:16px 14px 12px;box-shadow:0 2px 8px rgba(0,0,0,.04);overflow:hidden}'
        . '.chk94-reviews h2{border:none;padding:0;margin:0 0 10px;font-size:1.08rem;display:block}'
        . '.chk94-track{display:flex;transition:transform .55s ease}'
        . '.chk94-slide{flex:0 0 100%;min-width:0;padding:2px 4px;text-align:center}'
        . '.chk94-stars{color:#f5b800;font-size:1.25rem;letter-spacing:3px;line-height:1}'
        . '.chk94-quote{font-size:1.05rem;line-height:1.5;margin:10px 0 6px;color:#24352b}'
        . '.chk94-author{margin:0;font-weight:700;color:#0a7a42}.chk94-author span{font-weight:400;color:#5b6b62}'
        . '.chk94-dots{display:flex;gap:6px;justify-content:center;margin-top:12px}'
        . '.chk94-dot{width:9px;height:9px;border-radius:50%;border:none;background:#cfe3d6;cursor:pointer;padding:0}.chk94-dot.on{background:#0a7a42}'
        . '.chk94-toast{position:fixed;left:12px;bottom:102px;z-index:55;display:flex;align-items:center;gap:10px;background:#fff;border:1px solid #d7f2df;border-radius:14px;box-shadow:0 10px 26px rgba(6,61,36,.16);padding:9px 13px 9px 9px;max-width:min(300px,78vw);pointer-events:none;opacity:0;transform:translateY(14px);transition:opacity .45s ease,transform .45s ease}'
        . '.chk94-toast.show{opacity:1;transform:translateY(0)}'
        . '.chk94-toast img{width:44px;height:44px;border-radius:50%;object-fit:cover;flex:none;background:#e9fbf0;border:2px solid #d7f2df}'
        . '.chk94-toast .chk94-init{width:44px;height:44px;border-radius:50%;flex:none;background:#25D366;color:#04331b;font-weight:900;display:grid;place-items:center;font-size:1.1rem}'
        . '.chk94-toast strong{display:block;font-size:.72rem;color:#0a7a42;text-transform:uppercase;letter-spacing:.04em}'
        . '.chk94-toast span{display:block;font-size:.9rem;font-weight:700;color:#111b16;line-height:1.25;overflow-wrap:anywhere}'
        . '.chk94-toast small{display:block;color:#5b6b62;font-size:.78rem}'
        . '@media(prefers-reduced-motion:reduce){.chk94-track,.chk94-toast{transition:none}}'
        . '</style>'
        . '<section class="chk94-reviews" aria-label="Avaliações de anunciantes"><h2>Quem anuncia, recomenda</h2><div class="chk94-track" id="chk94Track">' . $slides . '</div><div class="chk94-dots" id="chk94Dots">' . $dots . '</div></section>'
        . '<div class="chk94-toast" id="chk94Toast" role="status" aria-live="polite"></div>'
        . '<script>(function(){var track=document.getElementById("chk94Track");var dots=document.querySelectorAll(".chk94-dot");var total=' . count($reviews) . ';var cur=0;function go(i){cur=(i+total)%total;if(track)track.style.transform="translateX(-"+(cur*100)+"%)";dots.forEach(function(d,j){d.classList.toggle("on",j===cur);});}dots.forEach(function(d){d.addEventListener("click",function(){go(+d.getAttribute("data-i"));restart();});});var timer=null;function restart(){if(timer)clearInterval(timer);timer=setInterval(function(){go(cur+1);},4500);}restart();'
        . 'var groups=' . $json . ';var toast=document.getElementById("chk94Toast");if(toast&&groups.length){var gi=0;function show(){var g=groups[gi%groups.length];gi++;toast.innerHTML="";var media;if(g.photo){media=document.createElement("img");media.src=g.photo;media.alt="";media.loading="lazy";}else{media=document.createElement("span");media.className="chk94-init";media.textContent=(g.name||"G").charAt(0).toUpperCase();}var txt=document.createElement("div");var st=document.createElement("strong");st.textContent="Novo grupo publicado";var nm=document.createElement("span");nm.textContent=g.name;txt.appendChild(st);txt.appendChild(nm);if(g.category){var sm=document.createElement("small");sm.textContent=g.category;txt.appendChild(sm);}toast.appendChild(media);toast.appendChild(txt);toast.classList.add("show");setTimeout(function(){toast.classList.remove("show");},4200);}setTimeout(function(){show();setInterval(show,9000);},2600);}})();</script>';
    return $h;
}
/* Pedido nº 213 (dono, 2026-12-24 17:26): os anunciozinhos de atividade do
   checkout (nº 94) TAMBEM na PAGINA INICIAL, com a atividade REAL do site:
   grupo novo publicado e grupo que virou Premium (pagamento aprovado em
   payments, paid_at — fato real, nada inventado). REGRA DO DONO: quem esta
   vendo NUNCA ve o proprio anuncio — com usuario logado, TODOS os grupos
   dele (user_id) ficam fora da lista, nos dois tipos de evento; visitante
   sem conta nao tem grupo proprio, entao ve a atividade geral. So grupos
   aprovados, no ar, sem link quebrado e fora da area adulta (mesma base
   do nº 94). Pop-up compacto, com foto e nome, em intervalos, acima da
   barra inferior e com pointer-events:none — nao cobre botoes. */
function home_activity_events_213(int $excludeUserId = 0): array {
    $events = [];
    try {
        $exSql = $excludeUserId > 0 ? " AND user_id <> " . $excludeUserId : "";
        $st = db()->query("SELECT id, name, category, photo_url, created_at FROM groups_whats WHERE status='approved' AND is_adult = 0 AND (link_status IS NULL OR link_status != 'broken') AND " . visible_sql() . $exSql . " ORDER BY created_at DESC LIMIT 8");
        foreach (($st ? $st->fetchAll(PDO::FETCH_ASSOC) : []) as $g) {
            $events[] = ['kind' => 'new', 'label' => 'Novo grupo publicado', 'name' => (string)$g['name'], 'category' => (string)($g['category'] ?? ''), 'photo' => checkout_photo_url_94($g), 'ts' => (int)(strtotime((string)($g['created_at'] ?? '')) ?: 0)];
        }
    } catch (Throwable $e) {}
    try {
        $exSqlP = $excludeUserId > 0 ? " AND gw.user_id <> " . $excludeUserId . " AND pay.user_id <> " . $excludeUserId : "";
        $st = db()->query("SELECT gw.id, gw.name, gw.category, gw.photo_url, COALESCE(pay.paid_at, pay.created_at) AS paid_when FROM payments pay JOIN groups_whats gw ON gw.id = pay.group_id WHERE pay.status='approved' AND gw.status='approved' AND gw.is_adult = 0 AND (gw.link_status IS NULL OR gw.link_status != 'broken') AND " . visible_sql('gw') . $exSqlP . " ORDER BY paid_when DESC LIMIT 8");
        foreach (($st ? $st->fetchAll(PDO::FETCH_ASSOC) : []) as $g) {
            $events[] = ['kind' => 'premium', 'label' => 'Grupo virou Premium', 'name' => (string)$g['name'], 'category' => (string)($g['category'] ?? ''), 'photo' => checkout_photo_url_94($g), 'ts' => (int)(strtotime((string)($g['paid_when'] ?? '')) ?: 0)];
        }
    } catch (Throwable $e) {}
    usort($events, fn($a, $b) => $b['ts'] <=> $a['ts']);
    $events = array_slice($events, 0, 10);
    /* Pedido nº 236 (dono, 2026-12-24 19:28): a lista entregue ao balaozinho
       ja nasce EMBARALHADA — nenhuma ordem fixa ou previsivel (nem a
       cronologica) chega a pagina; o sorteio a cada aparicao fica no JS
       de home_activity_html_213, sem repetir o mesmo grupo em seguida. */
    shuffle($events);
    return $events;
}
function home_activity_html_213(): string {
    $excludeUserId = 0;
    try { $u213 = current_user(); if ($u213) $excludeUserId = (int)$u213['id']; } catch (Throwable $e) {}
    $events = home_activity_events_213($excludeUserId);
    if (!$events) return '';
    $json = json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]';
    return '<style>'
        . '.home213-toast{position:fixed;left:12px;bottom:102px;z-index:55;display:flex;align-items:center;gap:10px;background:#fff;border:1px solid #d7f2df;border-radius:14px;box-shadow:0 10px 26px rgba(6,61,36,.16);padding:9px 13px 9px 9px;max-width:min(300px,78vw);pointer-events:none;opacity:0;transform:translateY(14px);transition:opacity .45s ease,transform .45s ease}'
        . '.home213-toast.show{opacity:1;transform:translateY(0)}'
        . '.home213-toast img{width:44px;height:44px;border-radius:50%;object-fit:cover;flex:none;background:#e9fbf0;border:2px solid #d7f2df}'
        . '.home213-toast .home213-init{width:44px;height:44px;border-radius:50%;flex:none;background:#25D366;color:#04331b;font-weight:900;display:grid;place-items:center;font-size:1.1rem}'
        . '.home213-toast strong{display:block;font-size:.72rem;color:#0a7a42;text-transform:uppercase;letter-spacing:.04em}'
        . '.home213-toast strong.prem{color:#b8860b}'
        . '.home213-toast span{display:block;font-size:.9rem;font-weight:700;color:#111b16;line-height:1.25;overflow-wrap:anywhere}'
        . '.home213-toast small{display:block;color:#5b6b62;font-size:.78rem}'
        . '@media(prefers-reduced-motion:reduce){.home213-toast{transition:none}}'
        . '</style>'
        . '<div class="home213-toast" id="home213Toast" role="status" aria-live="polite"></div>'
        . '<script>(function(){var events=' . $json . ';var toast=document.getElementById("home213Toast");if(!toast||!events.length)return;var lastIdx=-1,lastName="";function pick213(){if(events.length===1)return 0;var idx=0,tries=0;do{idx=Math.floor(Math.random()*events.length);tries++;}while(tries<12&&(idx===lastIdx||(lastName&&events[idx].name===lastName)));return idx;}function show(){if(document.hidden)return;var idx=pick213();lastIdx=idx;var g=events[idx];lastName=g.name||"";toast.innerHTML="";var media;if(g.photo){media=document.createElement("img");media.src=g.photo;media.alt="";media.loading="lazy";media.onerror=function(){var s=document.createElement("span");s.className="home213-init";s.textContent=(g.name||"G").charAt(0).toUpperCase();if(media.parentNode)media.parentNode.replaceChild(s,media);};}else{media=document.createElement("span");media.className="home213-init";media.textContent=(g.name||"G").charAt(0).toUpperCase();}var txt=document.createElement("div");var st=document.createElement("strong");if(g.kind==="premium")st.className="prem";st.textContent=g.label;var nm=document.createElement("span");nm.textContent=g.name;txt.appendChild(st);txt.appendChild(nm);if(g.category){var sm=document.createElement("small");sm.textContent=g.category;txt.appendChild(sm);}toast.appendChild(media);toast.appendChild(txt);toast.classList.add("show");setTimeout(function(){toast.classList.remove("show");},4200);}setTimeout(function(){show();setInterval(show,9000);},2600);})();</script>';
}
/* Pedido nº 124: pagina de planos aprovada (mockup v4). Avaliacoes = as
   MESMAS frases do nº 94 (nada inventado aqui); publicados = grupos REAIS
   recentes da mesma consulta do nº 94 (checkout_recent_groups_94). */
function plans_reviews_124(): array {
    return [
        ['Esse site me ajudou muito a divulgar meu grupo', 'Mariana S.'],
        ['Esse site tem muito alcance', 'Carlos E.'],
        ['Muita gente está clicando e entrando no meu grupo por causa desse site', 'Fernanda L.'],
        ['Divulgar aqui foi muito fácil, em poucos minutos meu grupo já estava no ar', 'Juliana R.'],
        ['Depois que destaquei, os cliques no meu grupo aumentaram bastante', 'Rafael M.'],
        ['Todo dia entra gente nova no meu grupo vindo desse site', 'Patrícia A.'],
        ['Valeu muito a pena, meu grupo cresceu depois que anunciei aqui', 'Diego F.'],
        ['O alcance é ótimo, meu grupo aparece pra muita gente', 'Camila T.'],
        ['Recebi muitos cliques e novos membros sem precisar ficar divulgando o link por aí', 'Lucas P.'],
    ];
}
function plans_time_ago_124(string $createdAt): string {
    $ts = strtotime($createdAt);
    if (!$ts) return 'publicado agora';
    $diff = time() - $ts;
    if ($diff < 3600) return 'publicado agora';
    if ($diff < 86400) return 'publicado há ' . max(1, intdiv($diff, 3600)) . 'h';
    $d = intdiv($diff, 86400);
    return 'publicado há ' . $d . ($d === 1 ? ' dia' : ' dias');
}
function plans_reviews_html_124(): string {
    $slides = ''; $dots = '';
    foreach (plans_reviews_124() as $i => $r) {
        $ini = '';
        foreach (preg_split('//u', trim($r[1]), -1, PREG_SPLIT_NO_EMPTY) as $ch) { if (ctype_alpha($ch)) $ini .= $ch; if (strlen($ini) >= 2) break; }
        $slides .= '<div class="pl124-slide"><div class="pl124-stars" aria-label="5 de 5 estrelas">&#9733;&#9733;&#9733;&#9733;&#9733;</div>'
            . '<p class="pl124-quote">&ldquo;' . e($r[0]) . '&rdquo;</p>'
            . '<p class="pl124-author"><span class="pl124-ava">' . e(strtoupper($ini ?: 'A')) . '</span><span class="pl124-author-txt"><strong>' . e($r[1]) . '</strong><small>anunciante no AcheLinks Grupos WhatsApp</small></span></p></div>';
        $dots .= '<button type="button" class="pl124-dot' . ($i === 0 ? ' on' : '') . '" data-i="' . $i . '" aria-label="Avaliação ' . ($i + 1) . '"></button>';
    }
    return '<div class="pl124-reviews"><div class="pl124-track" id="pl124Track">' . $slides . '</div><div class="pl124-dots" id="pl124Dots">' . $dots . '</div></div>'
        . '<script>(function(){var t=document.getElementById("pl124Track");if(!t)return;var dots=document.querySelectorAll(".pl124-dot");var total=dots.length,cur=0,timer=null;function go(i){cur=(i+total)%total;t.style.transform="translateX(-"+(cur*100)+"%)";dots.forEach(function(d,j){d.classList.toggle("on",j===cur);});}function restart(){if(timer)clearInterval(timer);timer=setInterval(function(){go(cur+1);},4500);}dots.forEach(function(d){d.addEventListener("click",function(){go(+d.getAttribute("data-i"));restart();});});restart();})();</script>';
}
function plans_recent_html_124(): string {
    $rows = array_slice(checkout_recent_groups_94(), 0, 3);
    if (!$rows) return '';
    $h = '<div class="pl124-recent"><p class="pl124-recent-head">' . icon_svg('zap') . ' Publicados agora há pouco</p>';
    foreach ($rows as $g) {
        $ph = checkout_photo_url_94($g);
        $media = $ph !== ''
            ? '<img class="pl124-recent-img" src="' . e($ph) . '" alt="" loading="lazy">'
            : '<span class="pl124-recent-init">' . e(strtoupper(mb_substr((string)$g['name'], 0, 1))) . '</span>';
        $h .= '<div class="pl124-recent-row">' . $media . '<span class="pl124-recent-name">' . e((string)$g['name']) . '</span>'
            . '<span class="pl124-recent-when">' . icon_svg('check-circle') . ' ' . e(plans_time_ago_124((string)($g['created_at'] ?? ''))) . '</span></div>';
    }
    return $h . '</div>';
}
function expiry_plans_text(): string {
    $parts = [];
    foreach (plans() as $d => $price) $parts[] = $d . ' dias — R$ ' . number_format($price, 2, ',', '.');
    return implode(' · ', $parts);
}
function expiry_offer_body(array $g, string $situation): string {
    return 'Quer seu grupo no topo? ' . $situation . ' '
        . 'Seu grupo "' . $g['name'] . '" já recebeu ' . (int)$g['clicks'] . ' clique(s) no botão Entrar — é gente de verdade chegando ao seu grupo pelo AcheLinks Grupos WhatsApp. '
        . 'Pra ir pro topo, escolha no seu painel (pagamento com Pix aqui no site, ativação automática): '
        . plan_benefits_text() . chr(10) . chr(10) . expiry_plans_text() . '.' . (express_active() ? ' Opção mais barata e rápida: Impulso de 24h — Premium por 24 horas por R$ ' . number_format(express_price(), 2, ',', '.') . '.' : '');
}
// Notifica painel + e-mail SEM deduplicacao eterna: quem chama controla a
// frequencia pelos marcadores do grupo (ver process_expiry_offers,
// process_free_expiry e expire_highlights).
function notify_owner_expiry(array $g, string $type, string $title, string $body, string $emailBody = ''): bool {
    // Pedido nº 206: $body e o texto CURTO da notificacao (balaozinho);
    // $emailBody (opcional) e o texto completo, usado SO no e-mail.
    $st = db()->prepare("SELECT u.id, u.email, u.name FROM users u JOIN groups_whats gw ON gw.user_id=u.id WHERE gw.id=?");
    $st->execute([(int)$g['id']]);
    $owner = $st->fetch(PDO::FETCH_ASSOC);
    if (!$owner) return false;
    db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?,?, 'sistema', ?, ?)")
        ->execute([(int)$owner['id'], (int)$g['id'], $type, $title, $body]);
    $panelUrl = (cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br') . '/?p=painel';
    notify_email($owner['email'], $title, "Olá, {$owner['name']}!\n\n" . ($emailBody !== '' ? $emailBody : $body) . "\n\nContinuar agora: {$panelUrl}\n");
    return true;
}
// Aviso do plano PAGO acabando: faltando 2 dias (48h) ou menos pro
// highlight_until, uma vez por ciclo. O lembrete final de plano vencido sai
// em expire_highlights(), que e quem tira o grupo do destaque.
function process_expiry_offers(int $limit = 100): int {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' AND highlight_until IS NOT NULL ORDER BY highlight_until ASC LIMIT " . (int)$limit);
    $st->execute();
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $until = strtotime($g['highlight_until']);
        if ($until > time() && ($until - time()) <= 48 * 3600 && empty($g['highlight_warned_at'])) {
            $left = $until - time();
            $leftTxt = $left >= 86400 ? intdiv($left, 86400) . ' dia(s)' : intdiv($left, 3600) . 'h ' . intdiv($left % 3600, 60) . 'min';
            // Pedido nº 206 + nº 201: notificacao CURTA — o que acaba e o
            // DESTAQUE, o grupo segue no ar. O textao da oferta
            // (expiry_offer_body) vai SO no e-mail, nunca na notificacao.
            $expTitle206 = $left >= 86400 ? 'Faltam poucos dias pro seu destaque acabar' : 'Faltam poucas horas pro seu destaque acabar';
            $expBody206 = 'O destaque do grupo "' . $g['name'] . '" acaba em ' . $leftTxt . ' (' . date('d/m/Y H:i', $until) . '). Seu grupo continua no ar como grupo normal. Renove pelo painel pra manter o destaque.';
            if (notify_owner_expiry($g, 'highlight_expiring', $expTitle206, $expBody206,
                expiry_offer_body($g, 'O destaque do seu grupo vence em ' . $leftTxt . ' (' . date('d/m/Y H:i', $until) . ') e, sem renovação, ele perde o destaque — mas segue no ar como grupo normal.'))) {
                db()->prepare("UPDATE groups_whats SET highlight_warned_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), (int)$g['id']]);
                $n++;
            }
        }
    }
    return $n;
}

// ---------- Pedido nº 8: prorrogacao expressa de +24 horas por R$ 2,90 ----------
// Opcao mais barata e rapida, ao lado dos planos de 7/20/30 dias, oferecida
// quando o prazo (gratis ou pago) esta acabando. NAO e um plano de destaque:
// ela PRORROGA o prazo que o grupo ja tem — quem esta no dia gratis ganha
// +24h de visibilidade gratis (free_expires_at); quem esta num plano pago
// ganha +24h no vencimento do plano (highlight_until). Pagamento com Pix
// no checkout proprio do site (nº 109), ativacao automatica (confirm_payment).
// Nos pagamentos, a prorrogacao expressa e gravada com plan_days = 1
// (os planos de verdade sao 7/20/30, entao nao ha ambiguidade).
// Preco definido pelo dono em 2026-12-21; ele pode ajustar aqui.
function express_days(): int { return 1; } // sentinela nos pagamentos (plan_days=1)
// Pedido nº 25: preco e duracao da expressa tambem vem da configuracao do admin.
function express_price(): float { return (float)plans_config()['express']['price']; }
function express_hours(): int { return max(1, (int)plans_config()['express']['hours']); }
function express_active(): bool { return !empty(plans_config()['express']['active']); }
function is_express_days(int $days): bool { return $days === express_days(); }
function express_label(): string {
    $h = express_hours();
    $dur = $h % 24 === 0 ? '+' . intdiv($h, 24) . ($h === 24 ? ' dia' : ' dias') : '+' . $h . ' horas';
    return 'Impulso 24h — Premium por ' . $dur . ': R$ ' . number_format(express_price(), 2, ',', '.');
}
// Preco de qualquer opcao de checkout: dias de plano OU a prorrogacao expressa.
// Plano/expressa DESATIVADO no admin nao vende: retorna null e o checkout barra.
function checkout_price(int $days): ?float {
    if (is_express_days($days)) return express_active() ? express_price() : null;
    return plans()[$days] ?? null;
}
// Duracao em horas de uma opcao de checkout (pra gravar no pagamento).
function checkout_hours(int $days): ?int {
    if (is_express_days($days)) return express_active() ? express_hours() : null;
    return isset(plans()[$days]) ? $days * 24 : null;
}

function bump(string $kind): void {
    $day = date('Y-m-d');
    $st = db()->prepare("INSERT INTO analytics (day, kind, total) VALUES (?, ?, 1)
        ON CONFLICT(day, kind) DO UPDATE SET total = total + 1");
    // MySQL usa sintaxe propria; se falhar, tenta a dela.
    try { $st->execute([$day, $kind]); }
    catch (Throwable $e) {
        db()->prepare("INSERT INTO analytics (day, kind, total) VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE total = total + 1")->execute([$day, $kind]);
    }
}

// ---------- Pedido nº 5: gratis por apenas 1 dia (24h); quem fica e quem paga ----------
// Todo grupo aprovado (inclusive garimpado de outros sites, que entra pela
// mesma aprovacao) fica visivel de graca por 24h a partir da aprovacao
// (free_expires_at). Depois SOME do site sozinho: listas, busca, pagina do
// grupo e botao Entrar. So continua visivel quem esta PAGO, pelo prazo do
// plano (highlight_until: 7/20/30 dias). Pagar apos o gratis vencer faz o
// grupo voltar pelo prazo do plano.
function is_garimpado(array $g): bool {
    return ($g['source'] ?? '') === 'garimpado';
}
// Pedido nº 37: data fixa dos garimpados (sem prazo de 24h).
function garimpado_fixed_until(): string { return '9999-12-31 23:59:59'; }
function free_expires_ts(array $g): ?int {
    // Pedido nº 201: expiracao de 24h DESLIGADA nesta fase — todo grupo
    // aprovado fica no ar sem prazo gratis; free_expires_at vira fixo.
    return strtotime(garimpado_fixed_until());
}
function is_visible_on_site(array $g): bool {
    // Pedido nº 201: aprovado = no ar. Destaque (Premium) e periodo a parte;
    // sem destaque, o grupo segue visivel como normal, sem expirar em 24h.
    return ($g['status'] ?? '') === 'approved';
}
function free_countdown_text(array $g): string {
    // Pedido nº 201: sem contagem regressiva — o grupo nao sai do ar em 24h.
    return 'no ar, sem prazo de expiração';
}
// ---------- Pedido nº 11: grupo expirado sai do feed, mas fica no painel ----------
// Quando o prazo acaba (dia gratis OU plano pago), o grupo sai da pagina
// inicial, do feed de grupos, das categorias e da busca — isso ja e garantido
// por visible_sql()/is_visible_on_site(), usados em TODAS as listas publicas,
// na pagina do grupo, no botao Entrar e no sitemap. Mas o grupo NAO some do
// cadastro/painel do anunciante e NADA e apagado: no painel ele continua
// listado como EXPIRADO, com os cliques que recebeu, e com as opcoes bem
// visiveis "Fazer upgrade" (plano 7/20/30 dias) e "Prolongar" (expressa
// +24h por R$ 2,90) pra reativar pagando com Pix no site quando quiser.
function is_expired_group(array $g): bool {
    // Pedido nº 201: nesta fase nenhum grupo aprovado expira pelo tempo.
    return false;
}
function group_expired_at(array $g): ?int {
    if (!empty($g['expired_at'])) return strtotime($g['expired_at']);
    // Grupos expirados antes desta migracao: a vitrine fechou no maior prazo
    // que o grupo teve (vencimento do plano, se houve; senao, o dia gratis).
    $cands = [];
    if (!empty($g['highlight_until'])) $cands[] = strtotime($g['highlight_until']);
    $free = free_expires_ts($g);
    if ($free !== null) $cands[] = $free;
    return $cands ? max($cands) : null;
}
function visible_sql(string $alias = ''): string {
    $now = date('Y-m-d H:i:s');
    $dayAgo = date('Y-m-d H:i:s', time() - 86400);
    $a = $alias !== '' ? $alias . '.' : '';
    // Pedido nº 201: aprovado entra sempre, sem condicao de prazo gratis.
    return "(1=1)";
}
// ---------- Pedido nº 146: CONTA ABERTA dos grupos ----------
// O "total" antigo somava o CADASTRO INTEIRO (aprovados no ar, expirados
// de 24h, aguardando analise, bloqueados/rejeitados e testes) enquanto as
// paginas publicas so mostram quem esta NO AR — por isso os numeros nao
// batiam (ex.: falavam 91 grupos e a inicial mostrava ~21). A conta certa
// e ABERTA, sempre com a MESMA regra das listas publicas (fetch_groups):
// aprovado + dentro do prazo (visible_sql/is_visible_on_site) + link nao
// quebrado. Baldes exclusivos que somam o total do cadastro:
//   on_air  = no ar agora (o que o visitante consegue alcancar)
//   expired = aprovado mas FORA do ar (prazo do gratis/plano acabou ou
//             link quebrado) — segue no cadastro/painel, nao na vitrine
//   pending = aguardando analise da antifraude
//   blocked = bloqueado/rejeitado pela antifraude (inclui 'block' legado)
//   total   = todas as linhas do cadastro
function group_on_air_146(array $g): bool {
    return ($g['status'] ?? '') === 'approved'
        && is_visible_on_site($g)
        && (($g['link_status'] ?? '') !== 'broken');
}
function group_counts_open(): array {
    $c = ['on_air' => 0, 'expired' => 0, 'pending' => 0, 'blocked' => 0, 'total' => 0];
    try {
        foreach (db()->query("SELECT * FROM groups_whats")->fetchAll(PDO::FETCH_ASSOC) as $g) {
            $c['total']++;
            $st = (string)($g['status'] ?? '');
            if ($st === 'pending') $c['pending']++;
            elseif ($st === 'blocked' || $st === 'block') $c['blocked']++;
            elseif ($st === 'approved') { if (group_on_air_146($g)) $c['on_air']++; else $c['expired']++; }
        }
    } catch (Throwable $e) { /* sem banco: devolve zeros */ }
    return $c;
}
function group_counts_open_text(array $c): string {
    return $c['on_air'] . ' no ar agora · ' . $c['expired'] . ' expirado(s)/fora do ar · '
        . $c['pending'] . ' aguardando análise · ' . $c['blocked'] . ' bloqueado(s) · '
        . $c['total'] . ' no cadastro no total';
}
// Pedido nº 146 (item 3): 'FIGURINHAS INFINITA' aparecia DUPLICADO na
// categoria Figurinhas (duas linhas aprovadas com o mesmo nome/descricao,
// fotos e convites diferentes). Correcao idempotente, roda em db(): com
// mais de uma linha NO AR com esse nome normalizado, fica SO a de maior
// alcance (cliques, depois impressoes, depois a mais antiga) e as demais
// saem do ar como bloqueadas com o motivo registrado — nada e apagado,
// o dono ve e pode reverter no admin.
function dedupe_figurin_infinita_146(PDO $pdo): void {
    try {
        $rows = $pdo->query("SELECT id, name, clicks, impressions, released_by_owner_230 FROM groups_whats WHERE status='approved'")->fetchAll(PDO::FETCH_ASSOC);
        $dups = [];
        foreach ($rows as $r) { if (normalize_group_name((string)$r['name']) === 'figurinhas infinita') $dups[] = $r; }
        if (count($dups) < 2) return;
        usort($dups, fn($a, $b) => [(int)$b['clicks'], (int)($b['impressions'] ?? 0), (int)$a['id']] <=> [(int)$a['clicks'], (int)($a['impressions'] ?? 0), (int)$b['id']]);
        array_shift($dups); // a primeira fica no ar
        $up = $pdo->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE id=?");
        foreach ($dups as $r) {
            // Pedido nº 230: NUNCA desfaz em silencio uma liberacao que o
            // dono fez clicando em Liberar (released_by_owner_230=1). Era
            // este rebloqueio automatico, rodando em toda carga do db(),
            // que fazia o grupo liberado VOLTAR pros bloqueados na pagina
            // seguinte — o botao Liberar parecia nao funcionar.
            if (!empty($r['released_by_owner_230'])) continue;
            $up->execute(['Duplicado removido pelo pedido nº 146 (FIGURINHAS INFINITA aparecia 2x em Figurinhas)', (int)$r['id']]);
        }
    } catch (Throwable $e) { /* tenta de novo na proxima carga */ }
}
// Pedido nº 246 (2026-12-25, ordem do dono 01:53): LIMPEZA UNICA dos dados
// de TESTE criados nas rodadas de teste da Central. Roda UMA vez (marcador
// cleanup246_done_v1 em site_settings) dentro de db(). TRAVAS DURAS:
// - grupo com source='garimpado' NUNCA e apagado (garimpado so sai com o
//   comando 'apagar garimpados'); a conta dona dos garimpados tambem fica;
// - conta admin (is_admin=1) e o e-mail admin do config NUNCA sao apagados;
// - grupo/conta com PAGAMENTO REAL (status pago/aprovado, valor > 0 e id de
//   pagamento do provedor preenchido e nao-teste) NAO e apagado: fica
//   registrado como 'skipped_duvida' na auditoria pra o dono decidir;
// - na duvida, nao apaga: so entra quem bate o criterio ESTRITO de teste.
// Criterio de teste (grupo): o mesmo do nº 169 (nome com 127A/127B/127C ou
// palavra teste/testes/test/testing), descricao assumida de teste
// ('grupo de teste' / 'teste do dono') ou dono comprovadamente de teste.
// Criterio de teste (conta): nome com o padrao acima, e-mail com token de
// teste (teste/test/qa/exemplo/example/fake) no usuario do e-mail, ou
// dominio sabidamente ficticio (example.*, *.test, *.invalid, *.example).
// Tudo que apaga ou pula fica gravado em cleanup246_audit (kind, item_id,
// label, detail, action) e os totais em site_settings (cleanup246_*).
function cleanup_test_data_246(PDO $pdo): void {
    try {
        $done = $pdo->prepare("SELECT svalue FROM site_settings WHERE skey = 'cleanup246_done_v1'");
        $done->execute();
        if ($done->fetchColumn() !== false) return;
        $ai = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $pdo->exec("CREATE TABLE IF NOT EXISTS cleanup246_audit (
            id $ai, kind TEXT NOT NULL DEFAULT '', item_id INTEGER NOT NULL DEFAULT 0,
            label TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '',
            action TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $audit = $pdo->prepare("INSERT INTO cleanup246_audit (kind, item_id, label, detail, action) VALUES (?,?,?,?,?)");
        $adminEmail = '';
        try { $adminEmail = mb_strtolower(trim((string)(cfg()['admin_email'] ?? ''))); } catch (Throwable $e) {}
        $hasPaidReal = function (string $where, int $id) use ($pdo): bool {
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE $where AND status IN ('paid','approved','completed','pago') AND COALESCE(amount,0) > 0 AND COALESCE(mp_payment_id,'') <> '' AND UPPER(COALESCE(mp_payment_id,'')) NOT LIKE 'TEST%' AND UPPER(COALESCE(mp_payment_id,'')) NOT LIKE '%TESTE%'");
                $st->execute([$id]);
                return (int)$st->fetchColumn() > 0;
            } catch (Throwable $e) { return true; }
        };
        $isTestUser = function (array $u): bool {
            $name = mb_strtolower(trim((string)($u['name'] ?? '')));
            $email = mb_strtolower(trim((string)($u['email'] ?? '')));
            $local = strstr($email, '@', true);
            $local = $local === false ? $email : $local;
            $domain = str_contains($email, '@') ? substr(strrchr($email, '@'), 1) : '';
            if (preg_match('/\b127\s?[abc]\b/u', $name . ' ' . $local)) return true;
            if (preg_match('/\b(teste|testes|test|testing|qa)\b/u', $name)) return true;
            if (preg_match('/(^|[._\-])(teste|testes|test|testing|qa|exemplo|example|fake|demo)([._\-0-9]|$)/u', $local)) return true;
            if (in_array($domain, ['example.com','example.org','example.net','test.com','teste.com','invalid','localhost'], true)) return true;
            if (str_ends_with($domain, '.test') || str_ends_with($domain, '.invalid') || str_ends_with($domain, '.example')) return true;
            return false;
        };
        // 1) Contas de teste comprovadas.
        $testUsers = [];
        $skipped = [];
        $users = $pdo->query("SELECT id, name, email, is_admin FROM users")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $u) {
            $uid = (int)$u['id'];
            $email = mb_strtolower(trim((string)($u['email'] ?? '')));
            if (!empty($u['is_admin'])) continue;
            if ($email === 'garimpados@achegrupo.store') continue;
            if ($adminEmail !== '' && $email === $adminEmail) continue;
            if (!$isTestUser($u)) continue;
            try {
                $stG = $pdo->prepare("SELECT COUNT(*) FROM groups_whats WHERE user_id = ? AND source = 'garimpado'");
                $stG->execute([$uid]);
                if ((int)$stG->fetchColumn() > 0) { $skipped[] = ['user', $uid, (string)$u['name'], $email . ' | dono de grupo garimpado']; continue; }
            } catch (Throwable $e) { $skipped[] = ['user', $uid, (string)$u['name'], $email . ' | nao deu pra conferir garimpados']; continue; }
            if ($hasPaidReal('user_id = ?', $uid)) { $skipped[] = ['user', $uid, (string)$u['name'], $email . ' | tem pagamento real']; continue; }
            $testUsers[$uid] = $u;
        }
        // 2) Grupos de teste comprovados (qualquer status; garimpado fora).
        $testGroups = [];
        $groups = $pdo->query("SELECT id, user_id, name, description, source, status FROM groups_whats")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($groups as $g) {
            if ((string)($g['source'] ?? '') === 'garimpado') continue;
            $desc = mb_strtolower(trim((string)($g['description'] ?? '')));
            $byName = is_test_group169($g);
            $byDesc = str_contains($desc, 'grupo de teste') || str_contains($desc, 'teste do dono');
            $byOwner = isset($testUsers[(int)($g['user_id'] ?? 0)]);
            if (!$byName && !$byDesc && !$byOwner) continue;
            if ($hasPaidReal('group_id = ?', (int)$g['id'])) { $skipped[] = ['group', (int)$g['id'], (string)$g['name'], 'tem pagamento real']; continue; }
            $testGroups[(int)$g['id']] = $g;
        }
        // 3) Apaga os grupos de teste e os registros ligados a eles.
        $delGroups = 0;
        foreach ($testGroups as $gid => $g) {
            foreach (['notifications','group_daily_stats','link_reports','reports','group_likes209','group_saves209','click_events'] as $t) {
                try { $pdo->prepare("DELETE FROM $t WHERE group_id = ?")->execute([$gid]); } catch (Throwable $e) {}
            }
            try { $pdo->prepare("DELETE FROM payments WHERE group_id = ? AND status NOT IN ('paid','approved','completed','pago')")->execute([$gid]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM free_trial_registry WHERE group_id = ?")->execute([$gid]); } catch (Throwable $e) {}
            $pdo->prepare("DELETE FROM groups_whats WHERE id = ?")->execute([$gid]);
            $audit->execute(['group', $gid, (string)$g['name'], 'status=' . (string)($g['status'] ?? '') . ' user_id=' . (int)($g['user_id'] ?? 0), 'deleted']);
            $delGroups++;
        }
        // 4) Apaga as contas de teste e os registros ligados a elas.
        $delUsers = 0;
        foreach ($testUsers as $uid => $u) {
            foreach (['user_remember_tokens','user_reset_tokens'] as $t) {
                try { $pdo->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$uid]); } catch (Throwable $e) {}
            }
            try { $pdo->prepare("DELETE FROM referrals125 WHERE referrer_user_id = ? OR referred_user_id = ?")->execute([$uid, $uid]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM notifications WHERE user_id = ?")->execute([$uid]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM group_saves209 WHERE user_id = ?")->execute([$uid]); } catch (Throwable $e) {}
            try { $pdo->prepare("DELETE FROM payments WHERE user_id = ? AND status NOT IN ('paid','approved','completed','pago')")->execute([$uid]); } catch (Throwable $e) {}
            $pdo->prepare("DELETE FROM users WHERE id = ? AND COALESCE(is_admin,0) = 0")->execute([$uid]);
            $audit->execute(['user', $uid, (string)$u['name'], (string)($u['email'] ?? ''), 'deleted']);
            $delUsers++;
        }
        foreach ($skipped as $s) { $audit->execute([$s[0], $s[1], $s[2], $s[3], 'skipped_duvida']); }
        // 5) Marcador unico + totais (nunca roda de novo).
        $set = $pdo->prepare("REPLACE INTO site_settings (skey, svalue) VALUES (?,?)");
        $set->execute(['cleanup246_groups_deleted', (string)$delGroups]);
        $set->execute(['cleanup246_users_deleted', (string)$delUsers]);
        $set->execute(['cleanup246_skipped', (string)count($skipped)]);
        $set->execute(['cleanup246_done_v1', date('c')]);
    } catch (Throwable $e) { /* sem marcador: tenta de novo na proxima carga */ }
}
// Pedido nº 230: grupo IGUAL ja publicado (no ar) que impede liberar
// outro? Igual = mesmo codigo de convite OU mesmo nome normalizado.
// So conta quem esta aprovado e visivel (link nao quebrado). Devolve a
// linha do grupo que ja esta no ar, ou null se nao ha duplicado no ar.
function approved_duplicate_for_230(array $g): ?array {
    try {
        $rows = db()->query("SELECT * FROM groups_whats WHERE status='approved'")->fetchAll(PDO::FETCH_ASSOC);
        $code = invite_code((string)($g['invite_url'] ?? ''));
        $name = normalize_group_name((string)($g['name'] ?? ''));
        foreach ($rows as $r) {
            if ((int)$r['id'] === (int)($g['id'] ?? 0)) continue;
            if (($r['link_status'] ?? '') === 'broken') continue;
            if ($code !== '' && invite_code((string)($r['invite_url'] ?? '')) === $code) return $r;
            if ($name !== '' && normalize_group_name((string)($r['name'] ?? '')) === $name) return $r;
        }
    } catch (Throwable $e) { /* sem duplicado confirmado: nao barra */ }
    return null;
}

function notify_owner_free(array $g, string $type, string $title, string $body): bool {
    $st = db()->prepare("SELECT u.id, u.email, u.name FROM users u JOIN groups_whats gw ON gw.user_id=u.id WHERE gw.id=?");
    $st->execute([(int)$g['id']]);
    $owner = $st->fetch(PDO::FETCH_ASSOC);
    if (!$owner) return false;
    $dup = db()->prepare("SELECT id FROM notifications WHERE group_id=? AND type=? LIMIT 1");
    $dup->execute([(int)$g['id'], $type]);
    if ($dup->fetch()) return false;
    db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?,?, 'sistema', ?, ?)")
        ->execute([(int)$owner['id'], (int)$g['id'], $type, $title, $body]);
    $panelUrl = (cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br') . '/?p=painel';
    notify_email($owner['email'], $title, "Olá, {$owner['name']}!\n\n{$body}\n\nPague e mantenha seu grupo no ar: {$panelUrl}\n");
    return true;
}
function process_free_expiry(int $limit = 100): int {
    // Pedido nº 201: DESLIGADO nesta fase. O gratis nao expira em 24h, entao
    // nao ha aviso de 'acabando', nao ha 'saiu do ar' e nenhum expired_at e
    // marcado pelo tempo. Religar so quando o dono mandar.
    return 0;
}
function expire_highlights(): void {
    // Pedido nº 7: lembrete FINAL do plano pago — antes de tirar do destaque,
    // avisa o anunciante uma vez por ciclo (painel + e-mail) com a pergunta,
    // os cliques do grupo e o convite pra reativar pelo checkout.
    try {
        $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' AND highlight_until IS NOT NULL AND highlight_until < ? AND (highlight_expired_notified_at IS NULL OR highlight_expired_notified_at = '')");
        $st->execute([date('Y-m-d H:i:s')]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
            // Pedido nº 206 + nº 201: notificacao CURTA ('Seu destaque
            // acabou'); a oferta completa vai SO no e-mail.
            if (notify_owner_expiry($g, 'highlight_expired', 'Seu destaque acabou',
                'O destaque do grupo "' . $g['name'] . '" acabou. Seu grupo continua no ar como grupo normal. Renove pelo painel pra voltar ao topo.',
                expiry_offer_body($g, 'O destaque do seu grupo venceu em ' . date('d/m/Y H:i', strtotime($g['highlight_until'])) . ' e ele perdeu o Premium — mas segue no ar como grupo normal. Quer voltar pro topo? Pagando, o destaque volta na hora.'))) {
                db()->prepare("UPDATE groups_whats SET highlight_expired_notified_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), (int)$g['id']]);
            }
        }
    } catch (Throwable $e) { /* colunas do pedido nº 7 ainda migrando: segue */ }
    // Pedido nº 201: plano vencido so perde o DESTAQUE (highlight_until limpo
    // abaixo); o grupo segue no ar como normal — nada de marcar expired_at.
    db()->prepare("UPDATE groups_whats SET highlight_until = NULL WHERE highlight_until IS NOT NULL AND highlight_until < ?")
        ->execute([date('Y-m-d H:i:s')]);
    // Pedido nº 222: depois de vencer o que venceu NATURALMENTE, confere
    // o cofre — destaque ainda vigente que tiver sumido/encurtado por
    // acidente e restaurado aqui; vencido de verdade nao volta.
    try { benefits222_verify_and_restore('expire_highlights222'); } catch (Throwable $e) {}
}

// ---------- Pedido nº 10: mesmo grupo so divulga de graca a cada 7 dias ----------
// Refino do dono que SUBSTITUI o pedido nº 9 (que era "uma vez por grupo pra
// sempre"). Regra atual: quando a pessoa cadastra, o link fica SALVO no
// registro permanente (free_trial_registry, com used_at) e o site identifica
// aquele GRUPO INTEIRO por ele. Se ela tentar mandar o MESMO link/grupo de
// graca ANTES de 7 dias do ultimo uso gratis, o site BARRA e mostra o aviso:
// so pode mandar o mesmo grupo de graca a cada 7 dias, ou entao utilizar os
// planos (prorrogacao expressa de R$ 2,90 ou planos de 7/20/30 dias).
// Passados 7 dias, o mesmo grupo pode usar o dia gratis de novo (e o registro
// e atualizado com a nova data). A identificacao vale tambem com OUTRA CONTA
// ou com LINK NOVO do mesmo grupo, por tres sinais (qualquer um basta):
//   1) CODIGO DO CONVITE igual (chat.whatsapp.com/<codigo>, com/sem /invite/);
//   2) nome normalizado igual + MESMO anunciante (user_id ou e-mail);
//   3) nome normalizado igual + MESMA foto do grupo.
// Grupo DIFERENTE da mesma pessoa (nome, foto e link diferentes) usa o
// gratis normalmente — a carencia e por GRUPO, nao por pessoa.
// Pedido nº 121: intervalo CONFIGURAVEL pelo dono no admin
// (Admin > Configuracoes > Gerais), gravado em site_settings
// na chave free_cooldown_days. Padrao 7 dias; vale 1 a 365.
// Lido a cada requisicao (sem cache), entao salvar no admin
// muda na hora o calculo da liberacao e o texto da caixinha.
function free_cooldown_days(): int {
    $v = setting_get('free_cooldown_days');
    if ($v === null || trim((string)$v) === '' || !is_numeric(trim((string)$v))) return 7;
    $d = (int)trim((string)$v);
    if ($d < 1) return 1;
    if ($d > 365) return 365;
    return $d;
}
function free_cooldown_release_ts(int $usedTs): int { return $usedTs + free_cooldown_days() * 86400; }
function invite_code(string $url): string {
    if (preg_match('#chat\.whatsapp\.com/(?:invite/)?([A-Za-z0-9]{10,})#', trim($url), $m)) return $m[1];
    // Pedido nº 119: canal (whatsapp.com/channel/...) usa o proprio codigo,
    // com prefixo pra nunca colidir com codigo de grupo/comunidade.
    if (preg_match('#whatsapp\.com/channel/([A-Za-z0-9]{10,})#', trim($url), $m)) return 'canal-' . $m[1];
    return '';
}
function normalize_group_name(string $name): string {
    $n = mb_strtolower(trim($name));
    $n = strtr($n, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
    $n = preg_replace('/[^a-z0-9]+/', ' ', $n);
    return trim(preg_replace('/\s+/', ' ', $n));
}
function free_reuse_block_reason(?int $usedTs): string {
    // Pedido nº 121: caixinha CURTA, so o essencial (o textao antigo
    // com regra + propaganda dos planos + instrucoes SUMIU).
    // A data de liberacao usa o intervalo ATUAL do admin.
    if ($usedTs) {
        return 'Este grupo já usou o dia grátis. Ele libera de novo em ' . date('d/m/Y', free_cooldown_release_ts($usedTs)) . '. Quer divulgar antes? Veja os planos.';
    }
    return 'Este grupo já usou o dia grátis. Quer divulgar antes? Veja os planos.';
}
function is_free_reuse_reason(string $text): bool {
    return str_contains($text, 'já usou o dia grátis');
}
// Procura o MESMO grupo entre quem usou o gratis ha MENOS de 7 dias
// (registro permanente + historico de groups_whats aprovados). Devolve
// ['used_ts'=>..., 'group_id'=>...] do uso MAIS RECENTE ainda em carencia,
// ou null se nao ha uso recente (nunca usou, ou ja passaram 7 dias).
// $excludeGroupId: ignora o proprio grupo (atualizacao de link pelo painel).
function find_free_reuse(array $g, int $excludeGroupId = 0, array $excludeGroupIds157 = []): ?array {
    $code = invite_code((string)($g['invite_url'] ?? ''));
    $nameNorm = normalize_group_name((string)($g['name'] ?? ''));
    $uid = (int)($g['user_id'] ?? 0);
    $email = mb_strtolower(trim((string)($g['user_email'] ?? '')));
    $photo = trim((string)($g['photo_url'] ?? ''));
    $candidates = [];
    try {
        $st = db()->query("SELECT invite_code, group_id, user_id, owner_email, name_norm, photo_url, used_at FROM free_trial_registry");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $r['used_ts'] = !empty($r['used_at']) ? strtotime($r['used_at']) : null; $candidates[] = $r; }
    } catch (Throwable $e) { /* registro migrando: cai pro historico abaixo */ }
    try {
        $st2 = db()->prepare("SELECT invite_url, id AS group_id, user_id, name, photo_url, created_at FROM groups_whats WHERE status='approved'");
        $st2->execute();
        foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $candidates[] = ['invite_code' => invite_code((string)$r['invite_url']), 'group_id' => $r['group_id'],
                'user_id' => $r['user_id'], 'owner_email' => '', 'name_norm' => normalize_group_name((string)$r['name']),
                'photo_url' => $r['photo_url'], 'used_ts' => !empty($r['created_at']) ? strtotime($r['created_at']) : null];
        }
    } catch (Throwable $e) {}
    $cutoff = time() - free_cooldown_days() * 86400;
    $best = null;
    foreach ($candidates as $r) {
        if ($excludeGroupId > 0 && (int)($r['group_id'] ?? 0) === $excludeGroupId) continue;
        // Pedido nº 157: ids excluidos (anuncio GARIMPADO que o dono vai substituir) nao contam como uso do gratis.
        if ($excludeGroupIds157 && in_array((int)($r['group_id'] ?? 0), array_map('intval', $excludeGroupIds157), true)) continue;
        $match = false;
        if ($code !== '' && ($r['invite_code'] ?? '') === $code) $match = true;
        elseif ($nameNorm !== '' && ($r['name_norm'] ?? '') === $nameNorm) {
            if ($uid > 0 && (int)($r['user_id'] ?? 0) === $uid) $match = true;
            elseif ($email !== '' && mb_strtolower(trim((string)($r['owner_email'] ?? ''))) === $email) $match = true;
            elseif ($photo !== '' && trim((string)($r['photo_url'] ?? '')) === $photo) $match = true;
        }
        if (!$match) continue;
        // Sem data confiavel, nao barra: o backfill em db() preenche used_at
        // com created_at, entao linha sem data e caso raro/legado.
        $ts = $r['used_ts'] ?? null;
        if ($ts === null || $ts === false) continue;
        if ($ts <= $cutoff) continue; // ja passaram 7 dias: libera o gratis de novo
        if ($best === null || $ts > $best['used_ts']) $best = ['used_ts' => $ts, 'group_id' => (int)($r['group_id'] ?? 0)];
    }
    return $best;
}
// Grava/atualiza o uso do dia gratis no registro permanente (used_at = agora,
// ou $usedTs quando informado — ex.: atualizacao de link pelo painel, que
// registra o codigo novo do MESMO grupo com a data do uso ORIGINAL, sem
// liberar nem renovar gratis). Chamado na aprovacao do cadastro e no seed
// dos garimpados. Upsert por invite_code: passados 7 dias e usando de novo,
// a mesma linha ganha a data nova.
function register_free_use(array $g, int $userId, string $ownerEmail, int $groupId, ?int $usedTs = null): void {
    $code = invite_code((string)($g['invite_url'] ?? ''));
    if ($code === '') return;
    if ($usedTs === null && $groupId > 0) {
        // Codigo novo de um grupo que ja tem registro: preserva a data mais
        // antiga daquele grupo (atualizar o link nao reinicia a carencia).
        try {
            $q = db()->prepare("SELECT MIN(used_at) FROM free_trial_registry WHERE group_id=? AND used_at IS NOT NULL AND used_at != ''");
            $q->execute([$groupId]);
            $old = $q->fetchColumn();
            if ($old) $usedTs = strtotime((string)$old);
        } catch (Throwable $e) {}
    }
    $usedAt = date('Y-m-d H:i:s', $usedTs ?? time());
    $vals = [$code, $groupId, $userId, mb_strtolower(trim($ownerEmail)), normalize_group_name((string)($g['name'] ?? '')), trim((string)($g['photo_url'] ?? '')), $usedAt];
    $isMy = false;
    try { $isMy = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; } catch (Throwable $e) {}
    try {
        if ($isMy) {
            db()->prepare("INSERT INTO free_trial_registry (invite_code, group_id, user_id, owner_email, name_norm, photo_url, used_at) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE group_id=VALUES(group_id), user_id=VALUES(user_id), owner_email=VALUES(owner_email), name_norm=VALUES(name_norm), photo_url=VALUES(photo_url), used_at=VALUES(used_at)")->execute($vals);
        } else {
            db()->prepare("INSERT INTO free_trial_registry (invite_code, group_id, user_id, owner_email, name_norm, photo_url, used_at) VALUES (?,?,?,?,?,?,?) ON CONFLICT(invite_code) DO UPDATE SET group_id=excluded.group_id, user_id=excluded.user_id, owner_email=excluded.owner_email, name_norm=excluded.name_norm, photo_url=excluded.photo_url, used_at=excluded.used_at")->execute($vals);
        }
    } catch (Throwable $e) {
        try { db()->prepare("UPDATE free_trial_registry SET group_id=?, user_id=?, owner_email=?, name_norm=?, photo_url=?, used_at=? WHERE invite_code=?")->execute([$groupId, $userId, mb_strtolower(trim($ownerEmail)), normalize_group_name((string)($g['name'] ?? '')), trim((string)($g['photo_url'] ?? '')), $usedAt, $code]); } catch (Throwable $e2) {}
    }
}

// ---------- Pedido nº 157: dono de grupo GARIMPADO substitui o anuncio ----------
// Regra do dono (2026-12-24): garimpado e conteudo/investimento do site, mas
// se o DONO daquele grupo vier anunciar o MESMO link, o garimpado nao pode
// barrar o cadastro dele como duplicado nem como uso do dia gratis. O dono
// cadastra normal (gratis ou plano, escolha dele) e o anuncio DELE substitui
// o garimpado: o garimpado e apagado e nunca existem dois anuncios do mesmo
// grupo. Vale SO com o mesmo link (mesmo codigo de convite) de um anuncio
// source='garimpado'; duplicidade com anuncio de outro dono segue barrada.
function garimpado_matches_157(string $inviteUrl): array {
    $code = invite_code($inviteUrl);
    $norm = normalize_invite_url($inviteUrl);
    if ($code === '' && $norm === '') return [];
    $out = [];
    try {
        $rows = db()->query("SELECT * FROM groups_whats WHERE source = 'garimpado' AND status != 'blocked'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $rc = invite_code((string)($r['invite_url'] ?? ''));
            if (($code !== '' && $rc !== '' && $rc === $code) || ($norm !== '' && normalize_invite_url((string)($r['invite_url'] ?? '')) === $norm) || trim((string)($r['invite_url'] ?? '')) === trim($inviteUrl)) $out[] = $r;
        }
    } catch (Throwable $e) { /* sem banco/tabela: nao barra */ }
    return $out;
}
function garimpado_ids_157(string $inviteUrl): array {
    return array_map(fn($r) => (int)$r['id'], garimpado_matches_157($inviteUrl));
}
// Codigos ja substituidos pelo dono: guardados pra um seed futuro nao
// remarcar o anuncio do dono como garimpado nem ressuscitar o garimpado.
function owner_replaced_codes_157(): array {
    $v = trim((string)(setting_get('owner_replaced_garimpado_codes_157') ?? ''));
    if ($v === '') return [];
    $d = json_decode($v, true);
    return is_array($d) ? array_values(array_filter(array_map('strval', $d))) : [];
}
function is_owner_replaced_code_157(string $inviteUrl): bool {
    $code = invite_code($inviteUrl);
    return $code !== '' && in_array($code, owner_replaced_codes_157(), true);
}
// Apaga o(s) garimpado(s) do mesmo link depois que o anuncio do dono entrou
// (chamado no cadastro, so quando o novo grupo foi APROVADO). Limpa junto
// notificacoes/estatisticas/votos/denuncias daquele garimpado e o registro
// do gratis que apontava pra ele; pagamentos NAO sao apagados (registro
// financeiro, mesmo criterio da exclusao pelo painel). Retorna quantos sairam.
function replace_garimpado_by_owner_157(string $inviteUrl, int $newGroupId): int {
    $removed = 0;
    foreach (garimpado_matches_157($inviteUrl) as $old) {
        $oid = (int)($old['id'] ?? 0);
        if ($oid <= 0 || $oid === $newGroupId) continue;
        foreach (['notifications', 'group_daily_stats', 'link_reports', 'reports'] as $t) {
            try { db()->prepare("DELETE FROM $t WHERE group_id=?")->execute([$oid]); } catch (Throwable $e) { /* tabela opcional */ }
        }
        try { db()->prepare("DELETE FROM free_trial_registry WHERE group_id=?")->execute([$oid]); } catch (Throwable $e) { /* registro opcional */ }
        try { db()->prepare("DELETE FROM groups_whats WHERE id=? AND source='garimpado'")->execute([$oid]); $removed++; } catch (Throwable $e) { /* segue */ }
    }
    if ($removed > 0) {
        try {
            $codes = owner_replaced_codes_157();
            $code = invite_code($inviteUrl);
            if ($code !== '' && !in_array($code, $codes, true)) { $codes[] = $code; setting_set('owner_replaced_garimpado_codes_157', json_encode($codes) ?: '[]'); }
        } catch (Throwable $e) { /* marcador nunca derruba o cadastro */ }
    }
    return $removed;
}

// ---------- Pedido nº 210: orientacao na area Adulto +18 ----------
// Ao entrar na area +18 (depois da confirmacao de idade), um pop-up
// pergunta a orientacao da pessoa (Gay, Hetero, Lesbica, Bi ou Trans) e
// a area mostra so os grupos daquela orientacao. A escolha fica na
// SESSAO (dura a visita, sem perguntar a cada clique). No cadastro de
// grupo da categoria Adulto 18+, o sistema classifica o grupo pela
// orientacao usando PALAVRAS-CHAVE do nome e da descricao; na duvida,
// cai na classificacao 'geral' (visivel na visao Geral/Todos da area).
// As proibicoes de sempre seguem valendo na antifraude (menor, vazado
// sem consentimento etc. — ver antifraud()).
function adult_orientations_210(): array {
    return ['gay' => 'Gay', 'hetero' => 'Hétero', 'lesbica' => 'Lésbica', 'bi' => 'Bi', 'trans' => 'Trans', 'geral' => 'Geral'];
}
function adult_orientation_norm_210(string $s): string {
    $s = mb_strtolower($s);
    $map = ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n'];
    return strtr($s, $map);
}
function adult_orientation_210(string $name, string $description): string {
    $t = ' ' . adult_orientation_norm_210($name . ' ' . $description) . ' ';
    $has = function (array $words) use ($t): bool {
        foreach ($words as $w) { if (str_contains($t, $w)) return true; }
        return false;
    };
    // Ordem: sinais mais especificos primeiro.
    if (preg_match('/\btrans\b/', $t) || $has(['travesti', 'transexual', 'transsexual', 'transgenero', 'shemale', 'crossdresser', 'mulher trans', 'homem trans'])) return 'trans';
    if ($has(['lesbica', 'lesbicas', 'lesbian', 'sapatao', 'sapatas', 'mulher com mulher', 'mulheres com mulheres', 'so mulheres', 'so pra mulheres', 'so para mulheres', 'meninas com meninas'])) return 'lesbica';
    if ($has(['bissexual', 'bissexuais', 'pansexual', 'pansexuais']) || preg_match('/\bbi\b/', $t)) return 'bi';
    if ($has([' gay', ' gays', 'gay ', 'homossexual', 'homossexuais', 'ursos gay', 'urso gay', 'bear gay', 'homens com homens', 'homem com homem', 'encontro gay', 'papo gay'])) return 'gay';
    if ($has(['hetero', 'heterossexual', 'heterossexuais', 'casal', 'casais', 'swing', 'troca de casal', 'menage', 'homem e mulher', 'mulher', 'mulheres', 'novinha', 'novinhas', 'gostosa', 'gostosas', 'peitos', 'musas', 'solteiras', 'solteira '])) return 'hetero';
    return 'geral';
}
// Orientacao EFETIVA de um grupo: a gravada; se vazia, classifica na
// hora pelas palavras-chave (grupos antigos/garimpados) — sem gravar
// aqui, a gravacao em lote e do backfill abaixo.
function group_adult_orientation_210(array $g): string {
    $o = (string)($g['adult_orientation'] ?? '');
    if (in_array($o, ['gay','hetero','lesbica','bi','trans','geral'], true)) return $o;
    if (empty($g['is_adult'])) return '';
    return adult_orientation_210((string)($g['name'] ?? ''), (string)($g['description'] ?? ''));
}
// Backfill (1 vez por hora no maximo): grava a orientacao dos grupos
// adultos ainda sem classificacao, pra busca/filtro ficarem estaveis.
function backfill_adult_orientation_210(): void {
    try {
        $last = (string)(setting_get('adult_orientation_backfill_210_at') ?? '');
        if ($last !== '' && strtotime($last) !== false && time() - strtotime($last) < 3600) return;
        setting_set('adult_orientation_backfill_210_at', date('Y-m-d H:i:s'));
        $rows = db()->query("SELECT id, name, description FROM groups_whats WHERE is_adult = 1 AND (adult_orientation IS NULL OR adult_orientation = '')")->fetchAll(PDO::FETCH_ASSOC);
        $up = db()->prepare("UPDATE groups_whats SET adult_orientation = ? WHERE id = ?");
        foreach ($rows as $r) $up->execute([adult_orientation_210((string)$r['name'], (string)$r['description']), (int)$r['id']]);
    } catch (Throwable $e) { /* classificacao na leitura cobre */ }
}

// ---------- Antifraude automatica ----------
function antifraud(array $g): array {
    // Pedido nº 103: calibragem CAUTELOSA, NAO rigida.
    // Retorno: [status, motivoInterno, notaRevisao, mensagemPublica]
    // - status 'blocked' SO com sinal FORTE e CLARO de fraude/proibido:
    //   marca/plataforma de aposta conhecida, combinacao de termos de
    //   aposta, frase de golpe inequivoca (ou 2+ sinais fracos de golpe),
    //   adulto explicito/marca adulta fora da area 18+, risco envolvendo
    //   menor, link que nao e o convite oficial do WhatsApp.
    // - Sinal FRACO ou DUVIDOSO (1 termo generico isolado, 1 link extra,
    //   palavra ambigua) NAO barra: retorna 'approved' com notaRevisao
    //   preenchida; o cadastro publica e fica marcado INTERNAMENTE pra
    //   revisao posterior do admin (coluna review_note, aba Antifraude).
    // - Grupo legitimo comum, sem nenhum sinal, aprova limpo.
    // - Regras de formulario/negocio claras seguem barrando com mensagem
    //   propria e publica: banner opcional, descricao minima, imagem
    //   invalida, duplicado no ar e carencia de 7 dias do gratis.
    // - mensagemPublica: nos bloqueios de fraude/proibido e GENERICA e
    //   clara, sem citar a analise antifraude (nº 58/102); o motivo
    //   detalhado fica SO no motivoInterno (admin).
    $genericPublic = 'Este grupo não pôde ser publicado. Confira se o link é o convite oficial do WhatsApp, se o tema é permitido no AcheLinks Grupos WhatsApp e se o nome e a descrição estão corretos, e tente de novo.';
    $block = function (string $internal, string $public = '') use ($genericPublic): array {
        return ['blocked', $internal, '', $public !== '' ? $public : $genericPublic];
    };
    $text = mb_strtolower(($g['name'] ?? '') . ' ' . ($g['description'] ?? '') . ' ' . ($g['invite_url'] ?? '') . ' ' . ($g['rules'] ?? ''));
    $content = mb_strtolower(($g['name'] ?? '') . ' ' . ($g['description'] ?? '') . ' ' . ($g['rules'] ?? ''));
    $review = [];
    $hits = function (array $words) use ($content): array {
        $found = [];
        foreach ($words as $w) { if (str_contains($content, $w)) $found[] = $w; }
        return $found;
    };
    // 0) Banner opcional (Pedido nº 105): a falta de banner não bloqueia a publicação.
    /* Pedido nº 105: banner opcional — a falta de banner não bloqueia a publicação. */
    // 0b) Imagem do cadastro precisa ser a salva pelo upload do site.
    foreach (['banner_url', 'photo_url'] as $imgKey) {
        $imgVal = trim((string)($g[$imgKey] ?? ''));
        if ($imgVal !== '' && str_starts_with($imgVal, 'uploads/') && !preg_match('#^uploads/(banner|photo)-[a-f0-9]+\.(jpg|webp)$#', $imgVal)) {
            return $block('Imagem do cadastro inválida.', 'Imagem do cadastro inválida. Envie a imagem de novo pelo formulário.');
        }
    }
    // 1) Link de convite oficial do WhatsApp: link falso/fora do padrao e
    //    sinal forte e claro — barra.
    if (normalize_invite_url((string)($g['invite_url'] ?? '')) === '') {
        return $block('Link de convite inválido: use o link oficial chat.whatsapp.com do grupo.', 'Link de convite inválido: use o link oficial chat.whatsapp.com do grupo.');
    }
    $isAdultCat = (($g['category'] ?? '') === 'Adulto 18+');
    // 2) Risco envolvendo MENOR: sinal forte, barra sempre.
    //    Na categoria Adulto 18+, vale a lista ampla do nº 49. Fora dela,
    //    barra com termo sexualizante + referencia a menor, ou pedofilia;
    //    mencao comum a menor (ex.: categoria infantil/juvenil legitima)
    //    sozinha vira revisao, nao bloqueio.
    if ($hits(['pedofil'])) return $block('Conteúdo com qualquer referência a menor de idade não é permitido.');
    if ($isAdultCat) {
        // Pedido nº 113: 'novinha/novinho' NAO e referencia a menor — e
        // palavra-chave ADULTA (ver secao 5). Referencia a menor e so
        // termo inequivoco de idade/crianca/adolescente/infantil.
        $minor = $hits(['menor de idade','menores de idade','menor','criança','crianca','adolescente','infantil','pedofil']);
        if ($minor) return $block('Conteúdo com qualquer referência a menor de idade não é permitido.');
    } else {
        $minorRef = $hits(['menor de idade','menores de idade','criança','crianca','adolescente']);
        $sexualRef = $hits(['sexo','porn','nudes','erótico','erotico','sensual','onlyfans']);
        if ($minorRef && $sexualRef) return $block('Conteúdo com qualquer referência a menor de idade não é permitido.');
        if ($minorRef) $review[] = 'menção a menor fora de contexto adulto: ' . implode(', ', $minorRef);
    }
    // 3) Casa de aposta: BLOQUEADA com sinal forte.
    //    Forte = marca/plataforma conhecida, OU 2+ termos genericos de
    //    aposta, OU 1 termo generico + contexto de aposta/dinheiro.
    //    1 termo generico isolado (ex.: "aposta" numa conversa comum,
    //    "slots" de maquina, nome de jogo) = fraco: publica + revisao.
    $betBrands = ['blaze','betano','bet365','pixbet','sportingbet','tigrinho','fortune tiger','fortune ox'];
    if ($hits($betBrands)) return $block('Casa de aposta não é permitida no AcheLinks Grupos WhatsApp.');
    // Contagem por FAMILIA: 'aposta' e 'apostas' (ou 'casa de aposta')
    // sao o MESMO sinal, nao dois — senao 1 palavra sozinha viraria forte.
    $betFamilies = [['aposta','apostas','casa de aposta','site de aposta'],['cassino','casino'],['bets'],['jogo do bicho'],['roleta online'],['slots'],['palpite pago'],['tipster']];
    $betGeneric = [];
    foreach ($betFamilies as $fam) { $f = $hits($fam); if ($f) $betGeneric[] = $f[0]; }
    $betContext = $hits(['esportiv','dinheiro','lucro','odd','odds','banca','green','saque','deposit']);
    if (count($betGeneric) >= 2 || ($betGeneric && $betContext)) return $block('Casa de aposta não é permitida no AcheLinks Grupos WhatsApp.');
    if ($betGeneric) $review[] = 'termo isolado de aposta (sinal fraco): ' . implode(', ', $betGeneric);
    // 4) Golpe/spam: frase inequivoca barra sozinha; termo fraco isolado
    //    (ex.: "esquema" de estudos, "clique e ganhe" solto) so revisa;
    //    2+ termos fracos combinados = sinal forte, barra.
    $scamStrong = ['pix em dobro','multiplique seu dinheiro','renda garantida','lucro garantido','investimento garantido','senha do cartão','senha do cartao','codigo de verificacao do whatsapp','código de verificação do whatsapp','premio liberado','prêmio liberado'];
    if ($hits($scamStrong)) return $block('Conteúdo com sinal de golpe/spam não é permitido.');
    $scamWeak = $hits(['dinheiro fácil','dinheiro facil','ganhe r$','esquema','pirâmide','piramide','clique e ganhe']);
    if (count($scamWeak) >= 2) return $block('Conteúdo com sinal de golpe/spam não é permitido.');
    if ($scamWeak) $review[] = 'termo isolado de possível golpe (sinal fraco): ' . implode(', ', $scamWeak);
    // 5) Pedido nº 113: ADULTO so com sinal REAL — palavra-chave adulta
    //    de verdade no nome/descricao (safada, novinha, putaria, sexo,
    //    porn, nudes, onlyfans, +18, erotico, sensual, pelada, vazados
    //    etc.) e/ou imagem explicita do grupo. 'figurinhas' SOZINHO
    //    NUNCA e adulto: a palavra e removida do texto antes da busca,
    //    entao 'Figurinhas e figurinhas com audio' (e qualquer grupo de
    //    figurinhas sem palavra adulta) aprova LIMPO, sem marcacao.
    //    Fluxo do nº 113: adulto fora da area 18+ NAO bloqueia sozinho —
    //    publica e cai SINALIZADO no admin com tudo (nome, foto, link,
    //    cliente e motivo) pro dono dar o veredito final.
    $contentNoFig = str_replace(['figurinhas','figurinha'], ' ', $content);
    $hitsContent = function (array $words) use ($contentNoFig): array {
        $found = [];
        foreach ($words as $w) { if (str_contains($contentNoFig, $w)) $found[] = $w; }
        return $found;
    };
    if (!$isAdultCat) {
        $adultKeys = $hitsContent(['safada','safado','safadeza','novinha','novinho','putaria','pornô','porno','xvideos','onlyfans','nudes','sexo','conteúdo adulto','conteudo adulto','erótico','erotico','sensual','+18','18+','tesão','tesao','pelada','pelado','vazados','vazadas','gostosa','gostoso']);
        if ($adultKeys) $review[] = 'sinal ADULTO fora da categoria Adulto 18+ (nº 113) — palavra-chave adulta no nome/descrição: ' . implode(', ', $adultKeys) . '. Publicado; veredito final é do dono.';
    }
    // 5b) Pedido nº 113 (substitui o bloqueio do nº 49 neste ponto):
    //    descricao explicita DENTRO da area +18 tambem nao bloqueia
    //    sozinha — publica na area adulta e fica sinalizada pro dono.
    if ($isAdultCat) {
        $explicit = $hitsContent(['pornô','porno','xvideos','sexo explícito','sexo explicito','vídeo de sexo','video de sexo','nudes à venda','nudes a venda']);
        if ($explicit) $review[] = 'grupo +18 com descrição explícita (nº 113): ' . implode(', ', $explicit) . '. Publicado na área adulta; veredito final é do dono.';
    }
    // 6) Qualidade minima (regra de formulario, mensagem propria).
    if (mb_strlen(trim((string)($g['description'] ?? ''))) < 20) {
        return $block('Descrição muito curta: conte as regras do grupo (mínimo 20 caracteres).', 'Descrição muito curta: conte as regras do grupo (mínimo 20 caracteres).');
    }
    // 6b) Pedido nº 113: links extras no texto NAO bloqueiam sozinhos —
    //     bloqueio automatico SO no claro (aposta/slot/cassino, golpe,
    //     ilegal). Links extras publicam e caem sinalizados pro dono.
    $extraLinks = substr_count($content, 'http');
    if ($extraLinks >= 1) $review[] = 'link(s) extra(s) no texto do cadastro: ' . $extraLinks;
    // 7) Duplicado NO AR: regra clara de negocio, mensagem propria.
    //    Pedido nº 157: duplicado que e SO anuncio GARIMPADO do mesmo link
    //    NAO barra — o dono cadastra e o anuncio dele substitui o garimpado
    //    (a troca em si acontece no cadastro, apos a aprovacao). Duplicado
    //    com anuncio de outro dono (source != 'garimpado') segue barrado.
    $garimpadoIds157 = garimpado_ids_157((string)($g['invite_url'] ?? ''));
    $st = db()->prepare("SELECT * FROM groups_whats WHERE invite_url = ? AND status != 'blocked'");
    $st->execute([trim((string)($g['invite_url'] ?? ''))]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $dupRow) {
        if (in_array((int)($dupRow['id'] ?? 0), $garimpadoIds157, true)) continue; // nº 157: garimpado do mesmo link nao barra o dono
        if (($dupRow['status'] ?? '') === 'approved' && is_visible_on_site($dupRow)) {
            return $block('Este grupo já está cadastrado no AcheLinks Grupos WhatsApp.', 'Este grupo já está cadastrado no AcheLinks Grupos WhatsApp.');
        }
    }
    // Tambem pelo codigo do convite (mesmo codigo, grafia de link diferente):
    // garimpado continua liberado; anuncio de dono com o mesmo codigo barra.
    if (invite_code((string)($g['invite_url'] ?? '')) !== '') {
        try {
            foreach (db()->query("SELECT * FROM groups_whats WHERE status != 'blocked'")->fetchAll(PDO::FETCH_ASSOC) as $dupRow2) {
                if (invite_code((string)($dupRow2['invite_url'] ?? '')) !== invite_code((string)($g['invite_url'] ?? ''))) continue;
                if (in_array((int)($dupRow2['id'] ?? 0), $garimpadoIds157, true)) continue;
                if (($dupRow2['status'] ?? '') === 'approved' && is_visible_on_site($dupRow2)) {
                    return $block('Este grupo já está cadastrado no AcheLinks Grupos WhatsApp.', 'Este grupo já está cadastrado no AcheLinks Grupos WhatsApp.');
                }
            }
        } catch (Throwable $e) { /* a checagem por link exato acima ja vale */ }
    }
    // 8) Carencia de 7 dias do gratis (nº 10): regra clara, mensagem propria.
    //    Pedido nº 157: uso do gratis vindo SO do anuncio garimpado do mesmo
    //    link nao conta pro dono (ele ainda nao usou o gratis dele).
    $reuse = find_free_reuse($g, 0, $garimpadoIds157);
    if ($reuse) { $rr = free_reuse_block_reason((int)$reuse['used_ts']); return $block($rr, $rr); }
    // Sem sinal, ou so sinal fraco/duvidoso: PUBLICA. Com sinal fraco,
    // a nota vai SO pra revisao interna do admin (nunca pro visitante).
    return ['approved', '', $review ? ('Revisão posterior (nº 103): ' . implode('; ', $review)) : '', ''];
}

// Pedido nº 113: corrige FALSO POSITIVO de adulto ja gravado no banco.
// Grupo de FIGURINHAS (ex.: 'Figurinhas e figurinhas com áudio') foi
// marcado como Adulto 18+ sem ser. Regra: adulto so com palavra-chave
// adulta real no nome/descricao; 'figurinhas' sozinho nunca e adulto.
// Esta correcao roda uma unica vez (marca em site_settings) e:
//  - grupo com is_adult=1 fora da categoria Adulto 18+ e SEM palavra
//    adulta real -> is_adult=0 (sai da area 18+ e volta pras listas);
//  - grupo BLOQUEADO cujo motivo e so adulto, fora da categoria adulta
//    e sem palavra adulta real -> LIBERADO (approved, motivo limpo);
//  - o grupo de figurinhas citado pelo dono e liberado pelo nome,
//    voltando pra categoria Figurinhas se estava como Adulto 18+.
function fix_adult_false_positive_113(): void {
    try {
        if ((string)(setting_get('fix113_done') ?? '') === '1') return;
        $adultKeys = ['safada','safado','novinha','novinho','putaria','pornô','porno','xvideos','onlyfans','nudes','sexo','conteúdo adulto','conteudo adulto','erótico','erotico','sensual','+18','18+','tesão','tesao','pelada','pelado','vazados','gostosa','gostoso'];
        $rows = db()->query("SELECT id, name, category, description, is_adult, status, block_reason FROM groups_whats WHERE is_adult=1 OR status IN ('blocked','block')")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $txt = str_replace(['figurinhas','figurinha'], ' ', mb_strtolower((string)$r['name'] . ' ' . (string)$r['description']));
            $hasAdult = false;
            foreach ($adultKeys as $k) { if (str_contains($txt, $k)) { $hasAdult = true; break; } }
            if ($hasAdult) continue;
            $isFigName = str_contains(mb_strtolower((string)$r['name']), 'figurinha');
            if ((int)($r['is_adult'] ?? 0) === 1 && (string)$r['category'] !== 'Adulto 18+') {
                db()->prepare("UPDATE groups_whats SET is_adult=0 WHERE id=?")->execute([(int)$r['id']]);
            }
            if ($isFigName && (string)$r['category'] === 'Adulto 18+') {
                db()->prepare("UPDATE groups_whats SET is_adult=0, category='Figurinhas' WHERE id=?")->execute([(int)$r['id']]);
            }
            $reason = mb_strtolower((string)($r['block_reason'] ?? ''));
            if (in_array((string)$r['status'], ['blocked','block'], true) && str_contains($reason, 'adulto')) {
                try { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='', review_note='', is_adult=0, free_expires_at=? WHERE id=?")->execute([date('Y-m-d H:i:s', time()+86400), (int)$r['id']]); }
                catch (Throwable $e) { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='', is_adult=0 WHERE id=?")->execute([(int)$r['id']]); }
            }
        }
        setting_set('fix113_done', '1');
    } catch (Throwable $e) { /* correcao nunca derruba o site */ }
}

function mp_api(string $method, string $path, ?array $body = null, array $extraHeaders = []): ?array {
    $token = cfg()['mp_access_token'];
    if (!$token) return null;
    $ch = curl_init('https://api.mercadopago.com' . $path);
    curl_setopt_array($ch, [

                      CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . $token, 'Content-Type: application/json'], $extraHeaders),
        CURLOPT_POSTFIELDS => $body ? json_encode($body) : null, CURLOPT_TIMEOUT => 20,
    ]);
    $out = curl_exec($ch); curl_close($ch);
    return $out ? json_decode($out, true) : null;
}

// ---------- Pedido nº 109: checkout PROPRIO com Pix, sem sair do site ----------
// O comprador NAO e redirecionado pra nenhuma tela externa e NENHUM nome ou
// logo de provedor aparece pra ele: a pagina de pagamento do proprio site
// cria o Pix direto na API de pagamentos (POST /v1/payments,
// payment_method_id=pix), mostra o QR Code e o codigo copia e cola ali
// mesmo e acompanha a confirmacao por consulta de status (a pagina pergunta
// de tempos em tempos) + webhook (webhook.php) — os dois caminhos chamam
// confirm_payment(), que reconsulta o pagamento na API e so entao ativa.
// Pedido nº 109: a API de Pix exige o documento do pagador (CPF) — sem ele
// a criacao e recusada. Validacao por digitos verificadores (modulo 11);
// o CPF NAO fica gravado no banco: vai so na chamada que gera o Pix.
function cpf_digits_224(string $cpf): string { return preg_replace('/\D/', '', $cpf) ?? ''; }
function cpf_mask_224(string $cpf): string {
        $d = cpf_digits_224($cpf);
        if (strlen($d) !== 11) return '';
        return '***.***.' . substr($d, 6, 3) . '-**';
}
function user_saved_cpf_224(int $userId): string {
        if ($userId <= 0) return '';
        try {
                    $st = db()->prepare("SELECT payer_cpf FROM users WHERE id=?");
                    $st->execute([$userId]);
                    $v = cpf_digits_224((string)($st->fetchColumn() ?: ''));
                    return cpf_valid_109($v) ? $v : '';
        } catch (Throwable $e) { return ''; }
}
function user_save_cpf_224(int $userId, string $cpf): void {
        $d = cpf_digits_224($cpf);
        if ($userId <= 0 || !cpf_valid_109($d)) return;
        try { db()->prepare("UPDATE users SET payer_cpf=? WHERE id=?")->execute([$d, $userId]); } catch (Throwable $e) {}
}
function checkout_effective_cpf_224(int $userId, string $posted): string {
        $saved = user_saved_cpf_224($userId);
        if ($saved !== '') {
                    if (str_contains($posted, '*')) return $saved;
                    $d = cpf_digits_224($posted);
                    if ($d === '' || $d === $saved) return $saved;
                    return $d;
        }
        return cpf_digits_224($posted);
}
function cpf_valid_109(string $cpf): bool {
    $d = preg_replace('/\D/', '', $cpf) ?? '';
    if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) return false;
    for ($t = 9; $t < 11; $t++) {
        $sum = 0;
        for ($i = 0; $i < $t; $i++) $sum += (int)$d[$i] * (($t + 1) - $i);
        if ((int)$d[$t] !== ((10 * $sum) % 11) % 10) return false;
    }
    return true;
}

function mp_create_pix_payment(int $payId, float $amount, string $description, string $payerEmail, string $payerName, string $payerCpf = ''): ?array {
    $parts = $payerName !== '' ? (preg_split('/\s+/', trim($payerName)) ?: []) : [];
    $payer = [
        'email' => $payerEmail,
        'first_name' => $parts[0] ?? 'Cliente',
        'last_name' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'AcheLinks Grupos WhatsApp',
    ];
    $cpfDigits = preg_replace('/\D/', '', $payerCpf) ?? '';
    if ($cpfDigits !== '') $payer['identification'] = ['type' => 'CPF', 'number' => $cpfDigits];
    $body = [
        'transaction_amount' => round($amount, 2),
        'description' => $description,
        'payment_method_id' => 'pix',
        'external_reference' => (string)$payId,
        'notification_url' => cfg()['site_url'] . '/webhook.php',
        'date_of_expiration' => date('Y-m-d\TH:i:s.000P', time() + 30 * 60), // Pix vale 30 min
        'payer' => $payer,
    ];
    // Chave de idempotencia = a linha do pagamento: repetir a chamada (duplo
    // clique, recarregar) devolve o MESMO Pix em vez de criar outro.
    $res = mp_api('POST', '/v1/payments', $body, ['X-Idempotency-Key: achegrupo-pix-' . $payId]);
    if (!$res || empty($res['id']) || empty($res['point_of_interaction']['transaction_data']['qr_code'] ?? null)) {
        // Diagnostico (pedido nº 109): guarda o motivo REAL devolvido pela
        // API (sem token e sem dados do pagador) pra leitura do dono em
        // Admin > Configuracoes > Integracoes. Sem isso, a falha e cega.
        try {
            $errParts = [];
            if (is_array($res)) {
                if (!empty($res['message'])) $errParts[] = (string)$res['message'];
                if (!empty($res['error'])) $errParts[] = 'error=' . (string)$res['error'];
                if (!empty($res['status'])) $errParts[] = 'status=' . (string)$res['status'];
                foreach (($res['cause'] ?? []) as $c) {
                    if (is_array($c)) $errParts[] = 'cause ' . (string)($c['code'] ?? '') . ': ' . (string)($c['description'] ?? '');
                }
            }
            setting_set('pix_last_error_109', date('Y-m-d H:i:s') . ' — ' . ($errParts ? implode(' | ', $errParts) : 'resposta vazia/sem QR da API'));
        } catch (Throwable $e) { /* diagnostico nunca derruba o checkout */ }
        return null;
    }
    try { setting_set('pix_last_error_109', ''); } catch (Throwable $e) {}
    $td = $res['point_of_interaction']['transaction_data'] ?? [];
    return [
        'id' => (string)$res['id'],
        'status' => (string)($res['status'] ?? 'pending'),
        'qr_code' => (string)$td['qr_code'],
        'qr_code_base64' => (string)($td['qr_code_base64'] ?? ''),
        'expires_at' => (string)($res['date_of_expiration'] ?? ''),
    ];
}

// ---------- Pedido nº 111: checkout TRANSPARENTE pela Orders API ----------
// Complemento tecnico do nº 109, confirmado na documentacao oficial do
// Mercado Pago (developers, referencia "Crear order" POST /v1/orders e
// guia de Pix do Checkout Transparente): o checkout invisivel do MP e o
// Checkout Transparente, e no Brasil a criacao passa pela ORDERS API.
// POST /v1/orders (type=online, processing automatic) com
// transactions.payments[0].payment_method.id=pix e type=bank_transfer
// devolve, na propria resposta, transactions.payments[0].payment_method
// .qr_code (copia e cola) e .qr_code_base64 (imagem do QR) — a pagina do
// site exibe os dois sem sair do AcheLinks Grupos WhatsApp, igual ao nº 109.
// Confirmacao: (1) webhook com topico de order (configurado no painel
// "Suas integracoes" do MP apontando pra webhook.php) e (2) a consulta
// GET /v1/orders/{order_id} feita pelo polling da pagina — order com
// status=processed / status_detail=accredited e confirm_order_payment().
// Requisitos de conta (fora do codigo): Access Token de PRODUCAO no
// config.php (o site ja usa) e CHAVE PIX cadastrada na conta do MP.
// Sem chave Pix a API recusa a criacao: o erro real fica gravado em
// pix_last_error_111 (Admin > Configuracoes > Integracoes) e, quando o
// erro indica falta de chave, pix_key_hint_111 guarda o passo exato pro
// dono (app/site do Mercado Pago > Pix > cadastrar chave Pix).
function mp_record_order_error_111(?array $res, string $fallback = ''): void {
    try {
        $errParts = [];
        if (is_array($res)) {
            if (!empty($res['message'])) $errParts[] = (string)$res['message'];
            if (!empty($res['error'])) $errParts[] = 'error=' . (string)$res['error'];
            if (!empty($res['status'])) $errParts[] = 'status=' . (string)$res['status'];
            $causes = $res['cause'] ?? ($res['causes'] ?? []);
            foreach ((array)$causes as $c) {
                if (is_array($c)) $errParts[] = 'cause ' . (string)($c['code'] ?? '') . ': ' . (string)($c['description'] ?? '');
            }
        }
        $msg = $errParts ? implode(' | ', $errParts) : $fallback;
        if ($msg === '') return;
        setting_set('pix_last_error_111', date('Y-m-d H:i:s') . ' — ' . $msg);
        $low = strtolower($msg);
        if (strpos($low, 'pix') !== false && (strpos($low, 'key') !== false || strpos($low, 'chave') !== false || strpos($low, 'without') !== false || strpos($low, 'not registered') !== false || strpos($low, 'nao cadastr') !== false)) {
            setting_set('pix_key_hint_111', 'A conta do Mercado Pago parece NAO ter chave Pix cadastrada. Passo do dono: no app ou site do Mercado Pago, abra a area Pix e cadastre uma chave Pix (CPF, e-mail, celular ou aleatoria) na MESMA conta do Access Token de producao do site. Sem esse cadastro a Orders API recusa a geracao do Pix.');
        }
    } catch (Throwable $e) { /* diagnostico nunca derruba o checkout */ }
}

function mp_create_pix_order_111(int $payId, float $amount, string $description, string $payerEmail, string $payerName, string $payerCpf = ''): ?array {
    $parts = $payerName !== '' ? (preg_split('/\s+/', trim($payerName)) ?: []) : [];
    $payer = [
        'email' => $payerEmail,
        'first_name' => $parts[0] ?? 'Cliente',
        'last_name' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'AcheLinks Grupos WhatsApp',
        'entity_type' => 'individual',
    ];
    $cpfDigits = preg_replace('/\D/', '', $payerCpf) ?? '';
    if ($cpfDigits !== '') $payer['identification'] = ['type' => 'CPF', 'number' => $cpfDigits];
    $amt = number_format(round($amount, 2), 2, '.', '');
    $body = [
        'type' => 'online',
        'processing_mode' => 'automatic',
        'external_reference' => (string)$payId,
        'total_amount' => $amt,
        'description' => $description,
        'items' => [[
            'title' => $description,
            'unit_price' => $amt,
            'quantity' => 1,
        ]],
        'payer' => $payer,
        'transactions' => ['payments' => [[
            'amount' => $amt,
            'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'],
            'expiration_time' => 'PT30M', // Pix vale 30 min (duracao ISO 8601)
        ]]],
    ];
    // Idempotencia = a linha do pagamento: repetir a chamada devolve a
    // MESMA order em vez de criar outra cobranca.
    $res = mp_api('POST', '/v1/orders', $body, ['X-Idempotency-Key: achegrupo-order-' . $payId]);
    $pay = is_array($res) ? ($res['transactions']['payments'][0] ?? null) : null;
    $pm = is_array($pay) ? ($pay['payment_method'] ?? []) : [];
    if (!$res || empty($res['id']) || !is_array($pay) || empty($pm['qr_code'])) {
        mp_record_order_error_111(is_array($res) ? $res : null, 'resposta vazia/sem QR da Orders API');
        return null;
    }
    try {
        setting_set('pix_last_error_111', '');
        setting_set('pix_key_hint_111', '');
    } catch (Throwable $e) {}
    $expires = '';
    if (!empty($pay['date_of_expiration'])) $expires = (string)$pay['date_of_expiration'];
    elseif (!empty($res['expiration_time']) && strtotime((string)$res['expiration_time'])) $expires = (string)$res['expiration_time'];
    if ($expires === '' || !strtotime($expires)) $expires = date('Y-m-d\TH:i:s.000P', time() + 30 * 60);
    return [
        'order_id' => (string)$res['id'],
        'id' => (string)($pay['id'] ?? $res['id']),
        'status' => (string)($res['status'] ?? 'created'),
        'qr_code' => (string)$pm['qr_code'],
        'qr_code_base64' => (string)($pm['qr_code_base64'] ?? ''),
        'expires_at' => $expires,
    ];
}

// ---------- Pedido nº 223: NUNCA cobrar duplicado (complemento do nº 222) ----------
// Regra do dono (2026-12-24 18:09): COBRANCA DUPLICADA e problema serio.
// Tres travas no checkout proprio:
// (1) IDENTIFICACAO UNICA DA COMPRA: checkout_key223() = usuario + grupo +
//     plano + duracao + valor. Clique duplo, F5/recarregar, tentar de novo
//     ou repetir a chamada NUNCA cria segunda cobranca: enquanto um Pix
//     daquela compra estiver aguardando, find_reusable_pending223() acha a
//     MESMA linha e o checkout mostra o MESMO Pix (a geracao tambem ja usa
//     X-Idempotency-Key por linha, nº 109/111). O checkout roda sob trava
//     de arquivo por compra (checkout_lock223), entao nem dois POSTs ao
//     mesmo tempo furam a regra. Pix vencido/cancelado NAO e reusado:
//     compra nova so nasce quando nao ha Pix valido aguardando.
// (2) UM PAGAMENTO = UMA ATIVACAO: claim_activation223() e um UPDATE
//     ATOMICO (status 'pending' -> 'approved' + activation_count=1 numa
//     so instrucao). Webhook repetido, polling da pagina e cron chamando
//     ao mesmo tempo: so o primeiro reivindica; os outros veem 0 linhas
//     afetadas e NAO ativam de novo — nem um minuto a mais, nem a menos.
// (3) DUPLICIDADE MESMO ASSIM = DETECTA, DEVOLVE E AVISA: se um SEGUNDO
//     pagamento distinto (outra linha/outro id do provedor) for aprovado
//     pra mesma compra (Pix que coexistiram: a segunda linha foi criada
//     antes de a primeira ser paga — ex.: linhas criadas antes desta
//     trava, ou corrida extrema), handle_duplicate223() NAO ativa nada,
//     marca a linha como duplicada, pede o REEMBOLSO INTEGRAL automatico
//     na API oficial (Orders: POST /v1/orders/{id}/refund; fluxo antigo:
//     POST /v1/payments/{id}/refunds, sempre com X-Idempotency-Key
//     propria), avisa o comprador no sininho e registra o alerta pro dono
//     em autonomia_log + setting duplicate_last_223 + lista propria na
//     aba Admin > Pagamentos. Se o reembolso automatico falhar, a linha
//     fica 'duplicate' (sem refund id) e a Central Autonoma tenta de novo
//     a cada ciclo (duplicate_scan223) — e o alerta no admin diz que a
//     devolucao precisa ser manual, sem esconder o problema.
// Compra NOVA de verdade (renovacao depois que a anterior ja foi paga e
// ativada) NAO e duplicidade: a linha nova nasce DEPOIS do paid_at da
// anterior, nao coexistiu com ela, e ativa normalmente.
function checkout_key223(int $userId, int $groupId, int $days, int $hours, float $amount): string {
    return hash('sha256', $userId . '|' . $groupId . '|' . $days . '|' . $hours . '|' . number_format(round($amount, 2), 2, '.', ''));
}
function find_reusable_pending223(int $userId, int $groupId, int $days, int $hours, float $amount): ?array {
    try {
        // Filtro de horas/valor em PHP (nao em COALESCE/ROUND no SQL):
        // comparacao de expressao com parametro perde a afinidade de tipo
        // no SQLite e nao casaria — coluna direta casa nos dois bancos.
        $st = db()->prepare("SELECT * FROM payments WHERE user_id=? AND group_id=? AND plan_days=? AND status='pending' ORDER BY id DESC LIMIT 20");
        $st->execute([$userId, $groupId, $days]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int)($row['plan_hours'] ?? 0) !== $hours || abs((float)$row['amount'] - $amount) >= 0.005) continue;
            $pix = (string)($row['pix_copy_paste'] ?? '');
            if ($pix === '') return $row; // linha criada e o Pix falhou: retentar REUSA a mesma linha/idempotencia
            $exp = !empty($row['pix_expires_at']) ? strtotime((string)$row['pix_expires_at']) : 0;
            if (!$exp || $exp > time()) return $row; // Pix ainda valido aguardando: mostrar o MESMO
        }
    } catch (Throwable $e) { /* sem reuso, o checkout segue o fluxo normal */ }
    return null;
}
function checkout_lock223(string $key) {
    try {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $h = @fopen($dir . '/checkout223-' . substr(hash('sha256', $key), 0, 24) . '.lock', 'c');
        if ($h && flock($h, LOCK_EX)) return $h;
        if ($h) fclose($h);
    } catch (Throwable $e) { /* sem trava de arquivo, valem as demais travas */ }
    return null;
}
function checkout_unlock223($h): void { if ($h) { try { flock($h, LOCK_UN); fclose($h); } catch (Throwable $e) {} } }
function duplicate_original223(array $row, string $mpPaymentId): ?array {
    try {
        $id = (int)($row['id'] ?? 0);
        if ($mpPaymentId !== '') {
            $st = db()->prepare("SELECT * FROM payments WHERE status='approved' AND mp_payment_id=? AND id<>? ORDER BY id ASC LIMIT 1");
            $st->execute([$mpPaymentId, $id]);
            $same = $st->fetch(PDO::FETCH_ASSOC);
            if ($same) return $same; // MESMO pagamento do provedor em duas linhas: duplicidade certa
        }
        $st = db()->prepare("SELECT * FROM payments WHERE status='approved' AND id<>? AND user_id=? AND group_id=? AND plan_days=? ORDER BY id ASC LIMIT 20");
        $st->execute([$id, (int)$row['user_id'], (int)$row['group_id'], (int)$row['plan_days']]);
        $rowCreated = !empty($row['created_at']) ? (int)strtotime((string)$row['created_at']) : 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $orig) {
            if ((int)($orig['plan_hours'] ?? 0) !== (int)($row['plan_hours'] ?? 0) || abs((float)$orig['amount'] - (float)$row['amount']) >= 0.005) continue; // mesma compra = mesmo plano/duracao/valor (filtro em PHP, ver find_reusable_pending223)
            $origCreated = !empty($orig['created_at']) ? (int)strtotime((string)$orig['created_at']) : 0;
            // Coexistencia: esta linha ja existia (Pix gerado) quando a
            // original foi paga — sao a MESMA compra paga duas vezes.
            // Comparacao SEMPRE no relogio do banco: created_at (default
            // do banco) x paid_db_at223 (CURRENT_TIMESTAMP do claim). Sem
            // paid_db_at223 (linhas antigas), vale a janela de criacao:
            // dois Pix da mesma compra nascem a no maximo 30 min um do
            // outro (validade do Pix); compra nova nasce fora da janela
            // ou depois da ativacao registrada.
            $origPaidDb = !empty($orig['paid_db_at223']) ? (int)strtotime((string)$orig['paid_db_at223']) : 0;
            // Direcao: a ORIGINAL e quem ativou PRIMEIRO. Se esta linha ja
            // esta aprovada (varredura), so vale original ativada ANTES
            // dela — senao a varredura marcaria a compra certa como
            // duplicada de uma renovacao legitima posterior.
            $rowPaidDb = !empty($row['paid_db_at223']) ? (int)strtotime((string)$row['paid_db_at223']) : 0;
            if ($rowPaidDb && $origPaidDb && !($origPaidDb < $rowPaidDb || ($origPaidDb === $rowPaidDb && (int)$orig['id'] < $id))) continue;
            if ($rowCreated && $origCreated && $origPaidDb && $rowCreated < $origPaidDb && $rowCreated >= $origCreated - 1800) return $orig;
            if ($rowCreated && $origCreated && !$origPaidDb && !$rowPaidDb && (int)$orig['id'] < $id && abs($rowCreated - $origCreated) <= 1800) return $orig;
        }
    } catch (Throwable $e) { /* deteccao nunca derruba a confirmacao */ }
    return null;
}
function mp_refund_duplicate223(array $row, string $mpPaymentId): array {
    // Devolve [ok, refund_id, detalhe]. Integral, com idempotencia propria:
    // repetir o pedido de reembolso nao reembolsa duas vezes no provedor.
    $amount = round((float)($row['amount'] ?? 0), 2);
    $idem = ['X-Idempotency-Key: achegrupo-refund223-' . (int)($row['id'] ?? 0)];
    $orderId = (string)($row['mp_order_id'] ?? '');
    if ($orderId !== '') {
        $res = mp_api('POST', '/v1/orders/' . urlencode($orderId) . '/refund', null, $idem);
        if (is_array($res) && (($res['status'] ?? '') === 'refunded' || ($res['status_detail'] ?? '') === 'refunded' || !empty($res['transactions']['refunds']))) {
            $rid = (string)($res['transactions']['refunds'][0]['id'] ?? ($res['id'] ?? $orderId));
            return [true, $rid, 'reembolso da order ' . $orderId . ' confirmado pelo provedor'];
        }
        return [false, '', 'Orders API nao confirmou o reembolso da order ' . $orderId . ($res && !empty($res['message']) ? ': ' . (string)$res['message'] : '')];
    }
    if ($mpPaymentId !== '' && is_numeric($mpPaymentId)) {
        $res = mp_api('POST', '/v1/payments/' . urlencode($mpPaymentId) . '/refunds', ['amount' => $amount], $idem);
        if (is_array($res) && !empty($res['id'])) return [true, (string)$res['id'], 'reembolso ' . (string)$res['id'] . ' do pagamento ' . $mpPaymentId];
        return [false, '', 'API de pagamentos nao confirmou o reembolso do pagamento ' . $mpPaymentId . ($res && !empty($res['message']) ? ': ' . (string)$res['message'] : '')];
    }
    return [false, '', 'sem order nem pagamento numerico pra reembolsar automaticamente'];
}
function handle_duplicate223(array $row, string $mpPaymentId, string $mpOrderId = ''): bool {
    $orig = duplicate_original223($row, $mpPaymentId);
    if (!$orig) return false;
    $id = (int)$row['id'];
    if ($mpOrderId !== '' && empty($row['mp_order_id'])) $row['mp_order_id'] = $mpOrderId;
    [$okRefund, $refundId, $detail] = mp_refund_duplicate223($row, $mpPaymentId);
    try {
        db()->prepare("UPDATE payments SET status=?, duplicate_of=?, duplicate_refund_id=?, duplicate_at=?, mp_payment_id=CASE WHEN ?<>'' THEN ? ELSE mp_payment_id END, paid_at=COALESCE(paid_at,?) WHERE id=? AND status IN ('pending','approved')")
            ->execute([$okRefund ? 'duplicate_refunded' : 'duplicate', (int)$orig['id'], $refundId, date('Y-m-d H:i:s'), $mpPaymentId, $mpPaymentId, date('Y-m-d H:i:s'), $id]);
    } catch (Throwable $e) { autonomia_log('cobranca_duplicada223_falhou_marcar', 'payment ' . $id . ': ' . $e->getMessage()); }
    $msg = 'payment ' . $id . ' (R$ ' . number_format((float)$row['amount'], 2, ',', '.') . ', grupo ' . (int)$row['group_id'] . ') e DUPLICADO do payment ' . (int)$orig['id'] . ' — NAO ativado de novo. ' . ($okRefund ? 'Reembolso automatico feito: ' . $detail : 'REEMBOLSO AUTOMATICO FALHOU (' . $detail . ') — devolver manualmente pelo provedor.');
    autonomia_log('cobranca_duplicada223', $msg);
    try { setting_set('duplicate_last_223', date('Y-m-d H:i:s') . ' — ' . $msg); } catch (Throwable $e) {}
    try {
        db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?, 'duplicate_charge', 'sistema', ?, ?)")
            ->execute([(int)$row['user_id'], (int)$row['group_id'],
                $okRefund ? 'Cobrança duplicada devolvida' : 'Cobrança duplicada identificada',
                $okRefund
                    ? 'Detectamos que esta compra foi cobrada duas vezes. O valor repetido foi devolvido automaticamente e o seu plano segue ativo uma única vez, pelo prazo exato que você comprou.'
                    : 'Detectamos que esta compra foi cobrada duas vezes. O valor repetido está marcado para devolução e o seu plano segue ativo uma única vez, pelo prazo exato que você comprou.']);
    } catch (Throwable $e) { /* aviso ao comprador nunca derruba o fluxo */ }
    return true;
}
function claim_activation223(int $rowId, string $mpPaymentId, string $mpOrderId = ''): bool {
    // UPDATE atomico: so reivindica quem ainda esta 'pending' e nunca
    // ativou. Webhook + polling + cron simultaneos: exatamente UM passa.
    try {
        if ($mpOrderId !== '') {
            $up = db()->prepare("UPDATE payments SET status='approved', mp_order_id=?, mp_payment_id=CASE WHEN ?<>'' THEN ? ELSE mp_payment_id END, paid_at=?, paid_db_at223=CURRENT_TIMESTAMP, activation_count=1 WHERE id=? AND status='pending' AND COALESCE(activation_count,0)=0");
            $up->execute([$mpOrderId, $mpPaymentId, $mpPaymentId, date('Y-m-d H:i:s'), $rowId]);
        } else {
            $up = db()->prepare("UPDATE payments SET status='approved', mp_payment_id=?, paid_at=?, paid_db_at223=CURRENT_TIMESTAMP, activation_count=1 WHERE id=? AND status='pending' AND COALESCE(activation_count,0)=0");
            $up->execute([$mpPaymentId, date('Y-m-d H:i:s'), $rowId]);
        }
        return $up->rowCount() === 1;
    } catch (Throwable $e) { autonomia_log('claim_activation223_falhou', 'payment ' . $rowId . ': ' . $e->getMessage()); return false; }
}
function duplicate_scan223(int $limit = 50): int {
    // Rede de seguranca da Central Autonoma: (a) tenta de novo o reembolso
    // de duplicidade ja marcada cujo reembolso falhou; (b) procura pares
    // aprovados coexistentes (criados antes da trava ou por corrida) e
    // trata o mais novo como duplicado — sem ativar nada a mais.
    $handled = 0;
    try {
        $st = db()->prepare("SELECT * FROM payments WHERE status='duplicate' AND (duplicate_refund_id IS NULL OR duplicate_refund_id='') ORDER BY id ASC LIMIT " . (int)$limit);
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            [$okRefund, $refundId, $detail] = mp_refund_duplicate223($row, (string)($row['mp_payment_id'] ?? ''));
            if ($okRefund) {
                db()->prepare("UPDATE payments SET status='duplicate_refunded', duplicate_refund_id=? WHERE id=?")->execute([$refundId, (int)$row['id']]);
                autonomia_log('cobranca_duplicada223', 'payment ' . (int)$row['id'] . ' — reembolso refeito no ciclo automatico: ' . $detail);
                $handled++;
            }
        }
    } catch (Throwable $e) { autonomia_log('duplicate_scan223_falhou', $e->getMessage()); }
    try {
        $st = db()->prepare("SELECT * FROM payments WHERE status='approved' AND created_at>=? ORDER BY id ASC LIMIT " . (int)$limit);
        $st->execute([date('Y-m-d H:i:s', time() - 7 * 86400)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (handle_duplicate223($row, (string)($row['mp_payment_id'] ?? ''))) $handled++;
        }
    } catch (Throwable $e) { autonomia_log('duplicate_scan223_falhou', $e->getMessage()); }
    return $handled;
}

// Confirma uma ORDER na API e ativa o plano: so com status processed
// (status_detail accredited), valor pago cobrindo o valor da linha e
// external_reference batendo com a linha. Idempotente.
function confirm_order_payment(int $paymentRowId, string $mpOrderId): void {
    $ord = mp_api('GET', '/v1/orders/' . urlencode($mpOrderId));
    if (!$ord) return;
    $status = (string)($ord['status'] ?? '');
    $detail = (string)($ord['status_detail'] ?? '');
    if (!($status === 'processed' || $detail === 'accredited')) return;
    $st = db()->prepare("SELECT * FROM payments WHERE id = ?");
    $st->execute([$paymentRowId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] === 'approved') return; // idempotente
    $paid = $ord['total_paid_amount'] ?? ($ord['transactions']['payments'][0]['paid_amount'] ?? ($ord['total_amount'] ?? null));
    if ($paid !== null && (float)$paid + 0.01 < (float)$row['amount']) return;
    if (!empty($ord['external_reference']) && is_numeric($ord['external_reference']) && (int)$ord['external_reference'] !== $paymentRowId) return;
    $txId = (string)($ord['transactions']['payments'][0]['id'] ?? '');
    // Pedido nº 223: duplicidade (outra cobranca da mesma compra ja
    // aprovada) NAO ativa de novo — detecta, reembolsa e avisa o dono.
    if (handle_duplicate223($row, $txId, $mpOrderId)) return;
    // Pedido nº 223: ativacao ATOMICA — webhook + polling + cron juntos
    // so ativam UMA vez (claim_activation223).
    if (!claim_activation223($paymentRowId, $txId, $mpOrderId)) return;
    $hours = isset($row['plan_hours']) && $row['plan_hours'] !== null && (int)$row['plan_hours'] > 0
        ? (int)$row['plan_hours'] : null;
    // Pedido nº 240: compra de IMPULSOS vira SALDO (sem validade) no Meu
    // Painel do cliente — nao aplica direto neste grupo.
    if (activate_impulse_credit_if_any240($row) > 0) return;
    activate_paid_period((int)$row['group_id'], (int)$row['plan_days'], $hours);
}

// Consulta o estado REAL do pagamento na API e reflete na linha: aprovado
// ativa o destaque via confirm_payment() (idempotente); cancelado/recusado/
// vencido marca a linha pra pagina de pagamento avisar o comprador.
// Usado pela pagina de pagamento (polling) — o webhook e o outro caminho.
// Pedido nº 111: linha com order consulta a ORDER primeiro (GET
// /v1/orders/{id}); linha antiga (sem order) segue no fluxo do nº 109.
function payment_sync_status(int $payId): string {
    $st = db()->prepare("SELECT * FROM payments WHERE id = ?");
    $st->execute([$payId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'not_found';
    if ($row['status'] === 'approved') return 'approved';
    // Pedido nº 111: fluxo da Orders API — consulta a order antes de tudo.
    $orderId = (string)($row['mp_order_id'] ?? '');
    if ($orderId !== '') {
        $ord = mp_api('GET', '/v1/orders/' . urlencode($orderId));
        if ($ord) {
            $oStatus = (string)($ord['status'] ?? '');
            $oDetail = (string)($ord['status_detail'] ?? '');
            if ($oStatus === 'processed' || $oDetail === 'accredited') {
                confirm_order_payment($payId, $orderId);
                $st2 = db()->prepare("SELECT status FROM payments WHERE id = ?");
                $st2->execute([$payId]);
                return (string)($st2->fetchColumn() ?: 'pending');
            }
            if (in_array($oStatus, ['canceled', 'cancelled', 'expired', 'failed', 'refunded'], true) && $row['status'] === 'pending') {
                $new = $oStatus === 'expired' ? 'expired' : 'cancelled';
                db()->prepare("UPDATE payments SET status = ? WHERE id = ?")->execute([$new, $payId]);
                return $new;
            }
            return (string)$row['status']; // created/action_required/processing: segue aguardando
        }
        return (string)$row['status'];
    }
    $mpId = (string)($row['mp_payment_id'] ?? '');
    if ($mpId === '') return (string)$row['status'];
    $pay = mp_api('GET', '/v1/payments/' . urlencode($mpId));
    if (!$pay) return (string)$row['status'];
    $mpStatus = (string)($pay['status'] ?? '');
    if ($mpStatus === 'approved') {
        confirm_payment($payId, $mpId);
        $st2 = db()->prepare("SELECT status FROM payments WHERE id = ?");
        $st2->execute([$payId]);
        return (string)($st2->fetchColumn() ?: 'pending');
    }
    if (in_array($mpStatus, ['cancelled', 'rejected', 'expired', 'refunded', 'charged_back'], true) && $row['status'] === 'pending') {
        $new = $mpStatus === 'expired' ? 'expired' : 'cancelled';
        db()->prepare("UPDATE payments SET status = ? WHERE id = ?")->execute([$new, $payId]);
        return $new;
    }
    return (string)$row['status'];
}

// Chamado pelo webhook e pela consulta de status da pagina do Pix
// (payment_sync_status): reconsulta o pagamento na API e ativa o destaque.
function confirm_payment(int $paymentRowId, string $mpPaymentId): void {
    $pay = mp_api('GET', '/v1/payments/' . urlencode($mpPaymentId));
    if (!$pay || ($pay['status'] ?? '') !== 'approved') return;
    $st = db()->prepare("SELECT * FROM payments WHERE id = ?");
    $st->execute([$paymentRowId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] === 'approved') return; // idempotente
    // Pedido nº 35 (item 7): o valor confirmado na API do MP precisa cobrir
    // o valor cobrado na linha do pagamento — webhook/pagina de retorno
    // nunca ativa destaque por valor menor nem por referencia trocada.
    if (isset($pay['transaction_amount']) && (float)$pay['transaction_amount'] + 0.01 < (float)$row['amount']) return;
    if (!empty($pay['external_reference']) && is_numeric($pay['external_reference']) && (int)$pay['external_reference'] !== $paymentRowId) return;
    // Pedido nº 223: duplicidade NAO ativa de novo — detecta, reembolsa e
    // avisa; ativacao ATOMICA garante 1 pagamento = 1 ativacao exata.
    if (handle_duplicate223($row, $mpPaymentId)) return;
    if (!claim_activation223($paymentRowId, $mpPaymentId)) return;
    // Pedido nº 25: vale a duracao comprada (plan_hours gravado no checkout),
    // mesmo se o dono tiver mudado a configuracao depois da compra.
    $hours = isset($row['plan_hours']) && $row['plan_hours'] !== null && (int)$row['plan_hours'] > 0
        ? (int)$row['plan_hours'] : null;
    // Pedido nº 240: compra de IMPULSOS vira SALDO (sem validade) no Meu
    // Painel do cliente — nao aplica direto neste grupo.
    if (activate_impulse_credit_if_any240($row) > 0) return;
    activate_paid_period((int)$row['group_id'], (int)$row['plan_days'], $hours);
}

// Aplica um pagamento aprovado ao prazo do grupo (separado do webhook pra
// poder ser testado e reusado). Planos (7/20/30 dias): destaque ate
// highlight_until, somando ao vencimento atual se ainda estiver ativo.
// Prorrogacao expressa (pedido nº 8, plan_days = 1): +24h no prazo ATIVO —
// se o grupo esta pago, soma no highlight_until; se esta no gratis (ou ja
// saiu do ar), soma no free_expires_at a partir do maior entre o vencimento
// gratis e agora, e limpa os avisos de vencimento do gratis pra poderem
// disparar de novo no novo prazo. Sem virar destaque: so ganha tempo no ar.
function activate_paid_period(int $groupId, int $days, ?int $hours = null): void {
    $st2 = db()->prepare("SELECT * FROM groups_whats WHERE id = ?");
    $st2->execute([$groupId]);
    $g = $st2->fetch(PDO::FETCH_ASSOC);
    if (!$g) return;
    if (is_express_days($days)) {
        // Pedido nº 201: IMPULSO de 24h = Premium (destaque) por 24 horas.
        // NAO prorroga permanencia: o grupo ja fica no ar como normal; o
        // impulso poe/soma tempo no highlight_until (topos: carrossel
        // Premium, categoria, relacionados e busca). Acabou, volta a normal.
        $secs = ($hours !== null && $hours > 0 ? $hours : express_hours()) * 3600;
        $base = (!empty($g['highlight_until']) && strtotime($g['highlight_until']) > time()) ? strtotime($g['highlight_until']) : time();
        $until = date('Y-m-d H:i:s', $base + $secs);
        db()->prepare("UPDATE groups_whats SET highlight_until = ?, highlight_warned_at = NULL, highlight_expired_notified_at = NULL, expired_at = NULL WHERE id = ?")->execute([$until, $groupId]);
        benefits222_snapshot_highlight($groupId, 'activate_paid_period_express222');
        fb_promo_enqueue_172($groupId);
        return;
    }
    $cur = $g['highlight_until'] ?? null;
    $base = ($cur && strtotime($cur) > time()) ? strtotime($cur) : time(); // renovacao soma ao vencimento atual
    // Pedido nº 25: se o pagamento gravou a duracao comprada, ela manda.
    $until = date('Y-m-d H:i:s', $base + ($hours !== null && $hours > 0 ? $hours * 3600 : $days * 86400));
    // Pedido nº 7: pagamento novo rearma os avisos de prazo acabando/vencido.
    // Pedido nº 11: upgrade pago reativa o grupo expirado (expired_at limpa).
    db()->prepare("UPDATE groups_whats SET highlight_until = ?, highlight_warned_at = NULL, highlight_expired_notified_at = NULL, expired_at = NULL WHERE id = ?")->execute([$until, $groupId]);
    benefits222_snapshot_highlight($groupId, 'activate_paid_period222'); // nº 222: pagamento ativado ja nasce no cofre
    fb_promo_enqueue_172($groupId); // pedido nº 172: destaque ativado entra na fila de divulgacao da pagina Ache Grupos no Facebook
}

// ---------- Pedido nº 6: grupos garimpados (divulgacao gratuita) ----------
// 13 grupos reais garimpados em 2026-12-21 nos diretorios GruposBrasil e
// GruposZap (nome, categoria, descricao, foto e link de convite verificado na
// pagina oficial do WhatsApp), pra popular o site e gerar conteudo inicial.
// Entram marcados como source='garimpado', aprovados e GRATIS — e, como manda
// o pedido nº 5, o gratis dura 24h (free_expires_at); permanencia longa e de
// quem paga. Sem apostas, rifas, adulto ou renda facil (excluidos no garimpo).
// Links normalizados pra forma oficial chat.whatsapp.com/<codigo> (a origem
// de alguns era chat.whatsapp.com/invite/<codigo>, que o site nao aceita).
function garimpados_data(): array {
    return [
        ['CONVERSAS', 'Amizade', 'https://chat.whatsapp.com/CaWHXSJ9eARBnSQBrkoa7E', 'https://img.gruposbrasil.com.br/groups/BvBYo3O3bQpR4B2z1tFZVw.webp', 'Grupo destinado a fazer novas amizades e compartilhar bons momentos. Conheça pessoas de todo o Brasil, converse com quem está por perto ou tem interesses parecidos com os seus.'],
        ['TROCA DE FIGURINHAS', 'Figurinhas', 'https://chat.whatsapp.com/KYBXtua1cDs9s3RDDI6EPW', 'https://img.gruposbrasil.com.br/groups/8mysbv.webp', 'Grupo criado pra trocar figurinhas, conversar, bater papo, ouvir músicas, ver vídeos e fazer amizades. Tem bot e figurinhas próprias.'],
        ['Achadinhos para Pets - Ofertas e Cupons', 'Promoções e Cupons', 'https://chat.whatsapp.com/D2yZPgMHJ991gzXBUbQpnm', 'https://img.gruposbrasil.com.br/groups/3coa10a.webp', 'Promoções, dicas de produtos para cães e gatos, achadinhos baratos e de qualidade e sugestões úteis pro dia a dia dos pets.'],
        ['VAGAS HOME OFFICE', 'Vagas de Emprego', 'https://chat.whatsapp.com/FNE5ZbHpHkLAujGSLWD9i8', 'https://img.gruposbrasil.com.br/groups/ib8k8w.webp', 'Ajuda candidatos a encontrar vagas home office reais; vagas postadas de segunda a sexta em horário comercial, com link e fonte.'],
        ['Futebol notícias', 'Futebol', 'https://chat.whatsapp.com/LjvbMhqImwmGjIN2qubWY8', 'https://img.gruposbrasil.com.br/groups/yj66ss.webp', 'Debates sobre campeonatos nacionais e internacionais, notícias, análises, mercado da bola, memes e zoeira saudável.'],
        ['Brawl Stars BR', 'Jogos', 'https://chat.whatsapp.com/DApIwUM8vhcAv4Rpcc3pBM', 'https://img.gruposbrasil.com.br/groups/mhnek2.webp', 'Jogadores iniciantes e veteranos trocando dicas, estratégias, curiosidades e novidades de atualizações e eventos do Brawl Stars.'],
        ['FREELAS DEV', 'Tecnologia', 'https://chat.whatsapp.com/EJ3fKoCYR6HJCmkfNwLsx2', 'https://img.gruposbrasil.com.br/groups/ou5qpj.webp', 'Conecta desenvolvedores a oportunidades reais de freelas, networking, vagas, projetos, parcerias e dúvidas técnicas.'],
        ['LONG LIVE ROCKNROLL', 'Música', 'https://chat.whatsapp.com/IRURiWuBgi5KPSopfccgen', 'https://img.gruposbrasil.com.br/groups/jq387x.webp', "Espaço 100% rock'n'roll e metal: divulgar banda e som autoral, compartilhar shows e festivais e marcar rolês."],
        ['STRANGERS', 'Filmes e Séries', 'https://chat.whatsapp.com/KWfx32Ml0Mj9iLfVB7b1H0', 'https://img.gruposbrasil.com.br/groups/08rpc4.webp', 'Fãs de Stranger Things: teorias, curiosidades, memes e personagens.'],
        ['Compras e Vendas Baixada Santista', 'Vendas', 'https://chat.whatsapp.com/CH7u4fBc5Y60ujsR4bszEK', 'https://img.gruposbrasil.com.br/groups/bicbn0.webp', 'Compra e venda na Baixada Santista; postar produtos e serviços com preço, localização e contato.'],
        ['Ninja do Preço | Promoções', 'Promoções e Cupons', 'https://chat.whatsapp.com/GcgZuTxQaClH7z9G2yHSw5', 'https://images.grupos-zap.com/u06ab6b2232f99c5d54c2a9e763881ee0-4974762212-03b45b016023bf61.webp', 'Ofertas e cupons da Amazon, Mercado Livre, Shopee, Magalu, KaBuM!, Nike e outras lojas.'],
        ['POKÉMON GO | sociedade shiny', 'Jogos', 'https://chat.whatsapp.com/F6iK3sjdVEd3Sd6e7R0Zum', 'https://images.grupos-zap.com/u1b924f5b0149f266e703541dbf178aed-6895635309-2dfae713a2da26bc.webp', 'Comunidade pra fazer amizades, encontrar parceiros de reides e compartilhar aventuras no Pokémon GO.'],
        ['FUTEBOL NA VEIA', 'Futebol', 'https://chat.whatsapp.com/DlieBwHTN9w9gSvAw9PbH4', 'https://images.grupos-zap.com/ua5b43322332cfa43f0038ee5c0467e90-536967-1fa7118dd07d43ef.webp', 'Grupo pra falar sobre futebol.'],
    ];
}

// Cadastra os garimpados que ainda nao existem (idempotente: confere pelo
// link de convite; nunca duplica, nunca ressuscita quem ja venceu/apagou —
// quem ja esta cadastrado e apenas marcado como garimpado, sem renovar o
// gratis). Os grupos ficam na conta-sistema do AcheLinks Grupos WhatsApp. Retorna quantos
// foram inseridos nesta chamada.
function seed_garimpados(bool $probeLinks = true): int {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            continue;
        }
        $linkStatus = 'unknown'; $checkedAt = null;
        if ($probeLinks) {
            $probe = probe_invite($url);
            $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : ($probe['verdict'] === 'broken' ? 'broken' : 'unknown');
            $checkedAt = $now;
            if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: idem levas 2/3/4
        }
        $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 0, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
            ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $checkedAt, $freeUntil, $now]);
        // Pedido nº 10: garimpado tambem consome o dia gratis do grupo no registro (carencia de 7 dias).
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return $inserted;
}

// ---------- Pedido nº 36: segunda leva de grupos garimpados ----------
// Mais 50 grupos reais garimpados em 2026-12-22 (secao 'Segunda leva' do
// arquivo de garimpo): GruposBrasil 18, BuscaGrupos 10, GruposdeWhats 10,
// GruposZap 9, AllGrupos 3. Entram igual a primeira leva (pedido nº 6):
// source='garimpado' (so interno, sem tag publica - pedido nº 21), aprovados
// e gratis por 24h (free_expires_at, pedido nº 5). Antes de inserir, cada
// convite e REVALIDADO na pagina oficial do WhatsApp: quem estiver quebrado
// (revogado/expirado/lotado) fica de fora. Duplicado de link ja existente no
// banco nunca entra de novo. Categorias mapeadas pras categorias do site.
function garimpados2_data(): array {
    return [
        ['#1 Clube dos Achadinhos', 'Achadinhos', 'https://chat.whatsapp.com/GvkfMYeoASm3VQ2MkAbBPv', 'https://images.grupos-zap.com/uaff9ca78c3e83dad841a010b0c845fcd-4542984021-5635f99765043912.webp', 'Ofertas da Shopee, Shein, Aliexpress e muito mais; promoções todos os dias.'],
        ['ROBLOX', 'Jogos', 'https://chat.whatsapp.com/CJmwEfaHK2e1hRAxovKoNf', 'https://images.grupos-zap.com/u3c1a45d497c90e166f2cc61ae8909a89-3053013253-e602095735e1cf63.webp', 'Grupo para conectar jogadores de Roblox e conhecer pessoas que jogam.'],
        ['BATALHA DEBATES', 'Divulgação', 'https://chat.whatsapp.com/JJ5G6JvL4jyGPuidNosBFp', 'https://images.grupos-zap.com/u59c0b1e74e775a55cf6456fc885927fe-2522486768-c20b0bd95b27d5a6.webp', 'Batalha de debates: discussões competitivas e argumentação.'],
        ['Impressão 3D - Dibradores de Camadas', 'Tecnologia', 'https://chat.whatsapp.com/CCBgu0iWZN7IvHYjDCls3E', 'https://images.grupos-zap.com/u941bcee22f9194533b204479ba93c410-9788444870-4efe1e588db9d46d.webp', 'Grupo para compartilhar conhecimentos e discussões sobre impressão 3D.'],
        ['Feira Digital MG', 'Vendas', 'https://chat.whatsapp.com/H5q43i69hdz2JEe4uri4e5', 'https://images.grupos-zap.com/udf5e330681377f5f65a02f62e19e7d31-0869415925-db120b4a15e3b055.webp', 'Grupo voltado a vendas, compras e trocas.'],
        ['AMIGOS & AMIGAS', 'Amizade', 'https://chat.whatsapp.com/Kne49l7hVrHDmBXpbeHl73', 'https://images.grupos-zap.com/u3abc59232221cb69dafde1e4da76da5f-8374665947-aaaef7d943d26204.webp', 'Grupo de amizade; regras proíbem conteúdo adulto e menores.'],
        ['Roxy Chat', 'Figurinhas', 'https://chat.whatsapp.com/KglwguV5aSuBwvs2MecH6J', 'https://images.grupos-zap.com/uf570fdb104a35f35aa658dab95fe4f46-6346867835-34ec5587e9f99133.webp', 'Mundo de figurinhas: compartilhar figurinhas, memes e pacotes engraçados.'],
        ['NA SINTONIA DAS FIGURINHAS', 'Figurinhas', 'https://chat.whatsapp.com/Cwx5lQzgNdN6EQgjWGMHVa', 'https://images.grupos-zap.com/uc81a9389856f818a9efe2c0205a308c5-6168633693-1583197233e242c6.webp', 'Figurinhas, música e bate-papo.'],
        ['Clube das Crocheteiras | Bolsas, Receitas & Gráficos', 'Educação e Cursos', 'https://chat.whatsapp.com/DEc1sIJjMce4KAOJlVE8oM', 'https://images.grupos-zap.com/ue5c31745727d359a9ac9ad5d54e97d3c-4615626964-afc5df0413a8f76f.webp', 'Espaço para crocheteiras compartilharem receitas, gráficos e inspirações para bolsas.'],
        ['Garimpo Nacional', 'Achadinhos', 'https://chat.whatsapp.com/BjJXvRGwAxhC7zLegLkiUH', 'https://buscagrupos.com.br/assets/img/grupos/grupo_10002607_1797898504.webp', 'As melhores ofertas, achadinhos, promoções e cupons da Shopee, Shein, Mercado Livre e Aliexpress.'],
        ['ACHADINHOS SHOPEE', 'Achadinhos', 'https://chat.whatsapp.com/DTh7FXat9hA6Jdx5J6Vh6V', 'https://buscagrupos.com.br/assets/img/grupos/grupo_10002558_1797291021.webp', 'Achadinhos da Shopee com promoções e cupons de desconto todos os dias.'],
        ['ACHADINHOS DA TEMU', 'Achadinhos', 'https://chat.whatsapp.com/DlMsvvznFnCB7YxFsHdUUD', 'https://buscagrupos.com.br/assets/img/grupos/grupo_9946911_1790942427.webp', 'Ofertas da Temu todos os dias: cupons, promoções e achadinhos.'],
        ['Ponto das Figurinhas', 'Figurinhas', 'https://chat.whatsapp.com/EaXWyHdBRl65h5snF2x8j8', 'https://buscagrupos.com.br/assets/img/grupos/grupo_9963321_1787974880.webp', 'Grupo de figurinhas para WhatsApp, novas figurinhas diariamente.'],
        ['Promoções Infantil e Mamães', 'Promoções e Cupons', 'https://chat.whatsapp.com/JuxotUmgdokB241HEOW7MM', 'https://buscagrupos.com.br/assets/img/grupos/grupo_9960892_1793146518.webp', 'Desapego infantil e para mamães: roupas, brinquedos e artigos infantis.'],
        ['Aluguéis São Paulo e Região', 'Cidades', 'https://chat.whatsapp.com/C1MP5tepo6pKlMNcXbNsgU', 'https://buscagrupos.com.br/assets/img/grupos/grupo_10002606_1797880815.webp', 'Comunidade de aluguéis em São Paulo e região metropolitana, com anúncio organizado, foto e bairro.'],
        ['BR Grupo de Desconto Promocional VIP', 'Promoções e Cupons', 'https://chat.whatsapp.com/J4cGhQEiVhr7X7lCP3AUKz', 'https://buscagrupos.com.br/assets/img/grupos/grupo_10002610_1797924605.webp', 'Grupo de ofertas e achadinhos para casa: produtos, utensílios de cozinha e organizadores.'],
        ['CURSO DE BARBEIROS GRATUITO', 'Educação e Cursos', 'https://chat.whatsapp.com/Hfp5FD2oLvo6Do9p9zZ40K', 'https://buscagrupos.com.br/assets/img/grupos/grupo_10002604_1797861315.webp', 'Dicas de barbearia; curso gratuito de barbeiros.'],
        ['REPASSES RJ VIP1', 'Vendas', 'https://chat.whatsapp.com/HKMOxzWlNz63na35e1JDS1', 'https://buscagrupos.com.br/assets/img/grupos/grupo_9948965_1791818440.webp', 'Grupo de veículos de repasse no Rio de Janeiro.'],
        ['Compras e Vendas SSA', 'Vendas', 'https://chat.whatsapp.com/DRTrFcJhV9c0yD8UISbi83', 'https://buscagrupos.com.br/assets/img/grupos/grupo_9948744_1793716223.webp', 'Grupo de compras e vendas em Salvador, Bahia.'],
        ['Achadinhos da Vitória', 'Achadinhos', 'https://chat.whatsapp.com/HI9uwMuCbLIJDU2kMNZre3', 'https://allgrupos.com.br/uploads/crop_cc2c478fdfba48ed76a00fc6f1283053.jpg', 'Ofertas e promoções com os melhores preços da internet.'],
        ['CLUBE DAS FERRAMENTAS & AUTO', 'Vendas', 'https://chat.whatsapp.com/ByLDdhIPEDp7keggF2WoKs', 'https://allgrupos.com.br/uploads/crop_1e522fed32abd7720358c97a504e92f3.jpg', 'Grupo de compras e vendas de produtos e serviços de mecânica e automotivo.'],
        ['Grupo VIP de Ofertas BuskShop', 'Promoções e Cupons', 'https://chat.whatsapp.com/J40qiYluzsABERCXaMlMte', 'https://allgrupos.com.br/uploads/crop_32374a40cef714533a16217af798e994.jpg', 'Grupo criado para compartilhar ofertas e promoções de todo o Brasil.'],
        ['Pagode & Samba • RJ', 'Música', 'https://chat.whatsapp.com/KWgthQybcSYCryUTYuiB4Z', 'https://img.gruposbrasil.com.br/groups/aa7f7q.webp', 'O melhor grupo de pagode e samba do Rio de Janeiro; principais eventos da cena.'],
        ['GymElite Domain', 'Academia e Fitness', 'https://chat.whatsapp.com/DY5nvofpw4WAlZFdM2H5iM', 'https://img.gruposbrasil.com.br/groups/73xkjc.webp', 'Espaço para amantes do fitness.'],
        ['Amizades & Zueiras', 'Amizade', 'https://chat.whatsapp.com/CfUEnreJqIYJPYgLIxrwgb', 'https://img.gruposbrasil.com.br/groups/8wvsnv.webp', 'Grupo de amizade e zoeira; regras proíbem menores de 18 e conteúdo adulto.'],
        ['Festas Eletrônicas RJ', 'Música', 'https://chat.whatsapp.com/FWMsWxiwBTg65qVZ4GTfEO', 'https://img.gruposbrasil.com.br/groups/3coah5.webp', 'Grupo de quem vive a cena eletrônica no Rio: divulgação diária de festas, eventos e rolês.'],
        ['Grupo de freelancer e CLT', 'Vagas de Emprego', 'https://chat.whatsapp.com/JSfFwxc82pRG46Z65SaMD1', 'https://img.gruposbrasil.com.br/groups/79mt09.webp', 'Vagas de emprego todos os dias, para freelancers e CLT.'],
        ['LGBTQIA+', 'Namoro', 'https://chat.whatsapp.com/Hi911UO0A2q8GA0iQdZbIU', 'https://img.gruposbrasil.com.br/groups/w6sykd.webp', 'Espaço seguro e diverso para a comunidade LGBTQIA+; proibido conteúdo adulto.'],
        ['Achadinhos Da Shopee', 'Achadinhos', 'https://chat.whatsapp.com/JBe93ANIB0I7ADWyuNwB1Q', 'https://img.gruposbrasil.com.br/groups/7qfy2q.webp', 'Ofertas imperdíveis e promoções da Shopee.'],
        ['EA SPORTS FC MOBILE 26', 'Jogos', 'https://chat.whatsapp.com/HiU7rwCD95E1zfcZPG8c3v', 'https://img.gruposbrasil.com.br/groups/yjo4nu.webp', 'Jogos, ligas, torneios, desafios, debates, resumos e análises de EA Sports FC Mobile 26.'],
        ['Corinthians Mil Grau', 'Futebol', 'https://chat.whatsapp.com/CQ9KUUWYSqkCTNl2CCEwTU', 'https://img.gruposbrasil.com.br/groups/pdggp6.webp', 'Grupo da Fiel: zoeira, notícias e debates sobre o Corinthians.'],
        ['TIME DO AMOR', 'Futebol', 'https://chat.whatsapp.com/KmE79aPcsg5Ft6Oiacjbrj', 'https://img.gruposbrasil.com.br/groups/id6od1.webp', 'Grupo de palmeirenses: força do Palmeiras, jogos e resenha.'],
        ['FutNext BR', 'Futebol', 'https://chat.whatsapp.com/BBQ568e3NNTLGEcO8vkbTR', 'https://img.gruposbrasil.com.br/groups/dsa3dv.webp', 'Diversão e opinião sobre futebol, com alegria e sem briga.'],
        ['X1 EFOOTBALL MOBILE', 'Jogos', 'https://chat.whatsapp.com/Elay5gOSRt58qpQSeBqQCa', 'https://img.gruposbrasil.com.br/groups/27t9vd.webp', 'Arena focada 100% em X1 de eFootball Mobile.'],
        ['BloxUP BR', 'Jogos', 'https://chat.whatsapp.com/DQEk4kA3mDA21kkL2Mro0j', 'https://img.gruposbrasil.com.br/groups/rdtgst.webp', 'Comunidade de Roblox/Blox Fruits: do noob à lenda no celular.'],
        ['SHADOW CRAFT', 'Jogos', 'https://chat.whatsapp.com/ESVi5EHtU8GKlnRzAVK9oz', 'https://img.gruposbrasil.com.br/groups/4suyq2.webp', 'Servidor de Minecraft semi-anarquia, com PvP.'],
        ['PORTAL TELECOM - VENDAS ISP - BR', 'Tecnologia', 'https://chat.whatsapp.com/GCYtfFwivkoH2dElhwiosM', 'https://img.gruposbrasil.com.br/groups/ppylh9.webp', 'Grupo colaborativo para provedores de internet do Brasil: networking, soluções técnicas e gestão de ISPs.'],
        ['AMD RYZEN', 'Tecnologia', 'https://chat.whatsapp.com/I4g2KjH5unMGyAqHKXJgco', 'https://img.gruposbrasil.com.br/groups/4bu2s9.webp', 'Comunidade de hardware e games AMD Ryzen.'],
        ['Só Eletrofunk', 'Música', 'https://chat.whatsapp.com/DPsLZbXtCwm68dTl996Zsc', 'https://img.gruposbrasil.com.br/groups/u7y6rm.webp', 'Músicas Eletrofunk em faixas e links de CDs personalizados.'],
        ['Rock Nation', 'Música', 'https://chat.whatsapp.com/BBGuNy9RC2m1ruoYG1tdP2', 'https://img.gruposbrasil.com.br/groups/d1rm58.webp', 'Grupo para amantes de músicas Pop/rock: ideias, vídeos e músicas sobre rock.'],
        ['Links de notícias', 'Divulgação', 'https://chat.whatsapp.com/Ia67AxbcKjXH9Q87SPEwUU', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/Ia67AxbcKjXH9Q87SPEwUU.jpg', 'Grupo público para convivência e troca de informações; regras proíbem apostas e jogos de sorte.'],
        ['Sintonia Espiritual', 'Divulgação', 'https://chat.whatsapp.com/CKEdrcRpZEb4xU1JueaQbt', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/CKEdrcRpZEb4xU1JueaQbt.jpg', 'Cartomancia e tarot como prática cultural e de entretenimento; conversas sobre autocuidado e bem-estar.'],
        ['Mercado pra você', 'Promoções e Cupons', 'https://chat.whatsapp.com/Fj5jK1h3WvdHkMMVeXloEx', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/Fj5jK1h3WvdHkMMVeXloEx.jpg', 'Grupo de ofertas e promoções de e-commerce (Mercado Livre, Shopee, Shein e outros).'],
        ['AMIZADE CÓSMICA', 'Amizade', 'https://chat.whatsapp.com/Cmfck74hpulJq83zd8Y0zU', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/Cmfck74hpulJq83zd8Y0zU.jpg', 'Grupo de amizade e conexões.'],
        ['Comunidade Névoa Sangrenta', 'Jogos', 'https://chat.whatsapp.com/KlejLLxhTStARTckUWVSrQ', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/KlejLLxhTStARTckUWVSrQ.jpg', 'Comunidade de Dead by Daylight: jogadores se encontram para partidas.'],
        ['O fim dos tempos', 'Educação e Cursos', 'https://chat.whatsapp.com/H2aT757Xltd2iTJ2BeJa9R', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/H2aT757Xltd2iTJ2BeJa9R.jpg', 'Análise acadêmica e cultural de narrativas escatológicas, sem previsões.'],
        ['DIÁRIO PANTHERS FF', 'Jogos', 'https://chat.whatsapp.com/Lr6mCpb3UgfHuhCriBh3xk', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/Lr6mCpb3UgfHuhCriBh3xk.jpg', 'Comunidade de Free Fire (Panthers).'],
        ['Geral Eletro PromoBR - #07', 'Promoções e Cupons', 'https://chat.whatsapp.com/Hh8P27wpXeF5q25sO6WiIw', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/Hh8P27wpXeF5q25sO6WiIw.jpg', 'Informações sobre produtos tecnológicos e ofertas de fontes verificadas (Amazon, Mercado Livre, Shopee, Shein).'],
        ['Branco Branco Vagas Operacionais BRASIL', 'Vagas de Emprego', 'https://chat.whatsapp.com/GPsp3y7sb6fH8mSKe4H6Ct', 'https://fagbmezuyjmvuhzelomu.supabase.co/storage/v1/object/public/group-images/GPsp3y7sb6fH8mSKe4H6Ct.jpg', 'Informações sobre vagas operacionais (auxiliar de limpeza, agente de higienização, técnico de campo); grupo apenas informativo.'],
        ['Multiverso Geek', 'Filmes e Séries', 'https://chat.whatsapp.com/KujxYz3YM9uBq73z6XLwsq', 'https://pps.whatsapp.net/v/t61.24694-24/425272976_790655293096539_6278232110571237694_n.jpg?ccb=11-4&oh=01_Q5Aa3gF9yUYZK1jvEXjvtQRvs_DzcFP4TvdMPOhOatDwAn9TbQ&oe=697A6FAD&_nc_sid=5e03e0&_nc_cat=100', 'Comentários sobre lançamentos de séries, filmes e jogos; quadrinhos, sagas e universos de ficção.'],
    ];
}

// Igual ao seed_garimpados, mas com a trava extra do pedido nº 36: convite
// que falhar na revalidacao NAO e inserido. Retorna [inseridos, pulados].
function seed_garimpados2(): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0; $skipped = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados2_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            $skipped++;
            continue;
        }
        $probe = probe_invite($url);
        if ($probe['verdict'] === 'broken') { $skipped++; continue; } // revalidacao falhou: fica de fora
        if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: dado garimpado sem foto usa a foto real da sonda
        $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : 'unknown';
        $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 0, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
            ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $now, $freeUntil, $now]);
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return [$inserted, $skipped];
}

// ---------- Pedido nº 59: terceira leva de garimpados — Adulto +18 ----------
// 17 grupos adultos garimpados em 2026-12-22 (Grupoteca 10, GruposZap 1,
// GruposdoWPP 1, GruposBrasil 2, HotClube 3), com nome CONFIRMADO na pagina
// de convite do WhatsApp e convite ativo conferido no navegador (secao
// 'Terceira leva — Adulto +18: LINKS RESOLVIDOS E VERIFICADOS' do arquivo
// de garimpo). Entram na categoria 'Adulto 18+' com is_adult=1, marcados
// source='garimpado' (so interno, pedido nº 21) e FIXOS (garimpado_fixed_
// until, pedido nº 37), igual as levas 1 e 2. Valem todas as regras do
// pedido nº 49: so aparecem dentro da area Adulto, atras da confirmacao de
// maioridade, fora da home/destaques/busca geral/sitemap, e, desde o pedido nº 99,
// a foto E exibida dentro da area Adulto (public_photo devolve a foto real). Descricoes nao explicitas, sem nenhuma
// referencia a menor de idade. Na insercao, cada convite e REVALIDADO com
// probe_invite: revogado/quebrado fica de fora; duplicado nunca entra.
function garimpados3_data(): array {
    return [
        ['CONTEÚDO EXCLUSIVO🔞🍒', 'Adulto 18+', 'https://chat.whatsapp.com/JpXQohaCAYT05UJFYIaDiE', 'https://www.grupoteca.com.br/api/arquivos/groups/1797437538364-f66c1eb3a6b7.jpg', 'Espaço privado só para maiores de 18 anos, com conteúdos adultos exclusivos e discrição total.'],
        ['Sinal Verde 🟢', 'Adulto 18+', 'https://chat.whatsapp.com/JmIhOQkv4daJmACEOC3CGp', 'https://www.grupoteca.com.br/api/arquivos/groups/1797131939080-17e63e6cd13c.jpg', 'Grupo +18 de papo sem enrolação, humor safado e gente de mente aberta. Só para maiores de 18 anos.'],
        ['Solteiros em Resenha 💋', 'Adulto 18+', 'https://chat.whatsapp.com/EdvCdvJa2sNA2hcgPlgRhM', 'https://www.grupoteca.com.br/api/arquivos/groups/1797131799489-ee056ebe0ab1.jpg', 'Adultos compartilham desejos, curiosidades e histórias com respeito e sem exposição. Só para maiores de 18 anos.'],
        ['Putaria +18 🔞 (Chat aberto)', 'Adulto 18+', 'https://chat.whatsapp.com/LD7C03rsXh2KrD3BSBkjk1', 'https://www.grupoteca.com.br/api/arquivos/groups/1793941850331-d4d364cb5d12.jpg', 'Comunidade gratuita exclusiva para maiores de 18 anos, com fotos e vídeos adultos; respeito, privacidade e consentimento.'],
        ['Tentação no Bolso', 'Adulto 18+', 'https://chat.whatsapp.com/KX6j56cyaqjKG0DQxGIXuL', '', 'Grupo +18 de papo animado e provocação pra espantar o tédio. Só para maiores de 18 anos.'],
        ['Sexta-Feira Todo Dia', 'Adulto 18+', 'https://chat.whatsapp.com/GjhxgY2q3seAX9yOd87LFq', '', 'Clima de sábado à noite todo dia: resenha, piada com malícia e flerte, sem compromisso. Só para adultos.'],
        ['Fim de Ano Sem Companhia? 🎆', 'Adulto 18+', 'https://chat.whatsapp.com/KQIDANnK6j76RsKjGFP6F7', '', 'Papo animado, enquetes ousadas, provocação e figurinhas que só adulto entende. Só para maiores de 18 anos.'],
        ['Madrugada Sem Sono 🌙', 'Adulto 18+', 'https://chat.whatsapp.com/IsvGRobIf1D34esZ9EFnWo', '', 'Companhia de madrugada para maiores de 18 anos: conversa, risada e provocação sem julgamento.'],
        ['Entrou, Já Tem Papo 💬', 'Adulto 18+', 'https://chat.whatsapp.com/KYoYAaf1TdA8WfLHJJNCSr', '', 'Histórias de ex, crush e rolos mal resolvidos em tom de resenha, com humor e malícia. Só para adultos.'],
        ['Porno selfie dos Peitos', 'Adulto 18+', 'https://chat.whatsapp.com/BkAdmsj0L5EL7gNyMh7Zbc', '', 'Grupo adulto de relacionamento e encontros para maiores de 18 anos, com respeito e consentimento.'],
        ['👑 ELITE +18', 'Adulto 18+', 'https://chat.whatsapp.com/CkNb58KUNKe7gokDyUZsEO', 'https://images.grupos-zap.com/udfc22d6a54857c9472d8d8d491288ec0-4829337211-06276a81cc7f39df.webp', 'Grupo de conteúdos e conversas +18 só para adultos; fotos em visualização única, figurinhas e áudios.'],
        ['Solteiros anônimos', 'Adulto 18+', 'https://chat.whatsapp.com/CWeGLrPbLSRGkkt2XaYjrO', 'https://gruposdowpp.com.br/foto/solteiros-anonimos-mxrzvea5.jpg', 'Adultos solteiros conversam, flertam e compartilham conteúdo adulto de forma anônima e consensual; entrada com aprovação do admin.'],
        ['MULHERES 24 HORAS🔥🤤🔞', 'Adulto 18+', 'https://chat.whatsapp.com/CjXcG1gDJBW1Z7fDLTFGiq', 'https://img.gruposbrasil.com.br/groups/prh207.webp', 'Comunidade ativa de conteúdo adulto, só para maiores de 18 anos.'],
        ['😈🌚CLUBE🍑DOS🍑DESEJO🌝😈', 'Adulto 18+', 'https://chat.whatsapp.com/Lfd8fy6DKEz4CZ0ph4sMfh', 'https://img.gruposbrasil.com.br/groups/3coa15.jpg', 'Grupo adulto de troca de mídias e conteúdo +18; proibidos links e conteúdo agressivo. Só para maiores de 18 anos.'],
        ['Rainbow putaria', 'Adulto 18+', 'https://chat.whatsapp.com/EblYTOU2xyZ8xO6d65C0hL', '', 'Grupo adulto LGBT+ no WhatsApp: figurinhas e vídeos +18, só para maiores de 18 anos.'],
        ['Bate Papo e Encontro Gay ²⁰²³', 'Adulto 18+', 'https://chat.whatsapp.com/I00zpzB0H5V3pQdyKFme7S', '', 'Grupo adulto gay de bate-papo e encontros, somente para maiores de 18 anos.'],
        ['MUSAS EXUBERANTES 😈', 'Adulto 18+', 'https://chat.whatsapp.com/CnVUR7foSDK7FLK6zlhrFT', '', 'Grupo +18 de conteúdo adulto diário; ao entrar, apresente-se. Só para maiores de 18 anos.'],
    ];
}

// Igual ao seed_garimpados2, mas gravando is_adult=1 (a area Adulto filtra
// por is_adult, nao pela categoria). Retorna [inseridos, pulados].
function seed_garimpados3(): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0; $skipped = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados3_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            $skipped++;
            continue;
        }
        $probe = probe_invite($url);
        if ($probe['verdict'] === 'broken') { $skipped++; continue; } // revalidacao falhou: fica de fora
        if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: dado garimpado sem foto usa a foto real da sonda
        $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : 'unknown';
        try {
            $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, adult_orientation, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 1, ?, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
                ->execute([$uid, $name, $cat, $desc, $url, $photo, adult_orientation_210((string)$name, (string)$desc), $linkStatus, $now, $freeUntil, $now]);
        } catch (Throwable $e210s) {
            $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 1, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
                ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $now, $freeUntil, $now]);
        }
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return [$inserted, $skipped];
}

// ---------- Pedido nº 156: quarta leva de grupos garimpados ----------
// Mais 61 grupos reais garimpados em 2026-12-24 em diretorios publicos
// (GruposBrasil, GruposdoWPP, OnGrupos e paginas oficiais dos grupos),
// mirando ~50 entradas novas e priorizando as categorias com poucos
// grupos e as categorias novas do pedido nº 135 (Esportes, Desenhos,
// Memes e Zoeira, Carros e Motos, Concursos, Receitas, Pets e Animais,
// Moda e Beleza, Noticias, Viagem e Turismo, Religiao, Frases e
// Mensagens, Negocios, Profissoes, Redes Sociais, Videos), alem de
// reforcar Vagas de Emprego, Amizade e Promocoes e Cupons. Entram igual
// as levas anteriores: source='garimpado' (so interno, pedido nº 21),
// aprovados e FIXOS sem prazo de 24h (pedido nº 37), marcados pra
// futura remocao quando o dono disser 'apagar garimpados'. Sem
// aposta/sinais, rifas, dinheiro facil ou qualquer insinuacao
// envolvendo menores; nenhum adulto nesta leva. Na insercao, cada
// convite e REVALIDADO com probe_invite: revogado/quebrado fica de
// fora; duplicado de link ja existente no banco nunca entra.
function garimpados4_data(): array {
    return [
        ['Vagas de Emprego Cursos Treinamentos', 'Vagas de Emprego', 'https://chat.whatsapp.com/GNkxedYaOs7CPNhyB9ft55', 'https://img.gruposbrasil.com.br/groups/tfu7kf.webp', 'Grupo com vagas de emprego diárias, cursos online gratuitos e treinamentos para desenvolvimento profissional.'],
        ['Helppers na Ativa', 'Vagas de Emprego', 'https://chat.whatsapp.com/E9XVBZKe31iKzQWEuY6q94', 'https://img.gruposbrasil.com.br/groups/uu3ksl.webp', 'Comunidade da Helppi com alertas de vagas, dicas de carreira e networking profissional.'],
        ['Empregos Rio de Janeiro', 'Vagas de Emprego', 'https://chat.whatsapp.com/ISO7KrTB4rZCD3T0DM9YM9', '', 'Grupo do portal A Gazeta Empregos para receber vagas do Rio de Janeiro em tempo real, sem cobrança de taxas.'],
        ['Vagas Diárias - Vaga de Emprego Hoje', 'Vagas de Emprego', 'https://chat.whatsapp.com/I7ncH3zjmPtAOyITz8hnWA', '', 'Grupo do site Vaga de Emprego Hoje para receber vagas diárias do Rio de Janeiro, com acesso gratuito e sem taxas.'],
        ['PAT Pindamonhangaba - Vagas de Emprego', 'Vagas de Emprego', 'https://chat.whatsapp.com/LWsS13aRm0GHE5j6wKVPke', '', 'Grupo oficial do PAT de Pindamonhangaba onde as vagas de emprego da cidade são disponibilizadas diariamente.'],
        ['PAT Iracemápolis - Vagas de Emprego', 'Vagas de Emprego', 'https://chat.whatsapp.com/DGk3e6TICKx4Z3OAQpnQ9l', '', 'Grupo oficial do PAT de Iracemápolis para atualizar os interessados sobre as vagas de emprego disponíveis.'],
        ['Zona 85 - Fortaleza', 'Amizade', 'https://chat.whatsapp.com/ICdxHWBY7IaJ5JjXOpZg0N', 'https://gruposdowpp.com.br/foto/zona-85-fortaleza-mxykwxpz.jpg', 'Grupo de Fortaleza (DDD 085) para amizade, resenha e bate-papo, com proibição de conteúdo adulto, golpes e apostas.'],
        ['Somente DDD 11', 'Amizade', 'https://chat.whatsapp.com/Kfv1UOdSY4q5TXphBdJlUS', 'https://gruposdowpp.com.br/foto/somente-ddd-11-mx6mb2jx.jpg', 'Grupo de bate-papo de São Paulo (DDD 11) para fazer novas amizades, com proibição de nudez e conteúdo impróprio.'],
        ['Grupo Oficial da Comunidade AD Shalom', 'Amizade', 'https://chat.whatsapp.com/EcThDbu6IZqFc5uAJWYfZN', '', 'Grupo oficial da Comunidade AD Shalom para acolhimento, comunhão e fazer novas amizades na fé cristã.'],
        ['Mulheres Pod', 'Amizade', 'https://chat.whatsapp.com/BOMiqECDQ3t0kCvvdcgdHe', '', 'Grupo do podcast Mulheres Pod para ouvintes receberem novidades e conversarem com a comunidade.'],
        ['Achadinhos do Vamos Trilhando', 'Promoções e Cupons', 'https://chat.whatsapp.com/FBmLIcYwIgm2rX9YTw8brl', '', 'Grupo gratuito de achadinhos de viagem e trilha com ofertas e cupons de lojas como Mercado Livre, Shopee e Decathlon.'],
        ['Cupom Expresso', 'Promoções e Cupons', 'https://chat.whatsapp.com/C10k7zADR1zDI8wzZ7JkNx', '', 'Grupo gratuito com cupons, descontos e promoções da Amazon e da Shopee.'],
        ['Grupo de Promoções Shopee', 'Promoções e Cupons', 'https://chat.whatsapp.com/LuxF1dHZ1yb9JTnirO0BDa', '', 'Grupo de promoções da Shopee com descontos, cupons e promoções relâmpago verificados pelos administradores.'],
        ['Samurai Ofertas - Promoções Mercado Livre', 'Promoções e Cupons', 'https://chat.whatsapp.com/FKf4WkjrCRm2ylxhrHh2cd', '', 'Grupo gratuito que envia links filtrados de promoções relâmpago e cupons do Mercado Livre.'],
        ['Achadinhos do Mercado Livre', 'Promoções e Cupons', 'https://chat.whatsapp.com/B7BR52NTvEWDI8l45oMHUb', '', 'Grupo que garimpa diariamente promoções e cupons de desconto do Mercado Livre.'],
        ['Até o último km', 'Esportes', 'https://chat.whatsapp.com/GeulesnZVKdAEEiaxgbAEn', '', 'Grupo de corrida de rua para reunir a galera, combinar corridas e trocar resenhas sobre o esporte.'],
        ['Vôlei Elite | Oficial', 'Esportes', 'https://chat.whatsapp.com/L3EH6HJeWF65PZUCN6XhmG', '', 'Comunidade de voleibol com dicas, conteúdos e conexões para quem joga e acompanha vôlei.'],
        ['Cafofo dos Memeiros', 'Memes e Zoeira', 'https://chat.whatsapp.com/LRXFN858hNI0Me6yUejHy5', '', 'Grupo de memes criado para zoeira e diversão entre amigos.'],
        ['SHITPOST LB', 'Memes e Zoeira', 'https://chat.whatsapp.com/ISWDziApWo5DLQGt9lrFOj', '', 'Grupo para trocar memes e fazer novas amizades, com conteúdo adulto e spam proibidos nas regras.'],
        ['SEGURO AUTOMÓVEL – Cotações – dúvidas', 'Carros e Motos', 'https://chat.whatsapp.com/K5xciUpMnHSFHvTPDAX5eW', '', 'Grupo voltado a cotações de seguro automóvel e esclarecimento de dúvidas sobre seguros automotivos.'],
        ['Grupo rádio motok no zap', 'Carros e Motos', 'https://chat.whatsapp.com/Fo5SK089RMVDIKIFWzHArj', '', 'Grupo no WhatsApp da Rádio Motok, voltado a motociclistas e ao universo das motos.'],
        ['Concurso: Perícia Criminal', 'Concursos', 'https://chat.whatsapp.com/Eh15rOECjfw7mW5x10uRQl', '', 'Grupo de estudos para concurso de perícia criminal com materiais, questões comentadas, dicas e troca entre concurseiros.'],
        ['Grupo de estudos para o concurso da PMSC', 'Concursos', 'https://chat.whatsapp.com/CaUk1Vo4I0e4kWT2SPX7YM', '', 'Grupo de estudos do portal Concursos SC para o concurso da Polícia Militar de Santa Catarina, com novidades, editais e preparação.'],
        ['Demanda Concursos', 'Concursos', 'https://chat.whatsapp.com/C5nxDyS1ov98MmkKeRA7N3', '', 'Grupo gratuito do Demanda Concursos com dicas, alertas de concursos e materiais de estudo para concurseiros.'],
        ['Divinas Receitas', 'Receitas', 'https://chat.whatsapp.com/FJOnGqPezNm9QjfCVaFWA8', '', 'Grupo da culinarista Divina Faria com receitas caseiras simples enviadas diariamente aos membros.'],
        ['Show de Bolos', 'Receitas', 'https://chat.whatsapp.com/IWju9hhelEDLVgUbyZFA9L', '', 'Grupo de aulas online de bolos e bolachas caseiras, com receitas e novidades dos cursos.'],
        ['Proteção Animais', 'Pets e Animais', 'https://chat.whatsapp.com/Jmfwo0KfXh6AAZWDLXTkVP', '', 'Grupo de proteção animal com ajuda em ração, medicamentos, apadrinhamento e lar solidário para cães e gatos.'],
        ['Curadoria de Moda Plus Size', 'Moda e Beleza', 'https://chat.whatsapp.com/L2VpGQiyVIQ5hN8LFkqa6Z', '', 'Curadoria de moda plus size com tendências, peças garimpadas, descontos e promoções para o público plus.'],
        ['Suzana Modas (grupo de atacado)', 'Moda e Beleza', 'https://chat.whatsapp.com/BXKtKf15ahxFylM6Q22Ao9', '', 'Grupo de atacado da Suzana Modas, de Caruaru/PE, com lançamentos de vestidos e moda feminina para revenda.'],
        ['Empresário da Beleza', 'Moda e Beleza', 'https://chat.whatsapp.com/Lg1b0puoMTm2QdhESTDHh5', '', 'Grupo do workshop Empresário da Beleza, com conteúdo de cortes, mechas, tratamentos e gestão para profissionais da beleza.'],
        ['Notícias Do Brasil', 'Notícias', 'https://chat.whatsapp.com/DENyB3nz4mLFhptjz8mZsv', 'https://img.gruposbrasil.com.br/groups/fagkd6.webp', 'Grupo com notícias atualizadas do Brasil, manchetes, resumos diários e debates sobre política e economia.'],
        ['MH Trend Scoop News | Global Breaking News', 'Notícias', 'https://chat.whatsapp.com/G0DyJuzpTpbEq5X6y8Hn4m', '', 'Grupo de notícias de última hora do Brasil e do mundo, com regra expressa contra spam, fake news e discurso de ódio.'],
        ['Grupo de avisos oficial do turismo de Cunha', 'Viagem e Turismo', 'https://chat.whatsapp.com/GfR5bsMKcfL9lWoikv8LXO', '', 'Grupo oficial de avisos do turismo de Cunha com novidades, eventos e oportunidades do destino.'],
        ['Grupo oficial do turismo de Presidente Epitácio', 'Viagem e Turismo', 'https://chat.whatsapp.com/Edc0lS3HQjo4pBcuagKgMz', '', 'Grupo oficial do turismo de Presidente Epitácio com novidades e materiais do destino.'],
        ['Grupo de WhatsApp sobre Gramado e Canela', 'Viagem e Turismo', 'https://chat.whatsapp.com/H5yaurolGPVDsRVLjMXBOF', '', 'Grupo do Falando de Viagem para trocar informações, dicas e fotos sobre Gramado e Canela, na Serra Gaúcha.'],
        ['Cosme Velho - Turismo Histórico e Cultural', 'Viagem e Turismo', 'https://chat.whatsapp.com/IeParRJxP3NGBjMGUcF7nx', '', 'Grupo ligado a passeio guiado de turismo histórico e cultural pelo Cosme Velho e Laranjeiras, no Rio de Janeiro.'],
        ['Igreja Amor e Cuidado - Pedir uma oração', 'Religião', 'https://chat.whatsapp.com/BB27sYwwdatDtDGMpfOGEZ', '', 'Grupo da Igreja Amor e Cuidado para pedidos de oração e mensagens baseadas na Bíblia.'],
        ['Jornada de oração - Igreja Adventista 706 Sul', 'Religião', 'https://chat.whatsapp.com/GSsj2SXG6tnKIG7AIS8X7U', '', 'Grupo de jornada de oração da Igreja Adventista do Sétimo Dia da 706 Sul, em Palmas, para estudo da Bíblia e pedidos de oração.'],
        ['Grupo gratuito de estudo bíblico', 'Religião', 'https://chat.whatsapp.com/BD4La1CIOHp7DdellmHgHp', '', 'Grupo gratuito de estudo bíblico, espaço para aprender a Palavra com outras pessoas.'],
        ['Mensagens de Sabedoria', 'Frases e Mensagens', 'https://chat.whatsapp.com/HsJjbyBZaiI9DFfxup6r5b', '', 'Comunidade Mensagens de Sabedoria com uma mensagem por dia sobre desenvolvimento pessoal, crescimento e aprendizado.'],
        ['OTAKUS PARA SEMPRE', 'Desenhos', 'https://chat.whatsapp.com/EJGW3aU7T6sDq0OaUNvMAm', '', 'Grupo de animes e desenhos para otakus conversarem sobre seus animes favoritos.'],
        ['Animes x Amizades', 'Desenhos', 'https://chat.whatsapp.com/G2s5FcK7E4K9BQrVHaG16H', '', 'Grupo de animes e amizades para discutir animes, interagir com outros fãs e fazer novas amizades, sem conteúdo +18 pelas regras.'],
        ['Bar Geek - Anime e Mangá', 'Desenhos', 'https://chat.whatsapp.com/CXSnU8dECpKBKPGHoGgdBX', '', 'Grupo de anime e mangá dedicado a leitores de manhwa, mangá e webtoon, com indicações, debates de capítulos e figurinhas.'],
        ['Plus Marketing', 'Negócios', 'https://chat.whatsapp.com/INDJpXeWlaVColAtnoGWUO', '', 'Grupo para conectar profissionais de marketing, trocar ideias, estratégias e experiências e formar parcerias.'],
        ['Mães empreendedoras', 'Negócios', 'https://chat.whatsapp.com/E7rh2dQpFJvDtfghAaFEBl', '', 'Rede de mães empreendedoras para divulgar o próprio trabalho, fazer networking e crescer juntas, com apostas proibidas nas regras.'],
        ['Networking Executivo #1', 'Negócios', 'https://chat.whatsapp.com/BsvE7IpmsbJ7UBsqrKGhjr', '', 'Grupo de networking para trabalhar junto, trocar conhecimentos e discutir marketing digital.'],
        ['Negócios', 'Negócios', 'https://chat.whatsapp.com/LsCDNVAHYMgJtWKOdo68UQ', '', 'Grupo para estudar negócios, ficar por dentro das novidades, ajudar outros membros e tirar dúvidas.'],
        ['Inglês para Profissionais de TI', 'Profissões', 'https://chat.whatsapp.com/LvlZd3HWirfAkLpWpYDvqJ', '', 'Grupo para profissionais de TI aprimorarem o inglês técnico com dicas, webinars, prática de conversação e networking.'],
        ['Survivor Designer', 'Profissões', 'https://chat.whatsapp.com/H9c0XDmk37u65fosVeWm3s', '', 'Grupo para expandir os conhecimentos de designers gráficos, com moderação e respeito entre os participantes.'],
        ['Vagas para TEC e Cuidador', 'Profissões', 'https://chat.whatsapp.com/EjjVJ3Tk3OwCEKh52s86iw', '', 'Grupo de vagas para técnicos e auxiliares de enfermagem, enfermeiros, cuidadores de idosos e outros profissionais da saúde.'],
        ['Qual profissão seguir?', 'Profissões', 'https://chat.whatsapp.com/HbI668QYi281tbBwjCJWdn', '', 'Grupo para conversar e tirar dúvidas sobre cada profissão e sobre qual faculdade escolher.'],
        ['Social mídia', 'Redes Sociais', 'https://chat.whatsapp.com/FAQ5638KeCB68j8CmMlJh6', '', 'Grupo para ajudar uns aos outros no engajamento das redes sociais e em ideias e criação de conteúdo para crescer as contas.'],
        ['ENGAJA INSTA', 'Redes Sociais', 'https://chat.whatsapp.com/IxCZczGMnJZ85z30wMe02i', '', 'Grupo de engajamento no Instagram que compartilha dicas, estratégias e feedbacks para aumentar a visibilidade e atrair seguidores genuínos.'],
        ['Divulgação de Redes Sociais', 'Redes Sociais', 'https://chat.whatsapp.com/ClnNhIyNe2WD6Z3Ssun74I', '', 'Grupo para divulgar contas de Instagram, TikTok, Twitter e YouTube e crescer nas redes sociais.'],
        ['Vídeos & figurinhas', 'Vídeos', 'https://chat.whatsapp.com/GXF8ukOyuH0JZnlM92bUL2', '', 'Grupo de vídeos e figurinhas engraçados, gifs, frases e clipes musicais, com brincadeiras saudáveis e ambiente familiar.'],
        ['ZAP ENGRAÇADOS', 'Vídeos', 'https://chat.whatsapp.com/BTIfp44YqWZHZzTqwLFgTv', '', 'Grupo de humor e amizades com figurinhas animadas, piadas e fotos engraçadas para descontração saudável.'],
        ['Divulgação no YouTube', 'Vídeos', 'https://chat.whatsapp.com/B4hiI9fQiWK5Xjh0ID6wTk', '', 'Grupo para criadores divulgarem seus canais do YouTube e compartilharem os vídeos mais recentes, com crescimento mútuo.'],
        ['Acervo dos Stickers', 'Figurinhas', 'https://chat.whatsapp.com/G3gAy4SXcR2DaNzoJAAAlE', '', 'Grupo focado em figurinhas, áudios engraçados, frases, imagens e memes.'],
        ['Figurinhas', 'Figurinhas', 'https://chat.whatsapp.com/KQdkAKDamTjIs60j7oxqnu', '', 'Grupo destinado à troca de figurinhas e vídeos, amizade e conversas sem qualquer tipo de agressão.'],
        ['X-TREINO BUNKER 777', 'Jogos', 'https://chat.whatsapp.com/D4GuLaJdAngJLoaOD8zvFz', '', 'Grupo de treinos (XTreino) de Free Fire com quedas organizadas e pontuação no estilo LBFF.'],
        ['M.P.L VII', 'Jogos', 'https://chat.whatsapp.com/BSDE13KSIcc1LRxwpkdHLw', '', 'Grupo de eFootball Mobile com campeonatos X1 e avisos da administração.'],
    ];
}

// Igual ao seed_garimpados2/3, com is_adult=0. Retorna [inseridos, pulados].
function seed_garimpados4(): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0; $skipped = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados4_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            $skipped++;
            continue;
        }
        $probe = probe_invite($url);
        if ($probe['verdict'] === 'broken') { $skipped++; continue; } // revalidacao falhou: fica de fora
        if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: dado garimpado sem foto usa a foto real da sonda
        $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : 'unknown';
        $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 0, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
            ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $now, $freeUntil, $now]);
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return [$inserted, $skipped];
}

// ---------- Pedido nº 250: quinta leva de grupos garimpados ----------
// Mais 67 grupos reais garimpados em 2026-12-25 no diretorio publico
// GruposdoWPP (paginas de grupo com link verificado), para FECHAR 200
// grupos no ar (eram 141 no ar na contagem do pedido: 124 no sitemap
// publico + 17 na area Adulto 18+). Priorizadas as categorias com
// menos grupos e as categorias novas do pedido nº 135 que estavam
// vazias ou quase (Politica, Shitpost, Frases e Mensagens, Links,
// Eventos, Fas, Imobiliaria, TV, Emagrecimento, Noticias, Cidades),
// alem de reforcar as demais. Entram igual as levas anteriores:
// source='garimpado' (so interno, pedido nº 21), aprovados e FIXOS
// sem prazo de 24h (pedido nº 37), marcados pra futura remocao
// quando o dono disser 'apagar garimpados'. Sem aposta/sinais,
// rifas, dinheiro facil, IPTV/pirataria, qualquer insinuacao
// envolvendo menores, vazado sem consentimento ou conteudo ilegal;
// nenhum adulto nesta leva. Foto de cada grupo e a foto real do
// anuncio no diretorio (foto/<slug> do GruposdoWPP); quando o dado
// vier sem foto, a sonda do convite preenche com a foto real do
// WhatsApp (pedido nº 160). Na insercao, cada convite e REVALIDADO
// com probe_invite: revogado/quebrado fica de fora; duplicado de
// link ja existente no banco nunca entra.
function garimpados5_data(): array {
    return [
        ['Treino e Superação', 'Emagrecimento', 'https://chat.whatsapp.com/DIGV8AC85VHDelItoQUPoU', 'https://gruposdowpp.com.br/foto/treino-e-superacao-mxddgaem.jpg', 'Grupo de emagrecimento e vida saudável: treino, alimentação e superação diária com apoio dos membros.'],
        ['Emagrecer rápido prático e barato', 'Emagrecimento', 'https://chat.whatsapp.com/I4ZfYAmX9ErDEPRzOL4jcf', 'https://gruposdowpp.com.br/foto/emagrecer-rapido-pratico-e-barato-mxg78cgh.jpg', 'Emagrecer rápido, prático e barato: dicas de alimentação e rotina para perder peso sem gastar muito.'],
        ['Politica sem filtro', 'Política', 'https://chat.whatsapp.com/Dg2OfTxzUP8L0kyME6w93v', 'https://gruposdowpp.com.br/foto/politica-sem-filtro-mxot23ef.jpg', 'Grupo de debates políticos sem filtro, com regras de respeito entre os membros.'],
        ['So politicagem', 'Política', 'https://chat.whatsapp.com/KZwCHBAqqCGEBlT4XmuiDr', 'https://gruposdowpp.com.br/foto/so-politicagem-msifhurs.jpg', 'Política e atualidades: debate aberto para quem é de esquerda ou de direita, com respeito.'],
        ['Política - Direita Patriota 🇧🇷', 'Política', 'https://chat.whatsapp.com/Kb4R43OzsCSLIk1weqdrsb', 'https://gruposdowpp.com.br/foto/politica-direita-patriota-mxtmr2t1.jpg', 'Grupo de notícias e debate da direita patriota, com regulamento oficial e regras de convivência.'],
        ['HOUSE SHIT 🇧🇷', 'Shitpost', 'https://chat.whatsapp.com/IJzAg6jdfTC1czJc7JRrav', 'https://gruposdowpp.com.br/foto/-mxv4k3x4.jpg', 'Grupo de shitpost e humor aleatório: memes sem sentido, zoeira e resenha liberada.'],
        ['Garota das Frases', 'Frases e Mensagens', 'https://chat.whatsapp.com/FdnIRt36ua037ynvXi8ilY', 'https://gruposdowpp.com.br/foto/frases-entre-sentimentos-mxfpqrdd.jpg', 'Frases e mensagens para compartilhar: sentimentos, reflexão e inspiração todos os dias.'],
        ['MENINA DAS FRASES', 'Frases e Mensagens', 'https://chat.whatsapp.com/GcWBj5AusbX8jjOc8ILHt8', 'https://gruposdowpp.com.br/foto/menina-das-frases-mwc6om5k.jpg', 'Grupo de frases e mensagens bonitas para status, legendas e compartilhamento diário.'],
        ['🔗 Central dos Links', 'Links', 'https://chat.whatsapp.com/HEAVSOVcikt09LRlMiI05p', 'https://gruposdowpp.com.br/foto/central-dos-links-mpebvcqz.jpg', 'Grupo só para enviar e receber links de outros grupos de WhatsApp, com regras contra spam e golpes.'],
        ['Hub capture links', 'Links', 'https://chat.whatsapp.com/DTXdofX6Y0OKh9r1T7q3OO', 'https://gruposdowpp.com.br/foto/hub-capture-links-mxsc7yi5.jpg', 'Comunidade de aprendizado e dicas sobre links, captura e divulgação online.'],
        ['ARMYS NA FESTA DO TAE 💜🎂', 'Eventos', 'https://chat.whatsapp.com/GfaNqkHJ2X45qIv0MVi9s5', 'https://gruposdowpp.com.br/foto/armys-na-festa-do-tae-mxdj5ppu.jpg', 'Festa de aniversário do Tae (BTS) organizada por fãs ARMY: encontro, comemoração e amizade.'],
        ['LGBT ROLE FORTALEZA 085🤍🏳️‍🌈', 'Eventos', 'https://chat.whatsapp.com/JyfWOs6N3nS8feYHVqEJKK', 'https://gruposdowpp.com.br/foto/lgbt-role-fortaleza-085-mxndgbxq.jpg', 'Rolê LGBT em Fortaleza (DDD 085): festas, encontros e agenda da cena na cidade.'],
        ['Hoosegow — Animes', 'Fãs', 'https://chat.whatsapp.com/DriE0UOONxkG4nshr81Sz8', 'https://gruposdowpp.com.br/foto/hoosegow-seu-universo-de-animes-comeca-aqui-mxiuxz5z.jpg', 'Universo de animes do Hoosegow: notícias, lançamentos, temporadas e análises para fãs.'],
        ['Forsaken Fãs', 'Fãs', 'https://chat.whatsapp.com/J8vCkPiAx0mIfMoxG0Ojy0', 'https://gruposdowpp.com.br/foto/forsaken-fas-mxusln6m.jpg', 'Fã-clube do jogo Forsaken: novidades, conversa e comunidade de fãs.'],
        ['Tênis · Fisgou Reserva', 'Fãs', 'https://chat.whatsapp.com/Ldb5JFHP8dL3skAtahrPVY', 'https://gruposdowpp.com.br/foto/fisgou-tenis-2-mweuypfu.jpg', 'Tênis de corrida, casual e de marca com preço caçado, para colecionadores e fãs de sneakers.'],
        ['Aluguel de Casas Anápolis 🏠', 'Imobiliária', 'https://chat.whatsapp.com/DkOKNsJeKooJYttLXeLukw', 'https://gruposdowpp.com.br/foto/aluguel-de-casas-anapolis-my2yrev8.jpg', 'Aluguel de casas em Anápolis: anúncios e oportunidades de locação na cidade.'],
        ['Amor Sem Fronteiras', 'Namoro', 'https://chat.whatsapp.com/LRGilZRcPIp2lpJW8kW3TJ', 'https://gruposdowpp.com.br/foto/amor-sem-fronteiras-lingua-portuguesa-mx93qqnw.jpg', 'Grupo de namoro e relacionamentos para falantes de português, com regras de respeito.'],
        ['❤️NAMORO ou AMIZADE 🤝', 'Namoro', 'https://chat.whatsapp.com/EBLjFTJUulNIvpTrivNHw4', 'https://gruposdowpp.com.br/foto/namoro-ou-amizade-mxuhbr4y.jpg', 'Namoro ou amizade: grupo para conhecer gente nova, conversar e quem sabe engatar um relacionamento.'],
        ['PROMOS DO GERENTE - FIT #7', 'Academia e Fitness', 'https://chat.whatsapp.com/KS5OJBNBlYaCkaAYTUT8xp', 'https://gruposdowpp.com.br/foto/promos-do-gerente-7-mqmuaf7w.jpg', 'Promoções fitness garimpadas: suplementos, acessórios e tudo para treinar gastando menos.'],
        ['Sou Fitness 💪🏼', 'Academia e Fitness', 'https://chat.whatsapp.com/IVHutLrEuUgCMEqius6uAD', 'https://gruposdowpp.com.br/foto/sou-fitness-so-oferta-boa-2-mq5g8f90.jpg', 'Sou Fitness: só oferta boa de suplementos e produtos fitness, promoções todos os dias.'],
        ['Ofertas GyM', 'Academia e Fitness', 'https://chat.whatsapp.com/EB2O03VSCbS3K3A6Lua9is', 'https://gruposdowpp.com.br/foto/ofertas-gym-mwcv4rgo.jpg', 'Ofertas de academia: tênis, roupas e acessórios fitness com desconto.'],
        ['TREINO ,E SUPLEMENTAÇÃO', 'Academia e Fitness', 'https://chat.whatsapp.com/BopWrYmoWgtAK4cDKhjFOq', 'https://gruposdowpp.com.br/foto/treino-e-suplementacao-mxxbobi1.jpg', 'Treino e suplementação: dicas de musculação, dieta e suplementos entre praticantes.'],
        ['Ache Fácil Bebedouro 📳', 'Cidades', 'https://chat.whatsapp.com/CvoPZF6pkso9okgmbbTrUC', 'https://gruposdowpp.com.br/foto/ache-facil-bebedouro-mq6lmew0.jpg', 'Ache Fácil Bebedouro: achadinhos, serviços e novidades da cidade de Bebedouro e região.'],
        ['Ofertas 041CWB', 'Cidades', 'https://chat.whatsapp.com/E9m3uk7vVLABvkpeqWyeWu', 'https://gruposdowpp.com.br/foto/shopee-mercado-livre-mppg1yjr.jpg', 'Ofertas 041 CWB: promoções e achadinhos de Curitiba (DDD 041) e região metropolitana.'],
        ['Portal Voxnet - Guaíra', 'Cidades', 'https://chat.whatsapp.com/B5N6fwQBeVQ8nivedFKfTR', 'https://gruposdowpp.com.br/foto/portal-voxnet-guaira-ms1ajxov.jpg', 'Portal Voxnet de Guaíra: mídia e informação local, notícias e novidades da cidade.'],
        ['BH ao Vivo (bhaovivo.com.br)', 'Notícias', 'https://chat.whatsapp.com/GbRKOZuhFpt4tgUthAB7Q1', 'https://gruposdowpp.com.br/foto/bh-ao-vivo-bhaovivo-com-br-mx7up36i.jpg', 'BH ao Vivo: notícias de Belo Horizonte e de Minas Gerais atualizadas ao longo do dia.'],
        ['🍀Clube do Pet 🐶', 'Pets e Animais', 'https://chat.whatsapp.com/KErb9hz9fgy34a9Kx94FUa', 'https://gruposdowpp.com.br/foto/clube-do-pet-racoes-acessorios-muzvcavx.jpg', 'Clube do Pet: ofertas e dicas para cães e gatos, ração, acessórios e cuidados.'],
        ['País de pets🐶🐰🐭🐹🐱', 'Pets e Animais', 'https://chat.whatsapp.com/DADQWXmg5oQ9kKrWgXqryy', 'https://gruposdowpp.com.br/foto/pais-de-pets-mqy1ythe.jpg', 'País de Pets: comunidade de tutores de cães, gatos e outros pets para trocar dicas e experiências.'],
        ['Promo Pet', 'Pets e Animais', 'https://chat.whatsapp.com/J7bxWHCx6PABxNdp4RktPr', 'https://gruposdowpp.com.br/foto/promo-pet-mx663mwy.jpg', 'Ofertas para cães e gatos: ração, petiscos, areia sanitária, tapetes higiênicos e bebedouros.'],
        ['Cupons e Promos para Ciclismo', 'Esportes', 'https://chat.whatsapp.com/LIaCdgbeHeR8N4w7oY0yFs', 'https://gruposdowpp.com.br/foto/cupons-e-promos-para-ciclismo-4-mr7nrces.jpg', 'Cupons e promoções para quem pedala: bikes, peças, acessórios e vestuário de ciclismo.'],
        ['🌴Traia de Pesca🐟🔥', 'Esportes', 'https://chat.whatsapp.com/GENtpSmggEuHEnGalzX11g', 'https://gruposdowpp.com.br/foto/traia-de-pesca-liquidacao-muzv7q1e.jpg', 'Traia de Pesca & Camping: grupo oficial de pescadores, com dicas, equipamentos e aventuras.'],
        ['SURF RJ 🌊 qual a boa de hoje?🏄🏝', 'Esportes', 'https://chat.whatsapp.com/KwuPftEngkk9bMUjFXczvq', 'https://gruposdowpp.com.br/foto/surf-rj-qual-a-boa-de-hoje-mvsuxsgl.jpg', 'Surf RJ: qual a boa de hoje nas praias do Rio, condições do mar e resenha da galera do surf.'],
        ['Filmes e Séries 🍿🎬🎥', 'Filmes e Séries', 'https://chat.whatsapp.com/H2tLHuvIK3h1mxaS7510vH', 'https://gruposdowpp.com.br/foto/filmes-e-series-mxhoh295.jpg', 'Filmes e Séries: fique por dentro de lançamentos, dicas do que assistir e conversa sobre cinema.'],
        ['Cine Black', 'Filmes e Séries', 'https://chat.whatsapp.com/HI85pbmy1AEE6fRk9algXu', 'https://gruposdowpp.com.br/foto/cine-black-mqmgfzlq.jpg', 'Cine Black: dicas de filmes e séries para assistir, novidades e conversa entre cinéfilos.'],
        ['Grupo dos memes', 'Memes e Zoeira', 'https://chat.whatsapp.com/LH7UGVgRNzj4URV3Lipey3', 'https://gruposdowpp.com.br/foto/grupo-dos-memes-mwu1rjh4.jpg', 'Grupo dos memes: memes novos, humor e zoeira entre amigos todos os dias.'],
        ['Resenha ou Morte', 'Memes e Zoeira', 'https://chat.whatsapp.com/DxS941Q0XfK2iK0hUjkpTU', 'https://gruposdowpp.com.br/foto/resenha-ou-morte-mu1ucozo.jpg', 'Resenha ou morte: grupo de amizade, memes e zoeira sem hora para acabar.'],
        ['👑😂🎄AMIGOS DA ZOEIRA 🎅😂👑', 'Memes e Zoeira', 'https://chat.whatsapp.com/JYf4GTdlkDT728E8yfAIDc', 'https://gruposdowpp.com.br/foto/zona-da-resenha-mx3ozoqp.jpg', 'Zona da Resenha: humor, memes e bate-papo descontraído o dia todo.'],
        ['Rota Certa', 'Carros e Motos', 'https://chat.whatsapp.com/IvHEKzDSc0U1hHfNItRosa', 'https://gruposdowpp.com.br/foto/rota-certa-mxdlocga.jpg', 'Rota Certa: grupo de automóveis com ofertas, dicas e conversa para quem vive sobre rodas.'],
        ['🍁Auto Peças On-line 🚘', 'Carros e Motos', 'https://chat.whatsapp.com/KyuPF8r3mdO0KB3VWHo7KP', 'https://gruposdowpp.com.br/foto/auto-pecas-on-line-muzuz1z5.jpg', 'Auto Peças On-line: promoções e ofertas de autopeças e acessórios para carros e motos.'],
        ['Garagem de Ofertas 🚨🛠️🔥', 'Carros e Motos', 'https://chat.whatsapp.com/BjC5kbqFoSuILQetRyQvwh', 'https://gruposdowpp.com.br/foto/garagem-de-ofertas-autopecas-mx0e5l4t.jpg', 'Garagem de Ofertas: promoções de produtos automotivos, ferramentas e acessórios.'],
        ['RECEITAS FÁCEIS E PRATICAS', 'Receitas', 'https://chat.whatsapp.com/KblvYuFWaNWDnKE8LQhwq4', 'https://gruposdowpp.com.br/foto/receitas-faceis-e-praticas-mukfuavh.jpg', 'Receitas fáceis e práticas para o dia a dia: pratos rápidos, econômicos e saborosos.'],
        ['Clube do Café e Afins', 'Receitas', 'https://chat.whatsapp.com/BAsXmoRF9rfF4mvIiOJgGC', 'https://gruposdowpp.com.br/foto/clube-do-cafe-e-afins-mx3qatqe.jpg', 'Clube do Café e Afins: para quem ama café, métodos, grãos, receitas e tudo do universo cafeeiro.'],
        ['Garimpo Gourmet', 'Receitas', 'https://chat.whatsapp.com/FmgmU65bPx13rAgDdy2U3J', 'https://gruposdowpp.com.br/foto/garimpo-gourmet-mx3qgqgj.jpg', 'Garimpo Gourmet: comer bem gastando pouco, com achadinhos e dicas de culinária.'],
        ['Mundo Geek', 'Desenhos', 'https://chat.whatsapp.com/EFuMzs48bf6LscyU7K59pp', 'https://gruposdowpp.com.br/foto/aberto-mxw74fsd.jpg', 'Mundo Geek: animes, mangás, games e cultura geek, com conversa e novidades entre fãs.'],
        ['Desenhos e Fan Arts', 'Desenhos', 'https://chat.whatsapp.com/IXqiqnv1FMH94TYID0jyLE', 'https://gruposdowpp.com.br/foto/desenhos-magnesio-mxi9xjt7.jpg', 'Desenhos e fan arts: artes legais e desenhos aleatórios compartilhados pelos membros.'],
        ['Black Clover - OFF-TOPIC Geral', 'Desenhos', 'https://chat.whatsapp.com/BucGk4iddVWA0rek5AB4hF', 'https://gruposdowpp.com.br/foto/black-clover-off-topic-geral-mxwhmznk.jpg', 'Black Clover OFF-TOPIC: fãs do anime conversam sobre episódios, personagens e teorias.'],
        ['NUVEM DE GLORIA', 'Religião', 'https://chat.whatsapp.com/HzpLIadrKhZ6dXJxVAcvGz', 'https://gruposdowpp.com.br/foto/nuvem-de-gloria-mxem43eg.jpg', 'Nuvem de Glória: edificação através da Palavra, oração e comunhão entre irmãos.'],
        ['SERVOS DE DEUS', 'Religião', 'https://chat.whatsapp.com/F8RbSjpr6uz9qNvQjvh9AC', 'https://gruposdowpp.com.br/foto/servos-de-deus-mxh0l0h7.jpg', 'Servos de Deus: fortalecer a fé, orar uns pelos outros e crescer espiritualmente.'],
        ['ESTUDOS BÍBLICOS 🙏', 'Religião', 'https://chat.whatsapp.com/Gn68pDoWRUv47CbvF5LXcT', 'https://gruposdowpp.com.br/foto/estudos-biblicos-mxoyvu1j.jpg', 'Estudos Bíblicos: versículo diário e espaço dedicado à Palavra de Deus.'],
        ['aurora beauty® | curadoria #2', 'Moda e Beleza', 'https://chat.whatsapp.com/LNkZIqKpRgs1l53m994csz', 'https://gruposdowpp.com.br/foto/aurora-beauty-curadoria-2-msdlu98v.jpg', 'Aurora Beauty: curadoria de skincare, cabelo e beleza para quem ama se cuidar.'],
        ['🍀Clube da Beleza👗', 'Moda e Beleza', 'https://chat.whatsapp.com/K7ZsG20lHt20HdZ9mVRPjP', 'https://gruposdowpp.com.br/foto/clube-da-beleza-muzurzbb.jpg', 'Clube da Beleza: moda, roupas, calçados e acessórios com promoções e dicas.'],
        ['Achei Barato: Tech', 'Tecnologia', 'https://chat.whatsapp.com/KBWGMdjEeP3B5mRX8lGbiZ', 'https://gruposdowpp.com.br/foto/achei-barato-tech-mu0691dc.jpg', 'Achei Barato Tech: ofertas e novidades de tecnologia, gadgets e eletrônicos.'],
        ['SkyCode Comunidade ☕', 'Tecnologia', 'https://chat.whatsapp.com/INjup6unO4eKuyGtbKtSf7', 'https://gruposdowpp.com.br/foto/skycode-comunidade-mvpv7usc.jpg', 'SkyCode Comunidade: programação, tecnologia e conversa entre desenvolvedores.'],
        ['Enem e Vestibular 2026', 'Educação e Cursos', 'https://chat.whatsapp.com/JAFypSFx3J2GvS2NPM8nsL', 'https://gruposdowpp.com.br/foto/enem-e-vestibular-2026-mx549caz.jpg', 'ENEM e Vestibular 2026: regras, materiais, dicas e estudos entre vestibulandos.'],
        ['Clube da Leitura Sem Pressa 📖', 'Educação e Cursos', 'https://chat.whatsapp.com/EFqTDuPIdO7Ch7MeQw0uk9', 'https://gruposdowpp.com.br/foto/clube-da-leitura-sem-pressa-my0poww9.jpg', 'Clube da Leitura Sem Pressa: livros e leitura sem pressa, uma página por vez, com conversa boa.'],
        ['BBB27', 'TV', 'https://chat.whatsapp.com/EFnfnKg0ZOn4Ln9Cxh8GS3', 'https://gruposdowpp.com.br/foto/central-reality-mxrmnx50.jpg', 'BBB27 e reality shows: participantes, provas, paredões e tretas comentados ao vivo.'],
        ['Cúpula do Marketing', 'Negócios', 'https://chat.whatsapp.com/B99bvEr9VEi91XtS71Tsz7', 'https://gruposdowpp.com.br/foto/cupula-do-marketing-mxy1v2by.jpg', 'Cúpula do Marketing: networking e troca de ideias entre profissionais de marketing.'],
        ['PROJETO EMPREENDER', 'Negócios', 'https://chat.whatsapp.com/Gj99uuJlnTp695q8IRyU3I', 'https://gruposdowpp.com.br/foto/projeto-empreender-mq0ztkf2.jpg', 'Projeto Empreender: novidades, aulas gratuitas e conteúdo para quem empreende.'],
        ['🔷 CONECTA TRAMPO PR.', 'Vagas de Emprego', 'https://chat.whatsapp.com/GpsOuwLlpGeECbQnypQSwC', 'https://gruposdowpp.com.br/foto/conecta-trampo-pr-mxtnetkn.jpg', 'Conecta Trampo PR: vagas e oportunidades de trabalho no Paraná.'],
        ['Emprega Campinas e Região 🎅🏻', 'Vagas de Emprego', 'https://chat.whatsapp.com/I8QGiOUAmHgH6ngB1UKMdO', 'https://gruposdowpp.com.br/foto/emprega-campinas-e-regiao-mx895qk1.jpg', 'Emprega Campinas e Região: vagas de emprego atualizadas para Campinas e cidades vizinhas.'],
        ['Barretos SP / Vagas De Emprego. ⚓', 'Vagas de Emprego', 'https://chat.whatsapp.com/HGSKY7diRkWHspeGQe6d5F', 'https://gruposdowpp.com.br/foto/barretos-sp-vagas-de-emprego-mx8yttyn.jpg', 'Vagas de Emprego em Barretos/SP: oportunidades de trabalho divulgadas na cidade.'],
        ['Garagem do Homem Raiz', 'Viagem e Turismo', 'https://chat.whatsapp.com/HMG10fN0XtKLilISjcJBr6', 'https://gruposdowpp.com.br/foto/garagem-do-homem-raiz-mu066z2w.jpg', 'Garagem do Homem Raiz: camping, aventura e vida ao ar livre para quem gosta de estrada e natureza.'],
        ['Dose Reserva', 'Outros', 'https://chat.whatsapp.com/BfpAspE1ewB3SJveVImWMd', 'https://gruposdowpp.com.br/foto/dose-reserva-ofertas-mtgnu5qo.jpg', 'Dose Reserva: grupo de cerveja artesanal e bebidas, com curadoria e conversa entre apreciadores.'],
        ['Casa, Lar e Decoração', 'Outros', 'https://chat.whatsapp.com/CyAyvM7shAd8uwQhAFsgyZ', 'https://gruposdowpp.com.br/foto/casa-lar-e-decoracao-mxdloukx.jpg', 'Casa, Lar e Decoração: ideias, produtos e inspirações para deixar a casa mais bonita.'],
        ['Figurinhas com som 2!', 'Figurinhas', 'https://chat.whatsapp.com/JLmjn8knS7WIFVh2aQiXaq', 'https://gruposdowpp.com.br/foto/figurinhas-com-som-2-mxwmppde.jpg', 'Figurinhas com som: figurinhas animadas e com áudio para animar qualquer conversa.'],
        ['💸BRASIL DIVULGAÇÃO 💸', 'Divulgação', 'https://chat.whatsapp.com/KYuicNlCbfyH9fnF3qYjaJ', 'https://gruposdowpp.com.br/foto/brasil-divulgacao-mv38atr0.jpg', 'Brasil Divulgação: divulgue seu grupo, canal e redes e conheça grupos novos.'],
        ['Viral Empire', 'Redes Sociais', 'https://chat.whatsapp.com/HaznAtlJe0D2zMrB9XJFyz', 'https://gruposdowpp.com.br/foto/quero-conquistar-mas-seguidores-mphbgwnb.jpg', 'Viral Empire: estratégias de crescimento no Instagram, TikTok e Kwai.'],
    ];
}

function seed_garimpados5(): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0; $skipped = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados5_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            $skipped++;
            continue;
        }
        $probe = probe_invite($url);
        if ($probe['verdict'] === 'broken') { $skipped++; continue; } // revalidacao falhou: fica de fora
        if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: dado garimpado sem foto usa a foto real da sonda
        $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : 'unknown';
        $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 0, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
            ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $now, $freeUntil, $now]);
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return [$inserted, $skipped];
}

// ---------- Pedido nº 371: sexta leva de grupos garimpados ----------
// Mais 50 grupos reais garimpados em 2026-12-28 no diretorio publico
// GruposdoWPP, priorizando as categorias mais vazias do site
// (Investimentos e TV estavam praticamente vazias). Cada convite foi
// conferido na pagina oficial do WhatsApp (grupo existe, com nome e
// foto reais) e cada foto foi conferida (HTTP 200) ANTES de entrar
// nesta lista; nenhum codigo de convite repete grupo ja cadastrado
// nas levas 1 a 5 nem anuncio de cliente. Curadoria dura do dono:
// NADA de casa de aposta, cassino, golpe, pirataria/IPTV, venda de
// contas ou adulto nesta leva. Entram como as levas anteriores:
// source='garimpado' (so interno, pedido nº 21), aprovados, gratis e
// FIXOS (garimpado_fixed_until, pedido nº 37) — so saem quando o dono
// disser 'apagar garimpados'.
function garimpados6_data(): array {
    return [
        ['COTA FLASH ⚡ GRUPO VIP | Cartas de Crédito', 'Investimentos', 'https://chat.whatsapp.com/JmKdJ5cIPaUF6hMYakGjyj', 'https://gruposdowpp.com.br/foto/cota-flash-grupo-vip-cartas-de-credito-mxpcicxj.jpg', 'Ofertas relâmpago de cartas de crédito e consórcios: oportunidades divulgadas para quem quer investir ou comprar com carta.'],
        ['Ofertas Prime', 'Promoções e Cupons', 'https://chat.whatsapp.com/CL7kyuMDMwGAeqQkKJvoA5', 'https://gruposdowpp.com.br/foto/ofertas-prime-my6g05v6.jpg', 'Grupo secreto de bugs, cupons e promoções do Mercado Livre e da Shopee, com descontos garimpados todos os dias.'],
        ['OfertasParfumOriginais', 'Moda e Beleza', 'https://chat.whatsapp.com/B7EDchLCDlZLnntLuWC1eb', 'https://gruposdowpp.com.br/foto/ofertasparfumoriginais-mxynhv5v.jpg', 'Perfumes originais em oferta: achadinhos de fragrâncias importadas e nacionais com preço conferido.'],
        ['Concursos RS | Editais e Estudos', 'Concursos', 'https://chat.whatsapp.com/H59v99vkrTe7N7qAZEvOYX', 'https://gruposdowpp.com.br/foto/concursos-rs-editais-e-estudos-mxkudu8i.jpg', 'Concurseiros do RS: editais, estudos e troca de informações sobre concursos públicos no Rio Grande do Sul.'],
        ['🇮🇱 עם ישראל חי', 'Notícias', 'https://chat.whatsapp.com/ESbbjiQa3wo7foxuI24cs3', 'https://gruposdowpp.com.br/foto/-mqgntjyp.jpg', 'Notícias e atualidades sobre Israel e a comunidade judaica, com publicações ao longo do dia.'],
        ['Empregos Abel Figueiredo', 'Vagas de Emprego', 'https://chat.whatsapp.com/EP9agxN8mhJ5XlZ5gQk9aQ', 'https://gruposdowpp.com.br/foto/empregos-abel-figueiredo-ms8tn6fw.jpg', 'Vagas de emprego e oportunidades de trabalho em Abel Figueiredo e região, para conectar quem procura e quem oferece trabalho.'],
        ['📚 Achadinhos Livros', 'Educação e Cursos', 'https://chat.whatsapp.com/DV3mhuJNXbf8WdfZF93S6U', 'https://gruposdowpp.com.br/foto/achadinhos-livros-mxrilnfv.jpg', 'Achadinhos de livros: ofertas e cupons de romances, thrillers, boxes e mangás para quem ama ler.'],
        ['Biblioteca · Fisgou Reserva', 'Educação e Cursos', 'https://chat.whatsapp.com/GLvAosqIM3SENF0LTLD5TG', 'https://gruposdowpp.com.br/foto/fisgou-livros-2-mweuy34o.jpg', 'Biblioteca Fisgou: livros, boxes e e-books com desconto, uma página por dia para criar o hábito da leitura.'],
        ['📚 Promo Livros Entrelinhas | 03', 'Educação e Cursos', 'https://chat.whatsapp.com/JMKEdFZK0R33KshPDfg7w1', 'https://gruposdowpp.com.br/foto/promo-livros-entrelinhas-03-mwzyannc.jpg', 'Promo Livros Entrelinhas: promoções de livros e cupons de leitura selecionados todos os dias.'],
        ['Ler Barato | livros com preço real', 'Educação e Cursos', 'https://chat.whatsapp.com/DQGOJudcqJz9MvWGn67gN4', 'https://gruposdowpp.com.br/foto/pecas-em-conta-ofertas-lego-funko-hot-wheels-mx6a7jnb.jpg', 'Ler Barato: livros que baixaram de verdade, com preço conferido contra o histórico para comprar sem pagar caro.'],
        ['Anime, Coffee & games ☕🖤', 'Desenhos', 'https://chat.whatsapp.com/CYC8VauYWniIBVfwpJ2GrV', 'https://gruposdowpp.com.br/foto/-mxfxl9gl.jpg', 'Anime, Coffee & Games: fãs de animes e games conversando sobre episódios, lançamentos e cultura otaku.'],
        ['#08 Cantinho do Baby - Aqui só tem oferta de verdade! 🩷🩵', 'Outros', 'https://chat.whatsapp.com/L6g6U7vqX3x6MhfjreN3BT', 'https://gruposdowpp.com.br/foto/08-cantinho-do-baby-aqui-so-tem-oferta-de-verdade-mux27vgw.jpg', 'Cantinho do Baby: promoções de verdade para bebês e mamães, fraldas, enxoval e tudo para os pequenos.'],
        ['CALANGO IMPRESSÃO 3D & MAKER', 'Tecnologia', 'https://chat.whatsapp.com/CMpmQqdjLFO4EuhsskbXMP', 'https://gruposdowpp.com.br/foto/calango-impressao-3d-maker-mxam8vgn.jpg', 'Calango Impressão 3D & Maker: ofertas verificadas de impressão 3D e mundo maker no Mercado Livre.'],
        ['Cupons e Promoções Impressão 3D', 'Tecnologia', 'https://chat.whatsapp.com/LLKMADbb6yWBY6FnyOBVtT', 'https://gruposdowpp.com.br/foto/cupons-e-promocoes-impressao-3d-mwbgkh0b.jpg', 'Cupons e promoções de impressão 3D: filamentos, resinas e acessórios com desconto para makers.'],
        ['Garimpo 3D', 'Tecnologia', 'https://chat.whatsapp.com/IOP0fAboIy80aB4zyntoDd', 'https://gruposdowpp.com.br/foto/garimpo-3d-mva7mba7.jpg', 'Garimpo 3D: dicas e ofertas de impressão 3D para nunca ficar sem filamento no meio de um projeto.'],
        ['💥 BRUXO DOS DESCONTOS – Perfumes, roupas e calçados', 'Moda e Beleza', 'https://chat.whatsapp.com/LvhxHLIeRqS1wMTkaaA5vs', 'https://gruposdowpp.com.br/foto/bruxo-dos-descontos-perfumes-roupas-e-calcados-mvycdwci.jpg', 'Bruxo dos Descontos: perfumes, roupas e calçados em oferta, garimpados todos os dias.'],
        ['Clube Ciclismo - Bike na Veia BR', 'Esportes', 'https://chat.whatsapp.com/HSovbiMih7h4xZhjTx64Ex', 'https://gruposdowpp.com.br/foto/clube-ciclismo-bike-na-veia-br-mxhwuum1.jpg', 'Clube de ciclismo Bike na Veia BR: pedal, treinos e conversa entre ciclistas de todo o Brasil.'],
        ['#1 CUPONS E PROMOS PARA CICLISMO', 'Esportes', 'https://chat.whatsapp.com/LsJgPkN2hpnK8nw9nnEHvd', 'https://gruposdowpp.com.br/foto/cupons-e-promos-para-ciclismo-1-mr7nowy2.jpg', 'Cupons e promos para ciclismo: bikes, peças e acessórios com desconto para quem pedala.'],
        ['Caçador de Ofertas - Pesca e Camping', 'Esportes', 'https://chat.whatsapp.com/JOzTyWL3Aj2FwSP30v9lXi', 'https://gruposdowpp.com.br/foto/cacador-de-ofertas-produtos-masculinos-mvsn1f8q.jpg', 'Caçador de Ofertas de pesca e camping: equipamentos e tralhas com preço garimpado para pescadores.'],
        ['Bombou Promos [#12]', 'Promoções e Cupons', 'https://chat.whatsapp.com/EnxQRIcfZDB3Dd18Ob3Ztr', 'https://gruposdowpp.com.br/foto/namoro-online-mshupwpl.jpg', 'Bombou Promos: promoções que bombam na internet, ofertas relâmpago e cupons conferidos.'],
        ['OFERTAS MIX 🛍️✨', 'Achadinhos', 'https://chat.whatsapp.com/KHuTojSKfU798dxIoXgenz', 'https://gruposdowpp.com.br/foto/amizade-noturna-mv0hh2hd.jpg', 'Ofertas Mix: achadinhos e ofertas imperdíveis de várias lojas, selecionados todos os dias.'],
        ['ACHADINHOS DELAS 01 ✨️💛', 'Achadinhos', 'https://chat.whatsapp.com/J5AsOyjsWI26Ui7Ki6BlTi', 'https://gruposdowpp.com.br/foto/achadinhos-delas-01-mpzq4igh.jpg', 'Achadinhos Delas: produtos originais, ofertas e cupons todos os dias, selecionados para elas.'],
        ['Renda online', 'Negócios', 'https://chat.whatsapp.com/D2LleZstIUGFktunF6MlWl', 'https://gruposdowpp.com.br/foto/vem-pro-time-msa-velmora-mpm0npwv.jpg', 'Renda Online: vender pela internet e empreender no digital, ideias e troca entre quem está construindo renda.'],
        ['🪙MENTORIA E VENDAS | Marketing Digital', 'Negócios', 'https://chat.whatsapp.com/Fy01cpLtaJd2gcpML3blDh', 'https://gruposdowpp.com.br/foto/mentoria-e-vendas-marketing-digital-mui0cp01.jpg', 'Mentoria e Vendas em Marketing Digital: cursos, ferramentas e comunidade para quem vende online.'],
        ['#1 Ruiva Indica | Promoções 🔥', 'Promoções e Cupons', 'https://chat.whatsapp.com/Dgdm5QxgYe8JypC3BOHsNQ', 'https://gruposdowpp.com.br/foto/4-achadinhos-da-ruiva-mq5rafz3.jpg', 'Ruiva Indica: achadinhos e promoções selecionados a dedo, com ofertas novas todos os dias.'],
        ['Garagem & Tech 👨‍💻🔧', 'Carros e Motos', 'https://chat.whatsapp.com/EkN457sftv7FyQoAb8KWrp', 'https://gruposdowpp.com.br/foto/garagem-tech-mupfilnv.jpg', 'Garagem & Tech: ofertas e achados para quem cuida do carro, acessórios e produtos automotivos.'],
        ['Promo Car', 'Carros e Motos', 'https://chat.whatsapp.com/JJpF7O5SYsqGHP9DiDWcgo', 'https://gruposdowpp.com.br/foto/promo-car-mwydbgvt.jpg', 'Promo Car: promoções para cuidar do carro, limpeza automotiva, som, câmeras e acessórios.'],
        ['GERAÇÃO FORTE', 'Religião', 'https://chat.whatsapp.com/KopqDtznS3rIRGN1m6N4H7', 'https://gruposdowpp.com.br/foto/ca-mv8ruq2m.jpg', 'Geração Forte: fé, Palavra e regras de convivência para fortalecer a vida espiritual em comunidade.'],
        ['Comunidade Internacional de Oração Fogo no Altar', 'Religião', 'https://chat.whatsapp.com/GqfGYMwFR67AK1WQ0H7Dp4', 'https://gruposdowpp.com.br/foto/comunidade-internacional-de-oracao-fogo-no-altar-mpo0la1j.jpg', 'Comunidade Internacional de Oração Fogo no Altar: oração, intercessão e comunhão entre cristãos.'],
        ['#05 SUPLEMENTOS LMC - Promoções e Ofertas 💪🏻', 'Academia e Fitness', 'https://chat.whatsapp.com/FGETFuoEfKK5TsvE6BwbBK', 'https://gruposdowpp.com.br/foto/05-suplementos-lmc-promocoes-e-ofertas-mv03mimd.jpg', 'Suplementos LMC: promoções de suplementos para ficar fitness gastando pouco, creatina, whey e mais.'],
        ['💪 Achadinhos Fitness & Esporte', 'Academia e Fitness', 'https://chat.whatsapp.com/DqTkhV6z7FcFe0BJzStutM', 'https://gruposdowpp.com.br/foto/achadinhos-fitness-esporte-mxrikxeu.jpg', 'Achadinhos Fitness & Esporte: ofertas e cupons de academia, roupa fitness e tênis de treino.'],
        ['Promo Fit', 'Academia e Fitness', 'https://chat.whatsapp.com/EVYGopTw3JLIT0POsb9Xyn', 'https://gruposdowpp.com.br/foto/promo-fit-mx663bjq.jpg', 'Promo Fit: suplementos e fitness em promoção, creatina, whey protein, pré-treino e colágeno.'],
        ['Ellen Stickers', 'Figurinhas', 'https://chat.whatsapp.com/Lk5mienOHqJA5bnIlGgkxK', 'https://gruposdowpp.com.br/foto/-mx84zs8e.jpg', 'Ellen Stickers: clube de figurinhas para WhatsApp, pacotes novos e troca entre membros.'],
        ['FIGURINHAS | Com Som 😻🔊', 'Figurinhas', 'https://chat.whatsapp.com/CAHHKYsJwgY0Df55umAeL6', 'https://gruposdowpp.com.br/foto/-mxzd192t.jpg', 'Figurinhas com som: figurinhas animadas e com áudio para animar qualquer conversa.'],
        ['Automobilista 2 Brasil', 'Jogos', 'https://chat.whatsapp.com/KmiOiDcKFEhCvEzHzYXQ9J', 'https://gruposdowpp.com.br/foto/automobilista-2-convocacao-muyi9o7g.jpg', 'Automobilista 2 Brasil: comunidade brasileira do simulador Automobilista 2, corridas e conversa entre pilotos virtuais.'],
        ['Achadinhos Gamer 🎮🕹 - BitLine #1', 'Jogos', 'https://chat.whatsapp.com/Cex5wSOC1ZF9iFObEz1diT', 'https://gruposdowpp.com.br/foto/achadinhos-gamer-bitline-1-mvn1v3es.jpg', 'Achadinhos Gamer BitLine: promoções de eletrônicos, gadgets e ofertas gamer com bom custo-benefício.'],
        ['Tech · Fisgou Reserva', 'Tecnologia', 'https://chat.whatsapp.com/IRYWwwDjJto0qEz4uNsMDC', 'https://gruposdowpp.com.br/foto/fisgou-tech-2-mweuvsym.jpg', 'Tech Fisgou: celular, PC, games, fones e gadgets com preço caçado todos os dias.'],
        ['Baixou o Preço #Gamer', 'Jogos', 'https://chat.whatsapp.com/HuanHr1x8AMCoNoOl6K786', 'https://gruposdowpp.com.br/foto/ofertasgamers-mpzmb0ke.jpg', 'Baixou o Preço Gamer: promoções de games, consoles, controles e acessórios para jogadores.'],
        ['LinkPromo25', 'Promoções e Cupons', 'https://chat.whatsapp.com/JcxHMQrcrHS4RgnwaeZAPP', 'https://gruposdowpp.com.br/foto/linkpromo25-mp1jqt21.jpg', 'LinkPromo25: os melhores achadinhos e promoções da internet reunidos e atualizados diariamente.'],
        ['🎮 Achadinhos do Click', 'Jogos', 'https://chat.whatsapp.com/Eru38UYnTL42t0rjROHVhS', 'https://gruposdowpp.com.br/foto/achadinhos-do-click-mxpp9ur0.jpg', 'Achadinhos do Click: ofertas e achadinhos gamer todos os dias, mousepad, mouse e periféricos.'],
        ['Fortnite – Infinity', 'Jogos', 'https://chat.whatsapp.com/HaPdqa10oVx1KQs5Tenrza', 'https://gruposdowpp.com.br/foto/fortnite-infinity-mxqf03jx.jpg', 'Fortnite Infinity: regras, conversa e jogo entre fãs de Fortnite, com respeito entre os membros.'],
        ['Radar de Promoções — Corretoras, Bancos e Bônus', 'Investimentos', 'https://chat.whatsapp.com/BLw8wYhCZfO2sPjNdwmBy0', 'https://gruposdowpp.com.br/foto/radar-de-promocoes-corretoras-bancos-e-bonus-mxxit6ix.jpg', 'Radar de Promoções de corretoras e bancos digitais: bônus de cadastro, apps e oportunidades do mercado financeiro.'],
        ['👁️🔥 TÔ SABENDO — BBB 27 🔥👁️', 'TV', 'https://chat.whatsapp.com/Kbge7kIGMlMDg5n8Enkyng', 'https://gruposdowpp.com.br/foto/to-sabendo-bbb-27-my67pkvf.jpg', 'Tô Sabendo BBB 27: tudo sobre o BBB, provas, paredões, participantes e tretas comentados ao vivo.'],
        ['Central de Ofertas | Pets', 'Pets e Animais', 'https://chat.whatsapp.com/I41CnZZwTRi3hvl41hhoTa', 'https://gruposdowpp.com.br/foto/central-de-ofertas-pets-mvyqvby5.jpg', 'Central de Ofertas Pets: ração, petiscos, caminhas e brinquedos com ofertas conferidas todo dia.'],
        ['Achadinhos para Pets #1', 'Pets e Animais', 'https://chat.whatsapp.com/JYDFNE1rpseF35BSBmSloT', 'https://gruposdowpp.com.br/foto/achadinhos-para-pets-1-mwz47v74.jpg', 'Achadinhos para Pets: ofertas de produtos para cães e gatos na Amazon e no Mercado Livre.'],
        ['Utilidades para o Lar - Casa e Cozinha', 'Receitas', 'https://chat.whatsapp.com/DQ9nZoXqQXz53ELmBwOlBL', 'https://gruposdowpp.com.br/foto/utilidades-para-o-lar-casa-e-cozinha-mv1c8siv.jpg', 'Utilidades para o Lar, Casa e Cozinha: ofertas para equipar a cozinha e deixar a casa prática.'],
        ['🏠 Achadinhos Casa & Cozinha', 'Receitas', 'https://chat.whatsapp.com/E4pvuvcQY956tIo6nMWHGu', 'https://gruposdowpp.com.br/foto/achadinhos-casa-cozinha-mxrihcjg.jpg', 'Achadinhos Casa & Cozinha: ofertas e cupons de cozinha, limpeza e organização para o lar.'],
        ['Grupo oficial de pedidos,da música personalizada 🎶🎁', 'Música', 'https://chat.whatsapp.com/KfqAZcbFrNNKvhD3IBVxSG', 'https://gruposdowpp.com.br/foto/musicas-personalizadas-da-alini-mpo4b5az.jpg', 'Pedidos de música personalizada: músicas feitas do seu jeito para aniversários, casamentos e homenagens.'],
        ['MidiaRockStore🏪👩🏽‍🎤🤘🏾🏴‍☠️', 'Música', 'https://chat.whatsapp.com/FbnmtAYKURL7cJpMz3NJCv', 'https://gruposdowpp.com.br/foto/midiarockstore-mxyq9czu.jpg', 'MidiaRockStore, o clube dos rockers: tudo para o estilo rock, produtos e conversa entre fãs de rock.'],
        ['Vídeos Achadinhos da Shô', 'Vídeos', 'https://chat.whatsapp.com/C0MBMREwZzLBb9fMMiXifc', 'https://gruposdowpp.com.br/foto/videos-achadinhos-da-sho-mvof1dj0.jpg', 'Vídeos Achadinhos da Shô: vídeos de achadinhos da Shopee para afiliados economizarem tempo criando conteúdo.'],
    ];
}

function seed_garimpados6(): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $st->execute(['garimpados@achegrupo.store']);
    $uid = $st->fetchColumn();
    if (!$uid) {
        $pdo->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,0)")
            ->execute(['AcheLinks Grupos WhatsApp — grupos garimpados', 'garimpados@achegrupo.store', password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
    } else {
        $uid = (int)$uid;
    }
    $inserted = 0; $skipped = 0;
    $now = date('Y-m-d H:i:s');
    $freeUntil = garimpado_fixed_until(); // pedido nº 37: garimpado FIXO, sem as 24h do gratis normal
    foreach (garimpados6_data() as [$name, $cat, $url, $photo, $desc]) {
        $dup = $pdo->prepare("SELECT id, source FROM groups_whats WHERE invite_url = ? LIMIT 1");
        $dup->execute([$url]);
        $row = $dup->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if (($row['source'] ?? '') !== 'garimpado' && !is_owner_replaced_code_157($url)) { // nº 157: anuncio do dono que substituiu garimpado nunca volta a ser garimpado
                $pdo->prepare("UPDATE groups_whats SET source='garimpado' WHERE id=?")->execute([(int)$row['id']]);
            }
            $skipped++;
            continue;
        }
        $probe = probe_invite($url);
        if ($probe['verdict'] === 'broken') { $skipped++; continue; } // revalidacao falhou: fica de fora
        if ($photo === '' && is_real_invite_photo((string)($probe['photo_url'] ?? ''))) $photo = $probe['photo_url']; // nº 160: dado garimpado sem foto usa a foto real da sonda
        $linkStatus = $probe['verdict'] === 'ok' ? 'ok' : 'unknown';
        $pdo->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, clicks, highlight_until, link_status, link_checked_at, free_expires_at, source, created_at) VALUES (?,?,?,?,?,?, '', '', '', '', 0, 'approved', '', 0, NULL, ?, ?, ?, 'garimpado', ?)")
            ->execute([$uid, $name, $cat, $desc, $url, $photo, $linkStatus, $now, $freeUntil, $now]);
        register_free_use(['invite_url' => $url, 'name' => $name, 'photo_url' => $photo], $uid, 'garimpados@achegrupo.store', (int)$pdo->lastInsertId());
        $inserted++;
    }
    return [$inserted, $skipped];
}

// Gatilho unico da quarta leva: chamado na home, roda o seed UMA vez
// (marcador data/garimpados4-seeded.txt, o mesmo do seed-garimpados4.php)
// e nunca repete. Falha de rede na revalidacao nao quebra a visita.
function maybe_seed_garimpados4(): void {
    $marker = __DIR__ . '/data/garimpados4-seeded.txt';
    if (file_exists($marker)) return;
    try {
        [$n, $pulados] = seed_garimpados4();
        if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
        file_put_contents($marker, date('c') . " inseridos=$n pulados=$pulados\n");
    } catch (Throwable $e) { /* tenta de novo numa proxima visita */ }
}
// Gatilho unico da quinta leva: chamado na home, roda o seed UMA vez
// (marcador data/garimpados5-seeded.txt, o mesmo do seed-garimpados5.php)
// e nunca repete. Falha de rede na revalidacao nao quebra a visita.
function maybe_seed_garimpados5(): void {
    $marker = __DIR__ . '/data/garimpados5-seeded.txt';
    if (file_exists($marker)) return;
    try {
        [$n, $pulados] = seed_garimpados5();
        if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
        file_put_contents($marker, date('c') . " inseridos=$n pulados=$pulados\n");
    } catch (Throwable $e) { /* tenta de novo numa proxima visita */ }
}

// Gatilho unico da sexta leva: chamado na home, roda o seed UMA vez
// (marcador data/garimpados6-seeded.txt, o mesmo do seed-garimpados6.php)
// e nunca repete. Falha de rede na revalidacao nao quebra a visita.
function maybe_seed_garimpados6(): void {
    $marker = __DIR__ . '/data/garimpados6-seeded.txt';
    if (file_exists($marker)) return;
    try {
        [$n, $pulados] = seed_garimpados6();
        if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
        file_put_contents($marker, date('c') . " inseridos=$n pulados=$pulados\n");
    } catch (Throwable $e) { /* tenta de novo numa proxima visita */ }
}
// Gatilho unico da terceira leva: chamado na home, roda o seed UMA vez
// (marcador data/garimpados3-seeded.txt, o mesmo do seed-garimpados3.php)
// e nunca repete. Falha de rede na revalidacao nao quebra a visita.
function maybe_seed_garimpados3(): void {
    $marker = __DIR__ . '/data/garimpados3-seeded.txt';
    if (file_exists($marker)) return;
    try {
        [$n, $pulados] = seed_garimpados3();
        if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
        file_put_contents($marker, date('c') . " inseridos=$n pulados=$pulados\n");
    } catch (Throwable $e) { /* tenta de novo numa proxima visita */ }
}

// ---------- Pedido nº 160: foto real de TODOS os grupos sem foto ----------
// Causa do problema: as levas de garimpagem (principalmente a 4ª, nº 156)
// traziam photo='' no dado garimpado de varios grupos e a insercao
// DESCARTAVA a foto que a propria sonda do convite (probe_invite) ja
// tinha pego no og:image da pagina oficial do WhatsApp. Correcao em dois
// lugares: (a) as insercoes de garimpados agora usam a foto da sonda
// quando o dado garimpado vem sem foto (ver seed_garimpados*); (b) a
// varredura abaixo corrige quem ja esta no banco sem foto.
// Detalhe da sonda: quando o grupo NAO tem foto propria, o WhatsApp
// expoe no og:image so o icone generico dele (static.whatsapp.net/
// rsrc.php/...) — isso NAO e foto real e nao entra; o grupo fica com a
// letra, como manda o pedido.
function is_real_invite_photo(string $url): bool {
    $u = trim($url);
    if ($u === '' || !preg_match('#^https://#i', $u)) return false;
    if (str_contains($u, 'static.whatsapp.net')) return false; // icone generico = grupo sem foto
    return true;
}

// Sonda de novo, pelo link de convite, os grupos aprovados com photo_url
// vazio (em ordem de id, a partir de $afterId) e grava a foto real de
// cada um. Retorna [checados, corrigidos, sem_foto, ultimo_id].
function backfill_missing_photos(int $limit = 50, int $afterId = 0): array {
    $pdo = db();
    $st = $pdo->prepare("SELECT id, invite_url FROM groups_whats WHERE status='approved' AND (photo_url IS NULL OR photo_url='') AND id > ? ORDER BY id ASC LIMIT " . (int)$limit);
    $st->execute([$afterId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $checked = 0; $fixed = 0; $noPhoto = 0; $lastId = $afterId;
    $upd = $pdo->prepare("UPDATE groups_whats SET photo_url=? WHERE id=? AND (photo_url IS NULL OR photo_url='')");
    foreach ($rows as $r) {
        $checked++;
        $lastId = (int)$r['id'];
        if ($checked > 1) sleep(2); // pedido nº 160: ritmo espacado entre sondas pra nao tomar 429 do WhatsApp        
        $probe = probe_invite(trim((string)$r['invite_url']));
        $photo = (string)($probe['photo_url'] ?? '');
        if (is_real_invite_photo($photo)) { $upd->execute([$photo, (int)$r['id']]); $fixed++; }
        else $noPhoto++;
    }
    return ['checados' => $checked, 'corrigidos' => $fixed, 'sem_foto' => $noPhoto, 'ultimo_id' => $lastId];
}

// Gatilho da varredura do nº 160: chamado na home, avanca em lotes pelo
// cursor salvo em data/fotos160.json ate sondar todos os grupos sem
// foto; com done=1 nunca roda de novo. Os totais ficam no marcador pro
// relatorio. O cron tambem chama backfill_missing_photos() pra cobrir
// grupo novo que entre sem foto depois da varredura.
function maybe_backfill_photos_160(): void {
    $marker = __DIR__ . '/data/fotos160.json';
    $st = is_file($marker) ? json_decode((string)@file_get_contents($marker), true) : null;
    if (is_array($st) && !empty($st['done'])) return;
    try {
        $r = backfill_missing_photos(20, (int)($st['ultimo_id'] ?? 0));
        $tot = [
            'checados' => (int)($st['checados'] ?? 0) + $r['checados'],
            'corrigidos' => (int)($st['corrigidos'] ?? 0) + $r['corrigidos'],
            'sem_foto' => (int)($st['sem_foto'] ?? 0) + $r['sem_foto'],
            'ultimo_id' => $r['ultimo_id'],
            'done' => $r['checados'] === 0 ? 1 : 0,
            'atualizado_em' => date('c'),
        ];
        if (!is_dir(__DIR__ . '/data')) mkdir(__DIR__ . '/data', 0775, true);
        file_put_contents($marker, json_encode($tot));
    } catch (Throwable $e) { /* tenta de novo numa proxima visita */ }
}

function e(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
// ---------- Pedido nº 15: icones desenhados (SVG) no lugar de emojis ----------
// Nenhum emoji na interface: tudo e icone SVG em linha (traco, estilo unico,
// cor herdada do texto via currentColor). Uso: icon_svg('star') dentro do HTML.
function icon_svg(string $name, string $cls = 'ic'): string {
    $paths = [
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'check-circle' => '<circle cx="12" cy="12" r="10"/><path d="m8.5 12.2 2.4 2.4 4.8-5"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'star' => '<path fill="currentColor" stroke="none" d="M12 2.5l2.95 5.98 6.6.96-4.78 4.65 1.13 6.57L12 17.57l-5.9 3.1 1.13-6.58L2.45 9.44l6.6-.96z"/>',
        'zap' => '<path fill="currentColor" stroke="none" d="M13 2 4.5 13.5H11L9.5 22 19 10h-6.5z"/>',
        'lock' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'bell' => '<path d="M6 8.5a6 6 0 0 1 12 0c0 6 2.5 8 2.5 8h-17S6 14.5 6 8.5"/><path d="M10 20a2.2 2.2 0 0 0 4 0"/>',
        'alert' => '<path d="M10.3 3.9 1.9 18a2 2 0 0 0 1.7 3h16.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'ban' => '<circle cx="12" cy="12" r="10"/><path d="m4.9 4.9 14.2 14.2"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'refresh' => '<path d="M21 12a9 9 0 1 1-2.64-6.36L21 8"/><path d="M21 3v5h-5"/>',
        'home' => '<path d="m3 10 9-7 9 7v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22v-8h6v8"/>',
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/>',
        'plus' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
        'user' => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
        'flame' => '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.07-2.14-.22-4.05 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.43-2.29 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>',
        'message' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22z"/>',
        'heart' => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7z"/>',
        'bookmark' => '<path d="M19 21l-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        'briefcase' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
        'tag' => '<path d="M12.6 2.6A2 2 0 0 0 11.2 2H4a2 2 0 0 0-2 2v7.2a2 2 0 0 0 .6 1.4l8.7 8.7a2.4 2.4 0 0 0 3.4 0l6.6-6.6a2.4 2.4 0 0 0 0-3.4z"/><circle cx="7.5" cy="7.5" r="1" fill="currentColor"/>',
        'bag' => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'cart' => '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2 2h2l2.6 12.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L21.6 7H6"/>',
        'trophy' => '<path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.7V17c0 .6-.5 1-1 1.2C7.8 18.8 7 20.2 7 22"/><path d="M14 14.7V17c0 .6.5 1 1 1.2 1.2.6 2 2 2 3.8"/><path d="M18 2H6v7a6 6 0 0 0 12 0z"/>',
        'ball' => '<circle cx="12" cy="12" r="10"/><path d="M12 7.5 15.3 9.9l-1.2 3.9h-4.2L8.7 9.9z"/><path d="M12 2.2v5.3"/><path d="m20.9 9.2-5.6.7"/><path d="m17.4 19.5-3.3-5.7"/><path d="m6.6 19.5 3.3-5.7"/><path d="M3.1 9.2l5.6.7"/>',
        'gamepad' => '<rect x="2" y="7" width="20" height="11" rx="5.5"/><path d="M7 11v4"/><path d="M5 13h4"/><path d="M16.5 11h.01"/><path d="M18.5 14h.01"/>',
        'cpu' => '<rect x="5" y="5" width="14" height="14" rx="2"/><rect x="10" y="10" width="4" height="4"/><path d="M9 2v3"/><path d="M15 2v3"/><path d="M9 19v3"/><path d="M15 19v3"/><path d="M2 9h3"/><path d="M2 15h3"/><path d="M19 9h3"/><path d="M19 15h3"/>',
        'music' => '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
        'film' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 3v18"/><path d="M17 3v18"/><path d="M3 8h4"/><path d="M3 16h4"/><path d="M17 8h4"/><path d="M17 16h4"/>',
        'grad' => '<path d="M22 10 12 5 2 10l10 5 10-5z"/><path d="M6 12.5V16c0 1.7 2.7 3 6 3s6-1.3 6-3v-3.5"/><path d="M22 10v6"/>',
        'dumbbell' => '<path d="M6.7 6.7v10.6"/><path d="M3.5 9.5v5"/><path d="M17.3 6.7v10.6"/><path d="M20.5 9.5v5"/><path d="M6.7 12h10.6"/>',
        'building' => '<path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18z"/><path d="M2 22h20"/><path d="M9 6h1"/><path d="M14 6h1"/><path d="M9 10h1"/><path d="M14 10h1"/><path d="M9 14h1"/><path d="M14 14h1"/><path d="M10 22v-3h4v3"/>',
        'megaphone' => '<path d="m3 11 18-7v16L3 13z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
        'sticker' => '<path d="M16 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V8z"/><path d="M15 3v4a2 2 0 0 0 2 2h4"/><path d="M8.8 14.2c.7 1 1.8 1.5 3.2 1.5s2.5-.5 3.2-1.5"/><path d="M9 10h.01"/><path d="M15 10h.01"/>',
        'shield18' => '<path d="M20 13c0 5-3.5 7.5-7.7 9a1 1 0 0 1-.6 0C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.2-2.7a1 1 0 0 1 1.6 0C14.5 3.8 17 5 19 5a1 1 0 0 1 1 1z"/><text x="12" y="15.2" text-anchor="middle" font-size="6.4" font-weight="800" fill="currentColor" stroke="none" font-family="sans-serif">18+</text>',
        'crown' => '<path fill="currentColor" stroke="none" d="M2.8 7.2 7.1 9.9 12 4.6l4.9 5.3 4.3-2.7-1.5 9.1a1.6 1.6 0 0 1-1.6 1.3H5.9a1.6 1.6 0 0 1-1.6-1.3z"/><rect x="5.4" y="19.2" width="13.2" height="1.9" rx=".95" fill="currentColor" stroke="none"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
        'gift' => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 0 1 0 5"/>',
        'chart' => '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
        'pencil' => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
        'trash' => '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/>',
        'flag' => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>',
        // Pedido nº 135: icones das 26 categorias novas, mesmo estilo de
        // traco (viewBox 24, stroke currentColor) dos icones atuais.
        'palette' => '<circle cx="12" cy="12" r="10"/><circle cx="8" cy="10" r="1" fill="currentColor"/><circle cx="12" cy="7.5" r="1" fill="currentColor"/><circle cx="16" cy="10" r="1" fill="currentColor"/><path d="M12 22a2.5 2.5 0 0 1 0-5h1.8a2.5 2.5 0 0 0 1.7-4.2"/>',
        'laugh' => '<circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 3 4 3 4-3 4-3"/><path d="M9 9h.01"/><path d="M15 9h.01"/>',
        'car' => '<path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.5 3A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2"/><circle cx="7" cy="17" r="2"/><path d="M9 17h6"/><circle cx="17" cy="17" r="2"/>',
        'clipboard' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6"/><path d="M9 16h4"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4"/><path d="M8 2v4"/><path d="M3 10h18"/>',
        'sparkles' => '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z"/>',
        'quote' => '<path d="M10 11H6a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1v7a5 5 0 0 1-5 5"/><path d="M20 11h-4a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1v7a5 5 0 0 1-5 5"/>',
        'key' => '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m11 12 9.5-9.5"/><path d="M15.5 7.5 18 10"/>',
        'trending' => '<path d="m22 7-8.5 8.5-5-5L2 17"/><path d="M16 7h6v6"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'scissors' => '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4 8.12 15.88"/><path d="M14.47 14.48 20 20"/><path d="M8.12 8.12 12 12"/>',
        'newspaper' => '<path d="M4 22h16a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v16a2 2 0 0 1-4 0V9"/><path d="M18 14h-8"/><path d="M15 18h-5"/><path d="M10 6h8v4h-8z"/>',
        'layers' => '<path d="m12 2 10 5.5-10 5.5L2 7.5z"/><path d="m2 12.5 10 5.5 10-5.5"/>',
        'paw' => '<path d="M12 13c3 0 5.5 2.7 5.5 5 0 1.4-1 2-2.4 2-1 0-1.9-.5-3.1-.5s-2.1.5-3.1.5C7.5 20 6.5 19.4 6.5 18c0-2.3 2.5-5 5.5-5z"/><circle cx="5" cy="10" r="1.6"/><circle cx="9" cy="6.5" r="1.6"/><circle cx="15" cy="6.5" r="1.6"/><circle cx="19" cy="10" r="1.6"/>',
        'landmark' => '<path d="M3 22h18"/><path d="M6 18v-7"/><path d="M10 18v-7"/><path d="M14 18v-7"/><path d="M18 18v-7"/><path d="m12 2 9 5H3z"/>',
        'wrench' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
        'utensils' => '<path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3zm0 0v7"/>',
        'share' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4"/><path d="m15.4 6.5-6.8 4"/>',
        'book' => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
        'ghost' => '<path d="M9 10h.01"/><path d="M15 10h.01"/><path d="M12 2a8 8 0 0 0-8 8v12l3-3 2.5 2.5L12 19l2.5 2.5L17 19l3 3V10a8 8 0 0 0-8-8z"/>',
        'tv' => '<rect x="2" y="7" width="20" height="15" rx="2"/><path d="m17 2-5 5-5-5"/>',
        'plane' => '<path d="M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z"/>',
        'video' => '<path d="m22 8-6 4 6 4V8Z"/><rect x="2" y="6" width="14" height="12" rx="2"/>',
        'banknote' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01"/><path d="M18 12h.01"/>',
    ];
    $p = $paths[$name] ?? $paths['message'];
    return '<svg class="' . $cls . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
}

function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare("SELECT * FROM users WHERE id = ?");
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    // Pedido nº 49: conta banida (ex.: suspeita envolvendo menor em grupo
    // +18) nao acessa painel nem cadastra grupo.
    if ($u && !empty($u['banned'])) return null;
    return $u;
}
// Pedido nº 49 (item 3) — SUPERADO pelo pedido nº 99: foto e banner de
// grupo +18 nao eram exibidos. Pedido nº 99 (dono): MOSTRAR as imagens
// dos grupos +18. A foto real do cadastro agora e exibida no cartao e na
// pagina do grupo, como nos demais grupos — sempre dentro da area
// Adulto, atras da confirmacao de maioridade (portao do nº 49 segue).
// adult_placeholder() fica so como reserva, sem uso na exibicao publica.
function adult_placeholder(): string {
    return 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#3a3f4a"/><text x="48" y="60" font-size="26" font-weight="bold" text-anchor="middle" fill="#fff" font-family="sans-serif">18+</text></svg>');
}
function public_photo(array $g): string {
    return (string)($g['photo_url'] ?? '');
}
// Pedido nº 49 (item 5): denuncia citando MENOR dispara remocao imediata.
function report_mentions_minor(string $reason): bool {
    $t = mb_strtolower($reason);
    foreach (['menor','criança','crianca','adolescente','infantil','pedofil','menor de idade','underage','child'] as $w) {
        if (str_contains($t, $w)) return true;
    }
    return false;
}
function is_highlight(array $g): bool {
    return !empty($g['highlight_until']) && strtotime($g['highlight_until']) > time();
}
// Pedido nº 20: contador de visualizacoes da pagina do grupo. Cada visita a
// pagina do grupo soma 1 em views (o dono ve no painel; o visitante ve o
// total na propria pagina, junto do contador de cliques).
function register_group_view(int $id): void {
    db()->prepare("UPDATE groups_whats SET views = COALESCE(views, 0) + 1 WHERE id = ?")->execute([$id]);
    record_daily_stat($id, 'views');
}
// Pedido nº 27: estatistica diaria REAL por grupo (impressoes, visualizacoes
// da pagina e cliques no Entrar), base da aba Analises do painel.
function record_daily_stat(int $groupId, string $kind): void {
    if (!in_array($kind, ['impressions', 'views', 'clicks'], true) || $groupId <= 0) return;
    try {
        $day = date('Y-m-d');
        $isMy = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $sql = $isMy
            ? "INSERT INTO group_daily_stats (group_id, day, $kind) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE $kind = $kind + 1"
            : "INSERT INTO group_daily_stats (group_id, day, $kind) VALUES (?, ?, 1) ON CONFLICT(group_id, day) DO UPDATE SET $kind = $kind + 1";
        db()->prepare($sql)->execute([$groupId, $day]);
    } catch (Throwable $e) { /* estatistica nunca derruba a pagina */ }
}

// Pedido nº 57: registra 1 EVENTO por clique no Entrar, com origem interna
// e hora. Origens validas: inicial, categoria, busca, grupo (pagina do
// grupo), relacionados, direto (link sem origem identificada).
function click_origin_label(string $o): string {
    return ['inicial'=>'Página inicial','categoria'=>'Categoria','busca'=>'Busca','grupo'=>'Página do grupo','relacionados'=>'Grupos relacionados','ranking'=>'Ranking','direto'=>'Direto / sem origem','passagem_shopee'=>'Shopee (nº 74, antigo)','passagem_grupo'=>'Grupo (nº 74, antigo)','primeiro_shopee'=>'Shopee — 1º clique (abre o app)','shopee_grupo'=>'Grupo — 2º clique (pós-Shopee)'] [$o] ?? 'Direto / sem origem';
}
function record_click_event(array $g, string $origin): void {
    if (!in_array($origin, ['inicial','categoria','busca','grupo','relacionados','ranking','direto','passagem_shopee','passagem_grupo','primeiro_shopee','shopee_grupo'], true)) $origin = 'direto';
    try {
        db()->prepare("INSERT INTO click_events (group_id, category, origin, day, hour) VALUES (?,?,?,?,?)")
            ->execute([(int)($g['id'] ?? 0), (string)($g['category'] ?? ''), $origin, date('Y-m-d'), (int)date('G')]);
    } catch (Throwable $e) { /* estatistica nunca derruba o clique */ }
}
// Pedido nº 57: TODAS as analises profundas do admin, lidas do banco do
// proprio site NA HORA (tempo real). Usado na renderizacao da aba Analises
// e no endpoint ajax=stats (atualizacao automatica a cada 30s do nº 56).
function admin_analytics(): array {
    $out = [];
    try { $tot = db()->query("SELECT kind, SUM(total) t FROM analytics GROUP BY kind")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (Throwable $e) { $tot = []; }
    $visits = (int)($tot['visit'] ?? 0); $clicksA = (int)($tot['click'] ?? 0);
    $gv = (int)db()->query("SELECT COALESCE(SUM(views),0) FROM groups_whats")->fetchColumn();
    $gc = (int)db()->query("SELECT COALESCE(SUM(clicks),0) FROM groups_whats")->fetchColumn();
    $gi = 0; try { $gi = (int)db()->query("SELECT COALESCE(SUM(impressions),0) FROM groups_whats")->fetchColumn(); } catch (Throwable $e) {}
    $out['totals'] = ['visits'=>$visits,'clicks'=>$clicksA,'group_views'=>$gv,'group_impressions'=>$gi,'group_clicks'=>$gc,
        'conversion'=> $visits>0 ? number_format(100*$clicksA/max(1,$visits),1,',','.').'%' : '—'];
    // (1) Serie diaria 30 dias: visitas+cliques (analytics) e visualizacoes (group_daily_stats)
    $since = date('Y-m-d', time()-29*86400);
    $ana = []; try { $q=db()->prepare("SELECT day,kind,total FROM analytics WHERE day>=?"); $q->execute([$since]); foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $ana[$r['day']][$r['kind']]=(int)$r['total']; } catch(Throwable $e){}
    $vw = []; try { $q=db()->prepare("SELECT day, SUM(views) v, SUM(clicks) c FROM group_daily_stats WHERE day>=? GROUP BY day"); $q->execute([$since]); foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $vw[$r['day']]=['views'=>(int)$r['v'],'clicks'=>(int)$r['c']]; } catch(Throwable $e){}
    $daily=[]; for($i=29;$i>=0;$i--){ $d=date('Y-m-d', time()-$i*86400); $daily[]=['day'=>date('d/m', strtotime($d)),'date'=>$d,'visits'=>(int)($ana[$d]['visit']??0),'clicks'=>(int)($ana[$d]['click']??0),'views'=>(int)($vw[$d]['views']??0)]; }
    $out['daily30']=$daily;
    // (2)+(3) Rankings por cliques e por visualizacoes, com conversao por grupo
    $mk = function($rows){ foreach($rows as &$r){ $r['id']=(int)$r['id']; $r['clicks']=(int)$r['clicks']; $r['views']=(int)$r['views']; $r['impressions']=(int)($r['impressions']??0); $r['conversion']=$r['views']>0?round(100*$r['clicks']/$r['views'],1):0; $r['detail_url']='?p=grupo&id='.(int)$r['id']; } unset($r); return $rows; };
    // Pedido nº 248: MESMA ordem da pagina de Ranking e do Meu Painel
    // (clicks DESC, views DESC, created_at DESC) — antes o desempate aqui
    // era por nome e a posicao podia divergir entre admin e Ranking.
    $out['ranking_clicks']=$mk(db()->query("SELECT id,name,category,status,invite_url,COALESCE(clicks,0) clicks,COALESCE(views,0) views,COALESCE(impressions,0) impressions FROM groups_whats ORDER BY clicks DESC, views DESC, created_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC));
    $out['ranking_views']=$mk(db()->query("SELECT id,name,category,status,invite_url,COALESCE(clicks,0) clicks,COALESCE(views,0) views,COALESCE(impressions,0) impressions FROM groups_whats ORDER BY views DESC, clicks DESC, name ASC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC));
    // (4) Cliques por categoria (totais reais dos grupos)
    // Pedido nº 146: grupos por categoria = SO os que estao NO AR agora
    // (mesma regra das paginas publicas), pra bater com a pagina da
    // categoria; antes contava o cadastro inteiro, de qualquer status.
    $cats=[]; foreach(db()->query("SELECT category, COUNT(*) groups_count, COALESCE(SUM(clicks),0) clicks, COALESCE(SUM(views),0) views FROM groups_whats WHERE status='approved' AND (link_status IS NULL OR link_status != 'broken') AND " . visible_sql() . " GROUP BY category ORDER BY clicks DESC, views DESC")->fetchAll(PDO::FETCH_ASSOC) as $r){ $cats[]=['category'=>(string)$r['category'],'groups'=>(int)$r['groups_count'],'clicks'=>(int)$r['clicks'],'views'=>(int)$r['views']]; }
    $out['by_category']=$cats;
    // (5) Origem e (6) hora: dos eventos de clique (desde o nº 57)
    $origins=[]; $totalEv=0; try { foreach(db()->query("SELECT origin, COUNT(*) c FROM click_events GROUP BY origin ORDER BY c DESC")->fetchAll(PDO::FETCH_ASSOC) as $r){ $origins[]=['origin'=>(string)$r['origin'],'label'=>click_origin_label((string)$r['origin']),'clicks'=>(int)$r['c']]; $totalEv+=(int)$r['c']; } } catch(Throwable $e){}
    $out['by_origin']=$origins; $out['click_events_total']=$totalEv;
    $hours=array_fill(0,24,0); try { foreach(db()->query("SELECT hour, COUNT(*) c FROM click_events GROUP BY hour")->fetchAll(PDO::FETCH_ASSOC) as $r){ if((int)$r['hour']>=0&&(int)$r['hour']<24) $hours[(int)$r['hour']]=(int)$r['c']; } } catch(Throwable $e){}
    $out['by_hour']=$hours;
    // (7) Novos grupos e clientes por dia (30 dias)
    $gd=[];
    try { $q=db()->prepare("SELECT substr(created_at,1,10) d, COUNT(*) c FROM groups_whats WHERE substr(created_at,1,10)>=? GROUP BY d"); $q->execute([$since]); $gd=[]; foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $gd[$r['d']]=(int)$r['c']; } catch(Throwable $e){}
    $ud=[]; try { $q=db()->prepare("SELECT substr(created_at,1,10) d, COUNT(*) c FROM users WHERE substr(created_at,1,10)>=? GROUP BY d"); $q->execute([$since]); foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $ud[$r['d']]=(int)$r['c']; } catch(Throwable $e){}
    $growth=[]; for($i=29;$i>=0;$i--){ $d=date('Y-m-d', time()-$i*86400); $growth[]=['day'=>date('d/m', strtotime($d)),'date'=>$d,'groups'=>(int)($gd[$d]??0),'users'=>(int)($ud[$d]??0)]; }
    $out['growth']=$growth;
    // (8) Pagos x gratuitos: ativos e cliques de cada tipo
    $now=date('Y-m-d H:i:s'); $paid=['groups'=>0,'clicks'=>0,'views'=>0]; $free=['groups'=>0,'clicks'=>0,'views'=>0];
    foreach(db()->query("SELECT * FROM groups_whats")->fetchAll(PDO::FETCH_ASSOC) as $r){
        // Pedido nº 146: pagos x gratuitos ATIVOS = so quem esta NO AR
        // agora (aprovado, dentro do prazo e link nao quebrado); expirado
        // nao conta como ativo.
        if(!group_on_air_146($r)) continue;
        $isPaid = !empty($r['highlight_until']) && strtotime((string)$r['highlight_until'])>time();
        $k = $isPaid?'paid':'free'; if($k==='paid'){ $paid['groups']++; $paid['clicks']+=(int)$r['clicks']; $paid['views']+=(int)$r['views']; } else { $free['groups']++; $free['clicks']+=(int)$r['clicks']; $free['views']+=(int)$r['views']; }
    }
    $out['paid_free']=['paid'=>$paid,'free'=>$free];
    // (9) Denuncias e links quebrados recentes
    $rep=[]; try { $rep=db()->query("SELECT r.reason, r.created_at, COALESCE(r.priority,0) priority, g.name FROM reports r LEFT JOIN groups_whats g ON g.id=r.group_id ORDER BY r.created_at DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC); } catch(Throwable $e){}
    $out['reports_recent']=$rep;
    $brk=[]; try { $brk=db()->query("SELECT id,name,category,link_checked_at,COALESCE(link_reports_broken,0) broken_votes FROM groups_whats WHERE link_status='broken' ORDER BY link_checked_at DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC); } catch(Throwable $e){}
    $out['broken_recent']=$brk;
    $out['updated_at']=date('d/m/Y H:i:s'); $out['updated_time']=date('H:i');
    return $out;
}

// Pedido nº 27: cada exibicao do cartao de um grupo numa lista publica
// (home, busca, categoria, relacionados) soma 1 IMPRESSAO daquele grupo.
// Pedido nº 137: as linhas sao recebidas POR REFERENCIA e o contador em
// memoria tambem soma 1, pra o cartao (que mostra o total de impressoes)
// exibir o numero REAL ja incluindo a exibicao atual — o mesmo total que
// ficou gravado no banco nesta carga da pagina.
function record_impressions(array &$rows): void {
    foreach ($rows as &$r) {
        $gid = (int)($r['id'] ?? 0);
        if ($gid <= 0) continue;
        try { db()->prepare("UPDATE groups_whats SET impressions = COALESCE(impressions, 0) + 1 WHERE id = ?")->execute([$gid]); } catch (Throwable $e) {}
        record_daily_stat($gid, 'impressions');
        $r['impressions'] = (int)($r['impressions'] ?? 0) + 1;
    }
    unset($r);
}
// Pedido nº 27: dados da aba Analises — totais e por grupo (dos contadores
// reais do proprio site) + serie dos ultimos 7 dias (da tabela diaria).
function user_analytics(int $userId): array {
    $st = db()->prepare("SELECT id, name, category, status, COALESCE(impressions,0) AS impressions, COALESCE(views,0) AS views, clicks FROM groups_whats WHERE user_id=? ORDER BY clicks DESC, views DESC");
    $st->execute([$userId]);
    $groups = $st->fetchAll(PDO::FETCH_ASSOC);
    $tot = ['impressions' => 0, 'views' => 0, 'clicks' => 0];
    foreach ($groups as $g) { $tot['impressions'] += (int)$g['impressions']; $tot['views'] += (int)$g['views']; $tot['clicks'] += (int)$g['clicks']; }
    $daily = [];
    try {
        $q = db()->prepare("SELECT s.day, SUM(s.impressions) AS impressions, SUM(s.views) AS views, SUM(s.clicks) AS clicks FROM group_daily_stats s JOIN groups_whats g ON g.id = s.group_id WHERE g.user_id=? AND s.day >= ? GROUP BY s.day ORDER BY s.day DESC");
        $q->execute([$userId, date('Y-m-d', time() - 6 * 86400)]);
        $daily = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $daily = []; }
    return ['groups' => $groups, 'totals' => $tot, 'daily' => $daily];
}
// Pedido nº 27: notificacao no PAINEL (e e-mail) quando a antifraude APROVA
// ou RECUSA (bloqueia) o grupo — antes so o aprovado recebia e-mail e nada
// ficava no painel. Uma vez por grupo/tipo (dedup pela tabela notifications).
function notify_owner_group_status(array $g, string $status, string $reason = ''): bool {
    $type = $status === 'approved' ? 'group_approved' : 'group_blocked';
    $gid = (int)($g['id'] ?? 0);
    if ($gid <= 0) return false;
    $dup = db()->prepare("SELECT id FROM notifications WHERE group_id=? AND type=? LIMIT 1");
    $dup->execute([$gid, $type]);
    if ($dup->fetch()) return false;
    $st = db()->prepare("SELECT u.id, u.email, u.name FROM users u JOIN groups_whats gw ON gw.user_id=u.id WHERE gw.id=?");
    $st->execute([$gid]);
    $owner = $st->fetch(PDO::FETCH_ASSOC);
    if (!$owner) return false;
    if ($status === 'approved') {
        // Pedido nº 206: titulo/linha curta 'Seu grupo foi publicado' e
        // corpo curto na notificacao (o balaozinho deriva a linha do tipo).
        $title = 'Seu grupo foi publicado';
        $body = "Seu grupo \"{$g['name']}\" foi publicado e já aparece nas listas, na busca e na categoria. Ele fica no ar grátis; destaque é à parte, quando você quiser.";
    } else {
        $title = 'Seu grupo não foi publicado';
        $body = "Seu grupo \"{$g['name']}\" não pôde ser publicado" . ($reason !== '' ? ": {$reason}" : '.') . " Corrija e cadastre de novo pelo painel.";
    }
    db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?,?, 'sistema', ?, ?)")
        ->execute([(int)$owner['id'], $gid, $type, $title, $body]);
    $panelUrl = (cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br') . '/?p=painel';
    notify_email($owner['email'], $title, "Olá, {$owner['name']}!\n\n{$body}\n\nSeu painel: {$panelUrl}\n");
    return true;
}
// Pedido nº 29: o SININHO do cabecalho tambem avisa "hoje seu link teve X
// cliques". Resumo DIARIO de cliques: uma vez por dia (na virada do dia, via
// cron), cada anunciante com cliques no dia anterior recebe UMA notificacao
// no painel com o total de cliques nos grupos dele e o grupo mais clicado.
// Sem e-mail (e so um resumo do painel) e sem spam: dedup por dia de criacao.
function notify_daily_clicks(): int {
    $yesterday = date('Y-m-d', time() - 86400);
    $todayPrefix = date('Y-m-d');
    try {
        $q = db()->prepare("SELECT g.user_id, SUM(s.clicks) AS clicks, COUNT(DISTINCT s.group_id) AS groups_count
            FROM group_daily_stats s JOIN groups_whats g ON g.id = s.group_id
            WHERE s.day = ? AND s.clicks > 0 GROUP BY g.user_id");
        $q->execute([$yesterday]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return 0; }
    $created = 0;
    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        $clicks = (int)$r['clicks'];
        if ($uid <= 0 || $clicks <= 0) continue;
        $dup = db()->prepare("SELECT id FROM notifications WHERE user_id=? AND type='daily_clicks' AND created_at LIKE ? LIMIT 1");
        $dup->execute([$uid, $todayPrefix . '%']);
        if ($dup->fetch()) continue;
        $top = db()->prepare("SELECT g.id AS gid, g.name, s.clicks FROM group_daily_stats s JOIN groups_whats g ON g.id = s.group_id WHERE g.user_id=? AND s.day=? AND s.clicks > 0 ORDER BY s.clicks DESC LIMIT 1");
        $top->execute([$uid, $yesterday]);
        $t = $top->fetch(PDO::FETCH_ASSOC);
        $title = 'Seus grupos tiveram ' . $clicks . ' clique(s) ontem';
        $body = 'Ontem (' . date('d/m/Y', time() - 86400) . ') seus grupos receberam ' . $clicks . ' clique(s) no botão Entrar.';
        if ($t) $body .= ' O mais clicado foi "' . $t['name'] . '", com ' . (int)$t['clicks'] . ' clique(s).';
        $body .= ' Veja os números por grupo na aba Análises do seu painel.';
        db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?, 'daily_clicks', 'sistema', ?, ?)")
            ->execute([$uid, $t ? (int)$t['gid'] : 0, $title, $body]);
        $created++;
    }
    return $created;
}
// Pedido nº 20: selo VIP FORTE de quem esta PAGANDO (destaque ativo) — bem
// diferente do selo antigo de Destaque: dourado cheio, maior, com estrela.
// $large = versao grande da pagina do grupo.
function vip_badge(bool $large = false): string {
    return '<span class="badge-vip' . ($large ? ' badge-vip-lg' : '') . '">' . icon_svg('star') . ' VIP</span>';
}

// Pedido nº 115 (item 2): selo PREMIUM de quem tem plano pago ATIVO
// (destaque vigente, is_highlight). Dourado, no mesmo padrao visual dos
// selos VIP/NOVO do site. Aparece no CARTAO do grupo — e como o cartao e
// gerado por group_card(), o selo sai igual na inicial, na categoria, na
// busca e nos relacionados, sem regra separada por pagina.
function premium_badge(): string {
    return '<span class="badge-premium">' . icon_svg('star') . ' PREMIUM</span>';
}

// Pedido nº 115 (item 1): ALGORITMO DE ROTACAO INTELIGENTE da inicial.
// Janela de 10 minutos: dentro da janela a ordem e estavel (a pagina nao
// embaralha no meio da visita); virada a janela, a ordem muda e OUTROS
// grupos entram nas secoes Em alta/Recentes. Regras:
// - Pagos (destaque ativo) NUNCA rodam: ficam fixos no topo da secao, na
//   ordem original — e a secao Destaques, acima, segue so com eles.
// - Gratis: ordem pseudoaleatoria DETERMINISTICA por janela
//   (hash da janela + id), intercalada por CATEGORIA em rodizio
//   (round-robin: 1 de cada categoria por rodada, ordem das categorias
//   tambem gira por janela), pra nao dominar uma categoria so.
// - Espaco reservado pros MAIS NOVOS: ate 3 grupos mais recentes do
//   gratis entram em posicoes fixas do comeco/meio da lista rodada.
// Quem chama busca um POOL maior (ex.: 48) e pede os $limit primeiros
// desta funcao: como a ordem muda a cada janela, o CONJUNTO exibido
// tambem muda ao longo do tempo e todos ganham exposicao.
// ---------- Pedido nº 159: ALGORITMO DE RECOMENDACAO INTELIGENTE ----------
// O site APRENDE o que mostrar pra cada pessoa, sem ordem engessada.
// Sinais REAIS do proprio site (nada inventado):
//  - Desempenho de cada grupo: impressoes -> visualizacoes -> cliques
//    (CTR suavizado: grupo com poucas impressoes nao ganha nem perde
//    so pela sorte das primeiras exibicoes).
//  - Afinidade do visitante: categorias que ELE abre (pagina de
//    categoria), ve (pagina do grupo) e clica (botao Entrar, o sinal
//    mais forte) nesta e em visitas anteriores — guardadas num cookie
//    proprio de 30 dias (ag_reco159, so categorias e ids vistos, sem
//    nenhum dado pessoal) + na sessao.
//  - Exploracao: grupo novo (<7 dias) ou ainda com poucas impressoes
//    ganha bonus pra ter chance real de aparecer e provar desempenho.
//  - Variedade: teto por categoria na selecao (rodizio guloso) — uma
//    categoria so nao domina a lista.
//  - Anti-repeticao: grupo ja mostrado pra ESTE visitante perde
//    prioridade na proxima selecao (recarregar mostra outros).
//  - Frescor controlado: semente por visitante+janela de 10 min (a
//    mesma janela do nº 115) desempata grupos parecidos de um jeito
//    diferente pra cada pessoa e a cada janela.
// Regras que NAO mudam: pago (destaque ativo) mantem prioridade e o
// Premium segue SO no carrossel (quem chama separa os pagos antes);
// nenhuma metrica e inventada — tudo sai de impressions/views/clicks.
// Este algoritmo e o padrao da FAMILIA DE DIRETORIOS (nº 158): os
// proximos sites de grupos/canais herdam reco159_* daqui.
function reco159_profile(): array {
    static $prof = null;
    if (!empty($GLOBALS['reco159_dirty'])) { $prof = null; $GLOBALS['reco159_dirty'] = false; }
    if ($prof !== null) return $prof;
    $prof = ['cats' => [], 'seen' => []];
    $raw = '';
    if (!empty($_COOKIE['ag_reco159'])) {
        $dec = base64_decode((string)$_COOKIE['ag_reco159'], true);
        if (is_string($dec) && $dec !== '') $raw = $dec;
    } elseif (!empty($_SESSION['reco159'])) {
        $raw = (string)$_SESSION['reco159'];
    }
    if ($raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            foreach ((array)($j['cats'] ?? []) as $k => $v) if (is_string($k) && $k !== '' && is_numeric($v)) $prof['cats'][$k] = max(0.0, min(50.0, (float)$v));
            foreach ((array)($j['seen'] ?? []) as $v) if (is_numeric($v) && (int)$v > 0) $prof['seen'][] = (int)$v;
        }
    }
    if (!empty($_SESSION['reco159'])) {
        $j = json_decode((string)$_SESSION['reco159'], true);
        if (is_array($j)) {
            foreach ((array)($j['cats'] ?? []) as $k => $v) if (is_string($k) && $k !== '' && is_numeric($v)) $prof['cats'][$k] = max($prof['cats'][$k] ?? 0.0, (float)$v);
            foreach ((array)($j['seen'] ?? []) as $v) if (is_numeric($v) && (int)$v > 0 && !in_array((int)$v, $prof['seen'], true)) $prof['seen'][] = (int)$v;
        }
    }
    $prof['seen'] = array_slice(array_values(array_unique($prof['seen'])), -40);
    return $prof;
}
function reco159_save(array $prof): void {
    // Mantem so as 12 categorias mais fortes e os 40 ultimos vistos.
    $cats = $prof['cats'] ?? [];
    arsort($cats);
    $prof['cats'] = array_slice($cats, 0, 12, true);
    $prof['seen'] = array_slice(array_values(array_unique(array_map('intval', $prof['seen'] ?? []))), -40);
    $raw = json_encode($prof, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $_SESSION['reco159'] = $raw;
    if (!headers_sent() && $raw !== '') {
        setcookie('ag_reco159', base64_encode($raw), ['expires' => time() + 30 * 86400, 'path' => '/', 'samesite' => 'Lax',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'httponly' => true]);
    }
}
function reco159_note_category(string $cat, float $weight): void {
    $cat = trim($cat);
    if ($cat === '' || $weight <= 0) return;
    $prof = reco159_profile();
    $prof['cats'][$cat] = min(50.0, (float)($prof['cats'][$cat] ?? 0) + $weight);
    reco159_save($prof);
    // Atualiza o cache estatico via nova leitura da sessao/cookie.
    $GLOBALS['reco159_dirty'] = true;
}
function reco159_note_seen(array $ids): void {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
    if (!$ids) return;
    $prof = reco159_profile();
    $prof['seen'] = array_merge($prof['seen'], $ids);
    reco159_save($prof);
    $GLOBALS['reco159_dirty'] = true;
}
function reco159_ctr_score(array $g): float {
    $imp = max(0, (int)($g['impressions'] ?? 0));
    $clk = max(0, (int)($g['clicks'] ?? 0));
    $vie = max(0, (int)($g['views'] ?? 0));
    // CTR suavizado (prior fraco): (cliques+1.5)/(impressoes+30).
    $ctr = ($clk + 1.5) / ($imp + 30);
    return $ctr * 60.0 + log1p($clk) * 0.45 + log1p($vie) * 0.10;
}
function reco159_score(array $g, array $prof, string $mode = 'home'): float {
    $s = reco159_ctr_score($g);
    // Afinidade: peso da categoria deste grupo no perfil do visitante.
    $cat = (string)($g['category'] ?? '');
    $w = (float)($prof['cats'][$cat] ?? 0);
    if ($w > 0) $s += min(3.0, $w * 0.22);
    // Novidade/exploracao: novo de verdade ou ainda pouco exibido.
    // Pedido nº 193: empurrao REFORCADO — recem-publicado (<24h, com a
    // etiqueta NOVO) e janela de empurrao de 72h ganham bem mais peso, e
    // quem tem poucas impressoes ganha bonus escalonado maior, pra nao
    // ficar invisivel atras dos antigos e grandes.
    $age = !empty($g['created_at']) ? (time() - (int)strtotime((string)$g['created_at'])) : PHP_INT_MAX;
    if ($age >= 0 && $age < 86400) $s += 4.0;
    elseif ($age >= 0 && $age < 3 * 86400) $s += 2.5;
    elseif ($age >= 0 && $age < 7 * 86400) $s += 1.2;
    $imp = (int)($g['impressions'] ?? 0);
    if ($imp < 10) $s += 2.5; elseif ($imp < 50) $s += 1.8; elseif ($imp < 200) $s += 0.9; elseif ($imp < 500) $s += 0.3;
    // Modo Recentes: recencia pesa forte (a secao continua "recentes",
    // mas ordenada pela recomendacao, nao mais so pela data crua).
    if ($mode === 'recent' && $age >= 0) $s += max(0.0, 3.0 - ($age / 86400) * 0.35);
    // Ja visto por este visitante: perde prioridade (sem sumir).
    if (in_array((int)($g['id'] ?? 0), $prof['seen'] ?? [], true)) $s -= 2.5;
    // Frescor por visitante+janela (desempate vivo, muda a cada 10 min).
    $seed = (string)(session_id() ?: '') . '|' . home_rotation_window() . '|' . (int)($g['id'] ?? 0);
    $s += (hexdec(substr(hash('sha256', $seed), 0, 6)) / 16777215) * 1.1;
    return $s;
}
// ---------- Pedido nº 193 (2026-12-24): DISTRIBUICAO JUSTA + NOVOS ----------
// Definicao do dono: grupo NOVO e NOVIDADE e precisa ser mostrado,
// misturado com os demais, e a exposicao tem que ser distribuida pra
// TODOS terem impressoes — nao so os antigos e grandes. Somando ao
// nº 115 (rotacao) e ao nº 159 (recomendacao):
// (1) EMPURRAO INICIAL GARANTIDO: grupo publicado ha menos de 72h
//     (nas primeiras 24h ele carrega a etiqueta NOVO que ja existe)
//     tem COTA RESERVADA nas selecoes (reco159_select: Em Alta e
//     relacionados/sugestoes) e posicoes reservadas misturadas na
//     ordenacao dos Recentes e das categorias (reco159_order).
// (2) JUSTICA POR IMPRESSOES: o sistema ja conta impressoes reais de
//     cada exibicao (record_impressions, nº 27/137). Aqui a mediana de
//     impressoes do pool vira a regua: quem esta ABAIXO dela ganha
//     bonus proporcional ao deficit (fair193_adjust) e os menos
//     expostos tambem tem COTA RESERVADA na selecao. Ao ser exibido, o
//     grupo acumula impressoes e o deficit cai sozinho — a rotacao se
//     equilibra ao longo do tempo, sem nenhuma metrica inventada.
// (3) Regras duras mantidas: pago com destaque ativo segue com
//     prioridade (no carrossel Premium na inicial; topo em categoria e
//     relacionados pelas garantias dos nºs 171/184, aplicadas depois).
function fair193_is_fresh(array $g): bool {
    if (empty($g['created_at'])) return false;
    $t = strtotime((string)$g['created_at']);
    return $t !== false && $t <= time() && (time() - $t) < 3 * 86400;
}
function fair193_median_impressions(array $pool): float {
    $vals = [];
    foreach ($pool as $g) $vals[] = max(0, (int)($g['impressions'] ?? 0));
    if (!$vals) return 0.0;
    sort($vals);
    $n = count($vals); $mid = intdiv($n, 2);
    return $n % 2 ? (float)$vals[$mid] : ($vals[$mid - 1] + $vals[$mid]) / 2.0;
}
function fair193_adjust(array $g, float $median): float {
    $imp = max(0, (int)($g['impressions'] ?? 0));
    $adj = 0.0;
    if ($median > 0) $adj += min(3.5, max(0.0, log1p($median) - log1p($imp)) * 1.4);
    elseif ($imp < 50) $adj += 1.5;
    if (fair193_is_fresh($g)) {
        $age = time() - (int)strtotime((string)$g['created_at']);
        $adj += $age < 86400 ? 2.0 : 1.0;
    }
    return $adj;
}
// Espalha as linhas reservadas (novos / menos expostos) na lista final
// nas posicoes 0, 4, 8... — misturadas com as demais, nao em bloco.
function fair193_interleave(array $picked, array $reserved): array {
    $reserved = array_values($reserved);
    foreach ([0, 4, 8, 12, 16, 20] as $pos) {
        if (!$reserved) break;
        array_splice($picked, min($pos, count($picked)), 0, [array_shift($reserved)]);
    }
    return array_merge($picked, $reserved);
}
function reco159_select(array $pool, int $limit, array $prof, string $mode = 'home', array $excludeIds = []): array {
    if ($limit <= 0 || !$pool) return [];
    $paid = []; $free = [];
    foreach ($pool as $g) {
        if (in_array((int)($g['id'] ?? 0), $excludeIds, true)) continue;
        if (is_highlight($g)) { $paid[] = $g; continue; } // pago mantem a prioridade e a ordem recebida
        $free[] = $g;
    }
    $paid = array_slice($paid, 0, $limit);
    $slots = $limit - count($paid);
    if ($slots <= 0 || !$free) return $paid;
    // Pedido nº 193: ordenacao pela recomendacao + ajuste de justica
    // (deficit de impressoes em relacao a mediana do pool + frescor).
    $median193 = fair193_median_impressions($free);
    $fairScore193 = fn($g) => reco159_score($g, $prof, $mode) + fair193_adjust($g, $median193);
    usort($free, fn($a, $b) => $fairScore193($b) <=> $fairScore193($a));
    // Anti-repeticao FORTE: quem este visitante ja viu so entra se
    // faltar grupo novo pra completar a selecao.
    $seenSet = array_flip(array_map('intval', $prof['seen'] ?? []));
    $unseen = []; $seenRows = [];
    foreach ($free as $g) { if (isset($seenSet[(int)($g['id'] ?? 0)])) $seenRows[] = $g; else $unseen[] = $g; }
    $free = array_merge($unseen, $seenRows);
    // Pedido nº 193: COTAS RESERVADAS dentro das vagas gratis — ate
    // 1/4 das vagas pros recem-publicados (<72h, mais novos primeiro,
    // desempate por menos impressoes) e ate 1/4 pras vagas restantes
    // pros menos expostos (menos impressoes primeiro). As cotas NAO se
    // aplicam quando nao ha grupo nessas condicoes no pool.
    $quota193 = max(1, (int)ceil($slots / 4));
    $fresh193 = array_values(array_filter($free, fn($g) => fair193_is_fresh($g)));
    usort($fresh193, fn($a, $b) => [strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')), (int)($a['impressions'] ?? 0)] <=> [strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? '')), (int)($b['impressions'] ?? 0)]);
    $low193 = $free;
    usort($low193, fn($a, $b) => [(int)($a['impressions'] ?? 0), strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''))] <=> [(int)($b['impressions'] ?? 0), strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''))]);
    $reserved193 = []; $reservedIds193 = [];
    foreach ($fresh193 as $g) { if (count($reserved193) >= $quota193) break; $reserved193[] = $g; $reservedIds193[(int)$g['id']] = true; }
    $lowPicked193 = 0;
    foreach ($low193 as $g) { if ($lowPicked193 >= $quota193 || count($reserved193) >= (int)ceil($slots / 2)) break; if (isset($reservedIds193[(int)$g['id']])) continue; $reserved193[] = $g; $reservedIds193[(int)$g['id']] = true; $lowPicked193++; }
    // Selecao gulosa com teto por categoria: variedade de verdade.
    // (As linhas das cotas entram depois, misturadas, fora do teto.)
    $fillSlots193 = $slots - count($reserved193);
    $cap = max(2, (int)ceil($slots / 3));
    $picked = []; $perCat = []; $deferred = [];
    foreach ($free as $g) {
        if (count($picked) >= $fillSlots193) break;
        if (isset($reservedIds193[(int)($g['id'] ?? 0)])) continue;
        $c = (string)($g['category'] ?? '');
        if (($perCat[$c] ?? 0) >= $cap) { $deferred[] = $g; continue; }
        $picked[] = $g; $perCat[$c] = ($perCat[$c] ?? 0) + 1;
    }
    foreach ($deferred as $g) { if (count($picked) >= $fillSlots193) break; $picked[] = $g; }
    // Se ainda faltar vaga (pool curto), completa com o que sobrou.
    if (count($picked) + count($reserved193) < $slots) {
        $used193 = array_flip(array_map(fn($g) => (int)$g['id'], array_merge($picked, $reserved193)));
        foreach ($free as $g) { if (count($picked) + count($reserved193) >= $slots) break; if (!isset($used193[(int)$g['id']])) { $picked[] = $g; $used193[(int)$g['id']] = true; } }
    }
    $picked = array_slice(fair193_interleave($picked, $reserved193), 0, $slots);
    return array_merge($paid, $picked);
}
function reco159_order(array $pool, array $prof, string $mode = 'category', string $q = ''): array {
    if (!$pool) return [];
    $paid = []; $free = [];
    foreach ($pool as $g) { if (is_highlight($g)) $paid[] = $g; else $free[] = $g; }
    $ql = mb_strtolower(trim($q));
    $tier = function (array $g) use ($ql): int {
        if ($ql === '') return 0;
        if (str_contains(mb_strtolower((string)($g['name'] ?? '')), $ql)) return 0;
        if (str_contains(mb_strtolower((string)($g['category'] ?? '')), $ql)) return 1;
        return 2;
    };
    // Pedido nº 193: mesma justica da selecao — deficit de impressoes
    // (mediana do pool) + frescor somam na ordenacao.
    $median193 = fair193_median_impressions($free);
    usort($free, function ($a, $b) use ($tier, $prof, $mode, $median193) {
        $t = $tier($a) <=> $tier($b);
        if ($t !== 0) return $t;
        $sa = reco159_score($a, $prof, $mode) + fair193_adjust($a, $median193);
        $sb = reco159_score($b, $prof, $mode) + fair193_adjust($b, $median193);
        return $sb <=> $sa;
    });
    // Pedido nº 193: posicoes RESERVADAS misturadas pros recem-
    // publicados (<72h) no comeco da lista — nos Recentes (modo
    // 'recent', pagina 1 tem 10) e nas categorias (modo 'category',
    // pagina 1 tem 20): os 3 mais novos entram nas posicoes 0, 4 e 8
    // dos gratis, garantindo que quem acabou de publicar aparece na
    // primeira pagina, misturado com os demais. Na BUSCA (modo
    // 'search') vale a relevancia do termo + o ajuste de justica,
    // sem reserva posicional. Pago nao entra aqui: a prioridade dele
    // e aplicada depois (nº 171 na categoria; carrossel na inicial).
    if (($mode === 'recent' || $mode === 'category') && $ql === '') {
        $fresh193 = array_values(array_filter($free, fn($g) => fair193_is_fresh($g)));
        if ($fresh193) {
            usort($fresh193, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
            $fresh193 = array_slice($fresh193, 0, 3);
            $freshIds193 = array_flip(array_map(fn($g) => (int)$g['id'], $fresh193));
            $free = array_values(array_filter($free, fn($g) => !isset($freshIds193[(int)$g['id']])));
            $free = fair193_interleave($free, $fresh193);
        }
    }
    // Pagos primeiro (regra do nº 4), na ordem de recomendacao entre eles.
    usort($paid, fn($a, $b) => reco159_score($b, $prof, $mode) <=> reco159_score($a, $prof, $mode));
    return array_merge($paid, $free);
}

function home_rotation_window(): int {
    return intdiv(time(), 600); // janelas de 10 minutos
}
function home_rotate_select(array $pool, int $limit, array $excludeFreeIds = []): array {
    if ($limit <= 0 || !$pool) return [];
    $window = home_rotation_window();
    $paid = []; $free = [];
    foreach ($pool as $g) {
        if (is_highlight($g)) { $paid[] = $g; continue; }
        if (in_array((int)($g['id'] ?? 0), $excludeFreeIds, true)) continue;
        $free[] = $g;
    }
    $paid = array_slice($paid, 0, $limit);
    $slots = $limit - count($paid);
    if ($slots <= 0 || !$free) return $paid;
    // Mais novos primeiro (reserva), pelo created_at real do cadastro.
    $newest = $free;
    usort($newest, fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $newestIds = array_map(fn($g) => (int)$g['id'], array_slice($newest, 0, 3));
    // Ordem rodada dentro de cada categoria: hash(janela:id).
    $key = fn($g) => hash('sha256', $window . ':' . (int)($g['id'] ?? 0));
    $buckets = [];
    foreach ($free as $g) $buckets[(string)($g['category'] ?? '')][] = $g;
    foreach ($buckets as &$bucket) usort($bucket, fn($a, $b) => strcmp($key($a), $key($b)));
    unset($bucket);
    // Ordem das categorias tambem gira por janela: hash(janela:categoria).
    $cats = array_keys($buckets);
    usort($cats, fn($a, $b) => strcmp(hash('sha256', $window . ':cat:' . $a), hash('sha256', $window . ':cat:' . $b)));
    // Round-robin entre categorias.
    $rotated = [];
    $remaining = true;
    while ($remaining) {
        $remaining = false;
        foreach ($cats as $c) {
            if (!empty($buckets[$c])) { $rotated[] = array_shift($buckets[$c]); $remaining = true; }
        }
    }
    // Reserva pros mais novos: entram nas posicoes 0, 4 e 8 da lista rodada.
    $newestRows = [];
    $rotated = array_values(array_filter($rotated, function ($g) use ($newestIds, &$newestRows) {
        if (in_array((int)$g['id'], $newestIds, true)) { $newestRows[(int)$g['id']] = $g; return false; }
        return true;
    }));
    $orderedNewest = [];
    foreach ($newestIds as $nid) if (isset($newestRows[$nid])) $orderedNewest[] = $newestRows[$nid];
    foreach ([8, 4, 0] as $pos) {
        if (!$orderedNewest) break;
        array_splice($rotated, min($pos, count($rotated)), 0, [array_pop($orderedNewest)]);
    }
    // Se sobrou algum mais novo (lista curta), ele vai pro comeco.
    if ($orderedNewest) $rotated = array_merge($orderedNewest, $rotated);
    return array_merge($paid, array_slice($rotated, 0, $slots));
}

// Pedido nº 30: tag NOVO nas primeiras 24 horas do grupo no ar (grátis ou pago).
function is_new_group(array $g): bool {
    if (empty($g['created_at'])) return false;
    $t = strtotime((string)$g['created_at']);
    return $t !== false && $t <= time() && (time() - $t) < 86400;
}
function new_badge(): string {
    return '<span class="badge-new">NOVO</span>';
}
// Pedido nº 4: ordenacao padrao das listas — quem PAGA vem sempre primeiro.
// Usar como prefixo de ORDER BY em busca, categoria, Em Alta, Recentes e relacionados.
function paid_first_order(string $then): string {
    $now = date('Y-m-d H:i:s');
    return "(highlight_until IS NOT NULL AND highlight_until > '$now') DESC, $then";
}

// Pedido nº 171 (2026-12-24): beneficio 'SEU GRUPO NO TOPO DA CATEGORIA'
// funcionando de verdade nas PAGINAS DE CATEGORIA. Garantia DURA e
// explicita, aplicada DEPOIS de qualquer ordenacao por recomendacao
// (reco159_order): dentro da categoria, todo grupo com destaque ATIVO
// (is_highlight) vem ANTES de todos os gratis, no topo da lista — a
// ordem relativa dentro de cada bloco (pagos / gratis) e preservada.
// O tratamento premium do pago vem do group_card() (moldura dourada,
// selo PREMIUM e botao dourado), igual ao restante do site.
// NAO muda a regra do nº 143: na INICIAL o pago segue SO no carrossel
// Premium (fora de Em Alta/Recentes) — categoria e outra superficie.
function category_paid_first_171(array $rows, string $cat = ''): array {
    // Pedido nº 226 (2026-12-24, CORRECAO do nº 171): o topo da categoria
    // e SO dos Premium DAQUELA categoria. Pago de outra categoria (campo
    // category diferente) NAO entra no bloco do topo de jeito nenhum; e
    // pago cujo nome/descricao e claramente de OUTRO tema (ex.: grupo de
    // achadinhos/ofertas cadastrado em Figurinhas) tambem nao ocupa o
    // topo: ele cai pro FIM da lista da categoria (segue alcancavel,
    // regra do nº 146), depois de todos os gratis da categoria. A
    // vantagem do pago vale DENTRO da categoria/tema dele.
    $paid = []; $free = []; $fora226 = [];
    foreach ($rows as $g) {
        if (!is_highlight($g)) { $free[] = $g; continue; }
        if ($cat !== '' && $cat !== 'Adulto 18+' && (string)($g['category'] ?? '') !== $cat) { $fora226[] = $g; continue; }
        if ($cat !== '' && !paid_theme_match_226($g, $cat)) { $fora226[] = $g; continue; }
        $paid[] = $g;
    }
    return array_merge($paid, $free, $fora226);
}

// Pedido nº 226: o tema REAL do grupo (nome + descricao) combina com a
// categoria? Devolve true quando: (a) o texto menciona a propria
// categoria/tema; ou (b) nao ha sinal claro de outro tema (beneficio da
// duvida — grupo legitimo de nome generico NAO perde o topo). Devolve
// false SO no desencontro CLARO: texto sem nenhum sinal do tema da
// categoria E com sinal forte de um tema especifico diferente.
function paid_theme_match_226(array $g, string $cat): bool {
    // Categorias genericas nao tem tema proprio verificavel no texto.
    if (in_array($cat, ['Outros', 'Cidades', 'Divulgação', 'Links', 'Redes Sociais', 'Adulto 18+'], true)) return true;
    $norm = function (string $s): string {
        $s = mb_strtolower($s);
        $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
        return $s;
    };
    $text = $norm((string)($g['name'] ?? '') . ' ' . (string)($g['description'] ?? ''));
    if (trim($text) === '') return true;
    // Sinais do PROPRIO tema (radicais, sem acento).
    $ownMap226 = [
        'Figurinhas' => ['figurinha', 'sticker'],
        'Amizade' => ['amizade', 'amigos', 'amizades'],
        'Namoro' => ['namoro', 'namorar', 'relacionamento', 'solteiro'],
        'Vagas de Emprego' => ['vaga', 'emprego', 'trabalho', 'curriculo'],
        'Promoções e Cupons' => ['promoc', 'cupom', 'cupons', 'desconto', 'oferta'],
        'Achadinhos' => ['achad', 'oferta', 'promoc', 'desconto', 'cupom', 'garimp'],
        'Vendas' => ['venda', 'vendendo', 'compre', 'loja', 'catalogo'],
        'Esportes' => ['esporte', 'esport'],
        'Futebol' => ['futebol', 'fut ', 'campeonato', 'torcida'],
        'Jogos' => ['jogo', 'jogos', 'game', 'gamer', 'jogando'],
        'Tecnologia' => ['tecnologia', 'tech', 'informatica', 'celular', 'computador'],
        'Música' => ['musica', 'music', 'sertanejo', 'funk', 'rock', 'mpb'],
        'Filmes e Séries' => ['filme', 'serie', 'cinema', 'netflix', 'anime'],
        'Educação e Cursos' => ['curso', 'educacao', 'estudo', 'aula', 'concurso'],
        'Academia e Fitness' => ['academia', 'fitness', 'treino', 'musculacao', 'crossfit'],
        'Desenhos' => ['desenho', 'anime', 'cartoon'],
        'Memes e Zoeira' => ['meme', 'zoeira', 'humor', 'engraçad', 'engracad'],
        'Carros e Motos' => ['carro', 'moto', 'veiculo'],
        'Concursos' => ['concurso', 'aprovacao', 'estudo'],
        'Emagrecimento' => ['emagrec', 'dieta', 'perder peso', 'fitness'],
        'Eventos' => ['evento', 'festa', 'show'],
        'Frases e Mensagens' => ['frase', 'mensagen', 'bom dia', 'boa noite'],
        'Imobiliária' => ['imovel', 'imobili', 'aluguel', 'apartamento', 'casa para'],
        'Investimentos' => ['investiment', 'cripto', 'bolsa de valores', 'trader', 'renda'],
        'Moda e Beleza' => ['moda', 'beleza', 'maquiagem', 'roupa', 'cabelo'],
        'Negócios' => ['negocio', 'empreend', 'empresa', 'marketing'],
        'Notícias' => ['noticia', 'jornal', 'informacao'],
        'Pets e Animais' => ['pet', 'cachorro', 'gato', 'animal', 'animais'],
        'Política' => ['politica', 'eleicao', 'governo'],
        'Receitas' => ['receita', 'culinaria', 'cozinha', 'bolo'],
        'Religião' => ['deus', 'igreja', 'biblia', 'evangel', 'fe '],
        'TV' => ['tv', 'televisao', 'novela'],
        'Viagem e Turismo' => ['viagem', 'turismo', 'viajar', 'passagem'],
        'Vídeos' => ['video'],
        'Ganhar Dinheiro' => ['ganhar dinheiro', 'renda extra', 'dinheiro', 'renda'],
    ];
    $own226 = $ownMap226[$cat] ?? [rtrim($norm($cat), 's')];
    foreach ($own226 as $kw226) { if (str_contains($text, $kw226)) return true; }
    // Sinais FORTES de outro tema especifico (so contam se o tema da
    // propria categoria nao apareceu em lugar nenhum, checado acima).
    $otherMap226 = [
        'achad' => 'Achadinhos', 'garimp' => 'Achadinhos',
        'figurinha' => 'Figurinhas', 'sticker' => 'Figurinhas',
        'cupom' => 'Promoções e Cupons',
        'namoro' => 'Namoro', 'namorar' => 'Namoro',
        'futebol' => 'Futebol',
        'academia' => 'Academia e Fitness', 'musculacao' => 'Academia e Fitness',
        'receita de' => 'Receitas', 'culinaria' => 'Receitas',
        'imobili' => 'Imobiliária', 'apartamento' => 'Imobiliária',
        'cripto' => 'Investimentos', 'renda extra' => 'Ganhar Dinheiro',
        'emprego' => 'Vagas de Emprego', 'vagas de' => 'Vagas de Emprego',
        'anime' => 'Filmes e Séries', 'netflix' => 'Filmes e Séries',
        'sertanejo' => 'Música',
        'concurso publico' => 'Concursos',
    ];
    foreach ($otherMap226 as $kw226 => $dono226) {
        if ($dono226 !== $cat && str_contains($text, $kw226)) return false;
    }
    return true;
}

// Pedido nº 184 (2026-12-24): beneficio do destaque nos 'GRUPOS
// RELACIONADOS' da pagina do grupo. Garantia DURA e explicita, aplicada
// DEPOIS de toda a selecao dos relacionados (recomendacao do nº 159 da
// mesma categoria + complemento de outras categorias quando a categoria
// tem poucos grupos): todo grupo com destaque ATIVO (Premium/VIP,
// is_highlight) vem ANTES de todos os gratis, no TOPO da lista de
// relacionados — inclusive o pago que entrou pelo COMPLEMENTO de outra
// categoria, que antes ficava no fim da lista, depois dos gratis da
// mesma categoria. A ordem relativa dentro de cada bloco (pagos /
// gratis) e preservada: entre os pagos vale a ordem recebida (pagos
// primeiro na consulta, por cliques) e entre os gratis vale a ordem
// normal do algoritmo de recomendacao (nº 159). O selo PREMIUM do pago
// vem do group_card() (moldura dourada, selo PREMIUM e botao dourado),
// igual ao restante do site.
function related_paid_first_184(array $rows): array {
    $paid = []; $free = [];
    foreach ($rows as $g) { if (is_highlight($g)) $paid[] = $g; else $free[] = $g; }
    return array_merge($paid, $free);
}

// Pedido nº 200 (2026-12-24): beneficio 'TOPO DA BUSCA' funcionando de
// verdade nos RESULTADOS DA BUSCA. Garantia DURA e explicita, aplicada
// DEPOIS de qualquer ordenacao por recomendacao (reco159_order): quando
// a pessoa pesquisa um termo, todo grupo que casa com a busca E tem
// destaque ATIVO (Premium, is_highlight) vem ANTES de todos os gratis,
// no TOPO dos resultados — o primeiro resultado e Premium quando existe
// pago combinando com a busca (ex.: pesquisou 'amizade' e ha grupo de
// amizade pago, ele abre a lista). Todos os pagos daquela busca ficam
// no topo, com o selo PREMIUM do group_card() (moldura dourada, selo e
// botao dourado), e depois vem os gratis. A ordem relativa dentro de
// cada bloco (pagos / gratis) e preservada: entre os pagos vale a
// ordem recebida e entre os gratis vale a ordem normal da busca.
// E a mesma vantagem ja valendo no carrossel Premium, no topo da
// categoria (nº 171) e nos relacionados (nº 184), agora na busca.
function search_paid_first_200(array $rows, string $q = ''): array {
    // Pedido nº 226 (2026-12-24, CORRECAO do nº 200): na BUSCA, pago
    // primeiro SOMENTE entre os resultados que combinam com a busca.
    // Pago que nao combina com o termo (nome/descricao/categoria sem o
    // termo) NAO ocupa o topo: cai pro FIM dos resultados, depois dos
    // gratis que combinam. Sem termo informado, vale a regra antiga.
    $paid = []; $free = []; $fora226 = [];
    $ql226 = mb_strtolower(trim($q));
    foreach ($rows as $g) {
        if (!is_highlight($g)) { $free[] = $g; continue; }
        if ($ql226 !== '') {
            $hay226 = mb_strtolower((string)($g['name'] ?? '') . ' ' . (string)($g['description'] ?? '') . ' ' . (string)($g['category'] ?? ''));
            if (!str_contains($hay226, $ql226)) { $fora226[] = $g; continue; }
        }
        $paid[] = $g;
    }
    return array_merge($paid, $free, $fora226);
}

// ---------- Pedido nº 172 (2026-12-24): beneficio 'SEU GRUPO DIVULGADO
// NO FACEBOOK' — listar E cumprir. Como os destacados entram na fila:
// 1) Quando um plano de destaque e ATIVADO (activate_paid_period, caminho
//    normal ou expressa sobre destaque ativo), o grupo entra na hora na
//    tabela facebook_promo_queue com status 'pending' (1 linha por grupo
//    + vencimento do destaque: renovar com NOVO vencimento reenfileira;
//    o mesmo vencimento nunca duplica).
// 2) A sincronizacao fb_promo_sync_172() roda no cron e no ciclo da
//    Central Autonoma: enfileira TODO grupo aprovado com destaque ATIVO
//    que ainda nao esteja na fila daquele vencimento (rede de seguranca
//    pra qualquer ativacao que tenha escapado) e marca 'expired' o
//    pendente cujo destaque ja venceu (promessa nao fica pendurada).
// 3) A frente de postagens da pagina Ache Grupos no Facebook consome a
//    fila pela funcao fb_promo_pending_172() / pagina interna do admin:
//    pega os 'pending' mais antigos primeiro, publica UM post por grupo
//    com a FOTO do grupo e o LINK DA PAGINA DO GRUPO NO SITE
//    (group_url) e baixa a linha com fb_promo_mark_posted_172()
//    (status 'posted' + post_url), pra nunca postar o mesmo destaque 2x.
// Fora da fila: grupo adulto 18+ (o Facebook nao aceita), grupo nao
// aprovado e grupo com link quebrado — esses nao sao prometidos la.
function fb_promo_table_172(): void {
    static $done = false; if ($done) return; $done = true;
    try {
        $ai = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        db()->exec("CREATE TABLE IF NOT EXISTS facebook_promo_queue (
            id $ai, group_id INTEGER NOT NULL DEFAULT 0,
            highlight_until TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            posted_at TEXT DEFAULT NULL, post_url TEXT DEFAULT '')");
        try { db()->exec("CREATE UNIQUE INDEX idx_fb172_group_until ON facebook_promo_queue(group_id, highlight_until)"); } catch (Throwable $e) {}
    } catch (Throwable $e) { /* a fila nunca derruba o site */ }
}
function fb_promo_eligible_172(array $g): bool {
    return ($g['status'] ?? '') === 'approved' && is_highlight($g)
        && empty($g['is_adult']) && (($g['link_status'] ?? '') !== 'broken');
}
function fb_promo_enqueue_172(int $groupId): bool {
    fb_promo_table_172();
    try {
        $st = db()->prepare("SELECT * FROM groups_whats WHERE id = ?"); $st->execute([$groupId]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g || !fb_promo_eligible_172($g)) return false;
        $until = (string)$g['highlight_until'];
        $chk = db()->prepare("SELECT id FROM facebook_promo_queue WHERE group_id = ? AND highlight_until = ? LIMIT 1");
        $chk->execute([$groupId, $until]);
        if ($chk->fetchColumn()) return true; // ja esta na fila (ou ja postado) neste vencimento
        db()->prepare("INSERT INTO facebook_promo_queue (group_id, highlight_until, status, queued_at) VALUES (?,?, 'pending', ?)")
            ->execute([$groupId, $until, date('Y-m-d H:i:s')]);
        return true;
    } catch (Throwable $e) { return false; }
}
function fb_promo_sync_172(int $limit = 100): int {
    fb_promo_table_172(); $n = 0;
    try {
        $st = db()->prepare("SELECT id FROM groups_whats WHERE status='approved' AND highlight_until IS NOT NULL AND highlight_until > ? AND (is_adult IS NULL OR is_adult = 0) AND (link_status IS NULL OR link_status != 'broken') ORDER BY highlight_until ASC LIMIT " . (int)$limit);
        $st->execute([date('Y-m-d H:i:s')]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if (fb_promo_enqueue_172((int)$r['id'])) $n++; }
        db()->prepare("UPDATE facebook_promo_queue SET status='expired' WHERE status='pending' AND (highlight_until IS NULL OR highlight_until <= ?)")->execute([date('Y-m-d H:i:s')]);
    } catch (Throwable $e) { autonomia_log('fb172_sync_falhou', $e->getMessage()); }
    return $n;
}
function fb_promo_pending_172(int $limit = 50): array {
    fb_promo_table_172();
    try {
        $st = db()->prepare("SELECT q.id AS queue_id, q.group_id, q.highlight_until, q.queued_at, g.name, g.category, g.photo_url, g.description FROM facebook_promo_queue q JOIN groups_whats g ON g.id = q.group_id WHERE q.status='pending' ORDER BY q.queued_at ASC, q.id ASC LIMIT " . (int)$limit);
        $st->execute(); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['site_url'] = group_url($r); } unset($r);
        return $rows;
    } catch (Throwable $e) { return []; }
}
function fb_promo_mark_posted_172(int $queueId, string $postUrl = ''): bool {
    fb_promo_table_172();
    try {
        db()->prepare("UPDATE facebook_promo_queue SET status='posted', posted_at = ?, post_url = ? WHERE id = ? AND status='pending'")
            ->execute([date('Y-m-d H:i:s'), mb_substr($postUrl, 0, 500), $queueId]);
        return true;
    } catch (Throwable $e) { return false; }
}

// Pedido nº 4: cartao DIFERENTE por plano.
// PAGO (destaque ativo): cartao MAIOR, mostrando a foto do grupo na lista, com selo
// dourado de Destaque + selo de Verificado.
// GRATIS: cartao simples/compacto, sem banner na lista e sem nenhum selo.
// Pedido nº 31 (SUBSTITUI o formato de lista do nº 20): grade lado a lado,
// foto REDONDA em cima e quadradinho de informacoes embaixo (nome, cliques,
// botao Entrar no fim). O nº 20 segue valendo na PAGINA do grupo (foto e
// botao grandes) e no destaque MAIOR de quem paga (ver group_card).
/* Pedido nº 47 (refina o nº 39): resumo do cartao BEM CURTINHO — umas 5 palavrinhas so (ex.: 'Ofertas e cupons da Shopee'), nao um texto de 2 linhas. Pega o comeco da descricao cadastrada (primeira frase/trecho ate virgula ou ponto) e corta em no maximo 5 palavras, sem reticencias. Sem descricao aproveitavel, cai pra uma frase curta da categoria, tambem cortada em 5 palavras. A descricao completa segue na PAGINA do grupo; aqui e so o resuminho do cartao. */ function card_summary(array $g): string { $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($g['description'] ?? '')))); if (mb_strlen($s) >= 10) { $parts = preg_split('/[.!?,;:]/u', $s); $first = trim((string)($parts[0] ?? $s)); if (mb_strlen($first) >= 4) $s = $first; } if (mb_strlen($s) < 10) { $cat = trim((string)($g['category'] ?? '')); $s = $cat !== '' ? 'Grupo de ' . $cat . ' no WhatsApp' : 'Grupo no WhatsApp'; } $words = preg_split('/\s+/u', trim($s)); if (count($words) > 5) $words = array_slice($words, 0, 5); return rtrim(implode(' ', $words), ' .,;:!?'); }  function group_card(array $g, string $origin = 'inicial'): string {
    // Pedido nº 39 (refina o nº 31): cartao ORGANIZADO em GRADE UNIFORME — todos os cartoes do mesmo tamanho, um do lado do outro (2 colunas no celular, 3 no tablet, 4 no desktop), HTML bem formado e composicao FECHADA, nada alem disto: FOTO REDONDA, NOME do grupo, RESUMINHO de ate 2 linhas, CLIQUES e o botao ENTRAR NO GRUPO (sempre no fim do cartao, alinhado pelo margin-top:auto da caixa de informacoes). SAIU do cartao: o selo "Link funcionando" (o status do link continua existindo por dentro e na PAGINA do grupo), a categoria e os selos de Verificado/VIP em linha. Pedido nº 41 (REVERTE a troca do nº 38): o contador do CARTAO mostra CLIQUES (quantas pessoas clicaram pra entrar no grupo), NAO visualizacoes; a PAGINA do grupo mantem os dois contadores. Quem paga mantem SO a moldura e o botao dourados e a fitinha VIP/NOVO SOBRE a foto (nº 20/30/38), sem ocupar 2 colunas — era isso, somado ao HTML malformado, que desorganizava a grade. — FOTO REDONDA do grupo em
    //  
    //  
    //  
    //  
    //  
    //  
    $photo = public_photo($g) ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    $paid = is_highlight($g);
    $isNew = is_new_group($g);
    // Pedido nº 43: foto e textos deixam de ser links proprios — quem leva
    // pra pagina do grupo e o LINK ESTICADO (.card-link::after cobre o
    // cartao inteiro), assim QUALQUER toque no cartao abre o grupo.
    // Pedido nº 132 (item 3): no cartao pago NAO existe mais nome VIP —
    // o unico selo do pago e o Premium amarelo (premium_badge(), na caixa
    // de informacoes logo abaixo). A fitinha "VIP" sobre a foto saiu.
    $img = '<span class="card-round"><img class="card-round-img" width="96" height="96" loading="lazy" decoding="async" src="' . e($photo) . '" alt="Foto do grupo de WhatsApp ' . e($g['name']) . '">'
        . ($isNew ? '<span class="new-ribbon new-ribbon-round">NOVO</span>' : '') . '</span>';
    // Pedido nº 137 (2026-12-23, CORRECAO do nº 136): o contador do CARTAO mostra SO o olhinho com o total de IMPRESSOES reais do grupo (impressions, cada exibicao do cartao nas listas, contadas por record_impressions — que ja inclui a exibicao atual). VISUALIZACOES e CLIQUES NAO aparecem no cartao: ficam DENTRO da pagina do grupo (os dois contadores la) e seguem no Meu Painel e nas Analises/admin, sem mudanca.
    // Pedido nº 168: cartao publico sem rotulo — so o olhinho + o numero.
    $stats = '<p class="meta card-stats">' . icon_svg('eye') . ' <strong>' . number_format((int)($g['impressions'] ?? 0), 0, ',', '.') . '</strong></p>';
    // Pedido nº 43: CARTAO INTEIRO CLICAVEL. O .card-link e um link so,
    // com ::after cobrindo todo o <article> (stretched link): clicar na
    // foto, no nome, no resuminho, nos cliques ou em qualquer area vazia
    // do cartao vai pra PAGINA DO GRUPO. Unica excecao: o botao ENTRAR,
    // que fica ACIMA da camada (position:relative;z-index:2 no CSS) e
    // continua indo direto pro convite do WhatsApp (?p=entrar).
    return '<article class="card card-v3 card-clickable' . ($paid ? ' card-premium' : '') . '">'
        . '<a class="card-link" href="' . e(group_url($g)) . '" aria-label="Ver grupo ' . e($g['name']) . '"></a>' . $img
        . '<div class="card-info-box"><div class="card-main"><div class="card-info"><h3>' . e($g['name']) . '</h3>'
        . ($paid ? '<p class="card-premium-row">' . premium_badge() . '</p>' : '')
        . '<p class="card-summary">' . e(card_summary($g)) . '</p>' . $stats . '</div></div>'
        . '<a class="btn-join-card' . ($paid ? ' btn-join-premium' : '') . '" href="' . e(site_base()) . '/?p=entrar&id=' . (int)$g['id'] . '&origem=' . urlencode($origin) . '" rel="nofollow">Entrar no grupo</a></div></article>';
}


// Pedido nº 133: CARTAO PREMIUM da inicial no design APROVADO v4
// (mockup secao-premium-carrossel-achegrupo-mockup-v4.webp): cartao
// creme clarinho, borda dourada FINA e refinada, brilho dourado suave
// num canto, sombra quente discreta, FOTO REDONDA com ANEL DOURADO,
// selo PREMIUM dourado pequeno (so ele, sem VIP), nome em letra
// elegante (serifada), resumo curto um pouco maior que o do cartao
// comum, impressoes (olhinho, pedido nº 137) e o botao verde
// "Entrar no grupo" ocupando a base.
// O cartao inteiro segue clicavel pra pagina do grupo (link esticado),
// com o botao Entrar acima da camada, indo direto pro convite.
function premium_summary(array $g): string {
    $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($g['description'] ?? ''))));
    if (mb_strlen($s) >= 10) {
        $parts = preg_split('/[.!?]/u', $s);
        $first = trim((string)($parts[0] ?? $s));
        if (mb_strlen($first) >= 4) $s = $first;
    }
    if (mb_strlen($s) < 10) {
        $cat = trim((string)($g['category'] ?? ''));
        $s = $cat !== '' ? 'Grupo de ' . $cat . ' no WhatsApp' : 'Grupo no WhatsApp';
    }
    $words = preg_split('/\s+/u', trim($s));
    if (count($words) > 12) $words = array_slice($words, 0, 12);
    return rtrim(implode(' ', $words), ' .,;:!?');
}
// Pedido nº 169 (2026-12-24): grupo de TESTE nunca entra no carrossel Premium.
function is_test_group169(array $g): bool {
    $name = mb_strtolower(trim((string)($g['name'] ?? '')));
    if ($name === '') return false;
    if (preg_match('/\b127\s?[abc]\b/u', $name)) return true;
    if (preg_match('/\b(teste|testes|test|testing)\b/u', $name)) return true;
    if (str_contains($name, 'grupo teste')) return true;
    return false;
}
function premium_house_card169(): string {
    $photo = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="62" font-size="38" text-anchor="middle" fill="#fff" font-family="sans-serif">+</text></svg>');
    return '<article class="pcard pcard-house169">'
        . '<span class="pcard-badge-top">' . premium_badge() . '</span>'
        . '<div class="pcard-top"><span class="pcard-photo"><img width="96" height="96" loading="lazy" decoding="async" src="' . e($photo) . '" alt="Seu grupo em destaque Premium"></span>'
        . '<div class="pcard-head">'
        . '<h3 class="pcard-name">Seu grupo aqui</h3>'
        . '<p class="pcard-summary">Destaque seu grupo neste espaço Premium e apareça primeiro pra quem procura grupos como o seu.</p></div></div>'
        . '<div class="pcard-foot pcard-house-foot174">'
        . '<a class="pcard-join pcard-house-join174" href="' . e(site_base()) . '/?p=planos">' . icon_svg('message') . ' Destacar meu grupo</a></div></article>';
}
function premium_card(array $g): string {
    $photo = public_photo($g) ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    $desc162 = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($g['description'] ?? ''))));
    if (mb_strlen($desc162) < 3) {
        $cat162 = trim((string)($g['category'] ?? ''));
            $desc162 = $cat162 !== '' ? 'Grupo de ' . $cat162 . ' no WhatsApp' : 'Grupo no WhatsApp';
        }
        return '<article class="pcard card-clickable">'
            . '<a class="card-link" href="' . e(group_url($g)) . '" aria-label="Ver grupo ' . e($g['name']) . '"></a>'
            . '<span class="pcard-badge-top">' . premium_badge() . '</span>'
            . '<div class="pcard-top"><span class="pcard-photo"><img width="96" height="96" loading="lazy" decoding="async" src="' . e($photo) . '" alt="Foto do grupo de WhatsApp ' . e($g['name']) . '"></span>'
        . '<div class="pcard-head">'
        . '<h3 class="pcard-name">' . e($g['name']) . '</h3>'
        . '<p class="pcard-summary">' . e($desc162) . '</p></div></div>'
        . '<div class="pcard-foot"><span class="pcard-clicks">' . icon_svg('eye') . ' ' . number_format((int)($g['impressions'] ?? 0), 0, ',', '.') . '</span>'
        . '<a class="pcard-join" href="' . e(site_base()) . '/?p=entrar&id=' . (int)$g['id'] . '&origem=premium" rel="nofollow">' . icon_svg('message') . ' Entrar no grupo</a></div></article>';
}

// Pedido nº 4: estatisticas do painel por plano.
// GRATIS = basicas (cliques, status do link, plano). PAGO = completas:
// cliques, votos da comunidade no link, ultima verificacao, publicado em,
// destaque ate/quando vence e prioridade de revalidacao (6h contra 24h).
// Pedido nº 11: caixa de acoes do grupo EXPIRADO no painel do anunciante.
// Duas opcoes bem visiveis, com esses nomes, pro dono reativar quando quiser
// pagando com Pix no checkout proprio do site (pedido nº 109, ativacao
// automatica, sem atendimento):
// - "Prolongar": prorrogacao expressa de +24h por R$ 2,90 (pedido nº 8);
// - "Fazer upgrade": plano de destaque de 7, 20 ou 30 dias.
function expired_panel_actions_html(array $g): string {
    // Pedido nº 130: caixa do grupo expirado no painel SEM beneficios
    // repetidos (a caixa 'Por que destacar' e unica, no fim da lista) e
    // SEM formulario/seletor de pagamento dentro do painel: reativar e
    // pelo botao 'Fazer upgrade' do cartao, que leva pra pagina de
    // planos/checkout.
    $expAt = group_expired_at($g);
    $when = $expAt !== null ? ' em ' . date('d/m/Y H:i', $expAt) : '';
    return '<div class="expired-box"><strong>' . icon_svg('ban') . ' Grupo fora do destaque' . $when . '</strong>'
        . '<br>Ele saiu da página inicial, do feed de grupos, das categorias e da busca, mas <strong>continua aqui no seu painel</strong>, com os <strong>' . (int)$g['clicks'] . ' clique(s)</strong> que já recebeu. Nada foi apagado do seu cadastro.'
        . '<br><span class="meta">Pra voltar ao ar, use o botão <strong>Fazer upgrade</strong> deste cartão e escolha o plano na página de planos.</span>'
        . '</div>';
}
function panel_stats_html(array $g): string {
    // Pedido nº 20: o painel mostra tambem as visualizacoes da pagina do grupo.
    $basic = 'Impressões: ' . number_format((int)($g['impressions'] ?? 0), 0, ',', '.') . ' · Visualizações: ' . number_format((int)($g['views'] ?? 0), 0, ',', '.') . ' · Cliques: ' . (int)$g['clicks'];
    if (!is_highlight($g)) {
        return '<span class="meta">' . $basic . ' · Estatísticas básicas (plano grátis)</span>';
    }
    $checked = !empty($g['link_checked_at']) ? date('d/m/Y H:i', strtotime($g['link_checked_at'])) : 'ainda não verificado';
    $created = !empty($g['created_at']) ? date('d/m/Y', strtotime($g['created_at'])) : '—';
    $until = date('d/m/Y H:i', strtotime($g['highlight_until']));
    $daysLeft = max(0, (int)ceil((strtotime($g['highlight_until']) - time()) / 86400));
    return '<span class="meta stats-full"><strong>Estatísticas completas (Destaque):</strong> '
        . $basic
        . ' · Avisos “link não funcionou”: ' . (int)($g['link_reports_broken'] ?? 0)
        . ' · Confirmações “link funcionando”: ' . (int)($g['link_reports_ok'] ?? 0)
        . '<br>Publicado em ' . $created . ' · Última verificação do link: ' . $checked
        . ' · Revalidação prioritária (a cada 6h; grátis é a cada 24h)'
        . '<br>Destaque até ' . $until . ' (' . $daysLeft . ' dia(s) restante(s))</span>';
}
