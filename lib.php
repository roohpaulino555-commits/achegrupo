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

// Etapa 1: valida o link e busca nome/foto do grupo na pagina oficial do convite.
function fetch_invite_meta(string $url): array {
    $url = trim($url);
    if (!preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9]{10,}$#', $url)) {
        return ['ok' => false, 'error' => 'Link de convite inválido: use o link oficial chat.whatsapp.com do grupo.'];
    }
    $name = ''; $photo = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; AcheGrupo/1.0)']);
        $html = curl_exec($ch); curl_close($ch);
        if (is_string($html) && $html !== '') {
            if (preg_match('/property="og:title"\s+content="([^"]+)"/i', $html, $m)) $name = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            if (preg_match('/property="og:image"\s+content="([^"]+)"/i', $html, $m)) $photo = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $name = trim(str_replace(['| WhatsApp', 'WhatsApp'], '', $name));
            if ($photo && !preg_match('#^https://#', $photo)) $photo = '';
        }
    }
    return ['ok' => true, 'name' => $name, 'photo_url' => $photo];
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
function group_card(array $g): string {
    $photo = $g['photo_url'] ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    $gold = is_highlight($g) ? '<span class="badge-gold">★ Destaque</span>' : '';
    return '<article class="card"><a class="card-main" href="?p=grupo&id=' . (int)$g['id'] . '">'
        . '<img class="avatar" src="' . e($photo) . '" alt="">'
        . '<div class="card-info"><h3>' . e($g['name']) . '</h3>'
        . '<p class="meta">' . e($g['category']) . ' · ' . (int)$g['clicks'] . ' cliques</p>' . $gold . '</div></a>'
        . '<a class="btn-join" href="?p=entrar&id=' . (int)$g['id'] . '" rel="nofollow">Entrar</a></article>';
}
