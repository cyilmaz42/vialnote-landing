<?php
declare(strict_types=1);
// Barcode -> Produkt aus Open Food Facts (ODbL). Über unseren Server, damit die IP der Nutzer nicht an OFF geht; 30 Tage zwischengespeichert.
require __DIR__ . '/../../../private/app_lib.php';

$ean = preg_replace('/\D/', '', (string) ($_GET['ean'] ?? ''));
if (strlen($ean) < 8 || strlen($ean) > 14) respond(['ok' => false, 'error' => 'Ungültiger Barcode.'], 400);
limit_attempts('food', 300);
$db = app_db();
$st = $db->prepare("SELECT json FROM food_cache WHERE ean=? AND at > datetime('now', CASE WHEN json IS NULL THEN '-1 day' ELSE '-30 days' END)");
$st->execute([$ean]);
$hit = $st->fetch();
if ($hit) respond(['ok' => true, 'product' => $hit['json'] === null ? null : json_decode($hit['json'], true)]);

$ch = curl_init('https://world.openfoodfacts.org/api/v2/product/' . $ean . '.json?fields=product_name,product_name_de,product_name_en,generic_name,brands,quantity,serving_size,serving_quantity,nutriments');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_HTTPHEADER => ['User-Agent: Vialnote/1.0 (https://www.vialnote.de; info@vialnote.de)']]);
$raw = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($raw === false || ($status !== 200 && $status !== 404)) respond(['ok' => false, 'error' => 'Die Produktdatenbank ist gerade nicht erreichbar.'], 502);
$p = json_decode((string) $raw, true)['product'] ?? null;
$out = null;
if ($p) {
    $n = $p['nutriments'] ?? [];
    $v = function (string $k) use ($n) { $x = $n["{$k}_100g"] ?? null; return is_numeric($x) ? round((float) $x, 2) : null; }; // fehlt = keine Angabe
    $kcal = $v('energy-kcal');
    if ($kcal === null && $v('energy') !== null) $kcal = round($v('energy') / 4.184); // nur kJ angegeben
    $out = [
        'ean' => $ean,
        'name' => trim((string) ($p['product_name_de'] ?? '') ?: (string) ($p['product_name'] ?? '') ?: (string) ($p['product_name_en'] ?? '') ?: (string) ($p['generic_name'] ?? '')),
        'brand' => trim(explode(',', (string) ($p['brands'] ?? ''))[0]),
        'qty' => (string) ($p['quantity'] ?? ''),
        'serving' => is_numeric($p['serving_quantity'] ?? null) ? (float) $p['serving_quantity'] : null,
        'v' => [$kcal, $v('proteins'), $v('fat'), $v('saturated-fat'), $v('carbohydrates'), $v('sugars'), $v('fiber'), $v('salt')],
    ];
    if ($out['name'] === '' && $kcal === null) $out = null;
}
$db->prepare("INSERT INTO food_cache (ean, json, at) VALUES (?, ?, datetime('now')) ON CONFLICT(ean) DO UPDATE SET json=excluded.json, at=excluded.at")
    ->execute([$ean, $out === null ? null : json_encode($out, JSON_UNESCAPED_UNICODE)]);
respond(['ok' => true, 'product' => $out]);
