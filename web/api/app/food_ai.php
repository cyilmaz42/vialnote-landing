<?php
declare(strict_types=1);
// KI fürs Essen: Teller-Foto, Beschreibung oder Nährwerttabelle -> Lebensmittel mit Gramm und Werten je 100 g (Schätzung).
// Zusatz-Abo "Ernährung KI" (150 im Monat) oder einmalig 20 Gratis-Versuche. Jeder beantwortete Aufruf zählt (auch "nichts erkannt"), Fehler nicht.
require __DIR__ . '/../../../private/app_lib.php';

const FOOD_SYSTEM = <<<'TXT'
Du erkennst Essen und Getränke für ein privates Ernährungstagebuch. Gib nur zurück, was im Bild oder Text vorkommt.
- items: jedes erkennbare Lebensmittel bzw. jede Komponente einzeln (z. B. Reis, Hähnchen, Soße getrennt), name kurz und allgemein (z. B. "Basmatireis gekocht", nicht die Marke, außer sie ist klar lesbar). Höchstens 12 Einträge: Kleinigkeiten (Gewürze, Garnitur) weglassen oder zusammenfassen.
- grams: geschätzte essbare Menge in Gramm (Getränke: ml = g). Nutze Tellergröße, Besteck und Hände als Maßstab. Bei einer Textangabe wie "2 Eier" rechne in Gramm um.
- Nährwerte immer je 100 g des Lebensmittels in dem Zustand, wie es gegessen wird (gekocht, gebraten), aus allgemeinem Wissen über typische Zusammensetzung. kcal, Eiweiß, Fett, davon gesättigte Fettsäuren, Kohlenhydrate, davon Zucker, Ballaststoffe, Salz in g.
- confidence: high, medium oder low, ehrlich. Versteckte Zutaten (Öl, Butter, Soßen) als eigenes Item mit low, wenn wahrscheinlich.
- Modus "label": Lies die Nährwerttabelle ab (Spalte je 100 g bzw. 100 ml). Ein Item, name = Produktname falls sichtbar, sonst "Produkt", grams = 100, confidence high wenn gut lesbar. Rechne nicht, lies ab; kJ nur umrechnen, wenn kcal fehlt.
- Ist nichts Essbares zu sehen oder zu lesen: items leer, note kurz warum.
- Keine Bewertung, keine Ernährungs- oder Mengenempfehlung, keine Diät-Tipps. note höchstens ein kurzer sachlicher Satz.
- Namen und note in der Sprache LANG.
TXT;

$num = ['type' => 'number'];
$schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['items', 'note'], 'properties' => [
    'note' => ['type' => 'string'],
    'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
        'required' => ['name', 'grams', 'confidence', 'kcal', 'protein', 'fat', 'sat_fat', 'carbs', 'sugar', 'fiber', 'salt'],
        'properties' => ['name' => ['type' => 'string'], 'grams' => $num, 'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
            'kcal' => $num, 'protein' => $num, 'fat' => $num, 'sat_fat' => $num, 'carbs' => $num, 'sugar' => $num, 'fiber' => $num, 'salt' => $num]]],
]];

$u = auth_user();
$b = read_json();
if (!$u['ai_consent_at']) respond(['ok' => false, 'error' => 'consent'], 403);
$s = food_status($u);
// Erst reservieren, dann rufen: parallele Anfragen können das Kontingent so nicht überziehen.
$db = app_db();
$db->prepare('INSERT OR IGNORE INTO app_food_usage (user_id, month, count) VALUES (?, ?, 0)')->execute([$u['id'], $s['month']]);
$res_ = $db->prepare('UPDATE app_food_usage SET count = count + 1 WHERE user_id=? AND month=? AND count < ?');
$res_->execute([$u['id'], $s['month'], $s['limit']]);
$giveBack = fn() => $db->prepare('UPDATE app_food_usage SET count = count - 1 WHERE user_id=? AND month=? AND count > 0')->execute([$u['id'], $s['month']]);
if ($res_->rowCount() === 0) respond(['ok' => false, 'code' => 'limit', 'error' => $s['active'] ? 'Dein Kontingent für Essens-KI ist diesen Monat aufgebraucht.' : 'Deine Gratis-Versuche sind aufgebraucht. Mit „Ernährung KI“ geht es weiter.', 'food' => $s], 402);
limit_attempts('food_ai', 40);
register_shutdown_function(function () use (&$counted, $giveBack) { if (!$counted) $giveBack(); }); // jeder Abbruch (400, 502) gibt den Versuch zurück
$counted = false;

$mode = in_array($b['mode'] ?? '', ['photo', 'text', 'label'], true) ? $b['mode'] : 'photo';
$lang = preg_replace('/[^a-z]/', '', (string) ($b['lang'] ?? 'de')) ?: 'de';
$content = [];
if ($mode !== 'text') {
    $img = (string) ($b['image'] ?? '');
    if ($img === '' || strlen($img) > 3_000_000 || base64_decode($img, true) === false) respond(['ok' => false, 'error' => 'Das Foto fehlt oder ist zu groß.'], 400);
    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $img]];
}
$text = trim(mb_substr((string) ($b['text'] ?? ''), 0, 1000));
if ($mode === 'text' && $text === '') respond(['ok' => false, 'error' => 'Bitte beschreibe kurz, was du gegessen hast.'], 400);
$content[] = ['type' => 'text', 'text' => "Modus: $mode\nLANG: $lang" . ($text !== '' ? "\nNutzer schreibt: $text" : '')];

$res = claude('food', FOOD_SYSTEM, [['role' => 'user', 'content' => $content]], 1000, [
    'model' => cfg('food_model') ?: 'claude-sonnet-5-5',
    'thinking' => ['type' => 'between_tools'], // ohne Denk-Tokens reichen 1.000 Tokens für ca. 12 Lebensmittel; mehr bricht ab und der Versuch wird zurückgegeben
    'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
]);
$out = $res['ok'] ? json_decode($res['text'], true) : null;
if (!is_array($out) || !is_array($out['items'] ?? null)) respond(['ok' => false, 'error' => $res['error'] ?? 'Das hat nicht geklappt. Bitte nochmal versuchen.'], 502);

$items = [];
foreach (array_slice($out['items'], 0, 12) as $i) {
    $g = fn($k, $max) => max(0, min($max, round((float) ($i[$k] ?? 0), 2)));
    $items[] = ['name' => mb_substr((string) $i['name'], 0, 80), 'grams' => $g('grams', 3000), 'confidence' => $i['confidence'],
        'v' => [$g('kcal', 900), $g('protein', 100), $g('fat', 100), $g('sat_fat', 100), $g('carbs', 100), $g('sugar', 100), $g('fiber', 100), $g('salt', 100)]];
}
$counted = true;
respond(['ok' => true, 'items' => $items, 'note' => mb_substr((string) ($out['note'] ?? ''), 0, 300), 'food' => ['active' => $s['active'], 'used' => $s['used'] + 1, 'limit' => $s['limit']]]);
