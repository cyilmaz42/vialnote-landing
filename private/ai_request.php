<?php
declare(strict_types=1);
// Ein Aufruf der Claude Messages API für Coach, Essens-KI und Admin-Assistent. Raw HTTP, weil der Webspace ohne Composer läuft.

const BEDROCK_URL = 'https://bedrock-runtime.eu-central-1.amazonaws.com/anthropic/v1/messages';

function ai_provider(): string { return require __DIR__ . '/ai_provider.php'; }

/** Schlüssel des Wegs: config.php, sonst der im Admin-Dashboard hinterlegte. */
function ai_provider_key(?string $provider = null): string
{
    $k = ($provider ?? ai_provider()) === 'bedrock' ? 'bedrock_api_key' : 'anthropic_api_key';
    if ((string) cfg($k) !== '') return (string) cfg($k);
    db()->exec('CREATE TABLE IF NOT EXISTS a_settings (k TEXT PRIMARY KEY, v TEXT)');
    $st = db()->prepare('SELECT v FROM a_settings WHERE k=?');
    $st->execute([$k]);
    return (string) $st->fetchColumn();
}

/** Übersetzt eine Anfrage für Amazon Bedrock: EU-Profil, kein serverseitiger Fallback, Cache-Marke am letzten Block statt global. */
function bedrock_body(array $body): array
{
    $body['model'] = 'eu.anthropic.' . $body['model']; // „eu.“ hält die Verarbeitung in EU-Regionen, nie durch „global.“ ersetzen
    unset($body['fallbacks']);
    if (isset($body['cache_control'])) {
        $last = array_key_last($body['messages']);
        $c = $body['messages'][$last]['content'];
        if (is_string($c)) $c = [['type' => 'text', 'text' => $c]];
        $c[array_key_last($c)]['cache_control'] = $body['cache_control'];
        $body['messages'][$last]['content'] = $c;
        unset($body['cache_control']);
    }
    return $body;
}

// USD je 1 Mio. Tokens: Eingabe, Cache schreiben (5 Min.), Cache lesen, Ausgabe. Stand 22.12.2026, platform.claude.com/docs/en/about-claude/pricing
// Der erste passende Anfang gilt, darum stehen genauere Namen oben.
const AI_PRICES = [
    'claude-haiku-5-5' => [0.10, 0.125, 0.01, 0.50], // bis 100.000 Tokens je Anfrage, mehr schickt hier niemand
    'claude-sonnet-5-5' => [2, 2.5, 0.10, 10],
    'claude-sonnet-5-6' => [2, 2.5, 0.10, 10],
    'claude-sonnet-5' => [2, 2.5, 0.20, 10],
    'claude-opus-5-5' => [4, 5, 0.20, 20],
    'claude-opus-5-6' => [4, 5, 0.20, 20],
    'claude-opus-4-8' => [5, 6.25, 0.50, 25],
];

/** Preiszeile eines Modells oder null, wenn es oben fehlt. */
function ai_price(string $model): ?array
{
    foreach (AI_PRICES as $name => $p) if (str_starts_with($model, $name)) return $p;
    return null;
}

function ai_usage_table(): PDO
{
    db()->exec('CREATE TABLE IF NOT EXISTS a_ai_usage (day TEXT NOT NULL, feature TEXT NOT NULL, model TEXT NOT NULL,
        calls INTEGER NOT NULL DEFAULT 0, input INTEGER NOT NULL DEFAULT 0, cache_write INTEGER NOT NULL DEFAULT 0, cache_read INTEGER NOT NULL DEFAULT 0, output INTEGER NOT NULL DEFAULT 0,
        usd REAL NOT NULL DEFAULT 0, max_usd REAL NOT NULL DEFAULT 0, PRIMARY KEY (day, feature, model))');
    return db();
}

