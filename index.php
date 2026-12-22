<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/lib.php';
$c = cfg();
$p = $_GET['p'] ?? 'home';
expire_highlights();

function layout(string $title, string $body): void {
    $u = current_user();
    $auth = $u
        ? '<a href="?p=painel">Meu painel</a>' . ($u['is_admin'] ? '<a href="?p=admin">Admin</a>' : '') . '<a href="?p=sair">Sair</a>'
        : '<a href="?p=entrar-conta">Entrar</a><a class="btn-nav" href="?p=cadastrar-grupo">Divulgar meu grupo</a>';
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' · AcheGrupo</title>'
        . '<meta name="description" content="Encontre grupos de WhatsApp por categoria ou divulgue o seu. Destaque automático pelo Mercado Pago.">'
        . '<link rel="stylesheet" href="assets/style.css"></head><body>'
        . '<header><a class="brand" href="?p=home"><span class="dot">A</span>Ache<em>Grupo</em></a><nav>' . $auth . '</nav></header>'
        . '<main>' . $body . '</main>'
        . '<footer>AcheGrupo — encontre e divulgue grupos de WhatsApp. Adulto 18+ fica em área separada. Casa de aposta é bloqueada.</footer>'
        . '</body></html>';
}

function fetch_groups(string $where, array $params, string $order, int $limit = 60): array {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' AND $where ORDER BY $order LIMIT $limit");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

if ($p === 'home') {
    bump('visit');
    $q = trim($_GET['q'] ?? '');
    $cat = $_GET['cat'] ?? '';
    $adultOk = !empty($_SESSION['adult_ok']);
    if ($cat === 'Adulto 18+' && !$adultOk) {
        layout('Adulto 18+', '<section class="box"><h1>Área Adulto 18+</h1><p>Conteúdo destinado a maiores de 18 anos.</p>'
            . '<form method="post" action="?p=maioridade"><button class="btn">Tenho 18 anos ou mais</button></form>'
            . '<p><a href="?p=home">Voltar</a></p></section>');
        exit;
    }
    $where = 'is_adult = 0'; $params = [];
    if ($cat === 'Adulto 18+') { $where = 'is_adult = 1'; }
    elseif ($cat !== '') { $where .= ' AND category = ?'; $params[] = $cat; }
    if ($q !== '') { $where .= ' AND (name LIKE ? OR description LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $cats = '<div class="chips"><a href="?p=home">Todas</a>';
    foreach (categories() as $ct) $cats .= '<a href="?p=home&cat=' . urlencode($ct) . '">' . e($ct) . '</a>';
    $cats .= '</div>';
    $search = '<section class="hero"><h1>Encontre seu grupo de WhatsApp</h1>'
        . '<form class="search" method="get"><input type="hidden" name="p" value="home">'
        . '<input name="q" value="' . e($q) . '" placeholder="Buscar grupo..."><button class="btn">Buscar</button></form>' . $cats . '</section>';
    $list = function (string $title, array $rows) {
        if (!$rows) return '';
        $h = '<section><h2>' . e($title) . '</h2><div class="grid">';
        foreach ($rows as $g) $h .= group_card($g);
        return $h . '</div></section>';
    };
    if ($q !== '' || $cat !== '') {
        $now = date('Y-m-d H:i:s');
        $rows = fetch_groups($where, $params, "(highlight_until IS NOT NULL AND highlight_until > '$now') DESC, clicks DESC");
        $body = $search . ($rows ? $list('Resultados', $rows) : '<section class="box"><p>Nenhum grupo encontrado aqui ainda. <a href="?p=cadastrar-grupo">Cadastre o seu grátis</a>.</p></section>');
    } else {
        $body = $search
            . $list('★ Destaques', fetch_groups('is_adult=0 AND highlight_until IS NOT NULL', [], 'highlight_until DESC', 12))
            . $list('Em alta', fetch_groups('is_adult=0', [], 'clicks DESC', 12))
            . $list('Recentes', fetch_groups('is_adult=0', [], 'created_at DESC', 12));
        if (!str_contains($body, 'card')) $body .= '<section class="box"><p>Nenhum grupo publicado ainda. Seja o primeiro: <a href="?p=cadastrar-grupo">cadastre seu grupo grátis</a>.</p></section>';
    }
    layout('Grupos de WhatsApp', $body);
    exit;
}

if ($p === 'maioridade' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['adult_ok'] = true;
    header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit;
}

if ($p === 'grupo') {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { layout('Não encontrado', '<section class="box"><p>Grupo não encontrado.</p></section>'); exit; }
    if ($g['is_adult'] && empty($_SESSION['adult_ok'])) { header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit; }
    $gold = is_highlight($g) ? '<span class="badge-gold">★ Destaque até ' . e(date('d/m/Y', strtotime($g['highlight_until']))) . '</span>' : '';
    $body = '<section class="box detail">' . group_card($g)
        . '<p class="meta">' . $gold . '</p><h2>Sobre o grupo</h2><p>' . nl2br(e($g['description'])) . '</p>'
        . '<a class="btn big" href="?p=entrar&id=' . (int)$g['id'] . '">Entrar no grupo</a>'
        . '<form method="post" action="?p=denunciar" class="report"><input type="hidden" name="id" value="' . (int)$g['id'] . '">'
        . '<input name="reason" required placeholder="Motivo da denúncia"><button class="btn-ghost">Denunciar</button></form></section>';
    layout($g['name'], $body); exit;
}

if ($p === 'entrar') {
    $st = db()->prepare("SELECT invite_url FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $url = $st->fetchColumn();
    if ($url) {
        db()->prepare("UPDATE groups_whats SET clicks = clicks + 1 WHERE id=?")->execute([(int)$_GET['id']]);
        bump('click');
        header('Location: ' . $url); exit;
    }
    layout('Não encontrado', '<section class="box"><p>Grupo não encontrado.</p></section>'); exit;
}

if ($p === 'denunciar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    db()->prepare("INSERT INTO reports (group_id, reason) VALUES (?, ?)")->execute([(int)$_POST['id'], trim($_POST['reason'] ?? '')]);
    layout('Denúncia enviada', '<section class="box"><p>Denúncia registrada. Obrigado.</p><p><a href="?p=home">Voltar</a></p></section>'); exit;
}

// ---------- Conta ----------
if ($p === 'entrar-conta') {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['mode'] ?? '') === 'register') {
            $hash = password_hash($_POST['password'] ?? '', PASSWORD_DEFAULT);
            $isAdmin = (cfg()['admin_email'] && mb_strtolower(trim($_POST['email'])) === mb_strtolower(cfg()['admin_email'])) ? 1 : 0;
            try {
                db()->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,?)")
                    ->execute([trim($_POST['name']), trim($_POST['email']), $hash, $isAdmin]);
                $_SESSION['uid'] = (int)db()->lastInsertId();
                header('Location: ?p=painel'); exit;
            } catch (Throwable $e) { $err = 'Este e-mail já tem conta. Faça login.'; }
        } else {
            $st = db()->prepare("SELECT * FROM users WHERE email=?");
            $st->execute([trim($_POST['email'] ?? '')]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if ($u && password_verify($_POST['password'] ?? '', $u['pass_hash'])) {
                $_SESSION['uid'] = (int)$u['id']; header('Location: ?p=painel'); exit;
            }
            $err = 'E-mail ou senha incorretos.';
        }
    }
    layout('Sua conta', '<section class="box"><h1>Entrar</h1>' . ($err ? '<p class="err">' . e($err) . '</p>' : '')
        . '<form method="post"><input name="email" type="email" required placeholder="E-mail"><input name="password" type="password" required placeholder="Senha"><button class="btn">Entrar</button></form>'
        . '<h2>Criar conta grátis</h2><form method="post"><input type="hidden" name="mode" value="register">'
        . '<input name="name" required placeholder="Seu nome"><input name="email" type="email" required placeholder="E-mail"><input name="password" type="password" required placeholder="Senha"><button class="btn">Criar conta</button></form></section>');
    exit;
}
if ($p === 'sair') { session_destroy(); header('Location: ?p=home'); exit; }

