# Workspace

**E-Mail, Kalender, Kontakte und Notizen für dich allein oder für kleine Teams. Auf deinem eigenen Webspace, ohne fremde Cloud.**

Workspace gibt es in zwei Varianten: **Single** für eine Person, etwa Selbstständige, und **Team** für bis zu 10 Personen: kleine Firmen, Büros, Praxen, Vereine. Der Workspace richtet sich danach, wie viele ihr seid: Allein läuft er als Single, sobald du jemanden einlädst, als Team. Alles läuft auf einem ganz normalen Webspace, wie ihn fast jeder Anbieter für ein paar Euro im Monat anbietet. Deine Daten bleiben bei dir.

Du nutzt den Workspace im Browser oder installierst ihn als App auf Handy, Tablet und Computer.

![Der Kalender des Workspace in der Wochenansicht](docs/screenshots/kalender.png)

## So sieht es aus

### E-Mail
Unterhaltungen, eigene Ordner, Regeln zum Einsortieren

![E-Mail mit geöffneter Unterhaltung](docs/screenshots/mail.png)

### Gemeinsame Postfächer
Alle sehen, was offen ist, wer gerade dran ist und was schon beantwortet wurde

![Gemeinsames Postfach mit Status je Unterhaltung](docs/screenshots/postfach.png)

### Kontakte
Mit den letzten Mails auf einen Blick

![Kontakt mit den letzten Mails](docs/screenshots/kontakte.png)

### Notizen
Geteilt oder privat, mit Bildern und Tabellen

![Geöffnete Notiz](docs/screenshots/notizen.png)

### Am Handy
Als App installiert, mit Leiste unten

![Kalender, E-Mail und Notizen am Handy](docs/screenshots/handy.png)

### Dunkler Modus
Folgt der Einstellung des Geräts

![E-Mail im dunklen Modus](docs/screenshots/dunkel.png)

### Einstellungen
Team einladen, Farbe wählen, Postfächer einrichten

![Einstellungen mit Team und Farbe](docs/screenshots/einstellungen.png)

<sub>Alle Namen und Inhalte in den Bildern sind erfunden.</sub>

## Was drin ist

**E-Mail**
- Eigene Postfächer und gemeinsame Postfächer (zum Beispiel info@) für das ganze Team
- Unterhaltungen statt einzelner Mails, früherer Verlauf übersichtlich eingeklappt
- Regeln, die neue Mails automatisch in Ordner einsortieren
- Entwürfe, Anhänge, Signaturen, Rückgängig beim Verschieben

**Kalender**
- Woche, Monat und am Handy eine fortlaufende Tagesliste
- Gemeinsame Termine, Serien, Reisezeit, Erinnerungen
- Gäste per E-Mail einladen, mit Antwort-Links und Kalenderdatei für Outlook, Gmail und Apple
- **Terminlinks:** Kundinnen und Kunden buchen sich selbst einen freien Termin, per Video, Rückruf oder vor Ort – du wählst, was angeboten wird, und wie viele Termine es höchstens am Tag gibt
- Urlaub und Homeoffice-Tage mit Überblick über dieses und das vorige Jahr (Homeoffice auch nachträglich), Feiertage je Bundesland, Geburtstage
- Arbeitsblöcke, einmalig oder regelmäßig, mit Aufgaben und einzelnen Schritten aus deinem Backlog
- Fremde Kalender abonnieren (iCalendar-Links)

**Aufgaben**
- Eigener Bereich: Meine, Vergeben, Vorlagen, Erledigt und ein Blick aufs Team (bei Single: Offen, Vorlagen, Erledigt)
- Aufgaben und einzelne Schritte an andere vergeben; sie werden angenommen oder mit Begründung abgelehnt
- Schritte, Beschreibung, angehängte Notizen, Aufwand und Verlauf je Aufgabe
- Vorlagen für Abläufe, die immer wieder gleich sind

**Kontakte und Notizen**
- Private und gemeinsame Kontakte, automatisch aus Mails gesammelt
- Notizen mit Formatierung, Bildern und Tabellen, privat oder geteilt

**Sicherheit**
- Anmeldung immer mit zweitem Faktor: App auf dem Handy oder Passkey
- Gespeicherte Passwörter und Sicherungen sind verschlüsselt
- Jede Nacht eine automatische Sicherung der Datenbank
- Keine Verbindungen zu fremden Diensten, keine Werbung, kein Tracking

---

## Installation auf deinem Webspace

Die Installation dauert etwa 30 Minuten. Du brauchst dafür keine Programmierkenntnisse. Du klickst dich durch das Kundenmenü deines Anbieters und einen Einrichtungsassistenten.

### Das brauchst du

