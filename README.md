# Kompass – persönliche Coaching-App

Tages-Check-in, vier Lebensbereiche, RPM-Ziele, Fokus-Timer und ein KI-Coach (Claude). Gebaut für den Alltag mit ADHS.

## Voraussetzungen
- PHP 8.1 oder neuer mit PDO (SQLite oder MySQL) und mbstring
- Composer (auf dem Server oder lokal)
- Für den Coach: ein API-Schlüssel aus der Claude Console

## Installation auf coaching.danielschultes.com
1. Per SSH auf den Server und das Repository klonen:
   ```bash
   git clone https://github.com/PeterMiller91/coaching_daniel.git
   cd coaching_daniel
   composer install --no-dev
   cp config.example.php config.php
   ```
2. `config.php` öffnen und `anthropic_api_key` eintragen.
3. Im Hosting-Panel die Subdomain auf den Ordner **`coaching_daniel/public`** zeigen lassen.
   Geht das nicht, auf `coaching_daniel` – die `.htaccess` im Hauptordner leitet dann nach `public/` weiter und sperrt alles andere.
4. Der Ordner `data/` muss für PHP beschreibbar sein (`chmod 775 data`). Dort liegen die SQLite-Datenbank und die Anmelde-Sitzungen.
5. SSL für die Subdomain aktivieren und die Seite öffnen. Beim ersten Besuch legst du dein Passwort fest.

## Coach einrichten
1. API-Schlüssel in `config.php` bei `anthropic_api_key` eintragen.
2. Einmal `composer install --no-dev` im App-Ordner ausführen (lädt das Claude-SDK nach `vendor/`).
3. In der App unter **Konto → Coach → Verbindung testen** prüfen. Die Meldung sagt genau, was noch fehlt.

## Personen
Wer das Konto als Erstes anlegt, ist Admin. Unter **Konto → Personen** lädst du weitere Personen ein
(per E-Mail oder du schickst den Link selbst). Jede Person hat eigene Ziele, Aufgaben und Check-ins.
Admins können Personen sperren, löschen und einen Link zum Zurücksetzen des Passworts erzeugen.
Anmelden geht mit Name oder E-Mail. „Passwort vergessen?“ schickt einen Link per E-Mail.

## Motivations-E-Mails
Morgens (Plan, Serie, Impuls), abends (Serie retten oder Rückblick) und sonntags (Wochenrückblick).
Jede Person stellt Uhrzeiten und Mails unter **Konto** ein.

1. In `config.php` ein Postfach eintragen (am zuverlässigsten per SMTP):
   ```php
   'mail_from' => 'kompass@danielschultes.com',
   'smtp_host' => 'mxeXXX.netcup.net',   // steht im Netcup-Kundenbereich beim Postfach
   'smtp_user' => 'kompass@danielschultes.com',
   'smtp_pass' => '…',
   'cron_key'  => 'eine-lange-zufaellige-zeichenkette',
   ```
2. Den Job alle 15 Minuten laufen lassen. In Plesk: **Geplante Aufgaben → Aufgabe hinzufügen → URL abrufen**:
   `https://coaching.danielschultes.com/cron.php?key=DEIN_CRON_KEY`, Zeitplan `*/15 * * * *`.
   (Alternativ als Befehl: `php /pfad/zu/coaching_daniel/app/cron.php`.)
3. Unter **Konto → Test senden** prüfen.

## Als App aufs Handy (PWA)
1. Seite im Handy-Browser öffnen und einmal anmelden.
2. Android/Chrome: Menü (⋮) → „App installieren“ (oder in Kompass unter Einstellungen → „Als App installieren“).
   iPhone/Safari: Teilen-Symbol → „Zum Home-Bildschirm“.
3. Du bleibst danach angemeldet (bis zu 400 Tage pro Gerät), bis du dich abmeldest.

Voraussetzung: Die Seite läuft über HTTPS.

## Update
```bash
cd coaching_daniel
git pull
composer install --no-dev
```
Die Datenbank wird beim ersten Aufruf automatisch angepasst.

## Ohne Composer auf dem Server
`composer install --no-dev` lokal ausführen und den Ordner `vendor/` per FTP hochladen. Ohne `vendor/` läuft die App auch – nur der Coach ist dann aus.

## Datensicherung
Die Datei `data/coaching.sqlite` regelmäßig herunterladen. Sie enthält alle Einträge.

## Hinweis
Die App ersetzt keine Diagnose und keine Therapie. Für eine ADHS-Abklärung ist eine Ärztin oder ein Arzt der richtige Weg.
