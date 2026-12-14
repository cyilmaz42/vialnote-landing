<?php
declare(strict_types=1);
// KI-Assistent im Dashboard: ein einzelner Aufruf der Claude Messages API.
// Raw HTTP statt SDK, weil der Webspace ohne Composer läuft.

const AI_SYSTEM = <<<'TXT'
Du bist der Marketing- und Kommunikationsassistent von Vialnote. Du schreibst auf Deutsch, per Du, klar, freundlich, ohne Floskeln.

Über Vialnote: eine App (iOS/Android, Start folgt), mit der Nutzer Injektionen, Vorrat (Fläschchen), Nachbestell-Erinnerungen, Körperwerte und ein Tagebuch privat dokumentieren. Datenschutz zuerst, kein Tracking. Pro-Abo mit KI-Coach geplant. Website: https://www.vialnote.de. Betreiber: LuminexSolutions GbR, Absender ist Cetin.

Feste Regeln, ohne Ausnahme:
- Vialnote ist ein Tagebuch, kein Medizinprodukt. Keine Heilversprechen, keine Wirkungsaussagen zu Substanzen, keine Dosierangaben oder -empfehlungen.
- Keine Werbung für Peptide oder andere Substanzen. Nicht für bestimmte Shops oder Produkte werben. Shops empfehlen die App auf ihren eigenen Kanälen; in der App gibt es keine Shop-Links.
- Nichts erfinden: keine Nutzerzahlen, Preise, Testimonials oder Studien, die nicht im Auftrag stehen. Fehlt etwas, setze einen Platzhalter in eckigen Klammern, z. B. [Rabattcode].
- Gib nur den fertigen Text aus, ohne Vorbemerkung. Bei E-Mails zuerst eine Zeile "Betreff: ...", dann eine Leerzeile, dann den Text.
TXT;

/** @return array{ok:bool,text?:string,error?:string} */
function ai_generate(string $prompt): array
{
    $key = (string) cfg('anthropic_api_key');
    if ($key === '') return ['ok' => false, 'error' => 'Kein API-Schlüssel hinterlegt (anthropic_api_key in private/config.php).'];

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => [
            'content-type: application/json',
            'x-api-key: ' . $key,
            'anthropic-version: 2026-10-21',
            'anthropic-beta: server-side-fallback-2026-07-01',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => cfg('ai_model') ?: 'claude-opus-5-5',
            'max_tokens' => 8000,
            'output_config' => ['effort' => 'medium'],
            'fallbacks' => 'default',
            'system' => AI_SYSTEM,
            'messages' => [['role' => 'user', 'content' => mb_substr($prompt, 0, 20000)]],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error' => 'KI nicht erreichbar. Bitte später erneut versuchen.'];
    $res = json_decode((string) $raw, true);
    if ($status !== 200) return ['ok' => false, 'error' => 'KI-Fehler: ' . ($res['error']['message'] ?? "HTTP $status")];
    if (($res['stop_reason'] ?? '') === 'refusal') return ['ok' => false, 'error' => 'Die KI hat diese Anfrage abgelehnt. Bitte anders formulieren.'];
    $text = '';
    foreach ($res['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    return $text === '' ? ['ok' => false, 'error' => 'Leere Antwort der KI.'] : ['ok' => true, 'text' => trim($text)];
}

/** Baut den Auftrag für einen Datensatz des Dashboards. */
function ai_prompt(string $kind, array $row, string $extra, array $schema): string
{
    $facts = [];
    foreach ($schema['fields'] ?? [] as $f => $fd) {
        $v = $row[$f] ?? null;
        if ($v === null || $v === '' || $fd[1] === 'email') continue; // Adressen bleiben hier
        if ($fd[1] === 'select') $v = $fd[2][$v] ?? $v;
        $facts[] = $fd[0] . ': ' . $v;
    }
    $facts = $facts ? "Daten:\n- " . implode("\n- ", $facts) : '';
    $task = [
        'influencer' => 'Schreibe eine kurze, persönliche Erstkontakt-Mail an diese Person (Influencer). Ziel: die App vor dem Start testen und ehrliches Feedback geben, später ggf. Kooperation. Höchstens 150 Wörter. Passe Ton und Aufhänger an Plattform und Notizen an.',
        'shops' => 'Schreibe eine kurze, professionelle Kooperations-Mail an diesen Shop. Ziel: Der Shop empfiehlt Vialnote seinen Kunden auf eigenen Kanälen (Newsletter, Social Media, Beileger), Kunden des Shops bekommen dafür einen Vorteil beim Pro-Abo. Höchstens 170 Wörter.',
        'content' => 'Schreibe den Text für diesen Social-Media-Beitrag passend zu Kanal und Format: bei Reel/Video ein kurzes Skript mit Hook in den ersten 2 Sekunden, sonst eine Caption mit Hook, Mehrwert, Call-to-Action (Früh-Zugang auf vialnote.de) und 3–6 passenden Hashtags.',
        'reviews' => 'Schreibe eine kurze, freundliche öffentliche Antwort auf diese Bewertung. Bedanke dich, geh konkret auf den Inhalt ein, bei Kritik: lösungsorientiert, nichts versprechen, was nicht sicher ist. Höchstens 80 Wörter, ohne Betreff.',
    ][$kind] ?? '';
    return trim("$task\n\n$facts" . ($extra !== '' ? "\n\nZusätzliche Wünsche: $extra" : ''));
}
