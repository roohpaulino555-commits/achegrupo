<?php
declare(strict_types=1);

function cfg(): array {
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/config.php';
        $c = file_exists($f) ? require $f : require __DIR__ . '/config.example.php';
    }
    return $c;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = cfg();
    if (!empty($c['db_name'])) {
        $dsn = "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } else {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $pdo = new PDO('sqlite:' . $dir . '/achegrupo.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $ai = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id $ai, name TEXT NOT NULL, email TEXT UNIQUE NOT NULL,
        pass_hash TEXT NOT NULL, is_admin INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS groups_whats (
        id $ai, user_id INTEGER NOT NULL, name TEXT NOT NULL,
        category TEXT NOT NULL, description TEXT NOT NULL, invite_url TEXT NOT NULL,
        photo_url TEXT DEFAULT '', is_adult INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending', block_reason TEXT DEFAULT '',
        clicks INTEGER NOT NULL DEFAULT 0, highlight_until TEXT DEFAULT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
        id $ai, group_id INTEGER NOT NULL, reason TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS payments (
        id $ai, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
        plan_days INTEGER NOT NULL, amount REAL NOT NULL, mp_preference_id TEXT DEFAULT '',
        mp_payment_id TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, paid_at TEXT DEFAULT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS analytics (
        day TEXT NOT NULL, kind TEXT NOT NULL, total INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (day, kind))");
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
    // Migracao pedido nº 5: gratis so por 1 dia (24h) a partir da aprovacao.
    ensure_column($pdo, 'groups_whats', 'free_expires_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'free_warned_at', "TEXT DEFAULT NULL");
    ensure_column($pdo, 'groups_whats', 'free_expired_notified_at', "TEXT DEFAULT NULL");
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $pdo->exec("UPDATE groups_whats SET free_expires_at = DATE_ADD(created_at, INTERVAL 1 DAY) WHERE free_expires_at IS NULL AND status='approved'");
        } else {
            $pdo->exec("UPDATE groups_whats SET free_expires_at = datetime(created_at, '+1 day') WHERE free_expires_at IS NULL AND status='approved'");
        }
    } catch (Throwable $e) { /* backfill tenta de novo na proxima carga */ }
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
    if ($httpCode === 404 || $httpCode === 410) return 'broken';
    if (!is_string($html) || $html === '') return 'unknown';
    $low = mb_strtolower($html);
    $brokenPhrases = ["doesn't exist", 'does not exist', 'link was reset', 'link has expired', 'invite link expired',
        'no longer valid', 'group is full', 'this group is full', 'não existe', 'nao existe', 'link redefinido',
        'link expirado', 'convite expirado', 'grupo lotado', 'grupo está cheio', 'grupo esta cheio'];
    foreach ($brokenPhrases as $ph) if (str_contains($low, $ph)) return 'broken';
    if ($httpCode >= 200 && $httpCode < 400) {
        if (str_contains($low, 'og:title') || str_contains($low, 'chat.whatsapp.com') || str_contains($low, 'whatsapp group invite') || str_contains($low, 'convite')) return 'ok';
        return 'ok';
    }
    return 'unknown';
}

// Busca a pagina do convite uma vez e devolve [veredito, nome, foto].
function probe_invite(string $url): array {
    $name = ''; $photo = ''; $verdict = 'unknown';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (compatible; AcheGrupo/1.0)']);
        $html = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_string($html) && $html !== '') {
            if (preg_match('/property="og:title"\s+content="([^"]+)"/i', $html, $m)) $name = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (preg_match('/property="og:image"\s+content="([^"]+)"/i', $html, $m)) $photo = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $name = trim(str_replace(['| WhatsApp', 'WhatsApp'], '', $name));
            if ($photo && !preg_match('#^https://#', $photo)) $photo = '';
        }
        $verdict = classify_invite_html(is_string($html) ? $html : '', $code);
    }
    return ['verdict' => $verdict, 'name' => $name, 'photo_url' => $photo];
}

