# vialnote.de – Landing Page

Statische Seite (Design „Aurora Steel“) + kleines PHP-Backend mit SQLite. Läuft auf normalem Webspace (Timme Hosting, Deutschland), ohne Zusatzdienste.

## Aufbau
```
web/        → Inhalt des Web-Ordners (Document Root von vialnote.de)
  api/      → subscribe.php, confirm.php, unsubscribe.php, feedback.php, admin/export.php
private/    → liegt NEBEN dem Web-Ordner, nicht darin (lib.php, config.php, data/vialnote.sqlite)
```
Die PHP-Dateien in `web/api/` laden `../../private/lib.php`. Auf dem Server also z. B.:
`…/vialnote.de/web/` und `…/vialnote.de/private/`.

## Was die Seite kann
- Früh-Zugang mit Einwilligungs-Checkbox und Double-Opt-In (Mail → `/bestaetigen.html` → Klick)
- Abmelden löscht die Adresse vollständig (`/abmelden.html`)
- Anonyme Abstimmung (Top 3 aus 12 Funktionen), Freitext-Wunsch, „Womit dokumentierst du heute?“
- Auswertung als JSON: `GET /api/admin/export.php` mit Header `Authorization: Bearer <admin_token>` (`?emails=1` liefert zusätzlich die bestätigten Adressen)
- Keine Cookies, kein Tracking, Schriften selbst gehostet; Spam-Schutz per Honeypot + Limit pro gesalzenem IP-Hash
- Unbestätigte Anmeldungen werden nach 7 Tagen gelöscht
- Admin-Dashboard unter `/admin/` (siehe unten)
- Datenbank und Tabellen legt das Backend beim ersten Aufruf selbst an

