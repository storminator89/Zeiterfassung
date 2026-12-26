# PHP 8.6 für Quodara Chrono

Die Standardinstallation, der separate Laravel-Operator und die native Variante
verwenden [PHP 8.6.1](https://www.php.net/releases/8_6_1.php) vom 17.12.2026
mit Apache auf Debian Trixie. Die nativen Integrationstests verwenden die
entsprechende CLI-Version. Alle Dockerfiles legen die Prüfsumme des jeweiligen
[offiziellen Images](https://hub.docker.com/_/php) fest.

## Lokale Installation

- Der Composer-Lock erlaubt weiterhin PHP 8.5.x. Für neue Installationen ist
  die aktuelle 8.6-Version vorgesehen. Composer selbst bleibt bei 2.11.4.
- In den offiziellen 8.6.1-Images fehlt `mbstring`. Das gemeinsame
  [Build-Skript](../deploy/php/install-mbstring.sh) baut die Erweiterung
  einschließlich Multibyte-Regulärausdrücken aus dem PHP-Quellcode im Image.
  Es prüft Umlaute und beide SQLite-Erweiterungen während des Builds.
- Bei einer Installation ohne Docker müssen CLI und Webserver die gleichen
  Erweiterungen laden. Prüfe `php -m` zusätzlich zu den Composer-Checks.
  Ein PHP-Polyfill kann den Composer-Check für `mbstring` allein erfüllen.

## Aktualisieren

1. Vor dem Wechsel alle Schreibzugriffe stoppen und eine vollständige Sicherung
   des privaten Datenverzeichnisses einschließlich der Schlüssel anlegen.
2. Images neu bauen und mit einer isolierten Kopie prüfen. Die Aktualisierung
   benötigt keine eigene Datenbankmigration und erzeugt keine neuen Schlüssel.
   Bei bestehenden Instanzen gilt die [Betriebsanleitung](framework/installation-docker.md).
3. Anmeldung, Buchung mit Pause, identische Wiederholung, Korrekturen und
   CSV-Export mit Umlauten prüfen. Versions- und Modulstände im Container
   über `php -v` und `php -m` prüfen.
4. Zum Zurückrollen die neue Instanz stoppen und den vorherigen Stand mit
   der dazugehörigen Sicherung starten. Zwei Versionen dürfen niemals
   gleichzeitig auf dieselbe Datenbank schreiben.

## Entwicklung

Im Verzeichnis `framework` prüfen `composer validate --strict`,
`composer install --no-plugins`, `composer check-platform-reqs` und
`composer audit --locked` die festgelegten Abhängigkeiten. Für die
native Testsuite entsteht das CLI-Image im Projektstamm mit

```sh
docker build -f deploy/php/cli.Dockerfile -t chrono-cli:test deploy/php
```

Der [frühere Wechsel auf PHP 8.5](PHP85.md) bleibt als historische Referenz erhalten.
