<?php
declare(strict_types=1);
// Backend für die Vialnote-App: Konten, Sync, KI-Coach. Wird von web/api/app/*.php geladen.
require __DIR__ . '/lib.php';

// Die App schickt ein Bearer-Token, keine Cookies: offenes CORS ist daher unkritisch (nötig für die Web-Vorschau).
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const AI_LIMITS = ['pro' => 150, 'lifetime' => 30, 'free' => 0]; // Coach-Nachrichten pro Monat, keine Gratis-Stufe; per config 'ai_limits' änderbar
const COMP_EMAILS = ['review@vialnote.de'];
const MAX_BLOB = 3_000_000; // Bytes je Nutzer-Datensatz

function app_db(): PDO
{
    static $done = false;
    $db = db();
    if ($done) return $db;
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec("CREATE TABLE IF NOT EXISTS app_users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        pw_hash TEXT NOT NULL,
        verified INTEGER NOT NULL DEFAULT 0,
        verify_token TEXT,
        reset_hash TEXT, reset_until TEXT,
        ai_consent_at TEXT,
        health_consent_at TEXT,
        plan TEXT NOT NULL DEFAULT 'free', plan_checked_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    if (!in_array('health_consent_at', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec('ALTER TABLE app_users ADD COLUMN health_consent_at TEXT'); // Testdatenbanken von vor dieser Spalte
    comp_column($db);
    if (!in_array('food', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec('ALTER TABLE app_users ADD COLUMN food INTEGER NOT NULL DEFAULT 0');
    $db->exec("CREATE TABLE IF NOT EXISTS app_food_usage (
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        month TEXT NOT NULL, count INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (user_id, month))"); // month 'probe' = Gratis-Versuche ohne Zusatz-Abo
    $db->exec("CREATE TABLE IF NOT EXISTS food_cache (ean TEXT PRIMARY KEY, json TEXT, at TEXT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS app_sessions (
        token_hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        last_used TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec("CREATE TABLE IF NOT EXISTS app_data (
        user_id INTEGER PRIMARY KEY REFERENCES app_users(id) ON DELETE CASCADE,
        blob TEXT NOT NULL, version INTEGER NOT NULL, updated_at TEXT NOT NULL)");
    $db->exec("CREATE TABLE IF NOT EXISTS app_memory (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        text TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec("CREATE TABLE IF NOT EXISTS app_ai_usage (
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        month TEXT NOT NULL, count INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (user_id, month))");
    $db->exec("CREATE TABLE IF NOT EXISTS app_photos (
        id TEXT NOT NULL, user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        at TEXT NOT NULL, mime TEXT NOT NULL, bytes INTEGER NOT NULL,
        PRIMARY KEY (user_id, id))");
    $db->exec("CREATE TABLE IF NOT EXISTS app_attempts (ip_hash TEXT NOT NULL, kind TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_attempts ON app_attempts(ip_hash, kind, created_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mem_user ON app_memory(user_id)');
    $done = true;
    return $db;
}

/** Zählt Versuche je IP (gesalzener Tages-Hash) und Art; ab $max pro Stunde: 429. */
function limit_attempts(string $kind, int $max): void
{
    $db = app_db();
    $db->exec("DELETE FROM app_attempts WHERE created_at < datetime('now','-1 day')");
    $st = $db->prepare("SELECT COUNT(*) FROM app_attempts WHERE ip_hash=? AND kind=? AND created_at > datetime('now','-1 hour')");
    $st->execute([ip_hash(), $kind]);
    if ((int) $st->fetchColumn() >= $max) respond(['ok' => false, 'error' => 'Zu viele Versuche. Bitte in einer Stunde erneut probieren.'], 429);
    $db->prepare('INSERT INTO app_attempts (ip_hash, kind) VALUES (?, ?)')->execute([ip_hash(), $kind]);
}

function new_session(int $userId): string
{
    $token = new_token() . new_token();
    app_db()->prepare('INSERT INTO app_sessions (token_hash, user_id) VALUES (?, ?)')->execute([hash('sha256', $token), $userId]);
    return $token;
}

function bearer(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer\s+(\S+)$/', $h, $m) ? $m[1] : '';
}

/** Ordner der Fotos eines Nutzers, neben der Datenbank (außerhalb des Webroots). */
function photo_dir(int $userId): string
{
    return dirname(cfg('db_path')) . '/photos/' . $userId;
}

/** Angemeldeter Nutzer oder 401. */
function auth_user(): array
{
    $t = bearer();
    if ($t === '') respond(['ok' => false, 'error' => 'login'], 401);
    $db = app_db();
    $st = $db->prepare('SELECT u.* FROM app_sessions s JOIN app_users u ON u.id = s.user_id WHERE s.token_hash = ?');
    $st->execute([hash('sha256', $t)]);
    $u = $st->fetch();
    if (!$u) respond(['ok' => false, 'error' => 'login'], 401);
    $db->prepare("UPDATE app_sessions SET last_used = datetime('now') WHERE token_hash = ?")->execute([hash('sha256', $t)]);
    return $u;
}

function read_json(): array
{
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) respond(['ok' => false, 'error' => 'bad_request'], 400);
    return $body;
}

function clean_email(string $e): string
{
    $e = mb_strtolower(trim($e));
    if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 200) respond(['ok' => false, 'error' => 'Bitte eine gültige E-Mail-Adresse eingeben.'], 400);
    return $e;
}

function check_password(string $p): void
{
    if (mb_strlen($p) < 8) respond(['ok' => false, 'error' => 'Das Passwort braucht mindestens 8 Zeichen.'], 400);
    if (strlen($p) > 200) respond(['ok' => false, 'error' => 'Das Passwort ist zu lang.'], 400);
}

/**
 * Tarif aus RevenueCat: 'pro' (Abo), 'lifetime' (Einmalkauf) oder 'free'. 10 Minuten zwischengespeichert.
 * Ohne RevenueCat-Schlüssel gilt 'beta_plan' aus der Config (z. B. 'pro' für Tester), sonst 'free'.
 */
function user_plan(array $u): string
{
    $plan = store_plan($u);
    // Im Admin-Dashboard (App-Konten) geschenkt, z. B. für Testkonten: gilt sofort, ohne Store-Kauf; ein echter Kauf geht vor.
    return $plan === 'free' && in_array($u['comp_plan'] ?? null, ['pro', 'lifetime'], true) ? $u['comp_plan'] : $plan;
}

function store_plan(array $u): string
{
    // Store-Prüfer (Google/Apple) brauchen Pro ohne Kauf; Liste per config 'comp_emails' änderbar.
    if (in_array($u['email'], cfg('comp_emails') ?: COMP_EMAILS, true)) return 'pro';
    $secret = server_secret('revenuecat_secret');
    if ($secret === '') return in_array(cfg('beta_plan'), ['pro', 'lifetime'], true) ? cfg('beta_plan') : 'free';
    if ($u['plan_checked_at'] && strtotime($u['plan_checked_at'] . ' UTC') > time() - 600) return $u['plan'];
    $ch = curl_init('https://api.revenuecat.com/v1/subscribers/' . rawurlencode('u' . $u['id']));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ["Authorization: Bearer $secret"]]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $status !== 200) return $u['plan']; // RevenueCat kurz weg: letzten bekannten Stand nehmen
    $plan = 'free';
    $food = 0; // Zusatz-Abo "Ernährung KI" (Entitlement 'food'), unabhängig von Pro
    foreach (json_decode((string) $raw, true)['subscriber']['entitlements'] ?? [] as $name => $e) {
        $active = empty($e['expires_date']) || strtotime($e['expires_date']) > time();
        if (!$active) continue;
        if ($name === 'food') $food = 1;
        elseif ($name === 'pro') $plan = 'pro';
        elseif ($name === 'lifetime' && $plan !== 'pro') $plan = 'lifetime';
    }
    app_db()->prepare("UPDATE app_users SET plan=?, food=?, plan_checked_at=datetime('now') WHERE id=?")->execute([$plan, $food, $u['id']]);
    return $plan;
}

/** Spalte für geschenkte Tarife (Admin-Dashboard); auch vom Dashboard aufgerufen, falls die App sie noch nicht angelegt hat. */
function comp_column(PDO $db): void
{
    if (!in_array('comp_plan', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec('ALTER TABLE app_users ADD COLUMN comp_plan TEXT');
}

/** Zusatz-Abo "Ernährung KI": aktiv, Monats- bzw. Probe-Kontingent und Verbrauch. */
function food_status(array $u): array
{
    $plan = user_plan($u); // frischt auch die food-Spalte bei RevenueCat auf
    $st = app_db()->prepare('SELECT food FROM app_users WHERE id=?');
    $st->execute([$u['id']]);
    $active = (bool) $st->fetchColumn()
        || in_array($u['email'], cfg('comp_emails') ?: COMP_EMAILS, true)
        || (server_secret('revenuecat_secret') === '' && $plan !== 'free'); // Beta ohne Store: Tester bekommen es mit
    $month = $active ? gmdate('Y-m') : 'probe';
    $q = app_db()->prepare('SELECT count FROM app_food_usage WHERE user_id=? AND month=?');
    $q->execute([$u['id'], $month]);
    return ['active' => $active, 'month' => $month, 'used' => (int) $q->fetchColumn(),
        'limit' => $active ? (int) (cfg('food_limit') ?: 150) : (int) (cfg('food_trial') ?: 20)];
}

function ai_limit(string $plan): int
{
    $l = cfg('ai_limits') ?: AI_LIMITS;
    return (int) ($l[$plan] ?? 0);
}

function ai_used(int $userId): int
{
    $st = app_db()->prepare('SELECT count FROM app_ai_usage WHERE user_id=? AND month=?');
    $st->execute([$userId, gmdate('Y-m')]);
    return (int) $st->fetchColumn();
}

/** Geheimer Schlüssel: config.php, sonst der im Admin-Dashboard hinterlegte. */
function server_secret(string $k): string
{
    $v = (string) cfg($k);
    if ($v !== '') return $v;
    $db = app_db();
    $db->exec('CREATE TABLE IF NOT EXISTS a_settings (k TEXT PRIMARY KEY, v TEXT)');
    $st = $db->prepare('SELECT v FROM a_settings WHERE k=?');
    $st->execute([$k]);
    return (string) $st->fetchColumn();
}
function anthropic_key(): string { return server_secret('anthropic_api_key'); }

/** Ein Aufruf der Claude Messages API (raw HTTP, kein Composer auf dem Webspace). */
function claude(string $system, array $messages, int $maxTokens = 1500, array $extra = []): array
{
    $key = anthropic_key();
    if ($key === '') return ['ok' => false, 'error' => 'Der KI-Coach ist noch nicht eingerichtet.'];
    $body = array_merge([
        'model' => cfg('coach_model') ?: 'claude-sonnet-5-5',
        'max_tokens' => $maxTokens,
        'fallbacks' => 'default',
        'system' => $system,
        'messages' => $messages,
    ], $extra);
    for ($try = 0; $try < 2; $try++) {
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    // Sparoptionen (Caching, Denken aus) sind nur Kostenbremsen: lehnt die API sie ab, einmal ohne sie
    if ($status !== 400 || !array_intersect_key($body, ['cache_control' => 1, 'thinking' => 1])) break;
    unset($body['cache_control'], $body['thinking']);
    }
    if ($raw === false) return ['ok' => false, 'error' => 'Der Coach ist gerade nicht erreichbar. Bitte gleich nochmal versuchen.'];
    $res = json_decode((string) $raw, true);
    if ($status !== 200) return ['ok' => false, 'error' => 'Der Coach hatte einen Fehler. Bitte gleich nochmal versuchen.', 'detail' => $res['error']['message'] ?? "HTTP $status"];
    if (($res['stop_reason'] ?? '') === 'refusal') return ['ok' => true, 'text' => 'Dazu kann ich leider nichts sagen. Frag mich gern etwas zu deinem Verlauf oder deinen Werten.'];
    $text = '';
    foreach ($res['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    return $text === '' ? ['ok' => false, 'error' => 'Leere Antwort.'] : ['ok' => true, 'text' => trim($text)];
}

function memory_of(int $userId): array
{
    $st = app_db()->prepare('SELECT id, text, created_at FROM app_memory WHERE user_id=? ORDER BY id');
    $st->execute([$userId]);
    return $st->fetchAll();
}
