<?php
/**
 * Orchestriert die Plattenanordnung: Bauteile wählen, anordnen, zu
 * Projekt-3MF-Dateien zusammensetzen und als Plattenaufträge ablegen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Nesting;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\AuditLog;
use Lindenweg16\Core\Installer;
use Lindenweg16\Modules\Betrieb\ArticleRepository;
use Lindenweg16\Modules\Betrieb\Bambu\BambuPrinterRepository;
use Lindenweg16\Modules\Betrieb\ModelFile;
use Lindenweg16\Modules\Betrieb\RevisionRepository;

/**
 * Bindeglied zwischen Bedarf/Artikelauswahl, dem geometrischen Nesting
 * (BinPacker) und der eigentlichen Dateierzeugung (PlateComposer).
 */
class PlateService {

	/**
	 * Vorgabe-Sicherheitsabstand zwischen zwei Bauteilen und zum Bettrand.
	 */
	const DEFAULT_MARGIN_MM = 5.0;

	/**
	 * Rechenzeit (s) für die Gegenprobe mit der konvexen Hülle (BinPacker).
	 */
	const CONVEX_BUDGET_S = 4.0;

	/**
	 * Harte Grenze der Gegenprobe in Sekunden, auch mitten im ersten Lauf.
	 * Ohne sie lief die Vorschau mit vielen Teilen über die PHP-Laufzeit.
	 */
	const CONVEX_HARD_S = 8.0;

	/**
	 * PHP-Laufzeit in Sekunden, die eine Plattenberechnung mit vielen Teilen anfordert.
	 */
	const TIME_LIMIT_S = 120;

