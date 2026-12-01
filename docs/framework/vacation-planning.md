# Urlaubsplanung im Laravel-Standard

Das Profil `vacation-planning-v8` ergänzt den vorhandenen Urlaubsworkflow um ein Urlaubskonto, eine Besetzungsvorschau und befristete Freigabevertretungen. Die Funktionen gelten pro Betrieb. Für eine vorhandene Laravel-Installation beginnt die Einrichtung mit dem [Offline-Upgrade](vacation-planning-upgrade.md). Für mehrere unabhängige Instanzen gilt die [Hosting-Anleitung](hosted-businesses.md).

## In Betrieb nehmen

1. In der Verwaltung Beschäftigte, Teams und Vorgesetzte zuordnen. Gültige Arbeitszeitmodelle und den Feiertagskalender kontrollieren. Unter **Urlaubsanträge → Urlaubskonto** die betrieblich bestätigten Bestände je Person und Kalenderjahr erfassen. Für einen unterjährigen Einstieg den **Anfangsbestand zum Stichtag** verwenden. Dieser berücksichtigt den bereits verbrauchten Urlaub vor dem Stichtag und enthält die ab dem Stichtag noch gebundenen Tage. Jahresanspruch und Übertrag können für ein späteres Jahr getrennt erfasst werden. Weitere Änderungen erhalten einen Grund und einen eigenen Eintrag in der Historie.
2. Einen Stichtag wählen und die Vorschau prüfen. Sie zeigt die Kontostände zusammen mit genehmigten künftigen Buchungen und offenen Anträgen. Fehlende Ansprüche, überlappende Tage und abweichende Zuordnungen sind Klärfälle. Nach der Bestätigung übernimmt Chrono die geprüften Zuordnungen in einem Schritt. Das eigentliche Datum und die gebuchten Zeitgutschriften der Altanträge werden dabei nicht verändert.
3. Unter **Besetzung** bei Bedarf ein Minimum je Team und Wochentag hinterlegen. Ein leeres Feld schaltet die Warnung für diesen Wochentag aus. Die erwartete Besetzung zählt aktive Personen mit Sollzeit, zieht bestätigte Abwesenheiten ab und zeigt offene Anträge getrennt. Bei der Freigabe wird derselbe Stand für die betroffenen Tage geprüft. Änderungen seit der Vorschau verlangen erneute Prüfung. Eine Unterschreitung lässt sich mit der dokumentierten Freigabebegründung bestätigen.
4. Unter **Urlaubsvertretungen** bei Bedarf eine berechtigte Person und einen Zeitraum für ein Team zuweisen. Ein Widerruf wirkt sofort. Jede Entscheidung prüft die aktuelle Teamzuordnung, den Zugriff und die Gültigkeit. Ein eigener Antrag benötigt eine andere berechtigte Person. Beschäftigte sehen den Plan ihres Teams als Summen ohne Namen oder Abwesenheitsgründe.

## Wie Tage und Stunden zusammenspielen

Ein ganzer Urlaubstag verbraucht einen Tag Anspruch. Die Zeitgutschrift entspricht dem Tages-Soll aus dem gültigen Arbeitszeitmodell. Feiertage und Tage ohne Soll bleiben unberücksichtigt. Ein Antrag reserviert die Tage jeweils im betroffenen Kalenderjahr. Die Freigabe prüft die aktuelle Vorschau, ersetzt die Reservierung durch den bestätigten Verbrauch und erstellt die Zeitgutschrift in derselben Transaktion. Ablehnung und Rückzug lösen Reservierungen. Ein Storno löst genehmigte Tage nach der Freigabe und erhält die Historie.

Genehmigte Urlaubsanträge im Urlaubsworkflow stornieren und bei einem Datumswechsel neu beantragen. Für importierte Urlaubstage ohne Antrag kann eine freigegebene allgemeine Stornierung die bisherige Buchung aufheben. Das Urlaubskonto berücksichtigt die Aufhebung. Die historische Zuordnung bleibt erkennbar. Anträge mit zukünftigen Tagen aus einem weiteren Kalenderjahr brauchen den bestätigten Anspruch in beiden Jahren.

## Vertragszeitkonto als Monatsvorschau

Unter **Übersicht → Vertragszeitkonto → Manuelle Vorschau** den Monat, den Beschäftigungsbeginn, bei einem Austritt den letzten Beschäftigungstag und den Anfangssaldo eingeben. Der Saldo gilt unmittelbar vor dem ersten berücksichtigten Beschäftigungstag des Monats. Die Rechnung umfasst die vergangenen Berliner Kalendertage im Beschäftigungszeitraum. Solltage ohne Buchung zählen mit ihrer Sollzeit. Das Tages-Soll folgt dem für das Datum hinterlegten Modell und dem Feiertagskalender. Abwesenheitsgutschriften gelten mit den gebuchten Minuten.

