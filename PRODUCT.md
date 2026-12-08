# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Zwei Zielgruppen, zwei Oberflächen:

- **Kundinnen und Kunden im Shop (lindenweg16.de):** Menschen, die Fahrräder und Zubehör an der Wand
  ordnen wollen und dafür den Haster Haken kaufen – als fertiges Set oder als einzelne Module, die sie
  im Konfigurator zusammenstellen. Kaufen auch Gutscheine, kommen zu Events, sammeln Treuepunkte.
- **Das Team im ERP (/erp):** Sven und Katrin führen den Betrieb (Einrichtung, Kalkulation,
  Buchhaltung, Personal) meist am Schreibtisch. Dazu Personal an der Werkstatt (3D-Druck, Montage,
  Platten anordnen, Buchen) und am Packtisch (picken, packen, versenden), oft am Handy oder Tablet,
  zum Teil mit schmutzigen Händen, Scanner und Etikettendrucker; die Verbindung fällt gelegentlich aus.

## Product Purpose

Lindenweg16 verkauft den Haster Haken, ein modulares Ordnungssystem für Fahrräder, das im eigenen
Betrieb in Haste gefertigt wird. Das Repo enthält dafür ein einziges WooCommerce-Plugin, das
Buchhaltung (GoBD), Lager, Produktions- und Bestellplanung, Preiskalkulation, Versand (DHL),
Kundenbindung, Kasse, Mailbox sowie Support & Reporting direkt in WooCommerce vereint, ohne externen
Sync, dazu das Block-Theme des Shops und eine bebilderte Betriebsanleitung.

Erfolg heißt: Kundschaft findet und kauft das passende Set ohne Rückfrage; das Team erledigt seinen
Tag (drucken, montieren, packen, buchen) in einer Oberfläche, ohne Excel-Mappe und Papierformular.

## Positioning

Ein modulares, lokal gefertigtes Produkt aus einem persönlichen Kleinbetrieb: „Set oder einzeln“,
3D-gedruckt in Haste in mehreren Farben, verkauft und betreut von den Menschen, die es herstellen.
Das ERP ist genau auf diesen Betrieb zugeschnitten (Drucker, Platten, Stücklisten, Chargen) und
kein generisches Warenwirtschaftssystem.

## Operating Context

- Shop: WooCommerce mit Block-Theme, Konfigurator (three.js), AR-Ansicht „An deiner Wand“,
  Kurzlinks für Printmaterial, Events, Loyalty, Wunsch- und Warteliste, Newsletter mit Double-Opt-in.
- ERP unter `/erp` (optional eigene Subdomain): sechs Bereiche (Produktion, Verkauf, Lager, Katalog,
  Zahlen, „Heute“), Reiter, Mailbox und Profilmenü; Menü richtet sich nach den Rechten der Person.
  Offline-fähig per Service Worker (Buchungen werden vorgemerkt). Kasse nur hier.
- Werkstatt: Bambu-3D-Drucker im Netz, Druckjournal, Platten, Montage; Packtisch: Versandbogen
  (DHL-Label + Lieferschein auf A4), Etikettendrucker, QR-Scan.
- Betriebsanleitung `docs/betriebsanleitung.html` in vier Teilen (Produktion, Versand, Personal,
  Administration), Schaubild je Kapitel, im CI geprüft.
- Claude-Zugang per MCP-Server (`/wp-json/lw16/v1/mcp`) für Lagebericht und Fragen zum Betrieb.

## Capabilities and Constraints

- Reines PHP-Plugin nach WordPress-Konventionen, HPOS-kompatibel, **kein Build-Tooling**; ERP-
  Oberfläche als Vanilla-JS/CSS unter `assets/erp/`.
- Block-Theme mit theme.json v3, ohne jQuery und Page-Builder, nur WooCommerce-Blöcke; Schriften
  lokal, keine Anfragen an Google.
- GoBD: nichts hart löschen, Korrektur nur per Storno-Gegenbuchung; Belege und Rechnungen
  revisionssicher. Nichts Berechnetes wird gespeichert.
- Rechte je Modul (`lw16_mod_*`) und je Aktion; Oberfläche zeigt nur, was die Person darf.
- Sprache: Deutsch. Der Shop duzt; Preise in Euro inkl. MwSt.; Germanized/German Market kompatibel.
- Jede Plugin-Änderung hebt die Version an und bekommt einen CHANGELOG-Eintrag; neue Funktionen
  bekommen ein Kapitel in der Betriebsanleitung (siehe CLAUDE.md).

## Brand Commitments

- Name „Lindenweg16“, Produkt „Haster Haken“, Claim „Handgemacht in Haste“.
- Logo und Bildmarke in `branding/haster-haken/` (Achse in Schiefer, drei Module, „Set oder
  einzeln“), Schriftzug in Bricolage Grotesque; Logo-Video und animiertes Inline-SVG vorhanden.
- Markenfarben laut Logo: Schiefer #3a424c, Eichenhonig #e7c78f, Nussbaum #a86f38.
- Ton im Shop: freundlich, persönlich, Du.

## Evidence on Hand

- Logo, Farbvarianten, Intro-Videos: `branding/haster-haken/`; Gutscheinbilder:
  `branding/produktbilder/`.
- Echte Bildschirmfotos der ERP-Oberfläche (aus einer Testinstallation mit erfundenen
  Beispieldaten): `docs/bilder/`.
- Demo-Modelle des Konfigurators: `assets/models/demo/`.
- Keine Kundenstimmen, Kennzahlen, Presse oder Fallstudien im Repo – nicht erfinden.

## Product Principles

1. **Ein Ort für den ganzen Betrieb.** Alles läuft in WooCommerce und `/erp`, ohne Sync und ohne
   Nebentabellen; eine neue Aufgabe bekommt ihren Platz dort, nicht daneben.
2. **Für die echte Arbeitssituation bauen.** Werkstatt und Packtisch heißen Handy, Scanner,
   kurze Blicke und wackelige Verbindung; der Schreibtisch heißt Dichte und Überblick.
3. **Nachvollziehbar statt bequem.** Buchungen werden storniert, nicht gelöscht; Zahlen werden
   berechnet, nicht gespeichert; Begründungen gehören dazu.
4. **Persönlich und ehrlich.** Der Shop spricht wie die Menschen, die den Haken herstellen, und
   behauptet nichts, was nicht belegt ist.
5. **Dokumentiert mit dem Code.** Was Anwender neu können, steht im selben Schritt in der Anleitung.

## Accessibility & Inclusion

Shop: sichtbarer Fokusring, Kontraste nach WCAG AA, reduzierte Bewegung wird respektiert, responsiv
ab 360 px, mobile Kasse mit großen Feldern (laut Theme-Readme). ERP: Bedienung am Handy in der
Werkstatt und am Packtisch muss mit großen Trefferflächen und gut lesbar funktionieren.
