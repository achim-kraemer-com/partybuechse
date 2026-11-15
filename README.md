# Partybüchse

Gäste scannen einen QR-Code, wünschen sich Songs aus dem Spotify-Katalog, bewerten die Wünsche der anderen, und die Partybüchse startet den bestbewerteten Titel auf dem Spotify-Gerät des Hosts.

- Jeder Gast hat **3 Stimmen** (einstellbar). Ein eigener Wunsch kostet eine Stimme, Stimmen für fremde Wünsche ebenfalls.
- Sobald ein Wunsch gelaufen ist, bekommen alle Wähler ihre Stimme zurück.
- Gäste brauchen **keine App und keinen Account**. Der Host-Bereich liegt hinter einer Login-Maske; nur der Host verbindet sein Spotify-Premium-Konto.
- Die Musik läuft über den normalen Spotify-Client des Hosts (Spotify Connect). **Die Partybüchse ist der DJ:** Sie startet jeden Wunsch selbst, kurz vor dem Ende des laufenden Titels, und gibt dem Player die nächsten Wünsche gleich mit – so spielt Spotify zwischen zwei Wünschen nie etwas Eigenes. Was der Host selbst abspielt, läuft weiter, solange nichts gewünscht ist.

Symfony 7.4 · PHP ≥ 8.2 · SQLite · kein Build-Schritt im Frontend · Docker-Image für den Server.

## 1. Spotify-App anlegen

1. <https://developer.spotify.com/dashboard> → **Create app**.
2. *Redirect URI*: lokal `http://127.0.0.1:8000/spotify/callback` (Spotify akzeptiert kein `localhost`, nur die Loopback-IP), auf dem Server `https://deine-domain.de/spotify/callback`. Beide können gleichzeitig eingetragen sein.
3. *Which API/SDKs are you planning to use?* → **Web API**.
4. Client-ID und Client-Secret kopieren.

Die Partybüchse fragt diese Berechtigungen an: `user-read-playback-state`,
`user-modify-playback-state`, `user-read-currently-playing` und `playlist-modify-private` – die
letzte für die Playlist, aus der sie spielt. Kam die Verbindung vor dieser Erweiterung zustande,
fehlt sie dem Token: einmal **Mit Spotify verbinden** in der Host-Ansicht, dann ist sie da.

Hinweise zum aktuellen Development Mode von Spotify (Stand 2026):

- Der App-Inhaber braucht **Spotify Premium**, sonst funktioniert die Web API gar nicht.
- Nur das eigene Konto (plus max. 4 weitere in der Allowlist) darf sich bei Spotify anmelden. Für die Partybüchse reicht das: **nur der Host verbindet Spotify**, Gäste sprechen nie mit Spotify.
- Suchergebnisse sind auf 10 pro Anfrage begrenzt; die App cached Suchen für zwei Minuten.

## 2. Konfiguration (`.env`)

Im Repository liegt als Env-Vorlage nur `.env.dist` – mit Platzhaltern, ohne Zugangsdaten. Die eigene Konfiguration ist eine Kopie davon und bleibt lokal, denn `.env` und `.env.local` sind von Git ignoriert:

```bash
cp .env.dist .env
```

Mindestens diese Werte gehören dort hinein:

```dotenv
APP_SECRET=ein-langer-zufaelliger-string

# Host-Login (Login-Maske unter /login)
HOST_USERNAME=achim
HOST_PASSWORD=bitte-aendern
# oder statt HOST_PASSWORD ein Hash (in einfache Anführungszeichen wegen der $-Zeichen):
# HOST_PASSWORD_HASH='$2y$13$…'      → erzeugen mit: php bin/console security:hash-password

# Spotify
SPOTIFY_CLIENT_ID=…
SPOTIFY_CLIENT_SECRET=…
SPOTIFY_REDIRECT_URI=http://127.0.0.1:8000/spotify/callback

# Adresse, die im QR-Code landet (leer = Host der aktuellen Anfrage)
PUBLIC_BASE_URL=
```

## 3. Lokal ohne Docker

```bash
composer install
composer setup            # legt var/data.db an und führt die Migration aus
symfony serve --port=8000 # oder: php -S 127.0.0.1:8000 -t public
```