	/**
	 * Eine oder mehrere Platten aus einer Artikel-/Mengen-Liste anlegen.
	 *
	 * @param string $bambu_printer_id Stabiler Schlüssel des Bambu-Druckers
	 *                                  (bestimmt das Druckbettmass).
	 * @param array  $items            Liste {article_id, qty, tilt_x?, tilt_y?, model_key?}.
	 * @param float  $margin_mm        Sicherheitsabstand (mm).
	 * @return array {ok, plate_ids, warnings, error}
	 */
	public static function build_plates( $bambu_printer_id, array $items, $margin_mm = self::DEFAULT_MARGIN_MM ) {
		$bambu_printer_id = sanitize_key( (string) $bambu_printer_id );
		$leer             = array( 'ok' => false, 'plate_ids' => array(), 'warnings' => array(), 'error' => '' );

		$printer = BambuPrinterRepository::find_by_printer_id( $bambu_printer_id );
		if ( ! $printer ) {
			$leer['error'] = __( 'Unbekannter Bambu-Drucker.', 'lindenweg16' );
			return $leer;
		}

		$bed = BambuPrinterRepository::effective_bed_size( $printer );
		if ( ! $bed ) {
			$leer['error'] = __( 'Für diesen Drucker ist kein Druckbettmass bekannt – bitte bei den Verbindungsdaten eintragen oder ein erkennbares Druckermodell melden lassen (Bridge → POST /status).', 'lindenweg16' );
			return $leer;
		}

		// Feste Sperrflächen des Druckers (z. B. eine gesperrte Bettecke
		// bei Bambu-Druckern) aus einem hinterlegten Slicing-Profil lesen,
		// falls eins mit passendem Druckermodell existiert - ohne das
		// bleibt es beim bisherigen Verhalten (ganzes Bettrechteck
		// bebaubar). Sonst würde die Anordnung hier ein Bauteil für gültig
		// halten, das OrcaSlicer beim Slicen als Kollision mit der
		// Sperrfläche ablehnt (live so passiert).
		$exclusion_zones = array();
		if ( ! empty( $printer->printer_model ) ) {
			foreach ( SlicingProfileRepository::printer_profile_paths_for_model( $printer->printer_model ) as $profile_path ) {
				$exclusion_zones = PrinterBedExclusion::from_profile_json( $profile_path );
				if ( $exclusion_zones ) {
					break; // Erstes Profil, das tatsächlich eine Sperrfläche nennt.
				}
			}
		}

		// Dazu der Streifen am vorderen Bettrand, auf den X1/P1 vor jedem
		// Druck Lade- und Kalibrierlinien ziehen, samt Sperrecke vorn links
		// (siehe BedKeepOut). Als eigene, konvexe Rechtecke – die Packer
		// rechnen mit der konvexen Hülle jeder Zone.
		$exclusion_zones = array_merge( $exclusion_zones, BedKeepOut::zones( (string) $printer->printer_model, (float) $bed['width_mm'] ) );

		$expanded = array();
		$warnings = array();

		foreach ( $items as $row_index => $item ) {
			$article_id = isset( $item['article_id'] ) ? (int) $item['article_id'] : 0;
			$qty        = isset( $item['qty'] ) ? max( 0, (int) $item['qty'] ) : 0;

			if ( ! $article_id || $qty <= 0 ) {
				continue;
			}

			$article  = ArticleRepository::find( $article_id );
			$revision = RevisionRepository::active_for_article( $article_id );
			$label    = $article ? trim( $article['sku'] . ' – ' . $article['name'], ' –' ) : '#' . $article_id;

			if ( isset( $item['model_key'] ) && $item['model_key'] !== PrintTilt::model_key( $revision ) ) {
				$leer['error'] = sprintf(
					/* translators: %s: Artikel. */
					__( '%s: Die Projekt-3MF hat sich geändert. Öffne den Druckplan neu.', 'lindenweg16' ),
					$label
				);
				return $leer;
			}

			if ( ! $revision || empty( $revision['model_file'] ) ) {
				$warnings[] = sprintf(
					/* translators: %s: Artikel (Nummer – Name). */
					__( '%s: Es ist keine Projekt-3MF hinterlegt, deshalb kann der Artikel nicht geplant werden. Bitte beim Artikel in der aktiven Revision die ungeslicte Projektdatei hochladen.', 'lindenweg16' ),
					$label
				);
				continue;
			}

			// Nur die ungeslicte Projektdatei hat noch verwertbare
			// Bauteilgeometrie samt <build>-Eintrag für BinPacker/
			// PlateComposer - eine bereits geslicte Druckdatei (model_kind
			// = druckdatei) ist hier fehl am Platz.
			if ( 'modell' !== $revision['model_kind'] ) {
				$warnings[] = sprintf(
					/* translators: %s: Artikel (Nummer – Name). */
					__( '%s: Die hinterlegte Datei ist schon geslict. Zum Anordnen der Platten wird die ungeslicte Projekt-3MF gebraucht – bitte beim Artikel in der aktiven Revision hochladen.', 'lindenweg16' ),
					$label
				);
				continue;
			}

			$path = ModelFile::safe_path( $revision['model_file'] );
			if ( '' === $path ) {
				$warnings[] = sprintf(
					/* translators: %s: Artikel (Nummer – Name). */
					__( '%s: Die hinterlegte 3MF-Datei liegt nicht mehr auf dem Server. Bitte beim Artikel erneut hochladen.', 'lindenweg16' ),
					$label
				);
				continue;
			}

			// Das echte Schattenbild (mit Einbuchtungen) aus den Dreiecken; nur wenn
			// die sich nicht lesen lassen, die konvexe Hülle als Ersatz.
			// xy_hull_from_file() statt xy_hull_from_xml(): manche Bambu-Studio-
			// Exporte lagern die Geometrie eines Objekts in eine eigene Datei
			// innerhalb der 3MF aus (Production Extension, siehe MeshOutline).
			$has_tilt = isset( $item['tilt_x'] ) || isset( $item['tilt_y'] );
			$tilt     = PrintTilt::from_item( $has_tilt ? $item : PrintTilt::saved_angles( $revision ) );
			if ( null === $tilt ) {
				$leer['error'] = __( 'Ungültiger Kippwinkel. Erlaubt sind Winkel von −180 bis 180.', 'lindenweg16' );
				return $leer;
			}
			$sil = Silhouette::for_file( $path, $tilt );

			if ( ! $sil && array( 0, 0 ) === $tilt ) {
				$hull = MeshOutline::xy_hull_from_file( $path );
				$sil  = $hull && count( $hull ) >= 3 ? Silhouette::from_hull( $hull ) : null;
			}

			if ( ! $sil || count( $sil['hull'] ) < 3 ) {
				$warnings[] = sprintf(
					/* translators: %s: Artikel (Nummer – Name). */
					__( '%s: In der 3MF ist keine auswertbare Form zu finden. Bitte die Projektdatei neu aus dem Slicer exportieren und hochladen.', 'lindenweg16' ),
					$label
				);
				continue;
			}

			$sil['sig'] = md5( $path . '|' . implode( ',', $tilt ) . '|' . count( $sil['hull'] ) . '|' . json_encode( $sil['runs'] ) );
			$hull       = $sil['hull'];

			for ( $i = 0; $i < $qty; $i++ ) {
				$expanded[] = array(
					'key'         => $article_id . '#' . $row_index . '#' . $i,
					'hull'        => $hull,
					'sil'         => $sil,
					'article_id'  => $article_id,
					'source_path' => $path,
					'tilt'        => $tilt,
				);
			}
		}

		if ( ! $expanded ) {
			$leer['error'] = $warnings ? implode( ' ', $warnings ) : __( 'Keine druckbaren Positionen ausgewählt.', 'lindenweg16' );
			return $leer;
		}

		$result = self::arrange( $expanded, $bed['width_mm'], $bed['height_mm'], $margin_mm, $exclusion_zones );

		foreach ( $result['errors'] as $error ) {
			$warnings[] = $error['message'];
		}

		if ( ! $result['bins'] ) {
			$leer['warnings'] = $warnings;
			$leer['error']    = __( 'Keine Platte konnte angeordnet werden.', 'lindenweg16' );
			return $leer;
		}

		$by_key = array();
		foreach ( $expanded as $p ) {
			$by_key[ $p['key'] ] = $p;
		}

		Installer::ensure_docs_dir();

		$plate_ids = array();

		foreach ( $result['bins'] as $index => $bin ) {
			$placements = array();
			foreach ( $bin['placements'] as $placement ) {
				$part = isset( $by_key[ $placement['key'] ] ) ? $by_key[ $placement['key'] ] : null;
				if ( ! $part ) {
					continue;
				}
				$placements[] = array(
					'source_path'  => $part['source_path'],
					'x'            => $placement['x'],
					'y'            => $placement['y'],
					'rotation_deg' => $placement['rotation_deg'],
					'article_id'   => $part['article_id'],
					'tilt'         => $part['tilt'],
				);
			}

			if ( ! $placements ) {
				continue;
			}

			// Lesbar und eindeutig: Der Name erscheint auf dem Druckerdisplay und
			// ordnet den Druck im Workflow der Platte zu (RunFlow::file_matches).
			$filename = sanitize_file_name( sprintf( 'Platte-%s-%s-%d-%s.3mf', $bambu_printer_id, gmdate( 'Ymd-His' ), $index + 1, strtolower( wp_generate_password( 4, false, false ) ) ) );
			$out_path = trailingslashit( Installer::docs_dir() ) . $filename;

			$compose = PlateComposer::compose( $placements, $out_path );

			if ( ! $compose['ok'] ) {
				$warnings[] = sprintf(
					/* translators: 1: Plattennummer, 2: Fehlermeldung. */
					__( 'Platte %1$d konnte nicht zusammengesetzt werden: %2$s', 'lindenweg16' ),
					$index + 1,
					$compose['error']
				);
				continue;
			}

			$counts = array();
			foreach ( $placements as $p ) {
				$counts[ $p['article_id'] ] = ( isset( $counts[ $p['article_id'] ] ) ? $counts[ $p['article_id'] ] : 0 ) + 1;
			}

			$plate_id = PlateJobRepository::create(
				array(
					'printer_id'      => $bambu_printer_id,
					'file_path'       => $out_path,
					'file_name'       => $filename,
					'plate_width_mm'  => $bed['width_mm'],
					'plate_height_mm' => $bed['height_mm'],
					'placements'      => array(
						'items' => array_map(
							static function ( $p ) {
								return array(
									'article_id'   => $p['article_id'],
									'x'            => $p['x'],
									'y'            => $p['y'],
									'rotation_deg' => $p['rotation_deg'],
									'tilt_x'       => $p['tilt'][0],
									'tilt_y'       => $p['tilt'][1],
								);
							},
							$placements
						),
						'counts_by_article' => $counts,
					),
				)
			);

			if ( $plate_id ) {
				$plate_ids[] = $plate_id;
				AuditLog::record(
					'bambu_platte_angeordnet',
					'bambu_plate_job',
					$plate_id,
					array( 'drucker' => $bambu_printer_id, 'teile' => count( $placements ) )
				);
			}
		}

		if ( ! $plate_ids ) {
			$leer['warnings'] = $warnings;
			$leer['error']    = __( 'Keine Platte konnte gespeichert werden.', 'lindenweg16' );
			return $leer;
		}

		return array( 'ok' => true, 'plate_ids' => $plate_ids, 'warnings' => $warnings, 'error' => '' );
	}

