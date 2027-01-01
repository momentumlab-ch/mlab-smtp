# Screenshots

Alle Bilder zeigen die echte Test-WordPress-Umgebung (tests/env, SQLite) mit **Demo-Daten** (nur Beispieladressen @example.test, erfundene Schlüssel, kein Netzwerkzugriff). Erzeugt mit `node bin/screenshots.js`, Daten aus `php bin/seed-demo.php`. Stand: 01.01.2027.

- `01-uebersicht.png` (01.01.2027): Übersicht im Normalzustand: Hauptweg getestet, Ersatzweg eingetragen, nicht geprüft.
- `02-uebersicht-stoerung.png` (01.01.2027): Übersicht mit unklarer Nachricht und Hinweis, dass die Warteschlange nicht abgearbeitet wird.
- `03-warteschlange.png` (01.01.2027): Warteschlange mit wartenden, laufenden, unklaren und fehlgeschlagenen Mails.
- `04-protokoll.png` (01.01.2027): Protokoll mit Filtern, Suche und Liste aller Status.
- `05-protokoll-detail.png` (01.01.2027): Protokoll-Detail einer Mail mit Versuchen (Hauptweg fehlgeschlagen, Ersatzweg) und Zustellereignissen.
- `06-einstellungen.png` (01.01.2027): Einstellungen, oberer Teil (Verbindung, Absender).
- `06-einstellungen-sicherheit.png` (01.01.2027): Einstellungen, Abschnitt Staging-Schutz unter «Erweitert».
- `07-assistent-anbieter.png` (01.01.2027): Einrichtungsassistent, Schritt 1: Anbieter wählen.
- `08-assistent-resend-key.png` (01.01.2027): Einrichtungsassistent, Schritt 2: Resend mit API-Key verbinden.
- `09-ersatzweg-schritt-1.png` (01.01.2027): Ersatzweg einrichten, Schritt 1: Anbieter und Zugangsdaten.
- `09-ersatzweg-schritt-2.png` (01.01.2027): Ersatzweg einrichten, Schritt 2: Testmail nur über den Ersatzweg.
- `10-ersatzweg-zusammenfassung-1-nicht-eingetragen.png` (01.01.2027): Ersatzweg einrichten, Schritt 3, Zustand 1: nicht eingetragen.
- `10-ersatzweg-zusammenfassung-2-nicht-geprueft.png` (01.01.2027): Ersatzweg einrichten, Schritt 3, Zustand 2: eingetragen, nicht geprüft.
- `10-ersatzweg-zusammenfassung-3-getestet.png` (01.01.2027): Ersatzweg einrichten, Schritt 3, Zustand 3: getestet.
- `10-ersatzweg-zusammenfassung-4-veraltet.png` (01.01.2027): Ersatzweg einrichten, Schritt 3, Zustand 4: erneute Prüfung nötig (nach Änderung).
- `11-staging-blockiert.png` (01.01.2027): Staging-Schutz blockiert den Versand, Hinweis oben im Admin.
- `12-uebersicht-mobil.png` (01.01.2027): Übersicht auf dem Handy (390 px).
- `13-warteschlange-mobil.png` (01.01.2027): Warteschlange auf dem Handy (390 px).
- `14-uebersicht-en.png` (01.01.2027): Übersicht auf Englisch.
- `15-uebersicht-fr.png` (01.01.2027): Übersicht auf Französisch.
- `16-uebersicht-it.png` (01.01.2027): Übersicht auf Italienisch.
