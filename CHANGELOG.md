# Änderungen

Was Aufrufer bemerken. Ältere Stände stehen in den Tags des Repositorys.

## 0.1.4 (2026-12-25)

### Entpacken

- Die Sperrliste prüft den Namen, der wirklich geschrieben wird, und umfasst weitere
  ausführbare Endungen, `web.config`, `php.ini` und alle Dateien mit Punkt am Anfang.
- Große Einträge werden gestreamt. Neu sind Grenzen für die Zahl der Einträge (das Vierfache
  von `maxFiles`) und ab 64 MB für das Verhältnis zur Archivgröße (höchstens das Hundertfache).
- Nach einem Fehler entfernt das Paket die Dateien, die es selbst geschrieben hat.
- Neuer Grund `manifest_ambiguous`, wenn mehrere Paketbeschreibungen gleichrangig sind.
- `ExtractedPackage::resolve()` wirft, wenn ein Verweis aus dem Paket hinausführt.

### SCORM und cmi5

- Beschreibungen mit `DOCTYPE` oder über 10 MB werden abgelehnt.
- `launchHref` enthält die `parameters` des Eintrags und beachtet `xml:base` ab der Wurzel.
- `LaunchPath::encode()` kodiert nicht mehr doppelt und erhält das Fragment.
- Startadressen einer AU mit `javascript:`, `data:`, `file:` und ähnlichen Schemata ergeben
  `invalid_url`.
- Nennt die Session den Lernenden, muss der Actor passen (`actor_mismatch`).
  `StatementRules::check(…, requireMasteryScore: true)` verlangt zusätzlich die Erweiterung.

### xAPI

- Geprüft werden auch Interaktionen, `voided`, `authority`, Anhänge, `objectType` und der
  Bereich des Zeitzonen-Offsets. Unbekannte Fragearten werden abgelehnt.

### LTI

- Tokens über 24 Stunden Laufzeit, vor ihrer Gültigkeit (`not_yet_valid`), mit leerer Nutzlast
  oder mit dem Header `crit` werden abgelehnt.
- Eine Nonce bleibt mindestens bis zum Ablauf des Tokens gesperrt.
- Deep-Linking-Inhalte brauchen ihre Pflichtfelder und http- oder https-Adressen.

### Voraussetzungen

- PHP 8.6 ist zugelassen.
- Die Erweiterungen dom und mbstring sind deklariert.