// ---------- Cadastro de grupo + antifraude ----------
if ($p === 'cadastrar-grupo') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $g = ['name' => trim($_POST['name'] ?? ''), 'category' => $_POST['category'] ?? '',
              'description' => trim($_POST['description'] ?? ''), 'invite_url' => trim($_POST['invite_url'] ?? '')];
        [$status, $reason] = antifraud($g);
        db()->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, is_adult, status, block_reason) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$u['id'], $g['name'], $g['category'], $g['description'], $g['invite_url'], trim($_POST['photo_url'] ?? ''),
                       $g['category'] === 'Adulto 18+' ? 1 : 0, $status, $reason]);
        $msg = $status === 'approved'
            ? '<p class="ok">Grupo aprovado pela antifraude e já está no ar, grátis.</p>'
            : '<p class="err">Grupo bloqueado pela antifraude: ' . e($reason) . '</p>';
    }
    $opts = '';
    foreach (categories() as $ct) $opts .= '<option>' . e($ct) . '</option>';
    layout('Divulgar meu grupo', '<section class="box"><h1>Divulgar meu grupo (grátis)</h1>' . $msg
        . '<form method="post"><input name="name" required placeholder="Nome do grupo">'
        . '<select name="category">' . $opts . '</select>'
        . '<textarea name="description" required placeholder="Descrição e regras do grupo"></textarea>'
        . '<input name="invite_url" required placeholder="Link de convite https://chat.whatsapp.com/...">'
        . '<input name="photo_url" placeholder="URL da foto do grupo (opcional)">'
        . '<button class="btn">Publicar grátis</button></form>'
        . '<p class="meta">A antifraude analisa na hora: link válido, sem golpe/spam. Casa de aposta é bloqueada. Adulto só na categoria Adulto 18+.</p></section>');
    exit;
}

