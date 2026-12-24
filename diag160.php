<?php
// TEMPORARIO (pedido nº 160): testa estrategias de busca da pagina do
// convite NESTE servidor e mostra codigo HTTP, tamanho e og:image de
// cada uma. APAGAR apos o uso.
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
$code = 'C10k7zADR1zDI8wzZ7JkNx'; // Cupom Expresso (tem foto real)
$url = 'https://chat.whatsapp.com/' . $code;
$chromeUA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$out = [];
$og = function ($html) {
    if (!is_string($html) || $html === '') return ['len' => 0, 'og_image' => ''];
    $img = '';
    if (preg_match('/property="og:image"\s+content="([^"]+)"/i', $html, $m)) $img = $m[1];
    return ['len' => strlen($html), 'og_image' => $img];
};
$try = function (string $label, callable $fn) use (&$out, $og) {
    $t = microtime(true);
    [$html, $codeHttp, $err] = $fn();
    $r = $og($html);
    $out[$label] = ['http' => $codeHttp, 'len' => $r['len'], 'og_image' => $r['og_image'], 'erro' => $err, 'seg' => round(microtime(true) - $t, 2)];
};
$base = function ($u, $ua, $headers = [], $http11 = false) {
    $ch = curl_init($u);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => $ua];
    if ($headers) $opts[CURLOPT_HTTPHEADER] = $headers;
    if ($http11) $opts[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_1_1;
    curl_setopt_array($ch, $opts);
    $html = curl_exec($ch);
    $c = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $e = curl_error($ch);
    curl_close($ch);
    return [$html, $c, $e];
};
$try('A_atual', fn() => $base($url, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (compatible; AcheGrupo/1.0)'));
$try('B_chrome_headers_http11', fn() => $base($url, $chromeUA, ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: pt-BR,pt;q=0.9,en;q=0.8'], true));
$try('C_invite_path', fn() => $base('https://chat.whatsapp.com/invite/' . $code, $chromeUA));
$try('D_file_get_contents', function () use ($url, $chromeUA) {
    $ctx = stream_context_create(['http' => ['header' => "User-Agent: $chromeUA\r\n", 'timeout' => 20, 'follow_location' => 1],
        'ssl' => ['verify_peer' => true]]);
    $html = @file_get_contents($url, false, $ctx);
    $c = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $c = (int)$m[1];
    return [$html === false ? '' : $html, $c, $html === false ? 'file_get_contents falhou' : ''];
});
$try('E_googlebot_ua', fn() => $base($url, 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
