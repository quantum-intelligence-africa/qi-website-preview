<?php
// Research report requests. Reports are NOT downloadable from the website: visitors send a request,
// it is stored and emailed to the team, and the team shares the PDF by email after review.
declare(strict_types=1);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
require '/home/quantumi/t10x-analytics/lib.php';

const PAPERS = [
  'senda-voice-models' => ['title' => 'SENDA Voice Models (technical report v3)'],
];
const NOTIFY = 'mgasa@quantumintelligence.co.tz';
const PURPOSES = ['Research', 'Collaboration', 'Partnership/Commercial', 'Investment', 'Media', 'Other'];

function out(int $code, array $d): void { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  // Old download links no longer serve any file.
  http_response_code(410); header('Content-Type: text/html; charset=utf-8');
  exit('<p style="font-family:sans-serif">Our technical reports are shared by email on request. <a href="/research/senda-voice-models">Request the report</a>.</p>');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['error' => 'Method not allowed']);
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && !preg_match('#^https?://(www\.)?quantumintelligence\.co\.tz#', $origin)) out(403, ['error' => 'This form only works on quantumintelligence.co.tz.']);

$in = json_decode((string)file_get_contents('php://input', false, null, 0, 12000), true);
if (!is_array($in)) out(400, ['error' => 'Bad request']);

// Spam: honeypot filled, or form sent within 3 seconds of opening. Answer as if accepted.
$hp = trim((string)($in['website'] ?? ''));
$el = (int)($in['elapsed'] ?? 0);
if ($hp !== '' || ($el > 0 && $el < 3000)) out(200, ['ok' => 1]);

$paper = (string)($in['paper'] ?? '');
if (!isset(PAPERS[$paper])) out(400, ['error' => 'This report is not available.']);
$clean = fn($v, $n) => mb_substr(trim(preg_replace('/[\r\n\t<>]+/', ' ', (string)$v)), 0, $n);
$name = $clean($in['name'] ?? '', 120);
$org = $clean($in['org'] ?? '', 160);
$role = $clean($in['role'] ?? '', 300);
$country = $clean($in['country'] ?? '', 80);
$purpose = (string)($in['purpose'] ?? '');
$message = mb_substr(trim(str_replace(["\r", '<', '>'], ['', '', ''], (string)($in['message'] ?? ''))), 0, 2000);
$page = $clean($in['page'] ?? '', 255);
$email = strtolower(trim((string)($in['email'] ?? '')));

if ($name === '') out(422, ['error' => 'Please enter your full name.', 'field' => 'name']);
if ($email === '') out(422, ['error' => 'Please enter your email.', 'field' => 'email']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) out(422, ['error' => 'That email address is not valid. Please check it, for example name@company.com.', 'field' => 'email']);
$dom = substr(strrchr($email, '@'), 1);
const DISPOSABLE = ['mailinator.com','guerrillamail.com','guerrillamail.net','sharklasers.com','10minutemail.com','10minutemail.net','temp-mail.org','tempmail.com','tempmail.net','tempmailo.com','throwawaymail.com','yopmail.com','yopmail.net','getnada.com','nada.email','trashmail.com','trashmail.de','dispostable.com','maildrop.cc','mailnesia.com','mintemail.com','mohmal.com','emailondeck.com','fakeinbox.com','spamgourmet.com','mytemp.email','tempr.email','discard.email','burnermail.io','moakt.com','emailfake.com','fakemail.net','mail.tm','1secmail.com','1secmail.net','tmpmail.org','inboxkitten.com','spambox.us','mailcatch.com','getairmail.com','harakirimail.com','example.com','example.org','test.com'];
if (in_array($dom, DISPOSABLE, true)) out(422, ['error' => 'Temporary or test email addresses are not accepted.', 'field' => 'email']);
$mx = [];
if (!getmxrr($dom, $mx) || !array_filter($mx, fn($h) => $h !== '' && $h !== '.')) out(422, ['error' => "We could not find a mail server for $dom, so this address cannot receive email. Please check the spelling.", 'field' => 'email']);
if ($org === '') out(422, ['error' => 'Please enter your organisation or institution.', 'field' => 'org']);
if ($role === '') out(422, ['error' => 'Please tell us briefly who you are, for example your role.', 'field' => 'role']);
if ($country === '') out(422, ['error' => 'Please enter your country.', 'field' => 'country']);
if (!in_array($purpose, PURPOSES, true)) out(422, ['error' => 'Please choose the purpose of your request.', 'field' => 'purpose']);
if (mb_strlen($message) < 10) out(422, ['error' => 'Please add a short message about why you would like the report.', 'field' => 'message']);

try {
  $db = t10x_db();
  $db->exec("CREATE TABLE IF NOT EXISTS report_requests (
    id INT AUTO_INCREMENT PRIMARY KEY, created DATETIME NOT NULL, paper VARCHAR(64) NOT NULL,
    name VARCHAR(120) NOT NULL, email VARCHAR(190) NOT NULL, org VARCHAR(160) NOT NULL, role VARCHAR(300) NOT NULL,
    country VARCHAR(80) NOT NULL, purpose VARCHAR(40) NOT NULL, message TEXT NOT NULL, page VARCHAR(255) NOT NULL DEFAULT '',
    iphash VARCHAR(64) NOT NULL DEFAULT '', ua VARCHAR(255) NOT NULL DEFAULT '', mailed TINYINT NOT NULL DEFAULT 0,
    KEY ip_t (iphash, created)) DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) { $db = null; }

$ip = t10x_iphash(); $ua = $clean($_SERVER['HTTP_USER_AGENT'] ?? '', 255);
if ($db) {
  $st = $db->prepare("SELECT COUNT(*) FROM report_requests WHERE iphash=? AND created > NOW() - INTERVAL 1 HOUR");
  $st->execute([$ip]);
  if ((int)$st->fetchColumn() >= 8) out(429, ['error' => 'Too many requests from your network. Please wait an hour and try again.']);
}

$title = PAPERS[$paper]['title'];
$subj = 'Technical report request: ' . $name . ' - ' . $purpose;
$body = "New technical report request\n\nReport: $title\n\nName: $name\nEmail: $email\nOrganisation: $org\nRole/profile: $role\nCountry: $country\nPurpose: $purpose\n\nMessage:\n$message\n\nPage: $page\nTime: " . date('Y-m-d H:i T') . "\n\nReply to this email to send the report.\n";
$encSubj = '=?UTF-8?B?' . base64_encode($subj) . '?=';
$sent = @mail(NOTIFY, $encSubj, $body, "From: Quantum Intelligence Website <noreply@quantumintelligence.co.tz>\r\nReply-To: $email\r\nContent-Type: text/plain; charset=utf-8", '-fnoreply@quantumintelligence.co.tz');

if ($db) {
  $db->prepare("INSERT INTO report_requests (created,paper,name,email,org,role,country,purpose,message,page,iphash,ua,mailed) VALUES (NOW(),?,?,?,?,?,?,?,?,?,?,?,?)")
     ->execute([$paper, $name, $email, $org, $role, $country, $purpose, $message, $page, $ip, $ua, $sent ? 1 : 0]);
}
if (!$sent && !$db) out(500, ['error' => 'We could not send your request just now. Please try again in a few minutes, or email communications@quantumintelligence.co.tz.']);
out(200, ['ok' => 1]);
