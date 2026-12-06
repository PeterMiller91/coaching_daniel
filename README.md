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
4. Der Ordner `data/` muss für PHP beschreibbar sein (`chmod 775 data`). Dort liegt die SQLite-Datenbank.
5. SSL für die Subdomain aktivieren und die Seite öffnen. Beim ersten Besuch legst du dein Passwort fest.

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
