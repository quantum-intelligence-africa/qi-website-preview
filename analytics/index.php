<?php
// Training10x analytics: team sign-in and dashboard shell.
declare(strict_types=1);
require '/home/quantumi/t10x-analytics/lib.php';
session_name('qi_an'); session_set_cookie_params(['lifetime' => 0, 'path' => '/analytics', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY');

if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: /analytics'); exit; }

$err = '';
if (empty($_SESSION['user']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    t10x_migrate();
    $db = t10x_db(); $ip = t10x_iphash();
    $st = $db->prepare("SELECT COUNT(*) FROM login_fail WHERE ip=? AND ts > NOW() - INTERVAL 15 MINUTE"); $st->execute([$ip]);
    if ((int)$st->fetchColumn() >= 5) { $err = 'Too many attempts. Try again in 15 minutes.'; }
    elseif (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { $err = 'Your session expired. Please try again.'; }
    else {
      $email = strtolower(trim((string)($_POST['email'] ?? '')));
      $hash = t10x_cfg()['users'][$email] ?? null;
      if ($hash && password_verify((string)($_POST['password'] ?? ''), $hash)) {
        session_regenerate_id(true);
        $_SESSION['user'] = $email;
        // stop the team's own visits from counting
        setcookie('qi_internal', '1', ['expires' => time() + 31536000, 'path' => '/', 'secure' => true, 'samesite' => 'Lax']);
        header('Location: /analytics'); exit;
      }
      $db->prepare("INSERT INTO login_fail (ip, ts) VALUES (?, NOW())")->execute([$ip]);
      usleep(400000);
      $err = 'That email or password is not right.';
    }
  } catch (Throwable $t) { error_log('t10x login: ' . $t->getMessage()); $err = 'Sign-in is unavailable right now.'; }
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$signedIn = !empty($_SESSION['user']);
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title><?= $signedIn ? 'Analytics' : 'Sign in' ?> · Quantum Intelligence</title>
<link rel="icon" href="/favicon.ico">
<link rel="stylesheet" href="/analytics/app.css?v=4">
</head><body>
<?php if (!$signedIn): ?>
<main class="login">
  <form method="post" class="card" autocomplete="on">
    <img src="/uploads/logo.png" alt="" class="logo" onerror="this.remove()">
    <h1>Website analytics</h1>
    <p class="muted">Quantum Intelligence team only.</p>
    <?php if ($err): ?><p class="err"><?= htmlspecialchars($err) ?></p><?php endif; ?>
    <label>Email<input name="email" type="email" required autofocus value="<?= htmlspecialchars((string)($_POST['email'] ?? '')) ?>"></label>
    <label>Password<input name="password" type="password" required></label>
    <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
    <button>Sign in</button>
  </form>
</main>
<?php else: ?>
<div id="app" data-user="<?= htmlspecialchars($_SESSION['user']) ?>"></div>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="/analytics/app.js?v=4"></script>
<?php endif; ?>
</body></html>
