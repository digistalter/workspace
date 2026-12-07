# Workspace installieren und betreiben

## Voraussetzungen

- PHP 8.4 oder neuer mit den Erweiterungen sodium, intl, mbstring, pdo_mysql, openssl, ctype und iconv
- MariaDB 10.11 oder neuer, alternativ MySQL 8
- Eine eigene Domain oder Subdomain mit Zertifikat (HTTPS)
- Der Webserver darf ausgehende Verbindungen zu fremden Mailservern aufbauen (IMAP 993, SMTP 465 und 587).
- Ein Cronjob, der jede Minute eine Adresse aufruft. Wenn der Anbieter das nicht anbietet, geht auch ein externer Cron-Dienst.

## Paket bauen

Auf dem eigenen Rechner im Projektordner:

```bash
bin/build-release.sh
```

Das Skript legt zwei Pakete aus demselben Stand unter `var/release/` ab:

| Paket | Wofür |
|---|---|
| `workspace-<Version>-neuinstallation.zip` | Neuer Server. Enthält alles, auch den leeren Ordner `var/`. |
| `workspace-<Version>-update.zip` | Bestehender Workspace. Ohne `var/`, damit Schlüssel, Sicherungen und Bilder unberührt bleiben. |

Beide enthalten die gebaute Oberfläche und die PHP-Pakete, aber keine Tests und Entwicklungswerkzeuge. Gebaut wird nur ein sauberer, committeter Stand.

## Webspace (Apache)

1. Das Paket `…-neuinstallation.zip` entpacken und den Ordner `workspace` hochladen, zum Beispiel nach `/workspace`.
2. Im Kundenmenü bei der Domain als Zielordner `workspace/public` eintragen. Alles außerhalb von `public` ist dann aus dem Netz nicht erreichbar.
3. Ein Zertifikat für die Domain aktivieren (zum Beispiel Let’s Encrypt) und PHP 8.4 einstellen.
4. Eine leere Datenbank anlegen.
5. `https://deine-domain/install.php` aufrufen. Den Code für Schritt 1 findest du in der Datei `installationscode.txt` im Ordner `workspace`. Der Assistent prüft die Voraussetzungen, schreibt die Konfiguration und legt das Administratorkonto an.
6. Die Cron-Adresse aus dem letzten Schritt beim Anbieter als Cronjob eintragen: jede Minute.
7. `installationscode.txt` löschen.

Die Regeln in `public/.htaccess` leiten auf HTTPS um, sperren versteckte Dateien und reichen alle Seiten an den Workspace weiter. `mod_rewrite` muss aktiv sein. Bei fast allen Anbietern ist es das schon.

## vServer (nginx)

1. Das Paket `…-neuinstallation.zip` nach `/var/www/workspace` entpacken. Die Dateien gehören dem PHP-Benutzer, zum Beispiel `www-data`:
   ```bash
   chown -R www-data:www-data /var/www/workspace
   ```
2. `deploy/nginx.conf.beispiel` nach `/etc/nginx/sites-available/workspace` kopieren und dort Domain, Pfad und PHP-Socket anpassen. Dann die Seite aktivieren und das Zertifikat holen, zum Beispiel mit certbot.
3. Weiter wie beim Webspace ab Schritt 4. Den Cronjob trägst du in die crontab von `www-data` ein:
   ```
   * * * * * curl -fsS https://deine-domain/cron/<Geheimnis> > /dev/null
   ```

## Einstellungen in `.env.local`

Die Installation schreibt `.env.local` mit Datenbankzugang und Schlüssel. Nur in besonderen Fällen ergänzen:

| Eintrag | Wofür |
|---|---|
| `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` | Der Workspace läuft hinter einem Proxy oder Load-Balancer des Anbieters. Ohne diesen Eintrag erkennt er HTTPS und die Adressen der Nutzer nicht richtig. |
| `WORKSPACE_ALLOW_INTERNAL_MAIL=1` | Der Mailserver läuft auf demselben Server oder im selben internen Netz. Sonst lehnt der Workspace interne Adressen für IMAP und SMTP ab. |
| `WORKSPACE_FORCE_HTTPS=0` | Schaltet die Umleitung auf HTTPS ab. Nur sinnvoll, wenn ein vorgeschalteter Server sie schon übernimmt und der Workspace das nicht erkennt. |

## Als App

Jede Person kann den Workspace unter Einstellungen → App installieren: in Chrome und Edge (Windows, macOS, Linux, Android) per Knopf, in Safari auf iPhone, iPad und Mac über das Teilen- bzw. Ablage-Menü. Dafür braucht es HTTPS. Die App speichert keine Daten auf dem Gerät; ohne Netz zeigt sie nur einen Hinweis.

## Sicherheit im Betrieb

- Das Schlüsselverzeichnis `var/keys` ist das Wichtigste auf dem Server. Ohne `app.key` lassen sich gespeicherte Mail-Passwörter, Zwei-Faktor-Geheimnisse und Sicherungen nicht entschlüsseln. Bewahre eine Kopie getrennt vom Server auf.
- Der Workspace sichert die Datenbank jede Nacht verschlüsselt nach `var/backups`. Kopiere die Sicherungen regelmäßig per FTP oder SFTP auf einen anderen Rechner, zusammen mit `var/keys`. Die Bilder der Personen liegen in `var/avatars`, Bilder aus Notizen in `var/note-images`.
- Nach fünf falschen Passwörtern oder Zwei-Faktor-Codes ist die Anmeldung 15 Minuten gesperrt.

## Aktualisieren

1. Neue Pakete bauen.
2. Auf dem Server alles außer `.env.local` und `var/` löschen.
3. Den Inhalt des Ordners `workspace` aus `…-update.zip` hochladen.

Mehr ist nicht nötig. Jede Version legt ihren eigenen Zwischenspeicher an, alte räumt der Cronjob nach einem Tag weg. Neue Datenbankänderungen spielt der erste Aufruf nach dem Update selbst ein, noch bevor jemand die Seite sieht.

Bleibt trotzdem ein Fehler, steht der Grund in `var/log/prod.log`.

## Was der Workspace selbst schützt

- Kein Suchmaschinen-Index: `noindex` in jeder Antwort und `robots.txt`
- Strenge Content-Security-Policy, kein Einbetten in fremde Seiten, HSTS
- Passwörter mit sicherem Hash (bcrypt oder Argon2), Zwei-Faktor für alle (App, Passkey oder Sicherungscode)
- Sperre nach zu vielen falschen Passwörtern oder Codes
- Sitzungscookies nur über HTTPS, `SameSite=Strict`, Abmeldung nach 8 Stunden ohne Aktivität
- E-Mails werden in einem abgeschotteten Rahmen ohne Skripte angezeigt, externe Bilder erst nach Freigabe
- Mail-Server und abonnierte Kalender dürfen nicht ins interne Netz zeigen
- Mail-Passwörter, Zwei-Faktor-Geheimnisse und Sicherungen sind verschlüsselt gespeichert
