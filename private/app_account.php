<?php
declare(strict_types=1);
// Konten der App: Tabellen, Fotos-Ordner, Löschen. Gemeinsam für die App-API (app_lib.php) und das Dashboard; braucht lib.php.
require_once __DIR__ . '/social_lib.php';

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
    if (!in_array('plan_info', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec('ALTER TABLE app_users ADD COLUMN plan_info TEXT'); // Ablauf, Testphase usw. des Store-Kaufs, siehe store_info()
    // Monatsmail: report_mail_at = Einwilligung (eigenes Häkchen in der App), report_sent = letzter Monat JJJJ-MM, report_token = Abmeldelink
    foreach (['report_mail_at', 'report_sent', 'report_token'] as $c) if (!in_array($c, array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec("ALTER TABLE app_users ADD COLUMN $c TEXT");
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
    $db->exec("CREATE TABLE IF NOT EXISTS app_passkeys (
        cred_id TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        pem TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec("CREATE TABLE IF NOT EXISTS app_challenges (
        challenge TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now')))"); // user_id 0 = Anmelden, sonst Einrichten für dieses Konto
    $db->exec("CREATE TABLE IF NOT EXISTS app_identities (
        provider TEXT NOT NULL, sub TEXT NOT NULL,
        user_id INTEGER NOT NULL REFERENCES app_users(id) ON DELETE CASCADE,
        email TEXT NOT NULL, refresh TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        PRIMARY KEY (provider, sub))"); // Mit Apple / Google anmelden; refresh nur bei Apple, zum Widerrufen beim Löschen
    $db->exec("CREATE TABLE IF NOT EXISTS app_attempts (ip_hash TEXT NOT NULL, kind TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_attempts ON app_attempts(ip_hash, kind, created_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mem_user ON app_memory(user_id)');
    $done = true;
    return $db;
}

/** Ordner der Fotos eines Nutzers, neben der Datenbank (außerhalb des Webroots). */
function photo_dir(int $userId): string
{
    return dirname(cfg('db_path')) . '/photos/' . $userId;
}

/** Spalte für geschenkte Tarife (Admin-Dashboard); auch vom Dashboard aufgerufen, falls die App sie noch nicht angelegt hat. */
function comp_column(PDO $db): void
{
    if (!in_array('comp_plan', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true))
        $db->exec('ALTER TABLE app_users ADD COLUMN comp_plan TEXT');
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

/** Löscht ein Konto samt allen Daten, Sitzungen, KI-Gedächtnis und Fotos. Ein Abo bei Apple/Google läuft weiter. */
function delete_account(int $id): void
{
    apple_revoke($id);
    app_db()->prepare('DELETE FROM app_users WHERE id=?')->execute([$id]); // Rest per ON DELETE CASCADE
    $dir = photo_dir($id);
    foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}
