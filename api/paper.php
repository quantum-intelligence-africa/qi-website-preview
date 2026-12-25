<?php
// Gated research papers: record the request, then serve the PDF through a short-lived token.
declare(strict_types=1);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
require '/home/quantumi/t10x-analytics/lib.php';

const PAPERS = [
  'senda-voice-models' => ['file' => 'senda-voice-models.pdf', 'title' => 'SENDA Voice Models for Emerging Markets', 'name' => 'SENDA-Voice-Models-Quantum-Intelligence-2026.pdf'],
];
const PAPER_DIR = '/home/quantumi/t10x-analytics/papers/';
const NOTIFY = 'mgasa@quantumintelligence.co.tz';

function out(int $code, array $d): void { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d); exit; }
function ensure_table(PDO $db): void {
  $db->exec("CREATE TABLE IF NOT EXISTS paper_requests (
    id INT AUTO_INCREMENT PRIMARY KEY, created DATETIME NOT NULL, paper VARCHAR(64) NOT NULL,
    email VARCHAR(190) NOT NULL, name VARCHAR(120) NOT NULL DEFAULT '', org VARCHAR(160) NOT NULL DEFAULT '',
    page VARCHAR(255) NOT NULL DEFAULT '', iphash VARCHAR(64) NOT NULL DEFAULT '', ua VARCHAR(255) NOT NULL DEFAULT '',
    token CHAR(48) NOT NULL, token_exp DATETIME NOT NULL, downloads INT NOT NULL DEFAULT 0,
    UNIQUE KEY tok (token), KEY ip_t (iphash, created)) DEFAULT CHARSET=utf8mb4");
}

try { $db = t10x_db(); ensure_table($db); } catch (Throwable $e) { out(500, ['error' => 'The download service is not available right now. Please try again in a few minutes, or email communications@quantumintelligence.co.tz for a copy.']); }

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $t = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
  if (strlen($t) !== 48) { http_response_code(404); exit('Not found'); }
  $st = $db->prepare("SELECT id, paper FROM paper_requests WHERE token=? AND token_exp > NOW() LIMIT 1");
  $st->execute([$t]); $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row || !isset(PAPERS[$row['paper']])) { http_response_code(410); header('Content-Type: text/html; charset=utf-8'); exit('<p style="font-family:sans-serif">This download link has expired. <a href="/research">Request the paper again</a>.</p>'); }
  $p = PAPERS[$row['paper']]; $f = PAPER_DIR . $p['file'];
  if (!is_file($f)) { http_response_code(404); exit('Not found'); }
  $db->prepare("UPDATE paper_requests SET downloads = downloads + 1 WHERE id=?")->execute([$row['id']]);
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="' . $p['name'] . '"');
  header('Content-Length: ' . filesize($f));
  readfile($f); exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && !preg_match('#^https?://(www\.)?quantumintelligence\.co\.tz#', $origin)) out(403, ['error' => 'This form only works on quantumintelligence.co.tz.']);

$in = json_decode((string)file_get_contents('php://input', false, null, 0, 8000), true);
if (!is_array($in)) out(400, ['error' => 'Bad request']);
$paper = (string)($in['paper'] ?? '');
if (!isset(PAPERS[$paper])) out(400, ['error' => 'This paper is not available for download.']);
$email = strtolower(trim((string)($in['email'] ?? '')));
if ($email === '') out(422, ['error' => 'Please enter your work email.']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) out(422, ['error' => 'That email address is not valid. Please check it, for example name@company.com.']);
const FREE = ['gmail.com','googlemail.com','yahoo.com','yahoo.co.uk','ymail.com','hotmail.com','outlook.com','live.com','msn.com','icloud.com','me.com','mac.com','aol.com','proton.me','protonmail.com','gmx.com','gmx.net','mail.com','yandex.com','yandex.ru','zoho.com','qq.com','163.com','126.com','rocketmail.com','tutanota.com','mail.ru'];
$dom = substr(strrchr($email, '@'), 1);
if (in_array($dom, FREE, true)) out(422, ['error' => "Please use your work email. Personal addresses such as $dom are not accepted."]);
$clean = fn($v, $n) => mb_substr(trim(preg_replace('/[\r\n\t<>]+/', ' ', (string)$v)), 0, $n);
$name = $clean($in['name'] ?? '', 120); $org = $clean($in['org'] ?? '', 160); $page = $clean($in['page'] ?? '', 255);
$ip = t10x_iphash(); $ua = $clean($_SERVER['HTTP_USER_AGENT'] ?? '', 255);

$st = $db->prepare("SELECT COUNT(*) FROM paper_requests WHERE iphash=? AND created > NOW() - INTERVAL 1 HOUR");
$st->execute([$ip]);
if ((int)$st->fetchColumn() >= 15) out(429, ['error' => 'Too many requests from your network. Please wait an hour and try again.']);

$token = bin2hex(random_bytes(24));
$db->prepare("INSERT INTO paper_requests (created,paper,email,name,org,page,iphash,ua,token,token_exp) VALUES (NOW(),?,?,?,?,?,?,?,?, NOW() + INTERVAL 24 HOUR)")
   ->execute([$paper, $email, $name, $org, $page, $ip, $ua, $token]);

$title = PAPERS[$paper]['title'];
$body = "New paper download request\n\nPaper: $title\nEmail: $email\nName: " . ($name ?: '-') . "\nOrganisation: " . ($org ?: '-') . "\nPage: $page\nTime: " . date('Y-m-d H:i T') . "\n";
@mail(NOTIFY, "Paper request: $title", $body, "From: Quantum Intelligence Website <noreply@quantumintelligence.co.tz>\r\nReply-To: $email\r\nContent-Type: text/plain; charset=utf-8");

out(200, ['ok' => 1, 'url' => '/api/paper.php?t=' . $token]);
