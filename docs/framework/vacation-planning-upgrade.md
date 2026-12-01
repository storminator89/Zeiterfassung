# Bestehende Laravel-Instanzen für die Urlaubsplanung freischalten

Die Urlaubsplanung verwendet das zusätzliche SQLite-Profil `vacation-planning-v8`. Eine vorhandene Installation bleibt beim Update auf ihrem bisherigen Profil. Für den Umstieg braucht die Instanz zuerst das vollständige Layout `vacation-requests-v7` und eine abgeschlossene Ersteinrichtung. Der [V5→V7-Weg](vacation-requests-standard.md) bleibt separat. Für native Installationen gilt weiterhin der eigenständige Datenübernahmepfad.

1. Alle Web-, Terminal-, API-, LDAP- und CLI-Schreibwege der betroffenen Instanz stoppen und laufende Anfragen abwarten. Die vollständige private Ablage mit Konfigurationen, Datenbank und Schlüsseln kalt sichern. Prüfen, dass `application.sqlite` ohne SQLite-Sidecars bereitliegt.
2. Mit derselben UID, demselben privaten Parent-Mount wie für die spätere Webanwendung und dem neuen Release-Image den Operator ohne Runtime-Zugriff starten. Die Datenbankkopie muss bytegleich und eine eigenständige private Datei sein. Das Beispiel nimmt an, dass sie bereits im Mount unter `/var/lib/chrono-laravel/backup/application.sqlite` liegt.

   ```sh
   docker compose --env-file /pfad/zur/privaten/local.env \
     -f deploy/laravel/compose.yaml run --rm operator \
     chrono:vacation-planning-v8 --offline \
     --instance=/var/lib/chrono-laravel/chrono-fresh-<instanz-id> \
     --backup=/var/lib/chrono-laravel/backup/application.sqlite
   ```

   Den Platzhalter im Beispiel durch den echten Instanznamen ersetzen. Bei extern konfigurierten API-, Terminal- oder LDAP-Sync-Admittierungsdaten zusätzlich `--channel-metadata=/absoluter/privater/pfad.json` verwenden. Das Eingabedokument enthält die drei Felder `api`, `terminal` und `ldap_sync`, jeweils mit den bestehenden Metadaten oder `null`. Die exakt formatierten neuen Metadaten liegen dann privat in `vacation-v8-channel-admissions.json`. Sie müssen vor dem nächsten Start in die jeweiligen externen Konfigurationen übernommen werden. Das serienmäßige `terminal.env` im privaten Parent-Verzeichnis sowie die instance-eigenen API- und LDAP-Metadaten aktualisiert der Befehl direkt. Ihre bestehenden Einstellungen und Schlüssel bleiben erhalten.
3. Auf einen bestätigten Abschluss warten. Bei Unterbrechung hält `vacation-v8-upgrade.json` den Runtime-Zugriff gesperrt. Private Ausgaben und Sicherung prüfen. Anschließend den gleichen Operatoraufruf mit unveränderten Eingaben und `--resume` wiederholen. Sobald das Profil und alle Metadaten bestätigt sind, kann die Instanz gewöhnlich gestartet werden. Kiosk-Pairing, API-Anmeldung und ein lesbarer Altantrag sind sinnvolle Abnahmetests je aktiviertem Kanal.

Beim Schemawechsel werden nur zusätzliche Tabellen, Indexe und Trigger sowie der neue Migrationsstand angelegt. Vorhandene Urlaubsgutschriften, Anträge, Entscheidungen, Benutzer und Buchungen behalten ihren Inhalt und ihre IDs. Die fachliche Einrichtung des Urlaubskontos folgt nach dem Neustart und benötigt den bestätigten betrieblichen Stichtag sowie die bestehenden Ansprüche. Eine Rücknahme nach Wiederaufnahme produktiver Arbeit muss fachlich abgestimmt erfolgen, da Restore aus der kalten Sicherung später entstandene Buchungen zurücksetzt.
