# vialnote.de – Landing Page

Statische Seite (Design „Aurora Steel“) + kleines Backend auf **Cloudflare Pages Functions** mit **D1-Datenbank (EU-Gerichtsbarkeit)**.
Bestätigungsmails (Double-Opt-In) über **Brevo** (Frankreich, EU-Server).

## Was die Seite kann
- Früh-Zugang-Anmeldung mit Einwilligungs-Checkbox und Double-Opt-In (`/api/subscribe` → Mail → `/bestaetigen.html` → `/api/confirm`)
- Abmelden löscht die Adresse vollständig (`/abmelden.html` → `/api/unsubscribe`)
- Anonyme Abstimmung (Top 3 aus 12 Funktionen), Freitext-Wunsch, „Womit dokumentierst du heute?“ (`/api/feedback`)
- Auswertung als JSON: `GET /api/admin/export` mit Header `Authorization: Bearer <ADMIN_TOKEN>` (`?emails=1` liefert zusätzlich die bestätigten Adressen)
- Keine Cookies, kein Tracking, Schriften selbst gehostet, Spam-Schutz per Honeypot + Limit pro gesalzenem IP-Hash
- Unbestätigte Anmeldungen werden nach 7 Tagen gelöscht

## Einrichtung (einmalig)
1. **Cloudflare-Konto** (kostenlos) anlegen.
2. Datenbank anlegen und Tabellen erstellen:
   ```
   npx wrangler login
   npx wrangler d1 create vialnote --jurisdiction eu
   # database_id in wrangler.toml eintragen
   npx wrangler d1 execute vialnote --remote --file=schema.sql
   ```
3. **Pages-Projekt**: Cloudflare-Dashboard → Workers & Pages → Erstellen → Pages → mit GitHub-Repo verbinden.
   Build-Befehl leer lassen, Ausgabeordner `public`. Die D1-Bindung `DB` kommt aus `wrangler.toml`.
4. **Geheimnisse** (Pages-Projekt → Einstellungen → Variablen und Geheimnisse, Typ „Secret“):
   `BREVO_API_KEY`, `ADMIN_TOKEN` (langes Zufallspasswort), `IP_SALT` (Zufallswert).
5. **Brevo-Konto** (kostenlos, 300 Mails/Tag): Absender-Domain `vialnote.de` hinzufügen, die angezeigten DNS-Einträge (DKIM, Brevo-Code, DMARC) setzen, API-Schlüssel erzeugen.
6. **Domain**: Pages-Projekt → Benutzerdefinierte Domains → `vialnote.de` und `www.vialnote.de` hinzufügen.
   Am einfachsten zieht die Domain mit ihren Nameservern zu Cloudflare um, sonst CNAME auf `<projekt>.pages.dev`.
7. **Impressum und Datenschutz**: Platzhalter in `public/impressum.html` und `public/datenschutz.html` ersetzen (rechtlich prüfen lassen).

## Lokal testen
```
npx wrangler d1 execute vialnote --local --file=schema.sql
npx wrangler pages dev        # http://localhost:8788, Mails erscheinen im Terminal
```
Für lokal eine `.dev.vars` mit `ADMIN_TOKEN=…`, `IP_SALT=…`, `SITE_URL=http://localhost:8788` anlegen (ist in `.gitignore`).

## Neue Funktion zur Abstimmung hinzufügen
In `public/index.html` im Abschnitt `#mitbestimmen` eine weitere `<label class="vote">` mit neuer `value`-ID (nur `a-z` und `_`) einfügen. Das Backend nimmt jede gültige ID an.
