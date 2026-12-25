<?php
declare(strict_types=1);
// Sitemap dinamico do AcheLinks Grupos WhatsApp (Agente de SEO): home, categorias, guias e
// grupos visiveis no ar. Servido em /sitemap.xml via regra no .htaccess.
require __DIR__ . '/lib.php';
security_headers(); // pedido nº 35
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=300'); // pedido nº 232 (item 4): sitemap DINÂMICO — regenerado do banco a cada requisição, então grupo publicado/aprovado entra sozinho na próxima leitura; cache curto (5 min) só pra não pesar no servidor.
$urls = [];
$add = function (string $loc, string $freq, float $pri, ?string $last = null) use (&$urls) {
    $urls[] = [$loc, $freq, $pri, $last ?: date('Y-m-d')];
};
$add(site_base() . '/', 'daily', 1.0);
foreach (categories() as $c) {
    if ($c === 'Adulto 18+') continue; // area 18+ fica fora do sitemap publico
    $add(category_url($c), 'daily', 0.8);
}
foreach (guides() as $slug => $g) $add(site_base() . '/guia/' . $slug . '/', 'monthly', 0.6);
$add(site_base() . '/termos/', 'monthly', 0.5); // pedido 100: Termos indexavel entra no sitemap
$add(site_base() . '/privacidade/', 'monthly', 0.5); // pedido 176: Politica de Privacidade/Cookies indexavel entra no sitemap
$add(site_base() . '/sobre/', 'monthly', 0.5); // pedido 178: Sobre indexavel entra no sitemap
$add(site_base() . '/contato/', 'monthly', 0.5); // pedido 178: Contato indexavel entra no sitemap
try {
    $rows = db()->query("SELECT * FROM groups_whats WHERE status='approved' AND (link_status IS NULL OR link_status != 'broken') AND is_adult = 0 ORDER BY clicks DESC LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $g) {
        if (!is_visible_on_site($g)) continue;
        // Pedido nº 232 (item 3): foto do grupo entra no sitemap de imagens com título descritivo 'grupo de whatsapp <nome>' (a foto externa do WhatsApp não dá pra renomear o arquivo; o título cumpre o papel descritivo, invisível pro visitante).
        $img232 = null;
        $ph232 = trim((string)($g['photo_url'] ?? ''));
        if ($ph232 !== '' && !str_starts_with($ph232, 'data:')) {
            $img232 = [str_starts_with($ph232, 'http') ? $ph232 : site_base() . '/' . ltrim($ph232, '/'), 'grupo de whatsapp ' . (string)$g['name']];
        }
        $urls[] = [group_url($g), 'weekly', 0.7, !empty($g['created_at']) ? substr($g['created_at'], 0, 10) : date('Y-m-d'), $img232];
    }
} catch (Throwable $e) { /* sem grupos ainda: sitemap basico continua valido */ }
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
foreach ($urls as $u232) {
    [$loc, $freq, $pri, $last] = $u232; $img232 = $u232[4] ?? null;
    echo '<url><loc>' . htmlspecialchars($loc, ENT_XML1, 'UTF-8') . '</loc><lastmod>' . $last . '</lastmod><changefreq>' . $freq . '</changefreq><priority>' . number_format($pri, 1) . '</priority>';
    if ($img232) echo '<image:image><image:loc>' . htmlspecialchars($img232[0], ENT_XML1, 'UTF-8') . '</image:loc><image:title>' . htmlspecialchars($img232[1], ENT_XML1, 'UTF-8') . '</image:title></image:image>';
    echo '</url>' . "\n";
}
echo '</urlset>';