// Etapa 1: valida o link e busca nome/foto do grupo na pagina oficial do convite.
function fetch_invite_meta(string $url): array {
    $url = trim($url);
    if (!preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9]{10,}$#', $url)) {
        return ['ok' => false, 'error' => 'Link de convite inválido: use o link oficial chat.whatsapp.com do grupo.'];
    }
    $probe = probe_invite($url);
    if ($probe['verdict'] === 'broken') {
        return ['ok' => false, 'error' => 'Este link de convite não está funcionando (revogado, expirado ou grupo lotado). Gere um link novo no WhatsApp e tente de novo.'];
    }
    return ['ok' => true, 'name' => $probe['name'], 'photo_url' => $probe['photo_url'],
        'link_status' => $probe['verdict'] === 'ok' ? 'ok' : 'unknown'];
}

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
    $panelUrl = (cfg()['site_url'] ?? 'https://achegrupo.store') . '/?p=painel';
    if ($source === 'visitante') {
        $title = 'Um visitante avisou: o link do seu grupo não funcionou';
        $body = "Um visitante do AcheGrupo marcou \"o link não funcionou\" no grupo \"{$g['name']}\". "
            . 'Confira o link de convite: se ele não estiver funcionando, gere um link de convite novo no WhatsApp e atualize sem custo no seu painel — o selo volta pra "Link funcionando" sozinho depois da validação.';
    } else {
        $title = 'O link do seu grupo caiu no AcheGrupo';
        $body = "Detectamos que o link de convite do grupo \"{$g['name']}\" não está funcionando (revogado, expirado ou grupo lotado) e o grupo saiu das listas do AcheGrupo. "
            . 'Gere um link de convite novo no WhatsApp e atualize sem custo no seu painel — o selo volta pra "Link funcionando" sozinho depois da validação.';
    }
    db()->prepare("INSERT INTO notifications (user_id, group_id, type, source, title, body) VALUES (?,?, 'link_broken', ?, ?, ?)")
        ->execute([(int)$owner['id'], $gid, $source, $title, $body]);
    notify_email($owner['email'], $title,
        "Olá, {$owner['name']}!\n\n{$body}\n\nAtualize aqui: {$panelUrl}\n");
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

// Pedido nº 2: revalida UM grupo agora e grava o resultado.
// Transicao pra quebrado zera os votos "ok", marca desde quando caiu e
// notifica o anunciante (pedido nº 3: painel + e-mail, uma vez por queda).
function revalidate_group_link(array $g, bool $notifyOwner = true): string {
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
        if ($notifyOwner) notify_owner_link_broken($g, 'revalidacao');
        return 'broken';
    }
    db()->prepare("UPDATE groups_whats SET link_status='ok', link_checked_at=?, link_down_since=NULL, link_reports_broken=0 WHERE id=?")
        ->execute([$now, (int)$g['id']]);
    resolve_link_notifications((int)$g['id']); // pedido nº 3: selo voltou, baixa a notificacao sozinha
    return 'ok';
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
    if ($status === 'ok') return '<span class="badge-link badge-link-ok">✓ Link funcionando</span>' . $when;
    if ($status === 'broken') return '<span class="badge-link badge-link-broken">✕ Link não está funcionando</span>' . $when;
    return '<span class="badge-link badge-link-unknown">Link ainda não verificado</span>' . $when;
}

// Upload de imagem: valida, recorta (banner 2:1 / foto quadrada) e otimiza. Retorna caminho relativo ou erro.
function process_image_upload(array $file, string $kind): array {
    $max = $kind === 'banner' ? 10 * 1024 * 1024 : 5 * 1024 * 1024;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => 'Falha no envio da imagem. Tente de novo.'];
    if (($file['size'] ?? 0) > $max) return ['ok' => false, 'error' => 'Imagem grande demais (máximo ' . ($kind === 'banner' ? '10' : '5') . ' MB).'];
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return ['ok' => false, 'error' => 'Arquivo inválido: envie uma imagem JPG, PNG ou WebP.'];
    }
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = $kind . '-' . bin2hex(random_bytes(8)) . '.jpg';
    $dest = $dir . '/' . $name;
    $saved = false;
    if (extension_loaded('gd')) {
        $src = null;
        if ($info[2] === IMAGETYPE_JPEG) $src = @imagecreatefromjpeg($file['tmp_name']);
        elseif ($info[2] === IMAGETYPE_PNG) $src = @imagecreatefrompng($file['tmp_name']);
        elseif ($info[2] === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($file['tmp_name']);
        if ($src) {
            $w = imagesx($src); $h = imagesy($src);
            if ($kind === 'banner') { $tw = 1200; $th = 600; } else { $tw = 512; $th = 512; }
            $targetRatio = $tw / $th; $ratio = $w / $h;
            if ($ratio > $targetRatio) { $cw = (int)($h * $targetRatio); $chh = $h; $cx = (int)(($w - $cw) / 2); $cy = 0; }
            else { $cw = $w; $chh = (int)($w / $targetRatio); $cx = 0; $cy = (int)(($h - $chh) / 2); }
            $out = imagecreatetruecolor($tw, $th);
            $white = imagecolorallocate($out, 255, 255, 255); imagefill($out, 0, 0, $white);
            imagecopyresampled($out, $src, 0, 0, $cx, $cy, $tw, $th, $cw, $chh);
            $saved = imagejpeg($out, $dest, 82);
            imagedestroy($src); imagedestroy($out);
        }
    }
    if (!$saved) { $saved = move_uploaded_file($file['tmp_name'], $dest); }
    if (!$saved) return ['ok' => false, 'error' => 'Não foi possível salvar a imagem. Tente de novo.'];
    return ['ok' => true, 'path' => 'uploads/' . $name];
}