	/**
	 * Teile anordnen: erst nach dem echten Umriss (RasterPacker), und wenn das
	 * mehr als eine Platte ergibt, zur Gegenprobe mit der konvexen Hülle
	 * (BinPacker). Genommen wird, was weniger Platten braucht; bei Gleichstand
	 * die Rasteranordnung, weil sie Einbuchtungen nutzt.
	 *
	 * @param array $expanded        Teile {key, hull, sil, ...}.
	 * @param float $width_mm        Bettbreite.
	 * @param float $height_mm       Betttiefe.
	 * @param float $margin_mm       Sicherheitsabstand.
	 * @param array $exclusion_zones Sperrflächen.
	 * @return array {bins, errors}
	 */
	public static function arrange( array $expanded, $width_mm, $height_mm, $margin_mm, array $exclusion_zones ) {
		// Viele Teile brauchen mehr als die üblichen 30 s PHP-Laufzeit.
		// Hebt das Limit nur an, wo der Hoster es erlaubt (sonst bleibt es).
		if ( count( $expanded ) > 20 && function_exists( 'set_time_limit' ) ) {
			$limit = (int) ini_get( 'max_execution_time' );
			if ( $limit > 0 && $limit < self::TIME_LIMIT_S ) {
				@set_time_limit( self::TIME_LIMIT_S ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		// Der Packer dreht nur um Z. Der Umriss enthält bereits die gewählte
		// Kippung und damit einen anderen Auflagepunkt. Wer gar keine
		// Drehung will, gibt array( 0 ) zurück.
		$rotations = function_exists( 'apply_filters' ) ? (array) apply_filters( 'lw16_plate_rotations', RasterPacker::DEFAULT_ROTATIONS ) : RasterPacker::DEFAULT_ROTATIONS;
		$rotations = $rotations ? array_values( $rotations ) : RasterPacker::DEFAULT_ROTATIONS;

		$raster = RasterPacker::arrange(
			array_map(
				static function ( $p ) {
					return array( 'key' => $p['key'], 'sil' => $p['sil'] );
				},
				$expanded
			),
			$width_mm,
			$height_mm,
			$margin_mm,
			$rotations,
			$exclusion_zones
		);

		if ( count( $raster['bins'] ) <= 1 && ! $raster['errors'] ) {
			return $raster;
		}

		$convex = BinPacker::arrange(
			array_map(
				static function ( $p ) {
					return array( 'key' => $p['key'], 'hull' => $p['hull'] );
				},
				$expanded
			),
			$width_mm,
			$height_mm,
			$margin_mm,
			$rotations,
			$exclusion_zones,
			self::CONVEX_BUDGET_S,
			self::CONVEX_HARD_S
		);

		// Die Gegenprobe ist zu teuer geworden (viele Teile, fein aufgelöste
		// Hüllen): Die Rasteranordnung steht schon, also gilt sie.
		if ( ! empty( $convex['aborted'] ) ) {
			return $raster;
		}

		if ( count( $convex['errors'] ) < count( $raster['errors'] ) || ( count( $convex['errors'] ) === count( $raster['errors'] ) && count( $convex['bins'] ) < count( $raster['bins'] ) ) ) {
			return $convex;
		}

		return $raster;
	}
}
