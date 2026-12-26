# Architektur und lokale Prüfung

Chrono verwendet Laravel für neue Installationen. Bestehende native PHP-Installationen
behalten ihren eigenen Einstieg. Beide Varianten verwenden die fachlichen Regeln in
[`lib/`](../lib/). Der Wechsel auf [PHP 8.6](PHP86.md) ändert weder die vorhandenen
Datenbankprofile noch die Schlüssel einer Installation.

## Wo eine Änderung hingehört

| Aufgabe | Einstieg | Zuständigkeit |
|---|---|---|
| Zeiten lesen | [`LegacyChronoReads`](../framework/app/Chrono/LegacyChronoReads.php) | Die öffentliche Schnittstelle delegiert an [Abfragen nach Fachbereich](../framework/app/Chrono/Reads/). |
| Zugriffe prüfen | [`AuthorizedSnapshot`](../framework/app/Chrono/Reads/AuthorizedSnapshot.php) | Holt das aktuelle Konto auf der geprüften SQLite-Verbindung. Eigene Daten, Team, Verwaltung und lokale Administration haben getrennte Regeln. |
| Zeiten schreiben | [`AttendanceWriter`](../framework/app/LegacyDatabase/AttendanceWriter.php) | Die fachlichen Schreiboperationen teilen sich Transaktion, Rechteprüfung und Protokollierung. |
| Webaktionen verbinden | [`OperationBindings`](../framework/app/Providers/OperationBindings.php) | Löst den Writer für die jeweilige Aktion auf. [`WebWriteIdentity`](../framework/app/Auth/WebWriteIdentity.php) prüft Konto und Sitzung. |
| REST-Zeiten abfragen | [`api_time_entries.php`](../lib/api_time_entries.php) | Native API und Laravel teilen Abfrage, Eigentümerfilter und Seiteneinteilung. Die HTTP-Adapter übersetzen Fehler. |
| Wochen und Kalender berechnen | [`reporting.php`](../lib/reporting.php) | Wertet jede Buchung aus. [`ChronoDashboardRows`](../lib/dashboard_presentation.php) übernimmt das Ergebnis für Kalender und Kennzahlen. |
| Verwaltungsformulare ändern | [Aktionen](../framework/app/Http/Admin/) und [Teilansichten](../framework/resources/views/chrono/admin/) | Der Controller wählt die Aktion. Formularauswertung, Rechte, Sitzungsdaten und Darstellung sind getrennt. |
| Lokale Browserdateien ändern | [`PublicAssets`](../framework/app/Http/PublicAssets.php) | Verwaltet zulässige Pfade, Prüfsummen und Cache-Versionen. Die Blade-Vorlagen und der lokale Testserver verwenden dieselben Angaben. |

## Regeln für neue Funktionen

- Prüfe Lesezugriffe im aktuellen Datenbanksnapshot. Halte den Eigentümerfilter auch bei neuen API-Filtern aufrecht.
- Prüfe bei Schreibzugriffen Rolle, aktuelle Anmeldedaten und erwarteten Datensatz innerhalb der Schreibtransaktion. Behalte die Zuordnung zwischen Ereignis und Bestätigung bei wiederholten Buchungen bei.
- Behandle offene, ungültige und überlappende Buchungen getrennt. Für Arbeitszeiten und Tagesgrenzen gelten die vorhandenen Regeln für Europa/Berlin.
- [`SchemaLineage`](../framework/app/LegacyDatabase/SchemaLineage.php) erstellt die anonymen Vergleichsdatenbanken eines Aufbaus. [`RuntimeSchemaReference`](../framework/app/LegacyDatabase/RuntimeSchemaReference.php) verwendet dieselbe schreibgeschützte Referenz nur bei gleicher Instanz von `RuntimeAdmission` und unveränderter Schemaquelle. Jede echte Datenbank wird erneut geprüft. Dazu gehören die Identität der Datei, das Migrationsprotokoll und die Tabellenstruktur.
- Bei neuen Browserpaketen die Herkunft, Lizenzdateien und Prüfsummen im jeweiligen `provenance.json` aktualisieren. Die Zulassung in `PublicAssets` erfolgt unabhängig von diesen Dateien. Die SHA-256-Werte lassen sich mit `sha256sum` ermitteln.

## Prüfungen in einer frischen Arbeitskopie

Vorausgesetzt sind PHP mit den [benötigten Erweiterungen](PHP86.md), Composer, Bash, Node.js und Python 3. Führe die Tests unter einem normalen Benutzerkonto ohne Root-Rechte aus.

```sh
cd framework
composer validate --strict
composer install --no-dev --no-plugins --no-interaction --prefer-dist
composer check-platform-reqs --no-dev
composer audit --locked --no-dev
cd ..
bash tests/regression.sh
node --test tests/*.mjs tests/*.cjs
python3 tests/hosting_inventory.py
python3 tests/start_private_directory.py
python3 tests/test_local_network_http.py
```

Der [Workflow](../.github/workflows/runtime.yml) prüft PHP 8.5 und 8.6 sowie die kompilierten Blade-Ansichten. Die PHP-Suite nutzt eigene Testdaten. Für die HTTP- und Browserabläufe ist eine separate leere lokale Installation erforderlich.

### Browser und Terminal

Diese Schritte erzeugen **feste Testzugänge**. Nutze eine separate Arbeitskopie, eine neue Datenablage und ausschließlich die Loopback-Adresse. Für den Browsertest werden das Python-Paket Playwright und Chromium benötigt.

```sh
export CHRONO_DATA_DIR="$(mktemp -d)"
export CHRONO_HOST=127.0.0.1 CHRONO_BIND_ADDRESS=127.0.0.1
export CHRONO_HTTP_PORT=18081 CHRONO_PROJECT_NAME=chrono-ui-test
./start.sh
python3 tests/local_http_journey.py
python3 tests/clean_ui_render.py
python3 tests/login_csrf_recovery.py
python3 tests/workspace_browser.py
./stop.sh
```

Die Einrichtung durch `local_http_journey.py` ist einmalig. Die anschließenden Tests können auf derselben Testinstanz wiederholt werden. `stop.sh` hält den Container an und erhält die Daten. Eine solche Instanz darf niemals als Praxisinstallation weiterverwendet werden.
