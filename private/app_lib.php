<?php
declare(strict_types=1);
// Backend für die Vialnote-App: Konten, Sync, KI-Coach. Wird von web/api/app/*.php geladen.
require __DIR__ . '/lib.php';
require_once __DIR__ . '/ai_request.php';
require_once __DIR__ . '/app_account.php';

// Die App schickt ein Bearer-Token, keine Cookies: offenes CORS ist daher unkritisch (nötig für die Web-Vorschau).
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const AI_LIMITS = ['pro' => 150, 'lifetime' => 30, 'free' => 0]; // Coach-Nachrichten pro Monat, keine Gratis-Stufe; per config 'ai_limits' änderbar
const COMP_EMAILS = ['review@vialnote.de'];
const MAX_BLOB = 3_000_000; // Bytes je Nutzer-Datensatz

/** Zählt Versuche je IP (gesalzener Tages-Hash) und Art; ab $max pro Stunde: 429. */
function limit_attempts(string $kind, int $max): void
{
    $db = app_db();
    $db->exec("DELETE FROM app_attempts WHERE created_at < datetime('now','-1 day')");
    $db->exec("DELETE FROM subscribers WHERE status='pending' AND created_at < datetime('now','-7 days')"); // Datenschutz: höchstens 7 Tage, auch wenn sich lange niemand neu einträgt
    $st = $db->prepare("SELECT COUNT(*) FROM app_attempts WHERE ip_hash=? AND kind=? AND created_at > datetime('now','-1 hour')");
    $st->execute([ip_hash(), $kind]);
    $n = (int) $st->fetchColumn();
    $st->closeCursor();
    if ($n >= $max) respond(['ok' => false, 'error' => 'Zu viele Versuche. Bitte in einer Stunde erneut probieren.'], 429);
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

/** Angemeldeter Nutzer oder 401. */
function auth_user(): array
{
    $t = bearer();
    if ($t === '') respond(['ok' => false, 'error' => 'login'], 401);
    $db = app_db();
    $st = $db->prepare('SELECT u.* FROM app_sessions s JOIN app_users u ON u.id = s.user_id WHERE s.token_hash = ?');
    $st->execute([hash('sha256', $t)]);
    $u = $st->fetch();
    $st->closeCursor(); // offenes Lesen + gleichzeitiges Schreiben eines anderen = sofort „database is locked“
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

/** Regeln für neue Passwörter. Anmelden prüft sie nicht: ältere, kürzere Passwörter gelten weiter. */
function check_password(string $p, string $email): void
{
    if (mb_strlen($p) < 10) respond(['ok' => false, 'error' => 'Das Passwort braucht mindestens 10 Zeichen.'], 400);
    if (strlen($p) > 200) respond(['ok' => false, 'error' => 'Das Passwort ist zu lang.'], 400);
    if (weak_password($p, $email)) respond(['ok' => false, 'error' => 'Das Passwort ist zu leicht zu erraten. Nimm zum Beispiel drei Wörter, die nichts miteinander zu tun haben.'], 400);
}

/** Nur Ziffern, Tastaturreihen, kaum verschiedene Zeichen, oder ein übliches Wort bzw. der eigene Name mit etwas Beiwerk. */
function weak_password(string $p, string $email): bool
{
    $p = mb_strtolower($p);
    if (ctype_digit($p) || count(array_unique(mb_str_split($p))) < 5) return true;
    $words = ['passwort', 'password', 'kennwort', 'geheim', 'secret', 'vialnote', 'peptid', 'peptide', 'welcome', 'willkommen', 'iloveyou', 'ichliebedich',
        'hallo', 'hello', 'admin', 'login', 'letmein', 'schatz', 'sommer', 'winter', 'summer', 'fussball', 'football', 'baseball', 'princess', 'dragon', 'monkey', 'master',
        'qwertzuiopü', 'qwertyuiop', 'asdfghjklöä', 'yxcvbnm', 'zxcvbnm', 'qwertz', 'qwerty', 'asdfgh', 'asdf', 'abcdefghijklmnopqrstuvwxyz', 'abcdef', 'abc', 'qwe', 'asd',
        ...array_filter(preg_split('/[^a-zäöüß]+/u', explode('@', mb_strtolower($email))[0]), fn($w) => mb_strlen($w) > 3)];
    usort($words, fn($a, $b) => strlen($b) - strlen($a)); // lange zuerst, damit "passwort" nicht halb stehen bleibt
    foreach ([$p, strtr($p, ['4' => 'a', '@' => 'a', '3' => 'e', '1' => 'i', '0' => 'o', '5' => 's', '$' => 's'])] as $v) {
        $letters = preg_replace('/[^a-zäöüß]/u', '', $v);
        $rest = str_replace($words, '', $letters);
        if ($rest !== $letters && mb_strlen($rest) < 4) return true;
        if (mb_strlen($letters) > 5 && str_contains('abcdefghijklmnopqrstuvwxyz qwertzuiopüasdfghjklöäyxcvbnm qwertyuiopasdfghjklzxcvbnm', $letters)) return true;
    }
    return false;
}

/**
 * Tarif aus RevenueCat: 'pro' (Abo), 'lifetime' (Einmalkauf) oder 'free'. 10 Minuten zwischengespeichert.
 * Ohne RevenueCat-Schlüssel gilt 'beta_plan' aus der Config (z. B. 'pro' für Tester), sonst 'free'.
 */
function user_plan(array $u): string
{
    $plan = store_plan($u);
    // Im Admin-Dashboard (App-Konten) geschenkt, z. B. für Testkonten: gilt sofort, ohne Store-Kauf; ein echtes Abo geht vor, geschenktes Pro ergänzt aber gekauftes Lifetime (mehr KI-Nachrichten).
    $valid = empty($u['comp_until']) || $u['comp_until'] >= gmdate('Y-m-d'); // letzter Tag zählt mit; leer = unbefristet
    $comp = $valid ? ($u['comp_plan'] ?? null) : null;
    return ($plan === 'free' && $comp === 'lifetime') || ($plan !== 'pro' && $comp === 'pro') ? $comp : $plan;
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
    [$plan, $food, $info] = store_info(json_decode((string) $raw, true)['subscriber'] ?? []);
    app_db()->prepare("UPDATE app_users SET plan=?, food=?, plan_info=?, plan_checked_at=datetime('now') WHERE id=?")->execute([$plan, $food, json_encode($info), $u['id']]);
    return $plan;
}

/** Antwort von RevenueCat (subscriber) → [Tarif, Zusatz-Abo "Ernährung KI" 0/1 (unabhängig von Pro), Angaben zum Kauf]. */
function store_info(array $sub): array
{
    $plan = 'free';
    $food = 0;
    $info = [];
    foreach ($sub['entitlements'] ?? [] as $name => $e) {
        $active = empty($e['expires_date']) || strtotime($e['expires_date']) > time();
        if (!$active) continue;
        if ($name === 'food') $food = 1;
        elseif ($name === 'pro') {
            $plan = 'pro';
            $s = $sub['subscriptions'][$e['product_identifier'] ?? ''] ?? [];
            // Laufzeit: bei Apple im Produktnamen, bei Google im Basis-Tarif
            preg_match('/month|year/', ($e['product_identifier'] ?? '') . ' ' . ($e['product_plan_identifier'] ?? $s['product_plan_identifier'] ?? ''), $m);
            $info = ['until' => $e['expires_date'] ?? null, 'trial' => ($s['period_type'] ?? '') === 'trial', 'ends' => !empty($s['unsubscribe_detected_at']), 'period' => $m[0] ?? null];
        } elseif ($name === 'lifetime' && $plan !== 'pro') $plan = 'lifetime';
    }
    return [$plan, $food, $info];
}

/** Zum Anzeigen im Web-Konto: woher der Tarif kommt ('store' gekauft, 'gift' ohne Kauf freigeschaltet) und bis wann er gilt. $plan = user_plan($u). */
function plan_info(array $u, string $plan): array
{
    if ($plan === 'free') return ['source' => null];
    $st = app_db()->prepare('SELECT plan, plan_info FROM app_users WHERE id=?'); // user_plan kann beides gerade aufgefrischt haben
    $st->execute([$u['id']]);
    $r = $st->fetch();
    $st->closeCursor();
    if ($r['plan'] === $plan) return ['source' => 'store'] + (json_decode((string) $r['plan_info'], true) ?: []);
    return ['source' => 'gift', 'until' => ($u['comp_plan'] ?? null) === $plan ? ($u['comp_until'] ?? null) ?: null : null];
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

/** Ein Aufruf der Claude Messages API (raw HTTP, kein Composer auf dem Webspace). $feature: siehe ai_request(). */
function claude(string $feature, string|array $system, array $messages, int $maxTokens = 1500, array $extra = [], int $timeout = 90): array
{
    if (ai_provider_key() === '') return ['ok' => false, 'error' => 'Der KI-Coach ist noch nicht eingerichtet.'];
    $body = array_merge([
        'model' => cfg('coach_model') ?: 'claude-sonnet-5-5',
        'max_tokens' => $maxTokens,
        'fallbacks' => 'default',
        'system' => $system,
        'messages' => $messages,
    ], $extra);
    [$status, $res] = ai_request($feature, $body, $timeout);
    // Sparoptionen (Caching, Denken aus) sind nur Kostenbremsen: lehnt die API sie ab, einmal ohne sie
    if ($status === 400 && array_intersect_key($body, ['cache_control' => 1, 'thinking' => 1])) {
        unset($body['cache_control'], $body['thinking']);
        [$status, $res] = ai_request($feature, $body, $timeout);
    }
    if ($status === 0) return ['ok' => false, 'error' => 'Der Coach ist gerade nicht erreichbar. Bitte gleich nochmal versuchen.'];
    if ($status !== 200) return ['ok' => false, 'error' => 'Der Coach hatte einen Fehler. Bitte gleich nochmal versuchen.', 'detail' => $res['error']['message'] ?? "HTTP $status"];
    if (($res['stop_reason'] ?? '') === 'refusal') return ['ok' => true, 'refused' => true, 'text' => 'Dazu kann ich leider nichts sagen. Frag mich gern etwas zu deinem Verlauf oder deinen Werten.'];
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
