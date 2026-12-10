# HEROPRINT 2.0 – Installation und Abnahme

## Vorbedingungen
- Bestehendes 1.4-System mit Migration 001–007; PHP 8.4 und HTTPS.
- CI grün; zunächst geschützte Staging-Installation mit Kopie der Datenbank oder isolierten Testdaten.
- Backup der vollständigen Webroot, privaten Konfiguration und Datenbank, Wiederherstellung verifizieren.
- Keine produktiven Kundenmails aus Staging; Testempfänger und Portal-Testmodus verwenden.

## Installation
1. SQL 008 aus migrations/ importieren (wiederholbar); keine bestehenden Datensätze werden gelöscht.
2. webroot/ aus dem Bundle über vorhandene Dateien kopieren, inklusive versteckter .htaccess. Keine Tests, SQL-Dateien, privaten Konfigurationen oder Release-Dokumente im Webroot veröffentlichen. Bundle ist ein Update, kein vollständiger Ersatz der öffentlichen Website-Assets.
3. Im privaten Verzeichnis heroprint-private/push Composer ausführen: composer require 'minishlink/web-push:^9.0' guzzlehttp/guzzle. Falls kein SSH/Composer auf STRATO vorhanden: lokal mit passender PHP-Plattform installieren und das private Verzeichnis hochladen.
4. VAPID lokal erzeugen: php -r 'require "vendor/autoload.php"; print_r(\Minishlink\WebPush\VAPID::createVapidKeys());' Schlüssel ausschließlich in private contact-config.php eintragen (push_public_key, push_private_key).
5. CLI-Cronjob nach Möglichkeit minütlich auf lib/push_worker.php setzen. PHP CLI, ausgehendes HTTPS, curl, openssl und optional IMAP prüfen. Bei fehlendem IMAP push_poll_imap=false belassen; Nachrichten werden dann nur manuell importiert.
6. iPhone: dieselbe HTTPS-Origin wie im normalen Management verwenden, zum Home-Bildschirm hinzufügen, App öffnen, anmelden, Mehr > Push, registrieren und Test-Push auslösen.

## Abnahme
- Login/Logout und abgelaufene Sitzung mit Push-Deep-Link.
- Neue Anfrage, identische Wiederholung, abweichender Text/URL. Genau ein Datensatz und ein Ereignis für die Wiederholung.
- Angebot kalkulieren, PDF in der Anwendung und separat öffnen, Testversand, kontrollierte Annahme/Ablehnung.
- Auftrag, Zahlung/Rückzahlung, Rechnung/Storno und Versand ausschließlich mit Testdaten prüfen.
- Posteingang importieren, Konversation und Push-Ereignis prüfen. Historische Mails können beim ersten Import Benachrichtigungen erzeugen.
- Gerätepräferenzen, Entfernen, Test-Push, Fehlerereignis, Badge und Link nach Login auf echtem iPhone prüfen.
- Desktop und mobile Ansichten, Tastatur, Lesbarkeit, keine horizontalen Seitenüberläufe.
- Testentscheidungen erzeugen absichtlich keine produktiven Annahme-/Ablehnungs-Pushes. Für diese Ereignisse ist ein kontrollierter Echtmodus-Test nötig.

## Rollback
Cronjob stoppen; Dateien aus Backup wiederherstellen. Migration 008 enthält nur neue Tabellen, sie können für spätere Wiederaufnahme erhalten bleiben; keine produktive Datenbank zurückspielen, wenn zwischenzeitlich neue Kundendaten entstanden sind. Vollständiger DB-Restore nur nach Abgleich und Sicherung neuer Geschäftsdaten. Service Worker bei Bedarf über Browser-App-Daten entfernen; auf iPhone App entfernen und neu hinzufügen. VAPID-Schlüssel bei kompromittierter Konfiguration rotieren und Geräte neu registrieren.

## Grenzen
Browser-CI nutzt Komponenten-Fixtures, keine vollständige authentifizierte STRATO-Abnahme. Badge basiert auf sichtbaren Benachrichtigungen und wird beim Öffnen zurückgesetzt; kein serverseitiger Unread-Zähler. SMTP-Fehler sind unmittelbare Versandfehler, keine spätere Zustellungs-/Bounce-Garantie. Push-Transport benötigt funktionierende Hosting-Umgebung; keine Apple-Zustellung in CI.

## Automatisiertes STRATO-Deployment
Der Workflow STRATO production deployment ist ausschließlich manuell auf main ausführbar. Aktion deploy, Bestätigung DEPLOY. Die komplette CI muss vorher erfolgreich sein. Optional in GitHub Environment production einen zusätzlichen Freigabeschutz konfigurieren. Der Workflow benötigt den erfolgreichen SSH/PHP/DB-Probe-Test sowie eine serverseitige Dump-Berechtigung. Er verwendet die sechs SFTP-Secrets; Datenbank-Secrets werden nicht benötigt. Das Ziel ist /home, private Konfiguration bleibt unverändert. Das Archiv wird privat hochgeladen und per SHA256 geprüft. Vor Dateiänderungen werden alle zu ersetzenden Dateien sowie ein SQL-Dump in heroprint-private/deploy/<release-id>/backup gesichert. Migration 008 wird mit Prüfsumme registriert; bei Fehler wird nicht weiter installiert. Dateiaustausch ist pro Datei atomar, nicht für das gesamte System. Backup-Aufbewahrung und Speicherplatz müssen administrativ geprüft werden. Keine automatische Löschung fremder Dateien.

Rollback: Aktion rollback, Bestätigung ROLLBACK, aktuelle Release-ID aus dem Deploy-Protokoll. Nur der aktuell installierte Release ist rückrollbar; nur releaseverwaltete Dateien werden wiederhergestellt/entfernt. Datenbank wird bewusst nicht zurückgespielt, um neue Kundendaten zu erhalten. Die additive Migration bleibt bestehen. Öffentlicher HTTP-Healthcheck prüft Erreichbarkeit, ersetzt keine authentifizierte Abnahme. Bei fehlender SSH-Shell oder Dump-Berechtigung ist das automatische Deployment blockiert; manuelle Backup-/Migration-/Upload-Anleitung verwenden. Web-Push Composer/VAPID/Cron-Konfiguration bleibt einmalig manuell.

## Externer Scheduler (2.0.1)
Nach Deployment unter Admin > Push den Scheduler-Schlüssel erzeugen. Bei cron-job.org POST https://heroprint.de/scheduler.php alle 60 Sekunden konfigurieren; HTTP-Header X-Heroprint-Scheduler mit dem im Adminbereich angezeigten Wert. Schlüssel nie in URL, GitHub oder Logs ablegen. Erfolg HTTP 204, falscher Schlüssel 403, andere Methode 405, interner Fehler 503. Heartbeat und Queue im Dashboard prüfen. Optional IMAP im Adminbereich separat einschalten, wenn PHP-IMAP verfügbar und Postfachhistorie bewusst importiert werden soll. Scheduler läuft unabhängig vom Heimnetz; kein direkter Datenbankzugriff für den externen Dienst. Push-Ereignisse werden weiterhin eingereiht, kein blockierender Sofortversand im Kundenprozess. Cron-Doppelbetrieb nach Möglichkeit vermeiden; bestehender Worker besitzt DB-Sperre. Schlüsselrotation widerruft den alten Schlüssel; externen Job entsprechend aktualisieren.