<http://127.0.0.1:8000> → **Host-Login** → **Mit Spotify verbinden** → Party anlegen.

## 4. Docker

Zum Testen und für den gehosteten Server gibt es ein Image (Apache + PHP 8.3, SQLite in einem Volume). Compose liest `.env` und `.env.local` ein, es sind also dieselben Dateien wie ohne Docker.

```bash
docker compose up --build -d        # http://127.0.0.1:8000
docker compose logs -f app          # Entrypoint: Cache, Migration, Warnungen bei fehlender Konfiguration
docker compose down                 # Daten bleiben im Volume "db-data"
```

Entwicklungsbuild mit Profiler und ausführlichen Fehlern:

```bash
DOCKER_APP_ENV=dev DOCKER_APP_DEBUG=1 docker compose up --build
```

Nützliches:

```bash
docker compose exec app php bin/console app:party:sync --watch   # optionaler Worker
docker compose exec app php bin/console security:hash-password   # Passwort-Hash erzeugen
docker compose exec app php bin/phpunit                          # Tests im Dev-Build
```

### Auf dem Server (HTTPS)

Das Image spricht nur HTTP auf Port 80. Davor gehört ein Reverse Proxy mit TLS, z. B. Caddy:

```
partybuechse.example.de {
    reverse_proxy partybuechse:80
}
```

Dann in `.env` auf dem Server:

```dotenv
SPOTIFY_REDIRECT_URI=https://partybuechse.example.de/spotify/callback
PUBLIC_BASE_URL=https://partybuechse.example.de
TRUSTED_PROXIES=172.16.0.0/12      # Docker-Netz des Proxys, damit https/Host korrekt erkannt werden
```

Compose braucht Version 2.24 oder neuer (für `env_file` mit `required: false`).

## 5. Party-Betrieb

1. Spotify auf dem Gerät starten, das an den Boxen hängt (Laptop, Handy, Sonos, …), und irgendeine Playlist abspielen.
2. Den **Display-Link** (Host-Ansicht → „Display öffnen“) auf Beamer oder Tablet zeigen. Dort stehen QR-Code, Code, aktueller Titel und die Wunschliste. Der Link enthält einen Schlüssel und funktioniert ohne Login.
3. Gäste scannen, wünschen, stimmen ab.

Lokal im WLAN muss die App für die Handys erreichbar sein:

```bash
symfony serve --port=8000 --allow-all-ip      # oder php -S 0.0.0.0:8000 -t public
```

und `PUBLIC_BASE_URL=http://192.168.178.20:8000` (deine LAN-Adresse) setzen. Die Spotify-Verbindung läuft weiter über `http://127.0.0.1:8000`, also die Host-Ansicht auf dem Rechner öffnen, auf dem die App läuft. Auf dem gehosteten Server entfällt das alles.

### Als App installieren

Die Seite ist eine PWA: In Chrome erscheint in der Adressleiste ein **Installieren**-Knopf
(oder ⋮ → *Streamen, speichern und teilen* → *Seite als App installieren*), auf dem iPhone
geht es über *Teilen* → *Zum Home-Bildschirm*. Die App startet dann ohne Adressleiste in
einem eigenen Fenster, mit eigenem Icon im Dock bzw. auf dem Home-Bildschirm.

Die Icons liegen in `public/app-icons/` und **nicht** in `public/icons/`: Apache aliast
`/icons/` auf sein eigenes Verzeichnis mit den Autoindex-Symbolen, der Alias verdeckt ein
gleichnamiges Verzeichnis in der Dokumentwurzel vollständig (`/icons/compressed.gif`
antwortet auf diesem Server mit 200).

Dazu gehören `public/manifest.webmanifest`, die Icons in `public/app-icons/` und
`public/sw.js`. Der Service Worker speichert bewusst fast nichts zwischen – er arbeitet
"erst das Netz, dann der Zwischenspeicher" – und dient nur zwei Zwecken: Chrome bietet das
Installieren ohne ihn nicht an, und ohne Netz erscheint `public/offline.html` statt der
Fehlerseite des Browsers. Offline nutzbar ist die Partybüchse nicht, Wunschliste und
Spotify liegen auf dem Server.

