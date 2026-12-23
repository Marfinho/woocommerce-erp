<?php
/**
 * Artikelrevisionen: versioniertes Druckprofil.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb;

defined( 'ABSPATH' ) || exit;

/**
 * Lesen und Schreiben der Revisionen.
 */
class RevisionRepository {

	use SanitizesInput;

	/**
	 * Erlaubte Materialien.
	 */
	const MATERIALS = array( 'PETG', 'ASA', 'PLA', 'PETG-CF' );

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_article_revisions';
	}

	/**
	 * Alle Revisionen eines Artikels, neueste zuerst.
	 *
	 * @param int $article_id Artikel.
	 * @return array
	 */
	public static function for_article( $article_id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE article_id = %d ORDER BY id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $article_id
			),
			ARRAY_A
		);
	}

	/**
	 * Eine Revision holen.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function find( $id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Aktive Revisionen aller Artikel – Kontext für die Kalkulation.
	 *
	 * @return array article_id => Revision.
	 */
	public static function active_by_article() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$by_article = array();
		foreach ( (array) $rows as $row ) {
			$by_article[ (int) $row['article_id'] ] = $row;
		}
		return $by_article;
	}

	/**
	 * Für einen Testdruck: Artikel => Revision, die statt der aktiven gilt.
	 *
	 * @var array<int,array>
	 */
	protected static $overrides = array();

	/**
	 * Bis clear_override() gilt für den Artikel diese Revision, auch wenn sie
	 * nicht aktiv ist. So lässt sich eine neue Revision testen, ohne sie vorher
	 * aktiv zu setzen. Nur innerhalb der laufenden Anfrage.
	 *
	 * @param int $article_id  Artikel.
	 * @param int $revision_id Revision dieses Artikels.
	 * @return bool False, wenn die Revision nicht zum Artikel gehört.
	 */
	public static function override_for_article( $article_id, $revision_id ) {
		$revision = self::find( (int) $revision_id );

		if ( ! $revision || (int) $revision['article_id'] !== (int) $article_id ) {
			return false;
		}

		self::$overrides[ (int) $article_id ] = $revision;

		return true;
	}

	/**
	 * Testrevisionen wieder vergessen.
	 */
	public static function clear_override() {
		self::$overrides = array();
	}

	/**
	 * Aktive Revision eines Artikels.
	 *
	 * @param int $article_id Artikel.
	 * @return array|null
	 */
	public static function active_for_article( $article_id ) {
		if ( isset( self::$overrides[ (int) $article_id ] ) ) {
			return self::$overrides[ (int) $article_id ];
		}

		global $wpdb;
		$table = self::table();
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE article_id = %d AND is_active = 1 ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $article_id
			),
			ARRAY_A
		);
	}

	/**
	 * Maßgebliche Revision eines Artikels für die Erfassung.
	 *
	 * Bevorzugt die aktive; solange keine aktiv gesetzt ist, die zuletzt
	 * angelegte. Ohne diesen Rückfall stünde am Anfang jeder Druckjob ohne
	 * Revision da – und damit ohne Bauteilgewicht, ohne Filamentverbrauch und
	 * ohne verwertbare Charge.
	 *
	 * @param int $article_id Artikel.
	 * @return array|null
	 */
	public static function current_for_article( $article_id ) {
		$active = self::active_for_article( $article_id );

		if ( $active ) {
			return $active;
		}

		$revisions = self::for_article( $article_id );

		return $revisions ? $revisions[0] : null;
	}

	/**
	 * Eingaben prüfen.
	 *
	 * @param array    $input Eingaben.
	 * @param int|null $id    Eigene ID bei Bearbeitung.
	 * @return array {data, errors}
	 */
	public static function validate( array $input, $id = null ) {
		global $wpdb;

		$errors     = array();
		$article_id = self::int_or( $input, 'article_id', 0 );
		$article    = $article_id ? ArticleRepository::find( $article_id ) : null;

		if ( ! $article ) {
			$errors[] = __( 'Der Artikel existiert nicht.', 'lindenweg16' );
		} elseif ( in_array( $article['sourcing_type'], array( 'zukauf', 'montage' ), true ) ) {
			$errors[] = __( 'Nur gedruckte Artikel haben ein Druckprofil. Ein Halbzeug entsteht durch Montage, ein Zukaufartikel wird bestellt.', 'lindenweg16' );
		}

		$version = isset( $input['version'] ) ? sanitize_text_field( $input['version'] ) : '';
		if ( '' === $version ) {
			$errors[] = __( 'Eine Versionsbezeichnung ist Pflicht (z. B. v1.0).', 'lindenweg16' );
		} elseif ( $article_id ) {
			$table    = self::table();
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE article_id = %d AND version = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$article_id,
					$version
				),
				ARRAY_A
			);
			if ( $existing && (int) $existing['id'] !== (int) $id ) {
				$errors[] = sprintf(
					/* translators: %s: Version. */
					__( 'Für diesen Artikel gibt es die Version %s bereits.', 'lindenweg16' ),
					$version
				);
			}
		}

		$parts = self::int_or( $input, 'parts_per_plate', 1 );
		if ( $parts < 1 ) {
			$errors[] = __( 'Teile je Platte muss mindestens 1 sein – daraus wird die Druckzeit je Teil gerechnet.', 'lindenweg16' );
		}

		$weight = self::decimal_or( $input, 'weight_g', 0 );
		if ( $weight <= 0 ) {
			$errors[] = __( 'Ein Bauteilgewicht größer als 0 ist Pflicht – daraus kommen die Materialkosten.', 'lindenweg16' );
		}

		$material = isset( $input['material'] ) ? strtoupper( sanitize_text_field( $input['material'] ) ) : 'PETG';
		if ( ! in_array( $material, self::MATERIALS, true ) ) {
			$material = 'PETG';
		}

		// Freitext statt fester Liste: Filamentfarben/-varianten sind zu
		// zahlreich und herstellerspezifisch (z. B. "Weiß", "PLA MATTE
		// Haster Haken") für eine feste Auswahl wie bei MATERIALS. Leer
		// bleibt gültig - dann greift beim Slicen das eine, farblose
		// Profil dieses Materials (siehe SlicingProfileRepository).
		$color = isset( $input['color'] ) ? sanitize_text_field( $input['color'] ) : '';

		$slicer = \Lindenweg16\Modules\Betrieb\Nesting\ProcessSettings::clean_revision( isset( $input['slicer_settings'] ) ? $input['slicer_settings'] : '' );
		$errors = array_merge( $errors, $slicer['errors'] );

		return array(
			'data'   => array(
				'article_id'           => $article_id,
				'version'              => $version,
				'material'             => $material,
				'color'                => $color,
				'nozzle_mm'            => self::decimal( $input, 'nozzle_mm' ),
				'layer_mm'             => self::decimal( $input, 'layer_mm' ),
				'perimeters'           => self::int_or( $input, 'perimeters', 0 ),
				'infill_pct'           => self::decimal( $input, 'infill_pct' ),
				'infill_pattern'       => self::text( $input, 'infill_pattern' ),
				'nozzle_temp'          => self::int_or( $input, 'nozzle_temp', 0 ),
				'bed_temp'             => self::int_or( $input, 'bed_temp', 0 ),
				'cooling_pct'          => self::int_or( $input, 'cooling_pct', 0 ),
				'supports'             => self::flag( $input, 'supports' ),
				'slicer_settings'      => $slicer['json'] ? $slicer['json'] : null,
				'print_quality'        => \Lindenweg16\Modules\Betrieb\Nesting\ProcessSettings::clean_quality( isset( $input['print_quality'] ) ? $input['print_quality'] : '' ),
				'orientation_note'     => isset( $input['orientation_note'] ) ? sanitize_textarea_field( $input['orientation_note'] ) : null,
				'orientation_image_id' => self::int_or( $input, 'orientation_image_id', 0 ) ? self::int_or( $input, 'orientation_image_id', 0 ) : null,
				'parts_per_plate'      => $parts,
				'print_time_plate_h'   => self::decimal_or( $input, 'print_time_plate_h', 0 ),
				'weight_g'             => $weight,
			),
			'errors' => $errors,
		);
	}

	/**
	 * Revision anlegen. Neue Revisionen sind zunächst inaktiv und werden
	 * bewusst aktiv gesetzt.
	 *
	 * @param array $data Geprüfte Daten.
	 * @return int
	 */
	public static function insert( array $data ) {
		global $wpdb;

		$data['is_active']  = 0;
		$data['created_at'] = current_time( 'mysql', true );
		$data['created_by'] = get_current_user_id();

		if ( false === $wpdb->insert( self::table(), $data ) ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		BetriebAudit::record( 'create', 'article_revisions', $id, null, $data );
		return $id;
	}

	/**
	 * Revision ändern.
	 *
	 * @param int    $id     ID.
	 * @param array  $data   Geprüfte Daten.
	 * @param string $reason Begründung.
	 * @return bool
	 */
	public static function update( $id, array $data, $reason = '' ) {
		global $wpdb;

		$before = self::find( $id );
		if ( ! $before ) {
			return false;
		}

		unset( $data['is_active'] );
		$data['updated_at'] = current_time( 'mysql', true );

		if ( false === $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ) ) {
			return false;
		}
		BetriebAudit::record( 'update', 'article_revisions', (int) $id, $before, $data, $reason );
		return true;
	}

	/**
	 * Revision aktiv setzen.
	 *
	 * @param int $id Revision.
	 * @return array {success, reasons}
	 */
	public static function activate( $id ) {
		global $wpdb;

		$revision = self::find( $id );
		if ( ! $revision ) {
			return array(
				'success' => false,
				'reasons' => array( __( 'Revision nicht gefunden.', 'lindenweg16' ) ),
			);
		}

		$table      = self::table();
		$article_id = (int) $revision['article_id'];
		$now        = current_time( 'mysql', true );

		// Bisher aktive Revision ablösen und auf die neue verweisen.
		$previous = self::active_for_article( $article_id );
		if ( $previous && (int) $previous['id'] !== (int) $id ) {
			$wpdb->update(
				$table,
				array(
					'is_active'     => 0,
					'superseded_by' => (int) $id,
					'updated_at'    => $now,
				),
				array( 'id' => (int) $previous['id'] )
			);
			BetriebAudit::record( 'update', 'article_revisions', (int) $previous['id'], $previous, array( 'is_active' => 0, 'superseded_by' => (int) $id ), __( 'Durch neue Revision abgelöst.', 'lindenweg16' ) );
		}

		$data = array(
			'is_active'   => 1,
			'released_at' => $now,
			'released_by' => get_current_user_id(),
			'updated_at'  => $now,
		);

		$wpdb->update( $table, $data, array( 'id' => (int) $id ) );
		BetriebAudit::record(
			'update',
			'article_revisions',
			(int) $id,
			$revision,
			$data,
			__( 'Revision aktiv gesetzt.', 'lindenweg16' )
		);

		return array(
			'success' => true,
			'reasons' => array(),
		);
	}

	/**
	 * Kippwinkel nur speichern, solange dieselbe Projektdatei aktiv ist.
	 *
	 * @param array $revision Aktive Revision, die beim Öffnen geprüft wurde.
	 * @param array $angles   Validierte Kippwinkel [x, y].
	 * @return bool|null Erfolg, Datenbankfehler (false) oder geänderte Revision (null).
	 */
	public static function save_print_tilt( array $revision, array $angles ) {
		global $wpdb;

		$id    = (int) $revision['id'];
		$data  = array( 'print_tilt_x' => $angles[0], 'print_tilt_y' => $angles[1] );
		$where = array( 'id' => $id, 'is_active' => 1, 'model_file' => $revision['model_file'], 'model_kind' => 'modell' );
		$saved = $wpdb->update( self::table(), $data, $where, array( '%f', '%f' ) );

		if ( false === $saved ) {
			return false;
		}

		if ( 0 === $saved ) {
			// Ein wiederholtes Speichern derselben Werte ändert keine Zeile.
			$current = self::find( $id );
			if ( ! $current || (int) $current['is_active'] !== 1 || $current['model_file'] !== $revision['model_file'] || 'modell' !== $current['model_kind'] ) {
				return null;
			}

			return isset( $current['print_tilt_x'], $current['print_tilt_y'] )
				&& (float) $current['print_tilt_x'] === (float) $angles[0]
				&& (float) $current['print_tilt_y'] === (float) $angles[1];
		}

		BetriebAudit::record( 'update', 'article_revisions', $id, $revision, $data, __( 'Druckorientierung gespeichert.', 'lindenweg16' ) );
		return true;
	}

	/**
	 * 3MF-Datei an eine Revision hängen. Eine bereits hinterlegte Datei wird
	 * dabei ersetzt – je Revision gibt es genau eine Geometrie.
	 *
	 * @param int    $id       Revision.
	 * @param string $name     Abgelegter Dateiname.
	 * @param string $original Ursprünglicher Dateiname.
	 * @param string $sha1     Prüfsumme.
	 * @param int    $bytes    Dateigrösse.
	 * @param string $kind     modell oder druckdatei.
	 * @return bool
	 */
	public static function set_model( $id, $name, $original, $sha1, $bytes, $kind = '' ) {
		global $wpdb;

		$before = self::find( $id );
		if ( ! $before ) {
			return false;
		}

		$data = array(
			'model_file'        => (string) $name,
			'model_name'        => (string) $original,
			'model_kind'        => (string) $kind,
			'model_sha1'        => (string) $sha1,
			'model_bytes'       => (int) $bytes,
			'model_uploaded_at' => current_time( 'mysql', true ),
			'print_tilt_x'      => null,
			'print_tilt_y'      => null,
			'updated_at'        => current_time( 'mysql', true ),
		);

		if ( false === $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ) ) {
			return false;
		}

		BetriebAudit::record( 'update', 'article_revisions', (int) $id, $before, $data, __( '3MF hinterlegt.', 'lindenweg16' ) );
		return true;
	}

	/**
	 * Hinterlegte Datei von der Revision lösen.
	 *
	 * @param int $id Revision.
	 * @return string Bisheriger Dateiname, damit der Aufrufer sie löschen kann.
	 */
	public static function clear_model( $id ) {
		global $wpdb;

		$before = self::find( $id );
		if ( ! $before || empty( $before['model_file'] ) ) {
			return '';
		}

		$data = array(
			'model_file'        => null,
			'model_name'        => null,
			'model_kind'        => null,
			'model_sha1'        => null,
			'model_bytes'       => 0,
			'model_uploaded_at' => null,
			'print_tilt_x'      => null,
			'print_tilt_y'      => null,
			'updated_at'        => current_time( 'mysql', true ),
		);

		if ( false === $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ) ) {
			return '';
		}

		BetriebAudit::record( 'update', 'article_revisions', (int) $id, $before, $data, __( '3MF entfernt.', 'lindenweg16' ) );
		return (string) $before['model_file'];
	}
}
