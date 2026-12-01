# Quodara Chrono gehostet je Betrieb

Jeder Betrieb erhält eine eigene HTTPS-Adresse, einen eigenen Compose-Dienst und eine eigene private Datenablage. Alle Instanzen verwenden denselben freigegebenen Laravel-Release. Das Operator-Werkzeug veröffentlicht keine Anwendungs- oder Personendaten. Die Verwaltungsoberfläche, Personen und Freigaben bleiben in der jeweiligen Instanz.

## Release und erste Einrichtung

Voraussetzungen sind ein Linux-Host mit lokalem SQLite-kompatiblem Dateisystem und Docker Compose ab 2.24.4, Python ab 3.11 und `curl`. Die Anwendung läuft mit der numerischen UID/GID des nicht privilegierten Operators. Die Hostdateien müssen innerhalb der Docker-Anwendung dieselbe UID haben. Bei User-Namespace-Mapping müssen Dateirechte und stat-Ergebnisse auf diesem Host zuerst für eine Testinstanz geprüft werden. Der Operator benötigt getrennte, private Verzeichnisse für jede Instanz und deren Sicherungen. Für jedes Unternehmen eigene TLS-Schlüssel und ein browsergültiges Zertifikat bereitstellen.

Ein Release wird aus einem festgelegten Quellstand gebaut. Das Image wird unabhängig vom Start der einzelnen Betriebe erstellt und auf den Host geladen. `org.opencontainers.image.revision` bindet das Image an den vollständigen Git-Commit. Die Inventardatei bindet zusätzlich die Image-ID. Ein neu belegtes Tag wird damit zurückgewiesen.

```sh
release=$(git rev-parse HEAD)
image=chrono-laravel:release-$release
docker build --label org.opencontainers.image.revision="$release" -t "$image" .
docker image inspect --format '{{.Id}}' "$image"
```

[Beispielinventar](../../deploy/hosting/inventory.example.json) außerhalb des Checkouts mit Modus `0600` ablegen. Commit, Image, ausgegebene Image-ID, je Betrieb eigene private Pfade, Port und HTTPS-Adresse eintragen. Private und Backup-Verzeichnisse dürfen sich gegenseitig weder einschließen noch überschneiden. Der übergeordnete Ordner für die erste Instanz und das separate Sicherungsverzeichnis müssen existieren. Letzteres braucht Modus `0700`. `prepare` erstellt den neuen, leeren Instanzordner selbst.

```sh
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" prepare praxis-nord
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" first-admin praxis-nord
backup_id=$(python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" backup praxis-nord --stopped)
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" upgrade-planning praxis-nord "$backup_id" --stopped
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" start praxis-nord
```

Der Standarderststart bereitet V7 vor. `upgrade-planning` führt den [expliziten V7→V8-Wechsel](vacation-planning-upgrade.md) mit der bytegleichen Datenbank im gerade erstellten Sicherungsordner aus. Danach kann die Urlaubsplanung fachlich aktiviert werden. Bei einem bestätigten V8-Profil entfällt der Umstieg. Ein unterbrochener Umstieg bleibt gesperrt. Erst nach privater Prüfung denselben Sicherungsordner und `--resume` verwenden.

Die erste Adminperson wählt ihr Passwort verdeckt im interaktiven Terminal. Die HTTPS-Instanz startet erst mit abgeschlossener Ersteinrichtung. Der Webport bindet an Loopback. Der Betreiber richtet für die vereinbarte öffentliche Adresse eine Weiterleitung ein, die den TLS-Datenstrom mit der ursprünglichen Zieladresse zum zugehörigen Loopback-Port leitet. Das Zertifikat und die HTTPS-Verbindung enden in der jeweiligen Chrono-Instanz. Vor der Weiterleitung den zugeordneten Hostnamen, Zertifikat, Normalanmeldung und die Abwesenheit des öffentlichen Ersteinrichtungswegs bestätigen. Die Datenbanken und Schlüssel eines Betriebs werden nie in den anderen Container gemountet. Ein Hostoperator verwaltet alle Instanzen seines Hosts.

In der Verwaltung zuerst Teams und die zuständigen Führungskräfte, dann Arbeitszeitmodelle und lokale Feiertage einrichten. Sobald das Urlaubsplanungsprofil bereit ist, die bestätigten Urlaubsanfangsbestände, Überträge und bereits genehmigten künftigen Urlaube abgleichen. Eine Pilot-Abwesenheit mit Teilzeit-Soll, Resturlaub, Freigabe und Storno unter den zugehörigen Rollen durchspielen. Terminalzugänge können je Betrieb separat gekoppelt werden.

