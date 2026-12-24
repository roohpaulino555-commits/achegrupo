<?php
// TEMPORARIO (pedido 160): diagnostico da sonda NESTE servidor. Apagar apos uso.
declare(strict_types=1);
if (($_GET['t'] ?? '') !== 'd160-9f3k7') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
$out = [];
$marker = __DIR__ . '/data/fotos160.json';
$out['marcador_fotos160'] = is_file($marker) ? json_decode((string)@file_get_contents($marker), true) : null;
try {
  $pdo = db();
  $out['sem_foto_total'] = (int)$pdo->query("SELECT COUNT(*) FROM groups_whats WHERE status='approved' AND (photo_url IS NULL OR photo_url='')")->fetchColumn();
  $out['com_foto_total'] = (int)$pdo->query("SELECT COUNT(*) FROM groups_whats WHERE status='approved' AND photo_url<>''")->fetchColumn();
  $st = $pdo->query("SELECT id,name,invite_url FROM groups_whats WHERE status='approved' AND (photo_url IS NULL OR photo_url='') ORDER BY id ASC LIMIT 5");
  $out['primeiros_sem_foto'] = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $out['db_erro'] = $e->getMessage(); }
if (($_GET['all'] ?? '') === '1') {
  try {
    $st2 = db()->query("SELECT id,name,invite_url FROM groups_whats WHERE status='approved' AND (photo_url IS NULL OR photo_url='') ORDER BY id ASC");
    $out['todos_sem_foto'] = $st2->fetchAll(PDO::FETCH_ASSOC);
  } catch (Throwable $e) { $out['all_erro'] = $e->getMessage(); }
}
$p = probe_invite('https://chat.whatsapp.com/C10k7zADR1zDI8wzZ7JkNx');
$out['sonda_cupom'] = ['verdict'=>$p['verdict'],'name'=>$p['name'],'photo_url'=>$p['photo_url'],'foto_real'=>is_real_invite_photo((string)$p['photo_url'])];
$ch = curl_init('https://chat.whatsapp.com/C10k7zADR1zDI8wzZ7JkNx');
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5,CURLOPT_TIMEOUT=>20,CURLOPT_USERAGENT=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8','Accept-Language: pt-BR,pt;q=0.9,en;q=0.8']]);
$html = curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $err=curl_error($ch); curl_close($ch);
$og=''; if(is_string($html)&&preg_match('/property="og:image"\s+content="([^"]+)"/i',$html,$m)) $og=$m[1];
$out['fetch_chrome'] = ['http'=>$code,'len'=>is_string($html)?strlen($html):0,'og_image'=>$og,'erro'=>$err];
echo json_encode($out, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