Ändert sich eine der Dateien, die `sw.js` unter `SHELL` vorhält, gehört `VERSION` darin
hochgezählt. `tests/WebApp/InstallableAppTest.php` prüft Manifest, Icon-Größen und dass
jede vorgehaltene Datei existiert.

**Eine Party zur Zeit.** Ein Spotify-Konto hat genau einen Player, also steuert ihn genau eine Party: die zuletzt gestartete. Eine neue Party beendet deshalb die laufende, und eine alte lässt sich nicht wieder öffnen, solange eine andere läuft. Sollte doch eine zweite aktiv sein (Datenbestand von vor dieser Regel), geht sie auf `standby` und fasst Spotify nicht an.

**Partys löschen.** In der Host-Ansicht einer Party, unten bei den Aktionen. Weg sind dann
Wunschliste, Stimmen und Gäste.

**Der Hintergrunddienst gehört dazu.** Jede *sichtbare* offene Seite (Gast, Display, Host)
stößt den Abgleich mit Spotify an, im Hintergrund-Tab nur noch alle 15 Sekunden – und Browser
bremsen Zeitgeber dort zusätzlich. Die Büchse entscheidet den Wechsel aber in den letzten
Sekunden eines Titels; findet dort kein Durchgang statt, läuft der Wunsch an, der beim letzten
Start als Nächster mitgegeben wurde – also ohne die Stimmen der letzten Minuten. Deshalb im
Partybetrieb mitlaufen lassen:

```bash
php bin/console app:party:sync --watch
```

Wo kein Dauerprozess möglich ist (Plesk, Shared Hosting), tut es ein Cron-Eintrag jede Minute.
Die Laufzeit gehört dabei **länger** als eine Minute, damit sich zwei Läufe überlappen:

```bash
* * * * * cd /pfad/zur/app && php bin/console app:party:sync --watch --max-runtime=70
```

Ein kürzerer Wert (`--max-runtime=55`, wie hier früher stand) lässt jede Minute ein paar
Sekunden ohne jeden Durchgang. Mehrere Läufe gleichzeitig sind dagegen unschädlich:
`PlaybackSync` sperrt pro Party und lässt pro `MIN_INTERVAL_SECONDS` nur einen Durchgang zu,
ganz gleich, ob er aus dem Dienst oder aus einem Browser kommt – der zweite Prozess fragt in
der Überlappung nur die Datenbank.

## 6. Wie der Abgleich funktioniert

`App\Service\PlaybackSync` läuft höchstens alle 2 Sekunden pro Party (`MIN_INTERVAL_SECONDS`),
bei einem laufenden Titel seltener – der Abstand kommt aus dessen Restspielzeit:

1. Playback-Status vom Host-Konto lesen.
2. Abschließen: Läuft der Titel, den die Büchse gestartet hat, **zweimal hintereinander** nicht
   mehr → `played` (Stimmen werden frei). Läuft ein Wunsch, den die Büchse nicht selbst gestartet
   hat – der mitgegebene Nachfolger, oder einer, den der Host in Spotify selbst gestartet hat –,
   gilt er ab jetzt als der laufende (`playing`). Dann den Schnappschuss „Läuft gerade“ schreiben.
3. Starten: Ist der Player untätig, sind vom laufenden Titel **≤ 3 s** übrig (`TAKEOVER_MS`) oder
   hat Spotify nach unserem Titel selbst entschieden, schreibt die Büchse die Rangliste in ihre
   Playlist (`PRELOAD`, zusammen drei Titel) und startet diese mit `PUT /me/player/play` von
   vorn. Ohne die Berechtigung dafür gehen dieselben Titel einzeln hinaus (`uris`), und bei
   einem Player, der das verwirft, über die Warteschlange.
4. Keine Wünsche offen: Fallback-Playlist starten (falls konfiguriert) – wenn der Player untätig
   ist oder gerade der letzte Wunsch ausläuft. Ohne Playlist entscheidet dann Spotify (Autoplay),
   was weiterspielt.

Ein pausierter Player wird nicht angefasst, und solange nichts gewünscht ist, läuft die Musik
des Hosts unangetastet weiter.

### Was den Wechsel zusammenhält