// ---------- Painel do cliente ----------
if ($p === 'painel') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $st = db()->prepare("SELECT * FROM groups_whats WHERE user_id=? ORDER BY created_at DESC");
    $st->execute([$u['id']]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $h = '<section class="box"><h1>Meus grupos</h1>';
    if (!$rows) $h .= '<p>Você ainda não cadastrou grupos. <a href="?p=cadastrar-grupo">Cadastrar agora</a>.</p>';
    foreach ($rows as $g) {
        $h .= '<div class="row"><div><strong>' . e($g['name']) . '</strong><br><span class="meta">' . e($g['category'])
            . ' · ' . (int)$g['clicks'] . ' cliques · ' . e($g['status'])
            . ($g['status'] === 'blocked' ? ' — ' . e($g['block_reason']) : '')
            . (is_highlight($g) ? ' · ★ Destaque até ' . e(date('d/m/Y H:i', strtotime($g['highlight_until']))) : ' · sem destaque ativo')
            . '</span></div>';
        if ($g['status'] === 'approved') {
            $h .= '<form method="post" action="?p=destacar"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><select name="days">';
            foreach (plans() as $d => $price) $h .= '<option value="' . $d . '">' . $d . ' dias — R$ ' . number_format($price, 2, ',', '.') . '</option>';
            $h .= '</select><button class="btn-sm btn">Destacar pelo Mercado Pago</button></form>';
        }
        $h .= '</div>';
    }
    layout('Meu painel', $h . '</section>'); exit;
}

