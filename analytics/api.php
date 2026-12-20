<?php
// Training10x analytics: dashboard data. Requires a signed-in team session.
declare(strict_types=1);
require '/home/quantumi/t10x-analytics/lib.php';
session_name('qi_an'); session_set_cookie_params(['lifetime' => 0, 'path' => '/analytics', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('Content-Type: application/json'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
if (empty($_SESSION['user'])) { http_response_code(401); exit('{"error":"auth"}'); }
session_write_close();

$db = t10x_db();
$q = function (string $sql, array $p = []) use ($db): array { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(); };
$one = fn(string $sql, array $p = []) => ($q($sql, $p)[0] ?? []);

$r = $_GET['r'] ?? 'all';
$filterPath = isset($_GET['path']) && $_GET['path'] !== '' ? substr((string)$_GET['path'], 0, 255) : null;

if ($r === 'live') {
  $out = [];
  $out['active'] = (int)($one("SELECT COUNT(DISTINCT vid) n FROM sessions WHERE last_seen >= NOW() - INTERVAL 5 MINUTE")['n'] ?? 0);
  $out['active30'] = (int)($one("SELECT COUNT(DISTINCT vid) n FROM sessions WHERE last_seen >= NOW() - INTERVAL 30 MINUTE")['n'] ?? 0);
  $out['pages'] = $q("SELECT e.path, COUNT(DISTINCT e.vid) users FROM events e WHERE e.ts >= NOW() - INTERVAL 5 MINUTE AND e.type IN ('pageview','engage','scroll') GROUP BY e.path ORDER BY users DESC LIMIT 10");
  $out['where'] = $q("SELECT s.country, s.device, COUNT(DISTINCT s.vid) users FROM sessions s WHERE s.last_seen >= NOW() - INTERVAL 5 MINUTE GROUP BY s.country, s.device ORDER BY users DESC LIMIT 10");
  $out['perMinute'] = $q("SELECT DATE_FORMAT(ts,'%H:%i') m, SUM(type='pageview') pv, COUNT(DISTINCT vid) users FROM events WHERE ts >= NOW() - INTERVAL 30 MINUTE GROUP BY m ORDER BY m");
  $out['feed'] = $q("SELECT DATE_FORMAT(e.ts,'%H:%i:%s') t, e.type, e.path, e.txt, e.val, e.label, s.country, s.device, s.channel, RIGHT(e.vid,5) v
    FROM events e LEFT JOIN sessions s ON s.sid=e.sid WHERE e.ts >= NOW() - INTERVAL 60 MINUTE AND e.type NOT IN ('engage','page_end','vitals')
    ORDER BY e.id DESC LIMIT 60");
  $out['now'] = date('Y-m-d H:i:s');
  echo json_encode($out); exit;
}

// date range (EAT)
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-6 days'));
$a = "$from 00:00:00"; $b = "$to 23:59:59";
$days = max(1, (int)round((strtotime($to) - strtotime($from)) / 86400) + 1);
$pa = date('Y-m-d 00:00:00', strtotime("$from -$days days")); $pb = date('Y-m-d 23:59:59', strtotime("$from -1 day"));
$W = "ts BETWEEN ? AND ?"; $P = [$a, $b];
$PW = $filterPath ? " AND path = ?" : ""; $PP = $filterPath ? [$filterPath] : [];

$kpi = function (string $x, string $y) use ($one): array {
  $s = $one("SELECT COUNT(*) sessions, COUNT(DISTINCT vid) visitors, COUNT(DISTINCT CASE WHEN nv=1 THEN vid END) new_visitors,
    SUM(pageviews) pageviews, AVG(engaged_s) avg_engaged, SUM(engaged_s >= 10 OR pageviews >= 2 OR converted=1) engaged_sessions,
    SUM(converted) conversions, AVG(max_scroll) avg_scroll
    FROM sessions WHERE started BETWEEN ? AND ?", [$x, $y]);
  $n = max(1, (int)$s['sessions']);
  if ((int)$s['sessions'] === 0) $s['engaged_sessions'] = 0;
  return [
    'visitors' => (int)$s['visitors'], 'new_visitors' => (int)$s['new_visitors'], 'sessions' => (int)$s['sessions'],
    'pageviews' => (int)$s['pageviews'], 'pages_per_session' => round(((int)$s['pageviews']) / $n, 2),
    'avg_engaged_s' => (int)round((float)$s['avg_engaged']), 'engagement_rate' => round(100 * (int)$s['engaged_sessions'] / $n, 1),
    'bounce_rate' => (int)$s['sessions'] ? round(100 - 100 * (int)$s['engaged_sessions'] / $n, 1) : 0, 'conversions' => (int)$s['conversions'],
    'conversion_rate' => round(100 * (int)$s['conversions'] / $n, 2), 'avg_scroll' => (int)round((float)$s['avg_scroll']),
  ];
};

$o = ['range' => compact('from', 'to', 'days')];
$o['kpi'] = $kpi($a, $b);
$o['kpi_prev'] = $kpi($pa, $pb);

$o['trend'] = $days <= 2
  ? $q("SELECT DATE_FORMAT(started,'%m-%d %H:00') k, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, SUM(pageviews) pageviews, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY k ORDER BY k", $P)
  : $q("SELECT DATE(started) k, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, SUM(pageviews) pageviews, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY k ORDER BY k", $P);
$o['heatmap'] = $q("SELECT WEEKDAY(ts) d, HOUR(ts) h, COUNT(*) n FROM events WHERE type='pageview' AND $W GROUP BY d, h", $P);

$o['pages'] = $q("SELECT p.path, MAX(p.title) title, p.views, p.visitors, COALESCE(g.eng,0) engaged_total, ROUND(COALESCE(g.eng,0)/p.views) avg_engaged_s,
    COALESCE(sc.s75,0) reached75, COALESCE(x.exits,0) exits, COALESCE(en.ent,0) entrances
  FROM (SELECT path, MAX(title) title, COUNT(*) views, COUNT(DISTINCT vid) visitors FROM events WHERE type='pageview' AND $W GROUP BY path) p
  LEFT JOIN (SELECT path, SUM(LEAST(val,15)) eng FROM events WHERE type='engage' AND $W GROUP BY path) g ON g.path=p.path
  LEFT JOIN (SELECT path, COUNT(DISTINCT CONCAT(sid,'-',val)) s75 FROM events WHERE type='scroll' AND val=75 AND $W GROUP BY path) sc ON sc.path=p.path
  LEFT JOIN (SELECT exit_path path, COUNT(*) exits FROM sessions WHERE started BETWEEN ? AND ? GROUP BY exit_path) x ON x.path=p.path
  LEFT JOIN (SELECT landing path, COUNT(*) ent FROM sessions WHERE started BETWEEN ? AND ? GROUP BY landing) en ON en.path=p.path
  GROUP BY p.path ORDER BY p.views DESC LIMIT 60", array_merge($P, $P, $P, $P, $P));

$o['landing'] = $q("SELECT landing path, COUNT(*) sessions, ROUND(100*SUM(engaged_s>=10 OR pageviews>=2 OR converted=1)/COUNT(*),1) engagement_rate,
  ROUND(AVG(engaged_s)) avg_engaged_s, ROUND(AVG(pageviews),1) pages, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY landing ORDER BY sessions DESC LIMIT 25", $P);
$o['exits'] = $q("SELECT exit_path path, COUNT(*) sessions FROM sessions WHERE started BETWEEN ? AND ? AND exit_path<>'' GROUP BY exit_path ORDER BY sessions DESC LIMIT 15", $P);

$o['channels'] = $q("SELECT channel k, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, ROUND(100*SUM(engaged_s>=10 OR pageviews>=2 OR converted=1)/COUNT(*),1) engagement_rate, ROUND(AVG(engaged_s)) avg_engaged_s, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY channel ORDER BY sessions DESC", $P);
$o['referrers'] = $q("SELECT ref_host k, COUNT(*) sessions, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? AND ref_host<>'' GROUP BY ref_host ORDER BY sessions DESC LIMIT 20", $P);
$o['campaigns'] = $q("SELECT CONCAT_WS(' / ', NULLIF(utm_source,''), NULLIF(utm_medium,''), NULLIF(utm_campaign,'')) k, COUNT(*) sessions, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? AND (utm_source<>'' OR utm_campaign<>'') GROUP BY k ORDER BY sessions DESC LIMIT 20", $P);

foreach (['country' => 'countries', 'device' => 'devices', 'os' => 'os', 'browser' => 'browsers', 'screen' => 'screens', 'lang' => 'languages', 'conn' => 'connections'] as $col => $key) {
  $o[$key] = $q("SELECT $col k, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, ROUND(AVG(engaged_s)) avg_engaged_s, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY $col ORDER BY sessions DESC LIMIT 15", $P);
}
$o['loyalty'] = $q("SELECT CASE WHEN nv=1 THEN 'New' ELSE 'Returning' END k, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, ROUND(AVG(engaged_s)) avg_engaged_s, ROUND(AVG(pageviews),1) pages, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? GROUP BY k", $P);

$o['clicks'] = $q("SELECT type, txt, path, MAX(href) href, COUNT(*) n, COUNT(DISTINCT vid) users FROM events WHERE type IN ('click','cta','call','email','whatsapp','outbound','download') AND $W $PW GROUP BY type, txt, path ORDER BY n DESC LIMIT 50", array_merge($P, $PP));
$o['actions'] = $q("SELECT type k, COUNT(*) n, COUNT(DISTINCT vid) users FROM events WHERE type IN ('cta','call','email','whatsapp','outbound','download','form_start','form_submit','copy') AND $W GROUP BY type ORDER BY n DESC", $P);
$dev = in_array($_GET['dev'] ?? '', ['desktop','mobile','tablet'], true) ? $_GET['dev'] : 'desktop';
$o['click_map'] = $q("SELECT e.val x, e.val2 y FROM events e JOIN sessions s ON s.sid=e.sid WHERE e.type IN ('click','cta','call','email','whatsapp','outbound','download','dead_click','rage_click') AND e.ts BETWEEN ? AND ? AND e.path = ? AND s.device = ? AND e.val IS NOT NULL LIMIT 5000", array_merge($P, [$filterPath ?? '/', $dev]));
$o['click_dev'] = $dev;
$o['cities'] = $q("SELECT city, region, country, ROUND(AVG(lat),2) lat, ROUND(AVG(lon),2) lon, COUNT(*) sessions, COUNT(DISTINCT vid) visitors, ROUND(AVG(engaged_s)) avg_engaged_s, SUM(converted) conversions FROM sessions WHERE started BETWEEN ? AND ? AND consent=1 AND lat IS NOT NULL GROUP BY city, region, country ORDER BY sessions DESC LIMIT 300", $P);
$o['consent'] = $q("SELECT label k, COUNT(DISTINCT vid) visitors FROM events WHERE type='consent' AND $W GROUP BY label", $P);
$o['scroll'] = $q("SELECT path, SUM(val=25) s25, SUM(val=50) s50, SUM(val=75) s75, SUM(val=90) s90, SUM(val=100) s100 FROM events WHERE type='scroll' AND $W GROUP BY path ORDER BY s25 DESC LIMIT 25", $P);
$o['flows'] = $q("SELECT label src, path dst, COUNT(*) n FROM events WHERE type='pageview' AND label<>'' AND $W GROUP BY src, dst ORDER BY n DESC LIMIT 30", $P);
$o['forms'] = $q("SELECT path, SUM(type='form_start') starts, SUM(type='form_submit') submits FROM events WHERE type IN ('form_start','form_submit') AND $W GROUP BY path ORDER BY starts DESC", $P);
$o['funnel'] = $one("SELECT COUNT(*) s, SUM(pageviews>=2) two_pages, SUM(engaged_s>=30) engaged30,
  SUM(sid IN (SELECT DISTINCT sid FROM events WHERE type='pageview' AND path LIKE '/contact%' AND $W)) contact_view,
  SUM(sid IN (SELECT DISTINCT sid FROM events WHERE type='form_start' AND $W)) form_start,
  SUM(converted) converted FROM sessions WHERE started BETWEEN ? AND ?", array_merge($P, $P, $P));
$o['articles'] = $q("SELECT p.path, p.views, p.visitors, ROUND(COALESCE(g.eng,0)/p.views) avg_engaged_s, ROUND(100*COALESCE(sc.n,0)/p.views) read_75_pct
  FROM (SELECT path, COUNT(*) views, COUNT(DISTINCT vid) visitors FROM events WHERE type='pageview' AND path LIKE '/blog/%' AND $W GROUP BY path) p
  LEFT JOIN (SELECT path, SUM(LEAST(val,15)) eng FROM events WHERE type='engage' AND path LIKE '/blog/%' AND $W GROUP BY path) g ON g.path=p.path
  LEFT JOIN (SELECT path, COUNT(DISTINCT sid) n FROM events WHERE type='scroll' AND val=75 AND path LIKE '/blog/%' AND $W GROUP BY path) sc ON sc.path=p.path
  ORDER BY p.views DESC", array_merge($P, $P, $P));

$o['quality'] = [
  'rage' => $q("SELECT path, txt, tag, COUNT(*) n FROM events WHERE type='rage_click' AND $W GROUP BY path, txt, tag ORDER BY n DESC LIMIT 15", $P),
  'dead' => $q("SELECT path, txt, tag, COUNT(*) n FROM events WHERE type='dead_click' AND $W AND txt<>'' GROUP BY path, txt, tag ORDER BY n DESC LIMIT 15", $P),
  'errors' => $q("SELECT txt, href, path, COUNT(*) n, COUNT(DISTINCT vid) users FROM events WHERE type='js_error' AND $W GROUP BY txt, href, path ORDER BY n DESC LIMIT 15", $P),
  'not_found' => $q("SELECT label path, MAX(txt) referrer, COUNT(*) n FROM events WHERE type='not_found' AND $W GROUP BY label ORDER BY n DESC LIMIT 15", $P),
];
// web vitals: p75 approximation by ordering
$vit = $q("SELECT path, val lcp, val2 inp, CAST(label AS SIGNED) cls FROM events WHERE type='vitals' AND $W", $P);
$by = [];
foreach ($vit as $v) { $by[$v['path']]['lcp'][] = (int)$v['lcp']; $by[$v['path']]['inp'][] = (int)$v['inp']; $by[$v['path']]['cls'][] = (int)$v['cls']; }
$p75 = function (array $xs): int { sort($xs); return $xs ? $xs[(int)floor(0.75 * (count($xs) - 1))] : 0; };
$vitals = [];
foreach ($by as $path => $m) $vitals[] = ['path' => $path, 'n' => count($m['lcp']), 'lcp' => $p75($m['lcp']), 'inp' => $p75($m['inp']), 'cls' => round($p75($m['cls']) / 1000, 3)];
usort($vitals, fn($x, $y) => $y['n'] <=> $x['n']);
$o['vitals'] = array_slice($vitals, 0, 20);

$o['sessions'] = $q("SELECT s.sid, DATE_FORMAT(s.started,'%Y-%m-%d %H:%i') started, s.country, s.device, s.os, s.browser, s.channel, s.ref_host, s.landing, s.pageviews, s.engaged_s, s.converted, s.nv,
  (SELECT GROUP_CONCAT(e.path ORDER BY e.id SEPARATOR ' → ') FROM events e WHERE e.sid=s.sid AND e.type='pageview') journey
  FROM sessions s WHERE s.started BETWEEN ? AND ? ORDER BY s.started DESC LIMIT 40", $P);

echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
