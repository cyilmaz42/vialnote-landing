<?php
declare(strict_types=1);
// Upload of website files by Claude over HTTPS (Timme blocks nothing here, the cloud can't use SSH).
// Auth: Bearer key; only its SHA-256 lives on the server (private/deploy_key.sha256). No key file = endpoint off.
// Body: {"files":[{"path":"web/konto/konto.js","b64":"..."}], "dry":false}
// Writes only below web/ and private/ (never config, data or the key), backs up every replaced file.
require __DIR__ . '/../../private/lib.php';

$web = dirname(__DIR__);
$priv = dirname($web) . '/private';
$keyFile = $priv . '/deploy_key.sha256';
$failFile = $priv . '/data/deploy_fail.json';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(['ok' => false, 'error' => 'method'], 405);
$hash = is_file($keyFile) ? strtolower(trim((string) file_get_contents($keyFile))) : '';
if (!preg_match('/^[0-9a-f]{64}$/', $hash)) respond(['ok' => false, 'error' => 'off'], 404);

// at most 10 wrong keys per hour, then locked for the rest of the hour
$fails = is_file($failFile) ? array_filter((array) json_decode((string) file_get_contents($failFile), true), fn($t) => $t > time() - 3600) : [];
if (count($fails) >= 10) respond(['ok' => false, 'error' => 'locked'], 429);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$key = preg_match('/^Bearer\s+(\S{32,})$/', $auth, $m) ? $m[1] : '';
if ($key === '' || !hash_equals($hash, hash('sha256', $key))) {
    if (!is_dir(dirname($failFile))) mkdir(dirname($failFile), 0700, true);
    $fails[] = time();
    file_put_contents($failFile, json_encode(array_values($fails)), LOCK_EX);
    respond(['ok' => false, 'error' => 'auth'], 401);
}

$body = json_decode((string) file_get_contents('php://input'), true);
$files = is_array($body['files'] ?? null) ? $body['files'] : null;
if (!$files || count($files) > 200) respond(['ok' => false, 'error' => 'bad_request'], 400);
$dry = !empty($body['dry']);

$allowedExt = ['html', 'css', 'js', 'php', 'svg', 'xml', 'txt', 'woff2', 'png', 'jpg', 'webp', 'ico', 'json', 'webmanifest', 'mp4'];
$plan = [];
foreach ($files as $f) {
    $path = (string) ($f['path'] ?? '');
    $ok = preg_match('#^(web|private)/[A-Za-z0-9_\-][A-Za-z0-9_\-./]*$#', $path)
        && !str_contains($path, '..') && !str_contains($path, '//')
        && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $allowedExt, true)
        && !preg_match('#^private/(config|deploy_key)|^private/(data|deploy-backups)/#', $path)
        && !preg_match('#(^|/)\.#', $path)
        || in_array($path, ['web/.well-known/apple-app-site-association', 'web/.well-known/assetlinks.json'], true); // App-Verknüpfung für Passwörter und Passkeys
    $bytes = base64_decode((string) ($f['b64'] ?? ''), true);
    if (!$ok || $bytes === false) respond(['ok' => false, 'error' => 'not allowed: ' . $path], 400);
    $dest = (str_starts_with($path, 'web/') ? $web . substr($path, 3) : $priv . substr($path, 7));
    $old = is_file($dest) ? hash_file('sha256', $dest) : null;
    $plan[] = [$path, $dest, $bytes, $old !== hash('sha256', $bytes), $old === null];
}

$stamp = gmdate('Ymd-His');
$done = [];
foreach ($plan as [$path, $dest, $bytes, $changed, $new]) {
    $done[] = ['path' => $path, 'status' => $new ? 'new' : ($changed ? 'changed' : 'same')];
    if ($dry || !$changed) continue;
    if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
    if (!$new) {
        $bak = $priv . '/deploy-backups/' . $stamp . '/' . $path;
        if (!is_dir(dirname($bak))) mkdir(dirname($bak), 0700, true);
        copy($dest, $bak);
    }
    $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $bytes) === false || !rename($tmp, $dest)) { @unlink($tmp); respond(['ok' => false, 'error' => 'write failed: ' . $path, 'done' => $done], 500); }
    chmod($dest, 0644);
}
if (!$dry) {
    if (!is_dir($priv . '/data')) mkdir($priv . '/data', 0700, true);
    file_put_contents($priv . '/data/deploy.log', gmdate('c') . ' ' . json_encode($done) . "\n", FILE_APPEND | LOCK_EX);
}
respond(['ok' => true, 'dry' => $dry, 'backup' => $dry ? null : $stamp, 'files' => $done]);