// ---------- Checkout Mercado Pago ----------
if ($p === 'destacar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $days = (int)($_POST['days'] ?? 0);
    $price = plans()[$days] ?? null;
    $gid = (int)($_POST['group_id'] ?? 0);
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'");
    $st->execute([$gid, $u['id']]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$price || !$g) { layout('Erro', '<section class="box"><p>Plano ou grupo inválido.</p></section>'); exit; }
    db()->prepare("INSERT INTO payments (group_id, user_id, plan_days, amount) VALUES (?,?,?,?)")->execute([$gid, $u['id'], $days, $price]);
    $payId = (int)db()->lastInsertId();
    if (!cfg()['mp_access_token']) {
        layout('Pagamento', '<section class="box"><h1>Quase lá</h1><p>O checkout do Mercado Pago aguarda o Access Token do dono no arquivo config.php do servidor (veja o README). Seu pedido de destaque ficou registrado como pendente (#' . $payId . ').</p></section>');
        exit;
    }
    $pref = mp_api('POST', '/checkout/preferences', [
        'items' => [['title' => 'Destaque AcheGrupo ' . $days . ' dias — ' . $g['name'], 'quantity' => 1, 'unit_price' => $price, 'currency_id' => 'BRL']],
        'external_reference' => (string)$payId,
        'notification_url' => cfg()['site_url'] . '/webhook.php',
        'back_urls' => ['success' => cfg()['site_url'] . '/?p=painel', 'failure' => cfg()['site_url'] . '/?p=painel', 'pending' => cfg()['site_url'] . '/?p=painel'],
        'auto_return' => 'approved',
    ]);
    if (!empty($pref['init_point'])) {
        db()->prepare("UPDATE payments SET mp_preference_id=? WHERE id=?")->execute([$pref['id'] ?? '', $payId]);
        header('Location: ' . $pref['init_point']); exit;
    }
    layout('Erro', '<section class="box"><p>Não foi possível abrir o checkout do Mercado Pago agora. Tente de novo em instantes.</p></section>'); exit;
}

// ---------- Admin do dono ----------
if ($p === 'admin') {
    $u = current_user();
    if (!$u || !$u['is_admin']) { layout('Admin', '<section class="box"><p>Área restrita ao dono do site.</p></section>'); exit; }
    $blocked = db()->query("SELECT * FROM groups_whats WHERE status='blocked' ORDER BY created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $reports = db()->query("SELECT r.*, g.name FROM reports r JOIN groups_whats g ON g.id=r.group_id ORDER BY r.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $pays = db()->query("SELECT p.*, g.name FROM payments p JOIN groups_whats g ON g.id=p.group_id ORDER BY p.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $stA = db()->prepare("SELECT * FROM groups_whats WHERE highlight_until IS NOT NULL AND highlight_until > ? ORDER BY highlight_until");
    $stA->execute([date('Y-m-d H:i:s')]);
    $active = $stA->fetchAll(PDO::FETCH_ASSOC);
    $totals = db()->query("SELECT kind, SUM(total) t FROM analytics GROUP BY kind")->fetchAll(PDO::FETCH_KEY_PAIR);
    $revenue = db()->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='approved'")->fetchColumn();
    $h = '<section class="box"><h1>Admin — AcheGrupo</h1>'
        . '<p class="meta">Visitas: ' . (int)($totals['visit'] ?? 0) . ' · Cliques em Entrar: ' . (int)($totals['click'] ?? 0)
        . ' · Recebido pelo Mercado Pago: R$ ' . number_format((float)$revenue, 2, ',', '.') . '</p>'
        . '<h2>Destaques ativos / vencendo</h2>';
    foreach ($active as $g) $h .= '<p>' . e($g['name']) . ' — até ' . e(date('d/m/Y H:i', strtotime($g['highlight_until']))) . '</p>';
    if (!$active) $h .= '<p class="meta">Nenhum destaque ativo.</p>';
    $h .= '<h2>Pagamentos</h2>';
    foreach ($pays as $pay) $h .= '<p>#' . (int)$pay['id'] . ' ' . e($pay['name']) . ' — ' . (int)$pay['plan_days'] . ' dias · R$ ' . number_format((float)$pay['amount'], 2, ',', '.') . ' · ' . e($pay['status']) . '</p>';
    if (!$pays) $h .= '<p class="meta">Nenhum pagamento ainda.</p>';
    $h .= '<h2>Bloqueados pela antifraude</h2>';
    foreach ($blocked as $g) $h .= '<p>' . e($g['name']) . ' — ' . e($g['block_reason']) . '</p>';
    if (!$blocked) $h .= '<p class="meta">Nenhum bloqueio.</p>';
    $h .= '<h2>Denúncias</h2>';
    foreach ($reports as $r) $h .= '<p>' . e($r['name']) . ' — ' . e($r['reason']) . '</p>';
    if (!$reports) $h .= '<p class="meta">Nenhuma denúncia.</p>';
    layout('Admin', $h . '</section>'); exit;
}

layout('AcheGrupo', '<section class="box"><p>Página não encontrada.</p></section>');
