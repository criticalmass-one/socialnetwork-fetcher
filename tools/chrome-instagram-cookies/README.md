# Instagram Cookies → feeds.maltehuebner.dev (Chrome-Extension)

Liest die für die Instagram-Sitzung nötigen Cookies aus dem Browser (`COOKIE_NAMES` in `popup.js`, inkl. der httpOnly-Cookies
wie `sessionid`, die ein normales Script **nicht** lesen kann) und lädt sie als
yt-dlp-`cookies.txt` (Netscape-Format) per `PUT /api/yt-dlp-cookies` in die
feeds-App. Dort schreibt der `CookieController` sie nach `YT_DLP_COOKIES_FILE`
(`…/feeds.maltehuebner.dev/var/yt-dlp-cookies.txt`). Danach kann yt-dlp die
Instagram-Medien herunterladen.

## Installation (entpackt, „Developer Mode")
1. Chrome → `chrome://extensions/`
2. Oben rechts **Entwicklermodus** aktivieren
3. **„Entpackte Erweiterung laden"** → diesen Ordner (`tools/chrome-instagram-cookies/`) wählen
4. Auf das Extension-Icon → **Einstellungen…** → **API-Token** (der feeds-Bearer-Token, gleich wie im WP-Instagram-Block) eintragen, speichern. Das Token bleibt lokal auf diesem Gerät, die Zieladresse steht fest in `settings.js`.
5. Der Name dieses Clients muss auf dem Server in `YT_DLP_COOKIES_CLIENT` stehen, sonst antwortet der Endpoint mit 403.

**Update von 1.0.0:** Das erste Gerät übernimmt das Token aus dem synchronisierten Speicher und entfernt es dort.
Token vor dem Update sichern und auf jedem weiteren Gerät neu eintragen.

## Benutzung
1. In **diesem** Chrome bei `instagram.com` mit dem gewünschten Account **einloggen**.
2. Extension-Icon anklicken → **„Cookies an feeds senden"**.
3. Erfolgsmeldung „✓ N Cookies gespeichert".

## Hinweise
- **Sicherheit:** Die Cookies = aktive Instagram-Session. Übertragung nur per HTTPS,
  der Endpoint ist Bearer-Token-geschützt, die Datei wird mit `0600` geschrieben.
- **Account:** Möglichst ein separater Instagram-Account, nicht der Hauptaccount.
- **Ablauf:** Instagram-Cookies laufen nach Tagen/Wochen ab → bei Bedarf einfach
  erneut „senden" klicken (kein scp, kein Server-Login nötig).
- Kein Icon mitgeliefert — Chrome nutzt einen Platzhalter; optional eine
  `icon128.png` ergänzen und im `manifest.json` referenzieren.