Jeden Titel selbst zu starten genügt nicht: Wer ein Fenster von drei Sekunden treffen muss, muss
es auch treffen. Zwischen zwei Cron-Läufen, nach einer Drosselung, bei einer langsamen Antwort
traf die Büchse es nicht – und dann entschied Spotify. Drei Regeln halten den Wechsel jetzt
zusammen (alle drei in `PlaybackSyncTest`, der ganze Abend in `PartyNightTest`):

- **Aus einer eigenen Playlist starten.** Die Büchse hält eine private Playlist („Partybüchse")
  im Konto des Hosts, schreibt bei jedem Start die Rangliste hinein (ein `PUT`, der den Inhalt
  ganz ersetzt) und spielt sie von vorn (`context_uri` + `offset`). Das ist **nicht** Spotifys
  Warteschlange: Der Inhalt gehört der Büchse, sie ersetzt ihn vollständig, und es bleibt nichts
  darin liegen, was in der nächsten Party anläuft. Nötig wurde das, weil der Player des Hosts
  ein `play` mit einzelnen Titeln (`uris`) verwarf, solange er spielte – einen
  Playlist-Zusammenhang nahm derselbe Player an. Dafür braucht das Token
  `playlist-modify-private`; fehlt es (jedes Token von vor dieser Erweiterung), merkt sich der
  Host das und es bleibt beim alten Weg, bis er **Spotify neu verbindet**.
- **Nie allein starten.** Ein `play` nimmt immer den Top-Wunsch *und* die beiden nächsten der
  Liste mit (`PRELOAD`). Spotify spielt sie in dieser Reihenfolge, ohne Lücke. Jeder Titel über
  den ersten hinaus ist ein Wechsel, den die Büchse ganz verschlafen darf: Dann läuft kein
  Autoplay-Titel an, sondern der nächste Wunsch. Die ganze Liste mitzugeben wäre wieder die alte
  Warteschlange – je tiefer das Netz, desto länger entscheidet eine Rangliste von vorher,
  solange die Büchse nicht hinsieht.
- **Den Player zurückholen.** Lief nach unserem Titel doch etwas, das sich niemand gewünscht hat,
  wartet die Büchse das nicht ab (vorher: drei Minuten), sondern startet den Top-Wunsch sofort.
- **Erst beim zweiten Blick abhaken.** `GET /me/player` antwortet nicht immer aus derselben
  Quelle und meldet gern noch den vorherigen Titel. Ein einziger solcher Blick hakte den
  laufenden Wunsch ab und startete mitten im Lied den nächsten – und mit dem ging es genauso
  weiter.
- **Einen stehenden Player anstossen.** Manche Geräte machen aus einem `play` mit Titeln nur
  „Zusammenhang gesetzt“: Der Wunsch steht geladen und pausiert bei 0 Sekunden, zu hören ist
  nichts. Steht der Player so am Anfang des Titels, den die Büchse gestartet hat, schickt sie
  ein `play` **ohne** Titel – das heisst „weiterspielen“. Springt er dreimal nicht an, ist Ruhe
  (sonst wäre es wieder ein Aufruf alle zehn Sekunden). Mitten im Titel angehalten bleibt
  dagegen angehalten: Das ist die Sache des Hosts.
- **Einen Player, der sein „play“ verwirft, über die Warteschlange bedienen.** Auf dem Gerät des
  Hosts (15.11.2026) wurde jedes `PUT /me/player/play` mit `uris` mit 204 quittiert und
  verworfen, sobald der Player auf einem Zusammenhang aus einzelnen Titeln stand – statt zu
  wechseln begann er den letzten Titel wieder. Aus einer Playlist heraus wirkte dasselbe
  Kommando jedes Mal; neun von neun Fällen im Log passen auf diese Regel. Angekommen ist
  `POST /me/player/queue` (Daten in der Query, nicht im Körper) mit anschliessendem
  `/me/player/next`. Nach dem ersten verworfenen Start merkt sich die Party das
  (`party.queue_fallback`) und reiht von da an genau einen Titel ein und springt hinein – so
  bleibt die Büchse der DJ, und in der Warteschlange liegt nichts herum. Nicht geholfen haben:
  `device_id` weglassen, eine ausdrückliche Geräteübergabe, „Titel wiederholen“ (stand auf
  `off`) – und der Körper kommt bei Spotify an (`app:spotify:doctor --probe` antwortet
  `404 Device not found`). Einen Playlist-Zusammenhang (`context_uri`, also die
  Fallback-Playlist) nimmt derselbe Player dagegen an, auch während er spielt. Der saubere Weg
  wäre deshalb, Wünsche aus einer eigenen Partybüchse-Playlist zu starten – das braucht
  allerdings die Berechtigung `playlist-modify-private` und damit eine neue Spotify-Anmeldung.
- **Den Startbefehl nicht an ein Gerät adressieren.** `PUT /me/player/play` mit `device_id`
  behandelt Spotify wie eine Übergabe: Es quittiert mit 204 und spielt weiter, was auf dem Gerät
  lag, statt die mitgeschickten Titel zu starten – im Prod-Log vom 14.11.2026 viermal
  hintereinander, auf einem Gerät, das aktiv und steuerbar war. Ohne den Parameter gilt „das
  aktive Gerät“, und das ist dasselbe Gerät: Die Kennung käme aus `GET /me/player`. Kommt ein
  Start trotzdem nicht an, nimmt die Büchse das Gerät beim nächsten Versuch ausdrücklich an sich
  (`PUT /me/player`) und startet erst dann.

### Warum nichts mehr eingereiht wird

Bis 11/2026 legte die Büchse den Top-Wunsch in Spotifys Warteschlange. Das kann nicht
zuverlässig funktionieren:

- Die Warteschlange gehört dem **Spotify-Konto**, nicht der Party. Die Web-API kann nur
  hineinlegen – nie herausnehmen, nie umsortieren.
- Alles andere, was dort liegt, läuft dazwischen: vom Host selbst eingereihte Titel, Autoplay,
  Reste einer früheren Party. Die Büchse konnte das nur hinterher erkennen und überspringen.
- Wer „als Nächstes“ läuft, entschied sich schon beim Einreihen, also bis zu ein Lied früher.
  Stimmen, die danach kamen, zählten für diesen Wechsel nicht mehr.

Genau das waren die falschen Lieder – nicht Spotify, nicht die Verbindung, nicht die Datenbank.
Jetzt entscheidet die Rangliste im Moment des Wechsels, und es kann nichts mehr in der
Warteschlange liegenbleiben, das in der nächsten Party anläuft.

Der Preis sind die letzten rund drei Sekunden eines Titels: Die Büchse startet den nächsten
Wunsch kurz vor dem Ende, weil nur so die Rangliste im Moment des Wechsels entscheiden kann.
`TAKEOVER_MS` in `PlaybackSync` ist die Stellschraube.

### Warum SQLite reicht

Die Last einer Party sind ein paar Dutzend Zeilen und wenige Schreibvorgänge pro Sekunde – dafür
braucht es keinen Datenbankserver. Was fehlte, waren zwei Einstellungen: `journal_mode = WAL`
(Lesen und Schreiben behindern sich nicht mehr) und `busy_timeout = 5000` (ein zweiter Schreiber
wartet, statt mit „database is locked“ abzubrechen, womöglich mitten im Abgleich). Beides setzt
`App\Doctrine\SqlitePragmasMiddleware` bei jeder Verbindung.

## 7. Sicherheit

- `/host/*` und `/spotify/*` verlangen den Host-Login (Symfony Security, Formular-Login mit CSRF, Remember-me, max. 5 Fehlversuche pro 15 Minuten).
- Gäste werden über ein zufälliges Cookie pro Browser erkannt; JSON-Aufrufe verlangen den Header `X-Requested-With: fetch`.
- Das Display ist über einen zufälligen Schlüssel in der URL geschützt, damit es auf einem TV ohne Login laufen kann.
- Spotify-Tokens liegen nur in der SQLite-Datenbank des Hosts.

## 8. Tests

```bash
composer test     # = php bin/phpunit
```

Ohne lokales PHP geht es auch mit Docker, ganz ohne die Dev-Umgebung einzurichten:

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.3-cli sh -c 'php vendor/bin/phpunit'
```

(Beim ersten Mal davor einmal `composer install` im selben Container, siehe Abschnitt 4.)

Die Test-Umgebung braucht keine eigene Env-Datei: Kernel-Klasse, Test-Datenbank und Dummy-Zugangsdaten stehen mit `force="true"` in `phpunit.dist.xml`, damit eine lokale `.env` keine echten Credentials in den Testlauf trägt.

`tests/Service/PlaybackSyncTest.php` deckt die einzelnen Sync-Entscheidungen mit einem
Fake-Spotify ab. `tests/Service/PartyNightTest.php` lässt einen ganzen Abend laufen, Sekunde für
Sekunde, gegen einen Player, der wirklich spielt (`tests/Support/SpotifyPlayerSimulator.php`):
mit Lücken im Hintergrunddienst und mit verspäteten Antworten von Spotify. Geprüft wird der
Mitschnitt – was war zu hören, in welcher Reihenfolge, wie lange. Dazu `VotingServiceTest.php`
die Stimmenregeln, `Controller/LoginTest.php` den Host-Login, `Controller/SmokeTest.php` die
Seiten.

## 9. Struktur

```
src/Controller      Home, Login, Spotify-Verbindung, Host, Gast, Display, QR, JSON-API
src/Entity          Host, Party, Guest, Suggestion (+Status), Vote
src/Security        HostUser, HostUserProvider, HostLoginAuthenticator, HostCredentials (aus Env)
src/Service         VotingService, PlaybackSync (der DJ), WishPlaylist (die Liste, aus der er spielt), TrackLookup, GuestResolver, …
src/Doctrine        SqlitePragmasMiddleware (WAL, busy_timeout)
src/Spotify         SpotifyClient (Web API), SpotifyAuthenticator (OAuth), HostTokenProvider, DTOs
templates/          Twig, Design angelehnt an achim-kraemer.com (Lexend, dunkel, Violett/Blau)
public/css, public/js  Plain CSS und Vanilla JS, kein Build
migrations/         Schema über die Doctrine Schema API (SQLite/MySQL/PostgreSQL)
docker/, Dockerfile, compose.yaml   Container für Test und Hosting
```

## 10. Bekannte Grenzen

- Spotify kann die Web API jederzeit weiter einschränken (zuletzt 11/2024, 05/2025, 02/2026). Der Development Mode ist für private Nutzung gedacht; für einen Dauerbetrieb in einer Bar wäre Extended Quota nötig, das Spotify nur Unternehmen mit 250.000 MAU gewährt.
- Der Wechsel zwischen zwei Titeln ist ein harter Schnitt: Die letzten rund drei Sekunden des laufenden Titels fallen weg. Wird das Fenster verpasst, läuft der mitgegebene Nachfolger lückenlos an – dann aber ohne die Stimmen der letzten Minuten. Sieht die Büchse länger nicht hin (Dienst aus, keine Seite offen), spielt der Player die zwei mitgegebenen Wünsche noch zu Ende und danach entscheidet Spotify.
- Hat der Host in Spotify selbst Titel eingereiht, laufen die vor dem mitgegebenen Nachfolger an: Die Warteschlange des Kontos hat Vorrang, und herausnehmen kann die Web-API sie nicht. Die Büchse holt den Player am nächsten Durchgang zurück.
- Läuft die Wunschliste leer und ist keine Fallback-Playlist eingetragen, spielt Spotify von sich aus weiter (Autoplay). Ein neuer Wunsch übernimmt am Ende des laufenden Titels.
- Einen Titel, den Spotify beim Start überspringt (im Land des Kontos nicht verfügbar), hakt die Büchse ab, statt ihn immer wieder oben auf die Liste zu legen.
- Auf einem Player, der sein „play“ verwirft (siehe oben), läuft der **letzte** Wunsch der Liste immer wieder von vorn, sobald nichts mehr offen ist – es sei denn, eine **Fallback-Playlist** ist eingetragen: Einen Playlist-Zusammenhang (`context_uri`) nimmt dieser Player an, nur einen aus einzelnen Titeln (`uris`) nicht. Ein Grund mehr für den Eintrag.
- Episoden/Podcasts werden angezeigt, aber nicht als Wunsch angeboten.
- Es gibt genau ein Host-Konto (aus der Umgebung). Mehrere Hosts bräuchten eine Benutzertabelle.

## 11. Deployment

Zwei Remotes, wie bei den Schwesterprojekten:

| Remote   | Zweck |
|----------|-------|
| `origin` | GitHub – Versionsstand, deployt nichts |
| `main`   | Server – ein Push löst die Auslieferung aus |

```bash
git push origin main    # nur versionieren
git push main main      # ausliefern
```

Das Server-Remote ist
`ssh://achim-kraemer.com@achim-kraemer.com:/var/www/vhosts/achim-kraemer.com/partybuechse.achim-kraemer.com.git`.
Dessen `post-receive`-Hook checkt `main` nach
`/var/www/vhosts/achim-kraemer.com/partybuechse.achim-kraemer.com` aus und ruft
danach `deploy.sh` auf: Abhängigkeiten installieren, Datenbank anlegen und
migrieren, Cache aufbauen. Der Hook liegt auf dem Server und ist **nicht
versioniert**; Änderungen daran müssen dort direkt gemacht werden.

`deploy.sh` legt die PHP-Version ausdrücklich auf `/opt/plesk/php/8.5/bin/php`
fest. Ein Git-Hook läuft in einer nicht-interaktiven Shell, in der `php` die
Systemversion 8.3 ist – das Web der Subdomain läuft aber unter 8.5. Liefen
beide auseinander, baute 8.3 den Container nach `var/cache/prod` und 8.5 läse
ihn wieder aus. Aus demselben Grund wird `composer` über die
Plesk-`composer.phar` aufgerufen.

`composer.lock` und `symfony.lock` sind versioniert, und das ist nicht nur
Hygiene: ohne sie löst `composer install` auf dem Server eine vollständige
Auflösung aus, und Symfony Flex rollt dabei **alle Rezepte neu aus**. Beim
ersten Deploy hat das eine `.env` mit `DATABASE_URL="postgresql://…"` angelegt,
die `.env.dist` verdeckt hat – die Anwendung lief danach gegen einen
PostgreSQL-Server, den es hier nicht gibt. Mit den beiden Lock-Dateien
installiert der Deploy feste Fassungen und rührt keine Rezepte an.

`config.platform.php` in `composer.json` steht auf `8.2.0`, also auf dem
Mindestwert, den das Projekt selbst verlangt. Ohne diese Angabe löst composer
gegen die PHP-Fassung der Maschine auf, auf der es läuft – auf dem Server ist
das 8.5, und dabei entsteht ein Lock, der sich im Docker-Image (8.3) nicht
installieren lässt. Mit der Angabe passt derselbe Lock auf 8.2 bis 8.5.

Die Datenbank ist eine SQLite-Datei in `var/` und liegt damit außerhalb der
Dokumentwurzel. Sie überlebt den Deploy, weil der Hook kein `git clean` läuft –
`.env.local`, `var/` und `vendor/` sind nicht getrackt.

### Einmalige Einrichtung auf dem Server

1. **Document-Root in Plesk** auf `partybuechse.achim-kraemer.com/public`
   setzen. Zeigt sie auf den Projektordner, ist der ganze Quellbaum samt
   `.env.local` und der SQLite-Datenbank abrufbar: unter nginx/Plesk wird
   `.htaccess` **vollständig ignoriert**, es gibt dort also keinen zweiten
   Schutz. **Danach nachmessen, nicht annehmen** – eine Markierungsdatei in
   den Projektordner legen und prüfen, dass sie von außen nicht kommt:

   ```bash
   curl -sS -o /dev/null -w '%{http_code}\n' https://partybuechse.achim-kraemer.com/.env.dist
   # 404 ist richtig. 200 bedeutet: Dokumentwurzel falsch, nicht deployen.
   ```

2. **Umgebung** einrichten. Die Grundwerte stehen in der versionierten
   `.env.dist`; eigene Werte gehören in eine ungetrackte `.env.local`, die
   jene überschreibt. Ein `cp` ist nicht nötig – Symfony lädt `.env.dist`
   automatisch, wenn keine `.env` existiert.

   ```bash
   cd /var/www/vhosts/achim-kraemer.com/partybuechse.achim-kraemer.com

   # APP_SECRET erzeugen
   /opt/plesk/php/8.5/bin/php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'

   # Host-Passwort hashen – fragt das Passwort verdeckt ab, es landet weder in
   # der Shell-History noch in der Prozessliste
   /opt/plesk/php/8.5/bin/php bin/console security:hash-password

   cat > .env.local <<'ENV'
   APP_ENV=prod
   APP_SECRET=<Ausgabe von oben>
   HOST_USERNAME=achim
   HOST_PASSWORD_HASH='<Hash von oben, einfache Anführungszeichen wegen der $-Zeichen>'
   SPOTIFY_CLIENT_ID=<Spotify Developer Dashboard>
   SPOTIFY_CLIENT_SECRET=<Spotify Developer Dashboard>
   SPOTIFY_REDIRECT_URI=https://partybuechse.achim-kraemer.com/spotify/callback
   PUBLIC_BASE_URL=https://partybuechse.achim-kraemer.com
   ENV
   chmod 600 .env.local
   ```

   Statt `HOST_PASSWORD_HASH` tut es auch `HOST_PASSWORD` im Klartext; steht
   beides, gewinnt der Hash. Beide Werte liest Symfony bei jedem Request neu –
   ein erneutes Deployment ist nach einer Änderung an `.env.local` nicht nötig,
   solange keine `.env.local.php` existiert.

   `deploy.sh` bricht ab, solange `.env.local` fehlt oder darin noch der
   `APP_SECRET`-Platzhalter aus `.env.dist` steht – der Wert ist über das
   öffentliche Repository bekannt und signiert CSRF-Token und das
   Remember-Me-Cookie des Host-Logins.

3. **Redirect-URI bei Spotify eintragen.** Im Developer Dashboard muss
   `https://partybuechse.achim-kraemer.com/spotify/callback` als Redirect URI
   stehen, zusätzlich zur lokalen. Fehlt sie, bricht die Anmeldung mit
   `INVALID_CLIENT: Invalid redirect URI` ab.

4. `git push main main` – jetzt läuft das Deployment durch.

5. **Hintergrunddienst einrichten.** In Plesk unter **Websites & Domains →
   Geplante Aufgaben** einen Eintrag „jede Minute“ anlegen:

   ```bash
   cd /var/www/vhosts/achim-kraemer.com/partybuechse.achim-kraemer.com && /opt/plesk/php/8.5/bin/php bin/console app:party:sync --watch --max-runtime=70
   ```

   **70, nicht 55:** Bei 55 Sekunden Laufzeit und einem Start pro Minute liegen
   jede Minute rund fünf Sekunden ohne jeden Durchgang. Trifft so eine Lücke das
   Ende eines Titels, entscheidet dort Spotify. Mit 70 überlappen sich zwei
   Läufe, und das kostet nichts: `PlaybackSync` sperrt pro Party und lässt pro
   `MIN_INTERVAL_SECONDS` nur einen Durchgang zu. Läuft keine Party, kostet der
   Dienst nichts weiter als eine Abfrage der Datenbank pro Durchgang (keine
   Spotify-Aufrufe). Ohne den Eintrag hängt der Abgleich an sichtbaren
   Browser-Tabs.

### Was tun, wenn im Betrieb etwas schiefgeht

Die Anwendung schreibt im Prod-Betrieb zwei Dateien nach `var/log/` – ausserhalb
der Dokumentwurzel, also nicht über das Web erreichbar:

```bash
ssh <host> 'cd <projekt> && tail -n 40 var/log/prod.error-*.log'   # jeder 500er, mit Stacktrace
ssh <host> 'cd <projekt> && tail -f  var/log/prod-*.log'           # Mitschnitt: Anmeldungen, Spotify-Übergaben, Sync
```

Die beiden Dateien sind getrennt, weil der Mitschnitt im Partybetrieb schnell
auf tausende Zeilen wächst und ein einzelner Fehler darin untergeht. Symfony
protokolliert nicht abgefangene Ausnahmen im Kanal `request`; der ist aus dem
Mitschnitt ausgeschlossen, landet aber vollständig in der Fehlerdatei.

Unter Plesk hilft `php://stderr` nicht weiter: das führt in ein PHP-FPM-Log
unter `/var/www/vhosts/system/<domain>/logs/`, das nur root lesen kann. Im
Plesk-Panel ist es über **Websites & Domains → Protokolle** einsehbar.
