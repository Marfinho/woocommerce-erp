<?php
/**
 * Versandmonitor: erzeugte DHL-Labels und der Stand ihrer Sendungen auf
 * einen Blick – reine Anzeige.
 *
 * Kein Label erzeugen, kein Storno, keine Mail: Dafür gibt es die Seite
 * „Versand“. Einzige Ausnahme ist der Link „Status jetzt abrufen“, der den
 * schon vorhandenen Abruf aus DhlTracking benutzt (nur mit API-Schlüssel und
 * Produktionsrecht) – er schreibt ausschließlich in den Tracking-Cache.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Betrieb\Admin;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Roles;
use Lindenweg16\Core\Settings;
use Lindenweg16\Modules\Betrieb\ShippingMonitor;
use Lindenweg16\Modules\Production\DhlTracking;

/**
 * Rendert die Seite „Versandmonitor“ unter Verkauf.
 */
class ShippingMonitorPage {

	const SLUG = 'lw16-betrieb-versandmonitor';

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'lw16_betrieb_render_lw16_betrieb_versandmonitor', array( $this, 'render' ) );
	}

	/**
	 * Zugriff prüfen – dasselbe Recht wie der Menüpunkt und wie „Versand“.
	 */
	protected function require_cap() {
		if ( ! Roles::current_user_can_betrieb( 'lw16_capture' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) );
		}
	}

	/**
	 * Darf und kann der Nutzer den Status von Hand abrufen?
	 *
	 * Gleiche Bedingungen wie DhlTracking::handle_refresh_tracking().
	 *
	 * @return bool
	 */
	protected function can_refresh() {
		return current_user_can( 'lw16_mod_produktion' ) && '' !== (string) Settings::get( 'dhl_tracking_api_key', '' );
	}

	/**
	 * Seite ausgeben.
	 */
	public function render() {
		$this->require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification -- reiner Anzeigefilter, ändert nichts.
		$hide = ! empty( $_GET['ohne_storniert'] );

		$data      = ShippingMonitor::load();
		$anomalies = ShippingMonitor::anomalies( $data['labels'], $data['tracking'], $data['shipments'] );
		$kpis      = ShippingMonitor::kpis( $data['labels'], $anomalies );
		$latest    = ShippingMonitor::latest_fetch( $data['tracking'] );

		echo '<h1>' . esc_html__( 'Versandmonitor', 'lindenweg16' ) . '</h1>';

		printf(
			'<p><strong>%s</strong> %s</p>',
			esc_html__( 'Trackingstatus zuletzt abgerufen:', 'lindenweg16' ),
			esc_html( '' !== $latest ? $this->datetime( $latest ) : __( 'noch nie', 'lindenweg16' ) )
		);

		printf(
			'<div class="notice notice-info inline"><p>%s</p></div>',
			esc_html__( 'Nur Anzeige. Der Sendungsstatus stammt aus dem Tracking-Cache des Plugins (automatischer Abruf alle drei Stunden oder von Hand) und ist nicht live von DHL. Der Status steht im Klartext der DHL; das Kürzel der DHL (z. B. AE) folgt klein in Klammern.', 'lindenweg16' )
		);

		$this->render_kpis( $kpis );
		$this->render_anomalies( $anomalies );
		$this->render_labels( ShippingMonitor::filter_labels( $data['labels'], $hide ), $hide, count( $data['labels'] ) );
		$this->render_tracking( $data['tracking'] );
		$this->render_events( $data['tracking'] );
		$this->render_shipments( $data['shipments'], $data['shiptastic'] );
	}

	/**
	 * Kennzahlenkacheln.
	 *
	 * @param array $k Kennzahlen aus ShippingMonitor::kpis().
	 */
	protected function render_kpis( array $k ) {
		$tiles = array(
			array( __( 'Aktive Labels', 'lindenweg16' ), number_format_i18n( $k['aktiv'] ), 'neutral' ),
			array( __( 'Stornierte Labels', 'lindenweg16' ), number_format_i18n( $k['storniert'] ), 'neutral' ),
			array( __( 'Aktiv mit Trackingstatus', 'lindenweg16' ), number_format_i18n( $k['mit_status'] ), 'gruen' ),
			array( __( 'Aktiv ohne Trackingstatus', 'lindenweg16' ), number_format_i18n( $k['ohne_status'] ), $k['ohne_status'] ? 'gelb' : 'gruen' ),
			array( __( 'Nettokosten aktiver Labels', 'lindenweg16' ), number_format_i18n( $k['kosten_netto'], 2 ) . ' €', 'neutral' ),
			array( __( 'Auffälligkeiten', 'lindenweg16' ), number_format_i18n( $k['auffaellig'] ), $k['auffaellig'] ? 'rot' : 'gruen' ),
		);

		echo '<div class="lw16-tiles">';
		foreach ( $tiles as $tile ) {
			printf(
				'<div class="lw16-tile lw16-tile--%s"><span class="lw16-tile__label">%s</span><span class="lw16-tile__value">%s</span></div>',
				esc_attr( $tile[2] ),
				esc_html( $tile[0] ),
				esc_html( $tile[1] )
			);
		}
		echo '</div>';
	}

	/**
	 * Tabelle „Auffälligkeiten“.
	 *
	 * @param array[] $anomalies Auffälligkeiten.
	 */
	protected function render_anomalies( array $anomalies ) {
		echo '<h2>' . esc_html__( 'Auffälligkeiten', 'lindenweg16' ) . '</h2>';

		if ( ! $anomalies ) {
			echo '<p>' . esc_html__( 'Keine Auffälligkeiten.', 'lindenweg16' ) . '</p>';
			return;
		}

		$this->table_head( array( __( 'Bestellung', 'lindenweg16' ), __( 'Sendung', 'lindenweg16' ), __( 'Was auffällt', 'lindenweg16' ) ) );
		foreach ( $anomalies as $a ) {
			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
				$this->order_link( $a['order_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- in order_link() escaped.
				esc_html( $a['referenz'] ),
				esc_html( $a['text'] )
			);
		}
		$this->table_foot();
	}

	/**
	 * Tabelle „Erzeugte Labels“ mit Schalter „Stornierte ausblenden“.
	 *
	 * @param array[] $labels Gefilterte Labels.
	 * @param bool    $hide   Stornierte ausgeblendet?
	 * @param int     $total  Labels insgesamt.
	 */
	protected function render_labels( array $labels, $hide, $total ) {
		echo '<h2>' . esc_html__( 'Erzeugte Labels', 'lindenweg16' ) . '</h2>';

		// GET-Formular: ein Anzeigefilter, keine Änderung – daher ohne Nonce.
		printf(
			'<form method="get" action="%s" class="lw16-inline-form"><input type="hidden" name="page" value="%s"><label><input type="checkbox" name="ohne_storniert" value="1"%s onchange="this.form.submit()"> %s</label> <noscript><button type="submit" class="button">%s</button></noscript></form>',
			esc_url( admin_url( 'admin.php' ) ),
			esc_attr( self::SLUG ),
			checked( $hide, true, false ),
			esc_html__( 'Stornierte ausblenden', 'lindenweg16' ),
			esc_html__( 'Anwenden', 'lindenweg16' )
		);

		if ( ! $labels ) {
			echo '<p>' . esc_html( $total ? __( 'Keine aktiven Labels.', 'lindenweg16' ) : __( 'Noch keine Labels erzeugt.', 'lindenweg16' ) ) . '</p>';
			return;
		}

		$this->table_head(
			array(
				__( 'Label', 'lindenweg16' ),
				__( 'Bestellung', 'lindenweg16' ),
				__( 'Sendungsnummer', 'lindenweg16' ),
				__( 'Label-Status', 'lindenweg16' ),
				__( 'Sendungsstatus (Cache)', 'lindenweg16' ),
				__( 'Abgerufen', 'lindenweg16' ),
				__( 'Gewicht', 'lindenweg16' ),
				__( 'Kosten netto', 'lindenweg16' ),
				__( 'Erstellt', 'lindenweg16' ),
				__( 'Storniert', 'lindenweg16' ),
			)
		);

		foreach ( $labels as $l ) {
			$aktiv = ShippingMonitor::is_active( $l );

			if ( ShippingMonitor::has_status( $l ) ) {
				$status = $this->status_html( $l['sendungsstatus'], isset( $l['sendungsstatus_code'] ) ? $l['sendungsstatus_code'] : '' );
			} elseif ( $aktiv ) {
				$status = '<span class="lw16-vm-kein-status">' . esc_html__( 'kein Status', 'lindenweg16' ) . '</span>';
			} else {
				$status = '—';
			}

			printf(
				'<tr class="%s"><td>%d</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td style="text-align:right">%s</td><td style="text-align:right">%s</td><td>%s</td><td>%s</td></tr>',
				$aktiv ? '' : 'lw16-vm-storniert',
				(int) $l['id'],
				$this->order_link( $l['order_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- in order_link() escaped.
				esc_html( $l['shipment_no'] ),
				esc_html( $aktiv ? __( 'aktiv', 'lindenweg16' ) : __( 'storniert', 'lindenweg16' ) ),
				$status, // phpcs:ignore WordPress.Security.EscapeOutput -- in status_html() bzw. oben escaped.
				esc_html( $this->datetime( $l['letzter_abruf'] ) ),
				esc_html( $l['weight_g'] ? number_format_i18n( (int) $l['weight_g'] ) . ' g' : '—' ),
				esc_html( null !== $l['kosten_netto'] && '' !== $l['kosten_netto'] ? number_format_i18n( (float) $l['kosten_netto'], 2 ) . ' €' : '—' ),
				esc_html( $this->datetime( $l['erstellt_am'] ) ),
				esc_html( $this->datetime( $l['storniert_am'] ) )
			);
		}
		$this->table_foot();
	}

	/**
	 * Tabelle „Trackingstatus je Sendungsnummer“.
	 *
	 * @param array[] $tracking Cache-Zeilen.
	 */
	protected function render_tracking( array $tracking ) {
		echo '<h2>' . esc_html__( 'Trackingstatus je Sendungsnummer', 'lindenweg16' ) . '</h2>';

		if ( ! $tracking ) {
			echo '<p>' . esc_html__( 'Der Tracking-Cache ist leer.', 'lindenweg16' ) . '</p>';
			return;
		}

		$refresh = $this->can_refresh();
		$heads   = array(
			__( 'Bestellung', 'lindenweg16' ),
			__( 'Sendungsnummer', 'lindenweg16' ),
			__( 'Status (Cache)', 'lindenweg16' ),
			__( 'Voraussichtlich zugestellt', 'lindenweg16' ),
			__( 'Ereignisse', 'lindenweg16' ),
			__( 'Zuletzt abgerufen', 'lindenweg16' ),
		);
		if ( $refresh ) {
			$heads[] = '';
		}
		$this->table_head( $heads );

		foreach ( $tracking as $t ) {
			$events = ShippingMonitor::parse_events( $t['events'] );
			$status = '' !== trim( (string) $t['aktueller_status'] ) ? $this->status_html( $t['aktueller_status'], isset( $t['status_code'] ) ? $t['status_code'] : '' ) : '<span class="lw16-vm-kein-status">' . esc_html__( 'kein Status', 'lindenweg16' ) . '</span>';

			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>%s</tr>',
				$this->order_link( $t['order_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- in order_link() escaped.
				esc_html( $t['tracking_nummer'] ),
				$status, // phpcs:ignore WordPress.Security.EscapeOutput -- in status_html() bzw. oben escaped.
				esc_html( $t['voraussichtliches_lieferdatum'] ? mysql2date( 'd.m.Y', $t['voraussichtliches_lieferdatum'] ) : '—' ),
				esc_html( $events['ok'] ? (string) count( $events['events'] ) : __( 'nicht lesbar', 'lindenweg16' ) ),
				esc_html( $this->datetime( $t['letzter_abruf'] ) ),
				$refresh ? '<td>' . $this->refresh_link( (int) $t['order_id'], (string) $t['tracking_nummer'] ) . '</td>' : '' // phpcs:ignore WordPress.Security.EscapeOutput -- in refresh_link() escaped.
			);
		}
		$this->table_foot();

		if ( count( $tracking ) >= ShippingMonitor::LIMIT ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: Höchstzahl Zeilen. */
						__( 'Gezeigt werden die %d zuletzt abgerufenen Sendungen.', 'lindenweg16' ),
						ShippingMonitor::LIMIT
					)
				)
			);
		}
	}

	/**
	 * „Ereignisverlauf“ je Sendung, neueste Ereignisse zuerst.
	 *
	 * @param array[] $tracking Cache-Zeilen.
	 */
	protected function render_events( array $tracking ) {
		echo '<h2>' . esc_html__( 'Ereignisverlauf', 'lindenweg16' ) . '</h2>';

		if ( ! $tracking ) {
			echo '<p>' . esc_html__( 'Keine Sendungen im Tracking-Cache.', 'lindenweg16' ) . '</p>';
			return;
		}

		foreach ( $tracking as $t ) {
			$events = ShippingMonitor::parse_events( $t['events'] );

			printf(
				'<details class="lw16-vm-verlauf"><summary><code>%s</code> · %s %s · %s</summary>',
				esc_html( $t['tracking_nummer'] ),
				esc_html__( 'Bestellung', 'lindenweg16' ),
				esc_html( '#' . (int) $t['order_id'] ),
				esc_html(
					$events['ok']
						/* translators: %d: Anzahl Ereignisse. */
						? sprintf( _n( '%d Ereignis', '%d Ereignisse', count( $events['events'] ), 'lindenweg16' ), count( $events['events'] ) )
						: __( 'Ereignisdaten nicht lesbar', 'lindenweg16' )
				)
			);

			if ( ! $events['ok'] ) {
				echo '<p class="lw16-vm-fehler">' . esc_html__( 'Die gespeicherten Ereignisse sind kein gültiges JSON und können nicht angezeigt werden.', 'lindenweg16' ) . '</p>';
			} elseif ( ! $events['events'] ) {
				echo '<p>' . esc_html__( 'Keine Ereignisse gespeichert.', 'lindenweg16' ) . '</p>';
			} else {
				$this->table_head( array( __( 'Zeitpunkt', 'lindenweg16' ), __( 'Status', 'lindenweg16' ), __( 'Ort', 'lindenweg16' ) ) );
				foreach ( $events['events'] as $ev ) {
					printf(
						'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
						esc_html( $this->event_time( $ev['zeitstempel'] ) ),
						'' !== $ev['status'] ? $this->status_html( $ev['status'], $ev['code'], $ev['kuerzel'] ) : '—', // phpcs:ignore WordPress.Security.EscapeOutput -- in status_html() escaped.
						esc_html( '' !== $ev['ort'] ? $ev['ort'] : '—' )
					);
				}
				$this->table_foot();
			}

			echo '</details>';
		}
	}

	/**
	 * Shiptastic-Sendungen mit Bestellstatus.
	 *
	 * @param array[] $shipments  Sendungen.
	 * @param bool    $available  Gibt es die Tabelle überhaupt?
	 */
	protected function render_shipments( array $shipments, $available ) {
		echo '<h2>' . esc_html__( 'Shiptastic-Sendungen', 'lindenweg16' ) . '</h2>';

		if ( ! $available ) {
			echo '<p>' . esc_html__( 'Shiptastic ist nicht installiert – die Tabelle der Sendungen fehlt.', 'lindenweg16' ) . '</p>';
			return;
		}

		if ( ! $shipments ) {
			echo '<p>' . esc_html__( 'Keine Shiptastic-Sendungen vorhanden.', 'lindenweg16' ) . '</p>';
			return;
		}

		$this->table_head(
			array(
				__( 'Sendung', 'lindenweg16' ),
				__( 'Bestellung', 'lindenweg16' ),
				__( 'Bestellstatus', 'lindenweg16' ),
				__( 'Sendungsstatus', 'lindenweg16' ),
				__( 'Art', 'lindenweg16' ),
				__( 'Trackingnummer', 'lindenweg16' ),
				__( 'Versanddienst', 'lindenweg16' ),
				__( 'Land', 'lindenweg16' ),
				__( 'Angelegt', 'lindenweg16' ),
				__( 'Versendet', 'lindenweg16' ),
			)
		);

		foreach ( $shipments as $s ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( '#' . (int) $s['shipment_id'] ),
				$this->order_link( $s['shipment_order_id'] ), // phpcs:ignore WordPress.Security.EscapeOutput -- in order_link() escaped.
				esc_html( $this->order_status_label( $s['bestellstatus'] ) ),
				esc_html( (string) $s['shipment_status'] ),
				esc_html( (string) $s['shipment_type'] ),
				esc_html( '' !== (string) $s['shipment_tracking_id'] ? (string) $s['shipment_tracking_id'] : '—' ),
				esc_html( (string) $s['shipment_shipping_provider'] ),
				esc_html( (string) $s['shipment_country'] ),
				esc_html( $this->datetime( $s['shipment_date_created'] ) ),
				esc_html( $this->datetime( $s['shipment_date_sent'] ) )
			);
		}
		$this->table_foot();
	}

	/**
	 * Status aus dem Cache im Klartext, Kürzel klein dahinter, Fehlermeldungen rot.
	 *
	 * @param string $status  Status.
	 * @param string $code    Statusklasse der DHL.
	 * @param string $kuerzel Kürzel der DHL, falls getrennt gespeichert.
	 * @return string Escapetes HTML.
	 */
	protected function status_html( $status, $code = '', $kuerzel = '' ) {
		$status = (string) $status;

		if ( ShippingMonitor::is_error_status( $status ) ) {
			return '<span class="lw16-vm-fehler">' . esc_html( $status ) . '</span>';
		}

		// Klartext; das DHL-Kürzel bleibt klein dahinter sichtbar.
		$l       = DhlTracking::status_label( $status, $code );
		$kuerzel = '' !== $l['kuerzel'] ? $l['kuerzel'] : (string) $kuerzel;
		$html    = esc_html( $l['text'] );

		if ( '' !== $kuerzel ) {
			$html .= ' <small class="lw16-vm-kuerzel" title="' . esc_attr__( 'Kürzel der DHL', 'lindenweg16' ) . '">(' . esc_html( $kuerzel ) . ')</small>';
		}

		return $html;
	}

	/**
	 * Bestellnummer als Link zur Bestellung im Shop.
	 *
	 * @param int $order_id Bestellung.
	 * @return string Escapetes HTML.
	 */
	protected function order_link( $order_id ) {
		$order_id = (int) $order_id;

		if ( $order_id <= 0 ) {
			return '—';
		}

		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'get_order_admin_edit_url' ) ) {
			$url = \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
		} elseif ( ShippingMonitor::hpos() ) {
			$url = admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order_id );
		} else {
			$url = admin_url( 'post.php?post=' . $order_id . '&action=edit' );
		}

		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html( '#' . $order_id ) );
	}

	/**
	 * Link auf den vorhandenen Abruf (DhlTracking), nur für dieses Paket, mit Nonce.
	 *
	 * @param int    $order_id Bestellung.
	 * @param string $nummer   Sendungsnummer.
	 * @return string Escapetes HTML.
	 */
	protected function refresh_link( $order_id, $nummer ) {
		$url = add_query_arg(
			array(
				'action'   => 'lw16_refresh_tracking',
				'order_id' => (int) $order_id,
				'nummer'   => rawurlencode( (string) $nummer ),
				'zurueck'  => 'versandmonitor',
			),
			admin_url( 'admin-post.php' )
		);

		return sprintf(
			'<a class="button button-small" href="%s">%s</a>',
			esc_url( wp_nonce_url( $url, 'lw16_refresh_tracking_' . (int) $order_id ) ),
			esc_html__( 'Status jetzt abrufen', 'lindenweg16' )
		);
	}

	/**
	 * Lesbarer Bestellstatus.
	 *
	 * @param string|null $status Status mit oder ohne wc-.
	 * @return string
	 */
	protected function order_status_label( $status ) {
		$status = (string) $status;

		if ( '' === $status ) {
			return __( 'Bestellung nicht gefunden', 'lindenweg16' );
		}

		if ( function_exists( 'wc_get_order_status_name' ) ) {
			return wc_get_order_status_name( $status ) . ' (' . $status . ')';
		}

		return $status;
	}

	/**
	 * DATETIME aus der Datenbank (Ortszeit) lesbar.
	 *
	 * @param string|null $value Wert.
	 * @return string
	 */
	protected function datetime( $value ) {
		$value = (string) $value;

		if ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) {
			return '—';
		}

		return mysql2date( 'd.m.Y H:i', $value );
	}

	/**
	 * Zeitstempel eines DHL-Ereignisses (ISO 8601 mit Zone) in Ortszeit.
	 *
	 * @param string $value Wert.
	 * @return string Unlesbares bleibt, wie es ist.
	 */
	protected function event_time( $value ) {
		$value = (string) $value;
		$ts    = '' !== $value ? strtotime( $value ) : false;

		if ( false === $ts ) {
			return '' !== $value ? $value : '—';
		}

		return wp_date( 'd.m.Y H:i', $ts );
	}

	/**
	 * Tabellenkopf.
	 *
	 * @param string[] $heads Spaltentitel.
	 */
	protected function table_head( array $heads ) {
		echo '<div class="lw16-scrollx"><table class="widefat striped"><thead><tr>';
		foreach ( $heads as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	/**
	 * Tabellenende.
	 */
	protected function table_foot() {
		echo '</tbody></table></div>';
	}
}