function notify_email(string $to, string $subject, string $body): void {
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    @mail($to, $subject, $body, "From: no-reply@achegrupo.store\r\nContent-Type: text/plain; charset=UTF-8");
    $dir = __DIR__ . '/data'; if (!is_dir($dir)) mkdir($dir, 0775, true);
    @file_put_contents($dir . '/mail.log', date('c') . " TO:$to SUBJECT:$subject\n", FILE_APPEND);
}

function categories(): array {
    return ['Figurinhas','Amizade','Namoro','Vagas de Emprego','Promoções e Cupons','Achadinhos',
        'Vendas','Esportes','Futebol','Jogos','Tecnologia','Música','Filmes e Séries',
        'Educação e Cursos','Academia e Fitness','Cidades','Divulgação','Adulto 18+'];
}

function plans(): array {
    return [7 => 9.90, 20 => 19.90, 30 => 29.90];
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
function free_expires_ts(array $g): ?int {
    if (!empty($g['free_expires_at'])) return strtotime($g['free_expires_at']);
    if (!empty($g['created_at'])) return strtotime($g['created_at']) + 86400;
    return null;
}
function is_visible_on_site(array $g): bool {
    if (($g['status'] ?? '') !== 'approved') return false;
    if (is_highlight($g)) return true;
    $exp = free_expires_ts($g);
    return $exp !== null && $exp > time();
}
function free_countdown_text(array $g): string {
    $exp = free_expires_ts($g);
    if ($exp === null) return '';
    $left = $exp - time();
    if ($left <= 0) return 'dia grátis encerrado';
    $h = intdiv($left, 3600); $m = intdiv($left % 3600, 60);
    return $h > 0 ? "restam {$h}h {$m}min do dia grátis" : "restam {$m}min do dia grátis";
}
function visible_sql(string $alias = ''): string {
    $now = date('Y-m-d H:i:s');
    $dayAgo = date('Y-m-d H:i:s', time() - 86400);
    $a = $alias !== '' ? $alias . '.' : '';
    return "(($a" . "highlight_until IS NOT NULL AND {$a}highlight_until > '$now') OR ({$a}free_expires_at IS NOT NULL AND {$a}free_expires_at > '$now') OR ({$a}free_expires_at IS NULL AND {$a}created_at > '$dayAgo'))";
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
    $panelUrl = (cfg()['site_url'] ?? 'https://achegrupo.store') . '/?p=painel';
    notify_email($owner['email'], $title, "Olá, {$owner['name']}!\n\n{$body}\n\nPague e mantenha seu grupo no ar: {$panelUrl}\n");
    return true;
}
function process_free_expiry(int $limit = 100): int {
    $now = date('Y-m-d H:i:s');
    $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' ORDER BY free_expires_at ASC LIMIT " . (int)$limit);
    $st->execute();
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        if (is_highlight($g)) continue;
        $exp = free_expires_ts($g);
        if ($exp === null) continue;
        if ($exp > time() && ($exp - time()) <= 6 * 3600 && empty($g['free_warned_at'])) {
            if (notify_owner_free($g, 'free_expiring', 'Seu dia grátis no AcheGrupo está acabando',
                'O dia grátis do grupo "' . $g['name'] . '" acaba em breve: ' . free_countdown_text($g) . ' (sai do ar em ' . date('d/m/Y H:i', $exp) . '). Depois disso ele some do site sozinho. Pra manter o grupo no ar, pague um plano de destaque (7, 20 ou 30 dias) pelo Mercado Pago no seu painel — a ativação é automática.')) {
                db()->prepare("UPDATE groups_whats SET free_warned_at=? WHERE id=?")->execute([$now, (int)$g['id']]);
                $n++;
            }
        }
        if ($exp <= time() && empty($g['free_expired_notified_at'])) {
            if (notify_owner_free($g, 'free_expired', 'Seu grupo saiu do ar no AcheGrupo',
                'O dia grátis do grupo "' . $g['name'] . '" acabou em ' . date('d/m/Y H:i', $exp) . ' e ele saiu do ar (não aparece mais nas listas, na busca nem na página do grupo). Pra voltar e ficar no ar por mais dias, pague um plano de destaque (7, 20 ou 30 dias) pelo Mercado Pago no seu painel — a ativação é automática.')) {
                db()->prepare("UPDATE groups_whats SET free_expired_notified_at=? WHERE id=?")->execute([$now, (int)$g['id']]);
                $n++;
            }
        }
    }
    return $n;
}

