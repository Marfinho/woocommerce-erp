# Hinweise für Claude

## Pflicht bei jeder Änderung

- **Theme-ZIP immer mit neu bauen:** Jede Änderung unter `block-theme/lindenweg16/` wird mit
  `bash block-theme/build-zip.sh` neu in `block-theme/dist/lindenweg16.zip` gebaut. Das ZIP
  gehört im selben Commit/PR mit ins Repo. **Dabei immer `Version` in
  `block-theme/lindenweg16/style.css` anheben** – nur dann zeigt WordPress das Theme-Update an (die CI prüft das).
- **Version immer mit anheben (Auto-Update):** Jede Änderung am Plugin hebt die Version in
  `lindenweg16.php` an (`Version` im Kopf und `LW16_VERSION`) und bekommt einen passenden
  Abschnitt oben in `CHANGELOG.md`. Vorher `git pull`, damit die Nummer nicht doppelt vergeben wird.
  Letzte Nummer: `grep -m1 '^## \[' CHANGELOG.md`. Ältere Einträge liegen in
  `docs/changelog-archiv.md` (nur lesen, wenn wirklich nötig, nie dort ergänzen).
- **Betriebsanleitung mitpflegen:** Bringt eine Änderung etwas Neues für Anwender (`### Neu` im
  `CHANGELOG.md`), gehört das Kapitel dazu in `docs/betriebsanleitung.html`. Jedes Kapitel beginnt
  mit einem Schaubild aus `docs/schaubilder.py`. Danach den Stand im `<meta name="anleitung-stand">`
  anheben und `python3 docs/anleitung.py sync` ausführen; `python3 docs/anleitung.py check` muss
  grün sein (das CI prüft es). Verweise wie „Kapitel D.15“ nie von Hand umnummerieren: neue Kapitel
  einfügen, `sync` laufen lassen, `check` meldet kaputte Verweise.

## Sparsam mit Kontext (wichtig, kostet sonst viel)

Jede Datei, die gelesen wird, und jede Befehlsausgabe bleibt bis zum Ende des Threads im Kontext
und wird bei jedem weiteren Schritt neu mitgelesen. Deshalb:

- **Große Dateien nie ganz lesen.** Erst `grep -n`, dann gezielt den Bereich (`Read` mit
  offset/limit oder `sed -n 'A,Bp'`). Das gilt besonders für:
  - `docs/betriebsanleitung.html` (500 KB): `python3 docs/anleitung.py liste` zeigt alle Kapitel
    mit Zeilen, `python3 docs/anleitung.py zeige A.14` (oder Kennung) gibt nur ein Kapitel aus.
  - `docs/schaubilder.py`: nur den Eintrag des Kapitels per `grep -n "'kennung'"` suchen.
  - `README.md` (70 KB), `assets/erp/erp.js`, die großen PHP-Seiten unter `includes/Erp/Pages/`
    und `includes/Modules/*/Admin/`, `KontenrahmenSkr03.php`, `raspberry-pi/bambu_bridge.py`.
  - Nie lesen: `assets/vendor/`, `block-theme/dist/`, Bilder, Videos, `.glb`, `docs/changelog-archiv.md`.
- **Befehlsausgaben kurz halten:** Tests gezielt (`vendor/bin/phpunit --filter NameTest`), volle
  Suite nur einmal am Ende und mit `2>&1 | tail -30`. Lange Ausgaben immer mit `| tail`/`| head`
  oder `grep` filtern. `git diff --stat` statt vollem Diff.
- **Nicht dieselbe Datei mehrfach lesen.** Nach einem Edit nicht zur Kontrolle neu lesen.
- **Ein Thread = eine Aufgabe.** Ist die Aufgabe erledigt (PR offen) oder wechselt das Thema,
  zum Schluss eine kurze Übergabe schreiben (Stand, offene Punkte, betroffene Dateien, PR) und
  vorschlagen, im neuen Thread weiterzumachen.

## Modellwahl

Der Hauptthread läuft auf **Sonnet**. Sonnet plant, entscheidet und setzt normale Aufgaben selbst um.
Teilaufgaben gibt es per Agent-Tool an ein passendes Modell (`model`-Parameter) ab, mit einem
knappen, vollständigen Auftrag (Ziel, Dateien, Vorgaben aus dieser Datei, gewünschtes Ergebnis):

- **haiku** – Fleißarbeit ohne Entscheidungen: Code durchsuchen und Fundstellen melden,
  Version anheben, CHANGELOG-Eintrag nach Vorgabe, ZIP bauen, `sync`/`check` laufen lassen und
  Fehler melden, Tests ausführen und nur Fehlschläge zurückgeben, Texte/Übersetzungen nach Vorgabe.
- **sonnet** (selbst) – übliche Features, UI, REST-Routen, Bugfixes mit klarer Ursache,
  Betriebsanleitungs-Kapitel, Tests schreiben.
- **opus** – nur wenn es sich lohnt: Buchhaltung/GoBD/SKR03 und Steuerlogik, Bank/FinTS,
  Datenbank-Migrationen mit Umbuchungen bestehender Daten, Algorithmen (Plattenberechnung,
  Zeitfenster-Planung, Lagerbewertung), Bugs, bei denen Sonnet nach zwei Anläufen die Ursache
  nicht gefunden hat, und Architekturentscheidungen über mehrere Module.

Die Untergeordneten liefern nur das Ergebnis zurück (Fundstellen, Diff-Zusammenfassung,
Fehlermeldungen), keine ganzen Dateien. Im Zweifel erst selbst, dann eskalieren.
