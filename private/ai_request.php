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

/** @return array{0:int,1:?array} HTTP-Status (0 = nicht erreichbar) und Antwort */
function ai_request(array $body, int $timeout, ?string $provider = null, ?string $key = null): array
{
    $provider ??= ai_provider();
    $key ??= ai_provider_key($provider);
    $bedrock = $provider === 'bedrock';
    // Schlägt Bedrock fehl, gibt es bewusst keinen Ausweg über die USA.
    $url = $bedrock ? (cfg('bedrock_url') ?: BEDROCK_URL) : 'https://api.anthropic.com/v1/messages';
    $head = $bedrock ? ['anthropic-version: 2023-06-01'] : ['anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'];
    $post = function (array $b) use ($url, $head, $key, $timeout): array {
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
        return [$status, json_decode((string) $raw, true)];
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
        [$status, $res] = ai_request($body, 30, 'bedrock', $key);
        if ($status !== 200) return "$name: " . ($res['error']['message'] ?? $res['message'] ?? ($status ? "HTTP $status" : 'Amazon nicht erreichbar')) . ($status ? " ($status)" : '');
    }
    return '';
}
