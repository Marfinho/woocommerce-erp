<?php
/**
 * DHL-Sendungsverfolgung: Cron-Abruf, Cache, Zeitleiste im Kundenkonto,
 * Admin-UI für manuelle Tracking-Eingabe und Refresh.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Production;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Assets;

use Lindenweg16\Core\Settings;
use Lindenweg16\Core\Scheduler;

class DhlTracking {

	const API_BASE = 'https://api-eu.dhl.com/track/shipments';

	public function register() {
		add_action( Scheduler::HOOK_DHL_TRACKING, array( $this, 'refresh_all' ) );

		// Mein-Konto: Tracking in der Bestell-Detailansicht und Sendungsseite.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_tracking' ) );
		add_action( 'woocommerce_gzd_shipment_details', array( $this, 'render_tracking_for_shipment' ), 5 );
		add_action( 'woocommerce_gzd_view_shipment', array( $this, 'render_tracking_for_shipment' ), 5 );

		// Tracking-Status in der Bestell-Übersicht (Bestellliste).
		add_filter( 'woocommerce_my_account_my_orders_columns', array( $this, 'add_tracking_column' ) );
		add_action( 'woocommerce_my_account_my_orders_column_lw16-tracking', array( $this, 'render_tracking_column' ) );

		// Frontend-CSS laden.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );

		// Externes DHL-Plugin Tracking-Anzeige im Kundenkonto entfernen.
		add_action( 'wp', array( $this, 'remove_external_dhl_tracking' ) );
		add_action( 'template_redirect', array( $this, 'remove_external_dhl_tracking' ) );
		add_action( 'woocommerce_before_account_orders', array( $this, 'remove_external_dhl_tracking_late' ) );
		add_action( 'woocommerce_order_details_before_order_table', array( $this, 'remove_external_dhl_tracking_late' ) );

		// Externe Tracking-Spalten und Actions in der Bestellliste entfernen.
		add_filter( 'woocommerce_my_account_my_orders_columns', array( $this, 'remove_external_tracking_columns' ), 999 );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'remove_external_tracking_actions' ), 999, 2 );

		// Tracking-Nummer aus DHL-Label-Plugin übernehmen.
		add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_capture_tracking' ), 10, 3 );

		// Admin: Tracking-Metabox in der Bestellung.
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_post_lw16_save_tracking', array( $this, 'handle_save_tracking' ) );
		add_action( 'admin_post_lw16_refresh_tracking', array( $this, 'handle_refresh_tracking' ) );
	}

	public function enqueue_frontend_assets() {
		if ( is_account_page() || is_order_received_page() || $this->is_view_shipment_page() ) {
			wp_enqueue_style( 'lw16-frontend', LW16_PLUGIN_URL . 'assets/css/frontend.css', array(), Assets::version( 'assets/css/frontend.css' ) );
		}
	}

	public function remove_external_dhl_tracking() {
		if ( ! is_account_page() && ! $this->is_view_shipment_page() ) {
			return;
		}
		$this->strip_external_tracking_hooks();
	}

	public function remove_external_dhl_tracking_late() {
		$this->strip_external_tracking_hooks();
	}

	protected function is_view_shipment_page() {
		global $wp;
		if ( isset( $wp->query_vars['view-shipment'] ) ) {
			return true;
		}
		if ( isset( $_SERVER['REQUEST_URI'] ) && strpos( $_SERVER['REQUEST_URI'], 'view-shipment' ) !== false ) {
			return true;
		}
		return false;
	}

	protected function strip_external_tracking_hooks() {
		// DHL for WooCommerce (PR DHL).
		if ( function_exists( 'PR_DHL' ) ) {
			$dhl = PR_DHL();
			if ( is_object( $dhl ) && isset( $dhl->front_end ) ) {
				remove_action( 'woocommerce_order_details_after_order_table', array( $dhl->front_end, 'display_tracking_info' ) );
				remove_action( 'woocommerce_order_details_after_order_table', array( $dhl->front_end, 'add_tracking_info' ) );
				remove_action( 'woocommerce_view_order', array( $dhl->front_end, 'display_tracking_info' ) );
				remove_action( 'woocommerce_view_order', array( $dhl->front_end, 'add_tracking_info' ) );
			}
		}

		$hooks_to_clean = array(
			'woocommerce_order_details_after_order_table',
			'woocommerce_order_details_before_order_table',
			'woocommerce_view_order',
			'woocommerce_after_order_details',
			'woocommerce_order_details_after_order_table_items',
			'woocommerce_order_item_meta_end',
			'woocommerce_email_after_order_table',
			'woocommerce_gzd_shipment_details',
			'woocommerce_gzd_shipment_details_after_table',
			'woocommerce_gzd_view_shipment',
			'woocommerce_gzd_shipments_after_order_table',
		);

		$keywords = array( 'tracking', 'shipment', 'dhl', 'sendungsverfolgung', 'versand' );

		global $wp_filter;
		foreach ( $hooks_to_clean as $tag ) {
			if ( empty( $wp_filter[ $tag ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $tag ]->callbacks as $priority => $hooks ) {
				foreach ( $hooks as $key => $hook ) {
					if ( $this->is_own_callback( $hook['function'] ) ) {
						continue;
					}
					if ( $this->callback_matches_keywords( $hook['function'], $keywords ) ) {
						unset( $wp_filter[ $tag ]->callbacks[ $priority ][ $key ] );
					}
				}
			}
		}

		// Germanized: Shipment-Tabelle auf der Bestelldetailseite ausblenden.
		foreach ( array( 'woocommerce_order_details_after_order_table', 'woocommerce_view_order' ) as $tag ) {
			if ( empty( $wp_filter[ $tag ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $tag ]->callbacks as $priority => $hooks ) {
				foreach ( $hooks as $key => $hook ) {
					if ( $this->is_own_callback( $hook['function'] ) ) {
						continue;
					}
					if ( is_array( $hook['function'] ) && is_object( $hook['function'][0] ) ) {
						$class = strtolower( get_class( $hook['function'][0] ) );
						if ( strpos( $class, 'germanized' ) !== false || strpos( $class, 'gzd' ) !== false ) {
							$method = strtolower( $hook['function'][1] );
							if ( strpos( $method, 'shipment' ) !== false || strpos( $method, 'tracking' ) !== false ) {
								unset( $wp_filter[ $tag ]->callbacks[ $priority ][ $key ] );
							}
						}
					}
				}
			}
		}
	}

	protected function is_own_callback( $function ) {
		if ( is_array( $function ) && is_object( $function[0] ) ) {
			return $function[0] === $this;
		}
		return false;
	}

	protected function callback_matches_keywords( $function, $keywords ) {
		$haystack = '';
		if ( is_array( $function ) && is_object( $function[0] ) ) {
			$haystack = strtolower( get_class( $function[0] ) . $function[1] );
		} elseif ( is_array( $function ) && is_string( $function[0] ) ) {
			$haystack = strtolower( $function[0] . $function[1] );
		} elseif ( is_string( $function ) ) {
			$haystack = strtolower( $function );
		}
		if ( ! $haystack ) {
			return false;
		}
		foreach ( $keywords as $kw ) {
			if ( strpos( $haystack, $kw ) !== false ) {
				return true;
			}
		}
		return false;
	}


	public function remove_external_tracking_actions( $actions, $order ) {
		$external_keys = array( 'shipment', 'tracking', 'dhl', 'sendungsverfolgung', 'view-shipment' );
		foreach ( $actions as $key => $action ) {
			foreach ( $external_keys as $kw ) {
				if ( stripos( $key, $kw ) !== false ) {
					unset( $actions[ $key ] );
					break;
				}
				if ( isset( $action['url'] ) && stripos( $action['url'], 'view-shipment' ) !== false ) {
					unset( $actions[ $key ] );
					break;
				}
			}
		}
		return $actions;
	}

	public function remove_external_tracking_columns( $columns ) {
		$external_keys = array( 'shipment', 'tracking', 'dhl', 'sendungsverfolgung' );
		foreach ( $columns as $key => $label ) {
			if ( 'lw16-tracking' === $key ) {
				continue;
			}
			foreach ( $external_keys as $kw ) {
				if ( stripos( $key, $kw ) !== false ) {
					unset( $columns[ $key ] );
					break;
				}
			}
		}
		return $columns;
	}

	public function add_tracking_column( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order-status' === $key ) {
				$new['lw16-tracking'] = __( 'Versand', 'lindenweg16' );
			}
		}
		return $new;
	}

	public function render_tracking_column( $order ) {
		$rows = self::rows_for_order( $order->get_id() );
		if ( ! $rows ) {
			echo '<span style="color:#8c8f94">—</span>';
			return;
		}
		// Wie bisher zählt der Status selbst, auch ohne Verlauf; mehrere
		// Pakete: so weit wie das langsamste.
		$step = 4;
		foreach ( $rows as $row ) {
			$step = min( $step, self::step_for( $row->aktueller_status ?: '', isset( $row->status_code ) ? $row->status_code : '' ) );
		}
		$labels = array( '', __( 'Versendet', 'lindenweg16' ), __( 'Unterwegs', 'lindenweg16' ), __( 'In Zustellung', 'lindenweg16' ), __( 'Zugestellt', 'lindenweg16' ) );
		$colors = array( '', '#2271b1', '#ffb900', '#00a32a', '#00a32a' );
		$label  = $labels[ $step ] ?? $labels[1];
		$color  = $colors[ $step ] ?? $colors[1];
		if ( count( $rows ) > 1 ) {
			/* translators: %d: Anzahl Pakete. */
			$label .= ' ' . sprintf( __( '(%d Pakete)', 'lindenweg16' ), count( $rows ) );
		}
		$url    = $order->get_view_order_url();
		printf( '<a href="%s" style="color:%s;font-weight:600;text-decoration:none">%s</a>', esc_url( $url ), esc_attr( $color ), esc_html( $label ) );
	}

	/**
	 * Hoechstzahl Sendungen je Cron-Lauf, siehe refresh_all().
	 */
	const MAX_REFRESH_PER_RUN = 50;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lw16_tracking_cache';
	}

	/**
	 * Alle Sendungen einer Bestellung, älteste zuerst.
	 *
	 * Seit DB_VERSION 66 hat jede Sendungsnummer ihre eigene Zeile – eine
	 * Bestellung mit zwei Paketen hat zwei. Die erste ist die „Hauptsendung“
	 * für Stellen, die nur eine Nummer zeigen können.
	 *
	 * @param int $order_id Bestellung.
	 * @return object[]
	 */
	public static function rows_for_order( $order_id ) {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id ASC', (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Erste (Haupt-)Sendung einer Bestellung.
	 *
	 * @param int $order_id Bestellung.
	 * @return object|null
	 */
	public static function primary_row( $order_id ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id ASC LIMIT 1', (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Sendungsnummer zur Bestellung aufnehmen, falls sie noch fehlt.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $nummer   Sendungsnummer.
	 * @return bool Neu angelegt?
	 */
	public static function add_number( $order_id, $nummer ) {
		global $wpdb;

		$nummer = trim( (string) $nummer );

		if ( '' === $nummer || (int) $order_id <= 0 ) {
			return false;
		}

		$vorhanden = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE order_id = %d AND tracking_nummer = %s', (int) $order_id, $nummer ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $vorhanden ) {
			return false;
		}

		return (bool) $wpdb->insert(
			self::table(),
			array(
				'order_id'         => (int) $order_id,
				'tracking_nummer'  => $nummer,
				'aktueller_status' => '',
				'status_code'      => null,
				'events'           => wp_json_encode( array() ),
				'letzter_abruf'    => null,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Sendungsnummer aus der Verfolgung der Bestellung nehmen.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $nummer   Sendungsnummer.
	 */
	public static function remove_number( $order_id, $nummer ) {
		global $wpdb;

		$wpdb->delete( self::table(), array( 'order_id' => (int) $order_id, 'tracking_nummer' => (string) $nummer ), array( '%d', '%s' ) );
	}

	/**
	 * Nummer einer Sendung ändern oder (leer) die Sendung entfernen.
	 *
	 * Eine geänderte Nummer ist ein anderes Paket: Status und Verlauf der
	 * alten gehören nicht dazu. Steht die neue Nummer schon bei der
	 * Bestellung, wird die Zeile entfernt statt verdoppelt.
	 *
	 * @param int    $order_id Bestellung.
	 * @param int    $row_id   Zeile im Cache.
	 * @param string $nummer   Neue Nummer; leer entfernt.
	 */
	public static function change_number( $order_id, $row_id, $nummer ) {
		global $wpdb;

		$nummer = trim( (string) $nummer );
		$row    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d AND order_id = %d', (int) $row_id, (int) $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $row || $row->tracking_nummer === $nummer ) {
			return;
		}

		$doppelt = '' !== $nummer && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE order_id = %d AND tracking_nummer = %s', (int) $order_id, $nummer ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( '' === $nummer || $doppelt ) {
			$wpdb->delete( self::table(), array( 'id' => (int) $row->id ), array( '%d' ) );
			return;
		}

		$wpdb->update(
			self::table(),
			array(
				'tracking_nummer'               => $nummer,
				'aktueller_status'              => '',
				'status_code'                   => null,
				'voraussichtliches_lieferdatum' => null,
				'events'                        => wp_json_encode( array() ),
				'letzter_abruf'                 => null,
			),
			array( 'id' => (int) $row->id )
		);
	}

	/**
	 * Welche Nummern eine Bestellung nach einem Label-Abgleich verfolgt –
	 * reine Logik.
	 *
	 * Alle gültigen Labels kommen dazu; Nummern stornierter Labels gehen.
	 * Von Hand oder aus einem anderen Plugin eingetragene Nummern bleiben,
	 * sie können ein Paket sein, das nicht über dieses Plugin frankiert wurde.
	 *
	 * @param string[] $vorhanden  Nummern im Cache.
	 * @param string[] $aktiv      Nummern gültiger Labels.
	 * @param string[] $storniert  Nummern stornierter Labels.
	 * @return array{add: string[], remove: string[]}
	 */
	public static function plan_sync( array $vorhanden, array $aktiv, array $storniert ) {
		$clean = function ( array $l ) {
			return array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $l ) ), 'strlen' ) ) );
		};

		$vorhanden = $clean( $vorhanden );
		$aktiv     = $clean( $aktiv );
		$storniert = array_diff( $clean( $storniert ), $aktiv );

		return array(
			'add'    => array_values( array_diff( $aktiv, $vorhanden ) ),
			'remove' => array_values( array_intersect( $vorhanden, $storniert ) ),
		);
	}

	/**
	 * Gesamtstufe mehrerer Pakete: so weit wie das langsamste – reine Logik.
	 *
	 * Erst wenn alle Pakete zugestellt sind, ist die Bestellung zugestellt.
	 * Ein Paket ohne Verlauf zählt als „Versendet“.
	 *
	 * @param array $pakete Je Paket [status, hat_ereignisse, statusklasse].
	 * @return int 1–4.
	 */
	public static function combined_step( array $pakete ) {
		$min = 4;

		foreach ( $pakete as $p ) {
			$step = ! empty( $p[1] ) ? self::step_for( (string) $p[0], isset( $p[2] ) ? (string) $p[2] : '' ) : 1;
			$min  = min( $min, $step );
		}

		return $pakete ? $min : 1;
	}

	/**
	 * Tracking-Metabox auf der WooCommerce-Bestellseite.
	 */
	public function add_meta_box() {
		$screen = function_exists( 'wc_get_container' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box(
			'lw16_tracking',
			__( 'DHL Sendungsverfolgung', 'lindenweg16' ),
			array( $this, 'render_meta_box' ),
			$screen,
			'side',
			'default'
		);
		// Fallback für Classic Editor.
		add_meta_box(
			'lw16_tracking',
			__( 'DHL Sendungsverfolgung', 'lindenweg16' ),
			array( $this, 'render_meta_box' ),
			'shop_order',
			'side',
			'default'
		);
	}

	/**
	 * Tracking-Metabox rendern.
	 *
	 * @param \WP_Post|object $post_or_order Post oder Order-Objekt.
	 */
	public function render_meta_box( $post_or_order ) {
		$order_id = method_exists( $post_or_order, 'get_id' ) ? $post_or_order->get_id() : $post_or_order->ID;
		$order    = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$rows = self::rows_for_order( $order_id );
		$extern = $rows ? '' : self::extract_tracking_number( $order );
		$refresh = wp_nonce_url( admin_url( 'admin-post.php?action=lw16_refresh_tracking&order_id=' . $order_id ), 'lw16_refresh_tracking_' . $order_id );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="lw16_save_tracking">
			<input type="hidden" name="order_id" value="<?php echo (int) $order_id; ?>">
			<input type="hidden" name="mehrere" value="1">
			<?php wp_nonce_field( 'lw16_save_tracking_' . $order_id ); ?>

			<?php foreach ( $rows as $i => $row ) : ?>
				<div class="lw16-tracking-paket" style="margin-bottom:10px;padding-bottom:8px;border-bottom:1px solid #f0f0f1">
					<label for="lw16_tracking_nr_<?php echo (int) $row->id; ?>"><strong>
						<?php
						echo esc_html(
							count( $rows ) > 1
								/* translators: 1: Nummer des Pakets, 2: Anzahl Pakete. */
								? sprintf( __( 'Paket %1$d von %2$d:', 'lindenweg16' ), $i + 1, count( $rows ) )
								: __( 'Tracking-Nummer:', 'lindenweg16' )
						);
						?>
					</strong></label><br>
					<input type="text" id="lw16_tracking_nr_<?php echo (int) $row->id; ?>" name="nummern[<?php echo (int) $row->id; ?>]" value="<?php echo esc_attr( $row->tracking_nummer ); ?>" class="widefat">
					<?php if ( $row->aktueller_status ) : ?>
						<br><strong><?php esc_html_e( 'Status:', 'lindenweg16' ); ?></strong> <?php echo esc_html( self::status_text( $row->aktueller_status, isset( $row->status_code ) ? $row->status_code : '' ) ); ?>
					<?php endif; ?>
					<?php if ( $row->voraussichtliches_lieferdatum ) : ?>
						<br><strong><?php esc_html_e( 'Voraussichtlich:', 'lindenweg16' ); ?></strong> <?php echo esc_html( date_i18n( 'd.m.Y', strtotime( $row->voraussichtliches_lieferdatum ) ) ); ?>
					<?php endif; ?>
					<?php if ( $row->letzter_abruf ) : ?>
						<br><span class="description"><?php echo esc_html( sprintf( __( 'Letzter Abruf: %s', 'lindenweg16' ), date_i18n( 'd.m.Y H:i', strtotime( $row->letzter_abruf ) ) ) ); ?></span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>

			<p>
				<label for="lw16_tracking_neu"><strong><?php echo esc_html( $rows ? __( 'Weiteres Paket:', 'lindenweg16' ) : __( 'Tracking-Nummer:', 'lindenweg16' ) ); ?></strong></label><br>
				<input type="text" id="lw16_tracking_neu" name="neu" value="<?php echo esc_attr( $extern ); ?>" class="widefat" placeholder="<?php esc_attr_e( 'z. B. 00340434161094042557', 'lindenweg16' ); ?>">
			</p>
			<?php if ( $rows ) : ?>
				<p class="description"><?php esc_html_e( 'Eine Nummer leeren und speichern nimmt das Paket aus der Verfolgung.', 'lindenweg16' ); ?></p>
			<?php endif; ?>

			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Tracking speichern', 'lindenweg16' ); ?></button>
				<?php if ( $rows ) : ?>
					<a class="button" href="<?php echo esc_url( $refresh ); ?>"><?php echo esc_html( count( $rows ) > 1 ? __( 'Alle jetzt abrufen', 'lindenweg16' ) : __( 'Jetzt abrufen', 'lindenweg16' ) ); ?></a>
				<?php endif; ?>
			</p>

			<?php if ( ! Settings::get( 'dhl_tracking_api_key' ) ) : ?>
				<p class="description" style="color:#dc3232">
					<?php echo wp_kses_post( sprintf(
						__( 'Kein DHL API-Key hinterlegt. <a href="%s">Einstellungen &rarr;</a>', 'lindenweg16' ),
						admin_url( 'admin.php?page=lw16-betrieb-einstellungen&view=plugin' )
					) ); ?>
				</p>
			<?php elseif ( (int) Settings::get( 'dhl_tracking_sandbox', 1 ) === 1 ) : ?>
				<p class="description" style="color:#ffb900">
					<?php esc_html_e( 'Sandbox-Modus aktiv — keine Live-Daten.', 'lindenweg16' ); ?>
				</p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Wohin nach dem Speichern oder Abrufen?
	 *
	 * Normalerweise zurück zur Bestellung. Kommt der Klick aus der
	 * Versandliste im Betrieb, gehört er auch dorthin zurück – sonst
	 * reisst jede eingetippte Sendungsnummer den Packer aus seiner Liste
	 * und er sucht sich die nächste Zeile neu.
	 *
	 * @param int $order_id Bestellung.
	 * @return string
	 */
	protected function after_action_url( $order_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- die Handler pruefen den Nonce vorher.
		$wunsch = isset( $_REQUEST['zurueck'] ) ? sanitize_key( wp_unslash( $_REQUEST['zurueck'] ) ) : '';

		if ( 'versand' === $wunsch ) {
			return admin_url( 'admin.php?page=lw16-betrieb-versand' );
		}

		if ( 'versandmonitor' === $wunsch ) {
			return admin_url( 'admin.php?page=lw16-betrieb-versandmonitor' );
		}

		if ( function_exists( 'wc_get_container' ) ) {
			return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . (int) $order_id );
		}

		return admin_url( 'post.php?post=' . (int) $order_id . '&action=edit' );
	}

	/**
	 * Tracking-Nummer manuell speichern.
	 */
	public function handle_save_tracking() {
		if ( ! current_user_can( 'lw16_mod_produktion' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) );
		}
		$order_id = (int) ( $_POST['order_id'] ?? 0 );
		check_admin_referer( 'lw16_save_tracking_' . $order_id );

		// Metabox: jede Sendung ein Feld, dazu eins für ein weiteres Paket.
		if ( ! empty( $_POST['mehrere'] ) ) {
			$nummern = isset( $_POST['nummern'] ) && is_array( $_POST['nummern'] ) ? wp_unslash( $_POST['nummern'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unten je Feld bereinigt.
			foreach ( $nummern as $row_id => $nummer ) {
				self::change_number( $order_id, (int) $row_id, sanitize_text_field( (string) $nummer ) );
			}
			self::add_number( $order_id, sanitize_text_field( wp_unslash( $_POST['neu'] ?? '' ) ) );
		} else {
			// Ein einzelnes Feld (Versandliste im Betrieb): die Hauptsendung.
			$tracking = sanitize_text_field( wp_unslash( $_POST['tracking_nummer'] ?? '' ) );
			$primary  = self::primary_row( $order_id );

			if ( $primary ) {
				self::change_number( $order_id, (int) $primary->id, $tracking );
			} else {
				self::add_number( $order_id, $tracking );
			}
		}

		wp_safe_redirect( $this->after_action_url( $order_id ) );
		exit;
	}

	/**
	 * Tracking manuell sofort abrufen.
	 */
	public function handle_refresh_tracking() {
		if ( ! current_user_can( 'lw16_mod_produktion' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) );
		}
		$order_id = (int) ( $_GET['order_id'] ?? 0 );
		check_admin_referer( 'lw16_refresh_tracking_' . $order_id );

		$api_key = (string) Settings::get( 'dhl_tracking_api_key', '' );
		if ( ! $api_key ) {
			wp_die( esc_html__( 'Kein DHL API-Key hinterlegt.', 'lindenweg16' ) );
		}

		// Mit ?nummer= nur dieses Paket, sonst alle Pakete der Bestellung
		// (höchstens so viele wie ein Cron-Lauf, jedes ein eigener Aufruf).
		$nur = isset( $_GET['nummer'] ) ? sanitize_text_field( wp_unslash( $_GET['nummer'] ) ) : '';
		foreach ( array_slice( self::rows_for_order( $order_id ), 0, self::MAX_REFRESH_PER_RUN ) as $row ) {
			if ( '' === $nur || $nur === $row->tracking_nummer ) {
				$this->refresh_one( $row, $api_key );
			}
		}

		wp_safe_redirect( $this->after_action_url( $order_id ) );
		exit;
	}

	/**
	 * Tracking-Nummer aus verbreiteten DHL-Plugin-Metafeldern lesen.
	 */
	public static function extract_tracking_number( $order ) {
		$keys = array(
			'_dhl_tracking_number',
			'_pr_shipment_dhl_label_tracking',
			'_shipment_tracking_number',
			'_tracking_number',
			'_wc_shipment_tracking_items',
		);

		foreach ( $keys as $key ) {
			$val = $order->get_meta( $key );

			if ( $val ) {
				$number = self::flatten_tracking_meta( $val );

				if ( '' !== $number ) {
					return $number;
				}
			}
		}

		// Germanized Shipments fuehrt die Sendungsnummer nicht an der
		// Bestellung, sondern an der Sendung. Ohne diese Abfrage entfernt das
		// Plugin die Anzeige von Germanized und stellt nichts an ihre Stelle -
		// der Kunde saehe dann gar nichts mehr.
		if ( function_exists( 'wc_gzd_get_shipments_by_order' ) ) {
			foreach ( (array) wc_gzd_get_shipments_by_order( $order->get_id() ) as $shipment ) {
				if ( is_object( $shipment ) && method_exists( $shipment, 'get_tracking_id' ) ) {
					$id = (string) $shipment->get_tracking_id();

					if ( '' !== $id ) {
						return $id;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Sendungsnummer aus einem beliebig verschachtelten Metawert holen.
	 *
	 * Die Versandplugins legen ihre Nummern sehr verschieden ab: als
	 * Zeichenkette, als Liste, als Liste von Datensaetzen. Ein reset() auf die
	 * aeussere Ebene liefert dann ein Array statt einer Nummer.
	 *
	 * Reine Zeichenkettenlogik, damit sie pruefbar bleibt.
	 *
	 * @param mixed $value Metawert.
	 * @return string
	 */
	public static function flatten_tracking_meta( $value ) {
		if ( is_string( $value ) || is_numeric( $value ) ) {
			return trim( (string) $value );
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		// Bevorzugt benannte Felder, sonst der erste brauchbare Wert.
		foreach ( array( 'tracking_number', 'tracking_id', 'number', 'id' ) as $key ) {
			if ( isset( $value[ $key ] ) ) {
				$found = self::flatten_tracking_meta( $value[ $key ] );

				if ( '' !== $found ) {
					return $found;
				}
			}
		}

		foreach ( $value as $entry ) {
			$found = self::flatten_tracking_meta( $entry );

			if ( '' !== $found ) {
				return $found;
			}
		}

		return '';
	}

	/**
	 * Nach Statuswechsel Tracking-Nummer automatisch erfassen.
	 */
	public function maybe_capture_tracking( $order_id, $from, $to ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$tracking = self::extract_tracking_number( $order );
		if ( ! $tracking ) {
			return;
		}

		// Nur, wenn die Bestellung noch gar keine Sendung hat: Die Nummer aus
		// einem fremden Plugin kann die eines längst stornierten Labels sein
		// und wäre sonst ein Phantom-Paket neben den echten.
		if ( ! self::primary_row( $order_id ) ) {
			self::add_number( $order_id, $tracking );
		}
	}

	/**
	 * Cron: alle noch nicht zugestellten Sendungen aktualisieren.
	 */
	public function refresh_all() {
		global $wpdb;
		$api_key = (string) Settings::get( 'dhl_tracking_api_key', '' );
		if ( ! $api_key ) {
			return;
		}

		// Begrenzt je Lauf: Jede Sendung ist ein eigener HTTP-Aufruf mit bis
		// zu 15 Sekunden Wartezeit. Ohne Obergrenze lief dieser Cron-Job bei
		// vielen offenen Sendungen (auch verlorene, nie als zugestellt
		// gemeldete) unbegrenzt lange und blockierte den Action Scheduler.
		// Die am laengsten nicht abgefragten Sendungen kommen zuerst dran,
		// der Rest beim naechsten Lauf (alle drei Stunden).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM " . self::table() . " WHERE ( status_code IS NULL OR status_code <> 'delivered' ) AND ( aktueller_status IS NULL OR aktueller_status NOT IN ('zugestellt', 'delivered') ) ORDER BY letzter_abruf IS NULL DESC, letzter_abruf ASC LIMIT %d", // phpcs:ignore
				self::MAX_REFRESH_PER_RUN
			)
		);

		foreach ( $rows as $row ) {
			$this->refresh_one( $row, $api_key );
		}
	}

	/**
	 * Eine Sendung abfragen und den Cache aktualisieren.
	 */
	protected function refresh_one( $row, $api_key ) {
		global $wpdb;

		$url = add_query_arg(
			array( 'trackingNumber' => rawurlencode( $row->tracking_nummer ) ),
			self::API_BASE
		);
		$args = array(
			'timeout' => 15,
			'headers' => array(
				'DHL-API-Key' => $api_key,
				'Accept'      => 'application/json',
			),
		);
		if ( (int) Settings::get( 'dhl_tracking_sandbox', 1 ) === 1 ) {
			$args['headers']['DHL-Test-Mode'] = 'true';
		}

		$response = wp_remote_get( $url, $args );

		$update_data = array( 'letzter_abruf' => current_time( 'mysql' ) );

		if ( is_wp_error( $response ) ) {
			$update_data['aktueller_status'] = __( 'Fehler: ', 'lindenweg16' ) . $response->get_error_message();
			$update_data['status_code']      = null;
			$wpdb->update( self::table(), $update_data, array( 'id' => $row->id ) );
			return;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$body_raw = wp_remote_retrieve_body( $response );
			$err      = json_decode( $body_raw, true );
			$err_msg  = isset( $err['detail'] ) ? $err['detail'] : ( isset( $err['title'] ) ? $err['title'] : 'HTTP ' . $code );
			$update_data['aktueller_status'] = __( 'API-Fehler: ', 'lindenweg16' ) . $err_msg;
			$update_data['status_code']      = null;
			$wpdb->update( self::table(), $update_data, array( 'id' => $row->id ) );
			return;
		}

		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$parsed = self::parse_response( $body );

		$update_data['aktueller_status']              = $parsed['status'];
		$update_data['status_code']                   = '' !== $parsed['code'] ? substr( $parsed['code'], 0, 20 ) : null;
		$update_data['voraussichtliches_lieferdatum'] = $parsed['lieferdatum'];
		$update_data['events']                        = wp_json_encode( $parsed['events'] );

		$wpdb->update( self::table(), $update_data, array( 'id' => $row->id ) );
	}

	/**
	 * DHL-Antwort in einheitliches Format übersetzen.
	 */
	public static function parse_response( $body ) {
		$out = array( 'status' => '', 'code' => '', 'lieferdatum' => null, 'events' => array() );
		if ( empty( $body['shipments'][0] ) ) {
			return $out;
		}
		$shipment = $body['shipments'][0];
		$status   = isset( $shipment['status'] ) && is_array( $shipment['status'] ) ? $shipment['status'] : array();

		// Statusklasse der DHL (pre-transit, transit, delivered, failure, unknown):
		// verlässlich, auch wenn der Text nur ein Kürzel ist.
		$out['code'] = isset( $status['statusCode'] ) ? strtolower( trim( (string) $status['statusCode'] ) ) : '';

		// Lesbarer Text statt eines Kürzels wie „AE“.
		$out['status'] = self::readable_from( $status );
		if ( '' === $out['status'] && 'delivered' === $out['code'] ) {
			$out['status'] = 'zugestellt';
		}

		if ( ! empty( $shipment['estimatedTimeOfDelivery'] ) ) {
			$out['lieferdatum'] = gmdate( 'Y-m-d', strtotime( $shipment['estimatedTimeOfDelivery'] ) );
		}

		if ( ! empty( $shipment['events'] ) && is_array( $shipment['events'] ) ) {
			foreach ( $shipment['events'] as $ev ) {
				if ( ! is_array( $ev ) ) {
					continue;
				}
				$roh             = isset( $ev['status'] ) && is_scalar( $ev['status'] ) ? trim( (string) $ev['status'] ) : '';
				$out['events'][] = array(
					'status'      => self::readable_from( $ev ),
					'kuerzel'     => self::is_code( $roh ) ? $roh : '',
					'code'        => isset( $ev['statusCode'] ) && is_scalar( $ev['statusCode'] ) ? strtolower( trim( (string) $ev['statusCode'] ) ) : '',
					'ort'         => isset( $ev['location']['address']['addressLocality'] ) ? (string) $ev['location']['address']['addressLocality'] : '',
					'zeitstempel' => isset( $ev['timestamp'] ) ? (string) $ev['timestamp'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Ist der Text nur ein Kürzel der DHL (z. B. „AE“, „VA“, „ES“)?
	 *
	 * @param string|null $text Text.
	 * @return bool
	 */
	public static function is_code( $text ) {
		return 1 === preg_match( '/^[A-Z0-9]{1,5}$/', trim( (string) $text ) );
	}

	/**
	 * Lesbarster Text eines Status- oder Ereignis-Objekts der DHL.
	 *
	 * Reihenfolge: description, status, remark – der erste, der kein bloßes
	 * Kürzel ist. Bleibt nur ein Kürzel, kommt es zurück (die Anzeige
	 * übersetzt es dann über die Statusklasse).
	 *
	 * @param array $obj Objekt aus der Antwort.
	 * @return string Höchstens 100 Zeichen (Spaltenbreite).
	 */
	public static function readable_from( array $obj ) {
		$kuerzel = '';

		foreach ( array( 'description', 'status', 'remark' ) as $feld ) {
			if ( ! isset( $obj[ $feld ] ) || ! is_scalar( $obj[ $feld ] ) ) {
				continue;
			}
			$text = trim( preg_replace( '/\s+/', ' ', (string) $obj[ $feld ] ) );
			if ( '' === $text ) {
				continue;
			}
			if ( self::is_code( $text ) ) {
				$kuerzel = '' === $kuerzel ? $text : $kuerzel;
				continue;
			}
			return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 100 ) : substr( $text, 0, 100 );
		}

		return $kuerzel;
	}

	/**
	 * Deutscher Text je Statusklasse der DHL.
	 *
	 * @return array statusCode => Text.
	 */
	public static function code_labels() {
		return array(
			'pre-transit' => __( 'Sendungsdaten an DHL übermittelt', 'lindenweg16' ),
			'transit'     => __( 'Unterwegs', 'lindenweg16' ),
			'delivered'   => __( 'Zugestellt', 'lindenweg16' ),
			'failure'     => __( 'Problem bei der Zustellung', 'lindenweg16' ),
			'unknown'     => __( 'Status unbekannt', 'lindenweg16' ),
		);
	}

	/**
	 * Gespeicherten Status lesbar machen – reine Logik.
	 *
	 * Fehlermeldungen und Klartext bleiben, „zugestellt“ wird „Zugestellt“, ein
	 * Kürzel wird über die Statusklasse übersetzt. Ohne Statusklasse (ältere
	 * Daten) bleibt „Statusmeldung der DHL“; das Kürzel steht dann getrennt
	 * in „kuerzel“, damit das Backend es zeigen kann.
	 *
	 * @param string|null $text Gespeicherter Status.
	 * @param string|null $code Statusklasse (statusCode), falls bekannt.
	 * @return array{text: string, kuerzel: string}
	 */
	public static function status_label( $text, $code = '' ) {
		$text   = trim( (string) $text );
		$code   = strtolower( trim( (string) $code ) );
		$labels = self::code_labels();

		if ( '' === $text ) {
			return array( 'text' => isset( $labels[ $code ] ) ? $labels[ $code ] : '', 'kuerzel' => '' );
		}

		if ( in_array( strtolower( $text ), array( 'zugestellt', 'delivered' ), true ) ) {
			return array( 'text' => $labels['delivered'], 'kuerzel' => '' );
		}

		if ( ! self::is_code( $text ) ) {
			return array( 'text' => $text, 'kuerzel' => '' );
		}

		return array(
			'text'    => isset( $labels[ $code ] ) ? $labels[ $code ] : __( 'Statusmeldung der DHL', 'lindenweg16' ),
			'kuerzel' => $text,
		);
	}

	/**
	 * Lesbarer Status fürs Backend: Text, das DHL-Kürzel klein dahinter.
	 *
	 * @param string|null $text Gespeicherter Status.
	 * @param string|null $code Statusklasse.
	 * @return string Unescaped.
	 */
	public static function status_text( $text, $code = '' ) {
		$l = self::status_label( $text, $code );

		return '' !== $l['kuerzel'] ? $l['text'] . ' (' . $l['kuerzel'] . ')' : $l['text'];
	}

	/**
	 * Lesbarer Text eines gespeicherten Ereignisses für Kunden – reine Logik.
	 *
	 * Ältere Einträge haben nur das Kürzel in „status“; neuere den Text und
	 * das Kürzel getrennt. Kunden sehen nie ein bloßes Kürzel.
	 *
	 * @param array $ev Ereignis aus dem Cache.
	 * @return string Unescaped.
	 */
	public static function event_label( array $ev ) {
		$l = self::status_label(
			isset( $ev['status'] ) && is_scalar( $ev['status'] ) ? (string) $ev['status'] : '',
			isset( $ev['code'] ) && is_scalar( $ev['code'] ) ? (string) $ev['code'] : ''
		);

		return $l['text'];
	}

	/**
	 * Stufe 1–4 aus Statusklasse, sonst aus dem Text – reine Logik.
	 *
	 * @param string|null $text Status.
	 * @param string|null $code Statusklasse.
	 * @return int
	 */
	public static function step_for( $text, $code = '' ) {
		switch ( strtolower( trim( (string) $code ) ) ) {
			case 'delivered':
				return 4;
			case 'pre-transit':
				return 1;
			case 'transit':
				// Der Text kann genauer sein („in Zustellung“), nie aber hinter „Unterwegs“ zurück.
				return max( 2, min( 3, self::status_step( (string) $text ) ) );
			case 'failure':
				return 2;
		}

		return self::status_step( (string) $text );
	}

	/**
	 * Versandstatus-Stufe aus dem aktuellen Status ableiten (0–4).
	 */
	/**
	 * Fortschritt allein aus dem Bestellstatus – reine Logik.
	 *
	 * Solange keine Sendungsnummer vorliegt, ist der Bestellstatus die einzige
	 * ehrliche Auskunft, die sich dem Kunden geben lässt.
	 *
	 * @param object $order Bestellung.
	 * @return int|null Null, wenn keine Anzeige sinnvoll ist.
	 */
	public static function order_step( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_status' ) ) {
			return null;
		}

		return self::step_for_order_status( (string) $order->get_status() );
	}

	/**
	 * Zuordnung Bestellstatus zu Fortschrittsstufe – ohne WooCommerce.
	 *
	 * @param string $status Bestellstatus, mit oder ohne Präfix wc-.
	 * @return int|null Null bedeutet: gar nichts anzeigen.
	 */
	public static function step_for_order_status( $status ) {
		$status = strtolower( trim( (string) $status ) );
		$status = preg_replace( '/^wc-/', '', $status );

		// Bezahlt und in Arbeit: Stufe „Bestellt".
		if ( in_array( $status, array( 'processing', 'kommissioniert', 'on-hold' ), true ) ) {
			return 0;
		}

		// In diesem Shop heißt „abgeschlossen" versendet.
		if ( 'completed' === $status ) {
			return 1;
		}

		// Alles andere – unbezahlt, storniert, erstattet, fehlgeschlagen –
		// bekommt keine Fortschrittsanzeige. Ein Fortschrittsbalken über einer
		// stornierten Bestellung wäre Hohn.
		return null;
	}

	protected static function status_step( $status ) {
		$s = strtolower( $status );
		if ( in_array( $s, array( 'zugestellt', 'delivered' ), true ) ) {
			return 4;
		}
		if ( false !== strpos( $s, 'zustellung' ) || false !== strpos( $s, 'delivery' ) || false !== strpos( $s, 'out for' ) ) {
			return 3;
		}
		if ( false !== strpos( $s, 'transit' ) || false !== strpos( $s, 'transport' ) || false !== strpos( $s, 'sort' ) || false !== strpos( $s, 'hub' ) || false !== strpos( $s, 'center' ) ) {
			return 2;
		}
		if ( false !== strpos( $s, 'angenommen' ) || false !== strpos( $s, 'picked' ) || false !== strpos( $s, 'shipment' ) || false !== strpos( $s, 'electronic' ) ) {
			return 1;
		}
		return 1;
	}

	/**
	 * Tracking auf der Germanized view-shipment Seite.
	 */
	public function render_tracking_for_shipment( $shipment = null ) {
		$this->strip_external_tracking_hooks();

		$order_id = 0;
		if ( is_object( $shipment ) && method_exists( $shipment, 'get_order_id' ) ) {
			$order_id = $shipment->get_order_id();
		} elseif ( is_object( $shipment ) && method_exists( $shipment, 'get_order' ) ) {
			$parent = $shipment->get_order();
			$order_id = $parent ? $parent->get_id() : 0;
		}

		if ( ! $order_id ) {
			global $wp;
			if ( isset( $wp->query_vars['view-shipment'] ) ) {
				$shipment_id = absint( $wp->query_vars['view-shipment'] );
				if ( $shipment_id && function_exists( 'wc_gzd_get_shipment' ) ) {
					$s = wc_gzd_get_shipment( $shipment_id );
					if ( $s ) {
						$order_id = $s->get_order_id();
					}
				}
			}
		}

		if ( ! $order_id ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$this->render_tracking( $order );
	}

	/**
	 * Sendungsverfolgung im Kundenkonto – Amazon/Temu-Style.
	 */
	/**
	 * Ereignisliste eines Pakets (Zeitleiste), neueste oben wie von der DHL geliefert.
	 *
	 * @param array $events Ereignisse.
	 */
	protected function render_event_list( array $events ) {
		?>
		<div class="lw16-tp-events">
			<?php foreach ( array_values( $events ) as $i => $ev ) : ?>
				<?php
				if ( ! is_array( $ev ) ) {
					continue;
				}
				?>
				<div class="lw16-tp-event <?php echo 0 === $i ? 'lw16-tp-event-latest' : ''; ?>">
					<div class="lw16-tp-event-dot"></div>
					<div class="lw16-tp-event-content">
						<div class="lw16-tp-event-status"><?php echo esc_html( self::event_label( $ev ) ); ?></div>
						<?php if ( ! empty( $ev['ort'] ) ) : ?>
							<div class="lw16-tp-event-loc"><?php echo esc_html( (string) $ev['ort'] ); ?></div>
						<?php endif; ?>
						<?php if ( ! empty( $ev['zeitstempel'] ) ) : ?>
							<div class="lw16-tp-event-time"><?php echo esc_html( date_i18n( 'd.m.Y, H:i \U\h\r', strtotime( (string) $ev['zeitstempel'] ) ) ); ?></div>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	public function render_tracking( $order ) {
		$rows = self::rows_for_order( $order->get_id() );

		// Ohne Sendungsnummer gab es frueher gar keine Anzeige. Der Kunde stand
		// dann vor einer leeren Seite und wusste nicht, ob seine Bestellung
		// ueberhaupt bearbeitet wird - gerade in den ersten Tagen, in denen es
		// noch keine Nummer gibt. Deshalb zeigt die Ansicht jetzt auch ohne
		// Sendungsnummer den Stand, abgeleitet aus dem Bestellstatus.
		$order_step = self::order_step( $order );

		if ( ! $rows && null === $order_step ) {
			return;
		}

		// Je Paket: Verlauf und eigene Stufe. Ohne Verlauf gilt „Versendet“.
		$pakete = array();
		foreach ( $rows as $row ) {
			$events   = json_decode( (string) $row->events, true );
			$events   = is_array( $events ) ? $events : array();
			$pakete[] = array(
				'row'    => $row,
				'events' => $events,
				'step'   => $events ? self::step_for( (string) $row->aktueller_status, isset( $row->status_code ) ? $row->status_code : '' ) : 1,
			);
		}

		$step = $rows
			? self::combined_step(
				array_map(
					function ( $p ) {
						return array( $p['row']->aktueller_status, (bool) $p['events'], isset( $p['row']->status_code ) ? $p['row']->status_code : '' );
					},
					$pakete
				)
			)
			: (int) $order_step;

		// Voraussichtliche Lieferung: das späteste Datum der noch offenen Pakete.
		$eta = '';
		foreach ( $pakete as $p ) {
			if ( $p['step'] < 4 && $p['row']->voraussichtliches_lieferdatum && $p['row']->voraussichtliches_lieferdatum > $eta ) {
				$eta = (string) $p['row']->voraussichtliches_lieferdatum;
			}
		}

		$steps  = array(
			__( 'Bestellt', 'lindenweg16' ),
			__( 'Versendet', 'lindenweg16' ),
			__( 'Unterwegs', 'lindenweg16' ),
			__( 'In Zustellung', 'lindenweg16' ),
			__( 'Zugestellt', 'lindenweg16' ),
		);
		$mehrere = count( $pakete ) > 1;
		?>
		<section class="lw16-tracking-page">
			<h2><?php esc_html_e( 'Wo ist mein Paket?', 'lindenweg16' ); ?></h2>

			<?php if ( $eta && $step < 4 ) : ?>
				<div class="lw16-tp-eta">
					<span class="lw16-tp-eta-label"><?php esc_html_e( 'Voraussichtliche Lieferung', 'lindenweg16' ); ?></span>
					<span class="lw16-tp-eta-date"><?php echo esc_html( date_i18n( 'l, d. F Y', strtotime( $eta ) ) ); ?></span>
				</div>
			<?php elseif ( 4 === $step ) : ?>
				<div class="lw16-tp-eta lw16-tp-delivered">
					<span class="lw16-tp-eta-date"><?php echo esc_html( $mehrere ? __( 'Alle Pakete wurden zugestellt!', 'lindenweg16' ) : __( 'Dein Paket wurde zugestellt!', 'lindenweg16' ) ); ?></span>
				</div>
			<?php endif; ?>

			<?php if ( $mehrere ) : ?>
				<p class="lw16-tp-nr">
					<?php
					/* translators: %d: Anzahl Pakete. */
					echo esc_html( sprintf( __( 'Deine Bestellung kommt in %d Paketen.', 'lindenweg16' ), count( $pakete ) ) );
					?>
				</p>
			<?php endif; ?>

			<div class="lw16-tp-progress">
				<?php foreach ( $steps as $i => $label ) : ?>
					<div class="lw16-tp-step <?php echo $i <= $step ? 'lw16-tp-done' : ''; ?> <?php echo $i === $step ? 'lw16-tp-current' : ''; ?>">
						<div class="lw16-tp-dot"></div>
						<span class="lw16-tp-label"><?php echo esc_html( $label ); ?></span>
					</div>
					<?php if ( $i < count( $steps ) - 1 ) : ?>
						<div class="lw16-tp-bar <?php echo $i < $step ? 'lw16-tp-done' : ''; ?>"></div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<?php foreach ( $pakete as $n => $p ) : ?>
				<?php
				$row   = $p['row'];
				$stufe = max( 1, min( 4, (int) $p['step'] ) );
				?>
				<?php if ( $mehrere ) : ?>
					<?php // Je Paket eine Karte; der Verlauf eines zugestellten Pakets ist zugeklappt. ?>
					<div class="lw16-tp-paket">
						<div class="lw16-tp-paket-kopf">
							<span class="lw16-tp-paket-titel">
								<?php
								/* translators: 1: Nummer des Pakets, 2: Anzahl Pakete. */
								echo esc_html( sprintf( __( 'Paket %1$d von %2$d', 'lindenweg16' ), $n + 1, count( $pakete ) ) );
								?>
							</span>
							<span class="lw16-tp-badge lw16-tp-badge--<?php echo (int) $stufe; ?>"><?php echo esc_html( $steps[ $stufe ] ); ?></span>
						</div>
						<?php if ( $row->tracking_nummer ) : ?>
							<p class="lw16-tp-paket-nr">
								<?php echo esc_html( sprintf( /* translators: %s: Sendungsnummer. */ __( 'Sendungsnummer: %s', 'lindenweg16' ), $row->tracking_nummer ) ); ?>
							</p>
						<?php endif; ?>
						<?php if ( $p['events'] ) : ?>
							<details class="lw16-tp-verlauf"<?php echo $stufe < 4 ? ' open' : ''; ?>>
								<summary>
									<?php
									/* translators: %d: Anzahl Ereignisse. */
									echo esc_html( sprintf( _n( 'Sendungsverlauf (%d Ereignis)', 'Sendungsverlauf (%d Ereignisse)', count( $p['events'] ), 'lindenweg16' ), count( $p['events'] ) ) );
									?>
								</summary>
								<?php $this->render_event_list( $p['events'] ); ?>
							</details>
						<?php else : ?>
							<p class="lw16-tp-pending"><?php esc_html_e( 'Dieses Paket wurde soeben versendet. Die Sendungsdetails werden in Kürze aktualisiert.', 'lindenweg16' ); ?></p>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<?php if ( $row->tracking_nummer ) : ?>
					<p class="lw16-tp-nr">
						<?php echo esc_html( sprintf( /* translators: %s: Sendungsnummer. */ __( 'Sendungsnummer: %s', 'lindenweg16' ), $row->tracking_nummer ) ); ?>
					</p>
					<?php endif; ?>

					<?php if ( $p['events'] ) : ?>
					<div class="lw16-tp-details">
						<h3><?php esc_html_e( 'Sendungsverlauf', 'lindenweg16' ); ?></h3>
						<?php $this->render_event_list( $p['events'] ); ?>
					</div>
					<?php else : ?>
						<p class="lw16-tp-pending"><?php esc_html_e( 'Dein Paket wurde soeben versendet. Die Sendungsdetails werden in Kürze aktualisiert.', 'lindenweg16' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endforeach; ?>

			<?php
			// Nummern, die (noch) keine eigene Zeile haben – z. B. aus der Zeit
			// vor DB_VERSION 66 –, bleiben wenigstens als Link sichtbar.
			$bekannt = array_map(
				function ( $p ) {
					return (string) $p['row']->tracking_nummer;
				},
				$pakete
			);
			$more    = array_diff( array_filter( array_map( 'strval', (array) $order->get_meta( '_lw16_dhl_weitere' ) ) ), $bekannt );
			if ( $more ) :
				?>
			<p class="lw16-tp-nr"><?php esc_html_e( 'Weitere Pakete dieser Bestellung:', 'lindenweg16' ); ?>
				<?php foreach ( $more as $nr ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'piececode', rawurlencode( $nr ), 'https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $nr ); ?></a>
				<?php endforeach; ?>
			</p>
			<?php endif; ?>

			<?php if ( ! $pakete ) : ?>
				<p class="lw16-tp-pending"><?php esc_html_e( 'Sobald dein Paket unterwegs ist, erscheint hier die Sendungsnummer und der Verlauf.', 'lindenweg16' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
