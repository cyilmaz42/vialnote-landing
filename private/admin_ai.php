<?php
declare(strict_types=1);
// KI-Assistent im Dashboard: ein einzelner Aufruf der Claude Messages API.
require_once __DIR__ . '/ai_request.php';

const AI_SYSTEM = <<<'TXT'
Du bist der Marketing- und Kommunikationsassistent von Vialnote. Du schreibst auf Deutsch, per Du, klar, freundlich, ohne Floskeln.

Über Vialnote: eine App (iOS/Android, Start folgt), mit der Nutzer Injektionen, Vorrat (Fläschchen), Nachbestell-Erinnerungen, Körperwerte und ein Tagebuch dokumentieren. Pro-Abo mit KI-Coach. Website: https://www.vialnote.de. Betreiber: LuminexSolutions GbR, Absender ist Cetin.

Feste Regeln, ohne Ausnahme:
- Vialnote ist ein Tagebuch, kein Medizinprodukt. Keine Heilversprechen, keine Wirkungsaussagen zu Substanzen, keine Dosierangaben oder -empfehlungen.
- Keine Werbung für Peptide oder andere Substanzen. Nicht für bestimmte Shops oder Produkte werben. Shops empfehlen die App auf ihren eigenen Kanälen; in der App gibt es keine Shop-Links.
- Nichts erfinden: keine Nutzerzahlen, Preise, Testimonials oder Studien, die nicht im Auftrag stehen. Fehlt etwas, setze einen Platzhalter in eckigen Klammern, z. B. [Rabattcode].
- Datenschutz nur so beschreiben: Ohne Konto werden die Einträge nur auf dem Handy gespeichert (und in dessen Gerätesicherung, falls eingeschaltet). Mit Konto liegt eine Kopie auf unserem Server in Deutschland. KI-Coach und Essens-Erkennung sind freiwillig und laufen über Anthropic, auch auf Servern in den USA. Kein Werbe-Tracking, kein Verkauf von Daten. Nie behaupten, dass Daten immer beim Nutzer oder nur in der EU bleiben oder dass es gar kein Tracking gibt.
- Pro gratis gibt es nur für Tester: Wer bis zum Store-Start mittestet, bekommt ab dann das erste Jahr Pro geschenkt; es endet von selbst, ohne Abo, und braucht ein Konto in der App. Nie Pro gratis für eine Community, Follower oder Kunden versprechen. Eine Absprache in den Daten geht vor.
- Nicht behaupten, Cetin habe ein bestimmtes Video oder einen Beitrag gesehen, wenn es nicht im Auftrag steht.
- Gib nur den fertigen Text aus, ohne Vorbemerkung. Bei E-Mails zuerst eine Zeile "Betreff: ...", dann eine Leerzeile, dann den Text.
TXT;

/** @return array{ok:bool,text?:string,error?:string} */
function ai_generate(string $prompt): array
{
    if (ai_provider_key() === '') return ['ok' => false, 'error' => 'Kein API-Schlüssel hinterlegt. Im Dashboard unter Schlüssel eintragen.'];
    [$status, $res] = ai_request('admin', [
        'model' => cfg('ai_model') ?: 'claude-opus-5-5',
        'max_tokens' => 8000,
        'output_config' => ['effort' => 'medium'],
        'fallbacks' => 'default',
        'system' => AI_SYSTEM,
        'messages' => [['role' => 'user', 'content' => mb_substr($prompt, 0, 20000)]],
    ], 120);
    if ($status === 0) return ['ok' => false, 'error' => 'KI nicht erreichbar. Bitte später erneut versuchen.'];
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
        if ($v === null || $v === '' || $fd[1] === 'email' || str_starts_with($f, 'mail_')) continue; // Adressen und Mail-Texte bleiben hier
        if ($fd[1] === 'select') $v = $fd[2][$v] ?? $v;
        $facts[] = $fd[0] . ': ' . $v;
    }
    $facts = $facts ? "Daten:\n- " . implode("\n- ", $facts) : '';
    $task = [
        'influencer' => 'Schreibe eine kurze, persönliche Erstkontakt-Mail an diese Person (Influencer). Ziel: die App vor dem Start testen und ehrliches Feedback geben, später ggf. Kooperation. Einen Beitrag erwarten wir für das Testen nicht. Alles zum Test steht auf https://www.vialnote.de/tester/. Höchstens 150 Wörter. Passe Ton und Aufhänger an Plattform und Notizen an.',
        'shops' => 'Schreibe eine kurze, professionelle Kooperations-Mail an diesen Shop. Ziel: Der Shop empfiehlt Vialnote seinen Kunden auf eigenen Kanälen (Newsletter, Social Media, Beileger), Kunden des Shops bekommen dafür einen Vorteil beim Pro-Abo. Höchstens 170 Wörter.',
        'content' => 'Schreibe den Text für diesen Social-Media-Beitrag passend zu Kanal und Format: bei Reel/Video ein kurzes Skript mit Hook in den ersten 2 Sekunden, sonst eine Caption mit Hook, Mehrwert, Call-to-Action (Früh-Zugang auf vialnote.de) und 3–6 passenden Hashtags.',
        'reviews' => 'Schreibe eine kurze, freundliche öffentliche Antwort auf diese Bewertung. Bedanke dich, geh konkret auf den Inhalt ein, bei Kritik: lösungsorientiert, nichts versprechen, was nicht sicher ist. Höchstens 80 Wörter, ohne Betreff.',
    ][$kind] ?? '';
    return trim("$task\n\n$facts" . ($extra !== '' ? "\n\nZusätzliche Wünsche: $extra" : ''));
}
