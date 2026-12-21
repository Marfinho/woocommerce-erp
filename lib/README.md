# Mitgelieferte Bibliotheken

Das Plugin wird als Repository-ZIP verteilt (Auto-Update) und hat keine Composer-Abhängigkeiten
zur Laufzeit. Darum liegen fremde Bibliotheken hier unverändert bei. Geladen werden sie nur bei
Bedarf (`Lindenweg16\Erp\Fints::load_library()`).

| Ordner | Bibliothek | Version | Lizenz | Quelle |
|---|---|---|---|---|
| `php-fints/` | nemiah/php-fints (FinTS 3.0, PIN/TAN) | 4.2.0 (Commit c4685d6) | MIT | https://github.com/nemiah/phpFinTS |
| `psr-log/` | psr/log | 3.0.2 | MIT | https://github.com/php-fig/log |
| `fpdi/` | setasign/fpdi (PDF-Seiten importieren; freie Fassung liest PDF bis 1.4) | 2.6.12 | MIT | https://github.com/Setasign/FPDI |
| `fpdf/` | setasign/fpdf (nur `fpdf.php` und `font/*.json`) | 1.9.0 | frei (license.txt) | http://www.fpdf.org |

Geladen von `Lindenweg16\Core\PdfMerge::load()` beim EÜR-PDF-Export.

Aktualisieren: Ordner `src/` und `LICENSE` ersetzen, Version hier eintragen.