## Einrichtung
1. Im Kundenpanel: PHP ≥ 8.0 für vialnote.de aktivieren (mit `pdo_sqlite`, `mbstring`), SSL (Let's Encrypt) an, Weiterleitung auf HTTPS.
2. Postfach `hallo@vialnote.de` anlegen; SPF/DKIM für die Domain aktivieren (damit die Bestätigungsmails nicht im Spam landen).
3. Hochladen: `web/*` in den Web-Ordner, `private/` daneben.
4. `private/config.sample.php` nach `private/config.php` kopieren und `admin_token` (≥ 20 Zeichen) und `ip_salt` mit Zufallswerten füllen.
5. Prüfen: `https://vialnote.de/private/config.php` darf NICHT erreichbar sein (sollte es nicht, wenn `private/` außerhalb des Web-Ordners liegt).
6. Impressum und Datenschutz: Platzhalter in `web/impressum.html` und `web/datenschutz.html` ersetzen und prüfen lassen.

Bei nginx gelten `.htaccess`-Dateien nicht. Die wichtigsten Sicherheits-Header stehen deshalb zusätzlich als `<meta>` in jeder Seite.

## Deploy per SSH
```
rsync -av --delete --exclude 'api/' web/ USER@HOST:PFAD/web/
rsync -av web/api/ USER@HOST:PFAD/web/api/
rsync -av --exclude config.php --exclude data/ private/ USER@HOST:PFAD/private/
```

## Lokal testen
```
VIALNOTE_CONFIG=/pfad/zu/test-config.php php -S localhost:8790 -t web
```
Mit `'mail_log' => true` in der Config landen Mails in `private/data/mail.log` statt im Postfach.

## Neue Funktion zur Abstimmung hinzufügen
In `web/index.html` im Abschnitt `#mitbestimmen` eine weitere `<label class="vote">` mit neuer `value`-ID (nur `a-z` und `_`) einfügen. Das Backend nimmt jede gültige ID an.

## Admin-Dashboard (`/admin/`)
Geschützte Steuerzentrale mit Login, Glass-Design hell/dunkel, als App installierbar (PWA). Bereiche: Übersicht mit Verläufen, Anmeldungen (CSV, Löschen), Wünsche & Abstimmung, Bewertungen, Redaktionsplan, Influencer, Shop-Kooperationen, Mail-Vorlagen, KI-Assistent, Abo-Pläne. Downloads und Zahlungen sind vorbereitet, bis App bzw. Zahlungsanbieter existieren.

- **Login:** Passwort ist `admin_password_hash` aus `private/config.php`. Solange der fehlt, gilt der `admin_token` als Passwort.
  Eigenes Passwort setzen: `php -r 'echo password_hash("DEIN-PASSWORT", PASSWORD_DEFAULT), "\n";'` und das Ergebnis als `'admin_password_hash' => '…'` in die Config.
- Schutz: 8 Fehlversuche pro Stunde und IP, Session-Cookie nur für `/admin/` (HttpOnly, SameSite=Strict, Secure), CSRF-Token, Abmeldung nach 12 h Inaktivität, `noindex`.
- **Outreach:** Mails werden aus Vorlagen mit Platzhaltern (`{name}`, `{ansprechpartner}`, `{plattform}`, `{website}`) vorbereitet und nur kopiert oder im eigenen Mail-Programm geöffnet. Nichts wird automatisch verschickt.
- **Neue Felder:** in `private/admin_schema.php` eintragen. Fehlende Spalten legt das Dashboard beim nächsten Aufruf selbst an.
- Deploy: `web/admin/` wird mit dem `web/`-Ordner hochgeladen, `private/admin_schema.php` mit `private/`.
- **KI-Assistent:** schreibt Mails, Captions und Antworten über die Claude API (`anthropic_api_key` in `private/config.php`). Regeln (keine Heilversprechen, keine Dosierangaben, keine Werbung für Substanzen/Shops) stehen in `private/admin_ai.php`. E-Mail-Adressen werden nicht an die KI geschickt.
- **Schlüssel (`?p=keys`):** alle Schlüssel und IDs nach Dienst, mit Status. Ein neuer Dienst kommt als Eintrag in `$KEYS` in `web/admin/index.php` dazu. Test: `python3 tools/test_keys.py`.
- **KI in der EU:** Alle KI-Aufrufe laufen über `private/ai_request.php`. `private/ai_provider.php` sagt, welcher Weg gilt: Anthropic (USA) oder Amazon Bedrock (EU-Profil, Frankfurt). Den Bedrock-Schlüssel trägt man unter Schlüssel (`?p=keys`) ein, dort wird er echt getestet. Umschalten:
  1. `git apply --check tools/ki-eu.patch && git apply tools/ki-eu.patch`, committen.
  2. `python3 tools/deploy.py private/ai_provider.php web/datenschutz.html web/konto-loeschen.html web/index.html`. Technik und Texte wechseln so in einem Upload.
  3. Zurück: `git apply -R tools/ki-eu.patch` und dieselben vier Dateien hochladen.
- **Test:** `php tools/ai_request_test.php` (ohne Netz, mit lokalem Ersatz-Server).
- **KI-Kosten (`?p=kosten`):** `ai_log()` in `private/ai_request.php` zählt Tokens und Kosten jeder Antwort als Tagessumme je Funktion und Modell (Tabelle `a_ai_usage`, ohne Inhalte und Nutzer). Neues Modell: Preis in `AI_PRICES` ergänzen, sonst zeigt die Seite „Preis fehlt“.
- **Coach-Kostenbremsen:** `private/coach_lib.php`. Klar einfache Nachrichten beantwortet Haiku, alles zu Gesundheit und alles Unklare das Hauptmodell. Lange Chats werden ab 12.000 Zeichen gekürzt, die neuesten Nachrichten bleiben ganz. Grenzwerte in `config.php` änderbar, Test: `php tools/coach_test.php`.
- **Schnittstelle für eine Admin-App:** `GET /admin/api.php?r=stats` mit Header `Authorization: Bearer <admin_token>` liefert alle Kennzahlen der Übersicht als JSON.
- **Tester:** Einladung per E-Mail (oder WhatsApp), Rundnachrichten unter `?p=testers&msg=1` an einen privaten Telegram-Kanal (Bot-Token wird dort hinterlegt) und per E-Mail an Tester mit „Neuigkeiten über: E-Mail“. Fehler, Ideen und Fragen der Tester kommen über den Bot ins Postfach (`&inbox=1`, Webhook `web/api/tg.php`, Texte in `private/tg_bot.php`), anonyme Kanal-Umfragen unter `&poll=1`. Code: `private/admin_tg.php`, `private/tg_bot.php`, Test: `python3 tools/test_tester.py`.
