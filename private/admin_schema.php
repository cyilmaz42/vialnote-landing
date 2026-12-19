<?php
// Listen im Dashboard. Eine neue Spalte hier eintragen: Tabelle bekommt sie beim nächsten Aufruf automatisch.
// Feldtypen: text, textarea, date, number, url, email, select (opts).
const OUTREACH_STATUS = ['recherche' => 'Recherche', 'entwurf' => 'Entwurf fertig', 'angeschrieben' => 'Angeschrieben',
    'nachfassen' => 'Nachfassen', 'antwort' => 'Antwort erhalten', 'zusage' => 'Zusage', 'absage' => 'Absage', 'pausiert' => 'Pausiert'];

const TESTER_STATUS = ['neu' => 'Neu', 'eingeladen' => 'Eingeladen', 'installiert' => 'Installiert', 'feedback' => 'Feedback gegeben', 'inaktiv' => 'Inaktiv'];

return [
    'testers' => [
        'title' => 'Tester', 'one' => 'Tester', 'order' => "CASE status WHEN 'neu' THEN 0 WHEN 'eingeladen' THEN 1 WHEN 'inaktiv' THEN 3 ELSE 2 END, id DESC",
        'intro' => 'Leute zum Testen per WhatsApp einladen. iPhone bekommt den TestFlight-Link, Android den Play-Testlink. Bei Android muss die Gmail-Adresse vorher in der Play-Testerliste stehen.',
        'whatsapp' => true,
        'fields' => [
            'name' => ['Name', 'text'],
            'telefon' => ['WhatsApp-Nummer', 'text'],
            'geraet' => ['Gerät', 'select', ['iphone' => 'iPhone', 'android' => 'Android']],
            'gmail' => ['Google-Konto (Gmail, nur Android)', 'email'],
            'play_liste' => ['In Play-Testerliste', 'select', ['nein' => 'Noch nicht', 'ja' => 'Eingetragen']],
            'status' => ['Status', 'select', TESTER_STATUS],
            'eingeladen_am' => ['Eingeladen am', 'date'],
            'notiz' => ['Notiz / Feedback', 'textarea'],
        ],
        'list' => ['name', 'geraet', 'telefon', 'status', 'eingeladen_am'],
    ],
    'content' => [
        'title' => 'Redaktionsplan', 'one' => 'Beitrag', 'order' => 'datum ASC, id ASC', 'ai' => 'text',
        'intro' => 'Posts für Instagram, TikTok, YouTube & Co. planen. Hinweis: keine Heilversprechen, keine Dosierangaben, keine Werbung für Peptide als Arzneimittel.',
        'fields' => [
            'datum' => ['Datum', 'date'],
            'kanal' => ['Kanal', 'select', ['instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'reddit' => 'Reddit', 'x' => 'X', 'newsletter' => 'Newsletter', 'blog' => 'Blog/Website']],
            'format' => ['Format', 'select', ['post' => 'Post', 'reel' => 'Reel/Video', 'story' => 'Story', 'karussell' => 'Karussell', 'artikel' => 'Artikel', 'mail' => 'Mail']],
            'titel' => ['Thema / Titel', 'text'],
            'text' => ['Caption / Skript', 'textarea'],
            'status' => ['Status', 'select', ['idee' => 'Idee', 'entwurf' => 'Entwurf', 'fertig' => 'Fertig', 'geplant' => 'Geplant', 'veroeffentlicht' => 'Veröffentlicht']],
            'link' => ['Link zum Beitrag', 'url'],
            'notiz' => ['Notiz', 'textarea'],
        ],
        'list' => ['datum', 'kanal', 'format', 'titel', 'status'],
    ],
    'influencer' => [
        'title' => 'Influencer', 'one' => 'Influencer', 'order' => "CASE status WHEN 'absage' THEN 1 ELSE 0 END, naechster_schritt IS NULL, naechster_schritt, id DESC",
        'intro' => 'Kontakte und Status. Mails werden hier nur vorbereitet, verschickt wird aus deinem eigenen Postfach.',
        'outreach' => 'influencer',
        'fields' => [
            'name' => ['Name', 'text'],
            'plattform' => ['Plattform', 'select', ['instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'podcast' => 'Podcast', 'andere' => 'Andere']],
            'profil' => ['Profil-Link', 'url'],
            'follower' => ['Follower', 'number'],
            'email' => ['E-Mail', 'email'],
            'status' => ['Status', 'select', OUTREACH_STATUS],
            'letzter_kontakt' => ['Letzter Kontakt', 'date'],
            'naechster_schritt' => ['Nächster Schritt am', 'date'],
            'deal' => ['Absprache (Code, Vergütung …)', 'text'],
            'notiz' => ['Notiz', 'textarea'],
        ],
        'list' => ['name', 'plattform', 'follower', 'status', 'naechster_schritt'],
    ],
    'shops' => [
        'title' => 'Shop-Kooperationen', 'one' => 'Shop', 'order' => "CASE status WHEN 'absage' THEN 1 ELSE 0 END, naechster_schritt IS NULL, naechster_schritt, id DESC",
        'intro' => 'Partner-Shops bewerben Vialnote auf ihren eigenen Kanälen. In der App selbst gibt es keine Shop-Links.',
        'outreach' => 'shop',
        'fields' => [
            'name' => ['Shop', 'text'],
            'website' => ['Website', 'url'],
            'ansprechpartner' => ['Ansprechpartner', 'text'],
            'email' => ['E-Mail', 'email'],
            'land' => ['Land', 'text'],
            'status' => ['Status', 'select', OUTREACH_STATUS],
            'letzter_kontakt' => ['Letzter Kontakt', 'date'],
            'naechster_schritt' => ['Nächster Schritt am', 'date'],
            'deal' => ['Absprache (Rabattcode, Newsletter, Banner …)', 'text'],
            'notiz' => ['Notiz', 'textarea'],
        ],
        'list' => ['name', 'land', 'status', 'naechster_schritt'],
    ],
    'templates' => [
        'title' => 'Mail-Vorlagen', 'one' => 'Vorlage', 'order' => 'zielgruppe, name',
        'intro' => 'Platzhalter: {name}, {ansprechpartner}, {plattform}, {website}. Sie werden beim Kontakt automatisch ersetzt.',
        'fields' => [
            'name' => ['Name der Vorlage', 'text'],
            'zielgruppe' => ['Für', 'select', ['influencer' => 'Influencer', 'shop' => 'Shops']],
            'betreff' => ['Betreff', 'text'],
            'text' => ['Text', 'textarea'],
        ],
        'list' => ['name', 'zielgruppe', 'betreff'],
        'seed' => [
            ['name' => 'Erstkontakt Influencer', 'zielgruppe' => 'influencer', 'betreff' => 'Vialnote x {name}: früher Zugang für deine Community',
             'text' => "Hi {name},\n\nich bin Cetin von Vialnote. Wir bauen gerade eine App, mit der man Injektionen, Vorrat und Körperwerte privat dokumentiert: übersichtlich, ohne Tracking, Daten bleiben beim Nutzer.\n\nDeine Inhalte auf {plattform} passen gut zu dem, was wir vorhaben. Hättest du Lust, die App vor dem Start zu testen und uns ehrliches Feedback zu geben? Für dich und deine Community gäbe es frühen Zugang und Pro gratis zum Start.\n\nWichtig für uns: Vialnote ist ein Tagebuch, kein Medizinprodukt, und gibt keine Dosierempfehlungen. Werbung für bestimmte Substanzen machen wir nicht.\n\nMehr Infos: https://www.vialnote.de\n\nViele Grüße\nCetin\nVialnote · LuminexSolutions GbR"],
            ['name' => 'Erstkontakt Shop', 'zielgruppe' => 'shop', 'betreff' => 'Kooperation: Vialnote für eure Kunden',
             'text' => "Hallo {ansprechpartner},\n\nich bin Cetin von Vialnote. Wir bringen eine App heraus, in der Nutzer ihre Einnahmen, ihren Vorrat und Körperwerte privat dokumentieren, inklusive Erinnerung, wenn der Vorrat zur Neige geht.\n\nWir suchen Partner, die Vialnote ihren Kunden empfehlen, z. B. im Newsletter, auf Social Media oder als Hinweis beim Versand. Im Gegenzug bekommen eure Kunden einen exklusiven Vorteil beim Pro-Abo. In der App selbst verlinken wir keine Shops.\n\nHättet ihr Interesse an einem kurzen Austausch?\n\nMehr Infos: https://www.vialnote.de\n\nViele Grüße\nCetin\nVialnote · LuminexSolutions GbR"],
        ],
    ],
    'reviews' => [
        'title' => 'Bewertungen', 'one' => 'Bewertung', 'order' => 'datum DESC, id DESC', 'ai' => 'antwort',
        'intro' => 'Bis die App in den Stores ist, von Hand pflegen (z. B. Feedback von Testern). Später kommen sie automatisch aus App Store Connect und Google Play.',
        'fields' => [
            'datum' => ['Datum', 'date'],
            'quelle' => ['Quelle', 'select', ['app_store' => 'App Store', 'google_play' => 'Google Play', 'tester' => 'Tester', 'social' => 'Social Media', 'mail' => 'Mail']],
            'sterne' => ['Sterne (1–5)', 'number'],
            'autor' => ['Von', 'text'],
            'text' => ['Text', 'textarea'],
            'antwort' => ['Unsere Antwort', 'textarea'],
            'status' => ['Status', 'select', ['offen' => 'Offen', 'beantwortet' => 'Beantwortet', 'erledigt' => 'Erledigt']],
        ],
        'list' => ['datum', 'quelle', 'sterne', 'autor', 'status'],
    ],
    'plans' => [
        'title' => 'Abo-Pläne', 'one' => 'Plan', 'order' => 'sortierung, id',
        'intro' => 'Planung der Pakete. Die echten Preise werden später in App Store Connect und Google Play Console angelegt; die Produkt-IDs hier müssen dort gleich lauten.',
        'fields' => [
            'name' => ['Name', 'text'],
            'produkt_id' => ['Produkt-ID (Store)', 'text'],
            'art' => ['Art', 'select', ['free' => 'Kostenlos', 'monat' => 'Abo monatlich', 'jahr' => 'Abo jährlich', 'lifetime' => 'Einmalkauf (Lifetime)']],
            'preis' => ['Preis in € (geplant)', 'text'],
            'testphase' => ['Testphase (Tage)', 'number'],
            'leistungen' => ['Leistungen', 'textarea'],
            'status' => ['Status', 'select', ['entwurf' => 'Entwurf', 'aktiv' => 'Aktiv', 'archiv' => 'Archiv']],
            'sortierung' => ['Reihenfolge', 'number'],
        ],
        'list' => ['name', 'art', 'preis', 'produkt_id', 'status'],
    ],
];
