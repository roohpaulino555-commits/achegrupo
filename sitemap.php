<?php
declare(strict_types=1);
// Sitemap dinamico do AcheLinks Grupos WhatsApp (Agente de SEO): home, categorias, guias e
// grupos visiveis no ar. Servido em /sitemap.xml via regra no .htaccess.
// Correcao SEO (roteiro #115, 2026-12-28): lastmod REAL de cada pagina, sem repetir a data
// do dia em tudo. Grupos: data de cadastro do grupo. Home e categorias: data do grupo
// visivel mais recente (a pagina muda quando grupo novo entra). Guias: data real de
// publicacao de cada guia (mapa abaixo, das rodadas do Agente de SEO). Institucionais:
// data da ultima alteracao do codigo que serve essas paginas (filemtime do index.php).
require __DIR__ . '/lib.php';
security_headers(); // pedido nº 35
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
$urls = [];
$add = function (string $loc, string $freq, float $pri, ?string $last = null) use (&$urls) {
    $urls[] = [$loc, $freq, $pri, $last ?: '2026-12-22'];
};
// Grupos visiveis primeiro: as datas deles alimentam o lastmod da home e das categorias.
$rows = [];
try {
    $rows = db()->query("SELECT * FROM groups_whats WHERE status='approved' AND (link_status IS NULL OR link_status != 'broken') AND is_adult = 0 ORDER BY clicks DESC LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { /* sem grupos ainda: sitemap basico continua valido */ }
$homeLast = null;
$catLast = [];
$visRows = [];
foreach ($rows as $g) {
    if (!is_visible_on_site($g)) continue;
    $visRows[] = $g;
    $d = !empty($g['created_at']) ? substr((string)$g['created_at'], 0, 10) : null;
    if ($d === null) continue;
    if ($homeLast === null || $d > $homeLast) $homeLast = $d;
    $c = (string)($g['category'] ?? '');
    if ($c !== '' && (!isset($catLast[$c]) || $d > $catLast[$c])) $catLast[$c] = $d;
}
$add(site_base() . '/', 'daily', 1.0, $homeLast);
foreach (categories() as $c) {
    if ($c === 'Adulto 18+') continue; // area 18+ fica fora do sitemap publico
    $add(category_url($c), 'daily', 0.8, $catLast[$c] ?? '2026-12-23');
}
// Data real de publicacao de cada guia (rodadas do Agente de SEO na Central de Sites).
$guideLast = [
    'como-entrar-em-grupo-de-whatsapp' => '2026-12-22',
    'como-divulgar-grupo-de-whatsapp' => '2026-12-22',
    'como-criar-grupo-de-whatsapp' => '2026-12-22',
    'seguranca-em-grupos-de-whatsapp' => '2026-12-22',
    'grupos-de-whatsapp-de-figurinhas' => '2026-12-22',
    'grupos-de-whatsapp-de-vagas-de-emprego' => '2026-12-22',
    'grupos-de-whatsapp-de-promocoes-e-cupons' => '2026-12-23',
    'grupos-de-whatsapp-de-futebol' => '2026-12-23',
    'grupos-de-whatsapp-de-amizade' => '2026-12-23',
    'grupos-de-whatsapp-de-namoro' => '2026-12-24',
    'grupos-de-whatsapp-de-jogos' => '2026-12-24',
    'grupos-de-whatsapp-de-tecnologia' => '2026-12-25',
    'grupos-de-whatsapp-de-filmes-e-series' => '2026-12-25',
    'grupos-de-whatsapp-de-musica' => '2026-12-28',
    'grupos-de-whatsapp-de-educacao-e-cursos' => '2026-12-28',
    'grupos-de-whatsapp-de-academia-e-fitness' => '2026-12-28',
    'grupos-de-whatsapp-de-cidades' => '2026-12-30',
    'grupos-de-whatsapp-de-esportes' => '2026-12-30',
];
foreach (guides() as $slug => $g) $add(site_base() . '/guia/' . $slug . '/', 'monthly', 0.6, $guideLast[$slug] ?? '2026-12-22');
$staticLast = date('Y-m-d', (int)(@filemtime(__DIR__ . '/index.php') ?: strtotime('2026-12-22')));
$add(site_base() . '/termos/', 'monthly', 0.5, $staticLast); // pedido 100: Termos indexavel entra no sitemap
$add(site_base() . '/privacidade/', 'monthly', 0.5, $staticLast); // pedido 176: Politica de Privacidade/Cookies indexavel entra no sitemap
$add(site_base() . '/sobre/', 'monthly', 0.5, $staticLast); // pedido 178: Sobre indexavel entra no sitemap
$add(site_base() . '/contato/', 'monthly', 0.5, $staticLast); // pedido 178: Contato indexavel entra no sitemap
foreach ($visRows as $g) {
    $add(group_url($g), 'weekly', 0.7, !empty($g['created_at']) ? substr((string)$g['created_at'], 0, 10) : null);
}
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as [$loc, $freq, $pri, $last]) {
    echo '<url><loc>' . htmlspecialchars($loc, ENT_XML1, 'UTF-8') . '</loc><lastmod>' . $last . '</lastmod><changefreq>' . $freq . '</changefreq><priority>' . number_format($pri, 1) . '</priority></url>' . "\n";
}
echo '</urlset>';