function expire_highlights(): void {
    db()->prepare("UPDATE groups_whats SET highlight_until = NULL WHERE highlight_until IS NOT NULL AND highlight_until < ?")
        ->execute([date('Y-m-d H:i:s')]);
}

// ---------- Antifraude automatica ----------
function antifraud(array $g): array {
    $text = mb_strtolower($g['name'] . ' ' . $g['description'] . ' ' . $g['invite_url'] . ' ' . ($g['rules'] ?? ''));
    // 0) Banner obrigatorio (pedido nº 1): sem banner, o cadastro nao conclui.
    if (array_key_exists('banner_url', $g) && trim((string)$g['banner_url']) === '') {
        return ['block', 'Banner do grupo é obrigatório: envie uma imagem horizontal 2:1 (até 10 MB).'];
    }
    // 0b) Analise das imagens (banner e foto): precisam ser imagens salvas pelo upload do site
    //     e o nome/origem nao pode trazer sinal adulto/golpe fora da area 18+.
    foreach (['banner_url', 'photo_url'] as $imgKey) {
        $imgVal = trim((string)($g[$imgKey] ?? ''));
        if ($imgVal !== '' && str_starts_with($imgVal, 'uploads/') && !preg_match('#^uploads/(banner|photo)-[a-f0-9]+\.jpg$#', $imgVal)) {
            return ['block', 'Bloqueado pela antifraude: imagem do cadastro inválida.'];
        }
    }
    // 1) Link de convite oficial do WhatsApp
    if (!preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9]{10,}$#', trim($g['invite_url']))) {
        return ['block', 'Link de convite inválido: use o link oficial chat.whatsapp.com do grupo.'];
    }
    // 2) Casa de aposta: BLOQUEADA sempre
    $bet = ['aposta','apostas','cassino','casino','blaze','betano','bet365','bets','tigrinho',
        'fortune tiger','fortune ox','jogo do bicho','roleta online','slots','pixbet','sportingbet',
        'casa de aposta','site de aposta','odd','palpite pago','tipster'];
    foreach ($bet as $w) { if (str_contains($text, $w)) return ['block', 'Bloqueado: casa de aposta não é permitida no AcheGrupo.']; }
    // 3) Golpe / spam conhecidos
    $scam = ['pix em dobro','dinheiro fácil','dinheiro facil','renda garantida','lucro garantido',
        'investimento garantido','ganhe r$','multiplique seu dinheiro','esquema','pirâmide','piramide',
        'clique e ganhe','premio liberado','prêmio liberado','senha do cartão','codigo de verificacao do whatsapp'];
    foreach ($scam as $w) { if (str_contains($text, $w)) return ['block', 'Bloqueado pela antifraude: conteúdo com sinal de golpe/spam.']; }
    // 4) Adulto so na area 18+
    $adult = ['sexo','pornô','porno','nudes','conteúdo adulto','conteudo adulto','onlyfans','xvideos','erótico','erotico','+18','18+'];
    $isAdultCat = ($g['category'] === 'Adulto 18+');
    $hasAdult = false;
    foreach ($adult as $w) { if (str_contains($text, $w)) { $hasAdult = true; break; } }
    if ($hasAdult && !$isAdultCat) return ['block', 'Conteúdo adulto só pode ser cadastrado na categoria Adulto 18+.'];
    // 5) Qualidade minima anti-spam
    if (mb_strlen(trim($g['description'])) < 20) return ['block', 'Descrição muito curta: conte as regras do grupo (mínimo 20 caracteres).'];
    if (substr_count($text, 'http') > 1) return ['block', 'Bloqueado pela antifraude: links demais no cadastro (spam).'];
    // 6) Duplicado
    $st = db()->prepare("SELECT id FROM groups_whats WHERE invite_url = ? AND status != 'blocked'");
    $st->execute([trim($g['invite_url'])]);
    if ($st->fetch()) return ['block', 'Este grupo já está cadastrado no AcheGrupo.'];
    return ['approved', ''];
}