Arbeit über Mitternacht wird auf die betroffenen Tage verteilt. Ist eine gebuchte Pause zeitlich nicht zuordenbar, bleibt der Saldo offen. Das gilt auch bei offenen oder überlappenden Buchungen, unklaren Zeitstempeln sowie ausstehenden Korrekturen und Urlaubsentscheidungen für vergangene Tage. Die Vorschau arbeitet mit den eigenen Buchungen und speichert keine Eingaben. [Zeitkonto #40](https://github.com/storminator89/Zeiterfassung/issues/40)

## Vertragsdaten und Anfangssaldo hinterlegen

Ab Profil `contract-account-v9` öffnet **Übersicht → Vertragszeitkonto → Vertragsdaten** die hinterlegten Daten. Die Verwaltung wählt eine Person und erfasst Beschäftigungsbeginn, bei einem Austritt den letzten Beschäftigungstag und den Anfangssaldo zum gewählten Stichtag. Der Saldo gilt unmittelbar vor Beginn dieses Stichtags. Jede Änderung legt eine neue Fassung mit Zeitpunkt, verantwortlicher Person und Begründung an. Beschäftigte sehen den Verlauf ihres eigenen Kontos. Im Profil V9 rechnet die Vorschau für den Eröffnungsmonat ab dem hinterlegten Stichtag mit diesem Anfangssaldo.

Für Hosting den Betrieb stoppen, eine neue vollständige V8-Sicherung anlegen und `chrono_hosting.py --inventory INVENTAR upgrade-contract BETRIEB BACKUP-ID --stopped` ausführen. Für eine einzeln verwaltete Installation lautet der entsprechende Befehl im Laravel-Container `php artisan chrono:contract-account-v9 --offline --instance=INSTANZ --backup=KALTE-V8-KOPIE`. Es gelten dieselben Voraussetzungen für die gestoppte Instanz, private Sicherung und Wiederaufnahme nach einem unterbrochenen Upgrade wie beim [V8-Upgrade](vacation-planning-upgrade.md). Anschließend die Instanz mit den aktualisierten Zulassungsdaten starten. Vorhandene Buchungen und Urlaubsdaten werden beim Upgrade übernommen. Anfangssalden werden ausdrücklich erfasst.

## Monatsübertrag und Saldokorrekturen

Ab Profil `contract-balance-v10` wählen Beschäftigte unter **Vertragszeitkonto** einen Monat und klicken auf **Berechnen**. Der Saldo zu Monatsbeginn ergibt sich aus dem gespeicherten Anfangssaldo und allen auswertbaren Tagen seit dessen Stichtag. Ein ungeklärter früherer Tag lässt den Übertrag offen. **Monat prüfen** öffnet den ersten betroffenen Monat. Änderungen an Buchungen oder Arbeitszeitmodellen fließen in die nächste Berechnung ein.

Die Verwaltung erfasst unter **Vertragsdaten → Saldokorrekturen** einen positiven oder negativen Wert mit Gültigkeitstag und Begründung. Die Korrektur zählt an diesem Tag, sobald er nach Berliner Ortszeit vergangen ist. Gegenbuchungen behalten den ursprünglichen Eintrag in der Historie. Wenn Vertragsdaten eingegrenzt werden sollen, müssen außerhalb liegende Beträge je Gültigkeitstag zunächst ausgeglichen werden. Korrekturen einzelner Arbeitsbuchungen laufen weiterhin über **Korrekturen**.

Das V10-Upgrade setzt eine gestoppte V9-Instanz und eine separate kalte V9-Sicherung voraus. Der Hosting-Befehl ist `chrono_hosting.py --inventory INVENTAR upgrade-contract-balance BETRIEB BACKUP-ID --stopped`. Für eine einzeln verwaltete Installation lautet er im Laravel-Container `php artisan chrono:contract-balance-v10 --offline --instance=INSTANZ --backup=KALTE-V9-KOPIE`. Bestehende Vertragsfassungen, Buchungen und Urlaubsdaten werden übernommen.

## Pilot und folgende Ausbaustufen

Im Pilot einen Planungszyklus für einen Betrieb gegen die bisherige Urlaubsliste abgleichen. Je einen Teilzeit-, Feiertags- und Jahreswechselfall prüfen. Für ein Team mit drei geplanten Personen und einem Minimum von drei muss der erste bestätigte Urlaub die Vorschau auf zwei Personen setzen und eine Warnung anzeigen. Vertretung einschließlich Widerruf erproben und die vollständige Instanz in einer isolierten Umgebung wiederherstellen. Entscheidend für die Freigabe weiterer Betriebe sind übereinstimmende Urlaubssalden, ein funktionierender Freigabeprozess und ein bestätigter Restore.

Auf den automatischen Übertrag folgen der versionierte Monatsabschluss und ein mit der Lohnstelle abgestimmter Export. Teilabwesenheiten, Schichten, zusätzliche Standorte und Benachrichtigungen bauen auf den Ergebnissen des Piloten auf. Der aktuelle Plan arbeitet mit ganzen Tagen und Teamzuordnung. Konkrete Stundenabdeckung gehört zur späteren Schichtplanung. [Monatsabschluss #44](https://github.com/storminator89/Zeiterfassung/issues/44) · [Teilabwesenheit #47](https://github.com/storminator89/Zeiterfassung/issues/47)
