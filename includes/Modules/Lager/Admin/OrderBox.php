<?php
/**
 * Lager-Hub in der Bestellung (wp-admin): Metabox, Sammel-Aktion, Druckansicht.
 *
 * Geladen nur auf den Bestellseiten und beim Formularversand (siehe
 * LagerModule::admin_gebraucht). Klassische Beitragsansicht und HPOS.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Lager\Admin;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Modules\Lager\Einstellungen;
use Lindenweg16\Modules\Lager\Picklisten;
use Lindenweg16\Modules\Lager\Regeln;

/**
 * Metabox „Pickliste“, Bulk-Aktion „Sammelpickliste erstellen“ und Druckansicht.
 */
class OrderBox {

	/**
	 * Aktion der Druckansicht (admin-post.php).
	 */
	const DRUCK = 'lw16_lager_druck';

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'admin_post_lw16_lager_druck', array( __CLASS__, 'druckansicht' ) );

		if ( ! Einstellungen::aktiv() ) {
			return;
		}

		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );

		foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}

		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Darf der Benutzer Picklisten sehen und anlegen?
	 *
	 * @return bool
	 */
	public static function darf() {
		return current_user_can( LW16_CAPABILITY ) || current_user_can( 'edit_shop_orders' ) || \Lindenweg16\Erp\Access::can( 'lager.hub' );
	}

	/**
	 * Metabox anmelden.
	 */
	public function add_meta_box() {
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_meta_box( 'lw16-lager-pickliste', __( 'Pickliste', 'lindenweg16' ), array( __CLASS__, 'render' ), $screen, 'normal', 'default' );
		}
	}

	/**
	 * Metabox ausgeben.
	 *
	 * @param mixed $post_or_order Beitrag oder Bestellung.
	 */
	public static function render( $post_or_order ) {
		if ( ! self::darf() ) {
			echo '<p>' . esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) . '</p>';
			return;
		}

		$order_id = is_object( $post_or_order ) && method_exists( $post_or_order, 'get_id' ) ? (int) $post_or_order->get_id() : (int) $post_or_order->ID;
		$listen   = Picklisten::anzeige_fuer_bestellung( $order_id );

		if ( ! $listen ) {
			echo '<p>' . esc_html__( 'Für diese Bestellung gibt es noch keine Pickliste. Sie entsteht automatisch beim Statuswechsel (Einstellung unter ERP → Lager-Hub).', 'lindenweg16' ) . '</p>';
			return;
		}

		foreach ( $listen as $l ) {
			echo self::html_liste( $l, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in html_liste escaped.
		}
	}

	/**
	 * Eine Liste als HTML (Metabox und Druckansicht).
	 *
	 * @param array $l       Liste aus Picklisten::ausgeben().
	 * @param bool  $knoepfe Hub-Knopf und Druck-Link zeigen.
	 * @return string
	 */
	public static function html_liste( array $l, $knoepfe ) {
		$h  = '<div class="lw16-pickliste" style="margin-bottom:14px">';
		$h .= '<p><strong>' . esc_html( $l['code'] ) . '</strong> · ' . esc_html( 'sammel' === $l['typ'] ? __( 'Sammelliste', 'lindenweg16' ) : __( 'Auftragsliste', 'lindenweg16' ) )
			. ' · ' . esc_html__( 'Status', 'lindenweg16' ) . ': <strong>' . esc_html( $l['status'] ) . '</strong> · v' . (int) $l['version'];
		if ( '' !== $l['hinweis'] ) {
			$h .= ' · <span style="color:#b32d2e">' . esc_html( self::hinweis_text( $l['hinweis'] ) ) . '</span>';
		}
		$h .= '</p>';

		$h .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'SKU', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Artikel', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Farbe', 'lindenweg16' ) . '</th><th style="text-align:right">' . esc_html__( 'Soll', 'lindenweg16' ) . '</th><th style="text-align:right">' . esc_html__( 'Ist', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Lagerort', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Herkunft', 'lindenweg16' ) . '</th></tr></thead><tbody>';

		foreach ( $l['positionen'] as $p ) {
			$h .= '<tr><td><code>' . esc_html( $p['sku'] ) . '</code></td><td>' . esc_html( $p['bezeichnung'] ) . '</td><td>' . esc_html( $p['farbe'] ) . '</td>'
				. '<td style="text-align:right">' . esc_html( Regeln::zahl( $p['menge_soll'] ) ) . '</td>'
				. '<td style="text-align:right">' . ( null === $p['menge_ist'] ? '–' : esc_html( Regeln::zahl( $p['menge_ist'] ) ) ) . '</td>'
				. '<td>' . self::ort_html( $p ) . '</td>'
				. '<td>' . esc_html( $p['herkunft_text'] ) . '</td></tr>';
		}
		$h .= '</tbody></table>';

		if ( $knoepfe ) {
			$druck = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DRUCK . '&id=' . (int) $l['id'] ), self::DRUCK . (int) $l['id'] );
			$h    .= '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( $l['hub_link'] ) . '">' . esc_html__( 'Im Lager picken', 'lindenweg16' ) . '</a> '
				. '<a class="button" target="_blank" rel="noopener" href="' . esc_url( $druck ) . '">' . esc_html__( 'Druckansicht', 'lindenweg16' ) . '</a></p>';
		}

		return $h . '</div>';
	}

	/**
	 * Lagerort mit Link „zeigen“ je Behälter (LED am Regal, nur im Heimnetz).
	 *
	 * @param array $p Position.
	 * @return string
	 */
	public static function ort_html( array $p ) {
		if ( '' === $p['lagerort'] ) {
			return esc_html__( 'noch unbekannt', 'lindenweg16' );
		}

		$h = esc_html( $p['lagerort'] );
		foreach ( $p['orte'] as $o ) {
			if ( ! empty( $o['behaelter_id'] ) ) {
				$h .= ' <a target="_blank" rel="noopener" href="' . esc_url( Einstellungen::hub_link( 'zeigen?behaelter=' . rawurlencode( (string) $o['behaelter_id'] ) ) ) . '">' . esc_html__( 'zeigen', 'lindenweg16' ) . '</a>';
			}
		}

		return $h;
	}

	/**
	 * Hinweis lesbar.
	 *
	 * @param string $flag Hinweis.
	 * @return string
	 */
	public static function hinweis_text( $flag ) {
		$teile = explode( ':', (string) $flag, 2 );
		$nr    = isset( $teile[1] ) ? $teile[1] : '';

		switch ( $teile[0] ) {
			case 'bestellung_geaendert':
				/* translators: %s: Bestellnummer. */
				return sprintf( __( 'Bestellung #%s wurde geändert, während die Liste in Arbeit war – bitte prüfen.', 'lindenweg16' ), $nr );
			case 'bestellung_storniert':
				/* translators: %s: Bestellnummer. */
				return sprintf( __( 'Bestellung #%s wurde storniert, während die Liste in Arbeit war.', 'lindenweg16' ), $nr );
			case 'storniert_in_arbeit':
				return __( 'Storniert, während die Liste in Arbeit war – Gepicktes zurücklegen.', 'lindenweg16' );
			case 'in_sammelliste':
				/* translators: %s: Listen-ID. */
				return sprintf( __( 'Aufgegangen in Sammelliste #%s.', 'lindenweg16' ), $nr );
		}

		return (string) $flag;
	}

	/**
	 * Bulk-Aktion anbieten.
	 *
	 * @param array $actions Aktionen.
	 * @return array
	 */
	public static function bulk_action( $actions ) {
		if ( self::darf() ) {
			$actions['lw16_sammelpickliste'] = __( 'Sammelpickliste erstellen', 'lindenweg16' );
		}
		return $actions;
	}

	/**
	 * Bulk-Aktion ausführen.
	 *
	 * @param string $redirect Ziel.
	 * @param string $action   Aktion.
	 * @param array  $ids      Bestellungen.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'lw16_sammelpickliste' !== $action || ! self::darf() ) {
			return $redirect;
		}

		$r = Picklisten::sammel_anlegen( array_map( 'intval', (array) $ids ) );

		return add_query_arg(
			array(
				'lw16_sammel'    => $r['ok'] ? (int) $r['id'] : 0,
				'lw16_sammel_msg' => rawurlencode( $r['message'] ),
			),
			$redirect
		);
	}

	/**
	 * Ergebnis der Bulk-Aktion anzeigen.
	 */
	public static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nur Anzeige.
		if ( ! isset( $_GET['lw16_sammel_msg'] ) ) {
			return;
		}
		$ok  = ! empty( $_GET['lw16_sammel'] );
		$msg = sanitize_text_field( rawurldecode( wp_unslash( (string) $_GET['lw16_sammel_msg'] ) ) );
		// phpcs:enable

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'error', esc_html( $msg ) );
	}

	/**
	 * Druckansicht – reines HTML, ohne Bibliothek.
	 */
	public static function druckansicht() {
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! self::darf() || ! check_admin_referer( self::DRUCK . $id ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ), '', array( 'response' => 403 ) );
		}

		$list = Picklisten::finden( $id );
		if ( ! $list ) {
			wp_die( esc_html__( 'Diese Pickliste gibt es nicht.', 'lindenweg16' ), '', array( 'response' => 404 ) );
		}

		$out = Picklisten::ausgeben( array( $list ) );
		$l   = $out[0];

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>' . esc_html( $l['code'] ) . '</title>'
			. '<style>body{font:13px/1.4 system-ui,sans-serif;margin:16px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #999;padding:5px 6px;text-align:left;vertical-align:top}'
			. 'td.box{width:22px}code{font-size:12px}@media print{.noprint{display:none}}</style></head><body>';
		echo '<p class="noprint"><button onclick="window.print()">' . esc_html__( 'Drucken', 'lindenweg16' ) . '</button></p>';
		echo '<h1 style="font-size:18px">' . esc_html__( 'Pickliste', 'lindenweg16' ) . ' ' . esc_html( $l['code'] ) . '</h1>';
		$nummern = array();
		foreach ( $l['bestellungen'] as $b ) {
			$nummern[] = '#' . $b['nummer'] . ( '' !== $b['kunde'] ? ' (' . $b['kunde'] . ')' : '' );
		}
		echo '<p>' . esc_html__( 'Bestellungen', 'lindenweg16' ) . ': ' . esc_html( implode( ', ', $nummern ) ) . ' · ' . esc_html__( 'Status', 'lindenweg16' ) . ': ' . esc_html( $l['status'] ) . ' · v' . (int) $l['version'] . ' · ' . esc_html( gmdate( 'd.m.Y H:i' ) ) . ' UTC</p>';
		if ( '' !== $l['hinweis'] ) {
			echo '<p><strong>' . esc_html( self::hinweis_text( $l['hinweis'] ) ) . '</strong></p>';
		}
		echo '<table><thead><tr><th></th><th>' . esc_html__( 'Lagerort', 'lindenweg16' ) . '</th><th>SKU</th><th>' . esc_html__( 'Artikel', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Farbe', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Menge', 'lindenweg16' ) . '</th><th>' . esc_html__( 'Herkunft', 'lindenweg16' ) . '</th></tr></thead><tbody>';
		foreach ( $l['positionen'] as $p ) {
			echo '<tr><td class="box">☐</td><td>' . esc_html( $p['lagerort'] ) . '</td><td><code>' . esc_html( $p['sku'] ) . '</code></td><td>' . esc_html( $p['bezeichnung'] ) . '</td><td>' . esc_html( $p['farbe'] ) . '</td><td><strong>' . esc_html( Regeln::zahl( $p['menge_soll'] ) ) . '</strong></td><td>' . esc_html( $p['herkunft_text'] ) . '</td></tr>';
		}
		echo '</tbody></table></body></html>';
		exit;
	}
}