function mp_api(string $method, string $path, ?array $body = null): ?array {
    $token = cfg()['mp_access_token'];
    if (!$token) return null;
    $ch = curl_init('https://api.mercadopago.com' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $body ? json_encode($body) : null, CURLOPT_TIMEOUT => 20,
    ]);
    $out = curl_exec($ch); curl_close($ch);
    return $out ? json_decode($out, true) : null;
}

// Chamado pelo webhook e pela pagina de retorno: confirma no Mercado Pago e ativa o destaque.
function confirm_payment(int $paymentRowId, string $mpPaymentId): void {
    $pay = mp_api('GET', '/v1/payments/' . urlencode($mpPaymentId));
    if (!$pay || ($pay['status'] ?? '') !== 'approved') return;
    $st = db()->prepare("SELECT * FROM payments WHERE id = ?");
    $st->execute([$paymentRowId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] === 'approved') return; // idempotente
    db()->prepare("UPDATE payments SET status='approved', mp_payment_id=?, paid_at=? WHERE id=?")
        ->execute([$mpPaymentId, date('Y-m-d H:i:s'), $paymentRowId]);
    $days = (int)$row['plan_days'];
    $st2 = db()->prepare("SELECT highlight_until FROM groups_whats WHERE id = ?");
    $st2->execute([$row['group_id']]);
    $cur = $st2->fetchColumn();
    $base = ($cur && strtotime($cur) > time()) ? strtotime($cur) : time(); // renovacao soma ao vencimento atual
    $until = date('Y-m-d H:i:s', $base + $days * 86400);
    db()->prepare("UPDATE groups_whats SET highlight_until = ? WHERE id = ?")->execute([$until, $row['group_id']]);
}

function e(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare("SELECT * FROM users WHERE id = ?");
    $st->execute([$_SESSION['uid']]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function is_highlight(array $g): bool {
    return !empty($g['highlight_until']) && strtotime($g['highlight_until']) > time();
}
// Pedido nº 4: ordenacao padrao das listas — quem PAGA vem sempre primeiro.
// Usar como prefixo de ORDER BY em busca, categoria, Em Alta, Recentes e relacionados.
function paid_first_order(string $then): string {
    $now = date('Y-m-d H:i:s');
    return "(highlight_until IS NOT NULL AND highlight_until > '$now') DESC, $then";
}

// Pedido nº 4: cartao DIFERENTE por plano.
// PAGO (destaque ativo): cartao MAIOR, mostrando o banner na lista, com selo
// dourado de Destaque + selo de Verificado.
// GRATIS: cartao simples/compacto, sem banner na lista e sem nenhum selo.
function group_card(array $g): string {
    $photo = $g['photo_url'] ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    if (is_highlight($g)) {
        $banner = !empty($g['banner_url'])
            ? '<a href="?p=grupo&id=' . (int)$g['id'] . '"><img class="card-banner" src="' . e($g['banner_url']) . '" alt="Banner do grupo"></a>' : '';
        return '<article class="card card-paid">' . $banner
            . '<div class="card-paid-body"><a class="card-main" href="?p=grupo&id=' . (int)$g['id'] . '">'
            . '<img class="avatar avatar-lg" src="' . e($photo) . '" alt="">'
            . '<div class="card-info"><h3>' . e($g['name']) . '</h3>'
            . '<p class="meta">' . e($g['category']) . ' · ' . (int)$g['clicks'] . ' cliques</p>'
            . '<p class="link-line">' . link_badge($g, false)
            . '<span class="badge-gold">★ Destaque</span><span class="badge-verified">✓ Verificado</span></p></div></a>'
            . '<a class="btn-join" href="?p=entrar&id=' . (int)$g['id'] . '" rel="nofollow">Entrar</a></div></article>';
    }
    return '<article class="card"><a class="card-main" href="?p=grupo&id=' . (int)$g['id'] . '">'
        . '<img class="avatar" src="' . e($photo) . '" alt="">'
        . '<div class="card-info"><h3>' . e($g['name']) . '</h3>'
        . '<p class="meta">' . e($g['category']) . ' · ' . (int)$g['clicks'] . ' cliques</p>'
        . '<p class="link-line">' . link_badge($g, false) . '</p></div></a>'
        . '<a class="btn-join" href="?p=entrar&id=' . (int)$g['id'] . '" rel="nofollow">Entrar</a></article>';
}

// Pedido nº 4: estatisticas do painel por plano.
// GRATIS = basicas (cliques, status do link, plano). PAGO = completas:
// cliques, votos da comunidade no link, ultima verificacao, publicado em,
// destaque ate/quando vence e prioridade de revalidacao (6h contra 24h).
function panel_stats_html(array $g): string {
    $basic = 'Cliques: ' . (int)$g['clicks'];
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
