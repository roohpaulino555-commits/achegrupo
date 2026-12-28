<?php
declare(strict_types=1);
// Pedido nº 34: sessao segura (cookie HttpOnly, SameSite e Secure no HTTPS).
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
require __DIR__ . '/lib.php';
security_headers(); // pedido nº 35: cabecalhos de seguranca em toda pagina
csrf_guard(); // pedido nº 181: CSRF em TODOS os formularios (token ou origem do proprio site)
$c = cfg();
$p = $_GET['p'] ?? 'home';
// Pedido nº 125: convite de afiliado — guarda o codigo da URL (?ref=) na
// sessao e num cookie de 30 dias, pra valer no cadastro da conta mesmo
// se a pessoa sair e voltar antes de criar a conta.
if (!empty($_GET['ref'])) { $_SESSION['aff_ref'] = trim((string)$_GET['ref']); setcookie('achegrupo_ref', trim((string)$_GET['ref']), ['expires'=>time()+30*86400,'path'=>'/','samesite'=>'Lax','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'),'httponly'=>false]); }
// Pedido nº 245: cookie de APARELHO (id aleatorio, 1 ano) — base do
// antifraude do afiliado: o aparelho que clica no convite fica marcado
// (achegrupo_refdev245) e o cadastro compara com o aparelho de quem
// convidou. Tambem registra o aparelho do usuario logado a cada visita.
$devOpts245 = ['expires'=>time()+365*86400,'path'=>'/','samesite'=>'Lax','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'),'httponly'=>true];
if (empty($_COOKIE['achegrupo_dev245'])) { $newDev245 = bin2hex(random_bytes(16)); $_COOKIE['achegrupo_dev245'] = $newDev245; setcookie('achegrupo_dev245', $newDev245, $devOpts245); }
if (!empty($_GET['ref'])) { setcookie('achegrupo_refdev245', (string)$_COOKIE['achegrupo_dev245'], ['expires'=>time()+30*86400,'path'=>'/','samesite'=>'Lax','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'),'httponly'=>true]); $_SESSION['aff_ref_ip245'] = (string)($_SERVER['REMOTE_ADDR'] ?? ''); }
if (!empty($_SESSION['uid'])) device_touch245((int)$_SESSION['uid']);
fix_adult_false_positive_113(); // pedido nº 113: libera falso positivo de adulto (roda 1 vez)
expire_highlights();
autonomia_maybe_trigger(); // pedido nº 154: Central Autonoma — no maximo 1 ciclo leve a cada 30 min; se o cron parar, o site se recupera sozinho (pagamentos travados, destaques, links), tudo registrado em autonomia_log
shopee_apply_link_78(); // pedido nº 78: uma unica vez, semeia o link de aplicativo oficial e liga a estrategia do nº 77
// Pedido nº 118: sessao longa do CLIENTE — sem sessao PHP, mas com o
// cookie seguro de 'manter conectado' valido (30 dias), o cliente volta
// ja logado (celular e computador), sem digitar a senha de novo. O Sair
// (?p=sair) NAO passa por aqui: ele revoga o token na hora.
if ($p !== 'sair' && empty($_SESSION['uid'])) user_remember_try();

function layout(string $title, string $body, array $seo = []): void {
    // Pedido nº 80: no ADMIN vale UM cabecalho so (o do painel, com logo,
    // sininho e perfil). O cabecalho publico do site, o rodape e o menu
    // inferior NAO sao empilhados nas paginas do admin (title 'Admin').
    $isAdminPage = ($title === 'Admin');
    $u = current_user();
    $bell = '';
    if ($u) {
        $n = unread_notifications_count((int)$u['id']);
        // Pedido nº 46: notificacoes ficam SO no sininho do cabecalho, numa
        // CAIXINHA que abre no proprio cabecalho — NADA de aba/secao de
        // notificacoes dentro do painel. A caixinha lista os avisos e o
        // botao de marcar como lidas (POST ?p=notif-ler, que volta pra ca).
        // Pedido nº 206: BALAOZINHO compacto embaixo do sino. Na lista so
        // entra UMA LINHA CURTA por aviso (derivada do TIPO, nunca o corpo
        // inteiro — notificacoes antigas com textao tambem saem curtas);
        // o detalhe aparece SO quando a pessoa toca naquela notificacao
        // (details aninhado), e mesmo aberto ele e CURTO: corpo cortado
        // em ~200 caracteres + acao. NUNCA despejar texto longo (tipo o
        // 'Por que destacar' inteiro) dentro da notificacao.
        $bellItems = '';
        foreach (user_notifications((int)$u['id'], 10) as $bn) {
            $bType206 = (string)($bn['type'] ?? '');
            $bTitle206 = trim((string)($bn['title'] ?? ''));
            if ($bType206 === 'group_approved') $bShort206 = 'Seu grupo foi publicado';
            elseif ($bType206 === 'group_blocked') $bShort206 = 'Seu grupo não foi publicado';
            elseif ($bType206 === 'link_broken') $bShort206 = (($bn['source'] ?? '') === 'visitante') ? 'Seu link foi reportado' : 'O link do seu grupo caiu';
            elseif ($bType206 === 'highlight_expiring') $bShort206 = str_starts_with($bTitle206, 'Faltam') ? $bTitle206 : (preg_match('/vence em [0-9]+h/', (string)($bn['body'] ?? '')) ? 'Faltam poucas horas pro seu destaque acabar' : 'Faltam poucos dias pro seu destaque acabar');
            elseif ($bType206 === 'highlight_expired') $bShort206 = 'Seu destaque acabou';
            elseif ($bType206 === 'affiliate_reward') $bShort206 = 'Você ganhou destaque grátis';
            elseif ($bType206 === 'group_liked') $bShort206 = 'Alguém curtiu seu grupo';
            else {
                $bShort206 = $bTitle206;
                if (mb_strlen($bShort206) > 56) { $bCut206 = mb_substr($bShort206, 0, 53); $bSp206 = mb_strrpos($bCut206, ' '); if ($bSp206 !== false && $bSp206 > 30) $bCut206 = mb_substr($bCut206, 0, $bSp206); $bShort206 = rtrim($bCut206, ' .,;:') . '…'; }
            }
            if ($bShort206 === '') $bShort206 = 'Aviso do sistema';
            // Detalhe curto (so abre no toque): corpo limitado a ~200
            // caracteres, cortado na palavra — textao antigo nao vaza.
            $bBody206 = trim((string)preg_replace('/\s+/', ' ', (string)($bn['body'] ?? '')));
            if (mb_strlen($bBody206) > 200) { $bCut206 = mb_substr($bBody206, 0, 197); $bSp206 = mb_strrpos($bCut206, ' '); if ($bSp206 !== false && $bSp206 > 120) $bCut206 = mb_substr($bCut206, 0, $bSp206); $bBody206 = rtrim($bCut206, ' .,;:') . '…'; }
            // Pedido nº 139: link quebrado ABERTO mantem o CORRIGIR LINK,
            // agora dentro do detalhe daquela notificacao.
            $bAct206 = '';
            if ($bType206 === 'link_broken' && empty($bn['resolved_at']) && (int)($bn['group_id'] ?? 0) > 0) {
                $bAct206 = '<p style="margin:7px 0 2px"><a class="bell-fix" href="?p=painel&amp;corrigir=' . (int)$bn['group_id'] . '#corrigir-' . (int)$bn['group_id'] . '">CORRIGIR LINK</a></p>';
            } elseif ($bType206 === 'highlight_expiring' || $bType206 === 'highlight_expired') {
                $bAct206 = '<p style="margin:7px 0 2px"><a class="bell-fix" href="?p=painel">RENOVAR DESTAQUE</a></p>';
            } elseif ((int)($bn['group_id'] ?? 0) > 0) {
                $bAct206 = '<p style="margin:7px 0 2px"><a class="bell-fix" href="?p=painel">VER NO PAINEL</a></p>';
            }
            $bellItems .= '<details class="bell-item206' . ($bn['resolved_at'] ? ' bell-done' : '') . '"><summary class="bell-sum206"><span class="bell-line206">' . e($bShort206) . '</span>'
                . '<span class="bell-when206">' . e(date('d/m', strtotime($bn['created_at']))) . '</span></summary>'
                . '<div class="bell-detail206">' . ($bBody206 !== '' ? '<p>' . e($bBody206) . '</p>' : '')
                . (($bn['group_name'] ?? '') ? '<p class="meta" style="margin:2px 0">' . e((string)$bn['group_name']) . ' · ' . e(date('d/m/Y H:i', strtotime($bn['created_at']))) . '</p>' : '')
                . $bAct206 . '</div></details>';
        }
        if ($bellItems === '') $bellItems = '<p class="meta" style="margin:6px 2px">Você não tem notificações.</p>';
        $bell = '<details class="bell-wrap" id="agBell122"><summary class="nav-bell" aria-label="Notificações' . ($n ? ' (' . $n . ' não lidas)' : '') . '" title="Notificações">' . icon_svg('bell') . ($n > 0 ? '<span class="nav-badge" data-bell-badge>' . $n . '</span>' : '') . '</summary>'
            . '<div class="bell-box"><div class="bell-box-head"><strong>Notificações</strong>' . ($n ? '<form method="post" action="?p=notif-ler" data-bell-mark>' . csrf_field() . '<button class="btn-ghost" type="submit">Marcar lidas</button></form>' : '') . '</div>'
            . '<div class="bell-list206">' . $bellItems . '</div></div></details>'
            . ($n > 0 ? '<script>(function(){var d=document.getElementById("agBell122");if(!d||d.dataset.ag122)return;d.dataset.ag122="1";var done=false;function clear(){if(done)return;done=true;var b=d.querySelector("[data-bell-badge]");if(b)b.remove();var f=d.querySelector("[data-bell-mark]");if(f)f.remove();var s=d.querySelector("summary");if(s)s.setAttribute("aria-label","Notificações");try{var body=new URLSearchParams();body.set("ajax","1");body.set("csrf_token","' . e(csrf_token()) . '");fetch("?p=notif-ler",{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"},body:body.toString(),credentials:"same-origin",keepalive:true}).catch(function(){});}catch(e){}}d.addEventListener("toggle",function(){if(d.open)clear();});var sm=d.querySelector("summary");if(sm)sm.addEventListener("click",function(){setTimeout(function(){if(d.open)clear();},0);});})();</script>' : '');
    }
    // Pedido nº 19: cabecalho limpo — logo oficial a esquerda, poucos itens
    // bem espacados, botao de divulgar em destaque (verde forte) e o resto discreto.
    // Pedido nº 29: o cabecalho tem DOIS estados.
    // (1) DESLOGADO: botao verdinho chamativo ENVIAR GRUPO — o chamariz pra
    //     pessoa se cadastrar e divulgar o grupo dela.
    // (2) LOGADO: o botao grande SOME e vira um botao PEQUENO e discreto
    //     "Painel" (o painel do usuario), com o SININHO de notificacoes ao
    //     lado (contador de nao lidas do pedido nº 27).
    // Pedido nº 185: cabecalho SO com logo, sino e Meu Painel — sai o
    // 'Sair' (a funcao sair segue dentro do Meu Painel), sai o 'Admin' e,
    // deslogado, saem 'Entrar'/'Enviar grupo' do cabecalho (Meu Painel
    // leva pra tela de entrar). Ordem: sino, depois Meu Painel.
    $auth = $bell . '<a class="btn-painel" href="?p=painel">Meu Painel</a>';
    // Pedido nº 185: gaveta lateral (tres tracinhos ao lado da logo) com
    // o bloco de CATEGORIAS — mostra 4 e EXPANDE/CONTRAI o resto. A
    // gaveta fica preparada pra receber mais blocos depois (marcado no
    // HTML com o comentario drawer-blocks-185).
    $drawerCats185 = categories();
    $drawerFirst185 = ''; $drawerRest185 = '';
    foreach ($drawerCats185 as $i185 => $ct185) {
        $lbl185 = $ct185 === 'Adulto 18+' ? 'Adulto +18' : $ct185;
        $link185 = '<a class="drawer-cat" href="' . e(category_url($ct185)) . '">' . e($lbl185) . '<span aria-hidden="true">›</span></a>';
        if ($i185 < 4) $drawerFirst185 .= $link185; else $drawerRest185 .= $link185;
    }
    $drawer185 = '<button class="hamb-btn" type="button" id="agMenuBtn185" aria-label="Abrir menu" aria-expanded="false" aria-controls="agDrawer185"><span></span><span></span><span></span></button>';
    $drawerPanel185 = '<div class="drawer-overlay" id="agDrawerOverlay185" hidden></div>'
        . '<aside class="side-drawer" id="agDrawer185" aria-hidden="true" aria-label="Menu lateral"><div class="drawer-head"><strong>Menu</strong><button class="drawer-close" type="button" id="agDrawerClose185" aria-label="Fechar menu">×</button></div>'
        . '<!-- Pedido 247 (mockup v3 aprovado): dois botoes baixos lado a lado logo abaixo do titulo Menu --><div class="drawer-top247"><a class="drawer-btn247 drawer-rank247" href="?p=ranking"><span class="drawer-trophy247" aria-hidden="true">&#127942;</span>RANKING</a><a class="drawer-btn247 drawer-adult247" href="' . e(category_url('Adulto 18+')) . '"><span class="drawer-badge18" aria-hidden="true">18+</span>ESPAÇO +18</a></div>'
        . '<nav class="drawer-block" aria-label="Categorias"><h3 class="drawer-cats-title247">CATEGORIAS</h3><div class="drawer-cats">' . $drawerFirst185 . '</div>'
        . '<div class="drawer-cats" id="agDrawerMore185" hidden>' . $drawerRest185 . '</div>'
        . '<button class="drawer-expand" type="button" id="agDrawerExpand185" aria-expanded="false">Ver todas as categorias ▾</button></nav></aside>'
        . '<script>(function(){var b=document.getElementById("agMenuBtn185"),d=document.getElementById("agDrawer185"),o=document.getElementById("agDrawerOverlay185"),c=document.getElementById("agDrawerClose185"),x=document.getElementById("agDrawerExpand185"),m=document.getElementById("agDrawerMore185");if(!b||!d)return;function open(){d.classList.add("open");d.setAttribute("aria-hidden","false");b.setAttribute("aria-expanded","true");if(o)o.hidden=false;document.body.style.overflow="hidden"}function close(){d.classList.remove("open");d.setAttribute("aria-hidden","true");b.setAttribute("aria-expanded","false");if(o)o.hidden=true;document.body.style.overflow=""}b.addEventListener("click",function(){d.classList.contains("open")?close():open()});if(c)c.addEventListener("click",close);if(o)o.addEventListener("click",close);document.addEventListener("keydown",function(e){if(e.key==="Escape")close()});if(x&&m)x.addEventListener("click",function(){var show=m.hidden;m.hidden=!show;x.setAttribute("aria-expanded",show?"true":"false");x.textContent=show?"Ver menos ▴":"Ver todas as categorias ▾"});})();</script>';
    $fullTitle = str_contains($title, 'AcheLinks Grupos WhatsApp') ? $title : $title . ' · AcheLinks Grupos WhatsApp';
    $desc = $seo['description'] ?? 'Encontre grupos de WhatsApp por categoria, entre pelo link oficial de convite com link verificado ou divulgue o seu grupo grátis no AcheLinks Grupos WhatsApp.';
    // Pedido nº 175 (SEO 100%): nenhuma pagina sai com meta description
    // longa demais (o Google corta em ~160 caracteres e a auditoria
    // reprova): corte central no limite da palavra, valendo pra home,
    // categorias, guias, grupos e qualquer pagina futura.
    if (mb_strlen($desc) > 160) { $cut175 = mb_substr($desc, 0, 157); $sp175 = mb_strrpos($cut175, ' '); if ($sp175 !== false && $sp175 > 100) $cut175 = mb_substr($cut175, 0, $sp175); $desc = rtrim($cut175, ' .,;:') . '...'; }
    $canonical = $seo['canonical'] ?? site_base() . '/';
    $robots = $seo['robots'] ?? 'index,follow';
    // Pedido n 100 (SEO): TODAS as telas internas/conta/erro/expirado sao noindex.
    if (in_array($title, ['Meu painel','Admin','Sua conta','Compartilhe e ganhe','Divulgar meu grupo','Divulgar meu grupo — etapa 2','Pagamento','Erro','Acesso negado','Entrar — AcheLinks Grupos WhatsApp','Criar conta — AcheLinks Grupos WhatsApp','Esqueci minha senha — AcheLinks Grupos WhatsApp','Redefinir senha — AcheLinks Grupos WhatsApp','Definir senha — AcheLinks Grupos WhatsApp','Definir a senha da conta — AcheLinks Grupos WhatsApp'], true)) $robots = 'noindex,nofollow';
    $isNoindex = str_starts_with($robots, 'noindex');
    // Pedido nº 50: logo certa em todo lugar. Sem imagem propria da pagina,
    // o compartilhamento usa a logo oficial EMPILHADA (cartao 1200x630) —
    // antes nao havia og:image e o WhatsApp/redes pegavam a primeira foto
    // de grupo da pagina (imagem de 'achadinhos', que nao e a logo).
    $ogImage = ($seo['image'] ?? '') ?: site_base() . '/assets/logo-achegrupo-og.webp?v=50';
    $head = '<meta name="google-site-verification" content="mF55c19G7Uu6BV37yQJ7sMCJuzfwQJgyKqwusUqMv9A" />' . '<meta name="description" content="' . e($desc) . '">'
        . '<meta name="robots" content="' . e($robots) . '">'
        . ($isNoindex ? '' : '<link rel="canonical" href="' . e($canonical) . '">')
        . ($isNoindex ? '' : '<link rel="alternate" hreflang="pt-BR" href="' . e($canonical) . '"><link rel="alternate" hreflang="x-default" href="' . e($canonical) . '">')
        . '<meta name="theme-color" content="#128C7E">'
        . '<meta property="og:type" content="website"><meta property="og:site_name" content="AcheLinks Grupos WhatsApp">'
        . '<meta property="og:locale" content="pt_BR">'
        . '<meta property="og:title" content="' . e($fullTitle) . '">'
        . '<meta property="og:description" content="' . e($desc) . '">'
        . ($isNoindex ? '' : '<meta property="og:url" content="' . e($canonical) . '">')
        . '<meta property="og:image" content="' . e($ogImage) . '">'
        . '<meta property="og:image:alt" content="' . e($fullTitle) . '">'
        . (str_contains($ogImage, 'logo-achegrupo-og') ? '<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:type" content="image/webp">' : '')
        . '<meta name="twitter:card" content="summary_large_image">'
        . '<meta name="twitter:title" content="' . e($fullTitle) . '">'
        . '<meta name="twitter:image" content="' . e($ogImage) . '">'
        . '<meta name="twitter:description" content="' . e($desc) . '">'
        . '<meta name="twitter:image:alt" content="' . e($fullTitle) . '">'
        . '<link rel="icon" type="image/x-icon" href="' . e(site_base()) . '/assets/favicon.ico?v=153">'
        . '<link rel="icon" type="image/png" sizes="32x32" href="' . e(site_base()) . '/assets/favicon-32.png?v=153">'
        . '<link rel="icon" type="image/png" sizes="192x192" href="' . e(site_base()) . '/assets/favicon-192.png?v=153">'
        . '<link rel="apple-touch-icon" sizes="180x180" href="' . e(site_base()) . '/assets/apple-touch-icon.png?v=153">';
    if (!empty($seo['schema'])) $head .= '<script type="application/ld+json">' . json_encode($seo['schema'], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) . '</script>';
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8">'
        . '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-8984384230879265" crossorigin="anonymous"></script>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($fullTitle) . '</title>' . $head
        . '<link rel="stylesheet" href="' . e(site_base()) . '/assets/style.css?v=247"><style>body{background:#f7f8f7;padding-bottom:86px}header{box-shadow:0 2px 12px rgba(0,0,0,.05);border-bottom:none}.hero{background:#fff;border-radius:24px;padding:22px 16px 10px;margin-top:8px;box-shadow:0 4px 20px rgba(0,0,0,.05);text-align:center}.hero h1{font-size:1.55rem}.search{background:#fff;border:2px solid #e6ebe8;border-radius:999px;padding:6px;box-shadow:0 6px 18px rgba(0,0,0,.06);align-items:center}.search input{border:none;background:transparent;padding:12px 16px;outline:none}.search .btn{border-radius:999px;background:#25D366;color:#063d24;padding:12px 22px}.cat-row{gap:14px;padding:18px 2px 8px}.cat-row a{background:transparent;border:none;flex-direction:column;display:flex;align-items:center;gap:6px;padding:0;font-size:.78rem;max-width:72px;text-align:center;white-space:normal}.cat-icon{width:56px;height:56px;border-radius:50%;background:#e9fbf0;display:grid;place-items:center;font-size:1.55rem;box-shadow:0 3px 10px rgba(0,0,0,.07);flex:none}section h2{border-left:5px solid #25D366;padding-left:10px;font-size:1.25rem}.card{border-radius:16px;padding:9px 11px;box-shadow:0 2px 8px rgba(0,0,0,.04);border-color:#edf0ee}.btn-join{background:#dcf8e7;color:#0a7a42;border-radius:999px;padding:9px 15px}.card-paid{grid-column:1/-1;border-radius:20px;box-shadow:0 8px 24px rgba(0,0,0,.08)}.card-paid .btn-join{background:#25D366;color:#fff}.bottom-nav{position:fixed;bottom:0;left:0;right:0;background:#fff;border-top:1px solid #e6ebe8;display:flex;justify-content:space-around;align-items:flex-end;padding:7px 4px 10px;z-index:60;box-shadow:0 -4px 16px rgba(0,0,0,.06)}.bottom-nav a{text-decoration:none;color:#5b6b62;font-weight:700;font-size:.72rem;display:flex;flex-direction:column;align-items:center;gap:2px;flex:1}.bottom-nav .b-icon{font-size:1.25rem;line-height:1}.bottom-nav a.b-center{color:#0a7a42}.bottom-nav a.b-center .b-icon{background:#25D366;color:#fff;width:46px;height:46px;border-radius:50%;display:grid;place-items:center;font-size:1.5rem;margin-top:-22px;box-shadow:0 6px 14px rgba(37,211,102,.45);border:3px solid #fff}footer{padding-bottom:30px}.ic{width:1.12em;height:1.12em;vertical-align:-.16em;flex:none} .ic-cat{width:30px;height:30px;color:#0a7a42} .ic-nav{width:22px;height:22px} .ic-h2{width:23px;height:23px;color:#128C7E} main{padding:20px 16px 10px} main section{margin:0 0 32px} section h2{display:flex;align-items:center;gap:9px;margin:28px 0 14px;font-size:1.28rem;letter-spacing:-.01em} .hero{padding:26px 18px 16px;margin-top:4px} .hero h1{margin:4px 0 16px} .cat-row{gap:16px;padding:20px 2px 4px} .cat-row a{max-width:76px} .cat-icon{background:#e9fbf0;border:1px solid #d7f2df;box-shadow:0 3px 10px rgba(10,122,66,.08)} .grid{grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px;align-items:stretch} .card{height:100%;min-height:80px;padding:12px 14px} .card-main{align-items:center} .card-info{min-width:0} .card-info h3{line-height:1.25} .card-info .meta{margin-top:2px} .badge-gold,.badge-verified,.badge-link,.badge-expired,.badge-garimpado{display:inline-flex;align-items:center;gap:4px;vertical-align:middle} .btn,.btn-sm{display:inline-flex;align-items:center;gap:6px;justify-content:center} .bottom-nav .b-icon{display:grid;place-items:center;line-height:1} .bottom-nav a.b-center .b-icon .ic{color:#fff;width:24px;height:24px} .box{margin:14px auto;padding:22px} .empty-state{text-align:center;display:grid;justify-items:center;gap:8px;padding:30px 20px} .empty-state .ic-empty{width:74px;height:74px;padding:16px;border-radius:50%;background:#e9fbf0;color:#0a7a42;box-sizing:border-box} .notif-box,.benefits-box{margin:16px 0} .row{padding:14px 0} .express-box,.expired-box,.offer-plans{margin-top:10px} footer{margin-top:36px} @media(max-width:560px){.grid{grid-template-columns:1fr}.card{min-height:0}section h2{font-size:1.18rem;margin:24px 0 12px}main section{margin:0 0 26px}}.site-header{display:block;position:sticky;top:0;z-index:50;background:#fff;box-shadow:0 2px 14px rgba(6,61,36,.07);border-bottom:1px solid #eef2ef;padding:0}.header-inner{max-width:980px;margin:0 auto;display:flex;align-items:center;gap:16px;padding:10px 16px}.brand{display:flex;align-items:center;flex:none;line-height:0}.brand-logo{height:56px;width:auto;display:block}.top-nav{margin-left:auto;display:flex;align-items:center;gap:8px;flex-wrap:nowrap}.top-nav a{text-decoration:none;white-space:nowrap}.nav-plain{color:#44564c;font-weight:600;font-size:.95rem;padding:9px 10px;border-radius:999px}.btn-divulgar{background:#25D366;color:#04331b!important;font-weight:800;font-size:.98rem;padding:12px 20px;border-radius:999px;box-shadow:0 4px 14px rgba(37,211,102,.45);letter-spacing:.01em}.btn-divulgar:active{transform:scale(.98)}@media(max-width:560px){.header-inner{gap:10px;padding:9px 12px}.brand-logo{height:46px}.nav-plain{padding:8px 6px;font-size:.9rem}.btn-divulgar{padding:11px 15px;font-size:.92rem}}@media(max-width:380px){.brand-logo{height:40px}.btn-divulgar{padding:10px 12px}}.card-v2{flex-direction:column;align-items:stretch;gap:0;padding:0;overflow:hidden}.card-photo{position:relative;display:block;line-height:0}.card-photo-img{width:100%;aspect-ratio:2/1;object-fit:cover;display:block;background:#f2f5f3}.card-body{padding:12px 14px 14px;display:grid;gap:10px}.card-v2 .card-main{display:block}.card-v2 .card-info h3{font-size:1.08rem;white-space:normal}.card-stats{display:flex;align-items:center;gap:5px;margin-top:3px}.btn-join-big{display:block;text-align:center;background:#25D366;color:#04331b;font-weight:800;font-size:1.12rem;padding:16px 18px;border-radius:14px;text-decoration:none;box-shadow:0 6px 16px rgba(37,211,102,.35);letter-spacing:.01em}.btn-join-big:active{transform:scale(.99)}.card-vip{border:3px solid #f7c948;background:linear-gradient(180deg,#fffbe8,#fff);box-shadow:0 10px 26px rgba(217,164,0,.22)}.btn-join-vip{background:linear-gradient(180deg,#ffd94d,#f7c948);color:#4a3200;box-shadow:0 6px 16px rgba(217,164,0,.4)}.vip-ribbon{position:absolute;top:10px;left:10px;display:inline-flex;align-items:center;gap:5px;background:linear-gradient(180deg,#ffd94d,#f5b800);color:#4a3200;font-weight:900;font-size:.92rem;letter-spacing:.06em;padding:7px 14px;border-radius:999px;box-shadow:0 4px 12px rgba(0,0,0,.28);border:1px solid #d9a400;line-height:1}.badge-vip{display:inline-flex;align-items:center;gap:5px;background:linear-gradient(180deg,#ffd94d,#f5b800);color:#4a3200;border:1px solid #d9a400;font-size:.85rem;font-weight:900;letter-spacing:.05em;border-radius:999px;padding:4px 12px;vertical-align:middle}.badge-vip-lg{font-size:1.05rem;padding:8px 18px}.detail-head{display:flex;gap:16px;align-items:center;margin:6px 0 4px}.detail-photo{width:118px;height:118px;border-radius:24px;object-fit:cover;flex:none;box-shadow:0 6px 18px rgba(0,0,0,.12);background:#f2f5f3}.detail-name{font-size:1.45rem;line-height:1.2;letter-spacing:-.01em}.detail-badges{margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center}.stats-line{margin-top:8px;color:#5b6b62;font-size:.95rem;display:flex;align-items:center;gap:5px;flex-wrap:wrap}.stats-line strong{color:#111b16}.btn-join-xl{font-size:1.25rem;padding:20px 18px;border-radius:16px;box-shadow:0 8px 20px rgba(18,140,126,.35)}@media(max-width:560px){.detail-head{gap:12px}.detail-photo{width:96px;height:96px;border-radius:20px}.detail-name{font-size:1.25rem}.btn-join-big{font-size:1.08rem;padding:15px}} .plan-benefits{border:1px solid #f7c948;background:#fff7db;border-radius:12px;padding:14px;margin:14px 0}.plan-benefits h2{margin:0 0 8px;font-size:1.05rem;border:none;padding:0}.plan-benefits p{margin:6px 0}.plan-benefits-list{display:block;margin:8px 0;line-height:1.55}.nav-bell{position:relative;display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;border-radius:50%;background:#e9fbf0;color:#0a7a42}.nav-bell .nav-badge{position:absolute;top:-4px;right:-6px}.panel-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.panel-head h1{margin:0;flex:1}.bell-btn{position:relative;display:inline-flex;align-items:center;gap:7px;background:#e9fbf0;color:#0a7a42;font-weight:800;text-decoration:none;padding:10px 16px;border-radius:999px}.bell-btn .nav-badge{position:static}.panel-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}.panel-tabs a{text-decoration:none;font-weight:700;color:#44564c;background:#eef2ef;padding:9px 16px;border-radius:999px}.panel-tabs a.on{background:#25D366;color:#04331b}.stat-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:12px 0}.stat-card{background:#f4faf6;border:1px solid #d7f2df;border-radius:14px;padding:14px;text-align:center}.stat-card strong{display:block;font-size:1.5rem;color:#0a7a42}.stat-card span{font-size:.85rem;color:#5b6b62}.ana-table{width:100%;border-collapse:collapse;font-size:.92rem}.ana-table th,.ana-table td{padding:8px 6px;border-bottom:1px solid #edf0ee;text-align:right}.ana-table th:first-child,.ana-table td:first-child{text-align:left}.ana-wrap{overflow-x:auto;max-width:100%} /* Pedido nº 22: responsivo travado — sem deslizar pros lados */ html,body{overflow-x:hidden!important;width:100%;max-width:100%} body{position:relative} *,*::before,*::after{box-sizing:border-box} img,video,iframe,embed,object,table,svg{max-width:100%} pre,code{max-width:100%;overflow-x:auto} main,footer,.header-inner,.hero,.box,.grid,.card,.card-body,.seo-text{min-width:0;max-width:100%} .grid{grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr))} .chips,.cat-row{max-width:100%} .search,.row,.detail-head,.stats-line,.link-line,.offer-plans,.expired-actions{flex-wrap:wrap} .search input,.update-link input,.box input,.box select,.box textarea{min-width:0;max-width:100%} .card-info,.meta,.box,.seo-text p,.seo-text li{overflow-wrap:break-word} .card-info h3{overflow-wrap:anywhere} .top-nav{min-width:0;flex-wrap:wrap;justify-content:flex-end} .brand{min-width:0;flex-shrink:1} .brand-logo{max-width:48vw;height:auto;max-height:56px;object-fit:contain} .banner-top,.card-banner,.card-photo-img{max-width:100%} @media(max-width:560px){.grid{grid-template-columns:1fr}.header-inner{flex-wrap:wrap}.brand-logo{max-height:46px}} @media(max-width:380px){.brand-logo{max-height:40px}} /* Pedido 40: logo maior no cabecalho */ /* Pedido 31: grade lado a lado, foto redonda, info embaixo */ .grid{grid-template-columns:repeat(2,1fr)!important;gap:12px} @media(min-width:640px){.grid{grid-template-columns:repeat(3,1fr)!important}} @media(min-width:960px){.grid{grid-template-columns:repeat(4,1fr)!important}} .card-v3{flex-direction:column;align-items:stretch;padding:14px 10px 10px;text-align:center;height:100%} .card-round{position:relative;display:block;width:96px;height:96px;margin:0 auto;line-height:0} .card-round-img{width:96px;height:96px;border-radius:50%;object-fit:cover;display:block;background:#f2f5f3;border:3px solid #e9fbf0;box-shadow:0 4px 14px rgba(6,61,36,.14)} .vip-ribbon-round{top:auto;bottom:-8px;left:50%;transform:translateX(-50%);font-size:.78rem;padding:5px 11px;white-space:nowrap} .new-ribbon-round{top:-4px;right:-14px;font-size:.72rem;padding:5px 10px} .card-info-box{margin-top:12px;background:#f2f5f3;border:1px solid #e2e8e5;border-radius:14px;padding:12px 10px;display:flex;flex-direction:column;gap:8px;flex:1} .card-v3 .card-main{display:block;text-align:center} .card-v3 .card-info h3{font-size:.98rem;white-space:normal;line-height:1.3} .card-v3 .card-stats{display:flex;align-items:center;justify-content:center;gap:4px;flex-wrap:wrap;margin-top:4px;font-size:.82rem} .card-v3 .card-stats strong{color:#0a7a42} .card-v3 .link-line{justify-content:center} .btn-join-card{display:block;margin-top:auto;text-align:center;background:#25D366;color:#04331b;font-weight:800;font-size:.98rem;padding:13px 10px;border-radius:12px;text-decoration:none;box-shadow:0 4px 12px rgba(37,211,102,.35)} .card-vip-lg{grid-column:span 2} .card-vip-lg .card-round,.card-vip-lg .card-round-img{width:128px;height:128px} .card-vip-lg .card-info h3{font-size:1.12rem} .card-vip-lg .btn-join-card{font-size:1.08rem;padding:16px 12px} @media(max-width:380px){.grid{gap:9px}.card-round,.card-round-img{width:84px;height:84px}.card-vip-lg .card-round,.card-vip-lg .card-round-img{width:112px;height:112px}} /* Pedido nº 29: estado LOGADO do cabecalho — botao Painel PEQUENO e discreto (substitui o botao grande de divulgar) + sininho ao lado */ .btn-painel{display:inline-flex;align-items:center;background:#e9fbf0;color:#0a7a42!important;font-weight:700;font-size:.88rem;padding:8px 14px;border-radius:999px;border:1px solid #d7f2df;line-height:1}.btn-painel:active{transform:scale(.98)} .top-nav .nav-bell{flex:none} @media(max-width:380px){.btn-painel{padding:7px 11px;font-size:.84rem}} /* Pedido nº 32: carrossel de banners retangulares na inicial + gestao no admin */ /* Pedido nº 72: carrossel logo abaixo do cabecalho, no topo da home */ .banner-carousel{margin:0 0 6px;max-width:100%} .bc-track{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;border-radius:16px;scrollbar-width:none;-webkit-overflow-scrolling:touch;box-shadow:0 4px 16px rgba(6,61,36,.10);background:#e9fbf0} .bc-track::-webkit-scrollbar{display:none} .bc-slide{flex:0 0 100%;scroll-snap-align:start;line-height:0;display:block;min-width:0} .bc-slide img{width:100%;aspect-ratio:3/1;object-fit:cover;display:block;background:#e9fbf0} .bc-dots{display:flex;gap:6px;justify-content:center;margin-top:8px} .bc-dot{width:9px;height:9px;border-radius:50%;border:none;background:#cfe3d6;cursor:pointer;padding:0} .bc-dot.on{background:#0a7a42} .banner-admin-thumb{width:100%;max-width:420px;aspect-ratio:3/1;object-fit:cover;border-radius:10px;display:block;margin:6px 0;border:1px solid #e2e8e5} .banner-admin-item{border-top:1px solid #edf0ee;padding:14px 0} /* Pedido 43: cartao inteiro clicavel + pagina do grupo organizada */ .card-clickable{position:relative;cursor:pointer;transition:transform .12s ease,box-shadow .12s ease}.card-clickable:active{transform:scale(.985)}.card-clickable .card-link{position:static;color:inherit;text-decoration:none}.card-clickable .card-link::after{content:"";position:absolute;inset:0;border-radius:inherit;z-index:1}.card-clickable .btn-join-card{position:relative;z-index:2}.detail-v2{max-width:680px;padding:0;overflow:hidden}.detail-back{display:inline-flex;align-items:center;gap:6px;text-decoration:none;color:#0a7a42;font-weight:700;font-size:.92rem;margin:2px 0 12px}.detail-hero{text-align:center;padding:22px 18px 18px;background:linear-gradient(180deg,#e9fbf0,#fff)}.detail-hero .banner-top{margin:-22px -18px 16px;width:calc(100% + 36px);max-width:none;border-radius:0}.detail-photo-lg{width:132px;height:132px;border-radius:50%;object-fit:cover;display:block;margin:0 auto;background:#f2f5f3;border:4px solid #fff;box-shadow:0 8px 22px rgba(6,61,36,.18)}.detail-hero .detail-name{font-size:1.55rem;margin:12px 0 0}.detail-cat{display:inline-block;margin-top:8px;background:#fff;border:1px solid #d7f2df;color:#0a7a42;font-weight:700;font-size:.85rem;padding:5px 13px;border-radius:999px;text-decoration:none}.detail-hero .detail-badges{justify-content:center}.detail-stats{display:flex;gap:10px;justify-content:center;margin:16px 0 4px;flex-wrap:wrap}.detail-stat{background:#fff;border:1px solid #e2e8e5;border-radius:14px;padding:10px 16px;min-width:118px}.detail-stat strong{display:block;font-size:1.25rem;color:#0a7a42;line-height:1.15}.detail-stat span{font-size:.8rem;color:#5b6b62}.detail-join{padding:4px 18px 20px}.detail-join .btn-join-xl{display:block;text-align:center;text-decoration:none}.detail-join .link-detail{text-align:center;margin:10px 0 0}.detail-section{border-top:1px solid #edf0ee;padding:18px}.detail-section h2{border:none;padding:0;margin:0 0 10px;font-size:1.15rem;display:block}.detail-section p{line-height:1.6;margin:0}.detail-section .rules-list{margin:0;padding-left:20px;line-height:1.6}.detail-help{padding:0 18px 18px}.detail-promo{margin:0 18px 20px;background:linear-gradient(180deg,#e9fbf0,#f4faf6);border:1px solid #d7f2df;border-radius:16px;padding:18px;text-align:center}.detail-promo h2{border:none;padding:0;margin:0 0 6px;font-size:1.15rem;display:block}.detail-promo p{margin:0 0 12px;color:#44564c;line-height:1.5}.detail-promo .btn{display:inline-block;text-decoration:none} /* Pedido nº 46: caixinha de notificacoes do sininho (so no cabecalho) + excluir grupo */ .bell-wrap{position:relative;display:inline-block}.bell-wrap summary{list-style:none;cursor:pointer}.bell-wrap summary::-webkit-details-marker{display:none}.bell-box{position:absolute;right:-6px;top:calc(100% + 10px);width:min(300px,calc(100vw - 20px));box-sizing:border-box;background:#fff;border:1px solid #e2e8e5;border-radius:16px;box-shadow:0 14px 34px rgba(6,61,36,.18);padding:10px 12px;z-index:120;text-align:left}.bell-box::before{content:"";position:absolute;top:-6px;right:22px;width:12px;height:12px;background:#fff;border-left:1px solid #e2e8e5;border-top:1px solid #e2e8e5;transform:rotate(45deg)}.bell-box-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;font-size:.92rem}.bell-box-head .btn-ghost{font-size:.78rem;padding:4px 8px;white-space:nowrap}.bell-list206{max-height:min(360px,58vh);overflow-y:auto;overflow-x:hidden}.bell-item{border-top:1px solid #edf0ee;padding:9px 0}.bell-item p{margin:3px 0;line-height:1.45}.bell-item206{border-top:1px solid #edf0ee;padding:7px 0}.bell-item206:first-child{border-top:none}.bell-sum206{display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;list-style:none;padding:2px 0}.bell-sum206::-webkit-details-marker{display:none}.bell-line206{font-size:.86rem;font-weight:700;color:#24352b;line-height:1.3;min-width:0;overflow-wrap:anywhere}.bell-when206{font-size:.72rem;color:#7a8a80;flex:none}.bell-sum206::after{content:"›";color:#0a7a42;font-weight:800;flex:none}.bell-item206[open] .bell-sum206::after{transform:rotate(90deg)}.bell-detail206{padding:4px 0 2px}.bell-detail206 p{margin:3px 0;line-height:1.4;font-size:.82rem;color:#40534a;overflow-wrap:anywhere;word-break:break-word}.bell-detail206 .bell-fix{font-size:.76rem;padding:6px 12px}.bell-fix{display:inline-block;background:#25D366;color:#063d24;font-weight:800;font-size:.82rem;letter-spacing:.02em;border-radius:999px;padding:8px 16px;text-decoration:none}.bell-fix:active{transform:scale(.98)}.bell-done{opacity:.65}.btn-excluir{background:#fff;color:#b3261e;border:1px solid #e5b4b0;font-weight:700}.btn-excluir:active{transform:scale(.98)}.del-form{display:inline-block;margin-top:8px}@media(max-width:560px){.detail-photo-lg{width:112px;height:112px}.detail-hero .detail-name{font-size:1.35rem}.detail-stat{min-width:104px;padding:9px 12px}} /* Pedido nº 47 (refina o nº 39): resumo curtinho e mosaico sem altura forcada */ .grid{display:block!important;column-count:2!important;column-gap:12px!important;column-fill:balance} @media(min-width:640px){.grid{column-count:3!important;column-gap:14px!important}} @media(min-width:960px){.grid{column-count:4!important}} .grid>.card{display:flex!important;width:100%!important;height:auto!important;min-height:0!important;margin:0 0 12px!important;break-inside:avoid;-webkit-column-break-inside:avoid;page-break-inside:avoid} .card-v3{height:auto!important;min-height:0!important} .card-v3 .card-info-box{flex:none!important} .card-v3 .card-info h3{min-height:0!important} .card-summary{display:block!important;min-height:0!important;-webkit-line-clamp:unset!important;overflow:visible!important} .card-v3 .btn-join-card{margin-top:2px!important} @media(max-width:380px){.grid{column-gap:9px}.grid>.card{margin-bottom:9px!important}} /* Pedido nº 48: foto quadrada pro redondinho + previa ao vivo no cadastro */ .photo-guide{border:1.5px dashed #25D366;background:#f4faf6;border-radius:14px;padding:12px 14px;margin:12px 0;line-height:1.5;font-size:.94rem;color:#24352b} .photo-guide strong{color:#0a7a42} .pv-wrap{margin:20px 0 6px} .pv-title{font-size:1.12rem;margin:0 0 4px;border:none;padding:0} .pv-card{max-width:250px;margin:10px auto 4px;cursor:default} .pv-card .btn-join-card{cursor:default} /* Pedido nº 63: FAQ em caixinhas expansíveis */ .faq-box{border:1px solid #e2e8e5;border-radius:14px;background:#fff;margin:10px 0;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.04)} .faq-box[open]{border-color:#bfe8cd;background:#fbfefd} .faq-q{list-style:none;cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 16px;font-weight:700;font-size:1rem;line-height:1.35;color:#111b16;-webkit-tap-highlight-color:transparent} .faq-q::-webkit-details-marker{display:none} .faq-q::marker{content:""} .faq-q::after{content:"";flex:none;width:10px;height:10px;border-right:2.5px solid #0a7a42;border-bottom:2.5px solid #0a7a42;transform:rotate(45deg);transition:transform .18s ease;margin-right:4px} .faq-box[open] .faq-q::after{transform:rotate(225deg)} .faq-q:active{background:#e9fbf0} .faq-a{margin:0!important;padding:12px 16px 16px;color:#44564c;line-height:1.6;border-top:1px solid #edf0ee} .faq-more{margin-top:14px!important} @media(max-width:560px){.faq-q{padding:14px;font-size:.98rem}.faq-a{padding:12px 14px 14px}} /* Pedido nº 88: icones um pouco maiores, aproveitando o espaco */ .ic{width:1.3em;height:1.3em} .ic-cat{width:40px;height:40px} .cat-icon{width:68px;height:68px} .cat-row a{max-width:88px;font-size:.82rem} .cat-row{gap:18px} .ic-nav{width:27px;height:27px} .ic-h2{width:28px;height:28px} .bottom-nav a.b-center .b-icon{width:54px;height:54px;margin-top:-26px} .bottom-nav a.b-center .b-icon .ic{width:30px;height:30px} .nav-bell{width:46px;height:46px} .empty-state .ic-empty{width:88px;height:88px;padding:20px} @media(max-width:380px){.cat-icon{width:62px;height:62px}.ic-cat{width:36px;height:36px}.cat-row a{max-width:80px}} /* Pedido nº 91: H1 invisivel na home (topo so com busca e categorias) */ .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0} .hero-type{display:inline-block;min-height:1.25em} .type-caret{display:inline-block;width:3px;height:.92em;background:#0a7a42;margin-left:4px;border-radius:2px;vertical-align:-.08em;animation:heroTypeBlink .75s step-end infinite} @keyframes heroTypeBlink{0%,100%{opacity:1}50%{opacity:0}} @media(prefers-reduced-motion:reduce){.type-caret{animation:none}} /* Pedido 115: selo PREMIUM no cartao pago */ .badge-premium{display:inline-flex;align-items:center;gap:5px;background:linear-gradient(180deg,#ffd94d,#f5b800);color:#4a3200;border:1px solid #d9a400;font-size:.78rem;font-weight:900;letter-spacing:.07em;border-radius:999px;padding:4px 12px;vertical-align:middle;box-shadow:0 3px 8px rgba(217,164,0,.28)} .card-premium-row{margin:6px 0 0;text-align:center} /* Pedido nº 116: categorias de volta ao tamanho MENOR compacto */ .cat-row{gap:10px;padding:12px 2px 4px} .cat-row a{max-width:64px;font-size:.74rem;gap:4px;line-height:1.2} .cat-icon{width:48px;height:48px} .ic-cat{width:26px;height:26px} .chips{gap:6px;padding:10px 0} .chips a{padding:6px 11px;font-size:.85rem} @media(max-width:380px){.cat-icon{width:44px;height:44px}.ic-cat{width:24px;height:24px}.cat-row a{max-width:60px}} /* Pedido nº 117: Meu Painel aprovado (mockup v1) — sem cabecalho/rodape do desenho */ .mp-wrap{max-width:680px;margin:0 auto} .mp-head h1{font-size:2rem;margin:4px 0 4px;letter-spacing:-.02em;color:#12211a} .mp-sub{color:#6b7a71;margin:0 0 18px;font-size:1.02rem} .mp-summary{display:flex;align-items:center;gap:18px;background:linear-gradient(120deg,#e6f9ec,#d9f5e3 55%,#eafaf0);border-radius:20px;padding:20px 22px;margin:0 0 18px;box-shadow:0 4px 16px rgba(10,122,66,.08)} .mp-stat{display:flex;align-items:center;gap:13px;flex:1;min-width:0} .mp-stat-ic{width:56px;height:56px;flex:none;border-radius:50%;background:#fff;display:grid;place-items:center;color:#12a150;box-shadow:0 3px 10px rgba(10,122,66,.12)} .mp-stat-ic .ic{width:28px;height:28px} .mp-stat strong{display:block;font-size:1.65rem;line-height:1.05;color:#12211a} .mp-stat span{color:#33463b;font-size:.98rem;line-height:1.25} .mp-divider{width:1px;align-self:stretch;background:#bfe6cd} .mp-card{background:#fff;border:1px solid #edf0ee;border-radius:20px;padding:18px;margin:0 0 16px;box-shadow:0 4px 14px rgba(6,61,36,.06)} .mp-card-expired{background:#f4f5f4} .mp-card-top{display:flex;gap:14px;align-items:flex-start} .mp-photo{width:74px;height:74px;border-radius:50%;object-fit:cover;flex:none;background:#e9fbf0} .mp-photo-fallback{width:74px;height:74px;border-radius:50%;flex:none;background:#e9fbf0;color:#0a7a42;display:grid;place-items:center;font-weight:900;font-size:1.5rem} .mp-card-main{flex:1;min-width:0} .mp-card-head{display:flex;align-items:flex-start;gap:8px;justify-content:space-between} .mp-card-head h3{margin:2px 0 0;font-size:1.12rem;line-height:1.25;overflow-wrap:anywhere} .mp-badge{flex:none;display:inline-flex;align-items:center;gap:5px;font-size:.78rem;font-weight:800;padding:6px 11px;border-radius:999px;white-space:nowrap} .mp-badge-premium{background:#fdf0c0;color:#8a6d00} .mp-badge-free{background:#dcf8e7;color:#0a7a42} .mp-badge-expired{background:#e8eae9;color:#5b6b62} .mp-badge-other{background:#eef2ef;color:#44564c} .mp-line{display:flex;align-items:center;gap:7px;color:#33463b;margin-top:7px;font-size:.98rem} .mp-line .ic{color:#8a9a90} .mp-bar{height:7px;border-radius:99px;background:#e6ebe8;margin:9px 0 2px 31px;overflow:hidden} .mp-bar i{display:block;height:100%;border-radius:99px;background:#2ecc71} .mp-card-expired .mp-bar i{background:#c3cbc6} .mp-meta{color:#6b7a71;font-size:.86rem;margin-top:10px;line-height:1.5} .mp-actions{display:flex;gap:9px;margin-top:15px;flex-wrap:wrap} .mp-actions form{display:contents} .mp-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;text-decoration:none;font-weight:800;font-size:.95rem;padding:13px 10px;border-radius:13px;border:none;cursor:pointer;text-align:center} .mp-btn-primary{background:#12a150;color:#fff!important;box-shadow:0 4px 12px rgba(18,161,80,.30)} .mp-btn-ghost{background:#f0f2f1;color:#24352b!important} .mp-btn-del{background:#f0f2f1;color:#7a2a24!important} .mp-btn-small{flex:0 1 auto;padding:13px 16px} details.mp-edit{flex:0 1 auto} details.mp-edit[open]{flex:1 1 100%;order:5} details.mp-edit summary{list-style:none} details.mp-edit summary::-webkit-details-marker{display:none} .mp-edit-form{margin-top:12px;display:grid;gap:9px} .mp-edit-form label{font-weight:700;font-size:.9rem;display:grid;gap:5px} .mp-edit-form input,.mp-edit-form select,.mp-edit-form textarea{padding:11px;border:1.5px solid #dfe6e1;border-radius:11px;font:inherit;width:100%} .mp-plans{margin-top:13px;border-top:1px solid #edf0ee;padding-top:12px} .mp-empty{background:#fff;border:1.5px dashed #bfe8cd;border-radius:20px;padding:38px 22px;text-align:center;display:grid;justify-items:center;gap:9px} .mp-empty .ic-empty{width:84px;height:84px;padding:19px;border-radius:50%;background:#e9fbf0;color:#0a7a42;box-sizing:border-box} .mp-empty h2{margin:0;border:none;padding:0;font-size:1.3rem} .mp-empty p{margin:0;color:#5b6b62;line-height:1.55;max-width:420px} @media(max-width:420px){.mp-badge{font-size:.7rem;padding:5px 8px}.mp-photo,.mp-photo-fallback{width:62px;height:62px}.mp-stat strong{font-size:1.4rem}.mp-summary{padding:16px;gap:12px}} /* Pedido nº 123: cartao compacto, botao Analises e botoes alinhados */ .mp-line-stats{color:#6b7a71;font-size:.9rem;font-weight:600;margin-top:6px} .mp-line-stats .ic{color:#9db3a5;width:1.05em;height:1.05em} .mp-actions{display:flex;gap:8px;margin-top:15px;flex-wrap:wrap;align-items:stretch} .mp-actions form{display:contents} .mp-actions .mp-btn{flex:1 1 0;min-height:47px;height:100%;box-sizing:border-box;padding:12px 6px;font-size:.9rem;line-height:1.15;white-space:normal} .mp-actions .mp-btn-small{flex:1 1 0} .mp-actions details.mp-edit,.mp-actions details.mp-ana{flex:1 1 0;min-width:0} .mp-actions details.mp-edit:not([open])>summary,.mp-actions details.mp-ana:not([open])>summary{width:100%;height:100%} details.mp-ana summary{list-style:none;cursor:pointer} details.mp-ana summary::-webkit-details-marker{display:none} details.mp-ana[open]{flex:1 1 100%;order:6} details.mp-edit[open]{flex:1 1 100%;order:5} .mp-ana-body{margin-top:12px;border-top:1px solid #edf0ee;padding-top:11px;width:100%} details.mp-ana[open]>summary{width:100%} @media(max-width:420px){.mp-actions{gap:6px}.mp-actions .mp-btn{font-size:.84rem;padding:11px 4px;min-height:45px}} /* Pedido nº 129: Meu Painel APROVADO v2 — SO o interior (cabecalho/rodape do site ficam); botoes em DUAS FILEIRAS ALINHADAS, mesma altura */ .mp-photo,.mp-photo-fallback{width:82px;height:82px} .mp-bar{margin:9px 0 2px} .mp-time-line{margin-top:14px} .mp-cat-line{margin-top:7px} .mp-actions{display:block;margin-top:15px} .mp-row{display:grid;gap:9px} .mp-row+.mp-row{margin-top:9px} .mp-row1{grid-template-columns:1fr 1fr} .mp-row1-single{grid-template-columns:1fr} .mp-row2{grid-template-columns:1fr 1fr 1fr} .mp-row .mp-btn{width:100%;height:48px;min-height:48px;max-height:48px;padding:0 8px;font-size:.93rem;line-height:1.15;box-sizing:border-box} .mp-row form{display:flex} .mp-row form .mp-btn{flex:1} .mp-row details.mp-edit,.mp-row details.mp-ana{display:flex;min-width:0} .mp-row details.mp-edit:not([open])>summary,.mp-row details.mp-ana:not([open])>summary{width:100%;height:48px} .mp-row details.mp-edit[open],.mp-row details.mp-ana[open]{grid-column:1/-1} .mp-btn-share{background:#fff;border:1.5px solid #12a150;color:#0a7a42!important;box-shadow:none} .mp-row2 .mp-btn-ghost{background:#fff;border:1px solid #e6ebe8;color:#24352b!important} .mp-row2 .mp-btn-del{background:#fff;border:1px solid #f0d9d6;color:#d43a31!important} .mp-hint{display:flex;align-items:center;gap:12px;background:linear-gradient(120deg,#e6f9ec,#eafaf0);border-radius:16px;padding:14px 16px;margin:0 0 16px} .mp-hint-ic{width:44px;height:44px;flex:none;border-radius:50%;background:#fdf0c0;color:#c79a00;display:grid;place-items:center} .mp-hint-ic .ic{width:23px;height:23px} .mp-hint p{margin:0;font-size:.97rem;line-height:1.4;color:#24352b} @media(max-width:420px){.mp-row{gap:7px}.mp-row+.mp-row{margin-top:7px}.mp-row .mp-btn{font-size:.86rem;height:46px;min-height:46px;max-height:46px}.mp-row details.mp-edit:not([open])>summary,.mp-row details.mp-ana:not([open])>summary{height:46px}} /* Pedido nº 192: bloco de RANKING em destaque em cada cartao do Meu Painel */ .mp-rank192{display:flex;align-items:center;gap:11px;margin-top:13px;background:linear-gradient(120deg,#fff7db,#fdf0c0);border:1.5px solid #f0d48a;border-radius:14px;padding:11px 13px;text-decoration:none;color:#4a3200;box-shadow:0 3px 10px rgba(217,164,0,.14)} .mp-rank192:active{transform:scale(.99)} .mp-rank192-ic{flex:none;width:40px;height:40px;border-radius:50%;background:#fff;display:grid;place-items:center;color:#d9a400;box-shadow:0 2px 7px rgba(217,164,0,.25)} .mp-rank192-ic .ic{width:22px;height:22px} .mp-rank192-txt{flex:1;min-width:0;line-height:1.35} .mp-rank192-txt strong{display:block;font-size:1.02rem;color:#3d2f00} .mp-rank192-txt span{font-size:.88rem;color:#6b5a1e} .mp-rank192-arrow{flex:none;color:#b8860b;font-size:1.35rem;font-weight:700} .mp-rank192-off{background:#eef6f1;border-color:#cfe8d8;color:#24352b;box-shadow:none} .mp-rank192-off .mp-rank192-ic{color:#0a7a42;box-shadow:0 2px 7px rgba(10,122,66,.14)} .mp-rank192-off .mp-rank192-txt strong{color:#12211a} .mp-rank192-off .mp-rank192-txt span{color:#5b6b62} .mp-rank192-off .mp-rank192-arrow{color:#0a7a42} /* Pedido 132: Premium em carrossel + Em Alta/Recentes em lista vertical */ .card-premium{border:3px solid #f7c948;background:linear-gradient(180deg,#fffbe8,#fff);box-shadow:0 10px 26px rgba(217,164,0,.22)} .btn-join-premium{background:linear-gradient(180deg,#ffd94d,#f7c948)!important;color:#4a3200!important;box-shadow:0 6px 16px rgba(217,164,0,.4)} .premium-carousel{max-width:100%} .premium-track{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;-webkit-overflow-scrolling:touch;padding:4px 2px 8px} .premium-track::-webkit-scrollbar{display:none} .premium-slide{flex:0 0 100%;scroll-snap-align:start;min-width:0;padding:0 4px;display:flex} .premium-slide .card{flex:1 1 auto;width:100%;max-width:520px;margin:0 auto} .premium-dots{display:flex;gap:6px;justify-content:center;margin-top:2px} .premium-dot{width:9px;height:9px;border-radius:50%;border:none;background:#e8d48a;cursor:pointer;padding:0} .premium-dot.on{background:#d9a400} .premium-hint{text-align:center;color:#8a6d00;font-size:.85rem;font-weight:700;margin:7px 0 0} .home-list{display:flex!important;flex-direction:column;gap:12px;column-count:auto!important} .home-list .card-v3{flex-direction:row!important;align-items:center!important;text-align:left!important;height:auto!important;padding:12px 14px!important;gap:12px} .home-list .card-round{width:76px;height:76px;margin:0;flex:none} .home-list .card-round-img{width:76px;height:76px} .home-list .card-info-box{margin-top:0!important;flex:1 1 auto!important;min-width:0} .home-list .card-v3 .card-main{display:block;text-align:left} .home-list .card-v3 .card-info h3{min-height:0!important;text-align:left;font-size:1rem} .home-list .card-v3 .card-stats{justify-content:flex-start!important} .home-list .card-premium-row{text-align:left} .home-list .card-summary{text-align:left} .home-list .btn-join-card{margin-top:6px!important} .home-more{margin-top:12px} .home-more summary{list-style:none;cursor:pointer;display:block;text-align:center;background:#e9fbf0;color:#0a7a42;font-weight:800;font-size:.98rem;padding:13px 16px;border-radius:12px;border:1px solid #d7f2df} .home-more summary::-webkit-details-marker{display:none} .home-more .home-list{margin-top:12px} @media(max-width:380px){.home-list .card-round,.home-list .card-round-img{width:64px;height:64px}.home-list .card-v3{padding:10px 11px!important;gap:10px}} /* Pedido nº 133: secao Premium no design APROVADO v4 — carrossel logo abaixo das categorias, cartao mais ESTREITO que a tela (o proximo aparece pela metade, convidando a deslizar) */ .home-premium h2{border-left:none;padding-left:0} .premium-head{display:flex;align-items:center;gap:10px;margin:26px 0 12px;flex-wrap:wrap} .premium-crown{color:#d9a400;display:grid;place-items:center;flex:none} .premium-crown .ic{width:30px;height:30px} .premium-head h2{margin:0;font-size:1.55rem;letter-spacing:-.01em} .premium-sub{color:#7c8a81;font-size:.94rem;font-weight:600} .premium-track{gap:12px;padding:8px 2px 12px;scroll-padding-left:2px} .premium-slide{flex:0 0 86%;max-width:520px;padding:0;display:flex} @media(min-width:700px){.premium-slide{flex-basis:47%}} .pcard{position:relative;flex:1 1 auto;width:100%;background:linear-gradient(140deg,#fffdf5 0%,#fff8e6 58%,#fffdf7 100%);border:1.5px solid #e6c566;border-radius:22px;padding:18px 16px 16px;box-shadow:0 10px 24px rgba(190,145,20,.15);overflow:hidden;display:flex;flex-direction:column} .pcard::before{content:"";position:absolute;top:-52px;right:-52px;width:160px;height:160px;border-radius:50%;background:radial-gradient(circle,rgba(247,201,72,.42),rgba(247,201,72,0) 70%);pointer-events:none} .pcard-top{display:flex;gap:14px;align-items:flex-start;position:relative} .pcard-photo{flex:none;line-height:0} .pcard-photo img{width:104px;height:104px;border-radius:50%;object-fit:cover;display:block;background:#fdf3d0;border:3px solid #e9c766;box-shadow:0 0 0 3px #fff3cf,0 6px 14px rgba(190,145,20,.25)} .pcard-head{flex:1;min-width:0} .pcard-badge-row{margin:0 0 8px;text-align:right} .pcard .badge-premium{background:linear-gradient(180deg,#ffd94d,#f0b90b);border-color:#d9a400;box-shadow:0 3px 8px rgba(217,164,0,.30)} .pcard-name{font-family:Georgia,Times New Roman,serif;font-size:1.48rem;line-height:1.16;font-weight:700;color:#14231a;margin:0;overflow-wrap:break-word} .pcard-summary{margin:8px 0 0;color:#5c665e;font-size:.97rem;line-height:1.45} .pcard-clicks{margin:auto 0 0;padding-top:14px;color:#77837a;font-size:.92rem;display:flex;align-items:center;gap:6px;position:relative} .pcard-clicks .ic{width:1.15em;height:1.15em} .pcard-join{position:relative;z-index:2;margin-top:10px;display:flex;align-items:center;justify-content:center;gap:8px;background:#1fb457;color:#fff;font-weight:800;font-size:1.06rem;padding:15px 16px;border-radius:13px;text-decoration:none;box-shadow:0 6px 16px rgba(31,180,87,.35)} .pcard-join:active{transform:scale(.99)} .pcard-join .ic{width:1.2em;height:1.2em} .premium-dots{gap:7px;margin-top:4px} .premium-dot{width:8px;height:8px;background:#eadfae;transition:all .2s ease} .premium-dot.on{width:22px;border-radius:99px;background:#d9a400} .premium-hint{color:#9a958a;font-size:.88rem;font-weight:600} @media(max-width:380px){.pcard-photo img{width:88px;height:88px}.pcard-name{font-size:1.3rem}.premium-head h2{font-size:1.4rem}} /* Pedido nº 185: gaveta lateral */ .hamb-btn{flex:none;display:flex;flex-direction:column;justify-content:center;gap:5px;width:42px;height:42px;padding:10px;border:none;border-radius:50%;background:#e9fbf0;cursor:pointer}.hamb-btn span{display:block;height:2.5px;border-radius:2px;background:#0a7a42}.hamb-btn:active{transform:scale(.96)}.drawer-overlay{position:fixed;inset:0;background:rgba(6,40,24,.45);z-index:90}.side-drawer{position:fixed;top:0;left:0;bottom:0;width:min(300px,84vw);background:#fff;z-index:95;transform:translateX(-105%);transition:transform .25s ease;box-shadow:8px 0 28px rgba(6,61,36,.18);overflow-y:auto;padding:16px}.side-drawer.open{transform:translateX(0)}.drawer-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}.drawer-head strong{font-size:1.15rem;color:#12211a}.drawer-close{border:none;background:#eef2ef;width:38px;height:38px;border-radius:50%;font-size:1.3rem;cursor:pointer;color:#24352b;line-height:1}.drawer-block h3{margin:12px 0 8px;font-size:.95rem;color:#0a7a42;text-transform:uppercase;letter-spacing:.05em}.drawer-cat{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:11px 10px;border-bottom:1px solid #edf0ee;color:#24352b;text-decoration:none;font-weight:600}.drawer-cat:active{background:#e9fbf0}.drawer-expand{margin-top:12px;width:100%;background:#e9fbf0;color:#0a7a42;border:1px solid #d7f2df;font-weight:800;padding:11px;border-radius:999px;cursor:pointer;font-size:.92rem}.header-inner{flex-wrap:nowrap!important}.top-nav{flex-wrap:nowrap!important;margin-left:auto}</style>' . ($isAdminPage ? '<style>body{padding-bottom:24px}</style>' : '') . '</head><body>'
        . ($isAdminPage ? '' : '<header class="site-header"><div class="header-inner">' . $drawer185 . '<a class="brand" href="' . e(site_base()) . '/" aria-label="AcheLinks Grupos WhatsApp — início"><img class="brand-logo" src="' . e(site_base()) . '/assets/logo-achelinks-grupos-whatsapp.webp?v=153" alt="AcheLinks — Grupos WhatsApp" width="2646" height="763"></a><nav class="top-nav" aria-label="Principal">' . $auth . '</nav></div></header>' . $drawerPanel185)
        . '<main>' . $body . '</main>'
        . ($isAdminPage ? '' : '<footer class="footer231"><div class="footer231-inner">'
        // Pedido nº 231: rodape completo no modelo enviado pelo dono (estrutura dele, informacoes NOSSAS): fundo escuro, frase de apresentacao no topo, colunas de links com titulo em verde e linha final de direitos. So links de paginas que existem de verdade no site.
        . '<p class="footer231-intro"><strong>AcheLinks Grupos WhatsApp</strong> — encontre grupos de WhatsApp por categoria e entre em 1 clique pelo link oficial de convite, ou divulgue o seu grupo grátis e apareça pra todo o Brasil. Conteúdo adulto fica somente na área separada Adulto 18+, com confirmação de maioridade.</p>'
        . '<div class="footer231-cols">'
        . '<nav class="footer231-col" aria-label="Produto"><h3>Produto</h3><a href="?p=cadastrar-grupo">Divulgar grupo</a><a href="?p=painel">Meu Painel</a><a href="' . e(site_base()) . '/#premium">Grupos Premium</a><a href="?p=planos">Planos de destaque</a><a href="?p=compartilhar">Compartilhe e ganhe</a></nav>'
        . '<nav class="footer231-col" aria-label="Conteúdo"><h3>Conteúdo</h3><a href="https://achelinks.com.br/">Blog AcheLinks</a><a href="?p=ranking">Ranking</a><a href="' . e(site_base()) . '/#categorias">Categorias</a><a href="' . e(category_url('Adulto 18+')) . '">Espaço +18</a></nav>'
        . '<nav class="footer231-col" aria-label="Institucional"><h3>Institucional</h3><a href="' . e(site_base()) . '/termos/">Termos de Uso</a><a href="' . e(site_base()) . '/privacidade/">Política de Privacidade</a><a href="' . e(site_base()) . '/sobre/">Sobre</a><a href="' . e(site_base()) . '/contato/">Contato</a><a href="' . e(site_base()) . '/#faq">FAQ</a></nav>'
        . '</div>'
        . '<p class="footer231-legal">© AcheLinks Grupos WhatsApp · Todos os direitos reservados · Feito no Brasil</p>'
        . '</div></footer>')
        . ($isAdminPage ? '' : '<nav class="bottom-nav"><a href="' . e(site_base()) . '/"><span class="b-icon">' . icon_svg('home', 'ic ic-nav') . '</span>Início</a><a class="b-center" href="?p=cadastrar-grupo"><span class="b-icon">' . icon_svg('plus', 'ic ic-nav') . '</span>Divulgar</a><a href="?p=painel"><span class="b-icon">' . icon_svg('user', 'ic ic-nav') . '</span>Meu Painel</a></nav>') . ($isAdminPage ? '' : shopee_flow_script()) . ($isAdminPage ? '' : cookie_consent_176()) . '</body></html>';
}


// Pedido nº 176: AVISO DE COOKIES LEVE (LGPD). Barrinha discreta fixa
// ACIMA do menu inferior (nao bloqueia a navegacao, nao e pop-up):
// texto curto, Aceitar / Recusar / Configurar. A escolha fica salva por
// 1 ano (localStorage + cookie achegrupo_consent) e o aviso NAO volta
// nas visitas seguintes. Cookies ESSENCIAIS (login, seguranca e o
// intervalo da Shopee) ficam SEMPRE ligados; cookies de ANALISE e de
// ANUNCIO so podem ligar DEPOIS do aceite — qualquer script futuro
// dessas categorias deve conferir window.AGConsent antes de carregar.
function cookie_consent_176(): string {
    $css = '<style>'
        . '.ck176{position:fixed;left:10px;right:10px;bottom:92px;z-index:95;max-width:680px;margin:0 auto;background:#fff;border:1px solid #d7e5dc;border-radius:16px;box-shadow:0 10px 30px rgba(6,61,36,.18);padding:13px 15px;font-size:.88rem;color:#24352b;line-height:1.45}'
        . '.ck176 p{margin:0 0 10px}.ck176 a{color:#0a7a42;font-weight:700}'
        . '.ck176-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}'
        . '.ck176 button{font:inherit;cursor:pointer;border-radius:999px;padding:9px 16px;font-weight:800}'
        . '.ck176-ok{background:#25D366;color:#04331b;border:none;box-shadow:0 4px 12px rgba(37,211,102,.35)}'
        . '.ck176-no{background:#fff;color:#44564c;border:1px solid #cfdcd3}'
        . '.ck176-cfg{background:none;border:none;color:#0a7a42;text-decoration:underline;padding:9px 6px}'
        . '.ck176-panel{border-top:1px solid #edf0ee;margin-top:10px;padding-top:10px;display:none}'
        . '.ck176-panel.open{display:block}'
        . '.ck176-panel label{display:flex;align-items:center;gap:8px;margin:7px 0;font-weight:600}'
        . '.ck176-panel .meta{font-weight:400}'
        . '@media(max-width:380px){.ck176{bottom:88px;padding:11px 12px}.ck176 button{padding:8px 13px}}'
        . '</style>';
    $html = '<div class="ck176" id="ck176" role="region" aria-label="Aviso de cookies" hidden>'
        . '<p>Usamos cookies pra manter você conectado e melhorar o site. Os essenciais ficam sempre ligados; análise e anúncios, só com o seu aceite. <a href="' . e(site_base()) . '/privacidade/">Política de Privacidade e Cookies</a></p>'
        . '<div class="ck176-row"><button type="button" class="ck176-ok" id="ck176Ok">Aceitar</button>'
        . '<button type="button" class="ck176-no" id="ck176No">Recusar</button>'
        . '<button type="button" class="ck176-cfg" id="ck176Cfg">Configurar</button></div>'
        . '<div class="ck176-panel" id="ck176Panel">'
        . '<label><input type="checkbox" checked disabled> Essenciais <span class="meta">(login, segurança, intervalo da Shopee — sempre ligados)</span></label>'
        . '<label><input type="checkbox" id="ck176An"> Análise <span class="meta">(medir visitas e melhorar o site)</span></label>'
        . '<label><input type="checkbox" id="ck176Ad"> Anúncios <span class="meta">(publicidade personalizada, quando existir)</span></label>'
        . '<div class="ck176-row" style="margin-top:8px"><button type="button" class="ck176-ok" id="ck176Save">Salvar escolhas</button></div>'
        . '</div></div>';
    $js = '<script>(function(){'
        . 'var KEY="achegrupo_cookie_consent_v1";var saved=null;'
        . 'try{saved=JSON.parse(localStorage.getItem(KEY)||"null");}catch(e){}'
        . 'if(!saved){var m=document.cookie.match(/(?:^|; )achegrupo_consent=([^;]*)/);if(m){try{saved=JSON.parse(decodeURIComponent(m[1]));}catch(e){}}}'
        . 'window.AGConsent=saved||{essenciais:true,analise:false,anuncios:false};'
        . 'if(saved)return;'
        . 'var bar=document.getElementById("ck176");if(!bar)return;bar.hidden=false;'
        . 'function save(c){window.AGConsent=c;try{localStorage.setItem(KEY,JSON.stringify(c));}catch(e){}'
        . 'try{document.cookie="achegrupo_consent="+encodeURIComponent(JSON.stringify(c))+";max-age=31536000;path=/;SameSite=Lax"+(location.protocol==="https:"?";Secure":"");}catch(e){}'
        . 'bar.hidden=true;try{document.dispatchEvent(new CustomEvent("ag-consent",{detail:c}));}catch(e){}}'
        . 'document.getElementById("ck176Ok").addEventListener("click",function(){save({essenciais:true,analise:true,anuncios:true,em:new Date().toISOString()});});'
        . 'document.getElementById("ck176No").addEventListener("click",function(){save({essenciais:true,analise:false,anuncios:false,em:new Date().toISOString()});});'
        . 'document.getElementById("ck176Cfg").addEventListener("click",function(){document.getElementById("ck176Panel").classList.toggle("open");});'
        . 'document.getElementById("ck176Save").addEventListener("click",function(){save({essenciais:true,analise:!!document.getElementById("ck176An").checked,anuncios:!!document.getElementById("ck176Ad").checked,em:new Date().toISOString()});});'
        . '})();</script>';
    return $css . $html . $js;
}

// Pedido nº 77: script do fluxo Shopee em 2 cliques. So entra na pagina
// quando a estrategia esta ATIVA. Intercepta o clique em Entrar no grupo:
// sem a marcacao, marca o cookie (validade do admin), conta o clique da
// Shopee no servidor (beacon, sem sair da pagina) e abre o link de
// aplicativo da Shopee (app no celular); a pagina do AcheLinks Grupos WhatsApp fica aberta
// atras. Com a marcacao, nao intercepta: o clique segue pro ?p=entrar,
// que vai direto pro grupo.
function shopee_flow_script(): string {
    if (!shopee_strategy_active()) return '';
    $cfg = json_encode(['link' => shopee_app_link(), 'hours' => shopee_cookie_hours(), 'base' => site_base() . '/'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '<script>(function(){var C=' . $cfg . ';function get(){var m=document.cookie.match(/(?:^|; )achegrupo_shopee=([^;]*)/);if(m){var ct=+decodeURIComponent(m[1])||0;if(ct>0&&(Date.now()-ct*1000)<C.hours*3600*1000)return true;}try{var t=+localStorage.getItem("ag_shopee_ts")||0;return t>0&&(Date.now()-t<C.hours*3600*1000);}catch(e){return false;}}function set(){var now=Date.now();try{document.cookie="achegrupo_shopee="+(Math.floor(now/1000))+"; path=/; max-age="+(C.hours*3600)+"; SameSite=Lax";}catch(e){}try{localStorage.setItem("ag_shopee_ts",String(now));}catch(e){}}document.addEventListener("click",function(ev){var a=ev.target&&ev.target.closest?ev.target.closest("a"):null;if(!a)return;var href=a.getAttribute("href")||"";if(!/[?&]p=entrar(&|$)/.test(href))return;if(get())return;ev.preventDefault();ev.stopPropagation();set();var idm=href.match(/[?&]id=(\d+)/);var id=idm?idm[1]:"0";var url=C.base+"?p=shopee&via=js&id="+encodeURIComponent(id);try{if(navigator.sendBeacon){navigator.sendBeacon(url);}else{fetch(url,{keepalive:true,credentials:"same-origin"}).catch(function(){});}}catch(e){}var w=document.createElement("a");w.href=C.link;w.target="_blank";w.rel="nofollow sponsored noopener";document.body.appendChild(w);w.click();w.remove();},true);})();</script>';
}

function fetch_groups(string $where, array $params, string $order, int $limit = 60, bool $countImpressions = true): array {
    // Pedido nº 2: grupo com link quebrado sai de todas as listas ate o dono atualizar o link.
    $st = db()->prepare("SELECT * FROM groups_whats WHERE status='approved' AND (link_status IS NULL OR link_status != 'broken') AND " . visible_sql() . " AND $where ORDER BY $order LIMIT $limit");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // Pedido nº 146: o MESMO convite nunca aparece 2x na mesma lista
    // (duplicado de cadastro com o mesmo link de convite so mostra a
    // primeira ocorrencia, na ordem da consulta).
    $seenInv146 = [];
    $rows = array_values(array_filter($rows, function ($g) use (&$seenInv146) {
        $code = invite_code((string)($g['invite_url'] ?? ''));
        if ($code === '') return true;
        if (isset($seenInv146[$code])) return false;
        $seenInv146[$code] = true;
        return true;
    }));
    // Pedido nº 115: pool da rotacao busca mais grupos do que exibe; com
    // $countImpressions=false a impressao (nº 27) e registrada so pros
    // grupos SELECIONADOS pra tela, por quem chamou.
    if ($countImpressions) record_impressions($rows); // pedido nº 27: exibicao real do cartao = impressao
    return $rows;
}

if ($p === 'categoria') {
    $catName = category_from_slug((string)($_GET['slug'] ?? ''));
    if ($catName === null) { http_response_code(404); layout('Categoria não encontrada', '<section class="box"><h1>Categoria não encontrada</h1><p><a href="?p=home">Ver todas as categorias</a></p></section>', ['robots'=>'noindex,follow']); exit; }
    $_GET['cat'] = $catName; $p = 'home';
}
if ($p === 'guia') {
    $slug = (string)($_GET['slug'] ?? '');
    $all = guides();
    if (!isset($all[$slug])) { http_response_code(404); layout('Guia não encontrado', '<section class="box"><h1>Guia não encontrado</h1><p><a href="?p=home">Voltar ao início</a></p></section>', ['robots'=>'noindex,follow']); exit; }
    [$gTitle,$gDesc,$gHtml] = $all[$slug];
    $links = '';
    foreach ($all as $gs => $gv) { if ($gs !== $slug) $links .= '<li><a href="' . e(site_base()) . '/guia/' . $gs . '/">' . e($gv[0]) . '</a></li>'; }
    $schema = ['@context'=>'https://schema.org','@graph'=>[
        ['@type'=>'Article','headline'=>$gTitle,'description'=>$gDesc,'inLanguage'=>'pt-BR','mainEntityOfPage'=>site_base().'/guia/'.$slug.'/','publisher'=>['@type'=>'Organization','name'=>'AcheLinks Grupos WhatsApp','url'=>site_base().'/','logo'=>site_base().'/assets/logo-achegrupo-empilhada.webp?v=50']],
        ['@type'=>'BreadcrumbList','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'AcheLinks Grupos WhatsApp','item'=>site_base().'/'],['@type'=>'ListItem','position'=>2,'name'=>'Guias','item'=>site_base().'/guia/como-entrar-em-grupo-de-whatsapp/'],['@type'=>'ListItem','position'=>3,'name'=>$gTitle,'item'=>site_base().'/guia/'.$slug.'/']]],
    ]];
    layout($gTitle, '<article class="box seo-text"><nav class="crumbs" aria-label="Trilha"><a href="' . e(site_base()) . '/">Início</a> &rsaquo; <span>Guias</span> &rsaquo; <span aria-current="page">' . e($gTitle) . '</span></nav><h1>' . e($gTitle) . '</h1>' . $gHtml . '<h2>Continue aprendendo</h2><ul>' . $links . '</ul><p><a class="btn" href="?p=home">Encontrar grupos de WhatsApp</a></p></article>', ['description'=>$gDesc,'canonical'=>site_base().'/guia/'.$slug.'/','schema'=>$schema]);
    exit;
}
if ($p === 'home') {
    maybe_seed_garimpados3(); // pedido nº 59: terceira leva (Adulto +18), uma unica vez, com marcador
    maybe_seed_garimpados4(); // pedido nº 156: quarta leva de garimpados, uma unica vez, com marcador
    maybe_seed_garimpados5(); // pedido nº 250: quinta leva de garimpados (fechar 200 no ar), uma unica vez, com marcador
    maybe_seed_garimpados6(); // pedido nº 371: sexta leva de 50 garimpados, uma unica vez, com marcador
    maybe_backfill_photos_160(); // pedido nº 160: varredura da foto real dos grupos sem foto, em lotes, com marcador
    process_free_expiry(20); // pedido nº 5: avisos de dia gratis acabando / grupo saiu do ar
    process_expiry_offers(20); // pedido nº 7: oferta automatica pro plano pago acabando (2 dias)
    revalidate_due_links(2); // pedido nº 2: revalidacao periodica durante as visitas
    bump('visit');
    $q = trim($_GET['q'] ?? '');
    $cat = $_GET['cat'] ?? '';
    $adultOk = !empty($_SESSION['adult_ok']);
    if ($cat === 'Adulto 18+' && !$adultOk) {
        // Pedido nº 49 (item 2): PORTAO DE IDADE — sem confirmar, nao ve
        // lista nem grupo adulto.
        layout('Adulto 18+', '<section class="box"><h1>Área Adulto 18+</h1>'
            . '<p><strong>Você tem 18 anos ou mais?</strong></p>'
            . '<p>Esta área reúne grupos destinados somente a adultos. Você verá a foto, o nome, a descrição e o link de cada grupo.</p>'
            . '<form method="post" action="?p=maioridade"><button class="btn">Sim, tenho 18 anos ou mais</button></form>'
            . '<p><a class="btn-ghost" href="?p=home">Não tenho 18 anos — voltar</a></p>'
            . '<p class="meta">Ao confirmar, você aceita os <a href="?p=termos">Termos de uso</a>, incluindo as regras da área adulta.</p></section>', ['robots'=>'noindex,follow']);
        exit;
    }
    // Pedido nº 210: depois da maioridade, POP-UP DE ORIENTACAO — sem
    // escolha salva na sessao, a area +18 abre o pop-up (Gay, Hetero,
    // Lesbica, Bi, Trans + visao Geral) e nao lista grupo nenhum. Com a
    // escolha na sessao, nao pergunta de novo durante a visita.
    $adultOri210 = (string)($_SESSION['adult_orientation'] ?? '');
    if ($cat === 'Adulto 18+' && $adultOk) {
        backfill_adult_orientation_210();
        if (!in_array($adultOri210, ['gay','hetero','lesbica','bi','trans','geral'], true)) {
            $oriBtns210 = '';
            foreach (adult_orientations_210() as $slug210 => $label210) {
                if ($slug210 === 'geral') continue;
                $oriBtns210 .= '<form method="post" action="?p=orientacao210" style="margin:0">' . csrf_field() . '<input type="hidden" name="ori" value="' . e($slug210) . '"><button class="btn" type="submit" style="width:100%;padding:14px 10px;font-size:1.05rem">' . e($label210) . '</button></form>';
            }
            $oriBtns210 .= '<form method="post" action="?p=orientacao210" style="margin:0;grid-column:1/-1">' . csrf_field() . '<input type="hidden" name="ori" value="geral"><button class="btn-ghost" type="submit" style="width:100%;padding:12px 10px">Ver tudo — área geral +18</button></form>';
            layout('Adulto 18+', '<div class="ori-overlay210" style="position:fixed;inset:0;background:rgba(10,20,14,.72);z-index:1200;display:flex;align-items:center;justify-content:center;padding:16px;overflow:auto">'
                . '<section class="box ori-popup210" role="dialog" aria-modal="true" aria-labelledby="oriTitle210" style="max-width:430px;width:100%;margin:0;text-align:center">'
                . '<h1 id="oriTitle210" style="margin-top:4px">Conteúdo +18 pra você</h1>'
                . '<p><strong>Qual é a sua orientação?</strong></p>'
                . '<p class="meta">Escolha pra ver só os grupos que têm a ver com você. A gente lembra a sua escolha durante esta visita — sem perguntar de novo a cada clique.</p>'
                . '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:16px 0">' . $oriBtns210 . '</div>'
                . '<p style="margin-bottom:4px"><a class="btn-ghost" href="?p=home">Voltar pra página inicial</a></p>'
                . '</section></div>', ['robots'=>'noindex,follow']);
            exit;
        }
    }
    $where = 'is_adult = 0'; $params = [];
    if ($cat === 'Adulto 18+') { $where = 'is_adult = 1'; }
    elseif ($cat !== '') { $where .= ' AND category = ?'; $params[] = $cat; }
    if ($q !== '') { $where .= ' AND (name LIKE ? OR description LIKE ?)'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $catIcons = ['Figurinhas'=>'sticker','Amizade'=>'users','Namoro'=>'heart','Vagas de Emprego'=>'briefcase','Promoções e Cupons'=>'tag','Achadinhos'=>'bag','Vendas'=>'cart','Esportes'=>'trophy','Futebol'=>'ball','Jogos'=>'gamepad','Tecnologia'=>'cpu','Música'=>'music','Filmes e Séries'=>'film','Educação e Cursos'=>'grad','Academia e Fitness'=>'dumbbell','Cidades'=>'building','Divulgação'=>'megaphone','Desenhos'=>'palette','Memes e Zoeira'=>'laugh','Carros e Motos'=>'car','Concursos'=>'clipboard','Emagrecimento'=>'activity','Eventos'=>'calendar','Fãs'=>'sparkles','Frases e Mensagens'=>'quote','Imobiliária'=>'key','Investimentos'=>'trending','Links'=>'link','Moda e Beleza'=>'scissors','Negócios'=>'chart','Notícias'=>'newspaper','Outros'=>'layers','Pets e Animais'=>'paw','Política'=>'landmark','Profissões'=>'wrench','Receitas'=>'utensils','Redes Sociais'=>'share','Religião'=>'book','Shitpost'=>'ghost','TV'=>'tv','Viagem e Turismo'=>'plane','Vídeos'=>'video','Ganhar Dinheiro'=>'banknote','Adulto 18+'=>'shield18'];
    $cats = '<div class="chips cat-row" id="categorias"><a href="?p=home"><span class="cat-icon">' . icon_svg('grid', 'ic ic-cat') . '</span><span>Todas</span></a>';
        // Pedido nº 54 (CORRECAO do nº 53): SO no carrossel de categorias
        // do topo — e TROCA DE LUGAR, nao remocao: 'Adulto 18+' entra na
        // 4ª posicao (bem visivel, rotulo 'Adulto +18', onde ficava Vagas)
        // e 'Vagas de Emprego' CONTINUA no carrossel, visivel, na ultima
        // posicao (onde ficava o Adulto). Nenhuma categoria some: o
        // carrossel segue com as 44 categorias de categories() (nº 135). O link do
        // Adulto usa category_url(), que cai no portao de idade do nº 49
        // antes de mostrar a area.
        $carouselCats = array_values(array_filter(categories(), fn($ct) => $ct !== 'Vagas de Emprego' && $ct !== 'Adulto 18+'));
        array_splice($carouselCats, 3, 0, ['Adulto 18+']);
        $carouselCats[] = 'Vagas de Emprego';
        foreach ($carouselCats as $ct) { $catLabel = $ct === 'Adulto 18+' ? 'Adulto +18' : $ct; $cats .= '<a href="' . e(category_url($ct)) . '"><span class="cat-icon">' . icon_svg($catIcons[$ct] ?? 'message', 'ic ic-cat') . '</span><span>' . e($catLabel) . '</span></a>'; } $cats .= '</div>';
    // Pedido nº 91 (substitui o nº 90): sai o titulo com frases digitando
// ("Grupo de namoro" etc.) da home. O topo da inicial fica SO com a
    // barra de pesquisa e as categorias. O H1 segue no codigo, invisivel,
    // so pra leitura de tela e busca. Na pagina de categoria o titulo
    // segue fixo e visivel.
    $heroH1Html = ($cat !== '')
        ? '<h1>' . e('Grupos de WhatsApp de ' . $cat) . '</h1>'
        : '<h1 class="sr-only">Grupos de WhatsApp</h1>';
    $search = '<section class="hero">' . $heroH1Html
        . '<form class="search" method="get"><input type="hidden" name="p" value="home">'
        
    . '<input name="q" value="' . e($q) . '" placeholder="Buscar grupo..."><button class="btn">Buscar</button></form>' . $cats . '</section>';
    // Pedido nº 91: sem script de digitacao — o titulo digitando saiu da
    // home junto com as frases ("Grupo de namoro", "Grupo +18" etc.).
            $list = function (string $title, array $rows, string $icon = '', string $origin = 'inicial') {
        $titleIcon = $icon !== '' ? icon_svg($icon, 'ic ic-h2') . ' ' : '';
        if (!$rows) return '';
        $h = '<section><h2>' . $titleIcon . e($title) . '</h2><div class="grid">';
        foreach ($rows as $g) $h .= group_card($g, $origin);
        return $h . '</div></section>';
    };
    if ($cat === 'Adulto 18+') {
        // Pedido nº 49 (item 4): aviso de responsabilidade na area adulta.
        $search .= '<section class="box"><p><strong>Aviso:</strong> o AcheLinks Grupos WhatsApp é apenas um diretório de links: não administra e não participa dos grupos listados. O conteúdo de cada grupo é responsabilidade exclusiva dos donos e administradores dele. As imagens dos grupos +18 são exibidas nesta área, só para quem confirmou a maioridade. Viu algo errado? Use o botão <strong>Denunciar</strong> na página do grupo. Qualquer suspeita envolvendo menor de idade causa remoção imediata e banimento de quem cadastrou.</p></section>';
        // Pedido nº 210: faixa da orientacao escolhida + trocar.
        // Pedido nº 211 (complemento do nº 210, dono 2026-12-24 17:17):
        // a faixa vira um SELETOR FIXO em SLIDE logo acima dos grupos, no
        // mesmo estilo da fileira de categorias da inicial (chips cat-row:
        // icone redondo + rotulo, deslizando pro lado). A orientacao que
        // veio do pop-up do nº 210 ja entra SELECIONADA (destaque verde);
        // tocar em outra troca a lista de baixo na hora (rota
        // ?p=orientacao210&set=<slug>, que grava na sessao e volta pra
        // area ja filtrada). 'Geral' abre a fileira, como o 'Todas' das
        // categorias, e mostra todos os grupos +18.
        $oriLbl210 = adult_orientations_210()[$adultOri210] ?? 'Geral';
        $oriIcons211 = ['geral' => 'grid', 'gay' => 'users', 'hetero' => 'heart', 'lesbica' => 'sparkles', 'bi' => 'star', 'trans' => 'flag'];
        $oriSlide211 = '';
        foreach (['geral' => 'Geral'] + adult_orientations_210() as $slug211 => $label211) {
            $sel211 = $adultOri210 === $slug211;
            $oriSlide211 .= '<a href="?p=orientacao210&amp;set=' . e($slug211) . '"' . ($sel211 ? ' class="ori-sel211" aria-current="true"' : '') . '><span class="cat-icon">' . icon_svg($oriIcons211[$slug211] ?? 'shield18', 'ic ic-cat') . '</span><span>' . e($label211) . '</span></a>';
        }
        $search .= '<section class="box ori-slide-box211"><p style="margin:0 0 2px">Mostrando conteúdo +18: <strong>' . e($adultOri210 === 'geral' ? 'Geral — todos' : $oriLbl210) . '</strong></p><div class="chips cat-row ori-slide211" role="navigation" aria-label="Trocar orientação da área +18">' . $oriSlide211 . '</div></section>';
    }
    if ($q !== '' || $cat !== '') {
        // Pedido nº 4: na busca e na categoria, pago sempre antes do gratis.
        // Pedido nº 146 (item 2): a BUSCA e a CATEGORIA nao cortam mais em
        // 60 (era o LIMIT padrao do fetch_groups): buscam TODOS os grupos
        // no ar que casam (pool de 1000) e PAGINAM de 20 em 20, igual aos
        // Recentes do nº 145 — todo grupo no ar fica ALCANCAVEL, com o
        // total aberto ("X grupos no ar") e "Pagina X de Y" (param sp).
        $allRows146 = fetch_groups($where, $params, paid_first_order('clicks DESC, created_at DESC'), 1000, false);
        // Pedido nº 210: na area +18 com orientacao especifica escolhida,
        // so entram grupos daquela orientacao (classificacao por
        // palavras-chave do cadastro, com 'geral' como classificacao de
        // quem nao casou com nenhuma — esses so aparecem na visao Geral).
        if ($cat === 'Adulto 18+' && in_array($adultOri210, ['gay','hetero','lesbica','bi','trans'], true)) {
            $allRows146 = array_values(array_filter($allRows146, fn($g210) => group_adult_orientation_210($g210) === $adultOri210));
        }
        // Pedido nº 159: busca e categoria ordenadas pela RECOMENDACAO
        // (desempenho real + categorias que este visitante mais abre;
        // na busca, o termo casando no nome/categoria segue na frente).
        // Abrir uma categoria ensina o perfil do visitante (sinal real).
        if ($cat !== '') reco159_note_category($cat, 3.0);
        $allRows146 = reco159_order($allRows146, reco159_profile(), $q !== '' ? 'search' : 'category', $q);
        // Pedido nº 171: nas PAGINAS DE CATEGORIA a garantia e DURA —
        // destaque ativo sempre primeiro, no topo da categoria, por cima
        // de qualquer ordem de recomendacao (category_paid_first_171).
        if ($cat !== '') $allRows146 = category_paid_first_171($allRows146, $cat);
        // Pedido nº 200: na BUSCA a garantia e DURA tambem —
        // todo grupo Premium (destaque ativo) que combina com o termo
        // pesquisado vem PRIMEIRO, no topo dos resultados, por cima de
        // qualquer ordem de recomendacao, e depois vem os gratis
        // (search_paid_first_200). Aplicado antes da paginacao, pra o
        // pago abrir a pagina 1 dos resultados.
        if ($q !== '') $allRows146 = search_paid_first_200($allRows146, $q);
        $total146 = count($allRows146);
        $per146 = 20;
        $pages146 = max(1, (int)ceil($total146 / $per146));
        $page146 = max(1, (int)($_GET['sp'] ?? 1));
        if ($page146 > $pages146) $page146 = $pages146;
        $rows = array_slice($allRows146, ($page146 - 1) * $per146, $per146);
        record_impressions($rows);
        $pager146 = '';
        if ($total146 > 0) {
            $base146 = [];
            if ($q !== '') $base146['q'] = $q;
            if ($cat !== '') $base146['cat'] = $cat;
            $url146 = function (int $pg) use ($base146, $cat): string {
                if ($cat !== '' && !isset($base146['q'])) return category_url($cat) . '?sp=' . $pg . '#resultados';
                $qs = array_merge(['p' => 'home'], $base146, ['sp' => $pg]);
                return '?' . http_build_query($qs) . '#resultados';
            };
            $pager146 = '<nav class="recentes-pager" aria-label="Páginas dos resultados">';
            if ($page146 > 1) $pager146 .= '<a class="pager-btn" href="' . e($url146($page146 - 1)) . '">&lsaquo; Anterior</a>';
            $pager146 .= '<span class="pager-info">' . $total146 . ' grupo(s) no ar · Página ' . $page146 . ' de ' . $pages146 . '</span>';
            if ($page146 < $pages146) $pager146 .= '<a class="pager-btn pager-next" href="' . e($url146($page146 + 1)) . '">Próxima &rsaquo;</a>';
            $pager146 .= '</nav>';
        }
        $list146 = $list('Resultados', $rows, 'search', $q !== '' ? 'busca' : 'categoria');
        if ($list146 !== '') $list146 = str_replace('<section>', '<section id="resultados">', $list146);
        // Pedido nº 196 (2026-12-24): SEM faixa/aviso amarelo no topo da
        // categoria. O comportamento do nº 171 continua — grupo com
        // destaque ativo aparece primeiro, no topo da categoria, com o
        // selo Premium do group_card — mas sem caixa explicativa nenhuma.
        $empty210 = ($cat === 'Adulto 18+' && in_array($adultOri210, ['gay','hetero','lesbica','bi','trans'], true))
            ? '<section class="box empty-state">' . icon_svg('search', 'ic ic-empty') . '<p>Nenhum grupo desta orientação por aqui ainda.</p><p>Troque a orientação no seletor logo acima pra ver outros grupos.</p><p><a class="btn" href="?p=cadastrar-grupo">Cadastre o seu grátis</a></p></section>'
            : '<section class="box empty-state">' . icon_svg('search', 'ic ic-empty') . '<p>Nenhum grupo encontrado aqui ainda.</p><p><a class="btn" href="?p=cadastrar-grupo">Cadastre o seu grátis</a></p></section>';
        $body = $search . ($rows ? $list146 . $pager146 : $empty210);
    } else {
        // Pedido nº 4: home e primeiras posicoes sao de quem paga.
        // Pedido nº 143 (2026-12-23, SUBSTITUI a parte do nº 4/132 acima):
        // quem pagou destaque aparece SOMENTE no carrossel Premium.
        // - Premium (nº 132, antiga Destaques): SO pagos (destaque ativo),
        //   em carrossel fixo — vitrine EXCLUSIVA de quem pagou.
        // - Em alta: SOMENTE gratis (sem destaque ativo), por cliques.
        // - Recentes: SOMENTE gratis (sem destaque ativo), por data.
        // Grupo com plano ativo NAO entra no Em Alta nem nos Recentes:
        // o destaque de quem pagou e exclusivo do slide Premium.
        $now = date('Y-m-d H:i:s');
        $freeOnly143 = "is_adult=0 AND (highlight_until IS NULL OR highlight_until <= '$now')";
        // Pedido nº 72 (muda o nº 32): CARROSSEL DE BANNERS do dono LOGO
        // ABAIXO DO CABECALHO, ACIMA do titulo/busca ($search/hero, que
        // contem o titulo, a busca e as categorias). Nova ordem do topo:
        // cabecalho, carrossel, titulo/busca, categorias, grupos. So na
        // pagina inicial (sem busca e sem categoria filtrada).
        // Pedido nº 115 (item 1): ROTACAO INTELIGENTE nas secoes Em alta e
        // Recentes — pool de 48, selecao rodada por janela de 10 min
        // (home_rotate_select, em lib.php): mistura de categorias, espaco
        // pros mais novos e conjunto diferente a cada janela. Gratis ja
        // exibido em Em alta nao repete em Recentes na mesma visita
        // (mais grupos diferentes por pagina). EXCECAO do pedido: a secao
        // Premium (antiga Destaques) segue FIXA no topo, so com pagos.
        $destaques115 = fetch_groups("is_adult=0 AND highlight_until IS NOT NULL AND highlight_until > '$now'", [], 'highlight_until DESC', 12);
        $destaques115 = array_values(array_filter($destaques115, fn($g) => !is_test_group169($g)));
        // Pedido nº 143: Em Alta e Recentes buscam SO grupos SEM destaque
        // ativo ($freeOnly143) e ordenam sem paid_first_order — pago nao
        // entra nessas secoes nem como prioridade.
        // Pedido nº 159 (EVOLUI a rotacao do nº 115): Em Alta pela
        // RECOMENDACAO inteligente — desempenho real (impressoes que
        // viram cliques), categorias que este visitante mais abre,
        // chance pros grupos novos/pouco exibidos, variedade entre
        // categorias e sem repetir pro mesmo visitante o que ele ja
        // viu. Premium segue intocado: so pagos, so no carrossel.
        $prof159 = reco159_profile();
        // Pedido nº 193: o pool do Em Alta NAO pode ser so os mais
        // clicados (grupo novo/pouco exposto nem entrava na disputa).
        // Pool somado e sem duplicar por id: 72 por cliques + 48 mais
        // recentes + 48 com menos impressoes — a selecao (reco159_select
        // com cotas do nº 193) decide quem aparece, misturando novos,
        // menos expostos e os de melhor desempenho real.
        $poolAlta193 = fetch_groups($freeOnly143, [], 'clicks DESC', 72, false);
        $poolIds193 = array_flip(array_map(fn($g) => (int)$g['id'], $poolAlta193));
        foreach (array_merge(fetch_groups($freeOnly143, [], 'created_at DESC', 48, false), fetch_groups($freeOnly143, [], 'impressions ASC, created_at DESC', 48, false)) as $g193) {
            if (!isset($poolIds193[(int)$g193['id']])) { $poolAlta193[] = $g193; $poolIds193[(int)$g193['id']] = true; }
        }
        $emAlta115 = reco159_select($poolAlta193, 12, $prof159, 'home');
        record_impressions($emAlta115);
        reco159_note_seen(array_map(fn($g) => (int)$g['id'], $emAlta115));
        $shownFree115 = [];
        foreach ($emAlta115 as $g115) $shownFree115[] = (int)$g115['id'];
        // Pedido nº 145 (2026-12-23): Recentes com PAGINACAO — nada de
        // rolagem infinita nem de "Ver mais": 10 grupos recentes por
        // pagina, em ordem de cadastro (mais recente primeiro), com
        // contador "Pagina X de Y" e botoes Anterior/Proxima embaixo.
        // Vale SO pros Recentes da inicial. Mantem as regras anteriores:
        // so gratis sem destaque ativo (nº 143) e sem repetir na mesma
        // visita quem ja apareceu no Em Alta ($shownFree115, nº 115).
        // A pagina vem do parametro rp (?p=home&rp=2) e a ancora
        // #recentes devolve a pessoa pra secao ao trocar de pagina.
        $recPool145 = fetch_groups($freeOnly143, [], 'created_at DESC', 500, false);
        $recPool145 = array_values(array_filter($recPool145, fn($g) => !is_highlight($g) && !in_array((int)$g['id'], $shownFree115, true)));
        // Pedido nº 159: Recentes ordenados pela recomendacao no modo
        // 'recent' (recencia pesa forte, mas desempenho, afinidade do
        // visitante, variedade e anti-repeticao entram antes da
        // paginacao do nº 145 — as paginas deixam de ser sempre iguais).
        $recPool145 = reco159_order($recPool145, $prof159, 'recent');
        $recPer145 = 10;
        $recTotal145 = count($recPool145);
        $recPages145 = max(1, (int)ceil($recTotal145 / $recPer145));
        $recPage145 = max(1, (int)($_GET['rp'] ?? 1));
        if ($recPage145 > $recPages145) $recPage145 = $recPages145;
        $recentes115 = array_slice($recPool145, ($recPage145 - 1) * $recPer145, $recPer145);
        record_impressions($recentes115);
        reco159_note_seen(array_map(fn($g) => (int)$g['id'], $recentes115)); // nº 159: o que ja foi mostrado perde prioridade na proxima visita
        // Pedido nº 132: inicial reorganizada.
        // (1+2) A antiga secao "Destaques" vira PREMIUM, so de pagos, em
        // CARROSSEL: um grupo por slide, a pessoa desliza pro lado.
        $premium133 = function (array $rows): string {
            $rows = array_values(array_filter($rows, fn($g) => !is_test_group169($g)));
            $slides = ''; $dots = ''; 
            foreach ($rows as $g) {
                $slides .= '<div class="premium-slide">' . premium_card($g) . '</div>';
            }
    if (count($rows) < 3) {
        $slides .= '<div class="premium-slide">' . premium_house_card169() . '</div>';
    }
    $n = substr_count($slides, 'premium-slide');
    for ($i = 0; $i < $n; $i++) {
        if ($n > 1) $dots .= '<button type="button" class="premium-dot' . ($i === 0 ? ' on' : '') . '" data-i="' . $i . '" aria-label="Grupo Premium ' . ($i + 1) . '"></button>';
            }
            // Pedido nº 133: cabecalho da secao igual ao mockup v4 —
            // coroa dourada, "Premium", "Grupos pagos selecionados".
            // Pedido nº 194: botaozinho RANKING ao lado do titulo Premium,
            // no espaco vazio a direita do cabecalho da secao — pequeno e
            // discreto, alinhado com o titulo, com trofeuzinho, levando
            // direto pra pagina de Ranking (?p=ranking, nº 186/187).
            $h = '<section class="home-premium" id="premium"><div class="premium-head"><span class="premium-crown">' . icon_svg('crown') . '</span><h2>Premium</h2><a class="premium-rank-btn194" href="?p=ranking" aria-label="Ver o ranking de grupos">' . icon_svg('trophy') . 'Ranking</a></div>'
                . '<div class="premium-carousel"><div class="premium-track" id="premiumTrack">' . $slides . '</div>';
            if ($n > 1) {
                $h .= '<div class="premium-dots" id="premiumDots">' . $dots . '</div>'
                    . '<p class="premium-hint">deslize para ver mais &rsaquo;</p>'
                    . '<script>(function(){var t=document.getElementById("premiumTrack"),d=document.getElementById("premiumDots");if(!t)return;function step(){var f=t.querySelector(".premium-slide");return f?f.offsetWidth+12:Math.max(1,t.clientWidth);}function paint(){if(!d)return;var ri=Math.round(t.scrollLeft/step());if(ri<0)ri=0;if(ri>=' . $n . ')ri=' . ($n - 1) . ';for(var j=0;j<d.children.length;j++)d.children[j].classList.toggle("on",j===ri);}t.addEventListener("scroll",paint,{passive:true});paint();if(d){for(var k=0;k<d.children.length;k++)(function(k){d.children[k].addEventListener("click",function(){t.scrollTo({left:step()*k,behavior:"smooth"});});})(k);}})();</script>';
            }
            return $h . '</div></section>';
        };
        // (4+5) EM ALTA e RECENTES — Pedido nº 144 (esclarecimento do
        // nº 143): o DESIGN ANTERIOR e o cartao VERTICAL DA BOLINHA em
        // GRADE (classe .home-grid144, nunca .home-list): foto redonda
        // no cartao, informacoes EMBAIXO dela (nome, resuminho e
        // contador) e botao Entrar tambem EMBAIXO, nas cores normais
        // do site. NAO e o cartao horizontal de foto do lado do nº 132.
        // Em Alta mostra os 4 primeiros e o resto fica atras do
        // "Ver mais" (details nativo).
        // Pedido nº 143: trava de renderizacao — qualquer grupo com
        // destaque ativo e PULADO aqui (premium e so do carrossel), e o
        // cartao dessas secoes e o group_card() SIMPLES, no DESIGN
        // ANTERIOR esclarecido no nº 144: cartao vertical branco da
        // bolinha, foto redonda com as informacoes e o botao Entrar
        // EMBAIXO dela (nome, resuminho e contador). O
        // cartao amarelo/premium (card-premium/btn-join-premium) NAO
        // aparece no Em Alta nem nos Recentes — ele e so do carrossel
        // Premium (premium_card()).
        $vertical132 = function (string $title, array $rows, string $icon, int $initial = 0): string {
            $rows = array_values(array_filter($rows, fn($g) => !is_highlight($g)));
            if (!$rows) return '';
            $first = $initial > 0 ? array_slice($rows, 0, $initial) : $rows;
            $rest = $initial > 0 ? array_slice($rows, $initial) : [];
            $h = '<section><h2>' . icon_svg($icon, 'ic ic-h2') . ' ' . e($title) . '</h2><div class="grid home-grid144">';
            foreach ($first as $g) $h .= group_card($g, 'inicial');
            $h .= '</div>';
            if ($rest) {
                $h .= '<details class="home-more"><summary>Ver mais</summary><div class="grid home-grid144">';
                foreach ($rest as $g) $h .= group_card($g, 'inicial');
                $h .= '</div></details>';
            }
            return $h . '</section>';
        };
        // Pedido nº 145: Recentes paginados — mesma grade e mesmo cartao
        // da bolinha do nº 144 (.home-grid144 + group_card), 10 por
        // pagina, e embaixo a paginacao no estilo pedido: "Pagina X de
        // Y", botao "Proxima >" e "Anterior" quando nao e a primeira.
        $recentes145 = function (array $rows) use ($recPage145, $recPages145): string {
            $rows = array_values(array_filter($rows, fn($g) => !is_highlight($g)));
            if (!$rows) return '';
            $h = '<section id="recentes"><h2>' . icon_svg('clock', 'ic ic-h2') . ' ' . e('Recentes') . '</h2><div class="grid home-grid144">';
            foreach ($rows as $g) $h .= group_card($g, 'inicial');
            $h .= '</div><nav class="recentes-pager" aria-label="Páginas dos Recentes">';
            if ($recPage145 > 1) $h .= '<a class="pager-btn" href="?p=home&amp;rp=' . ($recPage145 - 1) . '#recentes">&lsaquo; Anterior</a>';
            $h .= '<span class="pager-info">Página ' . $recPage145 . ' de ' . $recPages145 . '</span>';
            if ($recPage145 < $recPages145) $h .= '<a class="pager-btn pager-next" href="?p=home&amp;rp=' . ($recPage145 + 1) . '#recentes">Próxima &rsaquo;</a>';
            return $h . '</nav></section>';
        };
        $body = home_banners_html()
            . $search
            . $premium133($destaques115)
            . $vertical132('Em alta', $emAlta115, 'flame', 4)
            . $recentes145($recentes115)
            // Pedido nº 213: pop-ups de atividade real SO na pagina
            // inicial (este ramo e a home sem busca/categoria): grupo
            // novo publicado e grupo que virou Premium, sempre dos
            // OUTROS — nunca dos grupos do proprio usuario logado
            // (home_activity_html_213, em lib.php).
            . home_activity_html_213();
        if (!str_contains($body, 'card')) $body .= '<section class="box empty-state">' . icon_svg('users', 'ic ic-empty') . '<p>Nenhum grupo publicado ainda. Seja o primeiro!</p><p><a class="btn" href="?p=cadastrar-grupo">Cadastre seu grupo grátis</a></p></section>';
    }
    if ($q !== '') {
        layout('Busca por "' . $q . '" em grupos de WhatsApp', $body, ['robots'=>'noindex,follow','canonical'=>site_base().'/']);
    } elseif ($cat !== '') {
        $cs = category_seo($cat);
        $body .= '<section class="box seo-text"><h2>Sobre grupos de WhatsApp de ' . e($cat) . '</h2><p>' . e($cs['intro']) . '</p>'
            . '<p>Veja também: <a href="' . e(site_base()) . '/guia/como-entrar-em-grupo-de-whatsapp/">como entrar em um grupo de WhatsApp</a> e <a href="' . e(site_base()) . '/guia/como-divulgar-grupo-de-whatsapp/">como divulgar o seu grupo</a>.</p></section>';
        $schema = ['@context'=>'https://schema.org','@type'=>'CollectionPage','name'=>$cs['title'],'description'=>$cs['description'],'url'=>category_url($cat),'inLanguage'=>'pt-BR',
            'breadcrumb'=>['@type'=>'BreadcrumbList','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'AcheLinks Grupos WhatsApp','item'=>site_base().'/'],['@type'=>'ListItem','position'=>2,'name'=>'Grupos de WhatsApp de '.$cat,'item'=>category_url($cat)]]]];
        layout($cs['title'], $body, ['description'=>$cs['description'],'canonical'=>category_url($cat),'schema'=>$schema,'robots'=> $cat==='Adulto 18+' ? 'noindex,follow' : 'index,follow']);
    } else {
        $faqHtml = '<section class="box seo-text" id="faq"><h2>Como o AcheLinks Grupos WhatsApp funciona</h2>'
            . '<p>O AcheLinks Grupos WhatsApp é um diretório de <strong>grupos de WhatsApp</strong>: quem procura encontra grupos por categoria — figurinhas, amizade, vagas de emprego, promoções, futebol, jogos e muito mais — e entra em 1 clique pelo link oficial de convite. Quem tem um grupo divulga grátis e fica no ar, aparece nas listas, na busca e nas categorias e, se quiser aparecer primeiro, destaca com Pix aqui no site, com ativação automática.</p>'
            . '<h2>Perguntas frequentes sobre grupos de WhatsApp</h2>';
        $faqSchema = [];
        // Pedido nº 63: FAQ em CAIXINHAS que expandem ao clicar (details/summary
        // nativo, sem JavaScript): fechada mostra so a pergunta; clicou, abre a
        // resposta; clicou de novo, fecha. Pagina limpa e curta no celular.
        foreach (faq_home() as [$fq,$fa]) { $faqHtml .= '<details class="faq-box"><summary class="faq-q">' . e($fq) . '</summary><p class="faq-a">' . e($fa) . '</p></details>'; $faqSchema[] = ['@type'=>'Question','name'=>$fq,'acceptedAnswer'=>['@type'=>'Answer','text'=>$fa]]; }
        $faqHtml .= '<p class="faq-more">Leia também: <a href="' . e(site_base()) . '/guia/como-criar-grupo-de-whatsapp/">como criar um grupo de WhatsApp</a> e <a href="' . e(site_base()) . '/guia/seguranca-em-grupos-de-whatsapp/">segurança em grupos de WhatsApp</a>.</p></section>';
        $body .= $faqHtml;
        // Pedido nº 232 (item 1), mantido pela CORREÇÃO nº 233: bloco no FIM da inicial, antes do rodapé, nas mesmas caixinhas expansíveis do FAQ existente (.faq-box/.faq-q/.faq-a, sem CSS novo e sem mexer no bloco acima). É o ÚNICO item do pacote 232 que entra agora.
        $comoHtml232 = '<section class="box seo-text" id="como-whatsapp"><h2>Como fazer no WhatsApp: criar, entrar, sair e divulgar grupos</h2>';
        foreach (faq_como232() as [$cq232, $ca232]) { $comoHtml232 .= '<details class="faq-box"><summary class="faq-q">' . e($cq232) . '</summary><p class="faq-a">' . e($ca232) . '</p></details>'; $faqSchema[] = ['@type'=>'Question','name'=>$cq232,'acceptedAnswer'=>['@type'=>'Answer','text'=>$ca232]]; }
        $comoHtml232 .= '</section>';
        $body .= $comoHtml232;
        $schema = ['@context'=>'https://schema.org','@graph'=>[
            ['@type'=>'WebSite','name'=>'AcheLinks Grupos WhatsApp','url'=>site_base().'/','inLanguage'=>'pt-BR','potentialAction'=>['@type'=>'SearchAction','target'=>['@type'=>'EntryPoint','urlTemplate'=>site_base().'/?p=home&q={busca}'],'query-input'=>'required name=busca']],
            ['@type'=>'FAQPage','mainEntity'=>$faqSchema],
        ]];
        layout('Grupos de WhatsApp: encontre, entre e divulgue o seu grupo', $body, ['description'=>'Encontre grupos de WhatsApp por categoria — figurinhas, amizade, emprego, promoções e futebol — com link verificado: entre em 1 clique ou divulgue o seu grátis.','canonical'=>site_base().'/','schema'=>$schema]);
    }
    exit;
}

// Pedido nº 186: PAGINA DE RANKING — os grupos NO AR com MAIS CLIQUES
// no botao Entrar (coluna clicks, a mesma contagem real usada no Em
// alta, no Meu Painel e nas Analises), em ordem decrescente. Entrada
// pela opcao "Ranking" da gaveta lateral (nº 185). Design: posicao
// numerada, PODIO pros 3 primeiros (ouro, prata e bronze), foto
// redonda, nome, categoria, contador de cliques e botao Entrar em cada
// grupo; grupo com destaque pago ativo mantem o selo Premium
// (premium_badge()). Area adulta NAO entra (so na area 18+ com
// confirmacao de maioridade) e grupo de teste fica fora, como no
// carrossel Premium (nº 169). fetch_groups() ja garante: aprovado,
// link nao quebrado, dentro do prazo de exibicao (visible_sql) e sem
// repetir o mesmo convite.
// Pedido nº 208 (2026-12-24): VOLTA pro design ANTIGO (este, compacto
// do nº 186) — o dono reprovou o design do nº 187 (podio enorme e
// esticado, nomes quebrando letra por letra na lista). Mesmos dados e
// mesma logica; ajustes so de protecao: foto quebrada na origem cai
// pra foto-reserva com a inicial do grupo (onerror) e nome quebra por
// palavra (break-word), nunca letra por letra.
if ($p === 'ranking') {
    // Pedido nº 248: Ranking le o contador REAL (groups_whats.clicks) na
    // abertura, da mesma fonte do Meu Painel/Analises/admin, sem cache
    // (cabecalho no-store em security_headers) e SEM contar impressao —
    // abrir o Ranking nao pode mexer em nenhum contador.
    $rank186 = fetch_groups('is_adult = 0', [], 'clicks DESC, views DESC, created_at DESC', 50, false);
    $rank186 = array_values(array_filter($rank186, fn($g) => !is_test_group169($g)));
    $rkPhoto186 = function (array $g): string {
        return public_photo($g) ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    };
    // Pedido nº 208: foto-reserva (inicial do grupo) pra quando a foto
    // real nao carrega (ex.: foto do grupo CONVERSAS com 404 na origem).
    $rkFallback186 = function (array $g): string {
        return 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    };
    $rkImg186 = function (array $g, int $size) use ($rkPhoto186, $rkFallback186): string {
        return '<img width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" src="' . e($rkPhoto186($g)) . '" data-fb="' . e($rkFallback186($g)) . '" onerror="this.onerror=null;this.src=this.dataset.fb" alt="Foto do grupo de WhatsApp ' . e($g['name']) . '">';
    };
    $rkJoin186 = function (array $g): string {
        return '<a class="rk186-join" href="' . e(site_base()) . '/?p=entrar&id=' . (int)$g['id'] . '&amp;origem=ranking" rel="nofollow">Entrar</a>';
    };
    $rkClicks186 = function (array $g): string {
        return '<span class="rk186-clicks">' . icon_svg('zap') . ' ' . number_format((int)$g['clicks'], 0, ',', '.') . ' cliques</span>';
    };
    $body186 = '<style>'
        . '.rk186-wrap{max-width:680px;margin:0 auto}'
        . '.rk186-head{text-align:center;margin:6px 0 18px}.rk186-head h1{font-size:1.6rem;margin:6px 0 4px;letter-spacing:-.01em;color:#12211a}.rk186-head p{margin:0;color:#5b6b62;line-height:1.5}'
        . '.rk186-trophy{display:inline-grid;place-items:center;width:58px;height:58px;border-radius:50%;background:#fff7db;border:1.5px solid #f7c948;color:#d9a400}.rk186-trophy .ic{width:30px;height:30px}'
        . '.rk186-podium{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr) minmax(0,1fr);gap:10px;align-items:end;margin:0 0 20px}'
        . '.rk186-pod{background:#fff;border:1.5px solid #e7ede8;border-radius:18px;padding:14px 8px 12px;text-align:center;box-shadow:0 4px 14px rgba(6,61,36,.06);display:flex;flex-direction:column;align-items:center;gap:5px}'
        . '.rk186-pod-1{border:2.5px solid #f7c948;background:linear-gradient(180deg,#fffbe8,#fff);padding-top:20px;box-shadow:0 10px 26px rgba(217,164,0,.20)}'
        . '.rk186-medal{display:inline-grid;place-items:center;width:34px;height:34px;border-radius:50%;font-weight:900;font-size:1rem;color:#4a3200;background:linear-gradient(180deg,#ffd94d,#f5b800);border:1px solid #d9a400}'
        . '.rk186-medal-2{background:linear-gradient(180deg,#eef1f0,#c9d1cd);border-color:#9aa5a0;color:#33413a}'
        . '.rk186-medal-3{background:linear-gradient(180deg,#f3c79b,#d99a5b);border-color:#b5713a;color:#4d2c0d}'
        . '.rk186-pod img{width:64px;height:64px;aspect-ratio:1/1;border-radius:50%;object-fit:cover;object-position:center center;background:#f2f5f3;border:3px solid #e9fbf0}'
        . '.rk186-pod-1 img{width:82px;height:82px;border-color:#f7c948}'
        . '.rk186-pod>a.rk186-pod-name{font-weight:800;color:#12211a;line-height:1.3;font-size:.82rem;overflow:hidden;overflow-wrap:break-word;word-break:normal;min-width:0;max-width:100%;width:100%;text-decoration:none;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;text-overflow:ellipsis;flex:none;min-height:2.6em}'
        . '.rk186-pod-1>a.rk186-pod-name{font-size:.88rem}'
        . '.rk186-cat{color:#7a857d;font-size:.82rem;font-weight:600}'
        . '.rk186-clicks{display:inline-flex;align-items:center;gap:4px;color:#0a7a42;font-weight:800;font-size:.9rem}'
        . '.rk186-clicks .ic{width:1.05em;height:1.05em}'
        . '.rk186-join{display:inline-block;margin-top:4px;background:#25D366;color:#04331b;font-weight:800;font-size:.92rem;padding:10px 18px;border-radius:999px;text-decoration:none;box-shadow:0 4px 12px rgba(37,211,102,.35)}'
        . '.rk186-join:active{transform:scale(.98)}'
        . '.rk186-list{display:flex;flex-direction:column;gap:10px}'
        . '.rk186-row{display:flex;align-items:center;gap:12px;background:#fff;border:1.5px solid #e7ede8;border-radius:16px;padding:11px 13px;box-shadow:0 2px 8px rgba(6,61,36,.04)}'
        . '.rk186-pos{flex:none;width:34px;text-align:center;font-weight:900;font-size:1.12rem;color:#0a7a42}'
        . '.rk186-row img{width:54px;height:54px;aspect-ratio:1/1;border-radius:50%;object-fit:cover;object-position:center center;flex:none;background:#f2f5f3;border:2px solid #e9fbf0}'
        . '.rk186-row-main{flex:1;min-width:0}'
        . '.rk186-row-name{font-weight:800;color:#12211a;line-height:1.25;overflow-wrap:break-word;word-break:normal;text-decoration:none;display:block}'
        . '.rk186-row-meta{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:3px}'
        . '.rk186-row .rk186-join{flex:none;margin-top:0}'
        . '@media(max-width:380px){.rk186-podium{gap:7px}.rk186-pod img{width:54px;height:54px}.rk186-pod-1 img{width:68px;height:68px}.rk186-join{padding:9px 13px;font-size:.88rem}.rk186-pod>a.rk186-pod-name{font-size:.78rem}.rk186-pod-1>a.rk186-pod-name{font-size:.82rem}}'
        . '</style>'
        . '<section class="rk186-wrap"><div class="rk186-head"><span class="rk186-trophy">' . icon_svg('trophy') . '</span>'
        . '<h1>Ranking dos grupos</h1><p>Os grupos com mais cliques no botão Entrar, em ordem — do mais clicado pro menos. Atualiza sozinho a cada clique novo.</p></div>';
    if (!$rank186) {
        $body186 .= '<section class="box empty-state">' . icon_svg('trophy', 'ic ic-empty') . '<p>Nenhum grupo no ar ainda. Seja o primeiro a divulgar!</p><p><a class="btn" href="?p=cadastrar-grupo">Cadastre seu grupo grátis</a></p></section>';
    } else {
        // Podio: 2º a esquerda, 1º no centro maior, 3º a direita.
        $pod186 = [1 => $rank186[0] ?? null, 2 => $rank186[1] ?? null, 3 => $rank186[2] ?? null];
        $podOrder186 = [2, 1, 3];
        $body186 .= '<div class="rk186-podium">';
        foreach ($podOrder186 as $pos186) {
            $g = $pod186[$pos186];
            if (!$g) continue;
            $body186 .= '<div class="rk186-pod rk186-pod-' . $pos186 . '">'
                . '<span class="rk186-medal rk186-medal-' . $pos186 . '">' . $pos186 . 'º</span>'
                . '<a href="' . e(group_url($g)) . '">' . $rkImg186($g, 96) . '</a>'
                . '<a class="rk186-pod-name" href="' . e(group_url($g)) . '" title="' . e($g['name']) . '">' . e($g['name']) . '</a>'
                . $rkClicks186($g)
                . $rkJoin186($g)
                . '</div>';
        }
        $body186 .= '</div>';
        $rest186 = array_slice($rank186, 3);
        if ($rest186) {
            $body186 .= '<div class="rk186-list">';
            foreach ($rest186 as $i186 => $g) {
                $body186 .= '<div class="rk186-row"><span class="rk186-pos">' . ($i186 + 4) . 'º</span>'
                    . '<a href="' . e(group_url($g)) . '">' . $rkImg186($g, 54) . '</a>'
                    . '<div class="rk186-row-main"><a class="rk186-row-name" href="' . e(group_url($g)) . '">' . e($g['name']) . '</a>'
                    . '<div class="rk186-row-meta"><span class="rk186-cat">' . e($g['category']) . '</span>'
                    . (is_highlight($g) ? premium_badge() : '')
                    . $rkClicks186($g) . '</div></div>'
                    . $rkJoin186($g)
                    . '</div>';
            }
            $body186 .= '</div>';
        }
        $body186 .= '<p class="meta" style="text-align:center;margin-top:16px">Quer ver seu grupo aqui em cima? <a href="?p=cadastrar-grupo">Divulgue grátis</a> ou <a href="?p=planos">destaque seu grupo</a> pra receber mais cliques.</p>';
    }
    $body186 .= '</section>';
    layout('Ranking dos grupos de WhatsApp mais clicados', $body186, ['description' => 'Ranking dos grupos de WhatsApp com mais cliques no botão Entrar no AcheLinks Grupos WhatsApp: veja os grupos mais procurados e entre em 1 clique.', 'canonical' => site_base() . '/?p=ranking']);
    exit;
}

if ($p === 'maioridade' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['adult_ok'] = true;
    header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit;
}

// Pedido nº 210: salva a orientacao escolhida no pop-up da area +18 na
// SESSAO (dura a visita) e volta pra area ja filtrada. GET nesta rota
// (link "Trocar orientacao") limpa a escolha e reabre o pop-up.
// Pedido nº 211: GET com ?set=<slug> e o toque no SLIDE de orientacoes
// fixo acima dos grupos — grava aquela orientacao na sessao e volta pra
// area +18 ja filtrada por ela, na hora, sem reabrir o pop-up.
if ($p === 'orientacao210') {
    if (empty($_SESSION['adult_ok'])) { header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['set'])) {
        $set211 = (string)$_GET['set'];
        if (in_array($set211, ['gay','hetero','lesbica','bi','trans','geral'], true)) $_SESSION['adult_orientation'] = $set211;
        header('Location: ?p=home&cat=' . urlencode('Adulto 18+') . '#resultados'); exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ori210 = (string)($_POST['ori'] ?? '');
        if (in_array($ori210, ['gay','hetero','lesbica','bi','trans','geral'], true)) $_SESSION['adult_orientation'] = $ori210;
        header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit;
    }
    unset($_SESSION['adult_orientation']);
    header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit;
}

if ($p === 'grupo') {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { http_response_code(404); layout('Não encontrado', '<section class="box"><h1>Grupo não encontrado</h1><p>Este grupo não existe ou foi removido.</p><p><a href="?p=home">Ver outros grupos</a></p></section>', ['robots'=>'noindex,follow']); exit; }
    if ($g['is_adult'] && empty($_SESSION['adult_ok'])) { header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit; }
    // Pedido nº 5: gratis vencido (e sem plano pago ativo) = grupo fora do ar.
    if (!is_visible_on_site($g)) { layout('Grupo fora do ar', '<section class="box"><h1>Este grupo não está disponível</h1><p>Este grupo não está disponível no momento.</p><p><a href="?p=home">Ver outros grupos</a></p></section>', ['robots'=>'noindex,follow']); exit; }
    // Pedido nº 20: cada visita a pagina do grupo soma 1 visualizacao.
    register_group_view((int)$g['id']);
    $g['views'] = (int)($g['views'] ?? 0) + 1;
    // Pedido nº 159: abrir a pagina do grupo ensina a recomendacao —
    // a categoria dele ganha peso no perfil deste visitante e o grupo
    // entra nos "ja vistos" (nao fica se repetindo pra mesma pessoa).
    reco159_note_category((string)$g['category'], 2.0);
    reco159_note_seen([(int)$g['id']]);
    // Pedido nº 20: quem esta PAGANDO aparece como VIP, com selo forte e
    // grande (substitui o selo antigo de Destaque nesta pagina).
    $gold = is_highlight($g) ? vip_badge(true) . ' <span class="badge-verified">' . icon_svg('check') . ' Verificado</span> <span class="meta">Destaque VIP até ' . e(date('d/m/Y', strtotime($g['highlight_until']))) . '</span>' : '';
    // Pedido nº 99: banner de grupo +18 tambem e exibido (antes era oculto).
    $banner = empty($g['photo_url']) && empty($g['banner_url']) ? '' : '<img class="banner-top" width="1200" height="600" src="' . e(!empty($g['photo_url'])?$g['photo_url']:$g['banner_url']) . '" alt="Foto do grupo de WhatsApp ' . e($g['name']) . '" fetchpriority=\"high">';
    $place = trim(($g['city'] ?? '') . (($g['city'] ?? '') && ($g['state'] ?? '') ? '/' : '') . ($g['state'] ?? ''));
    // Pedido nº 43: a secao REGRAS aparece SEMPRE, organizada no seu bloco.
    // Com regras cadastradas, lista as do dono; sem regras cadastradas,
    // mostra um aviso honesto + bom senso geral (sem inventar regra do grupo).
    $rulesHtml = '<div class="detail-section"><h2>Regras do grupo</h2>';
    $ruleItems = !empty($g['rules']) ? array_filter(array_map('trim', explode(';', $g['rules']))) : [];
    if ($ruleItems) {
        $rulesHtml .= '<ul class="rules-list">';
        foreach ($ruleItems as $r) $rulesHtml .= '<li>' . e($r) . '</li>';
        $rulesHtml .= '</ul>';
    } else {
        $rulesHtml .= '<p>Este grupo ainda não cadastrou regras específicas. Vale o bom senso: respeite os participantes, evite spam e divulgação sem permissão e não compartilhe conteúdo impróprio.</p>';
    }
    $rulesHtml .= '</div>';
    $broken = (($g['link_status'] ?? '') === 'broken');
    $flash = '';
    if (!empty($_SESSION['link_flash'])) { $flash = '<p class="ok">' . e($_SESSION['link_flash']) . '</p>'; unset($_SESSION['link_flash']); }
    $joinBtn = $broken
        ? '<p class="err">Este link de convite não está funcionando no momento. O dono do grupo já pode atualizar o link pelo painel dele, sem custo.</p>'
        : '<a class="btn big btn-join-xl" href="' . e(site_base()) . '/?p=entrar&id=' . (int)$g['id'] . '&origem=grupo">Entrar no grupo</a>';
    $vote = '<div class="vote-box"><p class="meta">O link funcionou pra você? Ajude a manter o AcheLinks Grupos WhatsApp atualizado:</p>'
        . '<form method="post" action="?p=link-voto"><input type="hidden" name="id" value="' . (int)$g['id'] . '">'
        . '<button class="btn-ghost" name="vote" value="broken">O link não funcionou</button> '
        . '<button class="btn-ghost" name="vote" value="ok">Entrei, está funcionando</button></form></div>';
    // Pedido nº 20: cabecalho da pagina do grupo com a FOTO GRANDE, nome,
    // selo VIP (se pagante) e os DOIS contadores: visualizacoes e cliques.
    $detailPhoto = public_photo($g) ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($g['name'], 0, 1)) . '</text></svg>');
    // Pedido nº 43: PAGINA DO GRUPO bonita e organizada (visual da opcao 1,
    // mobile-first): voltar, cabecalho centralizado com banner + foto grande
    // redonda + nome + categoria em chip + selos, contadores em caixinhas
    // (visualizacoes e cliques), botao ENTRAR enorme logo no topo, secoes
    // SOBRE e REGRAS em blocos separados, segundo ENTRAR no fim das secoes,
    // caixa discreta de ajuda (link funcionou? + denunciar) e caixa de
    // marketing do proprio site: "Divulgue seu grupo tambem".
    $isNewD = is_new_group($g) ? ' <span class="new-ribbon" style="position:static">NOVO</span>' : '';
    $detailHead = '<div class="detail-hero">' . $banner
        . '<img class="detail-photo-lg" width="132" height="132" src="' . e($detailPhoto) . '" alt="Foto do grupo de WhatsApp ' . e($g['name']) . '" fetchpriority="high">'
        . '<h1 class="detail-name">' . e($g['name']) . '</h1>'
        . '<a class="detail-cat" href="' . e(category_url($g['category'])) . '">' . e($g['category']) . ($place ? ' · ' . e($place) : '') . '</a>'
        . (($gold || $isNewD) ? '<p class="detail-badges">' . $gold . $isNewD . '</p>' : '')
        . '<div class="detail-stats">'
        . '<div class="detail-stat"><strong>' . number_format((int)$g['views'], 0, ',', '.') . '</strong><span>visualizações</span></div>'
        . '<div class="detail-stat"><strong>' . number_format((int)$g['clicks'], 0, ',', '.') . '</strong><span>cliques em Entrar</span></div>'
        . '</div></div>';
    // Pedido nº 209: CURTIR (coracao) e SALVAR com contadores REAIS
    // (COUNT das tabelas group_likes209/group_saves209) e estado de
    // quem esta vendo (curtido/salvo em destaque). Salvar deslogado
    // passa pela rota, que pede entrar/cadastrar.
    $likeCount209 = group_like_count_209((int)$g['id']);
    $saveCount209 = group_save_count_209((int)$g['id']);
    $liked209 = group_user_liked_209((int)$g['id']);
    $curUser209 = current_user();
    $saved209 = $curUser209 ? group_user_saved_209((int)$g['id'], (int)$curUser209['id']) : false;
    $likeSave209 = '<style>'
        . '.ls209{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin:14px 0 4px}'
        . '.ls209 form{margin:0}'
        . '.ls209-btn{display:inline-flex;align-items:center;gap:8px;background:#fff;border:1.5px solid #dfe6e1;border-radius:999px;padding:10px 18px;font-weight:800;font-size:.98rem;color:#24352b;cursor:pointer;line-height:1.2}'
        . '.ls209-btn .ic{width:20px;height:20px}'
        . '.ls209-btn small{font-weight:700;color:#5b6b62;font-size:.86rem}'
        . '.ls209-btn.on-like{border-color:#f3b8c6;background:#fff0f4;color:#c21847}.ls209-btn.on-like .ic{fill:#e0245e;stroke:#e0245e}.ls209-btn.on-like small{color:#c21847}'
        . '.ls209-btn.on-save{border-color:#22b45e;background:#effaf2;color:#0a7a42}.ls209-btn.on-save .ic{fill:#12a150;stroke:#12a150}.ls209-btn.on-save small{color:#0a7a42}'
        . '</style>'
        . '<div class="ls209" role="group" aria-label="Curtir e salvar este grupo">'
        . '<form method="post" action="?p=grupo-curtir"><input type="hidden" name="id" value="' . (int)$g['id'] . '"><button type="submit" class="ls209-btn' . ($liked209 ? ' on-like' : '') . '" aria-pressed="' . ($liked209 ? 'true' : 'false') . '">' . icon_svg('heart') . ' Curtir <small>' . number_format($likeCount209, 0, ',', '.') . '</small></button></form>'
        . '<form method="post" action="?p=grupo-salvar"><input type="hidden" name="id" value="' . (int)$g['id'] . '"><button type="submit" class="ls209-btn' . ($saved209 ? ' on-save' : '') . '" aria-pressed="' . ($saved209 ? 'true' : 'false') . '">' . icon_svg('bookmark') . ($saved209 ? ' Salvo' : ' Salvar') . ' <small>' . number_format($saveCount209, 0, ',', '.') . '</small></button></form>'
        . '</div>'
        . ($curUser209 ? '' : '<p class="meta" style="text-align:center;margin:2px 0 0">Pra salvar, entre ou crie sua conta — seus salvos ficam no seu painel.</p>');
    // Pedido nº 49 (itens 4 e 5): em grupo +18, AVISO de responsabilidade
    // bem visivel e DENUNCIA prioritaria com motivos prontos.
    $adultBox = '';
    $reportForm = '<form method="post" action="?p=denunciar" class="report"><input type="hidden" name="id" value="' . (int)$g['id'] . '">'
        . '<input name="reason" required placeholder="Motivo da denúncia"><button class="btn-ghost">Denunciar</button></form>';
    if (!empty($g['is_adult'])) {
        $adultBox = '<div class="detail-section"><h2>Aviso — grupo Adulto 18+</h2>'
            . '<p>O AcheLinks Grupos WhatsApp é apenas um diretório: <strong>não administra e não participa deste grupo</strong>. O conteúdo do grupo é responsabilidade exclusiva dos donos e administradores dele. A foto e o banner deste grupo são exibidos nesta página, dentro da área +18. Conteúdo envolvendo menor de idade é proibido: qualquer suspeita causa <strong>remoção imediata do grupo e banimento de quem o cadastrou</strong>.</p></div>';
        $reportForm = '<form method="post" action="?p=denunciar" class="report"><input type="hidden" name="id" value="' . (int)$g['id'] . '">'
            . '<select name="reason" required><option value="">Denunciar este grupo +18…</option>'
            . '<option value="Suspeita envolvendo menor de idade">Suspeita envolvendo menor de idade (remoção imediata)</option>'
            . '<option value="Conteúdo explícito ou ilegal">Conteúdo explícito ou ilegal</option>'
            . '<option value="Golpe ou spam">Golpe ou spam</option>'
            . '<option value="Outro motivo">Outro motivo</option></select>'
            . '<button class="btn-ghost">Denunciar</button></form>';
    }
    $promo = '<div class="detail-promo"><h2>Tem um grupo de WhatsApp?</h2>'
        . '<p>Divulgue seu grupo também no AcheLinks Grupos WhatsApp: é grátis e fica no ar, aparece nas listas e na busca e pode receber destaque pra aparecer primeiro.</p>'
        . '<a class="btn big" href="?p=cadastrar-grupo">Divulgue seu grupo também</a></div>';
    $body = '<a class="detail-back" href="' . e(category_url($g['category'])) . '">&larr; Ver mais grupos de ' . e($g['category']) . '</a>'
        . '<section class="box detail detail-v2">' . $flash . $detailHead
        . '<div class="detail-join">' . $joinBtn
        . '<p class="link-detail">' . link_badge($g, true) . '</p></div>'
        . $likeSave209
        . $adultBox
        . '<div class="detail-section"><h2>Sobre o grupo</h2><p>' . nl2br(e($g['description'])) . '</p></div>'
        . $rulesHtml
        . ($broken ? '' : '<div class="detail-join">' . $joinBtn . '</div>')
        . '<div class="detail-help">' . $vote
        . $reportForm . '</div>'
        . $promo . '</section>';
    // Pedido nº 4: "Grupos relacionados" (mesma categoria) — pagos primeiro,
    // com cartao maior/banner/selo; gratis so depois dos pagos.
    // Pedido nº 184: essa prioridade e reafirmada como garantia final
    // (related_paid_first_184) depois do merge com o complemento.
    // Pedido nº 159: relacionados pela RECOMENDACAO — pool maior da
    // mesma categoria, selecao por desempenho real + afinidade +
    // novidade + variedade, sem repetir o que este visitante ja viu;
    // pagos da categoria mantem prioridade (regra do nº 4). Se a
    // categoria tiver poucos, completa com recomendados de outras
    // categorias (nunca da area adulta pra grupo comum, e vice-versa).
    // Pedido nº 193: pool dos relacionados tambem somado (mais clicados
    // + mais recentes + menos impressoes da mesma categoria), sem
    // duplicar por id — senao grupo novo da categoria nunca era nem
    // candidato a sugestao. A cota de novos/menos expostos da selecao
    // (reco159_select) faz o resto; pago no topo segue no nº 184 abaixo.
    $relPool193 = fetch_groups('category = ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], paid_first_order('clicks DESC'), 24, false);
    $relPoolIds193 = array_flip(array_map(fn($x) => (int)$x['id'], $relPool193));
    foreach (array_merge(
        fetch_groups('category = ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], 'created_at DESC', 12, false),
        fetch_groups('category = ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], 'impressions ASC, created_at DESC', 12, false)
    ) as $g193) { if (!isset($relPoolIds193[(int)$g193['id']])) { $relPool193[] = $g193; $relPoolIds193[(int)$g193['id']] = true; } }
    $related = reco159_select($relPool193, 6, reco159_profile(), 'related');
    if (count($related) < 6) {
        $relIds159 = array_map(fn($x) => (int)$x['id'], $related);
        $fillPool193 = fetch_groups('category != ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], paid_first_order('clicks DESC'), 24, false);
        $fillIds193 = array_flip(array_map(fn($x) => (int)$x['id'], $fillPool193));
        foreach (array_merge(
            fetch_groups('category != ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], 'created_at DESC', 12, false),
            fetch_groups('category != ? AND id != ? AND is_adult = ?', [$g['category'], (int)$g['id'], (int)$g['is_adult']], 'impressions ASC, created_at DESC', 12, false)
        ) as $g193) { if (!isset($fillIds193[(int)$g193['id']])) { $fillPool193[] = $g193; $fillIds193[(int)$g193['id']] = true; } }
        $fill159 = reco159_select($fillPool193, 6 - count($related), reco159_profile(), 'related', $relIds159);
        $related = array_merge($related, $fill159);
    }
    // Pedido nº 184: garantia DURA final — quem pagou destaque (Premium/
    // VIP ativo) fica no TOPO dos relacionados, antes de qualquer gratis,
    // inclusive o pago vindo do complemento de outras categorias (que o
    // merge acima deixava no fim). Depois dos pagos, segue a ordem
    // normal do algoritmo de recomendacao (nº 159).
    $related = related_paid_first_184($related);
    record_impressions($related);
    reco159_note_seen(array_map(fn($x) => (int)$x['id'], $related));
    if ($related) {
        $body .= '<section><h2>Grupos relacionados</h2><div class="grid">';
        foreach ($related as $rg) $body .= group_card($rg, 'relacionados');
        $body .= '</div></section>';
    }
    $placeTxt = $place ? ' em ' . $place : '';
    $gDesc = trim(mb_substr(preg_replace('/\s+/', ' ', (string)$g['description']), 0, 110));
    $seoDesc = $g['name'] . ' é um grupo de WhatsApp de ' . $g['category'] . $placeTxt . '. ' . $gDesc . ' Entre pelo link oficial de convite, com link verificado no AcheLinks Grupos WhatsApp.';
    if (mb_strlen($seoDesc) > 300) $seoDesc = mb_substr($seoDesc, 0, 297) . '...';
    $gSchema = ['@context'=>'https://schema.org','@type'=>'WebPage','name'=>$g['name'],'description'=>$seoDesc,'url'=>group_url($g),'inLanguage'=>'pt-BR',
        'breadcrumb'=>['@type'=>'BreadcrumbList','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'AcheLinks Grupos WhatsApp','item'=>site_base().'/'],['@type'=>'ListItem','position'=>2,'name'=>'Grupos de WhatsApp de '.$g['category'],'item'=>category_url($g['category'])],['@type'=>'ListItem','position'=>3,'name'=>$g['name'],'item'=>group_url($g)]]],
        'mainEntity'=>['@type'=>'Thing','name'=>$g['name'],'description'=>$g['description'],'category'=>$g['category']]];
    $ogImg = !empty($g['is_adult']) ? '' : (!empty($g['banner_url']) ? (str_starts_with($g['banner_url'],'http') ? $g['banner_url'] : site_base().'/'.ltrim($g['banner_url'],'/')) : (!empty($g['photo_url']) && str_starts_with($g['photo_url'],'http') ? $g['photo_url'] : ''));
    layout($g['name'] . ' | Grupo de WhatsApp de ' . $g['category'] . $placeTxt, $body, ['description'=>$seoDesc,'canonical'=>group_url($g),'schema'=>$gSchema,'image'=>$ogImg,'robots'=> !empty($g['is_adult']) ? 'noindex,follow' : 'index,follow']); exit;
}

// ---------- Pedido nº 209: CURTIR / SALVAR na pagina do grupo ----------
// Curtir: coracao + contador real; tocar de novo desfaz. Vale logado ou
// visitante (identidade em like_key_209). Ao curtir (nao ao descurtir),
// o dono recebe a notificacao curta no sininho: 'Alguém curtiu seu grupo'.
if ($p === 'grupo-curtir' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $gid = (int)($_POST['id'] ?? 0);
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([$gid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if ($g) {
        $key = like_key_209();
        $uid = (int)($_SESSION['uid'] ?? 0);
        $st2 = db()->prepare("SELECT id FROM group_likes209 WHERE group_id=? AND user_key=? LIMIT 1");
        $st2->execute([$gid, $key]);
        $existing = $st2->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            db()->prepare("DELETE FROM group_likes209 WHERE id=?")->execute([(int)$existing['id']]);
            $_SESSION['link_flash'] = 'Você descurtiu este grupo.';
        } else {
            try { db()->prepare("INSERT INTO group_likes209 (group_id, user_id, user_key) VALUES (?,?,?)")->execute([$gid, $uid, $key]); } catch (Throwable $e) {}
            notify_owner_group_liked_209($g);
            $_SESSION['link_flash'] = 'Você curtiu este grupo.';
        }
    }
    header('Location: ?p=grupo&id=' . $gid); exit;
}
// Salvar: so logado (os salvos moram no Meu Painel, aba SALVOS); tocar
// de novo tira dos salvos. Deslogado: guarda a intencao, pede pra
// entrar/cadastrar e, depois do login, salva sozinho e volta pro grupo.
if ($p === 'grupo-salvar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $gid = (int)($_POST['id'] ?? 0);
    $voltarPainel = (($_POST['voltar'] ?? '') === 'painel');
    $u = current_user();
    if (!$u) {
        $_SESSION['pending_save_209'] = $gid;
        $_SESSION['link_flash'] = 'Entre ou crie sua conta pra salvar este grupo: ele fica na aba Salvos do seu painel.';
        header('Location: ?p=entrar-conta'); exit;
    }
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([$gid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if ($g) {
        if (group_user_saved_209($gid, (int)$u['id'])) {
            db()->prepare("DELETE FROM group_saves209 WHERE group_id=? AND user_id=?")->execute([$gid, (int)$u['id']]);
            $_SESSION['link_flash'] = 'Grupo removido dos seus salvos.';
            if ($voltarPainel) $_SESSION['painel_flash'] = 'Grupo removido dos seus salvos.';
        } else {
            try { db()->prepare("INSERT INTO group_saves209 (group_id, user_id) VALUES (?,?)")->execute([$gid, (int)$u['id']]); } catch (Throwable $e) {}
            $_SESSION['link_flash'] = 'Grupo salvo! Ele está na aba Salvos do seu painel.';
            if ($voltarPainel) $_SESSION['painel_flash'] = 'Grupo salvo na aba Salvos.';
        }
    }
    if ($voltarPainel) { header('Location: ?p=painel&aba=salvos'); exit; }
    header('Location: ?p=grupo&id=' . $gid); exit;
}

// Pedido nº 2: voto da comunidade sobre o link (funcionou ou nao).
if ($p === 'link-voto' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $gid = (int)($_POST['id'] ?? 0);
    $vote = ($_POST['vote'] ?? '') === 'ok' ? 'ok' : 'broken';
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([$gid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if ($g) {
        $voter = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $dup = db()->prepare("SELECT id FROM link_reports WHERE group_id=? AND voter_hash=? AND created_at > ?");
        $dup->execute([$gid, $voter, date('Y-m-d H:i:s', time() - 86400)]);
        if (!$dup->fetch()) {
            db()->prepare("INSERT INTO link_reports (group_id, vote, voter_hash) VALUES (?,?,?)")->execute([$gid, $vote, $voter]);
            $col = $vote === 'ok' ? 'link_reports_ok' : 'link_reports_broken';
            db()->prepare("UPDATE groups_whats SET $col = $col + 1 WHERE id=?")->execute([$gid]);
            $g[$col] = (int)($g[$col] ?? 0) + 1;
            if ($vote === 'broken') {
                // Pedido nº 140 (complemento dos nºs 138/139): visitante
                // marcou "o link nao funcionou" — ANTES de qualquer aviso
                // o site TESTA o link denunciado. Se ele estiver ABRINDO
                // normalmente, o dono NAO e avisado (o voto acima fica so
                // registrado por dentro, em link_reports). So com o link
                // REALMENTE quebrado (veredito 'broken' da sonda) e que a
                // notificacao dispara, com o botao CORRIGIR LINK (nº 139).
                // Sem prova ('unknown') nao avisa nem marca quebrado —
                // nem com 3+ votos: a regra antiga que derrubava o selo
                // por quantidade de votos foi removida pelo nº 140.
                report_broken_link_test_first($g, 'visitante');
            } else {
                // Voto "funcionando": revalida; se estava quebrado e a pagina responde
                // ativa de novo, o selo volta sozinho.
                revalidate_group_link($g, false);
            }
        }
        $_SESSION['link_flash'] = $vote === 'ok' ? 'Obrigado! Registramos que o link está funcionando.' : 'Obrigado pelo aviso! Revalidamos o link deste grupo.';
    }
    header('Location: ?p=grupo&id=' . $gid); exit;
}

// Pedido nº 77: 1o clique — conta o clique da Shopee, marca o cookie e
// abre a Shopee pelo link de aplicativo. via=js (beacon do navegador):
// so conta e marca, SEM redirecionar (a pagina do AcheLinks Grupos WhatsApp continua
// aberta atras do app). Sem via=js (reserva sem JavaScript): marca e
// redireciona pro link da Shopee.
if ($p === 'shopee') {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $link = shopee_strategy_active() ? shopee_app_link() : '';
    if ($link !== '') {
        shopee_set_cookie();
        if ($row) record_click_event($row, 'primeiro_shopee');
        if (($_GET['via'] ?? '') === 'js') { http_response_code(204); exit; }
        header('Location: ' . $link); exit;
    }
    if (($_GET['via'] ?? '') === 'js') { http_response_code(204); exit; }
    if ($row) { header('Location: ?p=grupo&id=' . (int)$row['id']); exit; }
    header('Location: ?p=home'); exit;
}

if ($p === 'entrar') {
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND status='approved'");
    $st->execute([(int)($_GET['id'] ?? 0)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !is_visible_on_site($row)) { layout('Grupo fora do ar', '<section class="box"><p class="err">Este grupo não está disponível no momento.</p><p><a href="?p=home">Ver outros grupos</a></p></section>', ['robots'=>'noindex,follow']); exit; }
    if ($row && ($row['link_status'] ?? '') === 'broken') {
        layout('Link não funcionando', '<section class="box"><p class="err">O link de convite deste grupo não está funcionando no momento.</p><p><a href="?p=grupo&id=' . (int)($_GET['id'] ?? 0) . '">Voltar ao grupo</a></p></section>', ['robots'=>'noindex,follow']); exit;
    }
    // Pedido nº 49 (item 2): o botao Entrar de grupo +18 tambem respeita o
    // portao de idade — sem confirmar maioridade, nao entrega o convite.
    if ($row && !empty($row['is_adult']) && empty($_SESSION['adult_ok'])) { header('Location: ?p=home&cat=' . urlencode('Adulto 18+')); exit; }
    $url = $row['invite_url'] ?? null;
    if ($url) {
        // Pedido nº 159: clicar em Entrar e o sinal mais forte do
        // visitante — a categoria deste grupo ganha o maior peso no
        // perfil de recomendacao dele.
        reco159_note_category((string)($row['category'] ?? ''), 4.0);
        reco159_note_seen([(int)$row['id']]);
        $origem = (string)($_GET['origem'] ?? 'direto');
        // Pedido nº 77 (SUBSTITUI a tela de passagem do nº 74, removida):
        // estrategia ativa e SEM cookie valido = 1o clique: conta como
        // clique da Shopee, marca o cookie e vai pro link de aplicativo
        // da Shopee (reserva do fluxo com JavaScript, que mantem a pagina
        // aberta; sem JS o navegador sai e a pessoa volta pelo historico).
        // COM cookie (2o clique) ou estrategia desligada/vazia: direto
        // pro grupo, contando o clique do grupo.
        if (shopee_strategy_active() && !shopee_cookie_valid()) {
            shopee_set_cookie();
            // Pedido nº 248: clique no Entrar e CLIQUE DO GRUPO tambem no
            // 1º clique — antes ele so ia pro app da Shopee e NAO somava
            // em groups_whats.clicks, entao Ranking/Meu Painel/Analises
            // ficavam atras do clique real. Agora soma na MESMA fonte
            // (clicks + serie diaria + total), igual ao clique direto.
            db()->prepare("UPDATE groups_whats SET clicks = clicks + 1 WHERE id=?")->execute([(int)$row['id']]);
            record_daily_stat((int)$row['id'], 'clicks');
            record_click_event($row, 'primeiro_shopee');
            bump('click');
            header('Location: ' . shopee_app_link()); exit;
        }
        db()->prepare("UPDATE groups_whats SET clicks = clicks + 1 WHERE id=?")->execute([(int)$_GET['id']]);
        record_daily_stat((int)$_GET['id'], 'clicks'); // pedido nº 27: serie diaria da aba Analises
        record_click_event($row, shopee_strategy_active() ? 'shopee_grupo' : $origem); // nº 77: com a estrategia ativa, este clique ja e o do grupo (2o clique); desligada, origem normal do nº 57
        bump('click');
        header('Location: ' . $url); exit;
    }
    http_response_code(404); layout('Não encontrado', '<section class="box"><h1>Grupo não encontrado</h1><p>Este grupo não existe ou foi removido.</p><p><a href="?p=home">Ver outros grupos</a></p></section>', ['robots'=>'noindex,follow']); exit;
}

if ($p === 'denunciar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Pedido nº 49 (item 5): denuncia de grupo +18 = ANALISE PRIORITARIA.
    // Suspeita envolvendo MENOR = remocao imediata do grupo (e dos demais
    // grupos do mesmo anunciante) + banimento de quem cadastrou.
    $gid = (int)($_POST['id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));
    $stG = db()->prepare("SELECT * FROM groups_whats WHERE id=?");
    $stG->execute([$gid]);
    $gRep = $stG->fetch(PDO::FETCH_ASSOC) ?: null;
    $isAdultRep = ($gRep && !empty($gRep['is_adult'])) ? 1 : 0;
    $priority = $isAdultRep ? 1 : 0;
    $removed = false;
    if ($gRep && report_mentions_minor($reason)) {
        $priority = 1;
        db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE user_id=?")
            ->execute(['Removido imediatamente por denúncia com suspeita envolvendo menor de idade (pedido nº 49).', (int)$gRep['user_id']]);
        try { db()->prepare("UPDATE users SET banned=1 WHERE id=?")->execute([(int)$gRep['user_id']]); } catch (Throwable $e) {}
        $removed = true;
    }
    try {
        db()->prepare("INSERT INTO reports (group_id, reason, priority, is_adult) VALUES (?, ?, ?, ?)")->execute([$gid, $reason, $priority, $isAdultRep]);
    } catch (Throwable $e) {
        db()->prepare("INSERT INTO reports (group_id, reason) VALUES (?, ?)")->execute([$gid, $reason]);
    }
    // Pedido nº 138: denuncia dizendo que o LINK nao esta funcionando
    // tambem avisa o DONO do grupo sozinha — notificacao no sininho do
    // painel dele (+ e-mail), igual ao voto "o link nao funcionou"
    // (nº 3), pra ele corrigir sem o dono do site fazer nada.
    // Pedido nº 140 (complemento, 2026-12-23 21:57): ANTES de qualquer
    // aviso, o site TESTA o link denunciado (entra no convite e confere
    // se abre como convite valido do WhatsApp). Link ABRINDO normalmente
    // => dono NAO e avisado; a denuncia fica so registrada por dentro
    // (tabela reports + contador abaixo). So link REALMENTE quebrado
    // dispara a notificacao, com o botao CORRIGIR LINK do nº 139.
    // A deduplicacao da notificacao evita aviso repetido enquanto o
    // problema estiver aberto. Nao testa nem avisa se a denuncia causou
    // remocao imediata (grupo ja saiu do ar).
    if ($gRep && !$removed) {
        $rl138 = mb_strtolower($reason);
        $linkBroken138 = (str_contains($rl138, 'link') || str_contains($rl138, 'convite'))
            && (str_contains($rl138, 'funcion') || str_contains($rl138, 'quebr') || str_contains($rl138, 'expir') || str_contains($rl138, 'invalid') || str_contains($rl138, 'inválid') || str_contains($rl138, 'nao abre') || str_contains($rl138, 'não abre') || str_contains($rl138, 'fora do ar'));
        if ($linkBroken138) {
            try {
                report_broken_link_test_first($gRep, 'visitante'); // nº 140: testa primeiro; notifica so se provado quebrado
                db()->prepare("UPDATE groups_whats SET link_reports_broken = COALESCE(link_reports_broken,0) + 1 WHERE id=?")->execute([$gid]);
            } catch (Throwable $e) { /* teste/aviso ao dono nunca derruba a denuncia */ }
        }
    }
    layout('Denúncia enviada', '<section class="box"><p>Denúncia registrada.' . ($removed ? ' A suspeita envolvendo menor de idade causou a <strong>remoção imediata</strong> do grupo e o banimento de quem o cadastrou.' : '') . ' Obrigado.</p><p><a href="?p=home">Voltar</a></p></section>', ['robots'=>'noindex,follow']); exit;
}

// Pedido nº 49 (item 6): TERMOS DE USO, cobrindo tambem a area adulta.
if ($p === 'termos') {
    $termos = '<section class="box seo-text"><h1>Termos de uso do AcheLinks Grupos WhatsApp</h1>'
        . '<h2>1. O que é o AcheLinks Grupos WhatsApp</h2><p>O AcheLinks Grupos WhatsApp é um diretório de links de convite para grupos de WhatsApp. O AcheLinks Grupos WhatsApp não administra e não participa dos grupos listados: cada grupo é responsabilidade exclusiva dos seus donos e administradores.</p>'
        . '<h2>2. Cadastro de grupos</h2><p>Quem cadastra um grupo declara ser responsável por ele e garante que o link é o convite oficial. O grupo cadastrado fica visível grátis, sem sair do ar em 24 horas, aparecendo nas listas, na busca e na categoria; o destaque (topo e carrossel Premium, pelo período do plano) segue os planos pagos com Pix no próprio site, com ativação automática. Acabou o destaque, o grupo continua no ar como normal. Casa de aposta, golpe e spam não são permitidos.</p>'
        . '<h2>3. Área Adulto 18+</h2><p>Grupos da categoria Adulto 18+ ficam somente dentro da área separada Adulto 18+, atrás de confirmação de maioridade ("Você tem 18 anos ou mais?"), e nunca aparecem na página inicial, nos destaques nem nas listas gerais. A foto, o banner e as demais imagens cadastradas de grupo +18 são exibidos dentro da área Adulto 18+, somente após a confirmação de maioridade, junto com nome, descrição (sem conteúdo explícito) e link. É proibido qualquer conteúdo envolvendo menor de idade: qualquer suspeita causa remoção imediata do grupo e banimento permanente de quem o cadastrou, sem aviso prévio. Todo grupo +18 tem botão Denunciar.</p>'
        . '<h2>4. Denúncias e remoção</h2><p>Qualquer visitante pode denunciar um grupo na página dele. O AcheLinks Grupos WhatsApp pode remover grupos e banir contas que violem estes termos, a qualquer momento e sem aviso prévio.</p>'
        . '<h2>5. Responsabilidade</h2><p>Ao entrar em um grupo pelo link, você sai do AcheLinks Grupos WhatsApp e passa a estar sujeito às regras daquele grupo e aos termos do WhatsApp. O AcheLinks Grupos WhatsApp não se responsabiliza por conteúdo, conversas, negociações ou danos ocorridos dentro dos grupos.</p>'
        . '<h2>6. Conta de quem divulga</h2><p>Pra divulgar um grupo é preciso criar uma conta com nome e e-mail válidos. Você é responsável pelas informações que cadastra, pela guarda da sua senha e por tudo o que for publicado pela sua conta. Contas com dados falsos ou usadas pra golpe, spam ou violação destes termos podem ser suspensas ou excluídas.</p>'
        . '<h2>7. Planos de destaque e pagamento</h2><p>Os planos de destaque são pagos com Pix no próprio site e ativados automaticamente assim que o pagamento é confirmado. O destaque vale pelo prazo do plano contratado (contado da confirmação do pagamento) e, ao vencer, o grupo sai do destaque automaticamente, sem renovação automática e sem nova cobrança. Se o pagamento for confirmado e o destaque não ativar, fale com a gente pela página de Contato pra regularizarmos ou devolvermos o valor pago pelo período não entregue.</p>'
        . '<h2>8. Publicidade</h2><p>O AcheLinks Grupos WhatsApp pode exibir anúncios de redes de publicidade, como o Google AdSense, pra manter o site no ar. Os anúncios são identificados como publicidade, não fazem parte dos grupos listados e não significam recomendação do AcheLinks Grupos WhatsApp. O uso de cookies de publicidade está explicado na Política de Privacidade e Cookies.</p>'
        . '<h2>9. Alterações destes termos</h2><p>Estes termos podem ser atualizados pra acompanhar mudanças do site. A versão vigente é sempre a publicada nesta página, com a data da última atualização. Última atualização: 24 de dezembro de 2026.</p>'
        . '<h2>10. Lei aplicável e contato</h2><p>Estes termos são regidos pelas leis do Brasil. Dúvidas sobre estes termos podem ser enviadas pela página de Contato do site.</p>'
        . '<p><a href="?p=home">Voltar ao início</a></p></section>';
    layout('Termos de uso', $termos, ['robots'=>'index,follow','canonical'=>site_base().'/termos/','description'=>'Termos de uso do AcheLinks Grupos WhatsApp: regras para encontrar e divulgar grupos de WhatsApp, área Adulto 18+, destaques pagos e denúncias.','schema'=>['@context'=>'https://schema.org','@type'=>'WebPage','name'=>'Termos de uso do AcheLinks Grupos WhatsApp','description'=>'Termos de uso do AcheLinks Grupos WhatsApp: regras para encontrar e divulgar grupos de WhatsApp, área Adulto 18+, destaques pagos e denúncias.','url'=>site_base().'/termos/','inLanguage'=>'pt-BR']]);
    exit;
}

// Pedido nº 176: POLITICA DE PRIVACIDADE E COOKIES (LGPD), ligada no
// rodape e no aviso de cookies. Pagina simples e indexavel.
if ($p === 'privacidade') {
    $priv = '<section class="box seo-text"><h1>Política de Privacidade e Cookies</h1>'
        . '<p>Última atualização: 24 de dezembro de 2026. Esta página explica, de forma simples, quais dados o AcheLinks Grupos WhatsApp usa e como funcionam os cookies do site, conforme a Lei Geral de Proteção de Dados (LGPD — Lei nº 13.709/2018).</p>'
        . '<h2>1. O que é o AcheLinks Grupos WhatsApp</h2><p>O AcheLinks Grupos WhatsApp é um diretório de links de convite para grupos de WhatsApp. Você pode navegar e entrar nos grupos sem criar conta. A conta só é necessária pra divulgar o seu próprio grupo.</p>'
        . '<h2>2. Dados que usamos</h2><p><strong>Conta (só pra quem divulga grupo):</strong> nome, e-mail e os dados do grupo cadastrado (nome, categoria, descrição, foto e link de convite), usados pra mostrar o grupo no site e operar o seu painel.</p>'
        . '<p><strong>Pagamento de destaque:</strong> o pagamento é processado pela plataforma de pagamentos; o AcheLinks Grupos WhatsApp recebe só a confirmação (pago ou não, valor e plano) pra ativar o destaque automaticamente. Não guardamos número de cartão.</p>'
        . '<p><strong>Navegação:</strong> contamos visitas, visualizações e cliques nos botões de entrar, de forma agregada, pra saber quais grupos e categorias funcionam melhor. Os registros técnicos do servidor (endereço IP, navegador, aparelho, páginas acessadas e horário) são usados pra segurança, prevenção de abuso e estatísticas agregadas.</p>'
        . '<h2>3. Cookies que o site usa</h2><p><strong>Essenciais (sempre ligados):</strong> mantêm você conectado, protegem o site contra abuso e lembram o intervalo da estratégia da Shopee. Sem eles, o login e a segurança não funcionam.</p>'
        . '<p><strong>Análise (só com o seu aceite):</strong> medem visitas e uso do site pra gente melhorar o AcheLinks Grupos WhatsApp.</p>'
        . '<p><strong>Anúncios (só com o seu aceite, quando existirem):</strong> permitem mostrar publicidade mais relevante. São os cookies de publicidade descritos na seção 4 abaixo (Google AdSense).</p>'
        . '<p>No aviso de cookies você pode <strong>Aceitar</strong>, <strong>Recusar</strong> ou <strong>Configurar</strong> cada categoria. A sua escolha fica lembrada por 1 ano neste aparelho e o aviso não volta a aparecer. Pra mudar a escolha, toque no botão abaixo: o aviso aparece de novo na próxima página.</p>'
        . '<p><button type="button" class="btn" onclick="try{localStorage.removeItem(\'achegrupo_cookie_consent_v1\');}catch(e){} document.cookie=\'achegrupo_consent=;max-age=0;path=/\'; location.href=\'?p=home\';">Rever minha escolha de cookies</button></p>'
        . '<h2>4. Publicidade do Google (AdSense)</h2><p>O AcheLinks Grupos WhatsApp pode exibir anúncios servidos pelo <strong>Google AdSense</strong> e por outros fornecedores de publicidade, pra manter o site gratuito. Quando os anúncios estiverem ativos e você tiver aceitado os cookies de anúncios no aviso de cookies, o Google e os fornecedores parceiros dele podem usar cookies (incluindo o cookie de publicidade do Google) pra:</p>'
        . '<p>• exibir anúncios com base nas suas visitas anteriores a este site e a outros sites;<br>• medir o desempenho dos anúncios e evitar que o mesmo anúncio se repita sem necessidade;<br>• mostrar publicidade personalizada, quando você permitiu essa personalização.</p>'
        . '<p>Você pode desativar a publicidade personalizada do Google a qualquer momento nas <a href="https://adssettings.google.com" target="_blank" rel="noopener">Configurações de anúncios do Google</a>. Também pode recusar os cookies de anúncios no aviso de cookies deste site (botão Recusar ou Configurar) e gerenciar ou apagar cookies nas configurações do seu navegador. Mais detalhes sobre como o Google usa dados de sites parceiros estão em <a href="https://policies.google.com/technologies/ads" target="_blank" rel="noopener">policies.google.com/technologies/ads</a> e em <a href="https://policies.google.com/technologies/partner-sites" target="_blank" rel="noopener">Como o Google usa informações de sites que usam nossos serviços</a>.</p>'
        . '<p>Recusar os cookies de anúncios não impede a navegação: o site continua funcionando normalmente, apenas sem publicidade personalizada.</p>'
        . '<h2>5. Com quem compartilhamos</h2><p>Não vendemos os seus dados. Eles só são compartilhados com os serviços necessários pro site funcionar: hospedagem, plataforma de pagamentos (pra confirmar o destaque), o WhatsApp (quando você toca em Entrar e sai do AcheLinks Grupos WhatsApp pro grupo) e, com o seu aceite de cookies de anúncios, o Google e fornecedores de publicidade (pra exibir e medir anúncios, como explicado na seção 4).</p>'
        . '<h2>6. Seus direitos (LGPD)</h2><p>Você pode pedir a confirmação, o acesso, a correção ou a exclusão dos seus dados de conta a qualquer momento. Quem tem conta pode excluir os próprios grupos no painel; pra excluir a conta e os dados dela, ou tirar qualquer dúvida sobre privacidade, fale com o responsável pelo site pela página de Contato deste site.</p>'
        . '<h2>7. Segurança e retenção</h2><p>Usamos conexão segura (HTTPS), senhas guardadas com hash e acesso restrito ao painel administrativo. Os dados ficam guardados só enquanto a conta ou o anúncio existirem, ou pelo prazo necessário pra cumprir obrigações legais.</p>'
        . '<h2>8. Crianças e área Adulto 18+</h2><p>O AcheLinks Grupos WhatsApp não é dirigido a crianças. A área Adulto 18+ é restrita a maiores de 18 anos, fica separada do restante do site e só abre após confirmação de maioridade. Nunca colete ou publique dados de menores de idade.</p>'
        . '<h2>9. Alterações desta política</h2><p>Esta política pode ser atualizada pra acompanhar mudanças do site e da publicidade exibida. A versão vigente é sempre a publicada nesta página, com a data da última atualização no topo.</p>'
        . '<p><a href="?p=home">Voltar ao início</a></p></section>';
    layout('Política de Privacidade e Cookies', $priv, ['robots'=>'index,follow','canonical'=>site_base().'/privacidade/','description'=>'Política de Privacidade e Cookies do AcheLinks Grupos WhatsApp (LGPD): dados usados, cookies essenciais, de análise e de anúncios, e os seus direitos.']);
    exit;
}


// Pedido nº 178: SOBRE e CONTATO — paginas institucionais da preparacao
// pra AdSense, ligadas no rodape junto com Termos e Privacidade.
if ($p === 'sobre') {
    $sobre = '<section class="box seo-text"><h1>Sobre o AcheLinks Grupos WhatsApp</h1>'
        . '<p>O <strong>AcheLinks Grupos WhatsApp</strong> é um diretório brasileiro de <strong>grupos de WhatsApp</strong>: um lugar só pra encontrar, entrar e divulgar grupos, organizado por categorias como Figurinhas, Amizade, Namoro, Vagas de Emprego, Promoções e Cupons, Achadinhos, Vendas, Esportes, Futebol, Jogos, Tecnologia, Música, Filmes e Séries, Educação e Cursos, Academia e Fitness e Cidades. Conteúdo adulto fica somente na área separada Adulto 18+, atrás de confirmação de maioridade.</p>'
        . '<h2>Como funciona pra quem procura um grupo</h2><p>Navegar e entrar nos grupos é <strong>grátis e sem cadastro</strong>: use a busca ou as categorias, abra a página do grupo pra ver foto, descrição e regras, e toque em Entrar pra abrir o link oficial de convite do WhatsApp. Cada página de grupo mostra também quantas pessoas já clicaram pra entrar.</p>'
        . '<h2>Como funciona pra quem tem um grupo</h2><p>Quem tem um grupo cria uma conta grátis, cadastra nome, categoria, descrição, regras e o link oficial de convite. Após a análise, o grupo aprovado entra grátis nas listas, na busca e na categoria e fica no ar, sem sair do ar em 24 horas. Quem quiser aparecer primeiro pode contratar um plano de destaque pago com Pix no próprio site, com ativação automática — os detalhes estão na página de planos e nos Termos de Uso.</p>'
        . '<h2>Organização e segurança</h2><p>Os grupos passam por análise antes de entrar no ar, e qualquer visitante pode denunciar um grupo na página dele. Grupos de casa de aposta, golpe e spam não são permitidos. O AcheLinks Grupos WhatsApp não administra e não participa dos grupos listados: cada grupo é responsabilidade dos seus donos e administradores.</p>'
        . '<h2>O que o AcheLinks Grupos WhatsApp não é</h2><p>O AcheLinks Grupos WhatsApp é um site independente e <strong>não é afiliado, endossado ou operado pelo WhatsApp ou pela Meta</strong>. WhatsApp é marca dos seus respectivos donos; aqui ela é citada apenas pra identificar a plataforma dos grupos divulgados.</p>'
        . '<p>Fale com a gente pela <a href="?p=contato">página de Contato</a>. Veja também os <a href="?p=termos">Termos de Uso</a> e a <a href="?p=privacidade">Política de Privacidade e Cookies</a>.</p>'
        . '<p><a href="?p=home">Voltar ao início</a></p></section>';
    layout('Sobre o AcheLinks Grupos WhatsApp', $sobre, ['robots'=>'index,follow','canonical'=>site_base().'/sobre/','description'=>'Sobre o AcheLinks Grupos WhatsApp: diretório brasileiro de grupos de WhatsApp — encontre, entre e divulgue grupos por categoria, grátis e com destaque opcional.','schema'=>['@context'=>'https://schema.org','@type'=>'AboutPage','name'=>'Sobre o AcheLinks Grupos WhatsApp','description'=>'Sobre o AcheLinks Grupos WhatsApp: diretório brasileiro de grupos de WhatsApp.','url'=>site_base().'/sobre/','inLanguage'=>'pt-BR']]);
    exit;
}

if ($p === 'contato') {
    $contato = '<section class="box seo-text"><h1>Contato</h1>'
        . '<p>Fale com o AcheLinks Grupos WhatsApp pela nossa página oficial no Facebook, <strong>Ache Grupos</strong>. É o canal de contato do site pra dúvidas, suporte e pedidos sobre privacidade:</p>'
        . '<p><a class="btn big" href="https://www.facebook.com/achegrupo.oficial/" target="_blank" rel="noopener">Abrir a página Ache Grupos no Facebook</a></p>'
        . '<h2>Sobre o que você pode falar</h2><p>• <strong>Dúvidas sobre o site</strong> e sobre como divulgar o seu grupo.<br>• <strong>Suporte de anunciante:</strong> destaque que não ativou, problema com o seu grupo ou com a sua conta (se possível, informe o e-mail da conta e o nome do grupo).<br>• <strong>Privacidade e LGPD:</strong> confirmação, acesso, correção ou exclusão dos seus dados, como explicado na <a href="?p=privacidade">Política de Privacidade e Cookies</a>.<br>• <strong>Denúncia de grupo:</strong> o jeito mais rápido é o botão Denunciar na própria página do grupo — a denúncia cai direto na análise. Use o Facebook só se não conseguir acessar a página do grupo.</p>'
        . '<h2>Importante</h2><p>O AcheLinks Grupos WhatsApp funciona de forma automática e <strong>não tem atendimento por WhatsApp, telefone ou e-mail</strong> — não publique os seus dados pessoais em comentários públicos. Nunca informe sua senha nem dados completos de pagamento: a equipe nunca pede senha, e os pagamentos de destaque são feitos somente com Pix dentro do próprio site.</p>'
        . '<p>Respondemos pelo Facebook assim que possível, nos dias úteis. Pra assuntos do site, veja também os <a href="?p=termos">Termos de Uso</a> e a página <a href="?p=sobre">Sobre</a>.</p>'
        . '<p><a href="?p=home">Voltar ao início</a></p></section>';
    layout('Contato — AcheLinks Grupos WhatsApp', $contato, ['robots'=>'index,follow','canonical'=>site_base().'/contato/','description'=>'Contato do AcheLinks Grupos WhatsApp: fale pela página oficial Ache Grupos no Facebook — dúvidas, suporte de anunciante, denúncias e privacidade (LGPD).']);
    exit;
}


// ---------- Conta ----------
if ($p === 'entrar-conta') {
    $err = '';
    // Pedido nº 51: quem veio do ?p=admin deslogado volta pro admin depois
    // de entrar na CONTA — e a tela avisa que sao DUAS senhas diferentes
    // (a da conta aqui; a do admin na tela seguinte). Era essa confusao,
    // somada ao redirecionamento silencioso, que fazia a senha do admin
    // "nao entrar": ela era digitada nesta tela, que e a da conta.
    $nextAdmin = (($_GET['next'] ?? '') === 'admin' || ($_POST['next'] ?? '') === 'admin');
    $destAfterLogin = $nextAdmin ? '?p=admin' : '?p=painel';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['mode'] ?? '') === 'register') {
            $hash = password_hash($_POST['password'] ?? '', PASSWORD_DEFAULT);
            $isAdmin = mb_strtolower(trim($_POST['email'] ?? '')) === mb_strtolower(admin_email()) ? 1 : 0;
            try {
                db()->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,?)")
                    ->execute([trim($_POST['name']), trim($_POST['email']), $hash, $isAdmin]);
                $newUid125b = (int)db()->lastInsertId();
                signup_watch249_on_register($newUid125b); // pedido nº 249: vigia avisa o dono do novo inscrito na hora (nunca derruba o cadastro)
                $refCode125b = trim((string)($_SESSION['aff_ref'] ?? ($_COOKIE['achegrupo_ref'] ?? '')));
                $refUser125b = $refCode125b !== '' ? affiliate_user_by_code($refCode125b) : null;
                if ($refUser125b) affiliate_register_referral((int)$refUser125b['id'], $newUid125b, $refCode125b);
                session_regenerate_id(true); // pedido nº 35: sessao nova no cadastro
                $_SESSION['uid'] = $newUid125b;
                user_remember_issue(); // pedido nº 118: conta nova ja nasce 'manter conectado' (30 dias)
                $pendingSave209 = apply_pending_save_209(); // nº 209: salvar pendente (tocou em Salvar deslogado)
                if ($pendingSave209 > 0) { $_SESSION['link_flash'] = 'Grupo salvo! Ele está na aba Salvos do seu painel.'; header('Location: ?p=grupo&id=' . $pendingSave209); exit; }
                header('Location: ' . $destAfterLogin); exit;
            } catch (Throwable $e) { $err = 'Este e-mail já tem conta. Faça login.'; }
        } else {
            // Pedido nº 35: trava anti forca-bruta (5 erros = 15 min).
            if (login_is_locked($_POST['email'] ?? '')) {
                $err = 'Muitas tentativas erradas. Aguarde 15 minutos e tente de novo.';
            } else {
                $st = db()->prepare("SELECT * FROM users WHERE email=?");
                $st->execute([trim($_POST['email'] ?? '')]);
                $u = $st->fetch(PDO::FETCH_ASSOC);
                if ($u && password_verify($_POST['password'] ?? '', $u['pass_hash'])) {
                    login_clear_fails($_POST['email'] ?? '');
                    session_regenerate_id(true); // pedido nº 35: sessao nova no login
                    $_SESSION['uid'] = (int)$u['id'];
                    user_remember_issue(); // pedido nº 118: logou = fica logado 30 dias neste aparelho
                    $pendingSave209 = apply_pending_save_209(); // nº 209: salvar pendente (tocou em Salvar deslogado)
                    if ($pendingSave209 > 0) { $_SESSION['link_flash'] = 'Grupo salvo! Ele está na aba Salvos do seu painel.'; header('Location: ?p=grupo&id=' . $pendingSave209); exit; }
                    header('Location: ' . $destAfterLogin); exit;
                }
                login_register_fail($_POST['email'] ?? '');
                $err = 'E-mail ou senha incorretos.';
            }
        }
    }
    $adminNotice = $nextAdmin ? '<p class="ok"><strong>Você está entrando no admin do site.</strong> São duas senhas diferentes: <strong>esta tela pede a senha da sua CONTA</strong> (e-mail e senha do seu cadastro). Depois de entrar, o site pede a <strong>senha do ADMIN</strong> — não digite a senha do admin aqui.</p><p class="meta">Esqueceu a senha do admin? <a href="?p=admin&acao=esqueci">Redefina pelo seu e-mail</a> — o link chega no e-mail do dono e funciona mesmo sem estar logado.</p>' : '';
    layout('Entrar — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><img class="auth-logo" src="' . e(site_base()) . '/assets/logo-achegrupo-empilhada.webp?v=50" alt="AcheLinks Grupos WhatsApp" width="900" height="587"><h1>Entrar</h1><p class="meta">Entre para divulgar e gerenciar seus grupos. Depois de entrar, você fica conectado neste aparelho por até 30 dias — só sai ao tocar em Sair.</p>' . $adminNotice . ($err ? '<p class="err">' . e($err) . '</p>' : '') . '<form method="post" action="?p=entrar-conta' . ($nextAdmin ? '&next=admin' : '') . '">' . ($nextAdmin ? '<input type="hidden" name="next" value="admin">' : '') . '<label>E-mail<input name="email" type="email" required placeholder="E-mail" autocomplete="email"></label><label>Senha da conta<input name="password" type="password" required placeholder="Senha da conta" autocomplete="current-password"></label><button class="btn big">Entrar</button></form><p class="meta auth-alt"><a href="?p=esqueci-senha">Esqueci minha senha</a> — redefina pelo seu e-mail</p>' . '<div id="owner-code-box" style="display:none" class="auth-create"><p><strong>É o dono do site?</strong></p><p class="meta">Defina a senha da sua conta direto aqui com o código único (sem depender do e-mail).</p><a class="btn btn-create" href="?p=definir-senha-codigo">Definir senha com código único</a></div><script>(function(){var b=document.getElementById("owner-code-box");var i=document.querySelector("form input[name=email]");if(!b||!i)return;var owner=' . json_encode(mb_strtolower(admin_email())) . ';function f(){b.style.display=(i.value.trim().toLowerCase()===owner)?"block":"none";}i.addEventListener("input",f);f();})();</script>' . '<div class="auth-create"><p><strong>Ainda não tem conta?</strong></p><p class="meta">Crie sua conta grátis para divulgar seu grupo.</p><a class="btn btn-create" href="?p=criar-conta">Criar conta</a></div></section>');
    exit;
}
// ---------- Pedido nº 66: esqueci/redefinir a senha da CONTA ----------
// Este fluxo NAO existia (so o do admin existia): quem esquecia a senha
// da conta nao tinha como recuperar. Agora e igual ao do admin: token de
// uso unico (hash no banco, 1h) enviado SO pro e-mail cadastrado; sem o
// link do e-mail, ninguem redefine. Se o envio falhar de verdade, a tela
// MOSTRA o erro (nada de "enviado" falso, nº 51/66).
if ($p === 'esqueci-senha') {
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $emailIn = trim((string)($_POST['email'] ?? ''));
        $st = db()->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(?)");
        $st->execute([$emailIn]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) {
            // Resposta generica pra nao revelar quais e-mails tem conta.
            $msg = '<p class="ok">Se este e-mail tiver conta, o link de redefinição foi enviado pra ele agora. Confira a caixa de entrada (e o spam). O link vale por 1 hora.</p>';
        } else {
            $raw = user_create_reset_token((int)$u['id']);
            $link = site_base() . '/?p=redefinir-senha&token=' . $raw;
            $sentOk = notify_email((string)$u['email'], 'Redefinir sua senha — AcheLinks Grupos WhatsApp',
                "Olá, {$u['name']}!\n\nPediu pra redefinir a senha da sua conta no AcheLinks Grupos WhatsApp? Abra o link abaixo (vale por 1 hora e só pode ser usado uma vez):\n\n{$link}\n\nSe não foi você, ignore este e-mail: sem esse link, ninguém redefine a sua senha.\n");
            $msg = $sentOk
                ? '<p class="ok">O link de redefinição foi enviado pro seu e-mail agora. Confira a caixa de entrada (e o spam). O link vale por 1 hora.</p>'
                : '<p class="err">O site não conseguiu enviar o e-mail agora. Tente de novo em alguns minutos.</p>';
        }
    }
    layout('Esqueci minha senha — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Esqueci minha senha</h1><p class="meta">Digite o e-mail da sua conta: o link de redefinição (válido por 1 hora, uso único) vai só pra ele.</p>' . $msg
        . '<form method="post" action="?p=esqueci-senha"><label>E-mail da conta<input name="email" type="email" required placeholder="E-mail" autocomplete="email"></label><button class="btn big">Enviar link de redefinição</button></form>'
        . '<p class="meta auth-alt"><a href="?p=entrar-conta">Voltar pra entrar</a></p></section>');
    exit;
}
if ($p === 'redefinir-senha') {
    $token = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
    $u = user_reset_token_user($token);
    if (!$u) {
        layout('Redefinir senha — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Link inválido ou vencido</h1><p class="meta">Este link de redefinição não vale mais (vale por 1 hora e só pode ser usado uma vez). Peça um novo em "Esqueci minha senha".</p><p class="meta"><a href="?p=esqueci-senha">Pedir um novo link</a></p></section>'); exit;
    }
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $pw = (string)($_POST['password'] ?? ''); $pw2 = (string)($_POST['password2'] ?? '');
        if (strlen($pw) < 8) $err = 'A senha precisa ter pelo menos 8 caracteres.';
        elseif ($pw !== $pw2) $err = 'A confirmação não bate com a senha. Digite a mesma senha nos dois campos.';
        if (!$err) {
            db()->prepare("UPDATE users SET pass_hash = ? WHERE id = ?")->execute([password_hash($pw, PASSWORD_DEFAULT), (int)$u['id']]);
            $st2 = db()->prepare("SELECT pass_hash FROM users WHERE id = ?"); $st2->execute([(int)$u['id']]);
            if (!password_verify($pw, (string)$st2->fetchColumn())) {
                $err = 'Não foi possível gravar a nova senha. Tente de novo — nada foi alterado.';
            } else {
                user_clear_reset_token($token);
                login_clear_fails((string)$u['email']);
                user_remember_revoke_all((int)$u['id']); // nº 118: senha nova revoga os 'manter conectado' antigos
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                user_remember_issue(); // nº 118: e ja emite um novo pra este aparelho
                header('Location: ?p=painel'); exit;
            }
        }
    }
    layout('Redefinir senha — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Redefinir sua senha</h1><p class="meta">Crie a nova senha da sua conta. Depois de salvar, você já entra direto no seu painel.</p>' . ($err ? '<p class="err">' . e($err) . '</p>' : '')
        . '<form method="post" action="?p=redefinir-senha"><input type="hidden" name="token" value="' . e($token) . '">'
        . '<label>Nova senha<input name="password" type="password" required minlength="8" placeholder="Mínimo 8 caracteres" autocomplete="new-password"></label>'
        . '<label>Repita a nova senha<input name="password2" type="password" required minlength="8" autocomplete="new-password"></label>'
        . '<button class="btn big">Salvar nova senha e entrar</button></form></section>');
    exit;
}
// ---------- Pedido nº 67: dono define a senha da CONTA com CODIGO UNICO ----------
// Caminho unico (o e-mail de redefinicao nao chega): so vale pra conta do
// dono (e-mail = admin_email do config), com o codigo de 8 caracteres que
// so aparece na nota do pedido nº 67 na Central. Codigo guardado como
// hash, validade de 30 minutos, uso unico, maximo 5 tentativas. Definida
// a senha, o dono ja cai logado e segue pro ?p=admin (criar a senha do
// admin, cujo hash segue vazio).
if ($p === 'definir-senha-codigo') {
    owner_code_67_arm();
    if ((string)(setting_get('owner_code_67_used') ?? '') !== '') {
        layout('Definir senha — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Código já usado</h1><p class="meta">Este código único já foi usado pra definir a senha da conta do dono e não vale mais. Entre com o e-mail e a senha nova na tela de login.</p><p class="meta"><a href="?p=entrar-conta">Ir pra tela de entrar</a></p></section>'); exit;
    }
    if (!owner_code_67_active()) {
        layout('Definir senha — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Código vencido</h1><p class="meta">Este código único venceu (ele vale por 30 minutos) e não pode mais ser usado. Peça um novo código na Central de Sites.</p><p class="meta"><a href="?p=entrar-conta">Voltar pra entrar</a></p></section>'); exit;
    }
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $emailIn = trim((string)($_POST['email'] ?? ''));
        $codeIn = (string)($_POST['code'] ?? '');
        $pw = (string)($_POST['password'] ?? ''); $pw2 = (string)($_POST['password2'] ?? '');
        $st = db()->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(?)");
        $st->execute([$emailIn]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        $isOwner = $u && mb_strtolower($emailIn) === mb_strtolower(admin_email());
        if (!$isOwner || !owner_code_67_check($codeIn)) {
            if ($isOwner) owner_code_67_register_fail();
            $err = 'E-mail ou código inválidos. Confira o e-mail da conta do dono e o código único de 8 caracteres.';
        } elseif (strlen($pw) < 8) {
            $err = 'A senha precisa ter pelo menos 8 caracteres.';
        } elseif ($pw !== $pw2) {
            $err = 'A confirmação não bate com a senha. Digite a mesma senha nos dois campos.';
        }
        if (!$err && $isOwner) {
            db()->prepare("UPDATE users SET pass_hash = ? WHERE id = ?")->execute([password_hash($pw, PASSWORD_DEFAULT), (int)$u['id']]);
            $st2 = db()->prepare("SELECT pass_hash FROM users WHERE id = ?"); $st2->execute([(int)$u['id']]);
            if (!password_verify($pw, (string)$st2->fetchColumn())) {
                $err = 'Não foi possível gravar a nova senha. Tente de novo — nada foi alterado.';
            } else {
                owner_code_67_kill(true);
                login_clear_fails((string)$u['email']);
                user_remember_revoke_all((int)$u['id']); // nº 118: senha nova revoga os 'manter conectado' antigos
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                user_remember_issue(); // nº 118: e ja emite um novo pra este aparelho
                header('Location: ?p=admin'); exit;
            }
        }
    }
    layout('Definir a senha da conta — AcheLinks Grupos WhatsApp', '<section class="box auth-box"><h1>Definir a senha da conta</h1><p class="meta">Tela só do <strong>dono do site</strong>: digite o e-mail da conta do dono, o <strong>código único de 8 caracteres</strong> e a sua nova senha. O código vale por <strong>30 minutos</strong>, só pode ser usado <strong>uma vez</strong> e, depois de salvar, você já entra e cai na tela de criar a senha do admin.</p>' . ($err ? '<p class="err">' . e($err) . '</p>' : '')
        . '<form method="post" action="?p=definir-senha-codigo">'
        . '<label>E-mail da conta do dono<input name="email" type="email" required placeholder="E-mail" autocomplete="email"></label>'
        . '<label>Código único<input name="code" type="text" required maxlength="12" placeholder="8 caracteres" autocomplete="one-time-code" style="text-transform:uppercase"></label>'
        . '<label>Nova senha da conta<input name="password" type="password" required minlength="8" placeholder="Mínimo 8 caracteres" autocomplete="new-password"></label>'
        . '<label>Repita a nova senha<input name="password2" type="password" required minlength="8" autocomplete="new-password"></label>'
        . '<button class="btn big">Salvar nova senha e entrar</button></form>'
        . '<p class="meta auth-alt"><a href="?p=entrar-conta">Voltar pra entrar</a></p></section>');
    exit;
}
if ($p === 'sair') { user_remember_revoke_current(); admin_remember_revoke_current(); session_destroy(); header('Location: ?p=home'); exit; } // nº 118: Sair revoga o 'manter conectado' do cliente deste aparelho na hora

if($p==='criar-conta'){$err='';$refCode125=trim((string)($_SESSION['aff_ref']??($_COOKIE['achegrupo_ref']??($_GET['ref']??''))));$refUser125=$refCode125!==''?affiliate_user_by_code($refCode125):null;if($_SERVER['REQUEST_METHOD']==='POST'){$hash=password_hash($_POST['password']??'',PASSWORD_DEFAULT);$isAdmin=mb_strtolower(trim($_POST['email']??''))===mb_strtolower(admin_email())?1:0;try{db()->prepare("INSERT INTO users (name, email, pass_hash, is_admin) VALUES (?,?,?,?)")->execute([trim($_POST['name']??''),trim($_POST['email']??''),$hash,$isAdmin]);$newUid125=(int)db()->lastInsertId();signup_watch249_on_register($newUid125); /* pedido nº 249: vigia de novos inscritos */ if($refUser125) affiliate_register_referral((int)$refUser125['id'],$newUid125,$refCode125);session_regenerate_id(true);$_SESSION['uid']=$newUid125;user_remember_issue();$pendingSave209=apply_pending_save_209();if($pendingSave209>0){$_SESSION['link_flash']='Grupo salvo! Ele está na aba Salvos do seu painel.';header('Location: ?p=grupo&id='.$pendingSave209);exit;}header('Location: ?p=painel');exit;}catch(Throwable $e){$err='Este e-mail já tem conta. Faça login.';}}layout('Criar conta — AcheLinks Grupos WhatsApp','<section class="box auth-box"><img class="auth-logo" src="' . e(site_base()) . '/assets/logo-achegrupo-empilhada.webp?v=50" alt="AcheLinks Grupos WhatsApp" width="900" height="587"><h1>Criar conta grátis</h1>'.($refUser125?'<p class="ok"><strong>Você entrou pelo convite de um afiliado!</strong> Ao publicar seu primeiro grupo, você ganha <strong>'.affiliate_reward_hours245().' impulso(s) de 1 hora</strong> de destaque no seu saldo — sem pagar nada.</p>':'').($err?'<p class="err">'.e($err).'</p>':'').'<form method="post"><label>Seu nome<input name="name" required placeholder="Seu nome" autocomplete="name"></label><label>E-mail<input name="email" type="email" required placeholder="E-mail" autocomplete="email"></label><label>Senha<input name="password" type="password" required placeholder="Senha" autocomplete="new-password"></label><button class="btn big">Criar conta</button></form><p class="meta auth-alt">Já tem conta? <a href="?p=entrar-conta">Entrar</a></p></section>');exit;}// ---------- Cadastro de grupo em 2 etapas + banner obrigatorio + antifraude ----------
if ($p === 'cadastrar-grupo') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $msg = '';
    $step = (int)($_GET['step'] ?? 1);
    if (isset($_GET['recomecar'])) { unset($_SESSION['reg']); $step = 1; }
    // Pedido nº 102: POST que chega VAZIO (arquivo maior que o limite do
    // servidor) era engolido em silencio — a pagina da etapa 2 so
    // reabria, sem nenhum aviso, e o clique em "Publicar gratis"
    // parecia MORTO. Agora esse caso ganha mensagem clara na tela.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $msg = '<p class="err">O envio foi grande demais e não chegou: reduza o tamanho da imagem (máximo de 25 MB) e toque em Publicar grátis de novo.</p>';
        if (!empty($_SESSION['reg'])) $step = 2;
    }

    // Etapa 1: cola o link, valida e busca nome/foto automaticamente.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === '1') {
        $meta = fetch_invite_meta(trim($_POST['invite_url'] ?? ''));
        if (!$meta['ok']) {
            $msg = '<p class="err">' . e($meta['error']) . '</p>';
        } else {
            // Pedido nº 119: guarda tambem a DESCRICAO puxada pelo link
            // (quando o WhatsApp expoe) pra etapa 2 ja abrir com ela
            // preenchida e editavel; sem descricao exposta, vai ''.
            $_SESSION['reg'] = ['invite_url' => $meta['invite_url'], 'name' => $meta['name'], 'photo_url' => $meta['photo_url'], 'description' => $meta['description'] ?? '', 'link_status' => $meta['link_status'] ?? 'unknown'];
            header('Location: ?p=cadastrar-grupo&step=2'); exit;
        }
    }

    // Etapa 2: banner opcional, foto, categoria, nome, descricao, regras, cidade/estado.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['step'] ?? '') === '2') {
        $reg = $_SESSION['reg'] ?? null;
        if (!$reg) { header('Location: ?p=cadastrar-grupo'); exit; }
        $bannerPath = '';
        if (!empty($_FILES['banner']['name'])) {
            $b = process_image_upload($_FILES['banner'], 'banner');
            if (!$b['ok']) $msg = '<p class="err">' . e($b['error']) . '</p>'; else $bannerPath = $b['path'];
        }
        if ($msg === '' && $bannerPath === '') {
            // Pedido nº 105: banner opcional — sem banner, o cadastro segue.
        }
        $photoPath = trim($_POST['photo_url'] ?? $reg['photo_url'] ?? '');
        if ($msg === '' && !empty($_FILES['photo']['name'])) {
            $ph = process_image_upload($_FILES['photo'], 'photo');
            if (!$ph['ok']) $msg = '<p class="err">' . e($ph['error']) . '</p>'; else $photoPath = $ph['path'];
        }
        if ($msg === '') {
            $rules = array_values(array_intersect(rules_options(), (array)($_POST['rules'] ?? [])));
            $state = strtoupper(trim($_POST['state'] ?? ''));
            if ($state !== '' && !in_array($state, uf_list(), true)) $state = '';
            $g = ['name' => trim($_POST['name'] ?? ''), 'category' => $_POST['category'] ?? '',
                  'description' => trim($_POST['description'] ?? ''), 'invite_url' => $reg['invite_url'],
                  'banner_url' => $bannerPath, 'photo_url' => $photoPath, 'rules' => implode('; ', $rules),
                  // Pedido nº 10: a antifraude reconhece o mesmo grupo tambem pelo cadastro do anunciante.
                  'user_id' => (int)$u['id'], 'user_email' => (string)$u['email']];
            if (mb_strlen($g['description']) < 20) {
                $msg = '<p class="err">Descrição muito curta: mínimo de 20 caracteres, com o objetivo e as regras do grupo.</p>';
            } else {
                // Pedido nº 99: grupo +18 guarda a foto (remota ou enviada),
                // porque foto/banner +18 agora sao exibidos na area Adulto.
                $g['photo_url'] = $photoPath;
                // Pedido nº 103: antifraud() retorna tambem a nota INTERNA
                // de revisao (sinal fraco publica marcado) e a mensagem
                // PUBLICA do bloqueio (generica nos casos de fraude/
                // proibido, sem citar a analise — nº 58/102). O motivo
                // detalhado ($reason) fica so no banco/admin.
                [$status, $reason, $reviewNote103, $publicReason103] = antifraud($g) + ['', '', '', ''];
                $linkStatus = $status === 'approved' ? ($reg['link_status'] ?? 'unknown') : 'unknown';
                // Pedido nº 5: aprovado entra gratis por apenas 1 dia (24h).
                $freeExp = $status === 'approved' ? '9999-12-31 23:59:59' : null; // n 201: sem expiracao de 24h
                // Pedido nº 210: grupo da categoria Adulto ja nasce
                // classificado pela orientacao (palavras-chave do nome e
                // da descricao; na duvida, 'geral').
                $oriNew210 = $g['category'] === 'Adulto 18+' ? adult_orientation_210((string)$g['name'], (string)$g['description']) : '';
                try {
                    db()->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, adult_orientation, status, block_reason, review_note, link_status, link_checked_at, free_expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                        ->execute([$u['id'], $g['name'], $g['category'], $g['description'], $g['invite_url'], $photoPath, $bannerPath,
                                   $g['rules'], trim($_POST['city'] ?? ''), $state,
                                   $g['category'] === 'Adulto 18+' ? 1 : 0, $oriNew210, $status, $reason, (string)$reviewNote103,
                                   $linkStatus, date('Y-m-d H:i:s'), $freeExp]);
                } catch (Throwable $e103) {
                    try {
                        db()->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, adult_orientation, status, block_reason, link_status, link_checked_at, free_expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                            ->execute([$u['id'], $g['name'], $g['category'], $g['description'], $g['invite_url'], $photoPath, $bannerPath,
                                       $g['rules'], trim($_POST['city'] ?? ''), $state,
                                       $g['category'] === 'Adulto 18+' ? 1 : 0, $oriNew210, $status, $reason,
                                       $linkStatus, date('Y-m-d H:i:s'), $freeExp]);
                    } catch (Throwable $e210) {
                        db()->prepare("INSERT INTO groups_whats (user_id, name, category, description, invite_url, photo_url, banner_url, rules, city, state, is_adult, status, block_reason, link_status, link_checked_at, free_expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                            ->execute([$u['id'], $g['name'], $g['category'], $g['description'], $g['invite_url'], $photoPath, $bannerPath,
                                       $g['rules'], trim($_POST['city'] ?? ''), $state,
                                       $g['category'] === 'Adulto 18+' ? 1 : 0, $status, $reason,
                                       $linkStatus, date('Y-m-d H:i:s'), $freeExp]);
                    }
                }
                $newGroupId = (int)db()->lastInsertId();
                // Pedido nº 27: aprovado OU recusado gera notificacao no painel (sininho) + e-mail.
                notify_owner_group_status(['id' => $newGroupId, 'name' => $g['name']], $status, (string)$reason);
                if ($status === 'approved') {
                    // Pedido nº 10: registra o uso do dia gratis com a data de hoje (carencia de 7 dias pro mesmo grupo).
                    register_free_use($g, (int)$u['id'], (string)$u['email'], $newGroupId);
                    // Pedido nº 157: se o link era de um anuncio GARIMPADO, o anuncio do dono SUBSTITUI o garimpado agora (sai o garimpado, fica so o dele).
                    try { replace_garimpado_by_owner_157((string)$g['invite_url'], $newGroupId); } catch (Throwable $e157) { /* substituicao nunca derruba o cadastro aprovado */ }
                    // Pedido nº 125: primeiro grupo do convidado = premio pro afiliado + bonus +6h neste grupo.
                    affiliate_on_first_group((int)$u['id'], $newGroupId);
                    notify_email($u['email'], 'Seu grupo já está no ar no AcheLinks Grupos WhatsApp',
                        "Olá, {$u['name']}!\n\nSeu grupo \"{$g['name']}\" já está no ar no AcheLinks Grupos WhatsApp, grátis e sem sair do ar em 24 horas — ele fica no ar como grupo normal. " . plan_benefits_text() . "Pra ir pro topo (carrossel Premium, categoria, relacionados e busca), pague um plano de destaque no seu painel (" . expiry_plans_text() . ").\nVeja em " . (cfg()['site_url'] ?? 'https://gruposwhatsapp.achelinks.com.br') . "\n");
                    unset($_SESSION['reg']);
                    // Pedido nº 102 (completa o nº 26): fim do cadastro numa
                    // TELA PROPRIA de conclusao — antes a oferta caia
                    // misturada no topo do formulario da etapa 1 e parecia
                    // que nada tinha acontecido. Agora: confirmacao do
                    // gratis de 24h, BENEFICIOS primeiro, planos pagos com
                    // os precos do admin indo pro checkout (destacar), e a
                    // saida clara de quem nao quer pagar: concluir no
                    // gratis, com o grupo ja publicado.
                    $offerForms26 = express_active() ? '<form method="post" action="?p=destacar"><input type="hidden" name="group_id" value="' . $newGroupId . '"><input type="hidden" name="days" value="' . express_days() . '"><button class="btn-sm btn">' . icon_svg('zap') . ' Impulso ' . express_hours() . 'h Premium — R$ ' . number_format(express_price(), 2, ',', '.') . '</button></form>' : '';
                    foreach (plans() as $dPlan26 => $pricePlan26) {
                        $offerForms26 .= '<form method="post" action="?p=destacar"><input type="hidden" name="group_id" value="' . $newGroupId . '"><input type="hidden" name="days" value="' . (int)$dPlan26 . '"><button class="btn-sm btn">' . (int)$dPlan26 . ' dias — R$ ' . number_format($pricePlan26, 2, ',', '.') . '</button></form>';
                    }
                    $doneHtml = '<section class="box"><h1>Seu grupo já está no ar!</h1>'
                        . '<p class="ok">Publicado de graça e <strong>fica no ar</strong> — sem sair do ar em 24 horas. Ele aparece nas listas, na busca e na categoria como grupo normal. Destaque Premium é à parte, quando você quiser ir pro topo.</p>'
                        . '<p><a class="btn" href="?p=grupo&id=' . $newGroupId . '">Ver meu grupo publicado</a></p>'
                        . plan_benefits_html()
                        . '<div class="express-box"><strong>Quer seu grupo no topo?</strong><br><span class="meta">O que você compra é divulgação forte: carrossel Premium, topo da categoria, dos relacionados e da busca, pelo período do plano. Acabou o destaque, seu grupo continua no ar como normal. Pague com Pix aqui no site (ativação automática, sem atendimento):</span><div class="offer-plans">' . $offerForms26 . '</div></div>'
                        . '<p style="margin-top:16px"><a class="btn btn-publish-free" href="?p=painel">Não quero plano agora — concluir no grátis e ir pro meu painel</a></p>'
                        . '<p class="meta">Sem problema: seu grupo já está publicado grátis e fica no ar. Você pode destacar depois, no seu painel, a qualquer momento.</p></section>';
                    layout('Divulgar meu grupo', $doneHtml);
                    exit;
                } else {
                    // Pedido nº 103 + nº 102: barrado NUNCA fica no botao
                    // mudo — a tela mostra a mensagem publica clara da
                    // antifraude (generica em fraude/proibido, sem citar a
                    // analise; especifica so em regra de formulario/
                    // negocio). Motivo detalhado fica interno (admin).
                    $pub103 = trim((string)($publicReason103 ?? '')) !== '' ? (string)$publicReason103 : 'Este grupo não pôde ser publicado. Confira o link, o nome e a descrição e tente de novo.';
                    // Pedido nº 121: mesmo link dentro do intervalo = caixinha CURTA (sem textao), com botao pros planos (painel).
                    if (is_free_reuse_reason($pub103)) {
                        $msg = '<div class="free-reuse-box" style="background:#fff8e1;border:1px solid #f2d06b;border-radius:12px;padding:14px 16px;margin:0 0 14px;line-height:1.5"><p style="margin:0 0 10px;font-weight:600">' . e($pub103) . '</p><p style="margin:0"><a class="btn" href="?p=painel">Veja os planos</a></p></div>';
                    } else {
                        $msg = '<p class="err">' . e($pub103) . '</p>';
                    }
                }
            }
        }
        if ($msg !== '' && !str_contains($msg, 'já está no ar')) $step = 2;
    }

    if ($step === 2 && !empty($_SESSION['reg'])) {
        $reg = $_SESSION['reg'];
        $opts = '';
        foreach (categories() as $ct) $opts .= '<option>' . e($ct) . '</option>';
        $ufs = '<option value="">Estado (opcional)</option>';
        foreach (uf_list() as $uf) $ufs .= '<option>' . $uf . '</option>';
        $checks = '';
        foreach (rules_options() as $r) $checks .= '<label class="check"><input type="checkbox" name="rules[]" value="' . e($r) . '"> ' . e($r) . '</label>';
        // Pedido nº 120: etapa da foto LIMPA — sem caixa verde de
        // explicação e sem o segundo campo de upload. A foto puxada pelo
        // link fica no CENTRO, num círculo MAIOR (176px), com o NOME do
        // grupo logo abaixo; a ÚNICA forma de trocar a foto é o botãozinho
        // Editar sobre o círculo (abre galeria/fototeca/arquivos). O input
        // file fica invisível dentro do próprio bloco e mantém name="photo"
        // e id="regPhoto", então o envio (POST step=2) não muda. O sistema
        // segue recortando em círculo a partir do centro (object-fit:cover),
        // sem texto explicando isso.
        $heroPhoto120 = $reg['photo_url'] ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="176" height="176"><rect width="176" height="176" fill="#25D366"/><text x="88" y="112" font-size="72" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($reg['name'], 0, 1)) . '</text></svg>');
        $fetchedPhoto = '<div class="reg-photo"><div class="reg-photo-wrap"><img class="reg-photo-img" id="regPhotoImg" width="176" height="176" src="' . e($heroPhoto120) . '" alt="Foto do grupo"><label class="reg-photo-edit" for="regPhoto">Editar</label><input type="file" class="reg-photo-input" id="regPhoto" name="photo" accept="image/jpeg,image/png,image/webp,image/gif"></div><p class="reg-photo-name" id="regPhotoName">' . e($reg['name'] !== '' ? $reg['name'] : 'Nome do grupo') . '</p></div>';
        // Pedido nº 119: descricao puxada pelo link entra PREENCHIDA no
        // campo (editavel) e ganha um avisinho; sem descricao exposta pelo
        // WhatsApp, o campo fica vazio pro cliente escrever (vale o minimo).
        $fetchedDesc = trim((string)($reg['description'] ?? ''));
        $fetchedDescNote = $fetchedDesc !== '' ? '<p class="meta">Descrição encontrada pelo link — já preenchemos o campo pra você. Confira e edite se quiser:</p>' : '';
        // Pedido nº 48: PREVIA AO VIVO do cartao de verdade (foto redonda,
        // nome, resuminho de umas 5 palavras, cliques e botao Entrar),
        // atualizada por JS conforme a pessoa preenche, antes de publicar.
        $pvDefaultPhoto = $reg['photo_url'] ?: 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#25D366"/><text x="48" y="60" font-size="36" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr($reg['name'], 0, 1)) . '</text></svg>');
        $previewCard = '<div class="pv-wrap"><h2 class="pv-title">Prévia do seu anúncio</h2><p class="meta">É assim que o seu grupo vai aparecer no site. A prévia muda na hora, conforme você preenche o nome, a descrição e a foto — antes de você concluir e publicar.</p>'
            . '<article class="card card-v3 pv-card"><span class="card-round"><img class="card-round-img" id="pvPhoto" width="96" height="96" src="' . e($pvDefaultPhoto) . '" alt="Prévia da foto do grupo"></span>'
            . '<div class="card-info-box"><div class="card-main"><div class="card-info"><h3 id="pvName">' . e($reg['name'] !== '' ? $reg['name'] : 'Nome do grupo') . '</h3>'
            . '<p class="card-summary" id="pvSummary">Grupo no WhatsApp</p><p class="meta card-stats">' . icon_svg('eye') . ' <strong>0 visualizações</strong></p></div></div>'
            . '<span class="btn-join-card">Entrar no grupo</span></div></article></div>';
        $previewScript = '<script>(function(){var n=document.getElementById("regName"),d=document.getElementById("regDescription"),c=document.getElementById("regCategory"),f=document.getElementById("regPhoto"),pn=document.getElementById("pvName"),ps=document.getElementById("pvSummary"),pp=document.getElementById("pvPhoto"),rp=document.getElementById("regPhotoImg"),rn=document.getElementById("regPhotoName");if(!n||!pn)return;var defPhoto=pp.getAttribute("src");function summ(){var s=(d?d.value:"").replace(/\s+/g," ").trim();if(s.length>=10){var parts=s.split(/[.!?,;:]/);var first=(parts[0]||s).trim();if(first.length>=4)s=first;}if(s.length<10){var cat=c?c.value:"";s=cat?("Grupo de "+cat+" no WhatsApp"):"Grupo no WhatsApp";}var w=s.split(/\s+/).filter(Boolean);if(w.length>5)w=w.slice(0,5);return w.join(" ").replace(/[ .,;:!?]+$/,"");}function upd(){var nm=(n.value||"").trim()||"Nome do grupo";pn.textContent=nm;if(rn)rn.textContent=nm;ps.textContent=summ();}[n,d,c].forEach(function(el){if(el){el.addEventListener("input",upd);el.addEventListener("change",upd);}});if(f){f.addEventListener("change",function(){if(f.files&&f.files[0]){var u120=URL.createObjectURL(f.files[0]);pp.src=u120;if(rp)rp.src=u120;}else{pp.src=defPhoto;if(rp)rp.src=defPhoto;}});}upd();})();</script>';
        // Pedido nº 102: validacao VISIVEL na pagina (JS) — antes, faltando
        // banner/descricao, o clique em Publicar so disparava a bolhinha
        // nativa do navegador la em cima no campo, longe do botao, e a
        // pagina parecia MORTA (nada acontecia). Agora o que falta aparece
        // escrito numa caixa vermelha JUNTO do botao, a pagina rola ate
        // ela e o campo que falta ganha foco. O servidor continua
        // conferindo tudo (as mensagens dele tambem rolam pra vista).
        $validateScript = '<script>(function(){var form=document.getElementById("regForm");if(!form)return;var err=document.getElementById("regError");var btn=document.getElementById("regPublishBtn");function show(msg,field){if(err){err.textContent=msg;err.style.display="block";err.scrollIntoView({block:"center",behavior:"smooth"});}if(field){setTimeout(function(){try{field.focus({preventScroll:true});}catch(e){field.focus();}},350);}return false;}form.addEventListener("submit",function(ev){var banner=document.getElementById("regBanner");var name=document.getElementById("regName");var desc=document.getElementById("regDescription");/* Pedido nº 105: banner opcional — não bloqueia a publicação. */if(banner&&banner.files&&banner.files[0]&&banner.files[0].size>25*1024*1024){ev.preventDefault();return show("O banner é grande demais (máximo de 25 MB): envie uma imagem um pouco menor e toque em Publicar grátis de novo.",banner);}if(name&&!name.value.trim()){ev.preventDefault();return show("Falta o nome do grupo: preencha o nome e toque em Publicar grátis de novo.",name);}if(desc&&desc.value.trim().length<20){ev.preventDefault();return show("A descrição está muito curta ("+desc.value.trim().length+" caracteres): conte o objetivo e as regras do grupo com pelo menos 20 caracteres e toque em Publicar grátis de novo.",desc);}if(err)err.style.display="none";if(btn){btn.disabled=true;btn.textContent="Publicando…";}});var sm=document.getElementById("regMsg");if(sm&&sm.querySelector(".err")){sm.scrollIntoView({block:"center"});}})();</script>';
        layout('Divulgar meu grupo — etapa 2', '<style>.pv-wrap{margin:22px 0 10px;clear:both}.pv-card{height:auto!important;min-height:0!important;max-height:none!important;overflow:visible!important;pointer-events:none}.publish-bar{margin:18px 0 4px;clear:both}.btn-publish{display:block;width:100%;padding:17px 18px;font-size:1.1rem;position:relative;z-index:5;text-align:center}.reg-error{display:none;background:#fdeceb;color:#7a1a14;border:1px solid #f2b8b5;border-radius:12px;padding:12px 14px;font-weight:600;margin:0 0 12px;line-height:1.5}.btn-publish-free{background:#fff;color:#0a7a42!important;border:2px solid #25D366}.reg-photo{text-align:center;margin:20px 0 8px}.reg-photo-wrap{position:relative;display:inline-block;line-height:0}.reg-photo-img{width:176px;height:176px;border-radius:50%;object-fit:cover;display:block;background:#f2f5f3;border:4px solid #fff;box-shadow:0 8px 22px rgba(6,61,36,.18)}.reg-photo-edit{display:inline-flex!important;align-items:center;position:absolute;right:2px;bottom:12px;background:#25D366;color:#04331b;font-weight:800;font-size:.88rem;line-height:1;padding:9px 14px;border-radius:999px;box-shadow:0 4px 12px rgba(6,61,36,.25);cursor:pointer;border:2px solid #fff}.reg-photo-edit:active{transform:scale(.97)}.reg-photo-input{position:absolute!important;width:1px!important;height:1px;opacity:0;overflow:hidden;clip:rect(0 0 0 0)}.reg-photo-name{font-size:1.28rem;font-weight:800;color:#111b16;margin:12px 0 0;line-height:1.25;overflow-wrap:anywhere}@media(max-width:380px){.reg-photo-img{width:160px;height:160px}}</style><section class="box"><p class="steps">Etapa 1 ' . icon_svg('check') . ' Link validado · <strong>Etapa 2 de 2</strong></p><h1>Banner e dados do grupo</h1>' . plan_benefits_html() . '<div id="regMsg">' . $msg . '</div>'
            . '<p class="meta">Seu link: ' . e($reg['invite_url']) . ' · <a href="?p=cadastrar-grupo&recomecar=1">trocar o link</a></p>'
            . '<form method="post" enctype="multipart/form-data" id="regForm" novalidate><input type="hidden" name="step" value="2">'
            . '<label>Banner do grupo (opcional — horizontal 2:1; qualquer tamanho, o site otimiza sozinho)<input type="file" id="regBanner" name="banner" accept="image/jpeg,image/png,image/webp,image/gif" required></label>'
            . $fetchedPhoto
            . ''
            . '<input type="hidden" name="photo_url" value="' . e($reg['photo_url']) . '">'
            . '<input id="regName" name="name" required value="' . e($reg['name']) . '" placeholder="Nome do grupo">'
            . '<select id="regCategory" name="category">' . $opts . '</select>'
            . $fetchedDescNote
            . '<textarea id="regDescription" name="description" required minlength="20" placeholder="Descrição do grupo (mínimo 20 caracteres): objetivo e regras">' . e($fetchedDesc) . '</textarea>'
            . '<fieldset class="rules-box"><legend>Regras do grupo</legend>' . $checks . '</fieldset>'
            . '<input name="city" placeholder="Cidade (opcional)">'
            . '<select name="state">' . $ufs . '</select>'
            . '</form>'
            . $previewCard
            . '<div class="publish-bar"><p class="reg-error" id="regError" role="alert"></p><button class="btn btn-publish" type="submit" form="regForm" id="regPublishBtn">Publicar grátis</button></div>' . $previewScript . $validateScript
            . '<p class="meta">Banner opcional. <strong>Grátis e fica no ar:</strong> seu grupo fica divulgado de graça, sem sair do ar em 24 horas, aparecendo nas listas, na busca e na categoria como grupo normal. O que se vende é o <strong>destaque</strong>: carrossel Premium, topo da categoria, dos relacionados e da busca, pelo período do plano.</p></section>');
        exit;
    }

    layout('Divulgar meu grupo', '<section class="box"><p class="steps"><strong>Etapa 1 de 2</strong> · Etapa 2: banner e dados</p><h1>Divulgar meu grupo (grátis)</h1>' . plan_benefits_html() . $msg
        . '<form method="post"><input type="hidden" name="step" value="1">'
        . '<input name="invite_url" required placeholder="Cole o link: chat.whatsapp.com/... (grupo/comunidade) ou whatsapp.com/channel/... (canal)">'
        . '<button class="btn">Validar link e continuar</button></form>'
        . '<p class="meta">Pelo link, o site puxa sozinho a foto, o nome e — quando o WhatsApp mostra — a descrição do grupo, da comunidade ou do canal, já preenchidos pra você só conferir. Na próxima etapa você pode enviar o banner (opcional) e completa o cadastro: a foto do grupo é pedida quadrada (1:1), pro redondinho do anúncio, e você vê uma prévia de como seu grupo vai aparecer nas listas antes de publicar. Divulgado, seu grupo fica no ar grátis, sem sair do ar em 24 horas, e ganha visibilidade pra quem procura esse tema.</p></section>');
    exit;
}

// Pedido nº 2: dono atualiza o link quebrado pelo painel, sem custo.
// O site valida o link novo na hora; ativo, o selo volta pra "Link funcionando".
if ($p === 'atualizar-link' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $gid = (int)($_POST['group_id'] ?? 0);
    $newUrl = normalize_invite_url((string)($_POST['invite_url'] ?? ''));
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=?");
    $st->execute([$gid, $u['id']]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { $_SESSION['painel_err'] = 'Grupo não encontrado no seu painel.'; header('Location: ?p=painel'); exit; }
    // Pedido nº 139: erro na correcao volta pra propria correcao deste
    // grupo (ancora #corrigir-<id>), pra ele tentar de novo sem se perder.
    $fixBack139 = '?p=painel&corrigir=' . $gid . '#corrigir-' . $gid;
    $meta = fetch_invite_meta($newUrl);
    if (!$meta['ok']) { $_SESSION['painel_err'] = $meta['error']; header('Location: ' . $fixBack139); exit; }
    $dup = db()->prepare("SELECT id FROM groups_whats WHERE invite_url=? AND id!=? AND status!='blocked'");
    $dup->execute([$newUrl, $gid]);
    if ($dup->fetch()) { $_SESSION['painel_err'] = 'Este link já está cadastrado em outro grupo do AcheLinks Grupos WhatsApp.'; header('Location: ' . $fixBack139); exit; }
    // Pedido nº 10: link novo que e o codigo de OUTRO grupo ja divulgado nao
    // pode ser usado aqui (o codigo identifica o grupo inteiro no registro);
    // e atualizar o link NAO libera outro dia gratis nem reinicia a carencia
    // de 7 dias (register_free_use preserva a data original deste grupo).
    $reuse = find_free_reuse(['invite_url' => $newUrl, 'name' => '', 'photo_url' => '', 'user_id' => 0, 'user_email' => ''], $gid);
    if ($reuse && (int)($reuse['group_id'] ?? 0) !== $gid) { $_SESSION['painel_err'] = 'Este link é de outro grupo que já foi divulgado no AcheLinks Grupos WhatsApp e está na carência de ' . free_cooldown_days() . ' dias do dia grátis. Use o link de convite do seu próprio grupo.'; header('Location: ' . $fixBack139); exit; }
    $newStatus = ($meta['link_status'] ?? 'unknown') === 'ok' ? 'ok' : 'unknown';
    db()->prepare("UPDATE groups_whats SET invite_url=?, link_status=?, link_checked_at=?, link_down_since=NULL, link_reports_broken=0, link_reports_ok=0 WHERE id=?")
        ->execute([$newUrl, $newStatus, date('Y-m-d H:i:s'), $gid]);
    // Pedido nº 10: registra o codigo novo como sendo do MESMO grupo, com a data do uso gratis original.
    register_free_use(['invite_url' => $newUrl, 'name' => $g['name'], 'photo_url' => $g['photo_url'] ?? ''], (int)$u['id'], (string)$u['email'], $gid);
    // Pedido nº 3: link novo aceito (quebrado e rejeitado antes, entao o grupo
    // esta de volta) => a notificacao de link quebrado recebe baixa sozinha.
    // Se a revalidacao futura achar o link novo caido, notifica de novo.
    resolve_link_notifications($gid);
    $_SESSION['painel_flash'] = $newStatus === 'ok'
        ? 'Link corrigido e verificado: seu grupo voltou ao normal, com o selo “Link funcionando”, e o aviso de problema foi resolvido.'
        : 'Link corrigido e atualizado. A verificação completa roda automaticamente em seguida e o aviso de problema foi resolvido.';
    header('Location: ?p=painel#grupo-' . $gid); exit;
}

// Pedido nº 3: anunciante marca notificacao(oes) como lida(s) no painel.
if ($p === 'notif-ler' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $nid = (int)($_POST['id'] ?? 0);
    if ($nid > 0) {
        db()->prepare("UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?")->execute([$nid, $u['id']]);
    } else {
        db()->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$u['id']]);
    }
    // Pedido nº 122: clique no sininho marca como lido via AJAX — o
    // contador some na hora, sem recarregar nem sair da pagina.
    if ((string)($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'unread' => 0]);
        exit;
    }
    // Pedido nº 46: marcar como lida acontece na caixinha do sininho;
    // volta pra pagina de onde a pessoa estava (nunca joga pra uma aba do painel).
    $back = (string)($_SERVER['HTTP_REFERER'] ?? '');
    header('Location: ' . ($back !== '' ? $back : '?p=painel')); exit;
}

// Pedido nº 46: EXCLUIR grupo do painel — a dona apaga de vez qualquer
// grupo dela, em QUALQUER status: publicado (approved), pendente (pending),
// expirado e INCLUSIVE rejeitado/bloqueado pela antifraude (blocked).
// So apaga grupo do proprio dono (user_id da sessao). Pagamentos ficam
// guardados (registro financeiro do admin); notificacoes, estatisticas
// diarias, votos de link e denuncias daquele grupo sao apagados junto.
if ($p === 'excluir-grupo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $gid = (int)($_POST['group_id'] ?? 0);
    $st = db()->prepare("SELECT id, name FROM groups_whats WHERE id=? AND user_id=?");
    $st->execute([$gid, $u['id']]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { $_SESSION['painel_err'] = 'Grupo não encontrado no seu painel.'; header('Location: ?p=painel'); exit; }
    foreach (['notifications', 'group_daily_stats', 'link_reports', 'reports'] as $t) {
        try { db()->prepare("DELETE FROM $t WHERE group_id=?")->execute([$gid]); } catch (Throwable $e) { /* tabela opcional */ }
    }
    db()->prepare("DELETE FROM groups_whats WHERE id=? AND user_id=?")->execute([$gid, $u['id']]);
    $_SESSION['painel_flash'] = 'Grupo “' . $g['name'] . '” excluído de vez do seu painel.';
    header('Location: ?p=painel'); exit;
}

// ---------- Painel do cliente ----------

// Pedido nº 117: EDITAR grupo pelo painel (botao Editar do cartao) —
// nome, categoria, descricao e regras, so do proprio dono.
if ($p === 'editar-grupo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $gid = (int)($_POST['group_id'] ?? 0);
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=?");
    $st->execute([$gid, $u['id']]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) { $_SESSION['painel_err'] = 'Grupo não encontrado no seu painel.'; header('Location: ?p=painel'); exit; }
    $name = trim((string)($_POST['name'] ?? ''));
    $cat = trim((string)($_POST['category'] ?? ''));
    if ($name === '' || !in_array($cat, categories(), true)) { $_SESSION['painel_err'] = 'Confira o nome e a categoria do grupo.'; header('Location: ?p=painel'); exit; }
    // Pedido nº 210: editar grupo adulto reclassifica a orientacao
    // pelas palavras-chave do novo nome/descricao.
    $descEdit210 = trim((string)($_POST['description'] ?? ''));
    $oriEdit210 = $cat === 'Adulto 18+' ? adult_orientation_210($name, $descEdit210) : '';
    // Pedido nº 217: o pop-up de Editar tambem traz FOTO e LINK (como no
    // cadastro). Foto: so troca se uma imagem nova for escolhida (sem
    // arquivo, mantem a atual). Link: so valida/troca se mudou — precisa
    // ser link oficial do WhatsApp e nao pode ser de outro grupo.
    $photoEdit217 = (string)($g['photo_url'] ?? '');
    if (!empty($_FILES['photo']['name'])) {
        $ph217 = process_image_upload($_FILES['photo'], 'photo');
        if (!$ph217['ok']) { $_SESSION['painel_err'] = $ph217['error']; header('Location: ?p=painel'); exit; }
        $photoEdit217 = (string)$ph217['path'];
    }
    $inviteEdit217 = (string)($g['invite_url'] ?? '');
    $inviteChanged217 = false;
    if (isset($_POST['invite_url'])) {
        $newInvite217 = normalize_invite_url((string)$_POST['invite_url']);
        if ($newInvite217 === '') { $_SESSION['painel_err'] = 'Link inválido: use o link oficial do WhatsApp — chat.whatsapp.com do grupo/comunidade ou whatsapp.com/channel do canal.'; header('Location: ?p=painel'); exit; }
        if ($newInvite217 !== $inviteEdit217) {
            $dup217 = db()->prepare("SELECT id FROM groups_whats WHERE invite_url=? AND id!=? AND status!='blocked'");
            $dup217->execute([$newInvite217, $gid]);
            if ($dup217->fetch()) { $_SESSION['painel_err'] = 'Este link já está cadastrado em outro grupo do AcheLinks Grupos WhatsApp.'; header('Location: ?p=painel'); exit; }
            $inviteEdit217 = $newInvite217; $inviteChanged217 = true;
        }
    }
    try {
        db()->prepare("UPDATE groups_whats SET name=?, category=?, description=?, rules=?, is_adult=?, adult_orientation=?, photo_url=?, invite_url=? WHERE id=? AND user_id=?")
            ->execute([$name, $cat, $descEdit210, trim((string)($_POST['rules'] ?? '')), $cat === 'Adulto 18+' ? 1 : 0, $oriEdit210, $photoEdit217, $inviteEdit217, $gid, $u['id']]);
    } catch (Throwable $e210e) {
        try {
            db()->prepare("UPDATE groups_whats SET name=?, category=?, description=?, rules=?, is_adult=?, photo_url=?, invite_url=? WHERE id=? AND user_id=?")
                ->execute([$name, $cat, $descEdit210, trim((string)($_POST['rules'] ?? '')), $cat === 'Adulto 18+' ? 1 : 0, $photoEdit217, $inviteEdit217, $gid, $u['id']]);
        } catch (Throwable $e217e) {
            db()->prepare("UPDATE groups_whats SET name=?, category=?, description=?, rules=?, is_adult=? WHERE id=? AND user_id=?")
                ->execute([$name, $cat, $descEdit210, trim((string)($_POST['rules'] ?? '')), $cat === 'Adulto 18+' ? 1 : 0, $gid, $u['id']]);
        }
    }
    if ($inviteChanged217) {
        try { db()->prepare("UPDATE groups_whats SET link_status='unknown', link_down_since=NULL WHERE id=?")->execute([$gid]); } catch (Throwable $e217l) {}
    }
    $_SESSION['painel_flash'] = 'Grupo “' . $name . '” atualizado.';
    header('Location: ?p=painel'); exit;
}

// ---------- Pedido nº 125: pagina COMPARTILHE E GANHE (mockup v3) ----------
// Icones grandes, blocos uniformes: saldo, Como funciona (valor SEMPRE
// configurado, nunca fixo), Seu link (copiar/compartilhar), Seus resultados
// e o aviso do bonus do convidado (+6h) e do teto (48h/mes).
// ---------- Pedido nº 240: USAR IMPULSO do saldo no Meu Painel ----------
// 1 impulso = 12h de Premium no grupo escolhido (do proprio cliente),
// somando ao destaque ja ativo. Saldo sem validade.
if ($p === 'usar-impulso240' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user(); if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $gid240 = (int)($_POST['group_id'] ?? 0); $qty240 = (int)($_POST['qty'] ?? 1); if ($qty240 < 1) $qty240 = 1;
    // Pedido nº 244: usa o SALDO DAQUELE GRUPO (com o saldo geral antigo
    // como reserva, ver impulse_group_use244 no lib.php).
    $bal240 = impulse_group_balance244($gid240) + impulse_balance240((int)$u['id']);
    if ($qty240 > $bal240) $qty240 = $bal240;
    if ($gid240 > 0 && $qty240 > 0 && impulse_group_use244((int)$u['id'], $gid240, $qty240)) {
        $_SESSION['painel_flash'] = 'Impulso usado: ' . $qty240 . ($qty240 === 1 ? ' impulso' : ' impulsos') . ' = ' . ($qty240 * 12) . 'h de Premium aplicados neste grupo. Saldo deste grupo agora: ' . impulse_group_balance244($gid240) . ' impulso(s).';
    } else { $_SESSION['painel_err'] = 'Não foi possível usar o impulso: confira o grupo e se ele tem saldo suficiente.'; }
    header('Location: ?p=painel'); exit;
}
if ($p === 'usar-saldo-afiliado' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user(); if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $gid125 = (int)($_POST['group_id'] ?? 0); $mins125 = (int)($_POST['minutes'] ?? 0);
    $bal125 = affiliate_balance_minutes((int)$u['id']);
    if ($mins125 <= 0) $mins125 = $bal125;
    if ($mins125 > $bal125) $mins125 = $bal125;
    if ($gid125 > 0 && $mins125 > 0 && affiliate_use_balance((int)$u['id'], $gid125, $mins125)) {
        $_SESSION['painel_flash'] = 'Saldo usado: ' . affiliate_fmt_minutes($mins125) . ' de destaque aplicados no seu grupo. Novo saldo: ' . affiliate_fmt_minutes(affiliate_balance_minutes((int)$u['id'])) . '.';
    } else { $_SESSION['painel_err'] = 'Não foi possível usar o saldo: confira o grupo e se você tem saldo suficiente.'; }
    header('Location: ?p=painel'); exit;
}
// Pedido nº 245: POP-UP 'Usar meu saldo' — aplica impulsos de 1h do
// afiliado em um ou mais grupos de uma vez (qty_<id> por grupo).
if ($p === 'usar-saldo245' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user(); if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $alloc245 = [];
    foreach ($_POST as $k245 => $v245) { if (preg_match('/^qty_(\d+)$/', (string)$k245, $m245)) { $q245 = (int)$v245; if ($q245 > 0) $alloc245[(int)$m245[1]] = $q245; } }
    $tot245 = array_sum($alloc245);
    if ($tot245 > 0 && affiliate_impulses_use245((int)$u['id'], $alloc245)) {
        $_SESSION['painel_flash'] = 'Saldo usado: ' . $tot245 . ($tot245 === 1 ? ' impulso' : ' impulsos') . ' = ' . $tot245 . ($tot245 === 1 ? ' hora aplicada' : ' horas aplicadas') . ' nos seus grupos. Novo saldo: ' . affiliate_impulses_balance245((int)$u['id']) . ' impulso(s) de 1h.';
    } else { $_SESSION['painel_err'] = 'Não foi possível usar o saldo: confira as quantidades e se você tem saldo suficiente.'; }
    header('Location: ?p=compartilhar'); exit;
}
if ($p === 'compartilhar') {
    $u = current_user(); if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $bal125 = affiliate_balance_minutes((int)$u['id']); $stats125 = affiliate_stats((int)$u['id']); $reward125 = affiliate_reward_minutes();
    $imp245 = affiliate_impulses_balance245((int)$u['id']); $per245 = affiliate_reward_hours245();
    $link125 = affiliate_link_for_user((int)$u['id']);
    $myG125 = []; $stG125 = db()->prepare("SELECT id,name,photo_url,highlight_until FROM groups_whats WHERE user_id=? AND status='approved' ORDER BY created_at DESC"); $stG125->execute([(int)$u['id']]); $myG125 = $stG125->fetchAll(PDO::FETCH_ASSOC);
    // Pedido nº 245: a caixa verde mostra o SALDO DE IMPULSOS (1 impulso
    // = 1h) e o botao 'Usar meu saldo' abre o POP-UP do mockup v1.
    $useForm125 = '<button class="cg125-btn" type="button" id="cg245Open">Usar meu saldo <span>&rsaquo;</span></button>';
    // Saldo ANTIGO em minutos (<60 nao vira impulso): segue usavel pelo
    // caminho antigo, num bloco discreto — nada se perde (nº 222/245).
    $minsForm245 = '';
    if ($bal125 > 0 && $myG125) {
        $opts125=''; foreach($myG125 as $mg125) $opts125.='<option value="'.(int)$mg125['id'].'">'.e((string)$mg125['name']).'</option>';
        $minsForm245 = '<div class="cg125-card"><h2>Saldo antigo em minutos</h2><p class="meta" style="margin:0 0 10px">Você tem <strong>' . e(affiliate_fmt_minutes($bal125)) . '</strong> do formato antigo guardados. Dá pra usar direto num grupo:</p><form method="post" action="?p=usar-saldo-afiliado" class="cg245-mins"><label>Grupo<select name="group_id">'.$opts125.'</select></label><label>Minutos (vazio = tudo)<input type="number" name="minutes" min="1" max="'.$bal125.'" placeholder="'. $bal125 .'"></label><button class="btn" type="submit">Usar minutos</button></form></div>';
    }
    // POP-UP (mockup popup-usar-saldo-afiliados v1): saldo no topo, um
    // cartao por grupo (foto redonda, nome, estado do destaque, seletor
    // -/+), total e botao Impulsionar. 1 impulso = 1 HORA neste saldo.
    $rows245 = '';
    foreach ($myG125 as $mg245) {
        $ph245 = trim((string)($mg245['photo_url'] ?? ''));
        if ($ph245 === '') $ph245 = 'data:image/svg+xml;utf8,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96"><rect width="96" height="96" fill="#12a150"/><text x="48" y="62" font-size="38" text-anchor="middle" fill="#fff" font-family="sans-serif">' . mb_strtoupper(mb_substr((string)$mg245['name'], 0, 1)) . '</text></svg>');
        $hl245 = !empty($mg245['highlight_until']) ? strtotime((string)$mg245['highlight_until']) : 0;
        if ($hl245 && $hl245 > time()) { $rem245 = $hl245 - time(); $st245 = $rem245 >= 86400 ? 'Restam ' . (int)ceil($rem245 / 86400) . ' dias de destaque' : 'Restam ' . max(1, (int)ceil($rem245 / 3600)) . 'h de destaque'; }
        else $st245 = 'Sem destaque ativo';
        $rows245 .= '<div class="cg245-row"><img class="cg245-photo" src="' . e($ph245) . '" alt="" width="56" height="56" loading="lazy"><div class="cg245-info"><strong>' . e((string)$mg245['name']) . '</strong><span>' . e($st245) . '</span></div><div class="cg245-stepper"><button type="button" class="cg245-minus" data-gid="' . (int)$mg245['id'] . '" aria-label="Diminuir">&minus;</button><span class="cg245-qty" id="cg245Qty' . (int)$mg245['id'] . '">0</span><button type="button" class="cg245-plus" data-gid="' . (int)$mg245['id'] . '" aria-label="Aumentar">+</button></div><input type="hidden" name="qty_' . (int)$mg245['id'] . '" id="cg245In' . (int)$mg245['id'] . '" value="0"></div>';
    }
    if (!$myG125) $rows245 = '<p class="meta" style="text-align:center;margin:6px 0">Você ainda não tem grupo aprovado. Publique um grupo pra usar seu saldo nele.</p>';
    $modal245 = '<div class="cg245-overlay" id="cg245Modal" hidden><div class="cg245-modal" role="dialog" aria-modal="true" aria-labelledby="cg245Title"><button type="button" class="cg245-close" id="cg245Close" aria-label="Fechar">&times;</button>'
        . '<div class="cg245-head"><span class="cg245-bolt">' . icon_svg('zap') . '</span><div><h2 id="cg245Title">Usar meu saldo</h2><p>Escolha o grupo e quantos impulsos quer aplicar</p></div></div>'
        . '<div class="cg245-have">' . icon_svg('zap') . ' Você tem <strong>&nbsp;' . (int)$imp245 . ($imp245 === 1 ? ' impulso' : ' impulsos') . ' = ' . (int)$imp245 . ($imp245 === 1 ? ' hora' : ' horas') . ' de destaque</strong></div>'
        . '<form method="post" action="?p=usar-saldo245">' . $rows245
        . '<div class="cg245-total"><span>Total:</span><strong id="cg245Total">0 impulsos = 0 horas aplicadas</strong></div>'
        . '<button class="cg245-go" type="submit" id="cg245Go" disabled>' . icon_svg('zap') . ' Impulsionar</button>'
        . '<p class="cg245-foot">As horas somam ao destaque do grupo escolhido</p></form></div></div>'
        . '<script>(function(){var modal=document.getElementById("cg245Modal"),open=document.getElementById("cg245Open"),close=document.getElementById("cg245Close"),go=document.getElementById("cg245Go"),tot=document.getElementById("cg245Total");var bal=' . (int)$imp245 . ';function total(){var t=0;document.querySelectorAll("[id^=cg245In]").forEach(function(i){t+=parseInt(i.value,10)||0;});return t;}function upd(){var t=total();tot.textContent=t+(t===1?" impulso = 1 hora aplicada":" impulsos = "+t+" horas aplicadas");go.disabled=(t<=0||t>bal);}if(open)open.addEventListener("click",function(){modal.hidden=false;document.body.style.overflow="hidden";});function shut(){modal.hidden=true;document.body.style.overflow="";}if(close)close.addEventListener("click",shut);modal.addEventListener("click",function(ev){if(ev.target===modal)shut();});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"&&!modal.hidden)shut();});document.querySelectorAll(".cg245-plus,.cg245-minus").forEach(function(b){b.addEventListener("click",function(){var gid=b.getAttribute("data-gid"),inp=document.getElementById("cg245In"+gid),lab=document.getElementById("cg245Qty"+gid);var v=parseInt(inp.value,10)||0;if(b.classList.contains("cg245-plus")){if(total()<bal)v++;}else if(v>0)v--;inp.value=v;lab.textContent=v;upd();});});upd();})();</script>';
    $wa125 = 'https://wa.me/?text=' . urlencode('Divulgue seu grupo de WhatsApp grátis no AcheLinks Grupos WhatsApp e ganhe ' . $per245 . ($per245 === 1 ? ' impulso de 1 hora' : ' impulsos de 1 hora') . ' de destaque no primeiro grupo: ' . $link125);
    // Pedido nº 126: design copiado do mockup v3 SOMENTE nos blocos da
    // pagina (hero, saldo, Como funciona, Seu link, Seus resultados e o
    // aviso), comecando ABAIXO do cabecalho. O cabecalho e o rodape do
    // desenho NAO sao copiados: quem aparece e o cabecalho/rodape do
    // proprio site, uma unica vez, via layout() — nada duplicado aqui.
    $gift125 = '<svg viewBox="0 0 64 64" fill="none" aria-hidden="true" focusable="false"><path d="M32 20c-7 0-11-3.2-11-7.4C21 9.4 23.2 7 26.4 7 30 7 32 11 32 20zm0 0c7 0 11-3.2 11-7.4C43 9.4 40.8 7 37.6 7 34 7 32 11 32 20z" fill="#12a150"/><rect x="9" y="20" width="46" height="10" rx="3" fill="#0a7a42"/><rect x="12" y="30" width="40" height="27" rx="3" fill="#22b573"/><rect x="28" y="20" width="8" height="37" fill="#f7c948"/></svg>';
    $linkIc125 = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>';
    $copyIc125 = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
    $listIc125 = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 6h11"/><path d="M9 12h11"/><path d="M9 18h11"/><path d="M4 6h.01"/><path d="M4 12h.01"/><path d="M4 18h.01"/></svg>';
    $chartIc125 = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 20V10"/><path d="M10 20V4"/><path d="M16 20v-7"/><path d="M22 20H2"/></svg>';
    $style125 = '<style>.cg125{max-width:520px;margin:0 auto}.cg125-hero{display:grid;grid-template-columns:72px 1fr 72px;align-items:center;gap:8px;padding:8px 2px 18px}.cg125-gift{display:block}.cg125-gift svg{width:72px;height:72px;display:block}.cg125-mega{width:72px;height:72px;border-radius:50%;background:#eef9e8;color:#12a150;display:grid;place-items:center}.cg125-mega .ic{width:40px;height:40px}.cg125-hero-txt{text-align:center;min-width:0}.cg125-hero h1{font-size:1.92rem;line-height:1.14;margin:0 0 8px;color:#12211a;letter-spacing:-.01em}.cg125-hero h1 em{font-style:normal;color:#12a150}.cg125-hero p{color:#44564c;margin:0;line-height:1.5;font-size:1rem}.cg125-saldo{background:linear-gradient(135deg,#17b364,#0a7a42);color:#fff;border-radius:22px;padding:20px;margin:0 0 16px;box-shadow:0 10px 24px rgba(18,161,80,.30)}.cg125-saldo-top{display:flex;align-items:center;gap:16px}.cg125-clock{width:92px;height:92px;flex:none;border-radius:50%;background:rgba(255,255,255,.20);display:grid;place-items:center;color:#fff}.cg125-clock .ic{width:56px;height:56px;stroke-width:1.7}.cg125-saldo small{font-size:1.02rem;opacity:.95}.cg125-saldo strong{display:block;font-size:2.7rem;line-height:1.05;margin:3px 0 2px;letter-spacing:-.01em}.cg125-saldo p{margin:0;opacity:.92;line-height:1.4}.cg125-saldo .cg125-btn{margin-top:16px}.cg125-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;background:#fff;color:#0a7a42;font-weight:800;font-size:1.06rem;padding:15px;border:none;border-radius:13px;cursor:pointer;text-decoration:none;box-sizing:border-box}.cg125-btn span{font-size:1.3rem;line-height:1}.cg125-card{background:#fff;border:1px solid #e7ede9;border-radius:20px;padding:20px;margin:0 0 16px;box-shadow:0 3px 12px rgba(6,61,36,.05)}.cg125-card h2{font-size:1.28rem;margin:0 0 18px;border:none;padding:0;display:flex;align-items:center;gap:12px;color:#12211a}.cg125-h-ic{width:46px;height:46px;flex:none;color:#12a150;display:grid;place-items:center}.cg125-h-ic svg{width:30px;height:30px}.cg125-h-ic-box{width:44px;height:44px;flex:none;border-radius:12px;background:#e2f7e9;color:#12a150;display:grid;place-items:center}.cg125-h-ic-box svg{width:24px;height:24px}.cg125-h-ic-lg{width:66px;height:66px;flex:none;border-radius:50%;background:#e2f7e9;color:#12a150;display:grid;place-items:center}.cg125-h-ic-lg svg{width:34px;height:34px}.cg125-step{position:relative;display:flex;align-items:center;gap:14px;margin:0 0 18px;font-size:1.03rem;line-height:1.4}.cg125-step:last-child{margin-bottom:2px}.cg125-step:not(:last-child)::after{content:"";position:absolute;left:22px;top:48px;bottom:-16px;border-left:2px dashed #b9e4c6}.cg125-num{position:relative;z-index:1;flex:none;width:46px;height:46px;border-radius:50%;background:#12a150;color:#fff;font-weight:900;font-size:1.25rem;display:grid;place-items:center}.cg125-step strong{color:#12a150}.cg125-linkbox{display:flex;align-items:center;gap:8px;background:#f4faf6;border:1.5px solid #d7f2df;border-radius:12px;padding:10px 10px 10px 14px;overflow:hidden}.cg125-linkbox span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600;color:#24352b}.cg125-linkcopy{flex:none;width:38px;height:38px;border:none;border-radius:9px;background:#dcf5e4;color:#0a7a42;display:grid;place-items:center;cursor:pointer}.cg125-linkcopy svg{width:19px;height:19px}.cg125-actions{display:flex;gap:10px;margin-top:14px}.cg125-actions button,.cg125-actions a{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:8px;font-weight:800;font-size:1rem;padding:14px 8px;border-radius:12px;cursor:pointer;text-decoration:none}.cg125-actions svg{width:19px;height:19px;flex:none}.cg125-actions .ic{width:19px;height:19px}.cg125-copy{background:#fff;color:#0a7a42;border:2px solid #12a150}.cg125-share{background:#12a150;color:#fff!important;border:2px solid #12a150}.cg125-results{display:flex;text-align:center}.cg125-result{flex:1;padding:0 6px}.cg125-result+.cg125-result{border-left:1px solid #edf1ee}.cg125-result-ic{width:64px;height:64px;border-radius:50%;background:#e2f7e9;color:#12a150;display:grid;place-items:center;margin:0 auto 7px}.cg125-result-ic .ic{width:32px;height:32px}.cg125-result strong{display:block;font-size:1.95rem;color:#12211a;line-height:1.1}.cg125-result span{color:#5b6b62;font-size:.94rem;line-height:1.3;display:block;margin-top:2px}.cg125-note{display:flex;align-items:center;gap:14px;background:#eafaf0;border:1px solid #cdeed8;border-radius:18px;padding:16px 18px;line-height:1.55;color:#24352b;margin:0 0 16px}.cg125-note-ic{width:56px;height:56px;flex:none;border-radius:50%;background:#fff;display:grid;place-items:center;box-shadow:0 3px 10px rgba(6,61,36,.08)}.cg125-note-ic .ic{width:28px;height:28px;color:#ef3f56;fill:#ef3f56;stroke:#ef3f56}.cg125-note p{margin:0}.cg125-note strong{color:#0a7a42}.cg125-use{display:grid;gap:10px;margin-top:14px}.cg125-use label{font-weight:700;display:grid;gap:5px;color:#fff}.cg125-use select,.cg125-use input{padding:12px;border-radius:11px;border:none;font:inherit;width:100%;box-sizing:border-box}.cg125-use .cg125-btn{margin-top:2px}.cg125-result .cg125-result-ic{display:grid;place-items:center}@media(max-width:380px){.cg125-hero{grid-template-columns:56px 1fr 56px}.cg125-gift svg{width:56px;height:56px}.cg125-mega{width:56px;height:56px}.cg125-mega .ic{width:31px;height:31px}.cg125-hero h1{font-size:1.6rem}.cg125-clock{width:76px;height:76px}.cg125-clock .ic{width:46px;height:46px}.cg125-saldo strong{font-size:2.3rem}}.cg245-mins{display:grid;gap:10px}.cg245-mins label{font-weight:700;display:grid;gap:5px}.cg245-mins select,.cg245-mins input{padding:12px;border-radius:11px;border:1.5px solid #d7e5db;font:inherit;width:100%;box-sizing:border-box}.cg245-overlay{position:fixed;inset:0;background:rgba(10,25,16,.55);z-index:1200;display:flex;align-items:flex-end;justify-content:center;padding:0}.cg245-overlay[hidden]{display:none}.cg245-modal{position:relative;background:#fff;width:100%;max-width:520px;max-height:92vh;overflow-y:auto;border-radius:26px 26px 0 0;padding:26px 22px 22px;box-sizing:border-box}@media(min-width:560px){.cg245-overlay{align-items:center;padding:18px}.cg245-modal{border-radius:26px}}.cg245-close{position:absolute;top:14px;right:14px;width:40px;height:40px;border:none;border-radius:50%;background:#eef1ee;color:#5b6b62;font-size:1.5rem;line-height:1;cursor:pointer}.cg245-head{display:flex;gap:14px;align-items:flex-start;margin:0 34px 6px 0}.cg245-bolt{width:58px;height:58px;flex:none;border-radius:50%;background:#fdf3d3;color:#e8a90c;display:grid;place-items:center}.cg245-bolt .ic{width:30px;height:30px}.cg245-head h2{font-size:1.72rem;margin:2px 0 6px;color:#12211a;border:none;padding:0}.cg245-head p{margin:0;color:#5b6b62;line-height:1.45;font-size:1.02rem}.cg245-have{display:flex;align-items:center;background:#e9f9ee;border:1.5px solid #cdeed8;color:#14532d;border-radius:14px;padding:13px 14px;margin:14px 0 16px;font-size:1rem}.cg245-have .ic{width:20px;height:20px;color:#e8a90c;flex:none}.cg245-row{display:flex;align-items:center;gap:12px;background:#f6f8f6;border-radius:16px;padding:12px;margin:0 0 10px}.cg245-photo{width:56px;height:56px;border-radius:50%;object-fit:cover;flex:none}.cg245-info{flex:1;min-width:0}.cg245-info strong{display:block;color:#12211a;font-size:1.04rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.cg245-info span{color:#5b6b62;font-size:.92rem}.cg245-stepper{display:flex;align-items:center;gap:9px;flex:none}.cg245-stepper button{width:42px;height:42px;border-radius:50%;font-size:1.35rem;line-height:1;cursor:pointer;display:grid;place-items:center}.cg245-minus{background:#eef1ee;border:1.5px solid #dfe5e0;color:#8a978e}.cg245-plus{background:#17b364;border:none;color:#fff;box-shadow:0 4px 10px rgba(18,161,80,.35)}.cg245-qty{font-weight:800;font-size:1.15rem;min-width:18px;text-align:center;color:#12211a}.cg245-total{display:flex;align-items:center;justify-content:space-between;gap:10px;background:#e9f9ee;border:1.5px solid #cdeed8;border-radius:14px;padding:14px;margin:16px 0 14px;color:#12211a;font-size:1.05rem}.cg245-total strong{text-align:right}.cg245-go{display:flex;align-items:center;justify-content:center;gap:9px;width:100%;background:linear-gradient(180deg,#22c55e,#12a150);color:#fff;font-weight:800;font-size:1.22rem;padding:17px;border:none;border-radius:15px;cursor:pointer;box-shadow:0 8px 18px rgba(18,161,80,.35)}.cg245-go:disabled{opacity:.45;box-shadow:none;cursor:not-allowed}.cg245-go .ic{width:24px;height:24px}.cg245-foot{text-align:center;color:#5b6b62;margin:12px 0 0;font-size:.95rem}</style>';
    $body125 = $style125 . '<div class="cg125"><div class="cg125-hero"><span class="cg125-gift">' . $gift125 . '</span><div class="cg125-hero-txt"><h1>Compartilhe e<br><em>ganhe destaque</em></h1><p>Convide quem tem grupo e ganhe tempo de destaque grátis</p></div><span class="cg125-mega">' . icon_svg('megaphone') . '</span></div>'
        . (!empty($_SESSION['painel_flash']) ? '<p class="ok">' . e((string)$_SESSION['painel_flash']) . '</p>' : '') . (!empty($_SESSION['painel_err']) ? '<p class="err">' . e((string)$_SESSION['painel_err']) . '</p>' : '')
        . '<div class="cg125-saldo"><div class="cg125-saldo-top"><span class="cg125-clock">' . icon_svg('zap') . '</span><div><small>Seu saldo de impulsos</small><strong>' . (int)$imp245 . ($imp245 === 1 ? ' impulso' : ' impulsos') . '</strong><p>= ' . (int)$imp245 . ($imp245 === 1 ? ' hora' : ' horas') . ' de destaque · 1 impulso = 1 hora, pra usar quando quiser</p></div></div>' . $useForm125 . '</div>'
        . '<div class="cg125-card"><h2><span class="cg125-h-ic">' . $listIc125 . '</span>Como funciona</h2>'
        . '<div class="cg125-step"><span class="cg125-num">1</span><span>Você compartilha seu link</span></div>'
        . '<div class="cg125-step"><span class="cg125-num">2</span><span>A pessoa publica o primeiro grupo dela</span></div>'
        . '<div class="cg125-step"><span class="cg125-num">3</span><span>Você <strong>e seu convidado</strong> ganham <strong>' . (int)$per245 . ($per245 === 1 ? ' impulso de 1 hora' : ' impulsos de 1 hora') . ' de destaque</strong></span></div></div>'
        . '<div class="cg125-card"><h2><span class="cg125-h-ic-lg">' . $linkIc125 . '</span>Seu link de convite</h2><div class="cg125-linkbox"><span id="cg125Link">' . e($link125) . '</span><button type="button" class="cg125-linkcopy cg125-copy-btn" aria-label="Copiar link">' . $copyIc125 . '</button></div><div class="cg125-actions"><button type="button" class="cg125-copy cg125-copy-btn">' . $copyIc125 . 'Copiar link</button><a class="cg125-share" href="' . e($wa125) . '" target="_blank" rel="noopener">' . icon_svg('message') . 'Compartilhar</a></div><p class="meta" id="cg125Copied" style="display:none;margin-top:10px">Link copiado!</p></div>'
        . '<div class="cg125-card"><h2><span class="cg125-h-ic-box">' . $chartIc125 . '</span>Seus resultados</h2><div class="cg125-results"><div class="cg125-result"><span class="cg125-result-ic">' . icon_svg('users') . '</span><strong>' . (int)$stats125['published'] . '</strong><span>convites que<br>renderam</span></div><div class="cg125-result"><span class="cg125-result-ic">' . icon_svg('zap') . '</span><strong>' . (int)intdiv((int)$stats125['earned_total'], 60) . '</strong><span>impulsos de 1h<br>ganhos no total</span></div></div><p class="meta" style="text-align:center;margin-top:12px">' . (int)$stats125['invited'] . ' pessoa(s) entraram pelo seu link · ' . (int)intdiv(affiliate_month_earned((int)$u['id']), 60) . ' impulsos de 1h ganhos neste mês</p></div>'
        . '<div class="cg125-note"><span class="cg125-note-ic">' . icon_svg('heart') . '</span><p>Quem entra pelo seu link <strong>também ganha ' . (int)$per245 . ($per245 === 1 ? ' impulso de 1 hora' : ' impulsos de 1 hora') . '</strong> ao publicar o primeiro grupo, sem pagar nada. Limite de <strong>48 impulsos por mês</strong> em prêmios.</p></div>'
        . $minsForm245
        . '<p style="text-align:center"><a href="?p=painel">Voltar ao Meu Painel</a></p></div>' . $modal245
        . '<script>(function(){var btns=document.querySelectorAll(".cg125-copy-btn"),l=document.getElementById("cg125Link"),ok=document.getElementById("cg125Copied");if(!btns.length||!l)return;function done(){if(ok)ok.style.display="block";}function fallback(t){var ta=document.createElement("textarea");ta.value=t;document.body.appendChild(ta);ta.select();try{document.execCommand("copy");done();}catch(e){}ta.remove();}btns.forEach(function(b){b.addEventListener("click",function(){var t=l.textContent.trim();if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done).catch(function(){fallback(t);});}else fallback(t);});});})();</script>';
    unset($_SESSION['painel_flash'], $_SESSION['painel_err']);
    layout('Compartilhe e ganhe', $body125, ['robots'=>'noindex,follow']); exit;
}

if ($p === 'painel') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    process_free_expiry(50);
    process_expiry_offers(50);
    revalidate_due_links(2);
    $st = db()->prepare("SELECT * FROM groups_whats WHERE user_id=? ORDER BY created_at DESC");
    $st->execute([$u['id']]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    // Pedido nº 139: destino do botao CORRIGIR LINK da notificacao —
    // ?corrigir=<id> destaca a correcao daquele grupo (formulario aberto
    // e ancorado em #corrigir-<id>), mesmo se o selo ainda nao estiver
    // marcado como quebrado.
    $corrigirId139 = (int)($_GET['corrigir'] ?? 0);
    // Pedido nº 209: aba SALVOS do painel — todos os grupos que a
    // pessoa salvou na pagina do grupo (group_saves209), em cartoes
    // iguais aos das listas, com botao pra tirar dos salvos.
    $aba209 = (($_GET['aba'] ?? '') === 'salvos') ? 'salvos' : 'grupos';
    $savedRows209 = saved_groups_209((int)$u['id']);
    $tabs209 = '<style>.mp-tabs209{display:flex;gap:8px;margin:0 0 16px}.mp-tabs209 a{flex:1;text-align:center;padding:11px 10px;border:1.5px solid #dfe6e1;border-radius:12px;background:#fff;color:#24352b;font-weight:800;text-decoration:none}.mp-tabs209 a.on{background:#12a150;border-color:#12a150;color:#fff}.sv209-remove{margin:0 0 12px}.sv209-remove button{background:#fff;border:1px solid #dfe6e1;border-radius:10px;padding:8px 12px;font-weight:700;cursor:pointer;color:#7a2b3a}</style>'
        . '<nav class="mp-tabs209" aria-label="Abas do painel"><a href="?p=painel"' . ($aba209 === 'grupos' ? ' class="on"' : '') . '>Meus grupos</a><a href="?p=painel&amp;aba=salvos"' . ($aba209 === 'salvos' ? ' class="on"' : '') . '>Salvos (' . count($savedRows209) . ')</a></nav>';
    $savedHtml209 = '';
    if ($aba209 === 'salvos') {
        if (!$savedRows209) {
            $savedHtml209 = '<div class="mp-empty">' . icon_svg('bookmark', 'ic ic-empty') . '<h2>Você ainda não salvou nenhum grupo</h2><p>Na página de um grupo, toque em <strong>Salvar</strong>: ele aparece aqui, nesta aba Salvos, pra você achar depois.</p><p><a class="btn big" href="?p=home">Encontrar grupos</a></p></div>';
        } else {
            $savedHtml209 = '<p class="meta" style="margin:0 0 12px">Grupos que você salvou — toque no cartão pra abrir a página do grupo.</p><div class="grid">';
            foreach ($savedRows209 as $sg209) {
                $savedHtml209 .= '<div>' . group_card($sg209, 'salvos')
                    . '<form class="sv209-remove" method="post" action="?p=grupo-salvar"><input type="hidden" name="id" value="' . (int)$sg209['id'] . '"><input type="hidden" name="voltar" value="painel"><button type="submit">' . icon_svg('bookmark') . ' Tirar dos salvos</button></form></div>';
            }
            $savedHtml209 .= '</div>';
        }
    }
    // Pedido nº 117: painel APROVADO no mockup v1 (2026-12-23 18:30).
    // SEM o cabecalho com logo do desenho (o site ja tem o dele, no layout)
    // e SEM a barra de navegacao de baixo do desenho (idem). O painel
    // comeca no titulo "Meu Painel" + subtitulo + cartao de resumo e vai
    // ate o ultimo grupo. Notificacoes seguem so no sininho do cabecalho.
    $h = '<section class="mp-wrap"><div class="mp-head"><h1>Meu Painel</h1><p class="mp-sub">Gerencie seus grupos e acompanhe os resultados</p><p style="margin:0 0 14px"><a class="btn-ghost" href="?p=sair" style="display:inline-block;text-decoration:none">Sair da conta</a></p></div>'; // Pedido nº 185: Sair sai do cabecalho e fica aqui, dentro do Meu Painel
    if (!empty($_SESSION['painel_flash'])) { $h .= '<p class="ok">' . e($_SESSION['painel_flash']) . '</p>'; unset($_SESSION['painel_flash']); }
    if (!empty($_SESSION['painel_err'])) { $h .= '<p class="err">' . e($_SESSION['painel_err']) . '</p>'; unset($_SESSION['painel_err']); }
    // Pedido nº 117 (estado vazio): sem nenhum link cadastrado, o painel e
    // LIMPO — nada de cartao de resumo nem de cartoes de grupo: so o estado
    // vazio convidando a divulgar o primeiro grupo. Os cartoes (resumo e
    // grupos) so aparecem quando ele cadastra um link.
    if (!$rows) {
        $h .= $tabs209;
        if ($aba209 === 'salvos') { $h .= $savedHtml209; layout('Meu painel', $h . '</section>'); exit; }
        // Pedido nº 244: o banner amarelo do saldo GERAL saiu do painel —
        // saldo agora e POR GRUPO e aparece no cartao de cada grupo.
        $h .= '<div class="mp-empty">' . icon_svg('users', 'ic ic-empty') . '<h2>Você ainda não divulgou nenhum grupo</h2><p>Quando você cadastrar o link do seu grupo de WhatsApp, ele aparece aqui neste painel, com os cliques e o tempo restante.</p><p><a class="btn big" href="?p=cadastrar-grupo">Divulgar meu primeiro grupo</a></p></div>';
        layout('Meu painel', $h . '</section>'); exit;
    }
    if ($aba209 === 'salvos') {
        $h .= $tabs209 . $savedHtml209;
        layout('Meu painel', $h . '</section>'); exit;
    }
    $h .= $tabs209;
    $publishedCount = 0; $totalClicks = 0;
    foreach ($rows as $gr) { if (($gr['status'] ?? '') === 'approved') $publishedCount++; $totalClicks += (int)($gr['clicks'] ?? 0); }
    // Pedido nº 129 (mockup v2): resumo igual ao desenho — "N grupo(s)
    // publicado(s)" de um lado e "N cliques / no total" do outro.
    $h .= '<div class="mp-summary"><div class="mp-stat"><span class="mp-stat-ic">' . icon_svg('users') . '</span><div><strong>' . $publishedCount . ' ' . ($publishedCount === 1 ? 'grupo' : 'grupos') . '</strong><span>' . ($publishedCount === 1 ? 'publicado' : 'publicados') . '</span></div></div><div class="mp-divider"></div><div class="mp-stat"><span class="mp-stat-ic">' . icon_svg('zap') . '</span><div><strong>' . number_format($totalClicks, 0, ',', '.') . ' ' . ($totalClicks === 1 ? 'clique' : 'cliques') . '</strong><span>no total</span></div></div></div>';
    // Pedido nº 129: o cartao de saldo do nº 125 sai do painel (o desenho
    // aprovado so tem UM cartao de resumo); o saldo e os resultados do
    // Compartilhe e ganhe seguem na pagina ?p=compartilhar, aberta pelo
    // botao de contorno da fileira 1 de cada grupo no ar.
    // Pedido nº 244: o CARTAO AMARELO DO SALDO GERAL (nº 240) SAI do
    // painel. Saldo agora e POR GRUPO: cada cartao mostra o saldo do
    // seu grupo no selinho de impulsos e o botao principal adaptavel.
    // O saldo geral antigo segue no banco como reserva de uso (nº 222).
    $impBal240 = impulse_balance240((int)$u['id']);
    $down = array_filter($rows, fn($g) => ($g['link_status'] ?? '') === 'broken');
    if ($down) {
        $h .= '<div class="alert-link-down"><strong>' . icon_svg('alert') . ' Link quebrado:</strong> ' . count($down) . ' grupo(s) seu(s) está(ão) com o link de convite não funcionando e saiu(íram) das listas: '
            . implode(', ', array_map(fn($g) => e($g['name']), $down))
            . '. Gere um link novo no WhatsApp e toque em CORRIGIR LINK do grupo, sem custo: '
            . implode(' ', array_map(fn($g) => '<a class="bell-fix" href="?p=painel&amp;corrigir=' . (int)$g['id'] . '#corrigir-' . (int)$g['id'] . '">CORRIGIR LINK — ' . e($g['name']) . '</a>', $down))
            . '</div>';
    }
    $expiredRows = array_filter($rows, fn($g) => is_expired_group($g));
    if ($expiredRows) {
        $h .= '<div class="alert-expired"><strong>' . icon_svg('ban') . ' Grupo(s) expirado(s):</strong> ' . count($expiredRows) . ' grupo(s) seu(s) saiu(íram) do ar porque o prazo acabou: '
            . implode(', ', array_map(fn($g) => e($g['name']), $expiredRows))
            . '. Eles continuam aqui embaixo, marcados como <strong>Expirado</strong>, com os cliques que receberam. Pra voltar ao ar, use <strong>Fazer upgrade</strong> em cada grupo.</div>';
    }
    // Pedido nº 192: RANKING no Meu Painel — posicao REAL de cada grupo
    // do cliente no ranking de cliques, com a MESMA regra da pagina de
    // Ranking (nº 186/187): grupos no ar (fetch_groups: aprovado, link
    // ok, dentro do prazo), sem adulto (adulto fica so na area 18+) e
    // sem grupo de teste, ordenados por clicks DESC, views DESC,
    // created_at DESC. A pagina mostra o TOP 50; aqui a lista inteira
    // elegivel e consultada (sem contar impressao) so pra saber a
    // posicao de quem esta alem do 50 e quantos cliques faltam pra
    // entrar — tudo dos cliques reais gravados, nenhum numero inventado.
    $rankAll192 = fetch_groups('is_adult = 0', [], 'clicks DESC, views DESC, created_at DESC', 1000, false);
    $rankAll192 = array_values(array_filter($rankAll192, fn($rg192) => !is_test_group169($rg192)));
    $rankPos192 = [];
    foreach ($rankAll192 as $ri192 => $rg192) $rankPos192[(int)$rg192['id']] = $ri192 + 1;
    $rankTop192 = array_slice($rankAll192, 0, 50);
    $rankCutClicks192 = count($rankTop192) >= 50 ? (int)$rankTop192[49]['clicks'] : null;
    $rankLastClicks192 = $rankTop192 ? (int)$rankTop192[count($rankTop192) - 1]['clicks'] : null;
    // Pedido nº 217: estilos + comportamento do pop-up de Editar (uma
    // vez so na pagina, valem pra todos os cartoes). Pop-up centrado no
    // desktop e folha de baixo/largura cheia no celular, corpo rolavel
    // e rodape FIXO com 'Salvar alteracoes' sempre visivel embaixo.
    $h .= '<style>.mp-edit217{position:fixed;inset:0;z-index:300;display:flex;align-items:center;justify-content:center;padding:14px;box-sizing:border-box}.mp-edit217[hidden]{display:none}.mp-edit217-backdrop{position:absolute;inset:0;background:rgba(6,40,24,.55)}.mp-edit217-dialog{position:relative;background:#fff;border-radius:20px;width:100%;max-width:560px;max-height:92vh;max-height:92dvh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 18px 50px rgba(6,61,36,.30);box-sizing:border-box}.mp-edit217-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 18px 12px;border-bottom:1px solid #edf0ee;flex:none}.mp-edit217-head h3{margin:0;font-size:1.2rem;color:#12211a}.mp-edit217-x{flex:none;width:40px;height:40px;border:none;border-radius:50%;background:#eef2ef;color:#24352b;font-size:1.5rem;line-height:1;cursor:pointer}.mp-edit217-form{display:flex;flex-direction:column;min-height:0;flex:1}.mp-edit217-body{overflow-y:auto;padding:16px 18px 18px;display:grid;gap:14px;flex:1}.mp-edit217-field{display:grid;gap:6px;font-weight:700;font-size:.95rem;color:#24352b;width:100%;box-sizing:border-box}.mp-edit217-field input,.mp-edit217-field select,.mp-edit217-field textarea{padding:12px;border:1.5px solid #dfe6e1;border-radius:11px;font:inherit;font-weight:400;width:100%;box-sizing:border-box;background:#fff}.mp-edit217-field small{font-weight:400;color:#6b7a71}.mp-edit217-photo-row{display:flex;gap:14px;align-items:flex-start}.mp-edit217-photo{width:74px;height:74px;border-radius:50%;object-fit:cover;flex:none;background:#e9fbf0}.mp-edit217-photo-fallback{display:grid;place-items:center;color:#0a7a42;font-weight:900;font-size:1.5rem}.mp-edit217-photo-field{flex:1;min-width:0}.mp-edit217-foot{flex:none;position:sticky;bottom:0;background:#fff;border-top:1px solid #e6ebe8;padding:12px 18px calc(12px + env(safe-area-inset-bottom));display:flex;gap:10px;box-shadow:0 -4px 14px rgba(6,61,36,.06)}.mp-edit217-foot .mp-btn{box-sizing:border-box}.mp-edit217-cancel{flex:0 0 auto}.mp-edit217-save{flex:1}@media(max-width:560px){.mp-edit217{padding:0;align-items:flex-end}.mp-edit217-dialog{max-width:none;max-height:94vh;max-height:94dvh;border-radius:20px 20px 0 0}}</style>'
        . '<script>(function(){function open217(id){var m=document.getElementById(id);if(!m)return;m.hidden=false;document.body.style.overflow="hidden";var f=m.querySelector("input[name=name],input,select,textarea");if(f){try{f.focus({preventScroll:true});}catch(e){}}}function close217(m){if(!m)return;m.hidden=true;if(!document.querySelector(".mp-edit217:not([hidden])"))document.body.style.overflow="";}document.addEventListener("click",function(ev){var o=ev.target.closest?ev.target.closest(".mp-edit217-open"):null;if(o){open217(o.getAttribute("data-edit217-target"));return;}var c=ev.target.closest?ev.target.closest("[data-edit217-close]"):null;if(c){var mm=c.closest(".mp-edit217");if(mm)close217(mm);}});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"){document.querySelectorAll(".mp-edit217:not([hidden])").forEach(close217);}});})();</script>';
    // Pedido nº 218: estilos + comportamento do pop-up de ANALISES
    // (complemento do nº 217, uma vez so na pagina, valem pra todos os
    // cartoes). Mesmo padrao visual do pop-up de Editar: centrado no
    // desktop, folha de baixo/largura cheia no celular, corpo rolavel e
    // rodape fixo com o botao Fechar sempre visivel. Numeros sao os
    // REAIS daquele grupo, montados no servidor a cada abertura da
    // pagina do painel (impressoes, visualizacoes, cliques, curtidas,
    // salvamentos e posicao no ranking).
    $h .= '<style>.mp-ana218{position:fixed;inset:0;z-index:300;display:flex;align-items:center;justify-content:center;padding:14px;box-sizing:border-box}.mp-ana218[hidden]{display:none}.mp-ana218-backdrop{position:absolute;inset:0;background:rgba(6,40,24,.55)}.mp-ana218-dialog{position:relative;background:#fff;border-radius:20px;width:100%;max-width:560px;max-height:92vh;max-height:92dvh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 18px 50px rgba(6,61,36,.30);box-sizing:border-box}.mp-ana218-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px 18px 12px;border-bottom:1px solid #edf0ee;flex:none}.mp-ana218-head h3{margin:0;font-size:1.2rem;color:#12211a}.mp-ana218-x{flex:none;width:40px;height:40px;border:none;border-radius:50%;background:#eef2ef;color:#24352b;font-size:1.5rem;line-height:1;cursor:pointer}.mp-ana218-body{overflow-y:auto;padding:16px 18px 18px;display:grid;gap:14px;flex:1}.mp-ana218-id{display:flex;gap:12px;align-items:center}.mp-ana218-id .mp-photo,.mp-ana218-id .mp-photo-fallback{flex:none}.mp-ana218-id h4{margin:0;font-size:1.05rem;color:#12211a;overflow-wrap:anywhere}.mp-ana218-id p{margin:2px 0 0;color:#6b7a71;font-size:.9rem}.mp-ana218-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}.mp-ana218-stat{background:#f4faf6;border:1px solid #e2efe6;border-radius:14px;padding:12px 14px;box-sizing:border-box}.mp-ana218-stat span{display:block;color:#5b6b62;font-size:.82rem;font-weight:700}.mp-ana218-stat strong{display:block;color:#12211a;font-size:1.45rem;line-height:1.2;margin-top:2px}.mp-ana218-stat strong.small{font-size:1.05rem}.mp-ana218-meta{color:#44564c;font-size:.92rem;line-height:1.55}.mp-ana218-foot{flex:none;position:sticky;bottom:0;background:#fff;border-top:1px solid #e6ebe8;padding:12px 18px calc(12px + env(safe-area-inset-bottom));display:flex;gap:10px;box-shadow:0 -4px 14px rgba(6,61,36,.06)}.mp-ana218-close-btn{flex:1;box-sizing:border-box}@media(max-width:560px){.mp-ana218{padding:0;align-items:flex-end}.mp-ana218-dialog{max-width:none;max-height:94vh;max-height:94dvh;border-radius:20px 20px 0 0}}</style>'
        . '<script>(function(){function open218(id){var m=document.getElementById(id);if(!m)return;m.hidden=false;document.body.style.overflow="hidden";var b=m.querySelector(".mp-ana218-x");if(b){try{b.focus({preventScroll:true});}catch(e){}}}function close218(m){if(!m)return;m.hidden=true;if(!document.querySelector(".mp-ana218:not([hidden]),.mp-edit217:not([hidden])"))document.body.style.overflow="";}document.addEventListener("click",function(ev){var o=ev.target.closest?ev.target.closest(".mp-ana218-open"):null;if(o){open218(o.getAttribute("data-ana218-target"));return;}var c=ev.target.closest?ev.target.closest("[data-ana218-close]"):null;if(c){var mm=c.closest(".mp-ana218");if(mm)close218(mm);}});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"){document.querySelectorAll(".mp-ana218:not([hidden])").forEach(close218);}});})();</script>';
    // Pedido nº 244: estilos do CARTAO V3 do Meu Painel (uma vez so na
    // pagina): cartao relativo pro selo PREMIUM pequeno no canto
    // superior, nome inteiro sem apertar e selinhos compactos.
    $h .= '<style>.mp-card244{position:relative}.mp244-premium{position:absolute;top:12px;right:12px;display:inline-flex;align-items:center;gap:4px;background:linear-gradient(180deg,#ffd94d,#f5b800);color:#5c4300;font-size:.62rem;font-weight:900;letter-spacing:.06em;padding:4px 9px;border-radius:999px;box-shadow:0 3px 8px rgba(217,164,0,.30);z-index:2}.mp244-premium .ic{width:11px;height:11px}.mp-card244 .mp-card-head h3{font-size:1.14rem;line-height:1.3;overflow-wrap:anywhere;padding-right:6px}.mp244-status{margin-top:6px}.mp244-chips{display:flex;flex-wrap:wrap;gap:7px;margin-top:12px}.mp244-chip{display:inline-flex;align-items:center;gap:5px;font-size:.8rem;font-weight:800;padding:5px 10px;border-radius:999px;text-decoration:none;line-height:1.2}.mp244-chip .ic{width:14px;height:14px}.mp244-chip-rank{background:#fdf0c0;color:#7a5b00}.mp244-chip-off{background:#eef2ef;color:#5b6b62}.mp244-chip-imp{background:#e2f7e9;color:#0a7a42}.mp-card244 .mp-row form{display:flex;width:100%}.mp-card244 .mp-row form .mp-btn{flex:1;width:100%}.mp-card244:has(.mp244-premium) .mp-card-head h3{padding-right:88px}</style>';
    $hintShown129 = false;
    foreach ($rows as $g) {
        $isPremium = is_highlight($g);
        $isExpired = is_expired_group($g);
        $isOnAir = ($g['status'] === 'approved') && !$isExpired;
        if ($isPremium) { $badge = '<span class="mp-badge mp-badge-premium">' . icon_svg('star') . ' PREMIUM · Destaque</span>'; }
        elseif ($isExpired) { $badge = '<span class="mp-badge mp-badge-expired">' . icon_svg('clock') . ' Expirado</span>'; }
        elseif ($isOnAir) { $badge = '<span class="mp-badge mp-badge-free">● No ar · Grátis</span>'; }
        elseif ($g['status'] === 'blocked') { $badge = '<span class="mp-badge mp-badge-other">Bloqueado</span>'; }
        else { $badge = '<span class="mp-badge mp-badge-other">Em análise</span>'; }
        // Tempo restante + barrinha (desenho: linha com icone + barra fina).
        $timeText = ''; $barPct = 0; $timeIcon = 'clock';
        if ($isPremium) {
            $left = strtotime($g['highlight_until']) - time();
            $timeText = $left > 86400 ? 'Restam ' . (int)ceil($left / 86400) . ' dias' : 'Restam ' . max(1, (int)ceil($left / 3600)) . ' horas';
            $barPct = max(4, min(100, (int)round($left / (30 * 86400) * 100)));
            $timeIcon = 'check-circle';
        } elseif ($isExpired) {
            $expAt = group_expired_at($g);
            if ($expAt !== null && date('Y-m-d', $expAt) === date('Y-m-d', time() - 86400)) $timeText = 'Saiu do ar ontem';
            elseif ($expAt !== null && date('Y-m-d', $expAt) === date('Y-m-d')) $timeText = 'Saiu do ar hoje';
            elseif ($expAt !== null) $timeText = 'Saiu do ar em ' . date('d/m/Y', $expAt);
            else $timeText = 'Saiu do ar';
            $barPct = 0;
        } elseif ($isOnAir) {
            $timeText = 'No ar · sem prazo'; $barPct = 100; $timeIcon = 'check-circle';
        } elseif ($g['status'] === 'blocked') {
            $timeText = 'Não publicado' . (!empty($g['block_reason']) ? ' — ' . $g['block_reason'] : '');
        } else {
            $timeText = 'Aguardando análise';
        }
        // Pedido nº 130: SEM caixas de oferta/pagamento dentro do cartao.
        // Saem a oferta de prorrogacao expressa/planos com botoes de pagar
        // (nº 7/8/26) e o convite pra pagar do dia gratis: pagamento e so
        // no checkout, a partir do botao Destacar (pagina de planos).
        $expressBox = '';
        $expiredBox = $isExpired ? expired_panel_actions_html($g) : '';
        $progressiveBox = '';
        $photo = public_photo($g);
        $photoHtml = $photo !== '' ? '<img class="mp-photo" src="' . e($photo) . '" alt="">' : '<span class="mp-photo-fallback">' . e(mb_strtoupper(mb_substr(trim((string)$g['name']), 0, 1))) . '</span>';
        $primary = '';
        // Pedido nº 130: NADA de pagar dentro do painel — os botoes de
        // acao levam pra pagina de planos (?p=planos&grupo=), onde a
        // pessoa escolhe o plano e so la segue pro checkout/pagamento.
        // Pedido nº 244: BOTAO PRINCIPAL ADAPTAVEL (no lugar do Prolongar/
        // Destacar): grupo COM saldo -> 'Usar impulso' (form que aplica
        // 12h DO SALDO DESTE GRUPO neste grupo, somando ao destaque
        // ativo); grupo SEM saldo -> 'Impulsionar' (abre a compra na
        // pagina de planos ja amarrada a ESTE grupo: ?p=planos&grupo=).
        // O saldo geral antigo entra na conta do 'tem saldo' so como
        // reserva, pra beneficio pago antes do nº 244 nao se perder.
        $grpBalPrimary244 = impulse_group_balance244((int)$g['id']);
        $hasBal244 = ($grpBalPrimary244 + (int)$impBal240) > 0;
        if ($isExpired) $primary = '<a class="mp-btn mp-btn-primary" href="?p=planos&grupo=' . (int)$g['id'] . '">' . icon_svg('star') . ' Fazer upgrade</a>';
        elseif ($isOnAir && $hasBal244) $primary = '<form method="post" action="?p=usar-impulso240"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input type="hidden" name="qty" value="1"><button class="mp-btn mp-btn-primary" type="submit">' . icon_svg('zap') . ' Usar impulso</button></form>';
        elseif ($isOnAir) $primary = '<a class="mp-btn mp-btn-primary" href="?p=planos&grupo=' . (int)$g['id'] . '">' . icon_svg('zap') . ' Impulsionar</a>';
        // Pedido nº 125 + nº 129 (fileira 1): ao lado do Destacar, o botao
        // de CONTORNO Compartilhar e ganhar, na mesma altura.
        if ($isOnAir) $primary .= '<a class="mp-btn mp-btn-share" href="?p=compartilhar">' . icon_svg('gift') . ' Compartilhar e ganhar</a>';
        $catOpts = '';
        foreach (categories() as $ct) $catOpts .= '<option value="' . e($ct) . '"' . ($ct === $g['category'] ? ' selected' : '') . '>' . e($ct) . '</option>';
        // Pedido nº 217: Editar vira POP-UP (modal) arrumado — nada de
        // formulario inline baguncado. Todas as informacoes do grupo em
        // campos organizados, um embaixo do outro, largura cheia (nome,
        // categoria, descricao, regras, foto e link, como no cadastro),
        // com 'Salvar alteracoes' fixo EMBaixo do pop-up. Fechar (X,
        // Cancelar, fundo ou Esc) sem salvar nao muda nada: o formulario
        // so e enviado pelo botao Salvar alteracoes.
        $editPhoto217 = public_photo($g);
        $editPhotoHtml217 = $editPhoto217 !== '' ? '<img class="mp-edit217-photo" src="' . e($editPhoto217) . '" alt="">' : '<span class="mp-edit217-photo mp-edit217-photo-fallback">' . e(mb_strtoupper(mb_substr(trim((string)$g['name']), 0, 1))) . '</span>';
        $editHtml = '<button type="button" class="mp-btn mp-btn-ghost mp-btn-small mp-edit217-open" data-edit217-target="mp-edit217-' . (int)$g['id'] . '">' . icon_svg('pencil') . ' Editar</button>'
            . '<div class="mp-edit217" id="mp-edit217-' . (int)$g['id'] . '" hidden role="dialog" aria-modal="true" aria-label="Editar grupo">'
            . '<div class="mp-edit217-backdrop" data-edit217-close></div>'
            . '<div class="mp-edit217-dialog">'
            . '<div class="mp-edit217-head"><h3>Editar grupo</h3><button type="button" class="mp-edit217-x" data-edit217-close aria-label="Fechar">&times;</button></div>'
            . '<form class="mp-edit217-form" method="post" action="?p=editar-grupo" enctype="multipart/form-data"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '">'
            . '<div class="mp-edit217-body">'
            . '<div class="mp-edit217-photo-row">' . $editPhotoHtml217 . '<label class="mp-edit217-field mp-edit217-photo-field"><span>Foto do grupo</span><input type="file" name="photo" accept="image/jpeg,image/png,image/webp,image/gif"><small>Sem escolher uma nova, a foto atual continua.</small></label></div>'
            . '<label class="mp-edit217-field"><span>Nome do grupo</span><input name="name" required value="' . e($g['name']) . '"></label>'
            . '<label class="mp-edit217-field"><span>Categoria</span><select name="category">' . $catOpts . '</select></label>'
            . '<label class="mp-edit217-field"><span>Descrição</span><textarea name="description" rows="4">' . e((string)($g['description'] ?? '')) . '</textarea></label>'
            . '<label class="mp-edit217-field"><span>Regras</span><textarea name="rules" rows="3" placeholder="Regras separadas por ;">' . e((string)($g['rules'] ?? '')) . '</textarea></label>'
            . '<label class="mp-edit217-field"><span>Link de convite do WhatsApp</span><input name="invite_url" required value="' . e((string)($g['invite_url'] ?? '')) . '" placeholder="https://chat.whatsapp.com/..."></label>'
            . '</div>'
            . '<div class="mp-edit217-foot"><button type="button" class="mp-btn mp-btn-ghost mp-edit217-cancel" data-edit217-close>Cancelar</button><button class="mp-btn mp-btn-primary mp-edit217-save" type="submit">Salvar alterações</button></div>'
            . '</form></div></div>';
        // Pedido nº 130: removidos do painel o seletor de planos (com a
        // opcao de prorrogacao expressa) e o botao de pagar de cada
        // cartao. No cartao fica so a caixa informativa do grupo
        // expirado (sem formulario de pagamento).
        $plansHtml = '';
        if ($isExpired) {
            $plansHtml = '<div class="mp-plans" id="planos-' . (int)$g['id'] . '">' . $expiredBox . '</div>';
        }
        $downSince = (($g['link_status'] ?? '') === 'broken' && !empty($g['link_down_since'])) ? ' · caiu em ' . e(date('d/m/Y H:i', strtotime($g['link_down_since']))) : '';
        // Pedido nº 139: a correcao aparece quando o link esta quebrado
        // (como ja era) OU quando o dono chegou pelo botao CORRIGIR LINK
        // da notificacao (?corrigir=<id> deste grupo) — ai o formulario
        // vem destacado, com titulo, ancora #corrigir-<id> e foco no campo.
        $isFix139 = ($corrigirId139 > 0 && $corrigirId139 === (int)$g['id']);
        $showFix139 = ((($g['link_status'] ?? '') === 'broken' && $g['status'] === 'approved') || $isFix139);
        $brokenForm = $showFix139 ? '<div id="corrigir-' . (int)$g['id'] . '"' . ($isFix139 ? ' style="background:#fdeceb;border:1.5px solid #f2b8b5;border-radius:12px;padding:12px;margin-top:10px"' : '') . '>'
            . ($isFix139 ? '<p style="margin:0 0 8px"><strong>Corrigir link deste grupo</strong><br><span class="meta">Gere um link de convite novo no WhatsApp, cole aqui e salve: o site valida o link novo na hora e, estando válido, o grupo volta ao normal e o aviso de problema some.</span></p>' : '')
            . '<form method="post" action="?p=atualizar-link" class="update-link"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input name="invite_url" required' . ($isFix139 ? ' autofocus' : '') . ' placeholder="Novo link https://chat.whatsapp.com/..."><button class="btn-sm btn">' . ($isFix139 ? 'CORRIGIR LINK — Salvar e validar' : 'Atualizar link (sem custo)') . '</button></form></div>' : '';
        $anaHtml = ''; // Pedido nº 218: montado mais abaixo, depois do ranking (nº 192), como POP-UP — ver $anaHtml218.
        // Pedido nº 244 (design v3, substitui o bloco do nº 192): a caixa
        // GRANDE do ranking SAI do cartao. No lugar, SELINHOS COMPACTOS:
        // '#posicao no ranking' (posicao REAL, mesma regra do nº 192) e
        // 'impulso(s)' com o SALDO DESTE GRUPO (nº 244). A posicao completa
        // segue no pop-up de Analises (nº 218).
        $myClicks192 = (int)($g['clicks'] ?? 0);
        $rankPosThis192 = $rankPos192[(int)$g['id']] ?? null;
        $grpBal244 = impulse_group_balance244((int)$g['id']);
        $rankChip244 = $rankPosThis192 !== null
            ? '<a class="mp244-chip mp244-chip-rank" href="?p=ranking">' . icon_svg('trophy') . ' #' . $rankPosThis192 . ' no ranking</a>'
            : '<span class="mp244-chip mp244-chip-off">' . icon_svg('trophy') . ' Fora do ranking</span>';
        $impChip244 = '<span class="mp244-chip mp244-chip-imp">' . icon_svg('zap') . ' ' . $grpBal244 . ($grpBal244 === 1 ? ' impulso' : ' impulsos') . '</span>';
        $chips244 = '<div class="mp244-chips">' . $rankChip244 . $impChip244 . '</div>';
        // Pedido nº 218: ANALISES em POP-UP (igual ao Editar do nº 217) —
        // o botao Analises abre a janelinha com as analises DESTE grupo,
        // sem sair do Meu Painel e sem expandir na pagina. Numeros reais:
        // impressoes/views/cliques gravados do grupo, curtidas e
        // salvamentos contados das tabelas do nº 209 e a posicao real no
        // ranking calculada no nº 192 (mesma regra da pagina de Ranking).
        $likes218 = group_like_count_209((int)$g['id']);
        $saves218 = group_save_count_209((int)$g['id']);
        $rankVal218 = $rankPosThis192 !== null ? $rankPosThis192 . 'º' : 'Fora do ranking';
        $rankSub218 = $rankPosThis192 !== null ? 'posição no ranking de cliques' : 'este grupo ainda não aparece no ranking geral';
        $anaHtml = '<button type="button" class="mp-btn mp-btn-ghost mp-btn-small mp-ana218-open" data-ana218-target="mp-ana218-' . (int)$g['id'] . '">' . icon_svg('chart') . ' Análises</button>'
            . '<div class="mp-ana218" id="mp-ana218-' . (int)$g['id'] . '" hidden role="dialog" aria-modal="true" aria-label="Análises do grupo">'
            . '<div class="mp-ana218-backdrop" data-ana218-close></div>'
            . '<div class="mp-ana218-dialog">'
            . '<div class="mp-ana218-head"><h3>Análises do grupo</h3><button type="button" class="mp-ana218-x" data-ana218-close aria-label="Fechar">&times;</button></div>'
            . '<div class="mp-ana218-body">'
            . '<div class="mp-ana218-id">' . $photoHtml . '<div><h4>' . e($g['name']) . '</h4><p>' . e($g['category']) . '</p></div></div>'
            . '<div class="mp-ana218-grid">'
            . '<div class="mp-ana218-stat"><span>Impressões</span><strong>' . number_format((int)($g['impressions'] ?? 0), 0, ',', '.') . '</strong></div>'
            . '<div class="mp-ana218-stat"><span>Visualizações</span><strong>' . number_format((int)($g['views'] ?? 0), 0, ',', '.') . '</strong></div>'
            . '<div class="mp-ana218-stat"><span>Cliques no Entrar</span><strong>' . number_format((int)($g['clicks'] ?? 0), 0, ',', '.') . '</strong></div>'
            . '<div class="mp-ana218-stat"><span>Curtidas</span><strong>' . number_format($likes218, 0, ',', '.') . '</strong></div>'
            . '<div class="mp-ana218-stat"><span>Salvamentos</span><strong>' . number_format($saves218, 0, ',', '.') . '</strong></div>'
            . '<div class="mp-ana218-stat"><span>Posição no ranking</span><strong class="small">' . e($rankVal218) . '</strong></div>'
            . '</div>'
            . '<div class="mp-ana218-meta">' . e($rankSub218) . '<br>Status do link: ' . link_badge($g, true) . $downSince . '<br>' . panel_stats_html($g) . '</div>'
            . '</div>'
            . '<div class="mp-ana218-foot"><button type="button" class="mp-btn mp-btn-primary mp-ana218-close-btn" data-ana218-close>Fechar</button></div>'
            . '</div></div>';
        // Pedido nº 129: fileira 1 = acao principal + Compartilhar (quando
        // houver); fileira 2 = Analises, Editar e Excluir lado a lado.
        $row1Html = $primary !== '' ? '<div class="mp-row mp-row1' . ($isOnAir ? '' : ' mp-row1-single') . '">' . $primary . '</div>' : '';
        $row2Html = '<div class="mp-row mp-row2">' . $anaHtml . $editHtml
            . '<form method="post" action="?p=excluir-grupo" onsubmit="return confirm(\'Excluir este grupo de vez do seu painel? Essa ação não tem volta.\')"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><button class="mp-btn mp-btn-del mp-btn-small" type="submit">' . icon_svg('trash') . ' Excluir</button></form></div>';
        // Pedido nº 244 (design v3): selo PREMIUM PEQUENO no canto
        // superior do cartao (absoluto) e nome INTEIRO, sem apertar:
        // o nome ocupa a largura toda da area de texto, sem dividir
        // espaco com o selo. Os demais selos de situacao seguem na
        // linha discreta, embaixo do nome.
        $badgeCorner244 = $isPremium ? '<span class="mp244-premium">' . icon_svg('star') . ' PREMIUM</span>' : '';
        $badgeInline244 = $isPremium ? '' : $badge;
        $h .= '<article class="mp-card mp-card244' . ($isExpired ? ' mp-card-expired' : '') . '" id="grupo-' . (int)$g['id'] . '">' . $badgeCorner244 . '<div class="mp-card-top">' . $photoHtml
            . '<div class="mp-card-main"><div class="mp-card-head"><h3>' . e($g['name']) . '</h3></div>'
            . ($badgeInline244 !== '' ? '<div class="mp244-status">' . $badgeInline244 . '</div>' : '')
            . '<div class="mp-line mp-line-stats">' . icon_svg('eye') . ' ' . number_format((int)($g['views'] ?? 0), 0, ',', '.') . ' visualizações &nbsp;·&nbsp; ' . number_format((int)$g['clicks'], 0, ',', '.') . ' cliques</div>'
            . '</div></div>'
            . $chips244
            . '<div class="mp-line mp-time-line">' . icon_svg($timeIcon) . ' ' . e($timeText) . '</div><div class="mp-bar"><i style="width:' . $barPct . '%"></i></div>'
            . '<div class="mp-meta mp-cat-line">' . e($g['category']) . '</div>'
            . '<div class="mp-actions">' . $row1Html . $row2Html . '</div>'
            . $brokenForm . $plansHtml
            . '</article>';
        // Pedido nº 130: a antiga linha curta do nº 129, que entrava no
        // MEIO da lista (depois do primeiro grupo no ar), saiu. A caixa
        // de beneficios entra UMA VEZ SO, depois do ultimo grupo (abaixo).
    }
    // Pedido nº 130: caixa verde 'Por que destacar no AcheLinks Grupos WhatsApp?' UMA VEZ
    // SO e SEMPRE por ultimo, embaixo de todos os links/grupos: como ela e
    // acrescentada depois do laco dos cartoes, grupo novo cadastrado entra
    // na lista e a caixa desce junto, ficando depois do ultimo link —
    // nunca no meio nem repetida por cartao. So beneficios, sem convite
    // pra pagar embaixo.
    // Pedido nº 134 (reforco do nº 130, print de 2026-12-23 21:30): a
    // caixa verde NAO diz mais 'Escolha um plano logo abaixo — Pix aqui
    // no site'. No lugar, o complemento abaixo: pra ganhar mais tempo de
    // divulgacao, a pessoa clica no botao DESTACAR MEU GRUPO do cartao,
    // que leva pra pagina de planos/checkout (?p=planos&grupo=), onde ela
    // escolhe o plano e paga LA — nada de seletor de plano nem de botao
    // 'Pagar com Pix' dentro do cartao do painel.
    $h .= '<div class="mp-benefits-final" style="background:linear-gradient(120deg,#e6f9ec,#eafaf0);border:1px solid #bfe8cd;border-radius:16px;padding:16px 18px;margin:4px 0 16px;line-height:1.55;color:#24352b"><p style="margin:0">' . plan_benefits_list_html() . '<br><br>Pra ganhar mais tempo de divulgação, clique no botão <strong>IMPULSIONAR</strong> do seu grupo: ele leva pra página de planos daquele grupo, onde você escolhe o pacote e paga lá, no checkout do site. Se o grupo já tiver saldo, o botão vira <strong>USAR IMPULSO</strong> e aplica 12h do saldo dele na hora.</p></div>';
    layout('Meu painel', $h . '</section>'); exit;
}

// ---------- Pedido nº 124: PAGINA DE PLANOS aprovada (mockup v4) ----------
// Pagina ?p=planos IGUAL ao mockup aprovado em 2026-12-23 19:21: titulo
// 'Destaque seu grupo', beneficios em fileira unica (Topo da home, Selo
// Premium, Mais cliques e, desde o nº 171, Topo da categoria), cartoes de plano IDENTICOS e alinhados (bolinha
// na mesma coluna, preco a direita) com planos/precos vindos do ADMIN
// (plans_config), expressa +24h DESTACADA em dourado com selo RAPIDO e
// botao proprio, secao 'Quem ja divulgou aqui' com o carrossel de
// avaliacoes do nº 94 e a lista de grupos REAIS recem-publicados (nº 94,
// atualiza sozinha), e o botao 'Continuar pro pagamento' que entra no
// checkout Pix do proprio site (nº 109/111, POST ?p=destacar).
if ($p === 'planos' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $u = current_user();
    $myGroups = [];
    if ($u) {
        $st = db()->prepare("SELECT id, name FROM groups_whats WHERE user_id=? AND status='approved' ORDER BY created_at DESC");
        $st->execute([(int)$u['id']]);
        $myGroups = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $selGroup = null;
    foreach ($myGroups as $mg) { if ((int)$mg['id'] === (int)($_GET['grupo'] ?? 0)) { $selGroup = $mg; break; } }
    if (!$selGroup && $myGroups) $selGroup = $myGroups[0];
    // Pedido nº 239: 'Escolha o plano' = 3 PACOTES DE IMPULSOS (10/30/60),
    // precos calculados pelo MOTOR UNICO do admin (valor-mestre das 12h).
    // 1 impulso = 12h de Premium. O pacote de 30 e o MAIS ESCOLHIDO.
    $planList = impulse_active_packages();
    $favIdx = -1;
    foreach ($planList as $i => $pl) { if ((int)$pl['qty'] === 30) { $favIdx = $i; break; } }
    if ($favIdx < 0 && count($planList) >= 2) $favIdx = 1;
    $cards = '';
    foreach ($planList as $i => $pl) {
        $isFav = $i === $favIdx;
        $label239 = $pl['qty'] . ' impulsos · R$ ' . number_format($pl['price'], 2, ',', '.');
        $cards .= '<label class="pl124-plan' . ($isFav ? ' sel' : '') . '" data-label="' . e($label239) . '" data-price="R$ ' . number_format($pl['price'], 2, ',', '.') . '">'
            . ($isFav ? '<span class="pl124-badge">' . icon_svg('star') . ' MAIS ESCOLHIDO</span>' : '')
            . '<input type="radio" name="pack" value="' . e((string)$pl['key']) . '"' . ($isFav ? ' checked' : '') . '>'
            . '<span class="pl124-radio" aria-hidden="true"></span>'
            . '<span class="pl124-plan-txt"><strong>' . (int)$pl['qty'] . ' impulsos</strong><span class="pl124-plan-sub"> &middot; ' . e(impulse_hours_label((int)$pl['hours'])) . ' de Premium</span>'
            . '<span class="pl239-line"><span class="pl239-save">Economize ' . number_format((float)$pl['discount'], 0, ',', '.') . '%</span><span class="pl239-per">R$ ' . number_format($pl['per'], 2, ',', '.') . ' por impulso &middot; 1 impulso = 12h</span></span></span>'
            . '<span class="pl124-price">R$ ' . number_format($pl['price'], 2, ',', '.') . '<span class="pl239-de">De R$ ' . number_format($pl['full'], 2, ',', '.') . '</span></span></label>';
    }
    if ($cards === '') $cards = '<p class="meta">Nenhum pacote ativo no momento.</p>';
    $groupField = '';
    if ($selGroup) {
        if (count($myGroups) > 1) {
            $opts = '';
            foreach ($myGroups as $mg) $opts .= '<option value="' . (int)$mg['id'] . '"' . ((int)$mg['id'] === (int)$selGroup['id'] ? ' selected' : '') . '>' . e((string)$mg['name']) . '</option>';
            $groupField = '<label class="pl124-group-pick"><span>Grupo</span><select name="group_id" id="pl124GroupSel">' . $opts . '</select></label>';
        } else {
            $groupField = '<input type="hidden" name="group_id" value="' . (int)$selGroup['id'] . '"><p class="pl124-group-one">Grupo: <strong>' . e((string)$selGroup['name']) . '</strong></p>';
        }
    }
    // Pedido nº 239: o cartao amarelo do Impulso 24h vira o bloco MONTE
    // SEU PACOTE. O "a partir de R$ X" puxa o valor-mestre das 12h do
    // motor unico, automatico. O botao abre o montador (quantidade em
    // impulsos de 12h, total ao vivo pelo valor-mestre) que envia pro
    // mesmo checkout Pix do site.
    $master239 = impulse_master_price();
    $monteInner = '<div class="pl124-express-top"><span class="pl124-express-ic">' . icon_svg('zap') . '</span>'
        . '<span class="pl124-express-txt"><span class="pl124-express-name">Monte seu pacote a partir de R$ ' . number_format($master239, 2, ',', '.') . '</span>'
        . '<strong class="pl124-express-dur">1 impulso = 12h de Premium</strong></span>'
        . '<span class="pl124-price">R$ ' . number_format($master239, 2, ',', '.') . '</span></div>';
    if ($selGroup) {
        // Pedido nº 240: POP-UP do Monte seu pacote (mockup
        // popup-monte-seu-pacote v1). Barrinha de 12 em 12h (12h ate
        // 720h), HORAS e DIAS lado a lado, resumo ao vivo (preco por
        // 12h = valor-mestre, quantidade de impulsos e TOTAL), frase
        // de economia com o melhor pacote pronto e o botao
        // 'Pagar R$ X com Pix' pro checkout Pix proprio do site.
        // Pedido nº 243: a linha da economia e a do MOCKUP — pacote de
        // 30 impulsos (o mais escolhido); se ele nao estiver ativo,
        // cai pro melhor pacote pronto.
        $best240 = null;
        foreach (impulse_active_packages() as $pl240q) { if ((int)$pl240q['qty'] === 30) { $best240 = $pl240q; break; } }
        if (!$best240) $best240 = impulse_best_package240();
        $bestQty240 = $best240 ? (int)$best240['qty'] : 0;
        $bestPer240 = $best240 ? (float)$best240['per'] : 0.0;
        // Pedido nº 243: frase da economia EXATA do mockup v1.
        $savePhrase240 = $best240
            ? 'No pacote de ' . $bestQty240 . ' impulsos cada 12h sai por R$ ' . number_format($bestPer240, 2, ',', '.')
            : 'Nos pacotes prontos acima, cada impulso sai mais barato.';
        $expressHtml = '<div class="pl124-express">' . $monteInner
            . '<button class="pl124-express-btn" type="button" id="pl240MonteBtn" aria-haspopup="dialog" aria-controls="pl240MonteModal">Montar pacote agora <span class="pl124-chev">&rsaquo;</span></button></div>'
            . '<div class="pl240-modal" id="pl240MonteModal" hidden role="dialog" aria-modal="true" aria-label="Monte seu pacote">'
            . '<div class="pl240-backdrop" data-pl240-close></div>'
            . '<div class="pl240-dialog">'
            . '<form method="post" action="?p=destacar" id="pl240MonteForm">'
            . '<input type="hidden" name="group_id" value="' . (int)$selGroup['id'] . '">'
            . '<input type="hidden" name="custom_hours240" id="pl240HoursField" value="72">'
            . '<div class="pl240-body">'
            . '<div class="pl240-head"><span class="pl240-ic">' . icon_svg('zap') . '</span><h3>Monte seu pacote</h3><button type="button" class="pl240-x" data-pl240-close aria-label="Fechar">&times;</button></div>'
            . '<p class="pl240-sub">Arraste e escolha quanto tempo de destaque você quer</p>'
            . '<div class="pl240-big"><strong id="pl240Hours">72 horas</strong><span class="pl240-pill" id="pl240Days">3 dias</span></div>'
            . '<input type="range" id="pl240Range" min="12" max="720" step="12" value="72" aria-label="Tempo de destaque">'
            . '<div class="pl240-scale"><span>12h</span><span>720h</span></div>'
            . '<div class="pl240-resumo"><div class="pl240-row"><span>Preço por 12h</span><strong class="pl240-v">R$ ' . number_format($master239, 2, ',', '.') . '</strong></div>'
            . '<div class="pl240-row"><span>Quantidade</span><strong class="pl240-v" id="pl240Qty">6 impulsos de 12h</strong></div>'
            . '<div class="pl240-row pl240-row-total"><span>Total</span><strong class="pl240-total" id="pl240Total">R$ ' . number_format($master239 * 6, 2, ',', '.') . '</strong></div></div>'
            . '<p class="pl240-save"><span class="pl240-tag" aria-hidden="true">' . icon_svg('tag') . '</span><span id="pl240Save">' . e($savePhrase240) . '</span></p>'
            . '<button class="pl240-pay" type="submit" id="pl240PayBtn">Pagar R$ ' . number_format($master239 * 6, 2, ',', '.') . ' com <span class="pl240-pix" aria-hidden="true">&#9670;</span> Pix</button>'
            . '<p class="pl240-note">Pix gerado aqui no site, ativação automática</p>'
            . '</div>'
            . '</form></div></div>'
            . '<script>(function(){var btn=document.getElementById("pl240MonteBtn"),modal=document.getElementById("pl240MonteModal"),r=document.getElementById("pl240Range"),hf=document.getElementById("pl240HoursField"),elH=document.getElementById("pl240Hours"),elD=document.getElementById("pl240Days"),elQ=document.getElementById("pl240Qty"),elT=document.getElementById("pl240Total"),elS=document.getElementById("pl240Save"),pay=document.getElementById("pl240PayBtn");var master=' . json_encode($master239) . ';var bestQty=' . json_encode($bestQty240) . ';var bestPer=' . json_encode($bestPer240) . ';function fmt(v){return v.toFixed(2).replace(".",",");}function diasTxt(h){if(h%24===0){var d=h/24;return d+(d===1?" dia":" dias");}return (h/24).toFixed(1).replace(".",",")+" dias";}function upd(){var h=parseInt(r.value,10)||12;var q=h/12;var total=master*q;hf.value=h;elH.textContent=h+" horas";elD.textContent=diasTxt(h);elQ.textContent=q+(q===1?" impulso de 12h":" impulsos de 12h");elT.textContent="R$ "+fmt(total);pay.innerHTML="Pagar R$ "+fmt(total)+" com <span class=\"pl240-pix\" aria-hidden=\"true\">&#9670;</span> Pix";var pct=((h-12)/(720-12))*100;r.style.setProperty("--pl240fill",pct+"%");if(bestQty>0&&bestPer<master){elS.innerHTML="No pacote de "+bestQty+" impulsos cada 12h sai por <strong>R$ "+fmt(bestPer)+"</strong>";}}function open240(){modal.hidden=false;document.body.style.overflow="hidden";upd();}function close240(){modal.hidden=true;document.body.style.overflow="";}if(btn)btn.addEventListener("click",open240);modal.querySelectorAll("[data-pl240-close]").forEach(function(x){x.addEventListener("click",close240);});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"&&!modal.hidden)close240();});if(r){r.addEventListener("input",upd);upd();}})();</script>';
    } else {
        $expressHtml = '<div class="pl124-express">' . $monteInner
            . '<a class="pl124-express-btn" href="' . ($u ? '?p=cadastrar-grupo' : '?p=entrar-conta') . '">Montar pacote agora <span class="pl124-chev">&rsaquo;</span></a></div>';
    }
    $benefits = '<div class="pl124-benefits">'
        . '<div class="pl124-benefit"><span class="pl124-benefit-ic ic-green">' . icon_svg('trophy') . '</span><span>Topo da<br>home</span></div>'
        . '<div class="pl124-benefit"><span class="pl124-benefit-ic ic-gold">' . icon_svg('star') . '</span><span>Selo<br>Premium</span></div>'
        . '<div class="pl124-benefit"><span class="pl124-benefit-ic ic-green"><svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 9 5 12 1.8-5.2L21 14Z"/><path d="M7.2 2.2 8 5.1"/><path d="M5.1 8 2.2 7.2"/><path d="M14 4.1 12 6"/></svg></span><span>Mais<br>cliques</span></div>'
        . '<div class="pl124-benefit"><span class="pl124-benefit-ic ic-gold">' . icon_svg('trophy') . '</span><span>Topo da<br>categoria</span></div>'
        . '<div class="pl124-benefit"><span class="pl124-benefit-ic ic-green">' . icon_svg('users') . '</span><span>Divulgado<br>no Facebook</span></div>'
        . '</div>';
    $social = '<h2 class="pl124-h2">Quem já divulgou aqui</h2>' . plans_reviews_html_124() . plans_recent_html_124();
    $style124 = '<style>'
        . '.pl124{max-width:520px;margin:0 auto;padding:6px 2px 0}'
        . '.pl124 h1{font-size:2.05rem;line-height:1.12;letter-spacing:-.02em;text-align:center;margin:14px 0 8px;color:#12211a}.pl124 h1 em{font-style:normal;color:#1db954}'
        . '.pl124-sub{text-align:center;color:#5b6b62;font-size:1.06rem;line-height:1.45;margin:0 0 20px}'
        . '.pl124-benefits{display:flex;background:#fff;border:1px solid #e7ede9;border-radius:18px;box-shadow:0 3px 12px rgba(6,61,36,.05);padding:16px 6px;margin:0 0 22px}'
        . '.pl124-benefit{flex:1;display:flex;flex-direction:column;align-items:center;gap:8px;text-align:center;font-weight:700;font-size:.95rem;line-height:1.25;color:#24352b}'
        . '.pl124-benefit + .pl124-benefit{border-left:1px solid #edf1ee}'
        . '.pl124-benefit-ic{width:52px;height:52px;border-radius:50%;display:grid;place-items:center}.pl124-benefit-ic .ic{width:26px;height:26px}'
        . '.pl124-benefit-ic.ic-green{background:#e2f7e9;color:#12a150}.pl124-benefit-ic.ic-gold{background:#fdf0c0;color:#d9a400}'
        . '.pl124-h2{font-size:1.12rem;font-weight:800;color:#1c2b21;margin:22px 0 12px;border:none;padding:0;display:block}'
        . '.pl124-plan{position:relative;display:flex;align-items:center;gap:13px;background:#fff;border:1.5px solid #e3eae5;border-radius:16px;padding:17px 16px;margin:0 0 12px;cursor:pointer;box-shadow:0 2px 8px rgba(6,61,36,.04)}'
        . '.pl124-plan input{position:absolute;opacity:0;pointer-events:none}'
        . '.pl124-radio{flex:none;width:24px;height:24px;border-radius:50%;border:2px solid #c3cec6;background:#fff;display:grid;place-items:center;color:#fff}'
        . '.pl124-plan.sel{border-color:#22b45e;background:#effaf2;box-shadow:0 4px 14px rgba(18,161,80,.13)}'
        . '.pl124-plan.sel .pl124-radio{background:#1db954;border-color:#1db954}'
        . '.pl124-plan.sel .pl124-radio::after{content:"";width:11px;height:6px;border-left:3px solid #fff;border-bottom:3px solid #fff;transform:rotate(-45deg) translate(1px,-1px)}'
        . '.pl124-plan-txt{flex:1;min-width:0;font-size:1.06rem;color:#12211a}.pl124-plan-sub{color:#7a8a80;font-weight:500}'
        . '.pl124-price{flex:none;font-size:1.28rem;font-weight:800;color:#12211a;letter-spacing:-.01em}'
        . '.pl124-badge{position:absolute;top:-11px;right:16px;display:inline-flex;align-items:center;gap:4px;background:linear-gradient(180deg,#ffd94d,#f5b800);color:#5c4300;font-size:.68rem;font-weight:900;letter-spacing:.05em;padding:4px 10px;border-radius:999px;box-shadow:0 3px 8px rgba(217,164,0,.35)}.pl124-badge .ic{width:11px;height:11px}'
        . '.pl124-express{background:linear-gradient(135deg,#fff6da,#fdeec0);border:1.5px solid #f0d48a;border-radius:16px;padding:16px;margin:0 0 6px;box-shadow:0 4px 14px rgba(217,164,0,.16)}'
        . '.pl124-express-top{display:flex;align-items:center;gap:12px}'
        . '.pl124-express-ic{flex:none;width:48px;height:48px;border-radius:50%;background:#fff;display:grid;place-items:center;color:#d9a400;box-shadow:0 2px 8px rgba(217,164,0,.25)}.pl124-express-ic .ic{width:25px;height:25px}'
        . '.pl124-express-txt{flex:1;min-width:0;display:flex;flex-direction:column;gap:1px}'
        . '.pl124-express-name{font-weight:700;font-size:1rem;color:#3d2f00;display:flex;align-items:center;gap:8px;flex-wrap:wrap}'
        . '.pl124-rapido{display:inline-flex;align-items:center;gap:3px;background:#f5b800;color:#fff;font-size:.66rem;font-weight:900;letter-spacing:.05em;padding:3px 8px;border-radius:999px}.pl124-rapido .ic{width:10px;height:10px}'
        . '.pl124-express-dur{font-size:1.22rem;color:#12211a;line-height:1.15}'
        . '.pl124-express-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;margin-top:14px;background:#1db954;color:#fff;font-weight:800;font-size:1.02rem;padding:14px 16px;border:none;border-radius:12px;cursor:pointer;text-decoration:none;box-shadow:0 5px 14px rgba(18,161,80,.30)}'
        . '.pl124-chev{margin-left:auto;font-size:1.3rem;line-height:1;background:rgba(255,255,255,.22);width:26px;height:26px;border-radius:50%;display:grid;place-items:center}'
        . '.pl124-reviews{background:#fff;border:1px solid #e7ede9;border-radius:16px;padding:18px 14px 12px;box-shadow:0 2px 8px rgba(6,61,36,.04);overflow:hidden}'
        . '.pl124-track{display:flex;transition:transform .55s ease}.pl124-slide{flex:0 0 100%;min-width:0;text-align:center;padding:0 6px}'
        . '.pl124-stars{color:#f5b800;font-size:1.2rem;letter-spacing:3px;line-height:1}'
        . '.pl124-quote{font-size:1.14rem;font-weight:600;line-height:1.45;color:#24352b;margin:10px 0 12px}'
        . '.pl124-author{display:flex;align-items:center;justify-content:center;gap:9px;margin:0}'
        . '.pl124-ava{width:38px;height:38px;border-radius:50%;background:#1db954;color:#fff;font-weight:800;font-size:.85rem;display:grid;place-items:center;flex:none}'
        . '.pl124-author-txt{text-align:left;display:flex;flex-direction:column;line-height:1.25}.pl124-author-txt strong{color:#12211a;font-size:.95rem}.pl124-author-txt small{color:#7a8a80;font-size:.8rem}'
        . '.pl124-dots{display:flex;gap:6px;justify-content:center;margin-top:14px}'
        . '.pl124-dot{width:9px;height:9px;border-radius:99px;border:none;background:#cfe3d6;cursor:pointer;padding:0;transition:all .3s}.pl124-dot.on{background:#1db954;width:22px}'
        . '.pl124-recent{background:#fff;border:1px solid #e7ede9;border-radius:16px;padding:14px 16px 8px;box-shadow:0 2px 8px rgba(6,61,36,.04);margin-top:14px}'
        . '.pl124-recent-head{display:flex;align-items:center;gap:7px;font-weight:800;color:#12211a;margin:0 0 6px;font-size:1rem}.pl124-recent-head .ic{color:#1db954}'
        . '.pl124-recent-row{display:flex;align-items:center;gap:11px;padding:9px 0;border-top:1px solid #f0f3f1}.pl124-recent-row:first-of-type{border-top:none}'
        . '.pl124-recent-img{width:42px;height:42px;border-radius:50%;object-fit:cover;flex:none;background:#e9fbf0}'
        . '.pl124-recent-init{width:42px;height:42px;border-radius:50%;flex:none;background:#25D366;color:#04331b;font-weight:900;display:grid;place-items:center}'
        . '.pl124-recent-name{flex:1;min-width:0;font-weight:700;color:#24352b;overflow-wrap:anywhere}'
        . '.pl124-recent-when{flex:none;display:inline-flex;align-items:center;gap:4px;color:#12a150;font-size:.82rem;font-weight:600}.pl124-recent-when .ic{width:15px;height:15px}'
        . '.pl124-group-pick{display:flex;align-items:center;gap:10px;margin:0 0 14px;font-weight:700;color:#24352b}.pl124-group-pick select{flex:1;padding:11px;border:1.5px solid #dfe6e1;border-radius:11px;font:inherit;background:#fff;min-width:0}'
        . '.pl124-group-one{margin:0 0 14px;color:#44564c}'
        . '.pl197-cta{display:none;position:sticky;bottom:74px;z-index:46;margin:2px 0 14px;padding:12px;background:#effaf2;border:1.5px solid #22b45e;border-radius:16px;box-shadow:0 8px 22px rgba(18,161,80,.22)}'
        . '.pl197-cta.on{display:block}'
        . '.pl197-cta-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;background:#1db954;color:#fff;font-weight:800;font-size:1.05rem;padding:16px 14px;border:none;border-radius:13px;cursor:pointer;text-decoration:none;box-shadow:0 6px 16px rgba(18,161,80,.32);text-align:center}'
        . '.pl197-cta-note2{display:block;text-align:center;color:#24513a;font-size:.86rem;font-weight:600;margin:9px 2px 0;line-height:1.4}'
        . '.pl124-cta{position:sticky;bottom:74px;padding:14px 0 4px;background:linear-gradient(180deg,rgba(247,248,247,0),#f7f8f7 38%);z-index:40}'
        . '.pl124-cta-btn{display:flex;align-items:center;justify-content:center;gap:10px;width:100%;background:#1db954;color:#fff;font-weight:800;font-size:1.08rem;padding:17px 18px;border:none;border-radius:14px;cursor:pointer;text-decoration:none;box-shadow:0 8px 20px rgba(18,161,80,.35)}'
        . '.pl124-cta-arrow{margin-left:auto;background:rgba(255,255,255,.25);width:30px;height:30px;border-radius:50%;display:grid;place-items:center;font-size:1.15rem;line-height:1}'
        . '.pl124-cta-note{display:flex;align-items:center;justify-content:center;gap:6px;color:#5b6b62;font-size:.84rem;margin:10px 0 2px}.pl124-cta-note .ic{color:#12a150;width:16px;height:16px}'
        . '.pl239-line{display:flex;flex-wrap:wrap;gap:6px 10px;align-items:center;margin-top:7px}'
        . '.pl239-save{display:inline-flex;background:#e2f7e9;color:#0a7a42;font-size:.78rem;font-weight:800;padding:3px 9px;border-radius:999px}'
        . '.pl239-per{color:#7a8a80;font-size:.85rem;font-weight:600}'
        . '.pl239-de{display:block;text-decoration:line-through;color:#98a69d;font-size:.85rem;font-weight:600;text-align:right;margin-top:2px}'
        . '.pl240-modal{position:fixed;inset:0;z-index:320;display:flex;align-items:center;justify-content:center;padding:16px;box-sizing:border-box}.pl240-modal[hidden]{display:none}.pl240-backdrop{position:absolute;inset:0;background:rgba(20,30,24,.52);backdrop-filter:blur(3px);-webkit-backdrop-filter:blur(3px)}.pl240-dialog{position:relative;background:#fff;border-radius:28px;width:100%;max-width:440px;max-height:94vh;max-height:94dvh;overflow-y:auto;box-shadow:0 24px 60px rgba(0,0,0,.28),0 4px 16px rgba(0,0,0,.12);box-sizing:border-box}.pl240-body{padding:26px 24px 22px}.pl240-head{display:flex;align-items:center;gap:12px}.pl240-ic{flex:none;width:54px;height:54px;border-radius:50%;background:linear-gradient(145deg,#fef3c7,#fde68a);display:grid;place-items:center;color:#d97706}.pl240-ic .ic{width:28px;height:28px;fill:#f59e0b;stroke:#d97706}.pl240-head h3{margin:0;font-size:1.52rem;font-weight:800;letter-spacing:-.02em;color:#0e1f16;line-height:1.15;flex:1}.pl240-x{flex:none;width:38px;height:38px;border:none;border-radius:50%;background:#f1f3f1;color:#5b6b62;font-size:1.35rem;line-height:1;cursor:pointer;display:grid;place-items:center}.pl240-sub{color:#7a8690;font-size:1.02rem;line-height:1.45;margin:14px 0 4px}.pl240-big{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:18px 0 8px}.pl240-big strong{font-size:3rem;font-weight:800;letter-spacing:-.03em;color:#0b1a24;line-height:1}.pl240-pill{background:linear-gradient(180deg,#22c55e,#16a34a);color:#fff;font-weight:800;font-size:1.05rem;padding:7px 16px;border-radius:12px;box-shadow:0 3px 8px rgba(22,163,74,.35)}.pl240-body input[type=range]{-webkit-appearance:none;appearance:none;width:100%;height:10px;border-radius:999px;background:linear-gradient(90deg,#22b14c var(--pl240fill,8.5%),#e3e6e3 var(--pl240fill,8.5%));outline:none;margin:18px 0 6px;cursor:pointer}.pl240-body input[type=range]::-webkit-slider-thumb{-webkit-appearance:none;appearance:none;width:34px;height:34px;border-radius:50%;background:#1db954;border:4px solid #fff;box-shadow:0 3px 10px rgba(0,0,0,.30);cursor:pointer}.pl240-body input[type=range]::-moz-range-thumb{width:26px;height:26px;border-radius:50%;background:#1db954;border:4px solid #fff;box-shadow:0 3px 10px rgba(0,0,0,.30);cursor:pointer}.pl240-scale{display:flex;justify-content:space-between;color:#8a97a3;font-size:.92rem;margin:2px 0 20px}.pl240-resumo{background:#edf8f0;border:1px solid #d7eedd;border-radius:18px;padding:6px 18px}.pl240-row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:13px 0;color:#66727c;font-size:1rem;border-bottom:1px solid #ddeee2}.pl240-row:last-child{border-bottom:none}.pl240-v{color:#12211a;font-weight:700;text-align:right}.pl240-row-total span{color:#0e1f16;font-weight:800;font-size:1.08rem}.pl240-total{color:#12a150;font-weight:800;font-size:1.65rem;letter-spacing:-.01em;text-align:right}.pl240-save{display:flex;gap:10px;align-items:flex-start;color:#24352b;font-size:.95rem;line-height:1.45;margin:16px 2px 18px}.pl240-save strong{color:#0e1f16}.pl240-tag{flex:none;width:30px;height:30px;border-radius:50%;background:#e2f7e9;color:#12a150;display:grid;place-items:center}.pl240-tag .ic{width:16px;height:16px}.pl240-pay{display:block;width:100%;background:linear-gradient(180deg,#22c55e,#17a34a);color:#fff;font-weight:800;font-size:1.12rem;padding:17px 12px;border:none;border-radius:16px;cursor:pointer;box-shadow:0 8px 20px rgba(18,161,80,.35)}.pl240-pix{font-size:.8em;vertical-align:.08em}.pl240-note{text-align:center;color:#8a97a3;font-size:.9rem;margin:12px 0 0}@media(max-width:400px){.pl240-big strong{font-size:2.55rem}.pl240-body{padding:22px 18px 18px}}'
        . '@media(prefers-reduced-motion:reduce){.pl124-track{transition:none}}'
        . '</style>';
    $js124 = '<script>(function(){var cards=document.querySelectorAll(".pl124-plan");var cta=document.getElementById("pl197Cta");var info=document.getElementById("pl197Info");var note=document.getElementById("pl197Note");function show197(c){if(!cta)return;var d=c.getAttribute("data-label")||"";var pr=c.getAttribute("data-price")||"";var label=d||"pacote";if(info)info.textContent=" \u2014 "+label;if(note)note.textContent="Voc\u00ea vai pagar o plano escolhido: "+label+". O Monte seu pacote \u00e9 outra op\u00e7\u00e3o, separada, logo abaixo.";cta.classList.add("on");}cards.forEach(function(c){c.addEventListener("click",function(){cards.forEach(function(x){x.classList.remove("sel");});c.classList.add("sel");var r=c.querySelector("input[type=radio]");if(r)r.checked=true;show197(c);});});var sel=document.getElementById("pl124GroupSel");if(sel)sel.addEventListener("change",function(){window.location.href="?p=planos&grupo="+encodeURIComponent(sel.value);});})();</script>';
    $head124 = '<div class="pl124"><h1>Destaque seu <em>grupo</em></h1><p class="pl124-sub">Mais gente entrando no seu grupo,<br>todos os dias</p>' . $benefits;
    if ($selGroup) {
        // Ordem do mockup: planos, expressa, social; o botao de continuar
        // fica fixo no rodape da pagina e envia o form dos planos (form=).
        $body124 = $style124 . $head124
            . '<form method="post" action="?p=destacar" id="pl124Form">' . $groupField
            . '<h2 class="pl124-h2">Escolha o plano</h2>' . $cards . '<p class="meta" style="margin:0 0 14px">Os impulsos dos pacotes viram <strong>saldo do grupo escolhido, sem validade</strong>: você usa quando quiser, nele — 1 impulso = 12h de Premium, somando ao destaque que já estiver ativo.</p>' . '</form>'
            . '<div class="pl197-cta" id="pl197Cta" aria-live="polite"><button class="pl197-cta-btn" type="submit" form="pl124Form">Continuar para o pagamento<span id="pl197Info"></span> <span class="pl124-cta-arrow">&rarr;</span></button><span class="pl197-cta-note2" id="pl197Note"></span></div>'
            . '<h2 class="pl124-h2">Quer montar do seu jeito?</h2>' . $expressHtml
            . $social
            . '<div class="pl124-cta"><button class="pl124-cta-btn" type="submit" form="pl124Form">Continuar pro pagamento <span class="pl124-cta-arrow">&rarr;</span></button>'
            . '<p class="pl124-cta-note">' . icon_svg('check-circle') . ' Pix gerado aqui no site &middot; ativação automática</p></div></div>' . $js124;
    } else {
        $ctaHref = $u ? '?p=cadastrar-grupo' : '?p=entrar-conta';
        $body124 = $style124 . $head124
            . '<h2 class="pl124-h2">Escolha o plano</h2><div>' . $cards . '</div>' . '<p class="meta" style="margin:0 0 14px">Os impulsos dos pacotes viram <strong>saldo do grupo escolhido, sem validade</strong>: você usa quando quiser, nele — 1 impulso = 12h de Premium, somando ao destaque que já estiver ativo.</p>'
            . '<div class="pl197-cta" id="pl197Cta" aria-live="polite"><a class="pl197-cta-btn" href="' . $ctaHref . '">Continuar para o pagamento<span id="pl197Info"></span> <span class="pl124-cta-arrow">&rarr;</span></a><span class="pl197-cta-note2" id="pl197Note"></span></div>'
            . '<h2 class="pl124-h2">Quer montar do seu jeito?</h2>' . $expressHtml
            . $social
            . '<div class="pl124-cta"><a class="pl124-cta-btn" href="' . $ctaHref . '">Continuar pro pagamento <span class="pl124-cta-arrow">&rarr;</span></a>'
            . '<p class="pl124-cta-note">' . icon_svg('check-circle') . ' Pix gerado aqui no site &middot; ativação automática</p></div></div>' . $js124;
    }
    layout('Destaque seu grupo', $body124, ['robots' => 'noindex,follow', 'description' => 'Destaque seu grupo de WhatsApp no AcheLinks Grupos WhatsApp: planos de destaque com Pix aqui no site e ativação automática.']);
    exit;
}

// ---------- Pedido nº 109: checkout PROPRIO com Pix, sem sair do site ----------
// Vale pros planos (7/20/30 dias), pra prorrogacao expressa (+24h) e pra
// renovacao — tudo passa por ?p=destacar. NENHUM redirecionamento pra tela
// externa e NENHUM nome/logo de provedor pro comprador: ele escolhe o plano,
// a pagina gera o Pix (QR Code + copia e cola) NA HORA e ali mesmo, paga no
// banco dele e a propria pagina identifica a confirmacao sozinha
// (consulta de status em ?p=pix-status + webhook) e ativa o destaque.
if ($p === 'destacar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $days = (int)($_POST['days'] ?? 0);
    // Pedido nº 25: preco e duracao vem da configuracao do admin (plans_config);
    // plano/expressa desativado no admin nao vende (checkout_price = null).
    $price = checkout_price($days);
    $hours = checkout_hours($days);
    // Pedido nº 239: PACOTE DE IMPULSOS ou MONTE SEU PACOTE. Preco vem do
    // motor unico (valor-mestre das 12h x quantidade, com o desconto do
    // pacote). A compra grava plan_days = sentinela de impulso (1, como a
    // expressa) + plan_hours = impulsos x 12 + amount exato: a ativacao
    // soma exatamente as horas compradas (nº 222 protege quem ja comprou).
    $packKey239 = (string)($_POST['pack'] ?? '');
    $customQty239 = (int)($_POST['custom_impulses'] ?? 0);
    // Pedido nº 240: o pop-up envia as HORAS (12 em 12h, ate 720h); cada
    // 12h = 1 impulso do Monte seu pacote.
    $customHours240 = (int)($_POST['custom_hours240'] ?? 0);
    if ($customHours240 >= 12 && $customHours240 <= 720 && $customHours240 % 12 === 0) $customQty239 = intdiv($customHours240, 12);
    $impulseQty240 = 0;
    $planLabel239 = '';
    if ($packKey239 !== '' && isset(impulse_packages_config()[$packKey239]) && !empty(impulse_packages_config()[$packKey239]['active'])) {
        $pc239 = impulse_packages_config()[$packKey239];
        $calc239 = impulse_package_calc((int)$pc239['qty'], (float)$pc239['discount']);
        $days = express_days(); $price = $calc239['price']; $hours = $calc239['hours']; $impulseQty240 = (int)$calc239['qty'];
        $planLabel239 = 'Pacote de ' . $calc239['qty'] . ' impulsos — Premium por ' . impulse_hours_label($calc239['hours']);
    } elseif ($customQty239 >= 1 && $customQty239 <= 120) {
        $m239 = impulse_master_price();
        $days = express_days(); $price = round($m239 * $customQty239, 2); $hours = $customQty239 * 12; $impulseQty240 = $customQty239;
        $planLabel239 = 'Monte seu pacote — ' . $customQty239 . ($customQty239 === 1 ? ' impulso' : ' impulsos') . ' — Premium por ' . impulse_hours_label($hours);
    }
    $gid = (int)($_POST['group_id'] ?? 0);
    $st = db()->prepare("SELECT * FROM groups_whats WHERE id=? AND user_id=? AND status='approved'");
    $st->execute([$gid, $u['id']]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$price || !$hours || !$g) { layout('Erro', '<section class="box">' . plan_benefits_html() . '<p>Plano ou grupo inválido.</p></section>'); exit; }
    // Pedido nº 94: PAGINA DE CHECKOUT do AcheLinks Grupos WhatsApp: resumo do pedido,
    // botao de gerar o Pix, carrossel de avaliacoes e notificacoes de
    // grupos reais recem-publicados. So cria o pagamento na confirmacao
    // (confirm=1), pra nao registrar pendente de quem so viu a pagina.
    // Pedido nº 109: a geracao do Pix exige o CPF de quem vai pagar
    // (documento do pagador na API) — campo no formulario, validado por
    // cpf_valid_109(); CPF invalido volta pra esta pagina com o aviso.
    $savedCpf224 = user_saved_cpf_224((int)$u['id']);
    $effectiveCpf224 = checkout_effective_cpf_224((int)$u['id'], (string)($_POST['payer_cpf'] ?? ''));
    $cpfErr109 = '';
    if (($_POST['confirm'] ?? '') === '1' && !cpf_valid_109($effectiveCpf224)) {
        $cpfErr109 = '<p class="err">Confira o CPF, por favor: ele é necessário para gerar o Pix e o número digitado não é válido.</p>';
    }
    
    if (($_POST['confirm'] ?? '') !== '1' || $cpfErr109 !== '') {
        $planLabel = $planLabel239 !== '' ? $planLabel239 : (is_express_days($days)
            ? 'Impulso ' . $hours . 'h — Premium por ' . $hours . ' horas'
            : 'Destaque de ' . $days . ' dias');
        $cpfShow224 = $savedCpf224 !== '' ? cpf_mask_224($savedCpf224) : (string)($_POST['payer_cpf'] ?? '');
        if ($cpfErr109 !== '' && isset($_POST['payer_cpf']) && !str_contains((string)$_POST['payer_cpf'], '*') && cpf_digits_224((string)$_POST['payer_cpf']) !== $savedCpf224) $cpfShow224 = (string)$_POST['payer_cpf'];
        $cpfNote224 = $savedCpf224 !== ''
                ? 'Seu CPF já está salvo na sua conta e vem preenchido assim, mascarado, por segurança. Se precisar trocar, apague o campo e digite o outro CPF completo — o novo fica salvo no lugar.'
                : 'O CPF é exigido para gerar o Pix. Ele fica guardado com segurança na sua conta (só no servidor) e, nas próximas compras, já vem preenchido mascarado — você não precisa digitar de novo.';
        $chk = '<section class="box"><h1>Checkout do destaque</h1>' . plan_benefits_collapsed_html_199() . $cpfErr109
            . '<p><strong>Grupo:</strong> ' . e((string)$g['name']) . '<br><strong>Plano:</strong> ' . e($planLabel) . '<br><strong>Total:</strong> R$ ' . number_format($price, 2, ',', '.') . '</p>'
            . ($impulseQty240 > 0 ? '<p class="meta">Pedido nº 240: esta compra vira <strong>saldo de ' . $impulseQty240 . ($impulseQty240 === 1 ? ' impulso' : ' impulsos') . ' deste grupo, sem validade</strong> — depois de pagar, você usa os impulsos neste grupo, pelo botão Usar impulso do cartão dele no Meu Painel (1 impulso = 12h de Premium).</p>' : '')
            . '<p class="meta">Pagamento com <strong>Pix aqui mesmo, nesta página</strong>: você gera o código, paga no aplicativo do seu banco e o destaque é ativado automaticamente assim que o pagamento é confirmado — sem sair do site, sem atendimento e sem comprovante.</p>'
            . '<form method="post" action="?p=destacar" onsubmit="var b=this.querySelector(\'button[type=submit],button\');if(b){b.disabled=true;b.textContent=\'Gerando seu Pix…\';}return true;"><input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input type="hidden" name="days" value="' . $days . '">' . ($packKey239 !== '' ? '<input type="hidden" name="pack" value="' . e($packKey239) . '">' : '') . ($customQty239 > 0 ? '<input type="hidden" name="custom_impulses" value="' . $customQty239 . '">' : '') . ($customHours240 > 0 ? '<input type="hidden" name="custom_hours240" value="' . $customHours240 . '">' : '') . '<input type="hidden" name="confirm" value="1">'
            . '<label style="display:block;text-align:left;margin:14px 0 4px"><strong>CPF de quem vai pagar</strong><br><input type="text" name="payer_cpf" required inputmode="numeric" autocomplete="off" placeholder="000.000.000-00" value="' . e($cpfShow224) . '" style="width:100%;padding:13px;border:1px solid #ccc;border-radius:10px;font-size:1rem;margin-top:6px"></label>'
            . '<p class="meta" style="text-align:left;margin:4px 0 12px">' . e($cpfNote224) . '</p>'
            . '<button class="btn" style="width:100%;padding:16px 18px;font-size:1.08rem">Gerar Pix de R$ ' . number_format($price, 2, ',', '.') . '</button></form>'
            . '<p class="meta" style="text-align:center;margin-top:10px"><a href="?p=painel">Voltar ao meu painel</a></p>'
            . checkout_social_html_94()
            . '</section>';
        layout('Pagamento', $chk); exit;
    }
    // Pedido nº 223: NUNCA cobrar duplicado — identificacao UNICA da compra
    // + trava por compra. Clique duplo, F5/recarregar o POST, tentar de
    // novo ou repetir a chamada: enquanto um Pix desta compra estiver
    // aguardando, o checkout REUSA a mesma linha e mostra o MESMO Pix,
    // sem criar linha nova nem chamar o provedor de novo. A trava de
    // arquivo por compra segura ate dois POSTs simultaneos (clique duplo
    // de verdade): o segundo so anda depois do primeiro terminar e ai
    // encontra o Pix pronto pra reusar.
    user_save_cpf_224((int)$u['id'], $effectiveCpf224);
    $lock223 = checkout_lock223(checkout_key223((int)$u['id'], $gid, $days, (int)$hours, (float)$price));
    $reuse223 = find_reusable_pending223((int)$u['id'], $gid, $days, (int)$hours, (float)$price);
    if ($reuse223 && !empty($reuse223['pix_copy_paste'])) {
        checkout_unlock223($lock223);
        header('Location: ?p=pix&pay=' . (int)$reuse223['id']); exit; // o MESMO Pix, nenhuma cobranca nova
    }
    if ($reuse223) {
        $payId = (int)$reuse223['id']; // linha existe mas o Pix falhou antes: gera NA mesma linha (mesma idempotencia no provedor)
    } else {
        db()->prepare("INSERT INTO payments (group_id, user_id, plan_days, amount, plan_hours, checkout_key, impulse_qty240) VALUES (?,?,?,?,?,?,?)")->execute([$gid, $u['id'], $days, $price, $hours, checkout_key223((int)$u['id'], $gid, $days, (int)$hours, (float)$price), $impulseQty240 > 0 ? $impulseQty240 : null]);
        $payId = (int)db()->lastInsertId();
    }
    if (!cfg()['mp_access_token']) {
        checkout_unlock223($lock223 ?? null);
        layout('Pagamento', '<section class="box"><h1>Quase lá</h1>' . plan_benefits_html() . '<p>O pagamento com Pix aguarda a configuração do dono no servidor. Seu pedido de destaque ficou registrado como pendente (#' . $payId . ').</p></section>');
        exit;
    }
    $itemTitle = is_express_days($days)
        ? 'Impulso AcheLinks Grupos WhatsApp — Premium por ' . $hours . ' horas — ' . $g['name']
        : 'Destaque AcheLinks Grupos WhatsApp ' . $days . ' dias — ' . $g['name'];
    // Pedido nº 111: caminho PRINCIPAL e a Orders API do Checkout
    // Transparente (mp_create_pix_order_111). Se a conta recusar a order
    // (ex.: chave Pix ainda nao cadastrada — erro real gravado em
    // pix_last_error_111 pro admin), o fluxo do nº 109 (POST /v1/payments)
    // entra como reserva pra nenhum checkout travar por causa da troca.
    $pix = mp_create_pix_order_111($payId, (float)$price, $itemTitle, (string)$u['email'], (string)$u['name'], $effectiveCpf224);
    $orderId111 = '';
    if ($pix) { $orderId111 = (string)($pix['order_id'] ?? ''); }
    else { $pix = mp_create_pix_payment($payId, (float)$price, $itemTitle, (string)$u['email'], (string)$u['name'], $effectiveCpf224); }
    if (!$pix) {
        checkout_unlock223($lock223 ?? null);
        layout('Erro', '<section class="box">' . plan_benefits_html() . '<p>Não foi possível gerar o Pix agora. Tente de novo em instantes.</p></section>'); exit;
    }
    db()->prepare("UPDATE payments SET mp_payment_id=?, mp_order_id=?, pix_qr_base64=?, pix_copy_paste=?, pix_expires_at=? WHERE id=?")
        ->execute([$pix['id'], $orderId111, $pix['qr_code_base64'], $pix['qr_code'], $pix['expires_at'] !== '' ? date('Y-m-d H:i:s', strtotime($pix['expires_at'])) : null, $payId]);
    checkout_unlock223($lock223 ?? null);
    // Vai pra PAGINA DE PAGAMENTO DO PROPRIO SITE (GET, sem repost no F5).
    header('Location: ?p=pix&pay=' . $payId); exit;
}

// ---------- Pedido nº 109: pagina do Pix (QR + copia e cola, no site) ----------
if ($p === 'pix' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $u = current_user();
    if (!$u) { header('Location: ?p=entrar-conta'); exit; }
    $payId = (int)($_GET['pay'] ?? 0);
    $st = db()->prepare("SELECT pay.*, gw.name AS group_name FROM payments pay JOIN groups_whats gw ON gw.id = pay.group_id WHERE pay.id=? AND pay.user_id=?");
    $st->execute([$payId, $u['id']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { layout('Erro', '<section class="box"><p>Pagamento não encontrado.</p></section>'); exit; }
    if ($row['status'] === 'approved') {
        $impQtyPix240 = (int)($row['impulse_qty240'] ?? 0);
        if ($impQtyPix240 > 0) {
            layout('Pagamento', '<section class="box"><h1>Pagamento confirmado!</h1><p class="ok">Seu Pix foi confirmado e <strong>' . $impQtyPix240 . ($impQtyPix240 === 1 ? ' impulso entrou' : ' impulsos entraram') . ' no saldo deste grupo, sem validade</strong>. Use quando quiser, nele, pelo botão Usar impulso do cartão dele no Meu Painel: 1 impulso = 12h de Premium.</p><p><a class="btn" href="?p=painel">Ir para o meu painel</a></p></section>'); exit;
        }
        layout('Pagamento', '<section class="box"><h1>Pagamento confirmado!</h1><p class="ok">Seu Pix foi confirmado e o plano já está ativo no grupo <strong>' . e((string)$row['group_name']) . '</strong>.</p><p><a class="btn" href="?p=painel">Ir para o meu painel</a></p></section>'); exit;
    }
    if (in_array((string)$row['status'], ['duplicate', 'duplicate_refunded'], true)) {
        // Pedido nº 223: esta cobranca era REPETIDA da mesma compra — o
        // plano ja esta ativo pela primeira e o valor repetido foi/sera
        // devolvido; nada e ativado de novo aqui.
        layout('Pagamento', '<section class="box"><h1>Cobrança duplicada identificada</h1><p>Esta compra já tinha um pagamento confirmado, então este valor repetido <strong>não ativou o plano de novo</strong>' . ($row['status'] === 'duplicate_refunded' ? ' e <strong>já foi devolvido automaticamente</strong>' : ' e a devolução foi registrada') . '. Seu plano segue ativo uma única vez, pelo prazo exato comprado.</p><p><a class="btn" href="?p=painel">Ir para o meu painel</a></p></section>'); exit;
    }
    if ($row['status'] !== 'pending' || empty($row['pix_copy_paste'])) {
        layout('Pagamento', '<section class="box"><h1>Este Pix não vale mais</h1><p>Este código Pix venceu ou foi cancelado. Volte ao seu painel e gere um novo para ativar o plano.</p><p><a class="btn" href="?p=painel">Ir para o meu painel</a></p></section>'); exit;
    }
    $planLabel = ((int)($row['impulse_qty240'] ?? 0) > 0)
        ? (int)$row['impulse_qty240'] . ' impulsos — saldo deste grupo (sem validade)'
        : (is_express_days((int)$row['plan_days'])
        ? 'Impulso ' . (int)($row['plan_hours'] ?? express_hours()) . 'h Premium'
        : 'Destaque de ' . (int)$row['plan_days'] . ' dias');
    $expTs = !empty($row['pix_expires_at']) ? strtotime($row['pix_expires_at']) : time() + 1800;
    $qrImg = !empty($row['pix_qr_base64'])
        ? '<img src="data:image/png;base64,' . e((string)$row['pix_qr_base64']) . '" alt="QR Code do Pix" style="width:240px;height:240px;max-width:80vw;border:1px solid #e2e2e2;border-radius:12px;background:#fff;padding:8px">'
        : '';
    $pixHtml = '<section class="box" style="text-align:center"><h1>Pague com Pix</h1>'
        . '<p><strong>Grupo:</strong> ' . e((string)$row['group_name']) . '<br><strong>Plano:</strong> ' . e($planLabel) . '<br><strong>Total: R$ ' . number_format((float)$row['amount'], 2, ',', '.') . '</strong></p>'
        . '<p class="meta">Escaneie o QR Code com o aplicativo do seu banco:</p>'
        . '<p>' . $qrImg . '</p>'
        . '<p class="meta">Ou copie o código Pix e cole no seu banco:</p>'
        . '<textarea id="pixCode109" readonly rows="4" style="width:100%;max-width:520px;font-size:.82rem;padding:10px;border:1px solid #ccc;border-radius:10px">' . e((string)$row['pix_copy_paste']) . '</textarea>'
        . '<p><button type="button" class="btn" id="pixCopyBtn109" style="padding:12px 22px">Copiar código Pix</button></p>'
        . '<p class="meta" id="pixTimer109">Este código vale até ' . e(date('H:i', $expTs)) . ' de hoje.</p>'
        . '<div id="pixStatus109" style="margin-top:14px"><p class="meta">Aguardando o pagamento… assim que ele for confirmado, seu plano é ativado sozinho e esta página avisa. Pode deixar esta página aberta.</p></div>'
        . '<p class="meta" style="margin-top:10px"><a href="?p=painel">Voltar ao meu painel</a> (se você já pagou, a ativação acontece sozinha mesmo com a página fechada)</p>'
        . '<script>(function(){var payId=' . $payId . ';var box=document.getElementById("pixStatus109");var btn=document.getElementById("pixCopyBtn109");var ta=document.getElementById("pixCode109");'
        . 'btn.addEventListener("click",function(){ta.select();ta.setSelectionRange(0,99999);var done=function(){btn.textContent="Código copiado!";setTimeout(function(){btn.textContent="Copiar código Pix";},2500);};if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(ta.value).then(done).catch(function(){document.execCommand("copy");done();});}else{document.execCommand("copy");done();}});'
        . 'var tries=0;function check(){tries++;fetch("?p=pix-status&pay="+payId,{headers:{"Accept":"application/json"}}).then(function(r){return r.json();}).then(function(d){'
        . 'if(d.status==="approved"){box.innerHTML="<p class=\\"ok\\" style=\\"font-size:1.1rem\\"><strong>Pagamento confirmado!</strong> Seu plano já está ativo.</p>";setTimeout(function(){window.location.href="?p=painel";},2500);return;}'
        . 'if(d.status==="expired"||d.status==="cancelled"){box.innerHTML="<p class=\\"err\\">Este código Pix venceu ou foi cancelado. Volte ao painel e gere um novo.</p>";return;}'
        . 'if(tries<180){setTimeout(check,5000);}}).catch(function(){if(tries<180){setTimeout(check,7000);}});}'
        . 'setTimeout(check,4000);})();</script>'
        . '</section>';
    layout('Pagamento', $pixHtml); exit;
}

// ---------- Pedido nº 109: consulta de status do Pix (a pagina pergunta) ----------
if ($p === 'pix-status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $u = current_user();
    header('Content-Type: application/json; charset=utf-8');
    if (!$u) { http_response_code(401); echo json_encode(['status' => 'unauthorized']); exit; }
    $payId = (int)($_GET['pay'] ?? 0);
    $st = db()->prepare("SELECT id FROM payments WHERE id=? AND user_id=?");
    $st->execute([$payId, $u['id']]);
    if (!$st->fetch()) { http_response_code(404); echo json_encode(['status' => 'not_found']); exit; }
    echo json_encode(['status' => payment_sync_status($payId)]);
    exit;
}

// ---------- Pedido nº 172: fila de divulgacao no Facebook (admin) ----------
// Pagina INTERNA do dono: a frente da pagina Ache Grupos consome esta
// fila — grupos com destaque ATIVO, mais antigos primeiro, cada um com
// foto e link da pagina do grupo no site (group_url). Publicou o post
// no Facebook? Baixa aqui (ou via fb_promo_mark_posted_172) colando a
// URL do post: a linha vira 'posted' e nunca e postada 2x no mesmo
// destaque. Sem sessao de admin, manda pro login do admin.
if ($p === 'facebook-fila') {
    if (!admin_session_ok()) { header('Location: ?p=admin'); exit; }
    fb_promo_sync_172(100);
    $msg172 = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fb172_posted'])) {
        if (!admin_csrf_ok()) { $msg172 = '<p class="err">Sessão vencida. Recarregue a página.</p>'; }
        else { fb_promo_mark_posted_172((int)$_POST['fb172_posted'], (string)($_POST['post_url'] ?? '')); $msg172 = '<p class="ok">Post marcado como publicado no Facebook.</p>'; }
    }
    $rows172 = fb_promo_pending_172(50);
    $h172 = '<section class="box"><h1>Fila de divulgação no Facebook — destaques</h1>'
        . '<p class="meta">Benefício do destaque (pedido nº 172): todo grupo com destaque ativo entra aqui sozinho. A página <strong>Ache Grupos</strong> publica um post por grupo, com a foto dele e o link da página do grupo no site, e baixa a linha colando a URL do post. Adulto 18+, grupo não aprovado e link quebrado não entram.</p>' . $msg172;
    if (!$rows172) { $h172 .= '<p>Nenhum destaque esperando divulgação no Facebook agora.</p>'; }
    foreach ($rows172 as $r172) {
        $ph172 = trim((string)($r172['photo_url'] ?? ''));
        $img172 = $ph172 !== '' ? '<img src="' . e($ph172) . '" alt="" width="54" height="54" style="border-radius:50%;object-fit:cover;vertical-align:middle"> ' : '';
        $h172 .= '<div class="row" style="border-top:1px solid #edf0ee;padding:12px 0">' . $img172 . '<strong>' . e((string)$r172['name']) . '</strong> · ' . e((string)$r172['category'])
            . '<br><span class="meta">Na fila desde ' . e(date('d/m/Y H:i', strtotime((string)$r172['queued_at']))) . ' · destaque até ' . e(date('d/m/Y H:i', strtotime((string)$r172['highlight_until']))) . '</span>'
            . '<br>Link do post: <a href="' . e((string)$r172['site_url']) . '" target="_blank" rel="noopener">' . e((string)$r172['site_url']) . '</a>'
            . '<form method="post" style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="admin_csrf" value="' . e(admin_csrf_token()) . '"><input type="hidden" name="fb172_posted" value="' . (int)$r172['queue_id'] . '"><input name="post_url" placeholder="URL do post no Facebook (opcional)" style="flex:1;min-width:200px;padding:9px;border:1.5px solid #dfe6e1;border-radius:10px"><button class="btn" type="submit">Marcar como postado</button></form></div>';
    }
    $h172 .= '<p><a href="?p=admin">Voltar ao admin</a></p></section>';
    layout('Admin', $h172, ['robots' => 'noindex,nofollow']); exit;
}

// ---------- Admin do dono (pedido nº 34: senha criada pelo dono) ----------
if ($p === 'admin') {
    $acao = (string)($_GET['acao'] ?? '');
    // Pedido nº 64: no primeiro acesso ao admin apos esta publicacao,
    // limpa (uma unica vez) o hash que o dono nao consegue usar, pra ele
    // criar a senha nova direto na tela de 'Criar a senha do admin'.
    admin_apply_one_time_reset_64();
    $hash = admin_pass_hash();
    $csrfField = '<input type="hidden" name="admin_csrf" value="' . e(admin_csrf_token()) . '">';

    // Pedido nº 51 (URGENTE): RECUPERACAO ANTES da porta do dono.
    // O "esqueci"/"redefinir" ficava DEPOIS da exigencia de estar logado
    // como dono (nº 44): quem estava trancado pra fora abria o link do
    // e-mail em outro navegador/aparelho, caia na tela de login da conta
    // e o token se perdia — a recuperacao nao servia justamente quando
    // era necessaria. Agora as duas acoes funcionam DESLOGADO: a seguranca
    // e o token de uso unico (hash no banco, 1h) enviado SO pro e-mail do
    // dono (admin_email). Sem o token do e-mail, nada muda.
    if ($acao === 'redefinir' && $hash !== '') {
        $token = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
        if (!admin_reset_token_valid($token)) {
            layout('Admin', '<section class="box auth-box"><h1>Link inválido ou vencido</h1><p class="meta">Este link de redefinição não vale mais (vale por 1 hora e só pode ser usado uma vez). Peça um novo em "Esqueci minha senha" na tela de acesso ao admin.</p><p class="meta"><a href="?p=admin&acao=esqueci">Pedir um novo link</a></p></section>'); exit;
        }
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!admin_csrf_ok()) $err = 'Sessão vencida. Recarregue a página e tente de novo.';
            else $err = admin_password_error((string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
            if (!$err) {
                $newPw = (string)$_POST['password'];
                setting_set('admin_pass_hash', password_hash($newPw, PASSWORD_DEFAULT));
                if (!admin_verify_stored($newPw)) {
                    $err = 'Não foi possível gravar a nova senha. Tente de novo — nada foi alterado.';
                } else {
                    admin_clear_reset_token();
                    admin_clear_fails(); // libera o bloqueio do admin (nº 51, item 2)
                    login_clear_fails(admin_email()); // e a trava da conta neste aparelho
                    admin_login_owner_user(); // o link do e-mail ja provou que e o dono
                    admin_remember_revoke_all(); // nº 106: senha nova revoga os 'manter conectado' antigos
                    admin_session_start();
                    header('Location: ?p=admin'); exit;
                }
            }
        }
        layout('Admin', '<section class="box auth-box"><h1>Redefinir a senha do admin</h1>'
            . '<p class="meta">Crie a nova senha do admin. Depois de salvar, você já entra direto no admin.</p>'
            . ($err ? '<p class="err">' . e($err) . '</p>' : '')
            . '<form method="post" action="?p=admin&acao=redefinir">' . $csrfField
            . '<input type="hidden" name="token" value="' . e($token) . '">'
            . '<label>Nova senha<input name="password" type="password" required minlength="10" placeholder="Mínimo 10 caracteres, com letras e números" autocomplete="new-password"></label>'
            . '<label>Repita a nova senha<input name="password2" type="password" required minlength="10" autocomplete="new-password"></label>'
            . '<button class="btn big">Salvar nova senha e entrar</button></form></section>'); exit;
    }
    if ($acao === 'esqueci' && $hash !== '') {
        $sent = false; $mailFailed = false;
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && admin_csrf_ok()) {
            $sent = true;
            $emailIn = mb_strtolower(trim((string)($_POST['email'] ?? '')));
            if ($emailIn === mb_strtolower(admin_email())) {
                $raw = admin_create_reset_token();
                $link = site_base() . '/?p=admin&acao=redefinir&token=' . $raw;
                $mailFailed = !notify_email(admin_email(), 'Redefinir a senha do admin — AcheLinks Grupos WhatsApp',
                    "Olá!\n\nPediu pra redefinir a senha do admin do AcheLinks Grupos WhatsApp? Abra o link abaixo (vale por 1 hora e só pode ser usado uma vez):\n\n{$link}\n\nSe não foi você, ignore este e-mail: sem esse link, ninguém redefine a senha.\n");
            }
        }
        layout('Admin', '<section class="box auth-box"><h1>Esqueci a senha do admin</h1>'
            . ($mailFailed ? '<p class="err">O site não conseguiu enviar o e-mail agora. Tente de novo em alguns minutos.</p>' : '')
            . ($sent && !$mailFailed ? '<p class="ok">Se o e-mail for o do dono do site, o link de redefinição foi enviado pra ele agora. Confira a caixa de entrada (e o spam) de ' . e(admin_email()) . '. O link vale por 1 hora e funciona mesmo sem estar logado.</p>' : '')
            . '<p class="meta">A redefinição só é enviada pro e-mail do dono do site. Sem o link recebido nesse e-mail, não tem como redefinir — e a senha nunca é mostrada pra ninguém.</p>'
            . '<form method="post" action="?p=admin&acao=esqueci">' . $csrfField
            . '<label>E-mail do dono<input name="email" type="email" required placeholder="E-mail" autocomplete="email"></label>'
            . '<button class="btn big">Enviar link de redefinição</button></form>'
            . '<p class="meta auth-alt"><a href="?p=admin">Voltar pro acesso ao admin</a></p></section>'); exit;
    }

    // Pedido nº 106: sessao longa do admin — com o cookie seguro de
    // 'manter conectado' valido (30 dias), o dono entra direto, sem
    // digitar a senha de novo. O Sair (acao=sair) NAO passa por aqui:
    // ele revoga o token na hora (admin_session_end).
    if ($acao !== 'sair' && !admin_session_ok()) admin_remember_try();

    // Pedido nº 44 (URGENTE): porta do admin SO pro dono.
    if ($acao === 'sair') { admin_session_end(); header('Location: ?p=home'); exit; }
    if (!is_owner_user()) {
        admin_session_end(false);
        // Pedido nº 51: deslogado vai pro login da CONTA com o aviso das
        // duas senhas e volta pro admin depois (antes ia seco pra tela de
        // entrar, sem explicar nada).
        if (!current_user()) { header('Location: ?p=entrar-conta&next=admin'); exit; }
        http_response_code(403);
        layout('Acesso negado', '<section class="box auth-box"><h1>Acesso negado</h1><p class="meta">Esta área é só do dono do site. Você está logado com outro e-mail (' . e((string)(current_user()['email'] ?? '')) . '); o admin só abre pra conta do dono (' . e(admin_email()) . ').</p><p class="meta"><a href="?p=home">Voltar pra página inicial</a></p></section>'); exit;
    }

    // Sair do admin (encerra so a sessao do admin).
    if ($acao === 'sair') { admin_session_end(); header('Location: ?p=home'); exit; }

    // PRIMEIRO ACESSO: ainda nao existe senha — o dono cria a dele aqui.
    if ($hash === '') {
        $err = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_admin_pass'])) {
            if (!admin_csrf_ok()) $err = 'Sessão vencida. Recarregue a página e tente de novo.';
            else $err = admin_password_error((string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
            if (!$err) {
                $newPw = (string)$_POST['password'];
                setting_set('admin_pass_hash', password_hash($newPw, PASSWORD_DEFAULT));
                // Pedido nº 51: so entra se a senha gravada no banco conferir
                // com a digitada (ida e volta) — nada de "criou mas nao entra".
                if (!admin_verify_stored($newPw)) {
                    $err = 'Não foi possível gravar a senha. Tente de novo — nada foi alterado.';
                } else {
                    admin_clear_fails();
                    admin_session_start();
                    header('Location: ?p=admin'); exit;
                }
            }
        }
        layout('Admin', '<section class="box auth-box"><h1>Criar a senha do admin</h1>'
            . '<p class="meta">Este é o primeiro acesso à área administrativa. Crie aqui a <strong>sua</strong> senha de dono do site: ela é digitada por você direto nesta página, fica guardada com proteção forte (hash) e <strong>ninguém abre o admin sem ela</strong>. Não existe senha padrão.</p>'
            . ($err ? '<p class="err">' . e($err) . '</p>' : '')
            . '<form method="post" action="?p=admin">' . $csrfField
            . '<label>Crie sua senha<input name="password" type="password" required minlength="10" placeholder="Mínimo 10 caracteres, com letras e números" autocomplete="new-password"></label>'
            . '<label>Repita a senha<input name="password2" type="password" required minlength="10" autocomplete="new-password"></label>'
            . '<button class="btn big" name="create_admin_pass" value="1">Criar senha e entrar no admin</button></form>'
            . '<p class="meta">Guarde bem essa senha. Se esquecer, a redefinição só é enviada pro seu e-mail (' . e(admin_email()) . ').</p></section>'); exit;
    }

    // ACESSO: senha ja existe — sem a sessao do admin, pede a senha.
    if (!admin_session_ok()) {
        $err = '';
        if (admin_is_locked()) {
            $mins = max(1, (int)ceil((admin_locked_until() - time()) / 60));
            layout('Admin', '<section class="box auth-box"><h1>Admin temporariamente bloqueado</h1><p class="meta">Foram muitas tentativas erradas seguidas. Por segurança, o acesso ao admin está bloqueado por mais ' . $mins . ' min. Tente de novo depois, ou redefina a senha pelo seu e-mail.</p><p class="meta"><a href="?p=admin&acao=esqueci">Esqueci minha senha</a></p></section>'); exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login'])) {
            if (!admin_csrf_ok()) $err = 'Sessão vencida. Recarregue a página e tente de novo.';
            elseif (password_verify((string)($_POST['password'] ?? ''), $hash)) {
                admin_clear_fails();
                admin_session_start();
                header('Location: ?p=admin'); exit;
            } else {
                admin_register_fail();
                if (admin_is_locked()) { header('Location: ?p=admin'); exit; }
                $err = 'Senha incorreta. Confira e tente de novo.';
            }
        }
        layout('Admin', '<section class="box auth-box"><h1>Admin — AcheLinks Grupos WhatsApp</h1><p class="meta">Área restrita ao dono do site. Digite a <strong>senha do ADMIN</strong> pra entrar — é a senha que você criou pro painel (nº 34), diferente da senha da sua conta. <strong>Depois de entrar, você fica conectado neste aparelho por até 30 dias</strong> (pedido nº 106), sem precisar digitar a senha a cada visita; o botão Sair encerra na hora.</p>'
            . ($err ? '<p class="err">' . e($err) . '</p>' : '')
            . '<form method="post" action="?p=admin">' . $csrfField
            . '<label>Senha do admin<input name="password" type="password" required placeholder="Senha" autocomplete="current-password"></label>'
            . '<button class="btn big" name="admin_login" value="1">Entrar no admin</button></form>'
            . '<p class="meta auth-alt"><a href="?p=admin&acao=esqueci">Esqueci minha senha</a></p></section>'); exit;
    }

    // Daqui pra baixo, so com a sessao do admin aberta pela senha do dono.
    $u = current_user();
    // Pedido nº 56: endpoint AO VIVO das Analises (JSON, sem cache). A aba
    // Analises busca daqui a cada 30s e ao voltar pra aba/janela, sem
    // recarregar a pagina: os numeros sao lidos do banco NA HORA (os
    // contadores clicks/views/impressions dos grupos e a tabela analytics,
    // gravados no momento do clique/visita) e o ranking vem ordenado por
    // cliques. So com a sessao do admin aberta (mesma porta acima).
    if (($_GET['ajax'] ?? '') === 'stats') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache'); header('Expires: 0');
        // Pedido nº 57: endpoint unico das analises profundas (admin_analytics).
        $ana57 = admin_analytics();
        echo json_encode(['ok' => true, 'updated_at' => $ana57['updated_at'], 'updated_time' => $ana57['updated_time'],
            'totals' => $ana57['totals'], 'daily' => $ana57['daily30'], 'daily30' => $ana57['daily30'],
            'ranking' => $ana57['ranking_clicks'], 'ranking_clicks' => $ana57['ranking_clicks'], 'ranking_views' => $ana57['ranking_views'],
            'by_category' => $ana57['by_category'], 'by_origin' => $ana57['by_origin'], 'click_events_total' => $ana57['click_events_total'],
            'by_hour' => $ana57['by_hour'], 'growth' => $ana57['growth'], 'paid_free' => $ana57['paid_free'],
            'reports_recent' => $ana57['reports_recent'], 'broken_recent' => $ana57['broken_recent']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    // Trocar a senha (com a senha atual).
    $passMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_admin_pass'])) {
        if (!admin_csrf_ok()) $passMsg = '<p class="err">Sessão vencida. Recarregue a página e tente de novo.</p>';
        elseif (!password_verify((string)($_POST['current_password'] ?? ''), $hash)) $passMsg = '<p class="err">A senha atual está incorreta. Nada foi alterado.</p>';
        else {
            $perr = admin_password_error((string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
            if ($perr) $passMsg = '<p class="err">' . e($perr) . ' Nada foi alterado.</p>';
            else {
                $newPw = (string)$_POST['password'];
                setting_set('admin_pass_hash', password_hash($newPw, PASSWORD_DEFAULT));
                if (admin_verify_stored($newPw)) { admin_remember_revoke_all(); admin_remember_issue(); } // nº 106: revoga os demais aparelhos e renova o deste
                $passMsg = admin_verify_stored($newPw)
                    ? '<p class="ok">Senha do admin alterada e conferida! Use a nova senha no próximo acesso.</p>'
                    : '<p class="err">Não foi possível gravar a nova senha. Tente de novo.</p>';
            }
        }
    }
    // Pedido nº 66: enviar e-mail de TESTE pro dono (diagnostico do envio).
    $mailTestMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mail_test'])) {
        if (!admin_csrf_ok()) $mailTestMsg = '<p class="err">Sessão vencida. Recarregue a página e tente de novo.</p>';
        else {
            $okTest = notify_email(admin_email(), 'E-mail de teste — AcheLinks Grupos WhatsApp',
                "Olá!\n\nEste é um e-mail de teste do AcheLinks Grupos WhatsApp, enviado da área administrativa (pedido nº 66) pra confirmar que o envio de e-mails do site está funcionando.\n\nSe ele chegou na sua caixa de entrada, a redefinição de senha por e-mail (da conta e do admin) também chega.\n");
            $mailTestMsg = $okTest
                ? '<p class="ok">E-mail de teste enviado pro seu e-mail (' . e(admin_email()) . '). Confira a caixa de entrada (e o spam).</p>'
                : '<p class="err">O envio FALHOU de verdade — nada foi entregue. Veja o diagnóstico na aba E-mail: em geral é o SPF/DKIM/MX do domínio ou o SMTP não configurado no config.php.</p>';
        }
    }
    // Pedido nº 77: salvar a Estrategia Shopee em 2 cliques (liga/desliga +
    // link DE APLICATIVO + validade do cookie em horas) em site_settings.
    $shopeeMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_shopee']) && !admin_csrf_ok()) {
        $shopeeMsg = '<p class="err">Sessão vencida (CSRF). Recarregue a página e tente de novo. Nada foi salvo.</p>';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_shopee'])) {
        $linkIn = trim((string)($_POST['shopee_app_link'] ?? ($_POST['shopee_affiliate_link'] ?? '')));
        $hoursIn = (int)($_POST['shopee_cookie_hours'] ?? 24);
        $linkOk = $linkIn === '' || preg_match('#^shopeeid://#i', $linkIn) || (preg_match('#^https://#i', $linkIn) && filter_var($linkIn, FILTER_VALIDATE_URL) !== false);
        if (!$linkOk) {
            $shopeeMsg = '<p class="err">Link de aplicativo da Shopee inválido: use o link de aplicativo completo começando com https:// (ex.: link curto da Shopee) ou shopeeid:// (ou deixe vazio pra desligar a estratégia). Nada foi salvo.</p>';
        } elseif ($hoursIn < 1 || $hoursIn > 8760) {
            $shopeeMsg = '<p class="err">Validade do cookie inválida: use de 1 a 8760 horas (padrão 24). Nada foi salvo.</p>';
        } else {
            setting_set('shopee_passage_enabled', isset($_POST['shopee_passage_enabled']) ? '1' : '0');
            setting_set('shopee_app_link', $linkIn);
            setting_set('shopee_affiliate_link', $linkIn);
            setting_set('shopee_cookie_hours', (string)$hoursIn);
            header('Location: ?p=admin&aba=shopee&shopee=ok');
            exit;
        }
    }
    if (($_GET['shopee'] ?? '') === 'ok') $shopeeMsg = '<p class="ok">Estratégia Shopee salva! O botão Entrar já está usando a configuração nova.</p>';
    // Pedido nº 121: salvar o INTERVALO do dia gratis (mesmo link).
    $freeCooldownMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_free_cooldown'])) {
        if (!admin_csrf_ok()) {
            $freeCooldownMsg = '<p class="err">Sessão vencida (CSRF). Recarregue a página e tente de novo. Nada foi salvo.</p>';
        } else {
            $cdIn = (int)($_POST['free_cooldown_days'] ?? 0);
            if ($cdIn < 1 || $cdIn > 365) {
                $freeCooldownMsg = '<p class="err">Intervalo inválido: use de 1 a 365 dias. Nada foi salvo.</p>';
            } else {
                setting_set('free_cooldown_days', (string)$cdIn);
                header('Location: ?p=admin&aba=gerais&free_cooldown=ok');
                exit;
            }
        }
    }
    if (($_GET['free_cooldown'] ?? '') === 'ok') $freeCooldownMsg = '<p class="ok">Intervalo salvo! O site já está usando o novo intervalo no cálculo e na caixinha do mesmo link.</p>';
    // Pedido nº 125: salvar os minutos do premio de afiliado.
    $affMsg125 = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_affiliate_reward'])) {
        if (!admin_csrf_ok()) { $affMsg125 = '<p class="err">Sessão vencida (CSRF). Nada foi salvo.</p>'; }
        else { $h245 = (int)($_POST['affiliate_reward_hours245'] ?? 0); if ($h245 < 1 || $h245 > 48) { $affMsg125 = '<p class="err">Horas inválidas: use de 1 a 48 impulsos de 1h. Nada foi salvo.</p>'; } else { setting_set('affiliate_reward_hours245', (string)$h245); header('Location: ?p=admin&aba=afiliados&aff=ok'); exit; } }
    }
    if (($_GET['aff'] ?? '') === 'ok') $affMsg125 = '<p class="ok">Prêmio salvo! A página Compartilhe e ganhe já mostra o novo valor.</p>';
    // Pedido nº 25: salvar os planos configuraveis (preco, duracao, ativo).
    $planMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_plans']) && !admin_csrf_ok()) {
        $planMsg = '<p class="err">Sessão vencida (CSRF). Recarregue a página e tente de novo. Nada foi salvo.</p>';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_plans'])) {
        $cfgIn = plans_config();
        $errs = [];
        $seenDays = [];
        foreach (['plan1', 'plan2', 'plan3'] as $i => $k) {
            $d = (int)($_POST[$k . '_days'] ?? 0);
            $pr = parse_brl_price((string)($_POST[$k . '_price'] ?? ''));
            if ($d < 2 || $d > 365) $errs[] = 'Plano ' . ($i + 1) . ': duração precisa ser de 2 a 365 dias.';
            if (isset($seenDays[$d])) $errs[] = 'Dois planos com a mesma duração (' . $d . ' dias) — use durações diferentes.';
            $seenDays[$d] = true;
            if ($pr === null) $errs[] = 'Plano ' . ($i + 1) . ': preço inválido (use por exemplo 12,90).';
            $cfgIn[$k]['days'] = $d;
            if ($pr !== null) $cfgIn[$k]['price'] = $pr;
            $cfgIn[$k]['active'] = isset($_POST[$k . '_active']) ? 1 : 0;
        }
        $eh = (int)($_POST['express_hours'] ?? 0);
        $ep = parse_brl_price((string)($_POST['express_price'] ?? ''));
        if ($eh < 1 || $eh > 720) $errs[] = 'Impulso 24h: duração precisa ser de 1 a 720 horas.';
        if ($ep === null) $errs[] = 'Impulso 24h: preço inválido (use por exemplo 3,90).';
        $cfgIn['express']['hours'] = $eh;
        if ($ep !== null) $cfgIn['express']['price'] = $ep;
        $cfgIn['express']['active'] = isset($_POST['express_active']) ? 1 : 0;
        if (!$errs) {
            save_plans_config($cfgIn);
            header('Location: ?p=admin&aba=planos&planos=ok');
            exit;
        }
        $planMsg = '<p class="err">' . e(implode(' ', $errs)) . ' Nada foi salvo.</p>';
    }
    // Pedido nº 239: salvar o MOTOR DE PRECO UNICO dos impulsos
    // (valor-mestre das 12h + pacotes por quantidade e desconto %).
    $impMsg239 = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_impulses239'])) {
        if (!admin_csrf_ok()) {
            $impMsg239 = '<p class="err">Sessão vencida (CSRF). Nada foi salvo.</p>';
        } else {
            $errs239 = [];
            $master239in = parse_brl_price((string)($_POST['impulse_master_price'] ?? ''));
            if ($master239in === null) $errs239[] = 'Valor-mestre (preço das 12h) inválido (use por exemplo 2,90).';
            $packs239 = [];
            $seenQty239 = [];
            foreach (['pack1', 'pack2', 'pack3'] as $i239 => $k239) {
                $q239 = (int)($_POST['impulse_' . $k239 . '_qty'] ?? 0);
                $draw239 = trim(str_replace('%', '', (string)($_POST['impulse_' . $k239 . '_discount'] ?? '')));
                $d239 = is_numeric(str_replace(',', '.', $draw239)) ? (float)str_replace(',', '.', $draw239) : -1.0;
                if ($q239 < 1 || $q239 > 999) $errs239[] = 'Pacote ' . ($i239 + 1) . ': quantidade precisa ser de 1 a 999 impulsos.';
                if (isset($seenQty239[$q239])) $errs239[] = 'Dois pacotes com a mesma quantidade (' . $q239 . ' impulsos) — use quantidades diferentes.';
                $seenQty239[$q239] = true;
                if ($d239 < 0 || $d239 > 90) $errs239[] = 'Pacote ' . ($i239 + 1) . ': desconto precisa ser de 0% a 90%.';
                $packs239[$k239] = ['qty' => $q239, 'discount' => $d239, 'active' => isset($_POST['impulse_' . $k239 . '_active']) ? 1 : 0];
            }
            if (!$errs239) {
                save_impulse_config((float)$master239in, $packs239);
                header('Location: ?p=admin&aba=planos&planos=ok');
                exit;
            }
            $impMsg239 = '<p class="err">' . e(implode(' ', $errs239)) . ' Nada foi salvo.</p>';
        }
    }
    // Pedido nº 32: gerenciar os BANNERS do carrossel da pagina inicial
    // (enviar novo, trocar a imagem, editar, apagar e definir a ordem).
    // Salvou aqui, a inicial muda na hora (home le os banners a cada visita).
    $bannerMsg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['banner_add']) || isset($_POST['banner_edit']) || isset($_POST['banner_delete']) || isset($_POST['banner_move']))) {
        if (!admin_csrf_ok()) $bannerMsg = '<p class="err">Sessão vencida. Recarregue a página e tente de novo.</p>';
        elseif (isset($_POST['banner_add'])) {
            $link = banner_valid_link((string)($_POST['banner_link'] ?? ''));
            if ($link === null) $bannerMsg = '<p class="err">Link do banner inválido: use um endereço completo começando com https:// (ou deixe o link vazio). Nada foi salvo.</p>';
            elseif (empty($_FILES['banner_image']['name'])) $bannerMsg = '<p class="err">Escolha a imagem do banner pra adicionar. Nada foi salvo.</p>';
            else {
                $up = process_image_upload($_FILES['banner_image'], 'homebanner');
                if (!$up['ok']) $bannerMsg = '<p class="err">' . e($up['error']) . ' Nada foi salvo.</p>';
                else {
                    $ordIn = trim((string)($_POST['banner_order'] ?? ''));
                    if ($ordIn !== '' && is_numeric($ordIn)) $ord = (int)$ordIn;
                    else { $ord = (int)(db()->query("SELECT COALESCE(MAX(sort_order),0) FROM home_banners")->fetchColumn() ?? 0) + 10; }
                    db()->prepare("INSERT INTO home_banners (image_url, link_url, title, sort_order, is_active) VALUES (?,?,?,?,?)")
                        ->execute([$up['path'], $link, mb_substr(trim((string)($_POST['banner_title'] ?? '')), 0, 120), $ord, isset($_POST['banner_active']) ? 1 : 0]);
                    header('Location: ?p=admin&aba=banners&banners=ok'); exit;
                }
            }
        } elseif (isset($_POST['banner_edit'])) {
            $bid = (int)($_POST['banner_id'] ?? 0);
            $stB = db()->prepare("SELECT * FROM home_banners WHERE id=?"); $stB->execute([$bid]);
            $brow = $stB->fetch(PDO::FETCH_ASSOC);
            $link = banner_valid_link((string)($_POST['banner_link'] ?? ''));
            if (!$brow) $bannerMsg = '<p class="err">Banner não encontrado. Nada foi salvo.</p>';
            elseif ($link === null) $bannerMsg = '<p class="err">Link do banner inválido: use um endereço completo começando com https:// (ou deixe o link vazio). Nada foi salvo.</p>';
            else {
                $imgPath = (string)$brow['image_url'];
                if (!empty($_FILES['banner_image']['name'])) {
                    $up = process_image_upload($_FILES['banner_image'], 'homebanner');
                    if (!$up['ok']) $bannerMsg = '<p class="err">' . e($up['error']) . ' Nada foi salvo.</p>';
                    else { banner_delete_file($imgPath); $imgPath = $up['path']; }
                }
                if ($bannerMsg === '') {
                    $ordIn = trim((string)($_POST['banner_order'] ?? ''));
                    $ord = ($ordIn !== '' && is_numeric($ordIn)) ? (int)$ordIn : (int)$brow['sort_order'];
                    db()->prepare("UPDATE home_banners SET image_url=?, link_url=?, title=?, sort_order=?, is_active=? WHERE id=?")
                        ->execute([$imgPath, $link, mb_substr(trim((string)($_POST['banner_title'] ?? '')), 0, 120), $ord, isset($_POST['banner_active']) ? 1 : 0, $bid]);
                    header('Location: ?p=admin&aba=banners&banners=ok'); exit;
                }
            }
        } elseif (isset($_POST['banner_delete'])) {
            $bid = (int)($_POST['banner_id'] ?? 0);
            $stB = db()->prepare("SELECT * FROM home_banners WHERE id=?"); $stB->execute([$bid]);
            $brow = $stB->fetch(PDO::FETCH_ASSOC);
            if ($brow) {
                db()->prepare("DELETE FROM home_banners WHERE id=?")->execute([$bid]);
                banner_delete_file((string)$brow['image_url']);
            }
            header('Location: ?p=admin&aba=banners&banners=ok'); exit;
        } elseif (isset($_POST['banner_move'])) {
            $bid = (int)($_POST['banner_id'] ?? 0);
            $dir = (($_POST['banner_move'] ?? '') === 'up') ? -1 : 1;
            $allB = home_banners(false);
            $pos = null;
            foreach ($allB as $i => $b) if ((int)$b['id'] === $bid) { $pos = $i; break; }
            if ($pos !== null) {
                $swap = $pos + $dir;
                if ($swap >= 0 && $swap < count($allB)) {
                    $tmp = $allB[$pos]; $allB[$pos] = $allB[$swap]; $allB[$swap] = $tmp;
                    $upd = db()->prepare("UPDATE home_banners SET sort_order=? WHERE id=?");
                    foreach ($allB as $i => $b) $upd->execute([($i + 1) * 10, (int)$b['id']]);
                }
            }
            header('Location: ?p=admin&aba=banners&banners=ok'); exit;
        }
    }
    if (($_GET['banners'] ?? '') === 'ok') $bannerMsg = '<p class="ok">Banners salvos! A página inicial já está mostrando a mudança.</p>';
    if (($_GET['planos'] ?? '') === 'ok') $planMsg = '<p class="ok">Planos salvos! O site inteiro (páginas, painel do anunciante, ofertas e checkout do Mercado Pago) já está usando os valores novos.</p>';

    // ===== Pedido nº 76: acoes de moderacao (Grupos/Denuncias/Antifraude) =====
    // Todas com CSRF, atras da mesma porta dono+senha. Reusa as funcoes
    // existentes (revalidate_group_link/probe) e os mesmos status do banco.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_group_action'])) {
        $retA = in_array((string)($_POST['return_aba'] ?? ''), ['grupos','antifraude','denuncias'], true) ? (string)$_POST['return_aba'] : 'grupos';
        if (!admin_csrf_ok()) { header('Location: ?p=admin&aba=' . $retA . '&erro=csrf'); exit; }
        $gidA = (int)($_POST['group_id'] ?? 0);
        $actA = (string)$_POST['admin_group_action'];
        $stGA = db()->prepare("SELECT * FROM groups_whats WHERE id=?"); $stGA->execute([$gidA]); $gA = $stGA->fetch(PDO::FETCH_ASSOC);
        if ($gA) {
            if ($actA === 'revalidate') { revalidate_group_link($gA); }
            elseif ($actA === 'block') { db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE id=?")->execute(['Bloqueado pelo dono no admin (nº 76)', $gidA]); }
            elseif ($actA === 'send_review') {
                // Pedido nº 138: MANDAR PRA REAVALIAÇÃO — o grupo sai do ar
                // e volta pra fila de pendentes da Antifraude, marcado com
                // o motivo, pra o dono analisar de novo como um cadastro novo.
                try { db()->prepare("UPDATE groups_whats SET status='pending', block_reason='', review_note=? WHERE id=?")->execute(['Enviado pra reavaliação pelo dono no admin em ' . date('d/m/Y H:i') . ' (nº 138)', $gidA]); }
                catch (Throwable $e) { db()->prepare("UPDATE groups_whats SET status='pending', block_reason='' WHERE id=?")->execute([$gidA]); }
            }
            elseif ($actA === 'block_owner') {
                // Pedido nº 138: BLOQUEAR O DONO — o anunciante fica banido
                // (users.banned=1: sem login, sem painel e sem anunciar de
                // novo) e TODOS os grupos dele saem do ar. Nunca banir a
                // propria conta do dono do site nem grupo sem dono (garimpado).
                $ownerId138 = (int)($gA['user_id'] ?? 0);
                if ($ownerId138 > 0) {
                    $stOwn138 = db()->prepare("SELECT email FROM users WHERE id=?"); $stOwn138->execute([$ownerId138]);
                    $ownEmail138 = (string)($stOwn138->fetchColumn() ?: '');
                    if ($ownEmail138 === '' || mb_strtolower($ownEmail138) !== mb_strtolower(admin_email())) {
                        try { db()->prepare("UPDATE users SET banned=1 WHERE id=?")->execute([$ownerId138]); } catch (Throwable $e) {}
                        db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE user_id=?")->execute(['Dono bloqueado pelo dono do site no admin (nº 138): anunciante impedido de anunciar de novo.', $ownerId138]);
                    }
                }
            }
            elseif ($actA === 'approve') {
                // Pedido nº 230: LIBERAR de ponta a ponta, sem falha muda.
                // (a) Duplicado IGUAL ja no ar: NAO publica o segundo (era
                // o caso FIGURINHAS INFINITA, nº 146) e AVISA na tela,
                // nomeando o grupo que ja esta publicado. O grupo segue
                // bloqueado ate o dono bloquear/excluir o que esta no ar.
                $dup230 = approved_duplicate_for_230($gA);
                if ($dup230) {
                    $_SESSION['admin_flash_230'] = ['err', 'NÃO foi liberado: já existe um grupo igual publicado no site — "' . (string)$dup230['name'] . '" (grupo nº ' . (int)$dup230['id'] . '). O grupo "' . (string)$gA['name'] . '" continua na lista de bloqueados pra não duplicar no site. Se quiser publicar ESTE no lugar, bloqueie ou exclua primeiro o que já está no ar e depois clique em Liberar de novo.'];
                    header('Location: ?p=admin&aba=' . $retA . '&erro=duplicado230'); exit;
                }
                // Pedido nº 113: liberar grupo fora da categoria adulta
                // tambem tira a marca de adulto (falso positivo).
                if ((string)($gA['category'] ?? '') !== 'Adulto 18+') { try { db()->prepare("UPDATE groups_whats SET is_adult=0 WHERE id=?")->execute([$gidA]); } catch (Throwable $e) {} }
                // Pedido nº 103: aprovar tambem limpa a marcacao de revisao.
                $feA = free_expires_ts($gA);
                if (($gA['source'] ?? '') !== 'garimpado' && !$feA && empty($gA['highlight_until'])) {
                    try { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='', review_note='', free_expires_at=? WHERE id=?")->execute([date('Y-m-d H:i:s', time()+86400), $gidA]); }
                    catch (Throwable $e) { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='', free_expires_at=? WHERE id=?")->execute([date('Y-m-d H:i:s', time()+86400), $gidA]); }
                } else {
                    try { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='', review_note='' WHERE id=?")->execute([$gidA]); }
                    catch (Throwable $e) { db()->prepare("UPDATE groups_whats SET status='approved', block_reason='' WHERE id=?")->execute([$gidA]); }
                }
                // Nº 230: marca a liberacao como decisao expressa do dono
                // (nenhuma rotina automatica desfaz) e CONFERE gravado.
                try { db()->prepare("UPDATE groups_whats SET released_by_owner_230=1 WHERE id=?")->execute([$gidA]); } catch (Throwable $e) {}
                $stChk230 = db()->prepare("SELECT status FROM groups_whats WHERE id=?"); $stChk230->execute([$gidA]);
                if ((string)($stChk230->fetchColumn() ?: '') !== 'approved') {
                    $_SESSION['admin_flash_230'] = ['err', 'NÃO foi liberado: o grupo "' . (string)$gA['name'] . '" continua bloqueado. Nada foi publicado — tente de novo; se repetir, ele precisa de correção no cadastro.'];
                    header('Location: ?p=admin&aba=' . $retA . '&erro=liberacao230'); exit;
                }
                affiliate_on_first_group((int)($gA['user_id'] ?? 0), $gidA); // nº 125: aprovacao manual tambem rende o premio
                $_SESSION['admin_flash_230'] = ['ok', 'Grupo "' . (string)$gA['name'] . '" liberado e PUBLICADO! Ele saiu da lista de bloqueados e já está no ar no site.'];
                header('Location: ?p=admin&aba=' . $retA . '&ok=liberado230'); exit;
            }
            elseif ($actA === 'clear_review') {
                // Pedido nº 103: revisao feita, grupo segue publicado, so a marcacao sai.
                try { db()->prepare("UPDATE groups_whats SET review_note='' WHERE id=?")->execute([$gidA]); } catch (Throwable $e) {}
            }
            elseif ($actA === 'keep_blocked') {
                // Pedido nº 113: dono decidiu MANTER bloqueado, sabendo.
                // Nada muda no status; so registra a decisao no motivo.
                try { db()->prepare("UPDATE groups_whats SET block_reason=? WHERE id=? AND status IN ('blocked','block')")->execute([trim((string)($gA['block_reason'] ?? '') . ' · Mantido bloqueado pelo dono em ' . date('d/m/Y H:i') . ' (nº 113)'), $gidA]); } catch (Throwable $e) {}
            }
            elseif ($actA === 'delete_group') {
                // Pedido nº 113: EXCLUIR definitivo — o formulario pede
                // confirmacao com o nome do grupo antes de chegar aqui.
                // Pedido nº 138: tambem limpa os registros ligados ao grupo
                // (notificacoes, votos de link, denuncias e estatisticas),
                // igual a exclusao que o proprio cliente faz no painel.
                foreach (['notifications', 'group_daily_stats', 'link_reports', 'reports'] as $tDel138) {
                    try { db()->prepare("DELETE FROM $tDel138 WHERE group_id=?")->execute([$gidA]); } catch (Throwable $e) { /* tabela opcional */ }
                }
                db()->prepare("DELETE FROM groups_whats WHERE id=?")->execute([$gidA]);
            }
            elseif ($actA === 'restore_blocked') {
                // Pedido nº 113: devolve o grupo pra LISTA da Antifraude
                // (bloqueados) pra o dono decidir de novo, sabendo.
                try { db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE id=?")->execute(['Devolvido pra Antifraude pelo dono pra decidir de novo (nº 113)', $gidA]); }
                catch (Throwable $e) { db()->prepare("UPDATE groups_whats SET status='blocked' WHERE id=?")->execute([$gidA]); }
            }
        }
        header('Location: ?p=admin&aba=' . $retA . '&ok=grupo'); exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_report_action'])) {
        if (!admin_csrf_ok()) { header('Location: ?p=admin&aba=denuncias&erro=csrf'); exit; }
        $ridA = (int)($_POST['report_id'] ?? 0);
        $actR = (string)$_POST['admin_report_action'];
        $stRA = db()->prepare("SELECT r.*, g.user_id AS owner_id FROM reports r LEFT JOIN groups_whats g ON g.id=r.group_id WHERE r.id=?"); $stRA->execute([$ridA]); $rA = $stRA->fetch(PDO::FETCH_ASSOC);
        if ($rA) {
            db()->prepare("UPDATE reports SET resolved_at=? WHERE id=? AND resolved_at IS NULL")->execute([date('Y-m-d H:i:s'), $ridA]);
            if ($actR === 'resolve_block_group' && !empty($rA['group_id'])) {
                db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE id=?")->execute(['Bloqueado pelo dono ao resolver denúncia (nº 76)', (int)$rA['group_id']]);
            } elseif ($actR === 'resolve_ban' && !empty($rA['owner_id'])) {
                db()->prepare("UPDATE groups_whats SET status='blocked', block_reason=? WHERE user_id=?")->execute(['Anunciante banido pelo dono ao resolver denúncia (nº 76)', (int)$rA['owner_id']]);
                try { db()->prepare("UPDATE users SET banned=1 WHERE id=?")->execute([(int)$rA['owner_id']]); } catch (Throwable $e) {}
            }
        }
        header('Location: ?p=admin&aba=denuncias&ok=denuncia'); exit;
    }
    // ===== Pedido nº 45: AREA ADMINISTRATIVA COMPLETA, em ABAS =====
    // Pedido nº 76: reorganizada nas 4 areas SaaS (mapa do nº 75, §7).
$abaAdmin = (string)($_GET['aba'] ?? 'visao');
    $validAbas76 = ['visao','analises','clientes','inscritos','grupos','categorias','denuncias','antifraude','planos','banners','pagamentos','email','shopee','gerais','integracoes','administradores','seguranca','afiliados'];
    if (!in_array($abaAdmin, $validAbas76, true)) $abaAdmin = 'visao';
    $nowStr = date('Y-m-d H:i:s');
    // Pedido nº 76 (G7): COUNT real (sem LIMIT) e consultas SO da area aberta.
    $blockedCount = (int)db()->query("SELECT COUNT(*) FROM groups_whats WHERE status='blocked'")->fetchColumn();
    $pendingCount = (int)db()->query("SELECT COUNT(*) FROM groups_whats WHERE status='pending'")->fetchColumn();
    $reportsCount = (int)db()->query("SELECT COUNT(*) FROM reports")->fetchColumn();
    $reportsOpenCount = $reportsCount;
    try { $reportsOpenCount = (int)db()->query("SELECT COUNT(*) FROM reports WHERE resolved_at IS NULL")->fetchColumn(); } catch (Throwable $e) {}
    // Pedido nº 122 (admin): o pontinho do sininho do admin e de denuncia
    // NOVA nao vista. Abrir a aba Denuncias (destino do sininho) marca as
    // atuais como vistas e o pontinho some na hora; denuncia nova (id
    // maior que o ultimo visto) faz o pontinho voltar. As denuncias
    // abertas continuam contadas nas abas — so o aviso do sino limpa.
    $adminSeen122 = 0;
    try { $adminSeen122 = (int)(setting_get('admin_reports_seen_max_id') ?? 0); } catch (Throwable $e) {}
    $adminMax122 = 0;
    try { $adminMax122 = (int)db()->query("SELECT COALESCE(MAX(id),0) FROM reports")->fetchColumn(); } catch (Throwable $e) {}
    if ($abaAdmin === 'denuncias' && $adminMax122 > $adminSeen122) {
        try { setting_set('admin_reports_seen_max_id', (string)$adminMax122); $adminSeen122 = $adminMax122; } catch (Throwable $e) {}
    }
    $adminBellNew122 = 0;
    try { $stBell122 = db()->prepare("SELECT COUNT(*) FROM reports WHERE resolved_at IS NULL AND id > ?"); $stBell122->execute([$adminSeen122]); $adminBellNew122 = (int)$stBell122->fetchColumn(); } catch (Throwable $e) { $adminBellNew122 = $reportsOpenCount; }
    $blocked = []; $pendingGroups = []; $reports = []; $pays = []; $active = []; $reviewGroups103 = []; $recentGroups113 = [];
    if (in_array($abaAdmin, ['antifraude'], true)) {
        // Pedido nº 113: cartao COMPLETO — quem e o cliente vem do JOIN.
        $joinU113 = "SELECT g.*, COALESCE(u.name,'') AS owner_name, COALESCE(u.email,'') AS owner_email FROM groups_whats g LEFT JOIN users u ON u.id=g.user_id";
        $blocked = db()->query("$joinU113 WHERE g.status='blocked' ORDER BY g.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        // Legado: a antifraude antiga gravava status 'block' (sem o 'ed').
        try { $blocked = array_merge($blocked, db()->query("$joinU113 WHERE g.status='block' ORDER BY g.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC)); } catch (Throwable $e) {}
        $pendingGroups = db()->query("$joinU113 WHERE g.status='pending' ORDER BY g.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        // Pedido nº 103: publicados com marcacao interna de revisao posterior.
        try { $reviewGroups103 = db()->query("$joinU113 WHERE g.status='approved' AND g.review_note IS NOT NULL AND g.review_note != '' ORDER BY g.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $reviewGroups103 = []; }
        // Pedido nº 113: RECENTES de todos os status — e aqui que o dono
        // encontra o grupo que SUMIU da lista num clique sem nome e
        // devolve ele pra fila da Antifraude pra decidir sabendo.
        try { $recentGroups113 = db()->query("$joinU113 ORDER BY g.created_at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $recentGroups113 = []; }
    }
    if ($abaAdmin === 'denuncias') {
        $repFilter = (string)($_GET['rf'] ?? 'abertas');
        $repWhere = $repFilter === 'resolvidas' ? "WHERE r.resolved_at IS NOT NULL" : ($repFilter === 'todas' ? "" : "WHERE r.resolved_at IS NULL");
        $reports = db()->query("SELECT r.*, g.name, g.user_id AS owner_id FROM reports r JOIN groups_whats g ON g.id=r.group_id $repWhere ORDER BY COALESCE(r.priority,0) DESC, r.created_at DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    }
    if (in_array($abaAdmin, ['visao','planos'], true)) {
        $pays = db()->query("SELECT p.*, COALESCE(g.name,'(grupo excluído pelo anunciante)') AS name FROM payments p LEFT JOIN groups_whats g ON g.id=p.group_id ORDER BY p.created_at DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $stA = db()->prepare("SELECT * FROM groups_whats WHERE highlight_until IS NOT NULL AND highlight_until > ? ORDER BY highlight_until");
        $stA->execute([$nowStr]); $active = $stA->fetchAll(PDO::FETCH_ASSOC);
    }
    $totals = db()->query("SELECT kind, SUM(total) t FROM analytics GROUP BY kind")->fetchAll(PDO::FETCH_KEY_PAIR);
    $revenue = (float)db()->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='approved'")->fetchColumn();
    $totalGroups = (int)db()->query("SELECT COUNT(*) FROM groups_whats")->fetchColumn();
    $totalClients = (int)db()->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $groupClicks = (int)db()->query("SELECT COALESCE(SUM(clicks),0) FROM groups_whats")->fetchColumn();
    $groupViews = (int)db()->query("SELECT COALESCE(SUM(views),0) FROM groups_whats")->fetchColumn();
    $groupImpressions = 0;
    try { $groupImpressions = (int)db()->query("SELECT COALESCE(SUM(impressions),0) FROM groups_whats")->fetchColumn(); } catch (Throwable $e) {}
    // Pedido nº 146: CONTA ABERTA em TODAS as abas do admin (antes o
    // "no ar" so era calculado na Visao Geral e contava ate grupo com
    // link quebrado, que nao aparece pro visitante). Mesma regra das
    // listas publicas: group_counts_open() em lib.php.
    $counts146 = group_counts_open();
    $onAir = $counts146['on_air'];
    $planLabel = function (array $g) use ($nowStr): array {
        if (!empty($g['highlight_until']) && strtotime((string)$g['highlight_until']) > time()) {
            $stP = db()->prepare("SELECT plan_days, plan_hours FROM payments WHERE group_id=? AND status='approved' ORDER BY id DESC LIMIT 1");
            $stP->execute([(int)$g['id']]); $pay = $stP->fetch(PDO::FETCH_ASSOC);
            $lbl = 'Destaque pago';
            if ($pay) $lbl = is_express_days((int)$pay['plan_days']) ? ('Impulso ' . (int)($pay['plan_hours'] ?? express_hours()) . 'h Premium') : ((int)$pay['plan_days'] . ' dias');
            return [$lbl, 'Até ' . date('d/m/Y H:i', strtotime((string)$g['highlight_until']))];
        }
        if (($g['source'] ?? '') === 'garimpado') return ['Garimpado (fixo)', 'Sem vencimento'];
        $fe = free_expires_ts($g);
        if ($fe && $fe > time()) return ['Grátis 24h', 'Até ' . date('d/m/Y H:i', $fe)];
        return ['Sem plano ativo', $fe ? ('Venceu ' . date('d/m/Y H:i', $fe)) : '—'];
    };
    // Sidebar SaaS (nº 76): 4 areas do mapa §7. Rotas antigas seguem em aba=.
    $areas76 = [
        ['Visão Geral', [['visao','Visão Geral'],['analises','Análises']]],
        ['Operação', [['grupos','Grupos'],['clientes','Clientes'],['inscritos','Novos inscritos'],['categorias','Categorias'],['denuncias','Denúncias' . ($reportsOpenCount ? ' (' . $reportsOpenCount . ')' : '')],['antifraude','Antifraude' . (($blockedCount+$pendingCount) ? ' (' . ($blockedCount+$pendingCount) . ')' : '')]]],
        ['Comercial', [['planos','Planos'],['banners','Banners'],['pagamentos','Pagamentos'],['shopee','Shopee'],['afiliados','Afiliados']]],
        ['Configurações', [['email','E-mail'],['gerais','Gerais'],['integracoes','Integrações'],['administradores','Administradores'],['seguranca','Segurança']]],
    ];
    // Pedido nº 79: visual do admin igual à referência do dono (estrutura do nº 76 fica).
    $ico79 = function (string $k): string {
        $paths = [
            'home'=>'<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M9.5 21v-6h5v6"/>',
            'layers'=>'<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
            'chart'=>'<path d="M4 20V10"/><path d="M10 20V4"/><path d="M16 20v-7"/><path d="M22 20H2"/>',
            'gear'=>'<circle cx="12" cy="12" r="3.2"/><path d="M19 12a7 7 0 0 0-.14-1.4l2.1-1.63-2-3.46-2.48 1a7 7 0 0 0-2.42-1.4L13.66 2.6h-3.32l-.4 2.51a7 7 0 0 0-2.42 1.4l-2.48-1-2 3.46L5.14 10.6A7 7 0 0 0 5 12c0 .48.05.94.14 1.4L3.04 15.03l2 3.46 2.48-1a7 7 0 0 0 2.42 1.4l.4 2.51h3.32l.4-2.51a7 7 0 0 0 2.42-1.4l2.48 1 2-3.46-2.1-1.63c.09-.46.14-.92.14-1.4Z"/>',
            'users'=>'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.2 3.4-5 6.5-5s5.7 1.8 6.5 5"/><path d="M16 5a3.5 3.5 0 0 1 0 6.6M17.5 15.4c2 .6 3.5 2.1 4 4.6"/>',
            'eye'=>'<path d="M2 12s3.5-6.5 10-6.5S22 12 22 12s-3.5 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
            'cursor'=>'<path d="m4 3 7.5 18 2.2-7.7L21.5 11 4 3Z"/><path d="M13.7 13.3 20 6.5"/>',
            'user'=>'<circle cx="12" cy="8" r="4"/><path d="M4.5 20.5c1-3.8 4-5.7 7.5-5.7s6.5 1.9 7.5 5.7"/>',
            'wallet'=>'<path d="M3 7a2 2 0 0 1 2-2h13a1 1 0 0 1 1 1v2"/><path d="M3 7v11a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-8a1 1 0 0 0-1-1H5a2 2 0 0 1-2-2Z"/><circle cx="16.5" cy="14.5" r="1" fill="currentColor"/>',
            'star'=>'<path d="m12 3 2.7 5.6 6.1.8-4.5 4.3 1.1 6.1L12 16.9l-5.4 2.9 1.1-6.1L3.2 9.4l6.1-.8L12 3Z"/>',
            'shield'=>'<path d="M12 3 5 5.8v5.4c0 4.6 3 7.6 7 9.3 4-1.7 7-4.7 7-9.3V5.8L12 3Z"/><path d="m9 11.5 2.2 2.2L15.5 9.5"/>',
            'alert'=>'<path d="M12 3 2.5 20h19L12 3Z"/><path d="M12 10v4.5"/><circle cx="12" cy="17.2" r=".6" fill="currentColor"/>',
            'coins'=>'<circle cx="9" cy="9" r="6"/><path d="M14.5 5.2A6 6 0 1 1 9 15"/><path d="M15 3.5c2.8.6 5 2.8 5.6 5.6"/>',
            'bolt'=>'<path d="M13 2 4.5 13.5H11L9.8 22 19 10h-6.5L13 2Z"/>',
            'flag'=>'<path d="M5 21V4"/><path d="M5 4h13l-2.5 4L18 12H5"/>',
            'mail'=>'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
            'bag'=>'<path d="M5 8h14l-1.2 12.2a1.5 1.5 0 0 1-1.5 1.3H7.7a1.5 1.5 0 0 1-1.5-1.3L5 8Z"/><path d="M8.5 10V6.5a3.5 3.5 0 0 1 7 0V10"/>',
            'image'=>'<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.8"/><path d="m4 19 5.5-5.5 3 3L17 12l3 3"/>',
            'bell'=>'<path d="M6 9.5a6 6 0 0 1 12 0c0 4 1.5 5.5 1.5 5.5h-15S6 13.5 6 9.5Z"/><path d="M10 19a2.2 2.2 0 0 0 4 0"/>',
            'cal'=>'<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        ];
        return '<svg class="adm-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$k] ?? '') . '</svg>';
    };
    $areaIcons79 = ['home','layers','chart','gear'];
    $areaFirst79 = ['visao','grupos','planos','email'];
    $abaArea79 = 0;
    foreach ($areas76 as $ai79 => $ar79) { foreach ($ar79[1] as $tt79) { if ($tt79[0] === $abaAdmin) $abaArea79 = $ai79; } }
    if ($abaAdmin === 'analises') $abaArea79 = 0;
    $tabsHtml = '';
    foreach ($areas76 as $ai79 => $area76) {
        $tabsHtml .= '<a class="adm-area-btn' . ($abaArea79 === $ai79 ? ' on' : '') . '" href="?p=admin&aba=' . $areaFirst79[$ai79] . '">' . $ico79($areaIcons79[$ai79]) . '<span>' . e($area76[0]) . '</span></a>';
    }
    $subTabsHtml = '';
    foreach ($areas76[$abaArea79][1] as $t) $subTabsHtml .= '<a href="?p=admin&aba=' . $t[0] . '"' . ($abaAdmin === $t[0] || ($t[0]==='visao' && $abaAdmin==='analises') ? ' class="on"' : '') . '>' . e($t[1]) . '</a>';
    $okMsg76 = '';
    if (!empty($_SESSION['admin_flash_230']) && is_array($_SESSION['admin_flash_230'])) { $fl230 = $_SESSION['admin_flash_230']; unset($_SESSION['admin_flash_230']); $okMsg76 = '<p class="' . (($fl230[0] ?? '') === 'err' ? 'err' : 'ok') . '">' . e((string)($fl230[1] ?? '')) . '</p>'; }
    if (($_GET['ok'] ?? '') === 'grupo') $okMsg76 = '<p class="ok">Ação aplicada no grupo.</p>';
    if (($_GET['ok'] ?? '') === 'denuncia') $okMsg76 = '<p class="ok">Denúncia atualizada.</p>';
    if (($_GET['ok'] ?? '') === 'liberado230' && $okMsg76 === '') $okMsg76 = '<p class="ok">Grupo liberado e publicado! Ele saiu da lista de bloqueados e já está no ar.</p>';
    if (($_GET['erro'] ?? '') === 'csrf') $okMsg76 = '<p class="err">Sessão vencida (CSRF). Nada foi alterado.</p>';
    $h = '<section class="box admin-page"><style>.admin-page{max-width:860px;background:transparent;border:none;box-shadow:none;padding:6px 2px 10px}.adm-top{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:4px 2px 14px}.adm-brand{display:flex;align-items:center;line-height:0;flex:none;max-width:200px}.adm-brand img{height:46px!important;width:auto!important;max-height:46px!important;max-width:190px!important;object-fit:contain!important;display:block;aspect-ratio:auto!important}.adm-top-acts{display:flex;gap:10px;align-items:center}.adm-circle{position:relative;width:46px;height:46px;border-radius:50%;background:#eef7f0;color:#0a8f3c;display:grid;place-items:center;text-decoration:none;flex:none}.adm-circle .adm-ic{width:23px;height:23px}.adm-dot{position:absolute;top:9px;right:10px;width:9px;height:9px;border-radius:50%;background:#00a859;border:2px solid #eef7f0}.adm-title{font-size:1.72rem;letter-spacing:-.02em;line-height:1.15;margin:2px 0 4px;color:#101613}.adm-sub{color:#7a857d;font-size:.98rem;margin:0 0 18px}.adm-sub a{color:#0a8f3c;font-weight:600}.adm-areas{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:0 0 14px}.adm-area-btn{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:7px;background:#fff;border:1.5px solid #e3e9e4;border-radius:16px;padding:15px 4px 13px;text-decoration:none;color:#222b25;font-weight:700;font-size:.92rem;text-align:center;line-height:1.2;box-shadow:0 2px 8px rgba(16,40,24,.04)}.adm-area-btn .adm-ic{width:26px;height:26px;color:#222b25}.adm-area-btn.on{background:#00a859;border-color:#00a859;color:#fff;box-shadow:0 8px 20px rgba(0,168,89,.32)}.adm-area-btn.on .adm-ic{color:#fff}.adm-subnav{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 6px}.adm-subnav a{text-decoration:none;font-weight:700;color:#44564c;background:#fff;border:1.5px solid #e3e9e4;padding:8px 14px;border-radius:999px;font-size:.9rem}.adm-subnav a.on{background:#e6f7ec;color:#0a8f3c;border-color:#bfe8cd}.admin-main{min-width:0}.admin-main h2{font-size:1.22rem;letter-spacing:-.01em;color:#101613;margin:26px 0 12px;display:flex;align-items:center;gap:9px}.admin-main h2 .adm-ic{width:24px;height:24px;color:#00a859}.sec-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:26px 0 12px}.sec-head h2{margin:0}.per-pill{position:relative;flex:none}.per-pill summary{list-style:none;cursor:pointer;display:inline-flex;align-items:center;gap:7px;background:#fff;border:1.5px solid #e3e9e4;border-radius:999px;padding:8px 14px;font-weight:600;font-size:.88rem;color:#222b25}.per-pill summary::-webkit-details-marker{display:none}.per-pill summary .adm-ic{width:17px;height:17px}.per-pill .per-menu{position:absolute;right:0;top:calc(100% + 6px);background:#fff;border:1px solid #e3e9e4;border-radius:14px;box-shadow:0 14px 30px rgba(16,40,24,.14);padding:6px;z-index:30;min-width:170px}.per-pill .per-menu a{display:block;padding:8px 12px;border-radius:9px;text-decoration:none;color:#222b25;font-weight:600;font-size:.92rem}.per-pill .per-menu a.on{background:#e6f7ec;color:#0a8f3c}.stat-cards{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:0 0 4px}.stat-card{position:relative;overflow:hidden;display:block;background:#fff;border:1.5px solid #e7ede8;border-radius:18px;padding:16px 14px;text-align:left;box-shadow:0 2px 10px rgba(16,40,24,.04)}.stat-card:has(.sc-ico){display:flex;align-items:center;gap:13px}.stat-card>span:not(.sc-ico):not(.sc-wave){display:block;font-size:.9rem;color:#5b6b62;margin-top:3px;line-height:1.3}.stat-card .sc-ico{flex:none;width:52px;height:52px;border-radius:14px;background:#e6f7ec;color:#00a859;display:grid;place-items:center}.stat-card .sc-ico .adm-ic{width:27px;height:27px}.stat-card strong{display:block;font-size:1.85rem;line-height:1.05;color:#0a8f3c;letter-spacing:-.02em}.stat-card span.lbl{display:block;font-size:.9rem;color:#5b6b62;margin-top:3px;line-height:1.3}.stat-card .sc-wave{position:absolute;right:0;bottom:0;width:96px;height:38px;pointer-events:none;background:url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%20viewBox=%220%200%2096%2038%22%20preserveAspectRatio=%22none%22%3E%3Cpath%20d=%22M0%2038%20L0%2026%20C14%2012%2026%2030%2040%2020%20C54%2010%2064%2024%2078%2014%20C86%208%2092%2010%2096%206%20L96%2038%20Z%22%20fill=%22%23cdeed8%22%20fill-opacity=%220.55%22/%3E%3C/svg%3E") no-repeat bottom right;background-size:96px 38px}.admin-table{width:100%;border-collapse:collapse;font-size:.9rem}.admin-table th,.admin-table td{padding:8px 6px;border-bottom:1px solid #edf0ee;text-align:left;vertical-align:top}.admin-wrap{overflow-x:auto;max-width:100%}.client-card{border:1.5px solid #e7ede8;border-radius:16px;padding:14px;margin:12px 0;background:#fff}.client-card h3{margin:0 0 4px}.admin-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:10px 0}.admin-filters label{font-size:.85rem}.admin-filters input,.admin-filters select{max-width:220px}.mini-bars{display:flex;gap:3px;align-items:flex-end;height:90px;border:1.5px solid #e7ede8;border-radius:16px;padding:8px;background:#fff}.mini-bar{flex:1;min-width:10px;background:#00a859;border-radius:4px 4px 0 0}.quick-grid{display:flex;flex-wrap:wrap;gap:8px}.quick-grid a{border:1.5px solid #e3e9e4;background:#fff;border-radius:999px;padding:8px 14px;text-decoration:none;color:#0a8f3c;font-weight:700}.quick-cards{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:0 0 4px}.quick-cards a{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;background:#fff;border:1.5px solid #e7ede8;border-radius:16px;padding:16px 4px 13px;text-decoration:none;color:#222b25;font-weight:700;font-size:.9rem;text-align:center;box-shadow:0 2px 8px rgba(16,40,24,.04)}.quick-cards a .adm-ic{width:26px;height:26px;color:#00a859}.adm-ic{width:1.2em;height:1.2em;flex:none}@media(max-width:560px){.adm-areas{gap:8px}.adm-area-btn{font-size:.8rem;padding:13px 2px 11px;border-radius:14px}.adm-area-btn .adm-ic{width:23px;height:23px}.stat-cards{gap:10px}.stat-card{padding:13px 11px;gap:10px}.stat-card .sc-ico{width:44px;height:44px;border-radius:12px}.stat-card strong{font-size:1.5rem}.quick-cards{gap:8px}.quick-cards a{font-size:.82rem}} /* Pedido nº 88: icones do admin um pouco maiores */ .adm-area-btn .adm-ic{width:32px;height:32px} .adm-area-btn{padding:17px 4px 15px} .stat-card .sc-ico{width:60px;height:60px;border-radius:16px} .stat-card .sc-ico .adm-ic{width:33px;height:33px} .quick-cards a .adm-ic{width:32px;height:32px} .quick-cards a{padding:18px 4px 15px} .adm-circle{width:52px;height:52px} .adm-circle .adm-ic{width:27px;height:27px} .admin-main h2 .adm-ic{width:28px;height:28px} @media(max-width:560px){.adm-area-btn .adm-ic{width:28px;height:28px}.stat-card .sc-ico{width:50px;height:50px}.stat-card .sc-ico .adm-ic{width:29px;height:29px}.quick-cards a .adm-ic{width:28px;height:28px}}</style>'
        . '<div class="adm-top"><a class="adm-brand" href="?p=admin"><img class="adm-logo" src="' . e(site_base()) . '/assets/logo-achelinks-grupos-whatsapp.webp?v=153" alt="AcheLinks — Grupos WhatsApp" width="160" height="46" style="height:46px;width:auto;max-width:190px;display:block;object-fit:contain"></a><div class="adm-top-acts"><a class="adm-circle" href="?p=admin&aba=denuncias" aria-label="Denúncias">' . $ico79('bell') . ($adminBellNew122 ? '<span class="adm-dot"></span>' : '') . '</a><a class="adm-circle" href="?p=admin&aba=seguranca" aria-label="Perfil e segurança">' . $ico79('user') . '</a></div></div>'
        . '<h1 class="adm-title">Painel Administrativo</h1>'
        . '<p class="adm-sub">Gerencie e acompanhe tudo do AcheLinks Grupos WhatsApp · <a href="?p=admin&acao=sair">Encerrar acesso ao admin</a></p>'
        . '<nav class="adm-areas">' . $tabsHtml . '</nav>'
        . '<nav class="adm-subnav">' . $subTabsHtml . '</nav>'
        . '<div class="admin-main">' . $okMsg76 . $planMsg . $passMsg;
    if ($abaAdmin === 'visao') {
        // Pedido nº 80: Visão Geral ORGANIZADA, cada informação UMA vez.
        // Seletor de período único (a pílula abaixo); indicadores são do
        // período escolhido; o Resumo traz os totais. Listas e detalhes
        // completos ficam nas suas próprias abas e NÃO se repetem aqui:
        // destaques em Comercial > Planos, pagamentos e receita por dia em
        // Comercial > Pagamentos, gráficos e rankings em Análises (abaixo).
        $per76 = (string)($_GET['periodo'] ?? '30');
        if (!in_array($per76, ['hoje','7','30','90','tudo'], true)) $per76 = '30';
        $perLbl79 = ['hoje'=>'Hoje','7'=>'Últimos 7 dias','30'=>'Últimos 30 dias','90'=>'Últimos 90 dias','tudo'=>'Todo o período'][$per76];
        $days76 = $per76==='hoje'?1:($per76==='tudo'?3650:(int)$per76);
        $since76 = date('Y-m-d', time()-($days76-1)*86400);
        $stPer = db()->prepare("SELECT COALESCE(SUM(CASE WHEN kind='visit' THEN total ELSE 0 END),0) v, COALESCE(SUM(CASE WHEN kind='click' THEN total ELSE 0 END),0) c FROM analytics WHERE day>=?"); $stPer->execute([$since76]); $perRow=$stPer->fetch(PDO::FETCH_ASSOC);
        $perVis=(int)($perRow['v']??0); $perCli=(int)($perRow['c']??0); $perConv=$perVis>0?number_format(100*$perCli/$perVis,1,',','.').'%':'—';
        $stNewU=db()->prepare("SELECT COUNT(*) FROM users WHERE created_at>=?"); $stNewU->execute([$since76.' 00:00:00']); $newU=(int)$stNewU->fetchColumn();
        $stNewG=db()->prepare("SELECT COUNT(*) FROM groups_whats WHERE created_at>=?"); $stNewG->execute([$since76.' 00:00:00']); $newG=(int)$stNewG->fetchColumn();
        $card79 = function ($icon, $value, $label) use ($ico79) { return '<div class="stat-card"><span class="sc-ico">' . $ico79($icon) . '</span><div><strong>' . $value . '</strong><span class="lbl">' . $label . '</span></div><span class="sc-wave"></span></div>'; };
        $h .= '<div class="sec-head"><h2>' . $ico79('chart') . 'Principais indicadores</h2><details class="per-pill"><summary>' . $ico79('cal') . $perLbl79 . ' ▾</summary><div class="per-menu">'
            . '<a href="?p=admin&aba=visao&periodo=hoje">Hoje</a><a href="?p=admin&aba=visao&periodo=7">Últimos 7 dias</a><a href="?p=admin&aba=visao&periodo=30">Últimos 30 dias</a><a href="?p=admin&aba=visao&periodo=90">Últimos 90 dias</a><a href="?p=admin&aba=visao&periodo=tudo">Todo o período</a></div></details></div><div class="stat-cards">'
            . $card79('users', (string)$onAir, 'Grupos no ar')
            . $card79('eye', (string)$perVis, 'Visitas no período')
            . $card79('cursor', (string)$perCli, 'Cliques em Entrar no período')
            . $card79('user', (string)$totalClients, 'Clientes cadastrados')
            . $card79('bolt', (string)$newG, 'Novos grupos no período')
            . $card79('chart', $perConv, 'Conversão (cliques/visitas)')
            . '</div><p class="meta">Grupos — conta aberta (nº 146): ' . group_counts_open_text($counts146) . ' · Novos clientes no período: ' . $newU . '</p>'
            . '<h2>' . $ico79('coins') . 'Resumo financeiro e moderação</h2><div class="stat-cards">'
            . $card79('wallet', 'R$ ' . number_format($revenue, 2, ',', '.'), 'Recebido (Mercado Pago)')
            . $card79('star', (string)count($active), 'Destaques ativos')
            . $card79('shield', (string)$blockedCount, 'Bloqueados antifraude')
            . $card79('alert', (string)$reportsCount, 'Denúncias recebidas (' . $reportsOpenCount . ' aberta(s))')
            . '</div>'
            . '<p class="meta">Detalhes sem repetir: destaques e vencimentos em Comercial &gt; Planos · pagamentos e receita por dia em Comercial &gt; Pagamentos · gráficos, rankings e origens em Visão Geral &gt; Análises.</p>';
        $acts76=[];
        foreach(db()->query("SELECT name, created_at, 'grupo' t, status s FROM groups_whats ORDER BY created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $a76) $acts76[]=$a76['created_at'].'|Novo grupo: '.e($a76['name']).' ('.e($a76['s']).')';
        foreach(db()->query("SELECT name, created_at FROM users ORDER BY created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $a76) $acts76[]=$a76['created_at'].'|Novo cliente: '.e($a76['name']);
        foreach(db()->query("SELECT p.created_at, COALESCE(g.name,'(grupo)') n FROM payments p LEFT JOIN groups_whats g ON g.id=p.group_id WHERE p.status='approved' ORDER BY p.created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $a76) $acts76[]=$a76['created_at'].'|Pagamento aprovado: '.e($a76['n']);
        try { foreach(db()->query("SELECT r.created_at, g.name FROM reports r LEFT JOIN groups_whats g ON g.id=r.group_id ORDER BY r.created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC) as $a76) $acts76[]=$a76['created_at'].'|Nova denúncia: '.e((string)($a76['name']??'Grupo')); } catch(Throwable $e){}
        rsort($acts76);
        // Pedido nº 131 (item 2): bloco COMPACTO — contraido por padrao,
        // so a barrinha com o titulo + contagem aparece na Visao Geral;
        // o dono expande/contrai no toque (details/summary nativo, sem JS)
        // e a lista aberta rola dentro de uma caixinha de altura limitada.
        $actsCount131 = count(array_slice($acts76,0,15));
        $h .= '<details class="acts-compact"><summary><span class="acts-title">Atividades recentes</span><span class="acts-count">' . $actsCount131 . '</span><span class="acts-toggle">Expandir</span></summary><div class="acts-list">';
        foreach(array_slice($acts76,0,15) as $a76){ $pp=explode('|',$a76,2); $h .= '<p class="meta">' . e(date('d/m/Y H:i', strtotime($pp[0]))) . ' — ' . $pp[1] . '</p>'; }
        if(!$acts76) $h .= '<p class="meta">Nenhuma atividade ainda.</p>';
        $h .= '</div></details>';
        $h .= '<h2>' . $ico79('bolt') . 'Acessos rápidos</h2><div class="quick-cards">'
            . '<a href="?p=admin&aba=grupos">' . $ico79('users') . 'Grupos</a>'
            . '<a href="?p=admin&aba=clientes">' . $ico79('user') . 'Clientes</a>'
            . '<a href="?p=admin&aba=planos">' . $ico79('layers') . 'Planos</a>'
            . '<a href="?p=admin&aba=banners">' . $ico79('image') . 'Banners</a>'
            . '<a href="?p=admin&aba=denuncias">' . $ico79('flag') . 'Denúncias</a>'
            . '<a href="?p=admin&aba=email">' . $ico79('mail') . 'E-mail</a>'
            . '<a href="?p=admin&aba=shopee">' . $ico79('bag') . 'Shopee</a>'
            . '<a href="?p=admin&aba=analises">' . $ico79('chart') . 'Análises</a></div>';
        $h .= '<p class="meta">Trocar a senha do admin fica em Configurações &gt; Segurança.</p>';
    } elseif ($abaAdmin === 'analises') {
        // Pedido nº 57: ANALISES PROFUNDAS (complemento do nº 56, que ja tinha
        // totais + ranking por cliques ao vivo). Tudo abaixo vem de
        // admin_analytics() (lib.php): dados REAIS do proprio site, lidos do
        // banco na hora. Atualiza sozinho a cada 30s pelo ajax=stats, com
        // selo "atualizado as HH:MM". Origem/hora usam click_events (nº 57).
        $ana = admin_analytics();
        $daily30 = $ana['daily30'];
        $maxDay = 1; foreach ($daily30 as $d) $maxDay = max($maxDay, (int)$d['views'], (int)$d['clicks'], (int)$d['visits']);
        $pct = function ($v, $m) { return $m > 0 ? max(2, (int)round(100 * $v / $m)) : 0; };
        $chartHtml = function (array $days) use ($maxDay, $pct) {
            $h = '<div class="ana-chart" id="anaChart">';
            foreach ($days as $d) {
                $h .= '<div class="ana-col" title="' . e($d['day']) . ' — visitas ' . (int)$d['visits'] . ', visualizações ' . (int)$d['views'] . ', cliques ' . (int)$d['clicks'] . '">'
                    . '<div class="ana-bars"><span class="ana-bar ana-bar-views" style="height:' . $pct((int)$d['views'], $maxDay) . '%"></span><span class="ana-bar ana-bar-clicks" style="height:' . $pct((int)$d['clicks'], $maxDay) . '%"></span></div>'
                    . '<span class="ana-day">' . e($d['day']) . '</span></div>';
            }
            return $h . '</div>';
        };
        $h .= '<style>.ana-chart{display:flex;gap:3px;align-items:flex-end;height:170px;border:1px solid #edf0ee;border-radius:12px;padding:10px 8px 4px;background:#fbfdfb;overflow-x:auto}.ana-col{flex:1;min-width:22px;display:flex;flex-direction:column;align-items:center;gap:4px;height:100%;justify-content:flex-end}.ana-bars{display:flex;gap:2px;align-items:flex-end;height:120px}.ana-bar{display:block;width:9px;border-radius:4px 4px 0 0;min-height:2px}.ana-bar-views{background:#8be0a8}.ana-bar-clicks{background:#0a7a42}.ana-day{font-size:.62rem;color:#5b6b62;white-space:nowrap}.ana-legend{font-size:.85rem;color:#44564c}.ana-dot{display:inline-block;width:10px;height:10px;border-radius:3px;vertical-align:middle}.bar-track{background:#eef2ef;border-radius:999px;height:9px;min-width:70px}.bar-fill{background:#0a7a42;border-radius:999px;height:9px}.hour-chart{display:flex;gap:2px;align-items:flex-end;height:110px;border:1px solid #edf0ee;border-radius:12px;padding:10px 8px 4px;background:#fbfdfb}.hour-col{flex:1;display:flex;flex-direction:column;align-items:center;gap:3px;height:100%;justify-content:flex-end}.hour-bar{width:100%;max-width:18px;background:#00a859;border-radius:4px 4px 0 0;min-height:2px}.hour-lab{font-size:.6rem;color:#5b6b62}.src-box{border:1px solid #d7f2df;background:#f4faf6;border-radius:12px;padding:12px 14px;margin:10px 0}.src-box.host{border-color:#e2e8e5;background:#f7f8f7}</style>'
            . '<h2>Análises</h2>'
            . '<div class="src-box"><strong>Dados do site — tempo real</strong><br><span class="meta">Tudo nesta aba é medido pelo próprio AcheLinks Grupos WhatsApp (visitas, visualizações, cliques, cadastros, denúncias e links), gravado na hora em que acontece e relido do banco a cada atualização.</span></div>'
            . '<div class="src-box host"><strong>Dados da Hostinger — separados</strong><br><span class="meta">Visitas, origem de tráfego e desempenho medidos pelo painel da Hostinger NÃO ficam nesta aba: eles aparecem na área de Análises deste site na Central de Sites, lidos do painel da hospedagem. Aqui é só o movimento interno do site.</span></div>'
            . '<p class="meta" id="anaUpdated">atualizado às <strong>' . e($ana['updated_time']) . '</strong> (' . e($ana['updated_at']) . ') · atualiza sozinho a cada 30 segundos, sem recarregar a página. <button class="btn-ghost" type="button" id="anaRefresh">Atualizar agora</button></p>'
            . '<div class="stat-cards">'
            . '<div class="stat-card"><strong id="anaVisits">' . (int)($totals['visit'] ?? 0) . '</strong><span>Visitas ao site</span></div>'
            . '<div class="stat-card"><strong id="anaClicks">' . (int)($totals['click'] ?? 0) . '</strong><span>Cliques em Entrar</span></div>'
            . '<div class="stat-card"><strong id="anaViews">' . $groupViews . '</strong><span>Visualizações de grupos</span></div>'
            . '<div class="stat-card"><strong id="anaImpressions">' . $groupImpressions . '</strong><span>Impressões de cartões</span></div>'
            . '<div class="stat-card"><strong id="anaGroupClicks">' . $groupClicks . '</strong><span>Cliques somados dos grupos</span></div>'
            . '<div class="stat-card"><strong id="anaConv">' . $ana['totals']['conversion'] . '</strong><span>Cliques / visitas</span></div></div>'
            // (8) Pagos x gratuitos
            . '<h2>Destaques pagos x gratuitos</h2><div class="stat-cards" id="anaPaidFree">'
            . '<div class="stat-card"><strong>' . (int)$ana['paid_free']['paid']['groups'] . '</strong><span>Grupos pagos ativos (destaque)</span></div>'
            . '<div class="stat-card"><strong>' . number_format((int)$ana['paid_free']['paid']['clicks'], 0, ',', '.') . '</strong><span>Cliques dos pagos</span></div>'
            . '<div class="stat-card"><strong>' . (int)$ana['paid_free']['free']['groups'] . '</strong><span>Grupos gratuitos ativos</span></div>'
            . '<div class="stat-card"><strong>' . number_format((int)$ana['paid_free']['free']['clicks'], 0, ',', '.') . '</strong><span>Cliques dos gratuitos</span></div></div>'
            // (1) Grafico por dia 7/30
            . '<h2>Cliques e visualizações por dia</h2><p class="ana-legend"><span class="ana-dot" style="background:#8be0a8"></span> Visualizações de páginas de grupo &nbsp; <span class="ana-dot" style="background:#0a7a42"></span> Cliques em Entrar &nbsp; <button class="btn-ghost" type="button" id="anaDays7">7 dias</button> <button class="btn-ghost" type="button" id="anaDays30">30 dias</button></p>'
            . $chartHtml($daily30)
            . '<div class="admin-wrap"><table class="admin-table"><tr><th>Dia</th><th>Visitas</th><th>Visualizações</th><th>Cliques</th></tr><tbody id="anaDailyBody">';
        foreach (array_reverse($daily30) as $d) $h .= '<tr><td>' . e($d['day']) . '</td><td>' . (int)$d['visits'] . '</td><td>' . (int)$d['views'] . '</td><td>' . (int)$d['clicks'] . '</td></tr>';
        if (!$daily30) $h .= '<tr><td colspan="4">Nenhum dado ainda.</td></tr>';
        $h .= '</tbody></table></div>'
            // (2)+(3) Ranking por cliques com conversao
            . '<h2>Ranking de grupos por cliques</h2><p class="meta">Do mais clicado pro menos. Conversão = cliques ÷ visualizações da página do grupo.</p>'
            . '<div class="admin-wrap"><table class="admin-table"><tr><th>#</th><th>Grupo</th><th>Categoria</th><th>Cliques</th><th>Visualizações</th><th>Conversão</th></tr><tbody id="anaRankingBody">';
        $pos = 0; foreach ($ana['ranking_clicks'] as $g) { $pos++; $h .= '<tr><td>' . $pos . 'º</td><td><a href="' . e($g['detail_url']) . '"><strong>' . e($g['name']) . '</strong></a></td><td>' . e($g['category']) . '</td><td><strong>' . (int)$g['clicks'] . '</strong></td><td>' . (int)$g['views'] . '</td><td>' . number_format((float)$g['conversion'], 1, ',', '.') . '%</td></tr>'; }
        if (!$ana['ranking_clicks']) $h .= '<tr><td colspan="6">Nenhum grupo ainda.</td></tr>';
        $h .= '</tbody></table></div>'
            // (2) Ranking por visualizacoes
            . '<h2>Ranking de grupos por visualizações</h2><div class="admin-wrap"><table class="admin-table"><tr><th>#</th><th>Grupo</th><th>Categoria</th><th>Visualizações</th><th>Cliques</th><th>Conversão</th></tr><tbody id="anaRankingViewsBody">';
        $pos = 0; foreach ($ana['ranking_views'] as $g) { $pos++; $h .= '<tr><td>' . $pos . 'º</td><td><a href="' . e($g['detail_url']) . '"><strong>' . e($g['name']) . '</strong></a></td><td>' . e($g['category']) . '</td><td><strong>' . (int)$g['views'] . '</strong></td><td>' . (int)$g['clicks'] . '</td><td>' . number_format((float)$g['conversion'], 1, ',', '.') . '%</td></tr>'; }
        if (!$ana['ranking_views']) $h .= '<tr><td colspan="6">Nenhum grupo ainda.</td></tr>';
        $h .= '</tbody></table></div>'
            // (3) Conversao por grupo (ordenada por conversao, quem teve visualizacao)
            . '<h2>Conversão por grupo</h2><p class="meta">Quem transforma visualização em clique no Entrar. Só grupos com visualizações.</p><div class="admin-wrap"><table class="admin-table"><tr><th>Grupo</th><th>Visualizações</th><th>Cliques</th><th>Conversão</th><th></th></tr><tbody id="anaConvBody">';
        $convRows = array_values(array_filter($ana['ranking_views'], fn($g) => (int)$g['views'] > 0)); usort($convRows, fn($a, $b) => $b['conversion'] <=> $a['conversion']);
        foreach ($convRows as $g) $h .= '<tr><td><strong>' . e($g['name']) . '</strong></td><td>' . (int)$g['views'] . '</td><td>' . (int)$g['clicks'] . '</td><td><strong>' . number_format((float)$g['conversion'], 1, ',', '.') . '%</strong></td><td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, (float)$g['conversion']) . '%"></div></div></td></tr>';
        if (!$convRows) $h .= '<tr><td colspan="5">Nenhum grupo com visualizações ainda.</td></tr>';
        $h .= '</tbody></table></div>'
            // (4) Cliques por categoria
            . '<h2>Cliques por categoria</h2><div class="admin-wrap"><table class="admin-table"><tr><th>Categoria</th><th>Grupos</th><th>Cliques</th><th>Visualizações</th><th></th></tr><tbody id="anaCatBody">';
        $maxCat = 1; foreach ($ana['by_category'] as $c) $maxCat = max($maxCat, (int)$c['clicks']);
        foreach ($ana['by_category'] as $c) $h .= '<tr><td><strong>' . e($c['category']) . '</strong></td><td>' . (int)$c['groups'] . '</td><td><strong>' . (int)$c['clicks'] . '</strong></td><td>' . (int)$c['views'] . '</td><td><div class="bar-track"><div class="bar-fill" style="width:' . $pct((int)$c['clicks'], $maxCat) . '%"></div></div></td></tr>';
        if (!$ana['by_category']) $h .= '<tr><td colspan="5">Nenhuma categoria ainda.</td></tr>';
        $h .= '</tbody></table></div>'
            // (5) Origem do clique
            . '<h2>Origem dos cliques</h2><p class="meta">De onde o clique no Entrar partiu dentro do site. Contagem dos eventos de clique registrados a partir desta atualização (' . (int)$ana['click_events_total'] . ' evento(s) até agora); os totais históricos acima incluem os cliques anteriores, sem origem separada.</p><div class="admin-wrap"><table class="admin-table"><tr><th>Origem</th><th>Cliques</th><th></th></tr><tbody id="anaOriginBody">';
        $maxOr = 1; foreach ($ana['by_origin'] as $o) $maxOr = max($maxOr, (int)$o['clicks']);
        foreach ($ana['by_origin'] as $o) $h .= '<tr><td><strong>' . e($o['label']) . '</strong></td><td>' . (int)$o['clicks'] . '</td><td><div class="bar-track"><div class="bar-fill" style="width:' . $pct((int)$o['clicks'], $maxOr) . '%"></div></div></td></tr>';
        if (!$ana['by_origin']) $h .= '<tr><td colspan="3">Nenhum clique com origem registrada ainda — os próximos cliques já entram aqui.</td></tr>';
        $h .= '</tbody></table></div>'
            // (6) Horarios de pico
            . '<h2>Horários de pico (cliques por hora)</h2><div class="hour-chart" id="anaHourChart">';
        $maxH = max(1, max($ana['by_hour'] ?: [0]));
        for ($hr = 0; $hr < 24; $hr++) $h .= '<div class="hour-col" title="' . $hr . 'h — ' . (int)($ana['by_hour'][$hr] ?? 0) . ' clique(s)"><div class="hour-bar" style="height:' . $pct((int)($ana['by_hour'][$hr] ?? 0), $maxH) . '%"></div><span class="hour-lab">' . $hr . 'h</span></div>';
        $h .= '</div><p class="meta">Base: eventos de clique desta atualização em diante. Hora do servidor (horário do site).</p>'
            // (7) Novos grupos e clientes por dia
            . '<h2>Novos grupos e clientes por dia</h2><div class="admin-wrap"><table class="admin-table"><tr><th>Dia</th><th>Novos grupos</th><th>Novos clientes</th></tr><tbody id="anaGrowthBody">';
        foreach (array_reverse($ana['growth']) as $d) $h .= '<tr><td>' . e($d['day']) . '</td><td>' . (int)$d['groups'] . '</td><td>' . (int)$d['users'] . '</td></tr>';
        $h .= '</tbody></table></div>'
            // (9) Denuncias e links quebrados recentes
            . '<h2>Denúncias recentes</h2><div id="anaReports">';
        foreach ($ana['reports_recent'] as $r) $h .= '<p>' . (!empty($r['priority']) ? '<strong>[PRIORITÁRIA +18]</strong> ' : '') . '<strong>' . e((string)($r['name'] ?? 'Grupo')) . '</strong> — ' . e((string)$r['reason']) . ' · ' . e(date('d/m/Y H:i', strtotime((string)$r['created_at']))) . '</p>';
        if (!$ana['reports_recent']) $h .= '<p class="meta">Nenhuma denúncia.</p>';
        $h .= '</div><h2>Links quebrados recentes</h2><div id="anaBroken">';
        foreach ($ana['broken_recent'] as $b) $h .= '<p><strong>' . e((string)$b['name']) . '</strong> · ' . e((string)$b['category']) . ' · ' . (int)$b['broken_votes'] . ' aviso(s) de link quebrado' . (!empty($b['link_checked_at']) ? ' · verificado em ' . e(date('d/m/Y H:i', strtotime((string)$b['link_checked_at']))) : '') . '</p>';
        if (!$ana['broken_recent']) $h .= '<p class="meta">Nenhum link marcado como quebrado no momento.</p>';
        $h .= '</div><p class="meta">Desempenho financeiro: recebido pelo Mercado Pago R$ ' . number_format($revenue, 2, ',', '.') . ' (pagamentos aprovados). Detalhes na aba Planos e na Visão geral.</p>'
            . '<script>(function(){var DATA=null,DAYS=30;function fmt(n){return Number(n||0).toLocaleString("pt-BR");}function set(id,v){var el=document.getElementById(id);if(el)el.textContent=v;}function td(t,st){var c=document.createElement("td");if(st){var s=document.createElement("strong");s.textContent=t;c.appendChild(s);}else c.textContent=t;return c;}function barTd(v,m){var c=document.createElement("td");var tr=document.createElement("div");tr.className="bar-track";var f=document.createElement("div");f.className="bar-fill";f.style.width=(m>0?Math.max(2,Math.round(100*v/m)):0)+"%";tr.appendChild(f);c.appendChild(tr);return c;}function chart(days){var box=document.getElementById("anaChart");if(!box||!days)return;box.innerHTML="";var mx=1;days.forEach(function(d){mx=Math.max(mx,d.views,d.clicks,d.visits);});days.forEach(function(d){var col=document.createElement("div");col.className="ana-col";col.title=d.day+" — visitas "+d.visits+", visualizações "+d.views+", cliques "+d.clicks;var bars=document.createElement("div");bars.className="ana-bars";[["ana-bar-views",d.views],["ana-bar-clicks",d.clicks]].forEach(function(pr){var b=document.createElement("span");b.className="ana-bar "+pr[0];b.style.height=Math.max(2,Math.round(100*pr[1]/mx))+"%";bars.appendChild(b);});col.appendChild(bars);var lab=document.createElement("span");lab.className="ana-day";lab.textContent=d.day;col.appendChild(lab);box.appendChild(col);});}function render(d){if(!d||!d.ok)return;DATA=d;set("anaVisits",fmt(d.totals.visits));set("anaClicks",fmt(d.totals.clicks));set("anaViews",fmt(d.totals.group_views));set("anaImpressions",fmt(d.totals.group_impressions));set("anaGroupClicks",fmt(d.totals.group_clicks));set("anaConv",d.totals.conversion);var up=document.getElementById("anaUpdated");if(up){up.innerHTML="";up.appendChild(document.createTextNode("atualizado às "));var st=document.createElement("strong");st.textContent=d.updated_time;up.appendChild(st);up.appendChild(document.createTextNode(" ("+d.updated_at+") · atualiza sozinho a cada 30 segundos, sem recarregar a página. "));var b=document.createElement("button");b.className="btn-ghost";b.type="button";b.id="anaRefresh";b.textContent="Atualizar agora";b.addEventListener("click",refresh);up.appendChild(b);}var pf=document.getElementById("anaPaidFree");if(pf&&d.paid_free){pf.innerHTML="";[["Grupos pagos ativos (destaque)",d.paid_free.paid.groups],["Cliques dos pagos",d.paid_free.paid.clicks],["Grupos gratuitos ativos",d.paid_free.free.groups],["Cliques dos gratuitos",d.paid_free.free.clicks]].forEach(function(x){var dv=document.createElement("div");dv.className="stat-card";var s=document.createElement("strong");s.textContent=fmt(x[1]);var sp=document.createElement("span");sp.textContent=x[0];dv.appendChild(s);dv.appendChild(sp);pf.appendChild(dv);});}chart((d.daily30||d.daily).slice(-DAYS));var db=document.getElementById("anaDailyBody");if(db){db.innerHTML="";(d.daily30||[]).slice().reverse().forEach(function(x){var tr=document.createElement("tr");tr.appendChild(td(x.day));tr.appendChild(td(fmt(x.visits)));tr.appendChild(td(fmt(x.views)));tr.appendChild(td(fmt(x.clicks)));db.appendChild(tr);});}function rank(id,rows,byViews){var rb=document.getElementById(id);if(!rb)return;rb.innerHTML="";if(!rows.length)rb.innerHTML="<tr><td colspan=\"6\">Nenhum grupo ainda.</td></tr>";rows.forEach(function(g,i){var tr=document.createElement("tr");tr.appendChild(td((i+1)+"º"));var nc=document.createElement("td");var a=document.createElement("a");a.href=g.detail_url;var s=document.createElement("strong");s.textContent=g.name;a.appendChild(s);nc.appendChild(a);tr.appendChild(nc);tr.appendChild(td(g.category));if(byViews){tr.appendChild(td(fmt(g.views),true));tr.appendChild(td(fmt(g.clicks)));}else{tr.appendChild(td(fmt(g.clicks),true));tr.appendChild(td(fmt(g.views)));}tr.appendChild(td(String(g.conversion).replace(".",",")+"%"));rb.appendChild(tr);});}rank("anaRankingBody",d.ranking_clicks||d.ranking,false);rank("anaRankingViewsBody",d.ranking_views||[],true);var cb=document.getElementById("anaConvBody");if(cb){var rows=(d.ranking_views||[]).filter(function(g){return g.views>0;}).slice().sort(function(a,b){return b.conversion-a.conversion;});cb.innerHTML="";if(!rows.length)cb.innerHTML="<tr><td colspan=\"5\">Nenhum grupo com visualizações ainda.</td></tr>";rows.forEach(function(g){var tr=document.createElement("tr");tr.appendChild(td(g.name,true));tr.appendChild(td(fmt(g.views)));tr.appendChild(td(fmt(g.clicks)));tr.appendChild(td(String(g.conversion).replace(".",",")+"%",true));tr.appendChild(barTd(g.conversion,100));cb.appendChild(tr);});}var ct=document.getElementById("anaCatBody");if(ct&&d.by_category){var mx=1;d.by_category.forEach(function(c){mx=Math.max(mx,c.clicks);});ct.innerHTML="";d.by_category.forEach(function(c){var tr=document.createElement("tr");tr.appendChild(td(c.category,true));tr.appendChild(td(fmt(c.groups)));tr.appendChild(td(fmt(c.clicks),true));tr.appendChild(td(fmt(c.views)));tr.appendChild(barTd(c.clicks,mx));ct.appendChild(tr);});}var ob=document.getElementById("anaOriginBody");if(ob&&d.by_origin){var mx2=1;d.by_origin.forEach(function(o){mx2=Math.max(mx2,o.clicks);});ob.innerHTML="";if(!d.by_origin.length)ob.innerHTML="<tr><td colspan=\"3\">Nenhum clique com origem registrada ainda.</td></tr>";d.by_origin.forEach(function(o){var tr=document.createElement("tr");tr.appendChild(td(o.label,true));tr.appendChild(td(fmt(o.clicks)));tr.appendChild(barTd(o.clicks,mx2));ob.appendChild(tr);});}var hc=document.getElementById("anaHourChart");if(hc&&d.by_hour){var mx3=1;d.by_hour.forEach(function(v){mx3=Math.max(mx3,v);});hc.innerHTML="";d.by_hour.forEach(function(v,hr){var col=document.createElement("div");col.className="hour-col";col.title=hr+"h — "+v+" clique(s)";var bar=document.createElement("div");bar.className="hour-bar";bar.style.height=Math.max(2,Math.round(100*v/mx3))+"%";var lab=document.createElement("span");lab.className="hour-lab";lab.textContent=hr+"h";col.appendChild(bar);col.appendChild(lab);hc.appendChild(col);});}var gb=document.getElementById("anaGrowthBody");if(gb&&d.growth){gb.innerHTML="";d.growth.slice().reverse().forEach(function(x){var tr=document.createElement("tr");tr.appendChild(td(x.day));tr.appendChild(td(fmt(x.groups)));tr.appendChild(td(fmt(x.users)));gb.appendChild(tr);});}}function refresh(){fetch("?p=admin&aba=analises&ajax=stats",{cache:"no-store",credentials:"same-origin"}).then(function(r){return r.json();}).then(render).catch(function(){});}var btn=document.getElementById("anaRefresh");if(btn)btn.addEventListener("click",refresh);var b7=document.getElementById("anaDays7");if(b7)b7.addEventListener("click",function(){DAYS=7;if(DATA)chart((DATA.daily30||DATA.daily).slice(-7));});var b30=document.getElementById("anaDays30");if(b30)b30.addEventListener("click",function(){DAYS=30;if(DATA)chart(DATA.daily30||DATA.daily);});setInterval(refresh,30000);document.addEventListener("visibilitychange",function(){if(!document.hidden)refresh();});window.addEventListener("focus",refresh);})();</script>';
    } elseif ($abaAdmin === 'clientes') {
        // Nº 76 (G1/G2 leitura): busca, paginacao e detalhe de cliente.
        $qC = trim((string)($_GET['q'] ?? '')); $pgC = max(1,(int)($_GET['pg'] ?? 1)); $perC=20;
        $whereC=''; $parC=[];
        if($qC!==''){ $whereC="WHERE (name LIKE ? OR email LIKE ?)"; $parC=['%'.$qC.'%','%'.$qC.'%']; }
        $stCnt=db()->prepare("SELECT COUNT(*) FROM users $whereC"); $stCnt->execute($parC); $cntC=(int)$stCnt->fetchColumn();
        $stC2=db()->prepare("SELECT * FROM users $whereC ORDER BY created_at DESC LIMIT $perC OFFSET ".(($pgC-1)*$perC)); $stC2->execute($parC); $clients=$stC2->fetchAll(PDO::FETCH_ASSOC);
        $h .= '<h2>Clientes</h2><form class="admin-filters" method="get"><input type="hidden" name="p" value="admin"><input type="hidden" name="aba" value="clientes"><label>Buscar nome ou e-mail<input name="q" value="' . e($qC) . '"></label><button class="btn" type="submit">Buscar</button></form>'
            . '<p class="meta">' . $cntC . ' conta(s) encontrada(s) · página ' . $pgC . ' de ' . max(1,(int)ceil($cntC/$perC)) . ' · banido aparece marcado.</p>';
        if (!$clients) $h .= '<p class="meta">Nenhum cliente encontrado.</p>';
        // Pedido nº 225: 'Detalhe' vira BOTAO VERDE destacado e abre POP-UP
        // completo do cliente, em blocos: quanto INVESTIU (pagamentos
        // aprovados dele), entradas/cliques e visualizacoes dos grupos,
        // em quantos sites ele esta e QUAIS sites/grupos em cada um
        // (casando pela conta/e-mail), cadastro, cliques e destaques
        // ativos. Este site guarda os dados no banco dele; o bloco de
        // sites lista cada site com conta/grupos encontrados nesse
        // casamento — hoje, o site desta instalacao.
        $h .= '<style>'
            . '.btn-detalhe225{display:inline-block;background:#00a859!important;color:#fff!important;border:none;border-radius:10px;padding:8px 18px;font-weight:800;font-size:.9rem;cursor:pointer;box-shadow:0 2px 8px rgba(0,168,89,.35);text-decoration:none;vertical-align:middle;margin-left:6px}'
            . '.btn-detalhe225:hover{background:#008f4c!important}'
            . '.cli225-overlay{position:fixed;inset:0;background:rgba(10,25,16,.62);z-index:9999;display:none;align-items:flex-start;justify-content:center;overflow-y:auto;padding:18px 12px}'
            . '.cli225-overlay.open{display:flex}'
            . '.cli225-modal{background:#fff;color:#101613;border-radius:18px;max-width:760px;width:100%;padding:22px;margin:auto;box-shadow:0 18px 50px rgba(0,0,0,.35);text-align:left}'
            . '.cli225-head{display:flex;justify-content:space-between;gap:12px;align-items:flex-start;border-bottom:2px solid #e7f5ec;padding-bottom:12px;margin-bottom:14px}'
            . '.cli225-head h3{margin:0;font-size:1.25rem}.cli225-head p{margin:4px 0 0;color:#5c6f62;font-size:.9rem;word-break:break-all}'
            . '.cli225-x{flex:none;background:#eef6f1;border:1.5px solid #cfe3d6;color:#123528;border-radius:50%;width:38px;height:38px;font-size:1.15rem;font-weight:800;cursor:pointer}'
            . '.cli225-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:12px 0}'
            . '.cli225-stat{background:#f2fbf5;border:1.5px solid #d8ecdf;border-radius:14px;padding:12px}'
            . '.cli225-stat strong{display:block;font-size:1.25rem;color:#007a3d}.cli225-stat span{color:#5c6f62;font-size:.8rem;font-weight:700}'
            . '.cli225-block{background:#fff;border:1.5px solid #e7ede8;border-radius:14px;padding:14px;margin:12px 0}'
            . '.cli225-block h4{margin:0 0 10px;font-size:1rem;color:#0a3d24}'
            . '.cli225-group{border-top:1px solid #eef2ef;padding:9px 0}.cli225-group:first-of-type{border-top:none}'
            . '.cli225-group p{margin:3px 0;font-size:.88rem;color:#33443a}'
            . '.cli225-badge{display:inline-block;background:#fff7dd;border:1px solid #ecd27a;color:#7a5b00;border-radius:999px;padding:2px 9px;font-size:.75rem;font-weight:800}'
            . '.cli225-site{font-weight:800;color:#007a3d}'
            . '</style>';
        foreach ($clients as $c) {
            $stC = db()->prepare("SELECT * FROM groups_whats WHERE user_id=? ORDER BY created_at DESC");
            $stC->execute([(int)$c['id']]); $cGroups = $stC->fetchAll(PDO::FETCH_ASSOC);
            $cClicks = 0; $cViews = 0; $cImpressions = 0; $cHighlights = [];
            foreach ($cGroups as $cg) { $cClicks += (int)$cg['clicks']; $cViews += (int)($cg['views'] ?? 0); $cImpressions += (int)($cg['impressions'] ?? 0); if (!empty($cg['highlight_until']) && strtotime((string)$cg['highlight_until']) > time()) $cHighlights[] = $cg; }
            $cPays = []; $cInvested = 0.0;
            try { $stP225 = db()->prepare("SELECT p.*, COALESCE(g.name,'(grupo excluido)') AS group_name FROM payments p LEFT JOIN groups_whats g ON g.id=p.group_id WHERE p.user_id=? AND p.status='approved' ORDER BY p.id DESC"); $stP225->execute([(int)$c['id']]); $cPays = $stP225->fetchAll(PDO::FETCH_ASSOC); foreach ($cPays as $cp) $cInvested += (float)$cp['amount']; } catch (Throwable $e225) { $cPays = []; $cInvested = 0.0; }
            // Sites da familia onde esta conta (mesmo e-mail) tem presenca
            // neste banco: esta instalacao = AcheLinks Grupos WhatsApp.
            $sites225 = [['name' => 'AcheLinks Grupos WhatsApp', 'url' => 'https://gruposwhatsapp.achelinks.com.br/', 'groups' => $cGroups]];
            $cSites = count($sites225);
            $fmt225 = static fn(float $v): string => 'R$ ' . number_format($v, 2, ',', '.');
            $modal225 = '<div class="cli225-overlay" id="cli225-' . (int)$c['id'] . '" role="dialog" aria-modal="true" aria-label="Detalhe do cliente">'
                . '<div class="cli225-modal">'
                . '<div class="cli225-head"><div><h3>' . e((string)$c['name']) . (!empty($c['banned']) ? ' <strong>[BANIDO]</strong>' : '') . (!empty($c['is_admin']) ? ' <span class="meta">[is_admin]</span>' : '') . '</h3><p>' . e((string)$c['email']) . '</p></div><button type="button" class="cli225-x" data-cli225-close aria-label="Fechar">&times;</button></div>'
                . '<div class="cli225-grid">'
                . '<div class="cli225-stat"><strong>' . e($fmt225($cInvested)) . '</strong><span>Total investido (pagamentos aprovados)</span></div>'
                . '<div class="cli225-stat"><strong>' . $cClicks . '</strong><span>Entradas / cliques nos grupos</span></div>'
                . '<div class="cli225-stat"><strong>' . $cViews . '</strong><span>Visualizações dos grupos</span></div>'
                . '<div class="cli225-stat"><strong>' . $cImpressions . '</strong><span>Impressões dos grupos</span></div>'
                . '<div class="cli225-stat"><strong>' . count($cGroups) . '</strong><span>Grupo(s)</span></div>'
                . '<div class="cli225-stat"><strong>' . count($cHighlights) . '</strong><span>Destaque(s) ativo(s)</span></div>'
                . '<div class="cli225-stat"><strong>' . $cSites . '</strong><span>Site(s) com esta conta</span></div>'
                . '<div class="cli225-stat"><strong>' . count($cPays) . '</strong><span>Pagamento(s) aprovado(s)</span></div>'
                . '</div>'
                . '<div class="cli225-block"><h4>Conta</h4><p class="meta">Cadastro: ' . e(date('d/m/Y H:i', strtotime((string)$c['created_at']))) . ' · Conta nº ' . (int)$c['id'] . ' · E-mail: ' . e((string)$c['email']) . (!empty($c['banned']) ? ' · <strong>Banido</strong>' : '') . '</p></div>';
            $modal225 .= '<div class="cli225-block"><h4>Sites e grupos dele em cada site</h4>';
            foreach ($sites225 as $s225) {
                $modal225 .= '<p class="cli225-site">' . e((string)$s225['name']) . ' — ' . e((string)$s225['url']) . ' · ' . count($s225['groups']) . ' grupo(s)</p>';
                if (!$s225['groups']) $modal225 .= '<p class="meta">Conta neste site, sem grupo cadastrado.</p>';
                foreach ($s225['groups'] as $cg) { [$pl, $pv] = $planLabel($cg); $modal225 .= '<div class="cli225-group"><p><strong>' . e((string)$cg['name']) . '</strong> · ' . e((string)$cg['category']) . '</p><p>Status: ' . e((string)$cg['status']) . ' · Plano: <strong>' . e($pl) . '</strong> · ' . e($pv) . '</p><p>' . (int)$cg['clicks'] . ' entrada(s)/clique(s) · ' . (int)($cg['views'] ?? 0) . ' visualizações · Link: ' . e((string)($cg['link_status'] ?? 'unknown')) . ' · Cadastro: ' . e(date('d/m/Y H:i', strtotime((string)$cg['created_at']))) . ' · <a href="?p=admin&aba=grupos&grupo_id=' . (int)$cg['id'] . '">Ver grupo</a></p></div>'; }
            }
            $modal225 .= '</div>'
                . '<div class="cli225-block"><h4>Destaques ativos</h4>';
            if (!$cHighlights) $modal225 .= '<p class="meta">Nenhum destaque ativo no momento.</p>';
            foreach ($cHighlights as $cg) { [$pl, $pv] = $planLabel($cg); $modal225 .= '<p><span class="cli225-badge">DESTAQUE ATIVO</span> <strong>' . e((string)$cg['name']) . '</strong> · ' . e($pl) . ' · ' . e($pv) . '</p>'; }
            $modal225 .= '</div>'
                . '<div class="cli225-block"><h4>Investimento — pagamentos aprovados</h4>';
            if (!$cPays) $modal225 .= '<p class="meta">Nenhum pagamento aprovado até agora — total investido R$ 0,00.</p>';
            foreach ($cPays as $cp) { $when225 = !empty($cp['paid_at']) ? $cp['paid_at'] : $cp['created_at']; $modal225 .= '<p><strong>' . e($fmt225((float)$cp['amount'])) . '</strong> · ' . e((string)$cp['group_name']) . ' · Plano: ' . (int)$cp['plan_days'] . ' dia(s)' . (!empty($cp['plan_hours']) ? ' / ' . (int)$cp['plan_hours'] . 'h' : '') . ' · ' . e(date('d/m/Y H:i', strtotime((string)$when225))) . '</p>'; }
            $modal225 .= '<p class="meta">Total investido: <strong>' . e($fmt225($cInvested)) . '</strong></p></div>'
                . '<button type="button" class="btn-detalhe225" data-cli225-close>Fechar</button>'
                . '</div></div>';
            $h .= '<div class="client-card"><h3>' . e((string)$c['name']) . (!empty($c['banned']) ? ' <strong>[BANIDO]</strong>' : '') . (!empty($c['is_admin']) ? ' <span class="meta">[is_admin]</span>' : '') . '</h3>'
                . '<p class="meta">' . e((string)$c['email']) . ' · Cadastro: ' . e(date('d/m/Y H:i', strtotime((string)$c['created_at']))) . ' · ' . count($cGroups) . ' grupo(s) · ' . $cClicks . ' clique(s) · Investido: ' . e($fmt225($cInvested)) . ' <button type="button" class="btn-detalhe225" data-cli225-open="cli225-' . (int)$c['id'] . '">Detalhe</button></p>'
                . $modal225
                . '</div>';
        }
        $h .= '<script>(function(){function open(id){var m=document.getElementById(id);if(m){m.classList.add("open");document.body.style.overflow="hidden";}}function close(m){if(m){m.classList.remove("open");document.body.style.overflow="";}}document.querySelectorAll("[data-cli225-open]").forEach(function(b){b.addEventListener("click",function(){open(b.getAttribute("data-cli225-open"));});});document.querySelectorAll(".cli225-overlay").forEach(function(m){m.addEventListener("click",function(ev){if(ev.target===m)close(m);});m.querySelectorAll("[data-cli225-close]").forEach(function(b){b.addEventListener("click",function(){close(m);});});});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"){document.querySelectorAll(".cli225-overlay.open").forEach(close);}});})();</script>';
        if($pgC>1) $h .= '<a class="btn-ghost" href="?p=admin&aba=clientes&pg=' . ($pgC-1) . '&q=' . urlencode($qC) . '">← Anterior</a> ';
        if($pgC*$perC<$cntC) $h .= '<a class="btn-ghost" href="?p=admin&aba=clientes&pg=' . ($pgC+1) . '&q=' . urlencode($qC) . '">Próxima →</a>';
    } elseif ($abaAdmin === 'inscritos') {
        // Pedido nº 249: VIGIA DE NOVOS INSCRITOS — o dono acompanha aqui
        // cada pessoa nova que se inscreveu neste site desde que o vigia
        // ligou, com o estado de cada aviso: sininho da conta dele,
        // e-mail e a entrega externa da Central (conversa principal +
        // WhatsApp), que so confirma quando a Central acusa o recebimento
        // (ack). Abrir esta aba roda a varredura na hora (autocorrecao).
        try { signup_watch249_scan(200); } catch (Throwable $e249) {}
        $rows249 = [];
        try { $rows249 = signup_watch249_recent(100); } catch (Throwable $e249) { $rows249 = []; }
        $pend249 = 0; foreach ($rows249 as $r249) { if (($r249['external_status'] ?? '') === 'pending') $pend249++; }
        $base249 = '';
        try { $base249 = (string)(setting_get('signup_watch249_started_at') ?? ''); } catch (Throwable $e249) {}
        $h .= '<h2>' . $ico79('bell') . 'Novos inscritos — vigia da Central</h2>'
            . '<p class="meta">Vigia ligado' . ($base249 !== '' ? ' desde ' . e(date('d/m/Y H:i', strtotime($base249))) : '') . ' · ' . count($rows249) . ' inscrito(s) novo(s) detectado(s) neste site · ' . $pend249 . ' aguardando a confirmação da entrega externa (Central). Cada pessoa gera UM aviso só: sininho na sua conta + e-mail na hora do cadastro, e a entrega na conversa principal e no WhatsApp fica pendente aqui até a Central confirmar — se algo falhar, o cron tenta de novo sozinho e ninguém fica sem aviso. Clientes antigos (de antes do vigia) não entram na lista. O mesmo vigia vale pros outros sites da Central; site novo já nasce com ele.</p>';
        if (!$rows249) $h .= '<p class="meta">Nenhum inscrito novo desde que o vigia ligou. Quando alguém criar conta neste site, a pessoa aparece aqui na hora, com o aviso já disparado.</p>';
        foreach ($rows249 as $r249) {
            $canais249 = [];
            $canais249[] = !empty($r249['admin_notified']) ? 'Sininho: avisado' : 'Sininho: pendente';
            $canais249[] = !empty($r249['email_sent']) ? 'E-mail: enviado' : 'E-mail: pendente';
            $canais249[] = (($r249['external_status'] ?? '') === 'acked')
                ? 'Central (conversa + WhatsApp): confirmado' . (!empty($r249['external_acked_at']) ? ' em ' . e(date('d/m/Y H:i', strtotime((string)$r249['external_acked_at']))) : '')
                : 'Central (conversa + WhatsApp): aguardando confirmação';
            $h .= '<div class="client-card"><h3>' . e((string)$r249['name']) . '</h3>'
                . '<p class="meta">' . e((string)$r249['email']) . ' · Cadastro: ' . e((string)($r249['user_created_at'] ?? '') !== '' ? date('d/m/Y H:i', strtotime((string)$r249['user_created_at'])) : '—') . ' · ' . (int)$r249['groups_count'] . ' grupo(s) · Conta nº ' . (int)$r249['user_id'] . '</p>'
                . '<p class="meta">' . e(implode(' · ', $canais249)) . ((int)$r249['attempts'] > 1 ? ' · Tentativas de entrega: ' . (int)$r249['attempts'] : '') . '</p>'
                . (!empty($r249['last_error']) ? '<p class="meta">Último erro registrado: ' . e((string)$r249['last_error']) . '</p>' : '')
                . '</div>';
        }
    } elseif ($abaAdmin === 'grupos') {
        // Nº 76 (G1/G2): busca/filtros/ordenacao/paginacao/detalhe + acoes.
        $qG=trim((string)($_GET['q'] ?? '')); $fStatus=(string)($_GET['status'] ?? ''); $fCat=(string)($_GET['cat'] ?? ''); $fLink=(string)($_GET['link'] ?? '');
        $sortG=(string)($_GET['sort'] ?? 'recentes'); $pgG=max(1,(int)($_GET['pg'] ?? 1)); $perG=50; // nº 138: lista COMPACTA, 50 por pagina (mais grupos por tela)
        $orders=['recentes'=>'g.created_at DESC','cliques'=>'g.clicks DESC','vistas'=>'g.views DESC','nome'=>'g.name ASC'];
        if(!isset($orders[$sortG])) $sortG='recentes';
        $wG=[]; $parG=[];
        if($qG!==''){ $wG[]="(g.name LIKE ? OR u.name LIKE ? OR u.email LIKE ?)"; $parG=['%'.$qG.'%','%'.$qG.'%','%'.$qG.'%']; }
        if(in_array($fStatus,['approved','blocked','pending'],true)){ $wG[]="g.status=?"; $parG[]=$fStatus; }
        if($fCat!=='' && in_array($fCat,categories(),true)){ $wG[]="g.category=?"; $parG[]=$fCat; }
        if(in_array($fLink,['ok','broken','unknown'],true)){ $wG[]="COALESCE(g.link_status,'unknown')=?"; $parG[]=$fLink; }
        $whereG=$wG?('WHERE '.implode(' AND ',$wG)):'';
        $stCnt=db()->prepare("SELECT COUNT(*) FROM groups_whats g LEFT JOIN users u ON u.id=g.user_id $whereG"); $stCnt->execute($parG); $cntG=(int)$stCnt->fetchColumn();
        $stG2=db()->prepare("SELECT g.*, u.name AS owner_name, u.email AS owner_email FROM groups_whats g LEFT JOIN users u ON u.id=g.user_id $whereG ORDER BY {$orders[$sortG]} LIMIT $perG OFFSET ".(($pgG-1)*$perG)); $stG2->execute($parG); $allGroups=$stG2->fetchAll(PDO::FETCH_ASSOC);
        $catOpts='<option value="">Todas as categorias</option>'; foreach(categories() as $cc) $catOpts.='<option value="'.e($cc).'"'.($fCat===$cc?' selected':'').'>'.e($cc).'</option>';
        $h .= '<h2>Grupos</h2><p class="meta">Conta aberta (nº 146): ' . group_counts_open_text($counts146) . '</p><form class="admin-filters" method="get"><input type="hidden" name="p" value="admin"><input type="hidden" name="aba" value="grupos">'
            . '<label>Buscar<input name="q" value="' . e($qG) . '" placeholder="Grupo ou dono"></label>'
            . '<label>Status<select name="status"><option value="">Todos</option><option value="approved"'.($fStatus==='approved'?' selected':'').'>Aprovado</option><option value="blocked"'.($fStatus==='blocked'?' selected':'').'>Bloqueado</option><option value="pending"'.($fStatus==='pending'?' selected':'').'>Pendente</option></select></label>'
            . '<label>Categoria<select name="cat">' . $catOpts . '</select></label>'
            . '<label>Link<select name="link"><option value="">Todos</option><option value="ok"'.($fLink==='ok'?' selected':'').'>Funcionando</option><option value="broken"'.($fLink==='broken'?' selected':'').'>Quebrado</option><option value="unknown"'.($fLink==='unknown'?' selected':'').'>Desconhecido</option></select></label>'
            . '<label>Ordenar<select name="sort"><option value="recentes"'.($sortG==='recentes'?' selected':'').'>Mais recentes</option><option value="cliques"'.($sortG==='cliques'?' selected':'').'>Mais cliques</option><option value="vistas"'.($sortG==='vistas'?' selected':'').'>Mais vistas</option><option value="nome"'.($sortG==='nome'?' selected':'').'>Nome A-Z</option></select></label>'
            . '<button class="btn" type="submit">Filtrar</button></form>'
            . '<p class="meta">' . $cntG . ' grupo(s) · página ' . $pgG . ' de ' . max(1,(int)ceil($cntG/$perG)) . '</p>';
        $detG=(int)($_GET['grupo_id'] ?? 0);
        if($detG){
            $stD=db()->prepare("SELECT g.*, u.name AS owner_name, u.email AS owner_email FROM groups_whats g LEFT JOIN users u ON u.id=g.user_id WHERE g.id=?"); $stD->execute([$detG]); $dg=$stD->fetch(PDO::FETCH_ASSOC);
            if($dg){ [$pl,$pv]=$planLabel($dg); $h .= '<div class="client-card"><h3>Detalhe: ' . e($dg['name']) . '</h3><p class="meta">Dono: ' . e((string)($dg['owner_name']??'')) . ' (' . e((string)($dg['owner_email']??'')) . ') · Categoria: ' . e($dg['category']) . ' · Status: ' . e($dg['status']) . (!empty($dg['block_reason'])?' · Motivo: '.e($dg['block_reason']):'') . '</p>'
                . '<p>' . e((string)$dg['description']) . '</p>' . (!empty($dg['rules'])?'<p class="meta">Regras: '.e((string)$dg['rules']).'</p>':'')
                . '<p class="meta">Plano: <strong>' . e($pl) . '</strong> · ' . e($pv) . ' · Cliques ' . (int)$dg['clicks'] . ' · Vistas ' . (int)$dg['views'] . ' · Impressões ' . (int)($dg['impressions']??0) . ' · Link: ' . e((string)($dg['link_status']??'unknown')) . (!empty($dg['link_checked_at'])?' (verificado '.e(date('d/m/Y H:i',strtotime((string)$dg['link_checked_at']))).')':'') . ' · Cadastro: ' . e(date('d/m/Y H:i',strtotime((string)$dg['created_at']))) . (!empty($dg['city'])?' · '.e($dg['city']).'/'.e((string)($dg['state']??'')):'') . '</p>'
                . '<p class="meta">Convite: ' . e((string)$dg['invite_url']) . '</p></div>'; }
        }
        // Pedido nº 138: lista COMPACTA — uma linha enxuta por grupo (sem
        // cartoes/tabela gigante): foto pequena, nome + resumo numa linha
        // e as acoes claras em botoes pequenos: Detalhe, Revalidar,
        // Reavaliação, Bloquear, Bloquear dono e Excluir. Destrutivas
        // (Bloquear dono e Excluir) pedem confirmacao com o nome.
        $h .= '<style>'
            . '.ag138-list{background:#fff;border:1.5px solid #e7ede8;border-radius:14px;overflow:hidden}'
            . '.ag138-row{display:flex;align-items:center;gap:9px;padding:7px 10px;border-bottom:1px solid #eef2ef;font-size:.86rem;line-height:1.3}'
            . '.ag138-row:last-child{border-bottom:none}'
            . '.ag138-row:nth-child(even){background:#fafcfa}'
            . '.ag138-ph{flex:none;width:30px;height:30px;border-radius:50%;object-fit:cover;background:#e9fbf0}'
            . '.ag138-main{flex:1;min-width:0}'
            . '.ag138-name{font-weight:800;color:#101613;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
            . '.ag138-sub{color:#6b7a6f;font-size:.76rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
            . '.ag138-acts{flex:none;display:flex;flex-wrap:wrap;gap:4px;justify-content:flex-end;max-width:46%}'
            . '.ag138-acts form{display:inline;margin:0}'
            . '.ag138-btn{display:inline-block;background:#fff;color:#123528;border:1.2px solid #b9cdc0;border-radius:8px;padding:4px 8px;cursor:pointer;font-weight:700;font-size:.74rem;line-height:1.2;text-decoration:none}'
            . '.ag138-btn-danger{color:#b3261e;border-color:#e5b4b0}'
            . '.ag138-btn-warn{color:#8a6100;border-color:#e8d29a;background:#fffaf0}'
            . '@media(max-width:640px){.ag138-row{flex-wrap:wrap}.ag138-acts{max-width:100%}}'
            . '</style>'
            . '<p class="meta">Lista compacta (nº 138): <strong>Reavaliação</strong> devolve o grupo pra fila da Antifraude · <strong>Bloquear dono</strong> impede o anunciante de anunciar de novo e tira todos os grupos dele do ar · <strong>Excluir</strong> apaga o grupo de vez. As duas últimas pedem confirmação.</p>'
            . '<div class="ag138-list">';
        $form138 = function (array $g, string $action, string $label, string $cls, string $confirm = '') use ($csrfField): string {
            $ons = $confirm !== '' ? ' onsubmit="return confirm(\'' . str_replace(['\\', "'"], ['\\\\', "\\'"], $confirm) . '\')"' : '';
            return '<form method="post" action="?p=admin&aba=grupos"' . $ons . '>' . $csrfField . '<input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input type="hidden" name="return_aba" value="grupos"><button class="ag138-btn ' . $cls . '" type="submit" name="admin_group_action" value="' . $action . '">' . $label . '</button></form>';
        };
        foreach ($allGroups as $g) { [$pl, $pv] = $planLabel($g);
            $ph138 = trim((string)($g['photo_url'] ?? ''));
            $phHtml138 = $ph138 !== '' ? '<img class="ag138-ph" src="' . e(str_starts_with($ph138, 'http') ? $ph138 : site_base() . '/' . ltrim($ph138, '/')) . '" alt="" width="30" height="30" loading="lazy">' : '<span class="ag138-ph" style="display:grid;place-items:center;font-weight:800;color:#0a7a42">' . e(mb_strtoupper(mb_substr((string)$g['name'], 0, 1))) . '</span>';
            $acts = '<a class="ag138-btn" href="?p=admin&aba=grupos&grupo_id=' . (int)$g['id'] . '">Detalhe</a>'
                . $form138($g, 'revalidate', 'Revalidar', '')
                . ($g['status'] !== 'pending' ? $form138($g, 'send_review', 'Reavaliação', 'ag138-btn-warn', 'Mandar o grupo "' . (string)$g['name'] . '" pra reavaliação? Ele sai do ar e volta pra fila de análise da Antifraude.') : '')
                . ($g['status']==='blocked'
                    ? $form138($g, 'approve', 'Desbloquear/aprovar', '')
                    : $form138($g, 'block', 'Bloquear', 'ag138-btn-danger', 'Bloquear o grupo "' . (string)$g['name'] . '"? Ele sai do ar.'))
                . ((int)($g['user_id'] ?? 0) > 0 ? $form138($g, 'block_owner', 'Bloquear dono', 'ag138-btn-danger', 'Bloquear o DONO deste grupo (' . (string)($g['owner_name'] ?? '') . ' ' . (string)($g['owner_email'] ?? '') . ')? Ele fica impedido de anunciar de novo e TODOS os grupos dele saem do ar.') : '')
                . $form138($g, 'delete_group', 'Excluir', 'ag138-btn-danger', 'EXCLUIR DEFINITIVAMENTE o grupo "' . (string)$g['name'] . '"? Isso apaga o grupo e não tem volta.');
            $h .= '<div class="ag138-row">' . $phHtml138
                . '<div class="ag138-main"><div class="ag138-name">' . e($g['name']) . '</div>'
                . '<div class="ag138-sub">' . e($g['category']) . ' · ' . e($g['status']) . (($g['source'] ?? '') === 'garimpado' ? ' · garimpado' : '') . ' · ' . e($pl) . ' · ' . e($pv) . ' · ' . (int)$g['clicks'] . ' cliques · link: ' . e((string)($g['link_status'] ?? 'unknown')) . ((string)($g['owner_email'] ?? '') !== '' ? ' · dono: ' . e((string)$g['owner_email']) : '') . '</div></div>'
                . '<div class="ag138-acts">' . $acts . '</div></div>'; }
        if (!$allGroups) $h .= '<div class="ag138-row">Nenhum grupo encontrado.</div>';
        $h .= '</div>';
        $baseG='?p=admin&aba=grupos&q='.urlencode($qG).'&status='.urlencode($fStatus).'&cat='.urlencode($fCat).'&link='.urlencode($fLink).'&sort='.urlencode($sortG);
        if($pgG>1) $h .= '<a class="btn-ghost" href="' . $baseG . '&pg=' . ($pgG-1) . '">← Anterior</a> ';
        if($pgG*$perG<$cntG) $h .= '<a class="btn-ghost" href="' . $baseG . '&pg=' . ($pgG+1) . '">Próxima →</a>';
    } elseif ($abaAdmin === 'planos') {
        // Pedido nº 128: interior da aba Planos igual ao mockup aprovado
        // (admin-planos-achegrupo-mockup-v1): titulo curto + 1 linha de
        // explicacao, cada plano num cartao compacto com Duracao e Preco
        // LADO A LADO e o Ativo como CHAVINHA (toggle) no canto, cartao da
        // prorrogacao expressa em DOURADO e botao Salvar alteracoes no fim.
        // SO o desenho muda: campos, nomes, CSRF e o salvamento (save_plans)
        // sao exatamente os mesmos de antes.
        $pcfg = plans_config();
        $pl128css = '<style>'
            . '.pl128-head{display:flex;gap:12px;align-items:flex-start;margin:22px 0 16px}'
            . '.pl128-ico{flex:none;width:48px;height:48px;border-radius:14px;background:#e6f7ec;color:#00a859;display:grid;place-items:center}'
            . '.pl128-ico .adm-ic{width:26px;height:26px}'
            . '.pl128-title{font-size:1.45rem;font-weight:800;letter-spacing:-.02em;line-height:1.15;color:#101613;margin:1px 0 3px}'
            . '.pl128-sub{color:#7a857d;font-size:.95rem;margin:0;line-height:1.4}'
            . '.pl128-card{background:#fff;border:1.5px solid #e7ede8;border-radius:18px;padding:16px;margin:0 0 12px;box-shadow:0 2px 10px rgba(16,40,24,.04)}'
            . '.pl128-card-top{display:flex;align-items:center;gap:10px}'
            . '.pl128-num{flex:none;width:32px;height:32px;border-radius:9px;background:#e6f7ec;color:#0a8f3c;font-weight:800;display:grid;place-items:center;font-size:.98rem}'
            . '.pl128-name{flex:1;font-weight:800;font-size:1.05rem;color:#101613;min-width:0}'
            . '.pl128-bolt{flex:none;color:#d9a400;display:grid;place-items:center}'
            . '.pl128-bolt .adm-ic{width:24px;height:24px}'
            . '.pl128-active{display:flex;align-items:center;gap:8px;color:#0a8f3c;font-weight:700;font-size:.92rem;flex:none}'
            . '.pl128-switch{position:relative;display:inline-block;width:52px;height:30px;flex:none;cursor:pointer}'
            . '.pl128-switch input{position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer}'
            . '.pl128-switch i{position:absolute;inset:0;background:#cfd8d2;border-radius:999px;transition:background .18s;pointer-events:none}'
            . '.pl128-switch i::after{content:"";position:absolute;top:3px;left:3px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 2px 6px rgba(16,40,24,.25);transition:left .18s}'
            . '.pl128-switch input:checked + i{background:#00c853}'
            . '.pl128-switch input:checked + i::after{left:25px}'
            . '.pl128-switch input:focus-visible + i{outline:2px solid #00a859;outline-offset:2px}'
            . '.pl128-fields{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:14px}'
            . '.pl128-field label{display:block;font-size:.9rem;color:#44564c;margin:0 0 6px;font-weight:600}'
            . '.pl128-field input{width:100%;box-sizing:border-box;border:1.5px solid #dfe6e1;border-radius:11px;padding:12px 13px;font:inherit;font-size:1rem;font-weight:700;color:#101613;background:#fff}'
            . '.pl128-price{display:flex;align-items:center;border:1.5px solid #dfe6e1;border-radius:11px;padding:0 13px;background:#fff}'
            . '.pl128-price span{color:#5b6b62;font-weight:600;margin-right:6px;flex:none}'
            . '.pl128-price input{border:none!important;padding:12px 0!important;flex:1;min-width:0}'
            . '.pl128-price input:focus{outline:none}'
            . '.pl128-card-express{background:#fffaf0;border-color:#f2d06b}'
            . '.pl128-note{display:flex;align-items:center;gap:7px;color:#8a6d1a;font-size:.9rem;margin:14px 0 0;line-height:1.4}'
            . '.pl128-note .adm-ic{width:18px;height:18px;flex:none}'
            . '.pl128-save{width:100%;background:#00a859;color:#fff;border:none;border-radius:14px;padding:16px;font:inherit;font-size:1.02rem;font-weight:800;cursor:pointer;margin-top:4px;box-shadow:0 8px 20px rgba(0,168,89,.28)}'
            . '.pl128-save:active{transform:scale(.99)}'
            . '.pl128-applied{text-align:center;color:#5b6b62;font-size:.88rem;margin:10px 0 2px}'
            . '.pl128-applied b{color:#0a8f3c;font-weight:800}'
            . '@media(max-width:380px){.pl128-fields{gap:9px}.pl128-card{padding:14px 12px}}'
            . '</style>';
        $pl128toggle = function (string $name, bool $on): string {
            return '<span class="pl128-active">Ativo <label class="pl128-switch"><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '><i></i></label></span>';
        };
        $pl128fields = function (string $durName, string $durLabel, int $durVal, int $durMin, int $durMax, string $priceName, float $priceVal): string {
            return '<div class="pl128-fields">'
                . '<div class="pl128-field"><label for="pl128-' . $durName . '">' . $durLabel . '</label><input id="pl128-' . $durName . '" type="number" name="' . $durName . '" min="' . $durMin . '" max="' . $durMax . '" required value="' . $durVal . '"></div>'
                . '<div class="pl128-field"><label for="pl128-' . $priceName . '">Preço (R$)</label><div class="pl128-price"><span>R$</span><input id="pl128-' . $priceName . '" type="text" name="' . $priceName . '" required value="' . number_format($priceVal, 2, ',', '.') . '"></div></div>'
                . '</div>';
        };
        // Pedido nº 239: bloco do MOTOR DE PRECO UNICO (valor-mestre +
        // pacotes). Calculos e o aviso (impulso >= valor-mestre) sao do
        // sistema (impulse_package_calc), nunca digitados a mao.
        $impCfg239 = impulse_packages_config();
        $impMaster239 = impulse_master_price();
        $impRows239 = '';
        foreach (['pack1', 'pack2', 'pack3'] as $i239 => $k239) {
            $calc239 = impulse_package_calc((int)$impCfg239[$k239]['qty'], (float)$impCfg239[$k239]['discount'], $impMaster239);
            $warn239 = $calc239['warn'] ? '<p class="pl128-note" style="color:#b3261e;font-weight:700">' . $ico79('cal') . ' Aviso: neste pacote o impulso sai por R$ ' . number_format($calc239['per'], 2, ',', '.') . ', igual ou maior que o valor-mestre (R$ ' . number_format($impMaster239, 2, ',', '.') . '). Aumente o desconto pra ele valer a pena.</p>' : '';
            $impRows239 .= '<div class="pl128-card"><div class="pl128-card-top"><span class="pl128-num">' . ($i239 + 1) . '</span><span class="pl128-name">Pacote de ' . (int)$impCfg239[$k239]['qty'] . ' impulsos</span>'
                . $pl128toggle('impulse_' . $k239 . '_active', !empty($impCfg239[$k239]['active'])) . '</div>'
                . '<div class="pl128-fields">'
                . '<div class="pl128-field"><label for="pl239-' . $k239 . '-qty">Quantidade de impulsos</label><input id="pl239-' . $k239 . '-qty" type="number" name="impulse_' . $k239 . '_qty" min="1" max="999" required value="' . (int)$impCfg239[$k239]['qty'] . '"></div>'
                . '<div class="pl128-field"><label for="pl239-' . $k239 . '-disc">Desconto (%)</label><input id="pl239-' . $k239 . '-disc" type="text" name="impulse_' . $k239 . '_discount" required value="' . number_format((float)$impCfg239[$k239]['discount'], 0, ',', '.') . '"></div>'
                . '</div>'
                . '<p class="pl128-note">' . $ico79('cal') . ' Calculado pelo sistema: pacote R$ ' . number_format($calc239['price'], 2, ',', '.') . ' &middot; De R$ ' . number_format($calc239['full'], 2, ',', '.') . ' &middot; R$ ' . number_format($calc239['per'], 2, ',', '.') . ' por impulso &middot; ' . e(impulse_hours_label($calc239['hours'])) . ' de Premium &middot; Economize ' . number_format((float)$calc239['discount'], 0, ',', '.') . '%</p>'
                . $warn239 . '</div>';
        }
        $motor239 = '<div class="pl128-head" style="margin-top:6px"><span class="pl128-ico">' . $ico79('bolt') . '</span><div><div class="pl128-title" style="font-size:1.2rem">Motor de impulsos — preço único</div><p class="pl128-sub">1 impulso = 12h de Premium. Mudou o valor-mestre, todos os pacotes e o Monte seu pacote mudam juntos, na hora.</p></div></div>'
            . $impMsg239
            . '<form method="post" action="?p=admin&aba=planos">' . $csrfField
            . '<div class="pl128-card" style="background:#fffaf0;border-color:#f2d06b"><div class="pl128-card-top"><span class="pl128-bolt">' . $ico79('bolt') . '</span><span class="pl128-name">Valor-mestre — preço das 12h</span></div>'
            . '<div class="pl128-fields"><div class="pl128-field"><label for="pl239-master">Preço das 12h (R$)</label><div class="pl128-price"><span>R$</span><input id="pl239-master" type="text" name="impulse_master_price" required value="' . number_format($impMaster239, 2, ',', '.') . '"></div></div>'
            . '<div class="pl128-field"><label>Onde ele vale</label><p class="pl128-note" style="margin:6px 0 0">Botão Monte seu pacote (“a partir de”), montador e base de cálculo de todos os pacotes.</p></div></div></div>'
            . $impRows239
            . '<button class="pl128-save" type="submit" name="save_impulses239" value="1">✓ Salvar motor de impulsos</button>'
            . '<p class="pl128-applied"><b>✓</b> Quem já comprou mantém o que pagou e o prazo comprado (nada muda pra trás).</p></form>'
            . '<div class="pl128-head"><span class="pl128-ico">' . $ico79('layers') . '</span><div><div class="pl128-title" style="font-size:1.2rem">Planos por dias e impulso avulso (legado)</div><p class="pl128-sub">Seguem valendo pra quem já comprou e pras ofertas antigas; a página de planos agora vende os pacotes de impulsos acima.</p></div></div>';
        $planRows = '';
        foreach (['plan1', 'plan2', 'plan3'] as $i => $k) {
            $planRows .= '<div class="pl128-card"><div class="pl128-card-top"><span class="pl128-num">' . ($i + 1) . '</span><span class="pl128-name">Plano ' . ($i + 1) . '</span>'
                . $pl128toggle($k . '_active', !empty($pcfg[$k]['active'])) . '</div>'
                . $pl128fields($k . '_days', 'Duração (dias)', (int)$pcfg[$k]['days'], 2, 365, $k . '_price', (float)$pcfg[$k]['price'])
                . '</div>';
        }
        $planRows .= '<div class="pl128-card pl128-card-express"><div class="pl128-card-top"><span class="pl128-bolt">' . $ico79('bolt') . '</span><span class="pl128-name">Impulso 24h — Premium por 24 horas</span>'
            . $pl128toggle('express_active', !empty($pcfg['express']['active'])) . '</div>'
            . $pl128fields('express_hours', 'Duração (horas)', (int)$pcfg['express']['hours'], 1, 720, 'express_price', (float)$pcfg['express']['price'])
            . '<p class="pl128-note">' . $ico79('cal') . ' Impulso rápido de topo: Premium por 24 horas; o grupo continua no ar depois.</p></div>';
        $h .= $pl128css
            . '<div class="pl128-head"><span class="pl128-ico">' . $ico79('layers') . '</span><div><div class="pl128-title">Planos de destaque</div><p class="pl128-sub">Preço e duração de cada plano. Salvou, o site usa na hora.</p></div></div>'
            . $motor239
            . '<form method="post" action="?p=admin&aba=planos">' . $csrfField . $planRows
            . '<button class="pl128-save" type="submit" name="save_plans" value="1">✓ Salvar alterações</button>'
            . '<p class="pl128-applied"><b>✓</b> Alterações aplicadas imediatamente.</p></form>'
            . '<h2>Destaques ativos / vencendo (assinaturas vigentes)</h2>';
        foreach ($active as $g) $h .= '<p>' . e($g['name']) . ' — até ' . e(date('d/m/Y H:i', strtotime($g['highlight_until']))) . '</p>';
        if (!$active) $h .= '<p class="meta">Nenhum destaque ativo.</p>';
        $h .= '<p class="meta">Pagamentos completos ficam em Comercial &gt; Pagamentos.</p>';
    } elseif ($abaAdmin === 'shopee') {
        // Pedido nº 77: fluxo em 2 cliques (sem tela de passagem) +
        // contadores SEPARADOS: Shopee (1o clique) x grupo (2o clique).
        $cntShopee = 0; $cntGrupo = 0;
        try {
            $cntShopee = (int)db()->query("SELECT COUNT(*) FROM click_events WHERE origin IN ('primeiro_shopee','passagem_shopee')")->fetchColumn();
            $cntGrupo = (int)db()->query("SELECT COUNT(*) FROM click_events WHERE origin IN ('shopee_grupo','passagem_grupo')")->fetchColumn();
        } catch (Throwable $e) {}
        $h .= '<h2>Estratégia Shopee — 2 cliques no botão Entrar (sem tela de passagem)</h2>'
            . '<p class="meta"><strong>1º clique</strong> em Entrar no grupo: abre a Shopee direto no <strong>aplicativo</strong> pelo seu link de afiliado (sub_id achegrupo), plantando o rastreio — a página do AcheLinks Grupos WhatsApp continua aberta atrás. A pessoa volta e dá o <strong>2º clique</strong>: aí sim vai pro convite do grupo e conta o clique do grupo. A marcação fica num <strong>cookie</strong> pela validade abaixo (padrão 24h): dentro dela, todo clique vai direto pro grupo. Com a estratégia <strong>desligada</strong> ou o <strong>campo do link vazio</strong>, o Entrar vai direto pro grupo.</p>'
            . $shopeeMsg
            . '<form method="post" action="?p=admin&aba=shopee">' . $csrfField
            . '<p><label><input type="checkbox" name="shopee_passage_enabled" value="1"' . (shopee_passage_enabled() ? ' checked' : '') . '> Estratégia ligada (1º clique abre a Shopee no app, 2º clique vai pro grupo)</label></p>'
            . '<p><label>Link de aplicativo da Shopee (afiliado, sub_id achegrupo) — formato que abre direto no app, não na web<br><input type="url" name="shopee_app_link" style="width:100%;max-width:640px" placeholder="https://s.shopee.com.br/... (link de aplicativo gerado na sua conta de afiliado)" value="' . e(shopee_app_link()) . '"></label></p>'
            . '<p><label>Validade da marcação (cookie) em horas<br><input type="number" name="shopee_cookie_hours" min="1" max="8760" step="1" style="width:120px" value="' . (int)shopee_cookie_hours() . '"></label> <span class="meta">Padrão: 24. Dentro da validade, os cliques vão direto pro grupo.</span></p>'
            . '<p><button class="btn" type="submit" name="save_shopee" value="1">Salvar estratégia Shopee</button></p></form>'
            . '<h2>Cliques separados</h2>'
            . '<div class="stat-cards"><div class="stat-card"><strong>' . $cntShopee . '</strong><span>Shopee — 1º clique (abre o app)</span></div>'
            . '<div class="stat-card"><strong>' . $cntGrupo . '</strong><span>Grupo — 2º clique (vai pro convite)</span></div></div>'
            . '<p class="meta">Os mesmos cliques aparecem separados na aba Análises, em &ldquo;Origem dos cliques&rdquo;. Estado agora: <strong>' . (shopee_strategy_active() ? 'ATIVA (ligada, link de aplicativo preenchido, cookie de ' . (int)shopee_cookie_hours() . 'h)' : 'DESLIGADA (Entrar vai direto pro grupo)') . '</strong>.</p>';
    } elseif ($abaAdmin === 'afiliados') {
        // Pedido nº 125: configuracao do premio + lista de afiliados.
        $affRows125 = [];
        try { $affRows125 = db()->query("SELECT u.id, u.name, u.email, COALESCE(u.affiliate_balance_minutes,0) bal, COALESCE(u.affiliate_impulses245,0) imp245, COUNT(r.id) invited, COALESCE(SUM(CASE WHEN r.status='rewarded' THEN 1 ELSE 0 END),0) published, COALESCE(SUM(CASE WHEN r.status='fraud245' THEN 1 ELSE 0 END),0) fraud245, COALESCE(SUM(r.reward_minutes),0) earned FROM users u LEFT JOIN referrals125 r ON r.referrer_user_id=u.id GROUP BY u.id HAVING invited>0 OR bal>0 OR imp245>0 ORDER BY imp245 DESC, bal DESC, published DESC, invited DESC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $affRows125 = []; }
        $totInv125 = 0; $totPub125 = 0; try { $totInv125 = (int)db()->query("SELECT COUNT(*) FROM referrals125")->fetchColumn(); $totPub125 = (int)db()->query("SELECT COUNT(*) FROM referrals125 WHERE status='rewarded'")->fetchColumn(); } catch (Throwable $e) {}
        $h .= '<h2>Afiliados — Compartilhe e ganhe</h2>' . $affMsg125
            . '<p class="meta">Prêmio NOVO (nº 245): por convidado que publicar o primeiro grupo sem pagar, <strong>quem convidou E o convidado</strong> ganham impulsos de 1 hora (1 impulso = 1h de destaque), usados pelo pop-up Usar meu saldo. Antifraude: convidado no mesmo navegador/celular de quem convidou não gera prêmio (coluna Fraude). Teto de 48 impulsos/mês por afiliado. Saldo antigo em minutos vira impulso sozinho (60 min = 1 impulso; o resto continua em minutos).</p>'
            . '<form method="post" action="?p=admin&aba=afiliados">' . $csrfField . '<p><label>Impulsos de 1 hora do prêmio (pros dois: quem convida e o convidado)<br><input type="number" name="affiliate_reward_hours245" min="1" max="48" step="1" required style="width:140px" value="' . (int)affiliate_reward_hours245() . '"></label> <span class="meta">Padrão: 1 impulso de 1h.</span></p><p><button class="btn" type="submit" name="save_affiliate_reward" value="1">Salvar prêmio em impulsos</button></p></form>'
            . '<div class="stat-cards"><div class="stat-card"><strong>' . $totInv125 . '</strong><span>Pessoas que entraram por convite</span></div><div class="stat-card"><strong>' . $totPub125 . '</strong><span>Convites que renderam prêmio (publicaram o 1º grupo)</span></div></div>'
            . '<h2>Cada afiliado: saldo e pessoas que trouxe</h2><div class="admin-wrap"><table class="admin-table"><tr><th>Afiliado</th><th>E-mail</th><th>Saldo (impulsos 1h)</th><th>Saldo antigo (min)</th><th>Pessoas que trouxe</th><th>Publicaram o 1º grupo</th><th>Fraude (mesmo aparelho)</th><th>Total ganho</th></tr>';
        foreach ($affRows125 as $ar125) $h .= '<tr><td><strong>' . e((string)$ar125['name']) . '</strong></td><td>' . e((string)$ar125['email']) . '</td><td><strong>' . (int)($ar125['imp245'] ?? 0) . '</strong></td><td>' . e(affiliate_fmt_minutes((int)$ar125['bal'])) . '</td><td>' . (int)$ar125['invited'] . '</td><td>' . (int)$ar125['published'] . '</td><td>' . (int)($ar125['fraud245'] ?? 0) . '</td><td>' . (int)intdiv((int)$ar125['earned'], 60) . ' impulsos</td></tr>';
        if (!$affRows125) $h .= '<tr><td colspan="8">Nenhum afiliado com convite ou saldo ainda. Quando alguém trouxer uma pessoa, ela aparece aqui.</td></tr>';
        $h .= '</table></div>';
    } elseif ($abaAdmin === 'banners') {
        $h .= '<h2>Banners da página inicial (carrossel)</h2>'
            . '<p class="meta">Os banners aparecem num carrossel retangular (largo e baixo) logo abaixo do cabeçalho da página inicial, acima do título e da busca, antes das categorias e dos grupos. Ele passa sozinho e a pessoa também passa com o dedo. Use pros seus avisos e anúncios: o link é opcional (só preencher quando o banner for um anúncio). Salvou aqui, muda na inicial na hora.</p>'
            . $bannerMsg
            . '<form method="post" action="?p=admin&aba=banners" enctype="multipart/form-data">' . $csrfField
            . '<label>Imagem do banner (retangular, larga e baixa; recortada e otimizada automaticamente em 1200×400 WebP — pode enviar em qualquer tamanho)<input type="file" name="banner_image" accept="image/jpeg,image/png,image/webp,image/gif" required></label>'
            . '<label>Título do banner (opcional)<input name="banner_title" maxlength="120" placeholder="Ex.: Aviso importante"></label>'
            . '<label>Link ao tocar no banner (opcional, só pra anúncio)<input name="banner_link" type="url" placeholder="https://..."></label>'
            . '<label>Ordem (opcional; menor aparece primeiro)<input name="banner_order" type="number" step="1" placeholder="Vazio = depois dos atuais"></label>'
            . '<label><input type="checkbox" name="banner_active" value="1" checked> Ativo (aparece na inicial)</label>'
            . '<p><button class="btn" type="submit" name="banner_add" value="1">Adicionar banner</button></p></form>';
        $allBanners = home_banners(false);
        if (!$allBanners) $h .= '<p class="meta">Nenhum banner cadastrado ainda. Sem banner, o carrossel não aparece na inicial.</p>';
        foreach ($allBanners as $b) {
            $bid = (int)$b['id'];
            $h .= '<div class="banner-admin-item"><img class="banner-admin-thumb" width="420" height="140" loading="lazy" decoding="async" src="' . e(site_base() . '/' . ltrim((string)$b['image_url'], '/')) . '" alt="' . e((string)$b['title']) . '">'
                . '<p class="meta">Banner #' . $bid . ' · Ordem: ' . (int)$b['sort_order'] . ' · ' . (!empty($b['is_active']) ? 'Ativo' : 'Desativado (não aparece)') . ((string)$b['link_url'] !== '' ? ' · Link: ' . e((string)$b['link_url']) : ' · Sem link') . '</p>'
                . '<form method="post" action="?p=admin&aba=banners" enctype="multipart/form-data">' . $csrfField
                . '<input type="hidden" name="banner_id" value="' . $bid . '">'
                . '<label>Trocar a imagem (opcional; sem escolher, mantém a atual; a nova é otimizada automaticamente)<input type="file" name="banner_image" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
                . '<label>Título do banner<input name="banner_title" maxlength="120" value="' . e((string)$b['title']) . '"></label>'
                . '<label>Link ao tocar (opcional)<input name="banner_link" type="url" value="' . e((string)$b['link_url']) . '" placeholder="https://..."></label>'
                . '<label>Ordem<input name="banner_order" type="number" step="1" value="' . (int)$b['sort_order'] . '"></label>'
                . '<label><input type="checkbox" name="banner_active" value="1"' . (!empty($b['is_active']) ? ' checked' : '') . '> Ativo (aparece na inicial)</label>'
                . '<p><button class="btn" type="submit" name="banner_edit" value="1">Salvar alterações</button></p></form>'
                . '<form method="post" action="?p=admin&aba=banners">' . $csrfField
                . '<input type="hidden" name="banner_id" value="' . $bid . '">'
                . '<button class="btn-ghost" type="submit" name="banner_move" value="up">↑ Subir na ordem</button> '
                . '<button class="btn-ghost" type="submit" name="banner_move" value="down">↓ Descer na ordem</button></form>'
                . '<form method="post" action="?p=admin&aba=banners" onsubmit="return confirm(\'Apagar este banner? Ele some da página inicial na hora.\')">' . $csrfField
                . '<input type="hidden" name="banner_id" value="' . $bid . '">'
                . '<p><button class="btn-ghost" type="submit" name="banner_delete" value="1">Apagar banner</button></p></form></div>';
        }
    } elseif ($abaAdmin === 'email') {
        // Pedido nº 66: diagnostico do envio de e-mail + teste de verdade.
        $ds = mail_dns_status();
        $h .= '<h2>E-mail do site (redefinição de senha)</h2>' . $mailTestMsg
            . '<p class="meta">Transporte em uso agora: <strong>' . e($ds['transport']) . '</strong></p>'
            . '<p class="meta">SPF: ' . e($ds['spf'] !== '' ? $ds['spf'] : '(nenhum)') . '<br>DKIM: ' . e($ds['dkim'] !== '' ? $ds['dkim'] : '(nenhum publicado)') . '<br>DMARC: ' . e($ds['dmarc'] !== '' ? $ds['dmarc'] : '(nenhum)') . '<br>MX: ' . (int)$ds['mx_count'] . ' registro(s)</p>';
        if ($ds['issues']) {
            $h .= '<p class="err"><strong>Problemas que impedem o e-mail de chegar:</strong></p>';
            foreach ($ds['issues'] as $iss) $h .= '<p class="err">' . e($iss) . '</p>';
            $h .= '<p class="meta"><strong>Como corrigir (uma vez, no hPanel da Hostinger):</strong> 1) E-mails → criar a caixa <strong>no-reply@achegrupo.store</strong> (a Hostinger publica MX/SPF/DKIM do domínio); 2) ativar o DKIM da caixa; 3) no config.php do servidor, preencher mail_smtp_host=smtp.hostinger.com, mail_smtp_port=465, mail_smtp_secure=ssl, mail_smtp_user=no-reply@achegrupo.store e mail_smtp_pass com a senha dessa caixa. Depois use o botão de teste abaixo: o e-mail tem que chegar na caixa de entrada.</p>';
        } else {
            $h .= '<p class="ok">DNS de e-mail OK: SPF, DKIM e DMARC estão compatíveis com o envio.</p>';
        }
        $logFile = __DIR__ . '/data/mail.log';
        if (is_file($logFile)) {
            $lines = array_slice(array_filter(array_map('trim', (array)file($logFile))), -10);
            if ($lines) { $h .= '<h3>Últimos envios registrados</h3>'; foreach ($lines as $ln) $h .= '<p class="meta">' . e($ln) . '</p>'; }
        }
        $h .= '<form method="post" action="?p=admin&aba=email">' . $csrfField . '<button class="btn" name="mail_test" value="1">Enviar e-mail de teste pro meu e-mail</button></form>';
        // Nº 76: tipos de notificacao automatica ao anunciante (leitura).
        $h .= '<h3>Notificações automáticas ao anunciante (tipos existentes)</h3>';
        try { $nt76=db()->query("SELECT DISTINCT type FROM notifications ORDER BY type")->fetchAll(PDO::FETCH_COLUMN); foreach($nt76 as $t76) $h .= '<p class="meta">' . e((string)$t76) . '</p>'; if(!$nt76) $h .= '<p class="meta">Nenhuma notificação registrada ainda.</p>'; } catch(Throwable $e){ $h .= '<p class="meta">Tabela de notificações indisponível.</p>'; }
    } elseif ($abaAdmin === 'denuncias') {
        // Nº 76 (G1/G2): filtro por estado, paginacao simples e acoes de resolucao.
        $rf=(string)($_GET['rf'] ?? 'abertas'); if(!in_array($rf,['abertas','resolvidas','todas'],true)) $rf='abertas';
        $h .= '<h2>Denúncias recebidas</h2><p class="quick-grid"><a href="?p=admin&aba=denuncias&rf=abertas">Abertas (' . $reportsOpenCount . ')</a><a href="?p=admin&aba=denuncias&rf=resolvidas">Resolvidas</a><a href="?p=admin&aba=denuncias&rf=todas">Todas (' . $reportsCount . ')</a></p>';
        foreach ($reports as $r) {
            $resolved=!empty($r['resolved_at']);
            $h .= '<div class="client-card"><p>' . (!empty($r['priority']) ? '<strong>[PRIORITÁRIA +18]</strong> ' : '') . '<strong>' . e($r['name']) . '</strong> — ' . e($r['reason']) . ' · ' . e(date('d/m/Y H:i', strtotime((string)$r['created_at']))) . ($resolved ? ' · <strong>Resolvida em ' . e(date('d/m/Y H:i', strtotime((string)$r['resolved_at']))) . '</strong>' : ' · <strong>Aberta</strong>') . '</p>';
            if(!$resolved){
                $h .= '<form method="post" action="?p=admin&aba=denuncias" style="display:inline">' . $csrfField . '<input type="hidden" name="report_id" value="' . (int)$r['id'] . '"><button class="btn-ghost" type="submit" name="admin_report_action" value="resolve">Marcar resolvida</button></form> '
                    . '<form method="post" action="?p=admin&aba=denuncias" style="display:inline" onsubmit="return confirm(\'Resolver e bloquear o grupo denunciado?\')">' . $csrfField . '<input type="hidden" name="report_id" value="' . (int)$r['id'] . '"><button class="btn-ghost" type="submit" name="admin_report_action" value="resolve_block_group">Resolver e bloquear grupo</button></form> '
                    . '<form method="post" action="?p=admin&aba=denuncias" style="display:inline" onsubmit="return confirm(\'Resolver, bloquear todos os grupos e banir o anunciante?\')">' . $csrfField . '<input type="hidden" name="report_id" value="' . (int)$r['id'] . '"><button class="btn-ghost" type="submit" name="admin_report_action" value="resolve_ban">Resolver e banir anunciante</button></form>';
            }
            $h .= '</div>';
        }
        if (!$reports) $h .= '<p class="meta">Nenhuma denúncia neste filtro.</p>';
    } elseif ($abaAdmin === 'categorias') {
        // Nº 76: Categorias em LEITURA (mapa §7B3) — lista fixa categories() + contagens reais.
        $h .= '<h2>Categorias (somente leitura)</h2><p class="meta">Lista fixa atual do código (categories(), 44 categorias). Editar categorias é decisão separada do dono; aqui é só exibição com contagens reais.</p><div class="admin-wrap"><table class="admin-table"><tr><th>Categoria</th><th>Grupos no ar</th><th>Cliques</th><th>Visualizações</th></tr>';
        // Pedido nº 146: "Grupos" aqui = NO AR agora (mesma regra da pagina publica da categoria), nao o cadastro inteiro.
        $catStats=[]; foreach(db()->query("SELECT category, COUNT(*) n, COALESCE(SUM(clicks),0) c, COALESCE(SUM(views),0) v FROM groups_whats WHERE status='approved' AND (link_status IS NULL OR link_status != 'broken') AND " . visible_sql() . " GROUP BY category")->fetchAll(PDO::FETCH_ASSOC) as $cs) $catStats[$cs['category']]=$cs;
        foreach(categories() as $cc){ $cs=$catStats[$cc]??['n'=>0,'c'=>0,'v'=>0]; $h .= '<tr><td><strong>' . e($cc) . '</strong></td><td>' . (int)$cs['n'] . '</td><td>' . (int)$cs['c'] . '</td><td>' . (int)$cs['v'] . '</td></tr>'; }
        $h .= '</table></div>';

    } elseif ($abaAdmin === 'antifraude') {
        // Pedido nº 113: TODOS os botoes com NOME CLARO da acao e texto
        // sempre visivel (classe adm-act, cor forcada no CSS inline do
        // admin); acao destrutiva (Bloquear/Excluir) pede confirmacao
        // com o nome do grupo; cartao COMPLETO: nome, foto, categoria,
        // descricao, LINK do grupo, QUEM e o cliente e o motivo.
        $card113 = function (array $g, string $motivo) use ($csrfField): string {
            $photo = trim((string)($g['photo_url'] ?? ''));
            $photoHtml = $photo !== '' ? '<img src="' . e(str_starts_with($photo, 'http') ? $photo : site_base() . '/' . ltrim($photo, '/')) . '" alt="" width="52" height="52" style="width:52px;height:52px;border-radius:50%;object-fit:cover;vertical-align:middle;margin-right:10px">' : '';
            $owner = trim((string)($g['owner_name'] ?? '') . ' ' . ((string)($g['owner_email'] ?? '') !== '' ? '<' . (string)$g['owner_email'] . '>' : ''));
            if ($owner === '') $owner = 'cliente nº ' . (int)($g['user_id'] ?? 0) . ' (garimpado/sem conta, se vazio)';
            return '<div class="client-card"><p>' . $photoHtml . '<strong>' . e($g['name']) . '</strong> · ' . e((string)$g['category']) . (!empty($g['is_adult']) ? ' · <strong>Adulto 18+</strong>' : '') . ' · status: ' . e((string)$g['status']) . '</p>'
                . '<p class="meta">Cliente: ' . e($owner) . ' · cadastrado em ' . e(date('d/m/Y H:i', strtotime((string)$g['created_at']))) . '</p>'
                . '<p class="meta">Link do grupo: <a href="' . e((string)$g['invite_url']) . '" target="_blank" rel="noopener nofollow">' . e((string)$g['invite_url']) . '</a></p>'
                . '<p>' . e((string)($g['description'] ?? '')) . '</p>'
                . '<p><strong>Motivo:</strong> ' . e($motivo !== '' ? $motivo : '—') . '</p>';
        };
        $form113 = function (array $g, string $action, string $label, string $cls, string $confirm = '') use ($csrfField): string {
            $js = $confirm !== '' ? "'" . str_replace(['\\', "'", '"', "\n", "\r"], ['\\\\', "\\'", '&quot;', ' ', ' '], $confirm) . "'" : '';
            return '<form method="post" action="?p=admin&aba=antifraude" style="display:inline-block;margin:3px 4px 3px 0"' . ($js !== '' ? ' onsubmit="return confirm(' . $js . ')"' : '') . '>' . $csrfField . '<input type="hidden" name="group_id" value="' . (int)$g['id'] . '"><input type="hidden" name="return_aba" value="antifraude"><button class="adm-act ' . $cls . '" type="submit" name="admin_group_action" value="' . $action . '">' . $label . '</button></form>';
        };
        $h .= '<style>.adm-act{display:inline-block!important;background:#fff!important;color:#123528!important;opacity:1!important;border:1.5px solid #b9cdc0;border-radius:10px;padding:10px 14px;cursor:pointer;font-weight:700;font-size:.95rem;line-height:1.25}.adm-act-ok{background:#00a859!important;color:#fff!important;border-color:#00a859}.adm-act-danger{background:#fff!important;color:#b3261e!important;border-color:#e5b4b0}.adm-act-neutral{background:#eef2ef!important;color:#123528!important}</style>';
        $h .= '<h2>Antifraude — bloqueados</h2><p class="meta">Bloqueio automático só no claro (aposta/slot/cassino, golpe, ilegal). Todo botão diz o que faz; Bloquear e Excluir pedem confirmação.</p>';
        foreach ($blocked as $g) $h .= $card113($g, (string)($g['block_reason'] ?? ''))
            . $form113($g, 'approve', 'Liberar — publicar este grupo', 'adm-act-ok', 'Liberar e publicar o grupo "' . (string)$g['name'] . '"? Ele sai desta lista de bloqueados e entra no ar.')
            . $form113($g, 'keep_blocked', 'Manter bloqueado', 'adm-act-neutral')
            . $form113($g, 'revalidate', 'Revalidar link (não libera nem bloqueia)', 'adm-act-neutral')
            . $form113($g, 'delete_group', 'Excluir definitivamente', 'adm-act-danger', 'EXCLUIR DEFINITIVAMENTE o grupo "' . (string)$g['name'] . '"? Isso apaga o grupo e não tem volta.')
            . '</div>';
        if (!$blocked) $h .= '<p class="meta">Nenhum bloqueio.</p>';
        $h .= '<h2>Aguardando análise (pendentes)</h2>';
        foreach ($pendingGroups as $g) $h .= $card113($g, 'Aguardando análise')
            . $form113($g, 'approve', 'Aprovar — publicar este grupo', 'adm-act-ok', 'Aprovar e publicar o grupo "' . (string)$g['name'] . '"?')
            . $form113($g, 'block', 'Bloquear — não publicar', 'adm-act-danger', 'Bloquear o grupo "' . (string)$g['name'] . '"? Ele NÃO será publicado.')
            . '</div>';
        if (!$pendingGroups) $h .= '<p class="meta">Nenhum grupo pendente.</p>';
        $h .= '<h2>Publicados sinalizados — veredito é seu (nº 113)</h2><p class="meta">A análise é silenciosa pro cliente: o grupo publica e o sinalizado cai aqui com tudo (nome, foto, link, cliente e motivo) pra você decidir. Use “Manter publicado — limpar marcação” ou “Bloquear este grupo”.</p>';
        foreach ($reviewGroups103 as $g) $h .= $card113($g, (string)($g['review_note'] ?? ''))
            . $form113($g, 'clear_review', 'Manter publicado — limpar marcação (já revisei)', 'adm-act-ok')
            . $form113($g, 'block', 'Bloquear este grupo', 'adm-act-danger', 'Bloquear o grupo "' . (string)$g['name'] . '"? Ele sai do ar.')
            . $form113($g, 'delete_group', 'Excluir definitivamente', 'adm-act-danger', 'EXCLUIR DEFINITIVAMENTE o grupo "' . (string)$g['name'] . '"? Isso apaga o grupo e não tem volta.')
            . '</div>';
        if (!$reviewGroups103) $h .= '<p class="meta">Nenhum grupo sinalizado no momento.</p>';
        $h .= '<h2>Grupos recentes — todos os status (recuperar o que sumiu)</h2><p class="meta">Se um grupo sumiu da lista num clique, ele está aqui: são os 20 grupos mais recentes, de qualquer status. “Voltar pra Antifraude” devolve o grupo pra lista de bloqueados acima, pra você decidir de novo, sabendo.</p>';
        foreach ($recentGroups113 as $g) $h .= $card113($g, (string)(($g['block_reason'] ?? '') !== '' ? $g['block_reason'] : ($g['review_note'] ?? '')))
            . $form113($g, 'restore_blocked', 'Voltar pra Antifraude (decidir de novo)', 'adm-act-neutral', 'Devolver o grupo "' . (string)$g['name'] . '" pra lista de bloqueados da Antifraude? Ele sai do ar até você decidir.')
            . $form113($g, 'approve', 'Liberar — publicar este grupo', 'adm-act-ok', 'Liberar e publicar o grupo "' . (string)$g['name'] . '"?')
            . '</div>';
        if (!$recentGroups113) $h .= '<p class="meta">Nenhum grupo ainda.</p>';
        $h .= '<h2>Regras atuais da antifraude (somente leitura)</h2><p class="meta">Fluxo do nº 113: a análise é SILENCIOSA pro cliente. Bloqueio automático SÓ no claro: casa de aposta/slot/cassino, golpe inequívoco, conteúdo ilegal (inclui qualquer referência sexual a menor) e link que não é o convite oficial chat.whatsapp.com. Todo o resto PUBLICA e, se houver sinal, cai sinalizado na seção acima com nome, foto, link, cliente e motivo pro dono decidir. ADULTO só com sinal real: palavra-chave adulta no nome/descrição (safada, novinha e similares) e/ou imagem explícita; “figurinhas” sozinho NUNCA é adulto. Ao barrar, a pessoa vê mensagem pública genérica e clara, sem citar a análise (nº 58/102); o motivo detalhado fica só aqui.</p>';
        $h .= '<h2>Links quebrados</h2>';
        $brk76=db()->query("SELECT id,name,category,link_checked_at,COALESCE(link_reports_broken,0) b,COALESCE(link_reports_ok,0) okv FROM groups_whats WHERE link_status='broken' ORDER BY link_checked_at DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
        foreach($brk76 as $b) $h .= '<p><strong>' . e($b['name']) . '</strong> · ' . e($b['category']) . ' · ' . (int)$b['b'] . ' aviso(s) de quebrado · ' . (int)$b['okv'] . ' confirmação(ões) de funcionando' . (!empty($b['link_checked_at'])?' · verificado em '.e(date('d/m/Y H:i',strtotime((string)$b['link_checked_at']))):'') . '</p>';
        if(!$brk76) $h .= '<p class="meta">Nenhum link quebrado no momento.</p>';
        $h .= '<h2>Votos recentes da comunidade (link_reports)</h2>';
        try { foreach(db()->query("SELECT lr.*, g.name FROM link_reports lr LEFT JOIN groups_whats g ON g.id=lr.group_id ORDER BY lr.created_at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $lr) $h .= '<p class="meta">' . e((string)($lr['name']??'Grupo')) . ' — voto: ' . e((string)$lr['vote']) . ' · ' . e(date('d/m/Y H:i',strtotime((string)$lr['created_at']))) . '</p>'; } catch(Throwable $e){}
    } elseif ($abaAdmin === 'pagamentos') {
        // Nº 76: fonte UNICA de pagamentos (antes duplicada em visao/planos).
        $fPay=(string)($_GET['status'] ?? ''); $pgP=max(1,(int)($_GET['pg'] ?? 1)); $perP=20; $wP=[]; $parP=[];
        if(in_array($fPay,['approved','pending'],true)){ $wP[]="p.status=?"; $parP[]=$fPay; }
        $whereP=$wP?('WHERE '.implode(' AND ',$wP)):'';
        $stCnt=db()->prepare("SELECT COUNT(*) FROM payments p $whereP"); $stCnt->execute($parP); $cntP=(int)$stCnt->fetchColumn();
        $stP2=db()->prepare("SELECT p.*, COALESCE(g.name,'(grupo excluído pelo anunciante)') AS name, u.email AS user_email FROM payments p LEFT JOIN groups_whats g ON g.id=p.group_id LEFT JOIN users u ON u.id=p.user_id $whereP ORDER BY p.created_at DESC LIMIT $perP OFFSET ".(($pgP-1)*$perP)); $stP2->execute($parP); $payRows=$stP2->fetchAll(PDO::FETCH_ASSOC);
        // Pedido nº 223: alerta de COBRANCA DUPLICADA pro dono — o sistema
        // detecta sozinho, nao ativa de novo, reembolsa o valor repetido
        // (status duplicate_refunded) e lista aqui; se o reembolso
        // automatico falhar (status duplicate, sem refund id), o aviso
        // abaixo pede a devolucao manual e a Central tenta de novo sozinha.
        try {
            $dup223 = db()->query("SELECT p.*, COALESCE(g.name,'(grupo)') AS name FROM payments p LEFT JOIN groups_whats g ON g.id=p.group_id WHERE p.status IN ('duplicate','duplicate_refunded') ORDER BY p.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            if ($dup223) {
                $h .= '<div style="background:#fff4e5;border:1.5px solid #e8a13a;border-radius:12px;padding:12px 14px;margin:10px 0"><strong>Cobranças duplicadas detectadas (nº 223):</strong>';
                foreach ($dup223 as $d223) $h .= '<p style="margin:6px 0">#' . (int)$d223['id'] . ' — <strong>' . e((string)$d223['name']) . '</strong> · R$ ' . number_format((float)$d223['amount'],2,',','.') . ' · duplicado do pagamento #' . (int)($d223['duplicate_of'] ?? 0) . ' · ' . (!empty($d223['duplicate_refund_id']) ? 'valor repetido <strong>DEVOLVIDO automaticamente</strong> (reembolso ' . e((string)$d223['duplicate_refund_id']) . ')' : '<strong>DEVOLUÇÃO AUTOMÁTICA FALHOU — devolver manualmente pelo Mercado Pago</strong> (o sistema segue tentando sozinho a cada ciclo)') . ' · ' . (!empty($d223['duplicate_at']) ? e(date('d/m/Y H:i', strtotime((string)$d223['duplicate_at']))) : '') . '</p>';
                $h .= '<p class="meta" style="margin:4px 0">Nenhuma duplicidade ativou o plano de novo: 1 pagamento confirmado = 1 ativação exata.</p></div>';
            }
        } catch (Throwable $e) {}
        $h .= '<h2>Pagamentos (Mercado Pago)</h2><div class="stat-cards"><div class="stat-card"><strong>R$ ' . number_format($revenue,2,',','.') . '</strong><span>Total recebido (aprovados)</span></div><div class="stat-card"><strong>' . $cntP . '</strong><span>Pagamentos no filtro</span></div></div>'
            . '<form class="admin-filters" method="get"><input type="hidden" name="p" value="admin"><input type="hidden" name="aba" value="pagamentos"><label>Status<select name="status"><option value="">Todos</option><option value="approved"'.($fPay==='approved'?' selected':'').'>Aprovado</option><option value="pending"'.($fPay==='pending'?' selected':'').'>Pendente</option></select></label><button class="btn" type="submit">Filtrar</button></form>'
            . '<div class="admin-wrap"><table class="admin-table"><tr><th>#</th><th>Grupo</th><th>Cliente</th><th>Plano</th><th>Valor</th><th>Status</th><th>Criado</th><th>Pago em</th><th>MP payment / preference</th></tr>';
        foreach($payRows as $pay) $h .= '<tr><td>' . (int)$pay['id'] . '</td><td><strong>' . e($pay['name']) . '</strong></td><td>' . e((string)($pay['user_email']??'')) . '</td><td>' . (is_express_days((int)$pay['plan_days']) ? 'Impulso ' . (int)($pay['plan_hours'] ?? express_hours()) . 'h Premium' : (int)$pay['plan_days'] . ' dias') . '</td><td>R$ ' . number_format((float)$pay['amount'],2,',','.') . '</td><td>' . e($pay['status']) . '</td><td>' . e(date('d/m/Y H:i',strtotime((string)$pay['created_at']))) . '</td><td>' . (!empty($pay['paid_at'])?e(date('d/m/Y H:i',strtotime((string)$pay['paid_at']))):'—') . '</td><td class="meta">' . e((string)($pay['mp_payment_id']??'')) . ' / ' . e((string)($pay['mp_preference_id']??'')) . '</td></tr>';
        if(!$payRows) $h .= '<tr><td colspan="9">Nenhum pagamento neste filtro.</td></tr>';
        $h .= '</table></div><h2>Receita por dia (aprovados, últimos 30 dias)</h2>';
        $revDays=db()->query("SELECT substr(COALESCE(paid_at,created_at),1,10) d, SUM(amount) t, COUNT(*) n FROM payments WHERE status='approved' AND COALESCE(paid_at,created_at)>='" . date('Y-m-d',time()-29*86400) . " 00:00:00' GROUP BY d ORDER BY d DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach($revDays as $rd) $h .= '<p>' . e($rd['d']) . ' — R$ ' . number_format((float)$rd['t'],2,',','.') . ' · ' . (int)$rd['n'] . ' pagamento(s)</p>';
        if(!$revDays) $h .= '<p class="meta">Sem receita aprovada nos últimos 30 dias.</p>';
        if($pgP>1) $h .= '<a class="btn-ghost" href="?p=admin&aba=pagamentos&pg=' . ($pgP-1) . '&status=' . urlencode($fPay) . '">← Anterior</a> ';
        if($pgP*$perP<$cntP) $h .= '<a class="btn-ghost" href="?p=admin&aba=pagamentos&pg=' . ($pgP+1) . '&status=' . urlencode($fPay) . '">Próxima →</a>';
    } elseif ($abaAdmin === 'gerais') {
        $cfg76=cfg(); $drv76=''; try{$drv76=(string)db()->getAttribute(PDO::ATTR_DRIVER_NAME);}catch(Throwable $e){}
        // Pedido nº 121: intervalo do dia gratis (mesmo link) CONFIGURAVEL.
        $h .= '<h2>Dia grátis — intervalo do mesmo link</h2>' . $freeCooldownMsg
            . '<p class="meta">De quantos em quantos dias o mesmo grupo pode usar o dia grátis de novo. Padrão: 7 dias. Ao salvar, o site passa a respeitar o novo valor na hora — no cálculo da data de liberação e no texto da caixinha curta que a pessoa vê.</p>'
            . '<form method="post" action="?p=admin&aba=gerais">' . $csrfField
            . '<label>Intervalo (em dias)<input name="free_cooldown_days" type="number" min="1" max="365" step="1" required value="' . (int)free_cooldown_days() . '"></label>'
            . '<p><button class="btn" type="submit" name="save_free_cooldown" value="1">Salvar intervalo</button></p></form>';
        $h .= '<h2>Configurações gerais (somente leitura)</h2><p class="meta">Estes valores vivem no config.php do servidor (fora do GitHub) e não são editáveis aqui — nenhum segredo é exibido.</p><div class="admin-wrap"><table class="admin-table">'
            . '<tr><th>Site (site_url)</th><td>' . e(site_base()) . '</td></tr>'
            . '<tr><th>Banco em uso</th><td>' . e($drv76==='mysql'?'MySQL (configurado)':'SQLite local (db_name vazio no config)') . '</td></tr>'
            . '<tr><th>cron_key configurada</th><td>' . (!empty($cfg76['cron_key'])?'Sim':'Não') . '</td></tr>'
            . '<tr><th>E-mail do dono (admin_email)</th><td>' . e(admin_email()) . '</td></tr></table></div>';
    } elseif ($abaAdmin === 'integracoes') {
        $cfg76=cfg(); $lastPay='—'; try{$lp=db()->query("SELECT COALESCE(paid_at,created_at) FROM payments WHERE status='approved' ORDER BY id DESC LIMIT 1")->fetchColumn(); if($lp) $lastPay=date('d/m/Y H:i',strtotime((string)$lp));}catch(Throwable $e){}
        $bkCount=0; $bkDir=__DIR__.'/data/backups'; if(is_dir($bkDir)){ $f76=glob($bkDir.'/*'); $bkCount=$f76?count($f76):0; }
        $smtp76=mail_smtp_config();
        $h .= '<h2>Integrações (somente leitura, sem exibir segredos)</h2><div class="admin-wrap"><table class="admin-table">'
            . '<tr><th>Mercado Pago</th><td>Token ' . (!empty($cfg76['mp_access_token'])?'configurado':'NÃO configurado') . ' · Webhook: ' . e(site_base()) . '/webhook.php · Última confirmação aprovada: ' . e($lastPay) . '</td></tr>'
            . '<tr><th>Pix (checkout próprio, nº 109)</th><td>' . (($pixErr109 = setting_get('pix_last_error_109')) ? 'Último erro ao gerar Pix: ' . e($pixErr109) : 'Sem erro registrado na geração de Pix.') . '</td></tr>'
            . '<tr><th>Pix — Checkout Transparente / Orders API (nº 111)</th><td>' . (($pixErr111 = setting_get('pix_last_error_111')) ? 'Último erro ao gerar Pix pela Orders API: ' . e($pixErr111) : 'Sem erro registrado na geração de Pix pela Orders API (caminho principal desde o nº 111; o nº 109 segue como reserva).') . (($pixKey111 = setting_get('pix_key_hint_111')) ? '<br><strong>Chave Pix:</strong> ' . e($pixKey111) : '') . '<br>Webhook de orders: assine o evento de Order no painel do Mercado Pago (Suas integrações &gt; Webhooks) apontando para ' . e(site_base()) . '/webhook.php — a página do Pix também confirma sozinha por consulta, mesmo sem o aviso.</td></tr>'
            . '<tr><th>Cron</th><td>Chave ' . (!empty($cfg76['cron_key'])?'configurada':'não configurada') . ' · Tarefas: ofertas de expiração, vencer destaques, fim do grátis 24h, revalidação de links, resumo diário de cliques e backup diário (' . $bkCount . ' arquivo(s) em data/backups)</td></tr>'
            . '<tr><th>WhatsApp / sonda de convites</th><td>Probe oficial chat.whatsapp.com no cadastro, no cron e no botão Revalidar link (Operação &gt; Grupos/Antifraude)</td></tr>'
            . '<tr><th>E-mail (SMTP)</th><td>' . (($smtp76['host']!==''&&$smtp76['user']!==''&&$smtp76['pass']!=='')?'SMTP autenticado configurado':'SMTP não configurado — usa mail() do servidor; detalhes em Configurações &gt; E-mail') . '</td></tr>'
            . '<tr><th>Shopee</th><td>Fica em Comercial &gt; Shopee (decisão do mapa)</td></tr></table></div>';
    } elseif ($abaAdmin === 'administradores') {
        $h .= '<h2>Administradores e permissões (somente leitura)</h2><p class="meta">Realidade atual: dono único. O admin só abre pra conta logada com o e-mail do dono (admin_email) + a senha própria do admin. Multi-admin e papéis não existem — criar é decisão separada do dono.</p>'
            . '<p class="meta">Dono: <strong>' . e(admin_email()) . '</strong> · Você está logado como: ' . e((string)($u['email']??'')) . '</p><h3>Contas com is_admin</h3>';
        $admUsers=db()->query("SELECT name,email,created_at FROM users WHERE is_admin=1 ORDER BY created_at")->fetchAll(PDO::FETCH_ASSOC);
        foreach($admUsers as $au) $h .= '<p>' . e($au['name']) . ' — ' . e($au['email']) . ' · desde ' . e(date('d/m/Y',strtotime((string)$au['created_at']))) . '</p>';
        if(!$admUsers) $h .= '<p class="meta">Nenhuma conta com is_admin (o acesso do dono é pelo casamento de e-mail com admin_email).</p>';
        $h .= '<p class="meta">Reset one-time nº 64: ' . (setting_get('admin_pass_reset_64_done')?'executado':'não registrado') . ' · Código único nº 67: ' . ((setting_get('owner_code_67_used')||setting_get('owner_code_67_hash'))?'registrado no banco (estado interno)':'sem registro visível') . '</p>';
    } elseif ($abaAdmin === 'seguranca') {
        $h .= '<h2>Segurança</h2>' . $mailTestMsg
            . '<p class="meta">Trava do admin: ' . (admin_is_locked()?'BLOQUEADO até '.e(date('d/m/Y H:i',admin_locked_until())):'liberado') . ' · Tentativas registradas: ' . e((string)(setting_get('admin_fail_count')??'0')) . '</p>'
            . '<p class="meta">Recuperação: <a href="?p=admin&acao=esqueci">Esqueci minha senha</a> (link de uso único, 1h, só pro e-mail do dono). CSRF: padronizado em todos os formulários do admin, incluindo Planos e Shopee (nº 76, G8). HTTPS forçado e proteções do nº 35 seguem no servidor.</p>'
            . '<p class="meta">Sessão longa (nº 106): depois de entrar, o admin fica conectado neste aparelho por até <strong>30 dias</strong> (cookie seguro httpOnly com token próprio, guardado só como hash e renovado automaticamente). O botão Sair revoga o token deste aparelho na hora; trocar ou redefinir a senha revoga os tokens de todos os aparelhos.</p>'
            . '<details open><summary><strong>Trocar a senha do admin</strong></summary>'
            . '<form method="post" action="?p=admin&aba=seguranca">' . $csrfField
            . '<label>Senha atual<input name="current_password" type="password" required autocomplete="current-password"></label>'
            . '<label>Nova senha<input name="password" type="password" required minlength="10" placeholder="Mínimo 10 caracteres, com letras e números" autocomplete="new-password"></label>'
            . '<label>Repita a nova senha<input name="password2" type="password" required minlength="10" autocomplete="new-password"></label>'
            . '<p><button class="btn" type="submit" name="change_admin_pass" value="1">Trocar senha</button></p></form></details>'
            . '<h3>Tentativas de login da conta (login_attempts)</h3>';
        try { foreach(db()->query("SELECT throttle_key, fails, locked_until FROM login_attempts ORDER BY fails DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $la) $h .= '<p class="meta">Chave ' . e(substr((string)$la['throttle_key'],0,12)) . '… · falhas: ' . (int)$la['fails'] . ((int)$la['locked_until']>time()?' · bloqueado até '.e(date('d/m/Y H:i',(int)$la['locked_until'])):'') . '</p>'; } catch(Throwable $e){ $h .= '<p class="meta">Sem registros.</p>'; }
        $bkDir=__DIR__.'/data/backups'; $bkList=is_dir($bkDir)?(glob($bkDir.'/*')?:[]):[]; $h .= '<p class="meta">Backup diário: ' . count($bkList) . ' arquivo(s) em data/backups (o cron mantém os últimos 14).</p>';
    }
    layout('Admin', $h . '</div></section>'); exit;
}

// Pedido nº 175 (SEO 100%): rota desconhecida = 404 DE VERDADE (antes o
// fallthrough devolvia HTTP 200 com titulo generico, sem H1 e sem
// noindex — erro classico de auditoria SEO).
http_response_code(404); layout('Página não encontrada', '<section class="box"><h1>Página não encontrada</h1><p>Este endereço não existe no AcheLinks Grupos WhatsApp. Confira o link ou volte ao início para encontrar grupos de WhatsApp por categoria.</p><p><a class="btn" href="/">Voltar ao início</a></p></section>', ['robots'=>'noindex,follow','description'=>'Página não encontrada no AcheLinks Grupos WhatsApp. Volte ao início para encontrar grupos de WhatsApp por categoria.']);
