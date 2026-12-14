<?php
declare(strict_types=1);

const CONSENT_TEXT = 'Ich möchte per E-Mail über den Start von Vialnote und den Früh-Zugang informiert werden. '
    . 'Die Einwilligung kann ich jederzeit über den Abmeldelink widerrufen.';

function cfg(string $key)
{
    static $c = null;
    if ($c === null) {
        $file = getenv('VIALNOTE_CONFIG') ?: __DIR__ . '/config.php';
        $c = require $file;
    }
    return $c[$key] ?? null;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $path = cfg('db_path');
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscribers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        status TEXT NOT NULL DEFAULT 'pending',
        confirm_token TEXT NOT NULL UNIQUE,
        unsub_token TEXT NOT NULL UNIQUE,
        consent_text TEXT NOT NULL,
        source TEXT,
        ip_hash TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        confirmed_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS feedback (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        votes TEXT NOT NULL DEFAULT '[]',
        wish TEXT,
        current_tool TEXT,
        ip_hash TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sub_ip ON subscribers(ip_hash, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_fb_ip ON feedback(ip_hash, created_at)');
    return $pdo;
}

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function require_post(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(['ok' => false, 'error' => 'method'], 405);
    if (strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) respond(['ok' => false, 'error' => 'bad_request'], 400);
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) respond(['ok' => false, 'error' => 'bad_request'], 400);
    return $body;
}

function new_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
}

// Salted per-day hash: rate limiting without storing the IP itself.
function ip_hash(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'local';
    return substr(hash('sha256', $ip . '|' . cfg('ip_salt') . '|' . gmdate('Y-m-d')), 0, 32);
}

function too_many(string $table, string $hash, int $max): bool
{
    $st = db()->prepare("SELECT COUNT(*) FROM $table WHERE ip_hash = ? AND created_at > datetime('now','-1 hour')");
    $st->execute([$hash]);
    return (int) $st->fetchColumn() >= $max;
}

function send_mail(string $to, string $subject, string $html, string $text): bool
{
    if (cfg('mail_log')) {
        file_put_contents(dirname(cfg('db_path')) . '/mail.log', "[to $to] $subject\n$text\n\n", FILE_APPEND);
        return true;
    }
    $boundary = 'b' . bin2hex(random_bytes(8));
    $from = cfg('mail_from');
    $headers = [
        'From: ' . mb_encode_mimeheader(cfg('mail_name')) . " <$from>",
        "Reply-To: $from",
        'MIME-Version: 1.0',
        "Content-Type: multipart/alternative; boundary=\"$boundary\"",
    ];
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text))
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html)) . "--$boundary--\r\n";
    // $to is validated with FILTER_VALIDATE_EMAIL before, so no header injection.
    return mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers), '-f' . $from);
}