| | |
|---|---|
| **Webspace** mit **PHP 8.4** | Bei den meisten Anbietern im Kundenmenü einstellbar, zum Beispiel bei IONOS, Strato, all-inkl, netcup, Hetzner, Hostinger. |
| **Eine Datenbank** (MariaDB oder MySQL) | Ist bei fast jedem Webspace dabei. |
| **Eine Domain oder Subdomain** | Zum Beispiel `workspace.deine-firma.de`. |
| **HTTPS-Zertifikat** | Meist kostenlos über Let’s Encrypt, im Kundenmenü mit einem Klick. |
| **Cronjobs** | Damit Mails abgerufen und Sicherungen erstellt werden. Bei den meisten Tarifen enthalten. |
| **Ein Programm zum Hochladen** | Zum Beispiel [FileZilla](https://filezilla-project.org) (kostenlos) oder der Dateimanager im Kundenmenü. |
| **Eine Authenticator-App** auf dem Handy | Zum Beispiel Google Authenticator, Microsoft Authenticator oder 2FAS. |

> **Tipp:** Wenn du unsicher bist, ob dein Tarif passt, frag beim Support deines Anbieters: „Unterstützt mein Tarif PHP 8.4, eine MySQL-Datenbank, Cronjobs und ausgehende Verbindungen zu Mailservern (Ports 993 und 465)?“

### Schritt 1: Paket herunterladen

Öffne rechts auf dieser Seite **Releases** und lade bei der neuesten Version die Datei
**`workspace-1.1.0-neuinstallation.zip`** herunter.

> ⚠️ Nimm **nicht** den grünen Knopf „Code → Download ZIP“. Darin fehlen wichtige Teile, und die Installation funktioniert damit nicht.

Entpacke die Datei auf deinem Computer. Du bekommst einen Ordner namens `workspace`.

### Schritt 2: Hochladen

Verbinde dich per FTP oder SFTP mit deinem Webspace. Die Zugangsdaten stehen im Kundenmenü deines Anbieters. Lade den **ganzen Ordner `workspace`** hoch, zum Beispiel direkt in das Hauptverzeichnis.

Das kann einige Minuten dauern, weil es viele kleine Dateien sind.

### Schritt 3: Domain einrichten

Im Kundenmenü deines Anbieters:

1. **Lege eine Subdomain an**, zum Beispiel `workspace.deine-firma.de`, oder nimm eine freie Domain.
2. **Stelle als Zielordner** (auch „Verzeichnis“ oder „Document Root“ genannt) **`workspace/public`** ein.
   Wichtig ist das `/public` am Ende. So ist von außen nur das erreichbar, was erreichbar sein soll.
3. **Aktiviere HTTPS** (SSL-Zertifikat, meist „Let’s Encrypt“).
4. **Stelle PHP 8.4** für diese Domain ein.

Es kann ein paar Minuten dauern, bis die Domain und das Zertifikat aktiv sind.

### Schritt 4: Datenbank anlegen

Lege im Kundenmenü eine neue, leere Datenbank an. Notiere dir:

- Server (oft `localhost`)
- Name der Datenbank
- Benutzername
- Passwort

### Schritt 5: Einrichtungsassistent starten

Öffne im Browser:

```
https://workspace.deine-firma.de/install.php
```

(statt `workspace.deine-firma.de` natürlich deine Adresse)

Der Assistent fragt zuerst nach einem **Installationscode**. Damit ist sicher, dass nur du den Workspace einrichten kannst. Der Code steht in der Datei **`installationscode.txt`**, die gerade auf deinem Webspace im Ordner `workspace` entstanden ist. Lade sie per FTP herunter, öffne sie und gib den Code ein.

Danach führt dich der Assistent durch alles Weitere:

1. **Webspace prüfen:** Der Workspace schaut, ob alles passt. Wenn etwas fehlt, steht dort, was du im Kundenmenü ändern musst.
2. **Datenbank:** Hier trägst du die Daten aus Schritt 4 ein.
3. **Feiertage:** dein Bundesland, damit die richtigen Feiertage im Kalender stehen
4. **Dein Zugang:** Name, Benutzername und Passwort (mindestens 12 Zeichen). Du bist danach Admin.
5. **Zweiter Faktor:** Scanne den QR-Code mit deiner Authenticator-App und gib den Code ein.
6. **Notfallcodes:** Drucke sie aus oder lade sie herunter und bewahre sie sicher auf. Damit kommst du rein, falls dein Handy weg ist.
7. **Automatische Aufgaben:** siehe nächster Schritt

### Schritt 6: Cronjob einrichten

Der Assistent zeigt dir zum Schluss eine Adresse, die so ähnlich aussieht:

```
https://workspace.deine-firma.de/cron/a1b2c3…
```

Lege im Kundenmenü deines Anbieters einen **Cronjob** an, der diese Adresse **jede Minute** aufruft. Bei manchen Anbietern heißt das „Zeitgesteuerte Aufgaben“ oder „Cron“; wähle dort „URL aufrufen“.

Sobald der erste Aufruf ankommt, zeigt der Assistent „Der Cronjob läuft“. Klicke auf **Fertig**.

> Bietet dein Tarif keine Cronjobs an, kannst du einen kostenlosen externen Dienst wie cron-job.org nutzen.

### Schritt 7: Aufräumen

Lösche per FTP die Datei **`installationscode.txt`** im Ordner `workspace`.

**Geschafft!** 🎉

---

## Die ersten Schritte im Workspace

- **Team einladen:** Einstellungen › Workspace › Nutzer einladen. Du bekommst einen Einladungslink, den du per Mail oder Messenger weitergibst. Mit der ersten Einladung wird aus Single ein Team; offene Einladungen zählen schon mit, damit du Postfächer vorher einrichten kannst.
- **E-Mail verbinden:** bei Single unter Einstellungen › E-Mail-Konten, im Team unter Einstellungen › Postfächer (auch gemeinsame wie info@). Bekannte Anbieter erkennt der Workspace an der Adresse, du brauchst meist nur das Passwort.
- **Als App installieren:** Einstellungen › App. Auf dem iPhone über „Teilen › Zum Home-Bildschirm“.
- **Status prüfen:** Einstellungen › Status & Sicherung zeigt, ob Cronjob und Sicherung laufen.

## Sicherungen

Der Workspace sichert die Datenbank jede Nacht verschlüsselt in den Ordner `workspace/var/backups`.

**Wichtig:** Kopiere ab und zu den ganzen Ordner **`workspace/var`** per FTP auf deinen Computer oder eine externe Festplatte. Darin liegen:

- `var/keys`: der Schlüssel. **Ohne ihn lassen sich die Sicherungen nicht öffnen.**
- `var/backups`: die Sicherungen
- `var/avatars` und `var/note-images`: Profilbilder und Bilder aus Notizen

## Auf eine neue Version aktualisieren

1. Lade unter **Releases** die Datei **`workspace-X.Y.Z-update.zip`** herunter und entpacke sie.
2. Lösche auf dem Webspace im Ordner `workspace` **alles außer** der Datei **`.env.local`** und dem Ordner **`var`**.
   (Die Datei `.env.local` ist versteckt. Schalte in FileZilla „Server › Anzeige versteckter Dateien erzwingen“ ein.)
3. Lade den Inhalt des neuen Ordners `workspace` hoch.

Das war’s. Den Rest erledigt der Workspace beim nächsten Aufruf selbst.

## Wenn etwas nicht klappt

| Problem | Lösung |
|---|---|
| Beim Aufruf erscheint „Forbidden“, „404“ oder eine Ordnerliste | Der Zielordner der Domain zeigt nicht auf `workspace/public`. Siehe Schritt 3. |
| „PHP 8.4 oder eine nötige Erweiterung fehlt“ | Im Kundenmenü PHP 8.4 für die Domain einstellen. Fehlt danach noch etwas, frag den Support nach den Erweiterungen `sodium`, `intl`, `mbstring` und `pdo_mysql`. |
| „Keine sichere Verbindung (HTTPS)“ | Zertifikat im Kundenmenü aktivieren und ein paar Minuten warten. |
| „Der Workspace kann seine Daten nicht speichern“ | Dem Ordner `workspace/var` per FTP Schreibrechte geben (Rechtsklick › Dateiberechtigungen › 775). |
| „Keine Verbindung zu fremden Mailservern“ | Dein Tarif blockiert Mailverbindungen. Frag den Support, ob sich das freischalten lässt, oder wähle einen anderen Tarif. |
| Der Cronjob läuft nicht | Prüfen, ob die Adresse vollständig kopiert ist und der Cronjob jede Minute läuft. |
| Weiße Seite oder „Fehler“ | Der genaue Grund steht in `workspace/var/log/prod.log`. |

Mehr für Fortgeschrittene (vServer mit nginx, Proxy, eigener Mailserver): [BETRIEB.md](BETRIEB.md)

---

## Für Entwicklerinnen und Entwickler

Workspace ist gebaut mit PHP 8.4, Symfony 7.4, Doctrine, Vue 3, TypeScript und Vite.

```bash
composer install
npm ci
npm run build
php bin/console doctrine:migrations:migrate
```

Tests und Prüfungen:

```bash
php bin/phpunit
vendor/bin/phpstan analyse
npx vue-tsc --noEmit
```

Die Pakete für Neuinstallation und Update baut `bin/build-release.sh` aus einem committeten Stand. Die Version kommt aus dem Git-Tag (`v1.0.0` → `1.0.0`).

## Sicherheitslücke gefunden?

Bitte nicht öffentlich als Issue melden, sondern über **Security › Report a vulnerability** hier auf GitHub.

## Lizenz

Workspace ist freie Software unter der [GNU Affero General Public License v3.0](LICENSE) (AGPL-3.0-or-later).

Du darfst den Workspace kostenlos nutzen, verändern und weitergeben. Wenn du eine veränderte Fassung anderen über das Netz zur Verfügung stellst, musst du deren Quellcode ebenfalls unter dieser Lizenz offenlegen.

© 2026 DIGISTALTER GmbH
