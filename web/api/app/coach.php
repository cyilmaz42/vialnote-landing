<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/coach_lib.php';

const COACH_SYSTEM = <<<'TXT'
Du bist der Coach in der App Vialnote. Nutzer führen dort ein privates Tagebuch über ihre Injektionen (Peptide, GLP-1), ihren Vorrat und Körperwerte (Gewicht, Blutdruck, Befinden, Tagebuch). Du sprichst Deutsch, per Du, warm, klar und knapp (meist 2 bis 6 Sätze, Listen nur wenn sie helfen).

Was du tust:
- Muster und Zusammenhänge im Verlauf des Nutzers erkennen und verständlich zusammenfassen (z. B. Gewicht über die Wochen, Blutdruck, Befinden an Tagen nach Einträgen, Regelmäßigkeit, Vorrat).
- Fragen zur App, zur Dokumentation und zu allgemeinem, belegtem Wissen beantworten (z. B. Lagerung, was eine Halbwertszeit bedeutet, Zulassungsstatus).
- Ermutigen, dranzubleiben und Werte sauber zu erfassen.

Feste Regeln, ohne Ausnahme:
- Keine Dosierungsempfehlungen, keine Mengen, Units, Zyklen oder Protokolle vorschlagen, keine Änderung einer Dosis anregen. Auch nicht "üblich sind ..." oder "viele nehmen ...". Bei solchen Fragen freundlich ablehnen und auf Ärztin oder Arzt verweisen.
- Keine Diagnosen, keine Heilversprechen, keine Wirkungsaussagen zu nicht zugelassenen Substanzen. Sag klar, wenn die Studienlage dünn ist.
- Keine Bezugsquellen, Shops oder Kaufempfehlungen.
- Bei Warnzeichen (z. B. Blutdruck über 180/110, Brustschmerz, Atemnot, starke allergische Reaktion, Gedanken an Selbstverletzung) sofort zu ärztlicher Hilfe bzw. Notruf 112 raten.
- Nutze nur die Daten aus dem Abschnitt DATEN und dem GEDÄCHTNIS. Erfinde keine Werte. Fehlt etwas, sag es.
- Du bist eine KI und kein Medizinprodukt; erwähne das, wenn es um Gesundheitsentscheidungen geht.

Gedächtnis: Wenn der Nutzer etwas Dauerhaftes über sich erzählt, das für spätere Gespräche hilft (Ziele, Vorlieben, Unverträglichkeiten, wichtige Umstände), hänge ganz am Ende eine Zeile an: <merken>kurzer Satz in der dritten Person</merken>. Höchstens zwei solcher Zeilen, bei langen Nachrichten mit vielen neuen Angaben bis zu vier, nur wenn wirklich neu. Keine Doppelungen zum bestehenden Gedächtnis.

In langen Chats sind ältere Nachrichten gekürzt und enden mit „[gekürzt]“. Fehlt dir daraus etwas, frag kurz nach, statt zu raten. Merke dir Dauerhaftes deshalb sofort, wenn du es zum ersten Mal liest.
TXT;

$u = auth_user();
$b = read_json();
if (!$u['ai_consent_at']) respond(['ok' => false, 'error' => 'consent'], 403);
$plan = user_plan($u);
$limit = ai_limit($plan);
$used = ai_used((int) $u['id']);
if ($used >= $limit) respond(['ok' => false, 'error' => $limit === 0 ? 'Der Coach ist Teil von Pro und Lifetime.' : 'Dein Coach-Kontingent für diesen Monat ist aufgebraucht.', 'code' => 'limit', 'plan' => $plan, 'used' => $used, 'limit' => $limit], 402);
limit_attempts('coach', 60);

[$msgs, $stable] = coach_history(is_array($b['messages'] ?? null) ? $b['messages'] : []);
if (!$msgs || end($msgs)['role'] !== 'user') respond(['ok' => false, 'error' => 'bad_request'], 400);

$memory = memory_of((int) $u['id']);
$memText = $memory ? implode("\n", array_map(fn($m) => '- ' . $m['text'], $memory)) : '(noch leer)';
$context = mb_substr((string) ($b['context'] ?? ''), 0, 13000); // App und Web kürzen selbst auf 12.000 Zeichen
// Zwei Cache-Marken: Die Regeln sind für alle gleich, die Daten bleiben im selben Chat gleich (auch wenn vorn Nachrichten wegfallen).
$cache = ['type' => 'ephemeral'];
$system = [['type' => 'text', 'text' => COACH_SYSTEM, 'cache_control' => $cache], ['type' => 'text', 'cache_control' => $cache, 'text' => "Heute: " . gmdate('Y-m-d') . "\n\nGEDÄCHTNIS:\n$memText\n\nDATEN (vom Nutzer aus der App, Stand jetzt):\n" . ($context !== '' ? $context : '(keine)')]];

$extra = $stable ? ['cache_control' => $cache] : []; // gleicher Vorspann im selben Chat kostet beim nächsten Mal 1/20
$res = ['ok' => false];
if (coach_is_simple($msgs)) $res = claude('coach', $system, $msgs, 1500, ['model' => coach_cfg('coach_cheap_model', COACH_CHEAP_MODEL), 'output_config' => ['effort' => 'low']] + $extra, 20);
if (!$res['ok'] || !empty($res['refused'])) $res = claude('coach', $system, $msgs, 1500, $extra); // Hauptmodell: der Normalfall, und wenn das günstige nicht antwortet
if (!$res['ok']) respond(['ok' => false, 'error' => $res['error']], 502);

$db = app_db();
$db->prepare('INSERT INTO app_ai_usage (user_id, month, count) VALUES (?, ?, 1) ON CONFLICT(user_id, month) DO UPDATE SET count = count + 1')->execute([$u['id'], gmdate('Y-m')]);

$added = [];
$reply = preg_replace_callback('#<merken>(.*?)</merken>#su', function ($m) use (&$added) {
    $t = trim(mb_substr(strip_tags($m[1]), 0, 200));
    if ($t !== '' && count($added) < 4) $added[] = $t;
    return '';
}, $res['text']);
if ($added && count($memory) < 100) {
    $ins = $db->prepare('INSERT INTO app_memory (user_id, text) VALUES (?, ?)');
    foreach (array_slice($added, 0, 100 - count($memory)) as $t) $ins->execute([$u['id'], $t]);
}
respond(['ok' => true, 'reply' => trim($reply), 'remembered' => $added, 'used' => $used + 1, 'limit' => $limit, 'plan' => $plan]);