/** Zählt Tokens und Kosten einer Antwort als Tagessumme je Funktion und Modell. Kein Inhalt, kein Nutzer. */
function ai_log(string $feature, string $asked, array $res, float $factor): void
{
    try {
        $st = ai_usage_table()->prepare('INSERT INTO a_ai_usage (day, feature, model, calls, input, cache_write, cache_read, output, usd, max_usd) VALUES (?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(day, feature, model) DO UPDATE SET calls=calls+excluded.calls, input=input+excluded.input, cache_write=cache_write+excluded.cache_write,
            cache_read=cache_read+excluded.cache_read, output=output+excluded.output, usd=usd+excluded.usd, max_usd=MAX(max_usd, excluded.max_usd)');
        $day = (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        $parts = $res['usage']['iterations'] ?? []; // springt ein Ersatzmodell ein, steht jeder Versuch einzeln drin
        if (!isset($parts[0]['input_tokens'])) $parts = [$res['usage'] ?? []];
        foreach ($parts as $i => $u) {
            $model = str_replace('eu.anthropic.', '', (string) ($u['model'] ?? $res['model'] ?? $asked));
            $t = array_map(fn($k) => (int) ($u[$k] ?? 0), ['input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens', 'output_tokens']);
            $usd = array_sum(array_map(fn($n, $p) => $n * $p / 1e6, $t, ai_price($model) ?? [0, 0, 0, 0])) * $factor;
            $st->execute([$day, $feature, $model, $i === array_key_last($parts) ? 1 : 0, ...$t, $usd, $usd]);
        }
    } catch (Throwable $e) { error_log('ai_log: ' . $e->getMessage()); } // Zählen darf nie eine Antwort verhindern
}

/**
 * @param string $feature wofür die Kosten gezählt werden: coach, coach_check, food, admin, test
 * @return array{0:int,1:?array} HTTP-Status (0 = nicht erreichbar) und Antwort
 */
function ai_request(string $feature, array $body, int $timeout, ?string $provider = null, ?string $key = null): array
{
    $provider ??= ai_provider();
    $key ??= ai_provider_key($provider);
    $bedrock = $provider === 'bedrock';
    if (str_starts_with($body['model'], 'claude-haiku')) unset($body['fallbacks']); // Haiku hat kein Ersatzmodell
    // Schlägt Bedrock fehl, gibt es bewusst keinen Ausweg über die USA.
    $url = $bedrock ? (cfg('bedrock_url') ?: BEDROCK_URL) : (cfg('anthropic_url') ?: 'https://api.anthropic.com/v1/messages');
    $head = $bedrock ? ['anthropic-version: 2023-06-01'] : ['anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'];
    $post = function (array $b) use ($url, $head, $key, $timeout, $feature, $bedrock): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $key, ...$head],
            CURLOPT_POSTFIELDS => json_encode($b, JSON_UNESCAPED_UNICODE),
        ]);
        $raw = curl_exec($ch);
        $status = $raw === false ? 0 : curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $res = json_decode((string) $raw, true);
        if ($status === 200 && is_array($res)) ai_log($feature, $b['model'], $res, $bedrock ? 1.1 : 1); // EU-Profile kosten bei Amazon 10 % mehr
        return [$status, $res];
    };
    if (!$bedrock) return $post($body);
    $res = $post(bedrock_body($body));
    // Ersatz für 'fallbacks': lehnt Sonnet 5.5 ab, einmal Sonnet 5 fragen (kennt between_tools nicht)
    if (($res[1]['stop_reason'] ?? '') === 'refusal' && $body['model'] === 'claude-sonnet-5-5') {
        if (($body['thinking']['type'] ?? '') === 'between_tools') $body['thinking'] = ['type' => 'disabled'];
        $second = $post(bedrock_body(['model' => 'claude-sonnet-5'] + $body));
        if ($second[0] === 200) return $second;
    }
    return $res;
}

/** Echter Test des EU-Wegs mit genau den Optionen, die Coach, Essens-KI und Assistent nutzen. Leer = alles ok, sonst der Fehler. */
function bedrock_test(string $key): string
{
    $msg = [['role' => 'user', 'content' => 'Antworte nur mit: OK']];
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok'], 'properties' => ['ok' => ['type' => 'boolean']]];
    foreach ([
        'Coach' => ['model' => cfg('coach_model') ?: 'claude-sonnet-5-5', 'max_tokens' => 1500, 'messages' => $msg, 'cache_control' => ['type' => 'ephemeral']],
        'Essens-KI' => ['model' => cfg('food_model') ?: 'claude-sonnet-5-5', 'max_tokens' => 300, 'messages' => $msg, 'thinking' => ['type' => 'between_tools'],
            'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]]],
        'KI-Assistent' => ['model' => cfg('ai_model') ?: 'claude-opus-5-5', 'max_tokens' => 1000, 'messages' => $msg, 'output_config' => ['effort' => 'medium']],
    ] as $name => $body) {
        [$status, $res] = ai_request('test', $body, 30, 'bedrock', $key);
        if ($status !== 200) return "$name: " . ($res['error']['message'] ?? $res['message'] ?? ($status ? "HTTP $status" : 'Amazon nicht erreichbar')) . ($status ? " ($status)" : '');
    }
    return '';
}
