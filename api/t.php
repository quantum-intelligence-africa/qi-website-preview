<?php
// Training10x analytics collector. Receives batches from src/lib/track.ts.
declare(strict_types=1);
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('{}'); }

$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|curl|wget|python|httpclient/i', $ua)) exit('{"ok":0}');
if (($_COOKIE['qi_internal'] ?? '') === '1') exit('{"ok":0}');
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && !preg_match('#^https?://(www\.)?quantumintelligence\.co\.tz#', $origin)) { http_response_code(403); exit('{}'); }

$raw = file_get_contents('php://input', false, null, 0, 64000);
$in = json_decode($raw ?: '', true);
if (!is_array($in) || empty($in['vid']) || empty($in['sid']) || empty($in['ev']) || !is_array($in['ev'])) { http_response_code(400); exit('{}'); }

require '/home/quantumi/t10x-analytics/lib.php';
try {
  $db = t10x_db();
  $vid = s(preg_replace('/[^a-z0-9]/', '', (string)$in['vid']), 24);
  $sid = s(preg_replace('/[^a-z0-9]/', '', (string)$in['sid']), 24);
  $nv = !empty($in['nv']) ? 1 : 0;
  $c = is_array($in['ctx'] ?? null) ? $in['ctx'] : [];
  $evs = array_slice($in['ev'], 0, 50);

  $maxTs = 0; foreach ($evs as $e) $maxTs = max($maxTs, (int)($e['ts'] ?? 0));
  $skew = $maxTs > 0 ? (int)(microtime(true) * 1000) - $maxTs : 0;

  // session row
  $ref = s($c['ref'] ?? '', 255);
  $refHost = $ref !== '' ? s(preg_replace('/^www\./', '', (string)parse_url($ref, PHP_URL_HOST)), 120) : '';
  $us = s($c['us'] ?? '', 80); $um = s($c['um'] ?? '', 80); $uc = s($c['uc'] ?? '', 120);
  $tz = s($c['tz'] ?? '', 48);
  $channel = t10x_channel($refHost, $us, $um, !empty($c['gclid']), !empty($c['fbclid']));
  $db->prepare("INSERT INTO sessions (sid,vid,nv,started,last_seen,landing,referrer,ref_host,channel,utm_source,utm_medium,utm_campaign,device,os,browser,screen,lang,tz,country,conn)
    VALUES (?,?,?,NOW(),NOW(),?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE last_seen=NOW()")
    ->execute([$sid, $vid, $nv, s($c['land'] ?? '', 255), $ref, $refHost, $channel, $us, $um, $uc,
      s($c['dev'] ?? '', 10), s($c['os'] ?? '', 16), s($c['br'] ?? '', 20), s($c['sc'] ?? '', 16), s($c['lang'] ?? '', 16), $tz,
      t10x_country($tz, (string)($c['lang'] ?? '')), s($c['conn'] ?? '', 8)]);

  // location: only for visitors who accepted cookies, once per session
  $cs = !empty($c['cs']) ? 1 : 0;
  if ($cs) {
    $st = $db->prepare("SELECT consent, city FROM sessions WHERE sid=?"); $st->execute([$sid]); $row = $st->fetch();
    if ($row && !(int)$row['consent']) {
      $g = t10x_geo(t10x_ip());
      $db->prepare("UPDATE sessions SET consent=1, city=?, region=?, ip_country=?, lat=?, lon=? WHERE sid=?")
        ->execute([$g['city'] ?? '', $g['region'] ?? '', $g['country'] ?? '', $g['lat'] ?? null, $g['lon'] ?? null, $sid]);
      if (!empty($g['country'])) $db->prepare("UPDATE sessions SET country=? WHERE sid=?")->execute([$g['country'], $sid]);
    }
  }

  $ins = $db->prepare("INSERT INTO events (ts,vid,sid,nv,type,path,title,label,val,val2,tag,txt,href,elid,meta) VALUES (FROM_UNIXTIME(?),?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
  $pv = 0; $eng = 0; $scroll = 0; $conv = 0; $exit = '';
  $allowed = ['pageview','page_end','engage','scroll','click','cta','call','email','whatsapp','outbound','download','form_start','form_submit','rage_click','dead_click','copy','js_error','vitals','not_found','custom','consent'];
  foreach ($evs as $e) {
    if (!is_array($e)) continue;
    $type = s($e['t'] ?? '', 20);
    if (!in_array($type, $allowed, true)) continue;
    $ts = (((int)($e['ts'] ?? 0)) + $skew) / 1000;
    if ($ts < time() - 86400 || $ts > time() + 60) $ts = time();
    $path = s(strtok((string)($e['p'] ?? ''), '?#') ?: '', 255);
    $meta = isset($e['m']) && is_array($e['m']) ? s(json_encode($e['m'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 2000) : null;
    $ins->execute([$ts, $vid, $sid, $nv, $type, $path, s($e['ti'] ?? '', 200), s($e['l'] ?? '', 255), iv($e['v'] ?? null), iv($e['v2'] ?? null),
      s($e['tag'] ?? '', 16), s($e['tx'] ?? '', 160), s($e['h'] ?? '', 255), s($e['id'] ?? '', 64), $meta]);
    if ($type === 'pageview') { $pv++; $exit = $path; }
    if ($type === 'engage') $eng += max(0, min(15, (int)($e['v'] ?? 0)));
    if ($type === 'scroll') $scroll = max($scroll, (int)($e['v'] ?? 0));
    if (in_array($type, ['form_submit','cta','call','email','whatsapp'], true)) $conv = 1;
  }
  $db->prepare("UPDATE sessions SET last_seen=NOW(), pageviews=pageviews+?, engaged_s=engaged_s+?, events=events+?, max_scroll=GREATEST(max_scroll,?), converted=GREATEST(converted,?)" . ($exit !== '' ? ", exit_path=?" : "") . " WHERE sid=?")
    ->execute(array_merge([$pv, $eng, count($evs), $scroll, $conv], $exit !== '' ? [$exit] : [], [$sid]));
  echo '{"ok":1}';
} catch (Throwable $t) {
  if (str_contains($t->getMessage(), "doesn't exist")) { try { t10x_migrate(); } catch (Throwable) {} }
  error_log('t10x: ' . $t->getMessage());
  http_response_code(500); echo '{"ok":0}';
}