## Betriebsübersicht und Sicherungen

```sh
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" status
```

Die private JSON-Ausgabe enthält je Betrieb den erwarteten und beobachteten Release, die HTTPS-Erreichbarkeit der lokalen Zuordnung, Sicherungszeit und Alterbewertung. Die HTTPS-Probe prüft das Zertifikat mit dem normalen Systemvertrauen und nutzt die konfigurierte Adresse bei direkter Verbindung zum Loopback-Port. `https_ok` belegt die Antwort von `/up`. Die öffentliche Weiterleitung und die interaktive Anmeldung werden bei der Betriebsabnahme separat geprüft. Der Status `recent` bezieht sich auf den Zeitpunkt des letzten bekannten Sicherungsmanifests. Die Integrität der Daten wird beim Sicherungsvorgang und vor einem Restore geprüft.

Für eine Sicherung den jeweiligen Dienst und sämtliche weiteren Verbraucher stoppen und laufende Anfragen auslaufen lassen. Das Werkzeug prüft auf aktive Compose-/Docker-Verbraucher desselben Pfads. Der Operator bestätigt mit `--stopped` auch, dass keine Hostprozesse oder externen Jobs auf die Datenbank zugreifen.

```sh
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" stop praxis-nord
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" backup praxis-nord --stopped
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" start praxis-nord
```

Die vollständige private Instanz einschließlich Datenbank, Manifesten, App- und Geräteschlüsseln sowie `terminal.env` liegt in einem verifizierten Sicherungsordner mit ausgegebener ID. Das Manifest enthält relative Dateinamen und Prüfsummen. Session-, Cache-, Sperren- und Kompilatverzeichnisse werden leer gesichert. Sicherungen gehören in eine separat zugriffsgeschützte Ablage und werden gemäß dem vereinbarten Wiederherstellungsziel zusätzlich außerhalb des Betriebsdatenträgers vorgehalten. Inventar und externe TLS-Dateien bei Bedarf im eigenen Operator-Backup versionieren. Die separate Pflege von LDAP-Verzeichnis und dessen externen Schlüsseln bleibt außerhalb dieses Hosting-Profils.

## Eine Instanz wiederherstellen

```sh
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" stop praxis-nord
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" restore praxis-nord BACKUP-ID --stopped
python3 deploy/hosting/chrono_hosting.py --inventory "$INVENTORY" start praxis-nord
```

Die Sicherung muss zum Betrieb, dessen HTTPS-Adresse und dem im Inventar angegebenen Image gehören. Für einen Restore auf einen älteren Release das dazugehörige geprüfte Inventar und Image verwenden. Der Restore kopiert zunächst in ein privates Verzeichnis auf dem Zieldatenträger, prüft Vollständigkeit und Prüfsummen und aktualisiert im staging-Verzeichnis nur die bekannten Bindungen an Dateiidentitäten. Die Anwendung prüft dort den SQLite-Stand und die Zulassungsmetadaten. Vor der Veröffentlichung bleibt eine vorhandene Instanz unter einem privaten Namen als Vorzustand erhalten. Nach erfolgreicher Übergabe bleibt der Dienst bis zum ausdrücklichen Start gestoppt. Bei einem Abbruch nach der ersten Umbenennung enthält das Inventar weiterhin den ursprünglichen Pfad. Den zugehörigen privaten Vorzustand und das Restore-Verzeichnis prüfen, bevor ein Start erfolgt.

Leere Session-, Cache-, Sperren- und Kompilatablagen verhindern, dass alte Browser-Sitzungen oder Sperren wieder aktiv werden. Zugangssperren, API-Berechtigungen, Passwörter und Gerätesperren, die erst nach der Sicherung geändert wurden, vor dem erneuten Betrieb abgleichen. Externe TLS-Dateien sind separat bereitzustellen. Verzeichnisbasierte externe LDAP-Zulassungen und laufende Schema-/Geräte-Upgrades erfordern ihre eigenen Wiederherstellungsschritte. Die Betriebsabnahme umfasst die Wiederherstellung einer vollständigen Sicherung in isolierter Umgebung, erneute Anmeldung, Journalvergleich und Gerätezugang, falls das Terminal eingesetzt wird.
