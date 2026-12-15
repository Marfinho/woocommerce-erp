<?php
/**
 * Verkauf → „Newsletter“: Sendungen, neue Sendung, Einstellungen.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Newsletter\Admin;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Admin\MenuGroups;
use Lindenweg16\Modules\Newsletter\Config;
use Lindenweg16\Modules\Newsletter\Mailer;
use Lindenweg16\Modules\Newsletter\Render;
use Lindenweg16\Modules\Newsletter\Report;
use Lindenweg16\Modules\Newsletter\Rules;
use Lindenweg16\Modules\Newsletter\Sender;
use Lindenweg16\Modules\Newsletter\Store;

/**
 * Menüpunkt, Formulare und Auswertung.
 */
class NewsletterPage {

	const SLUG       = 'lw16-newsletter';
	const NONCE      = 'lw16_newsletter';
	const ACTION     = 'lw16_newsletter';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Menüpunkt unter Verkauf.
	 */
	public function add_menu() {
		add_submenu_page( MenuGroups::VERKAUF, __( 'Newsletter', 'lindenweg16' ), __( 'Newsletter', 'lindenweg16' ), self::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	/**
	 * Segment-Bezeichnungen.
	 *
	 * @return array
	 */
	protected function segments() {
		return array(
			'alle'      => __( 'Alle Abonnenten', 'lindenweg16' ),
			'haendler'  => __( 'Händler (Adresse steht bei den B2B-Kontakten)', 'lindenweg16' ),
			'endkunden' => __( 'Endkunden (alle übrigen)', 'lindenweg16' ),
		);
	}

	/**
	 * Seite zurück mit Meldung.
	 *
	 * @param array $args Zusätzliche Query-Argumente.
	 */
	protected function back( array $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Alle Formulare.
	 */
	public function handle() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- durch check_admin_referer abgedeckt.
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$in   = wp_unslash( $_POST );
		$id   = isset( $in['id'] ) ? (int) $in['id'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		switch ( $do ) {
			case 'config':
				$errors = Config::save( $in );
				$this->back( $errors ? array( 'tab' => 'einstellungen', 'fehler' => rawurlencode( implode( ' ', $errors ) ) ) : array( 'tab' => 'einstellungen', 'ok' => 'config' ) );
				break;

			case 'smtptest':
				try {
					Mailer::test();
					$this->back( array( 'tab' => 'einstellungen', 'ok' => 'smtp' ) );
				} catch ( \Throwable $e ) {
					$this->back( array( 'tab' => 'einstellungen', 'fehler' => rawurlencode( $e->getMessage() ) ) );
				}
				break;

			case 'draft':
			case 'test':
			case 'start':
				$subject = sanitize_text_field( isset( $in['betreff'] ) ? $in['betreff'] : '' );
				$text    = wp_kses_post( isset( $in['inhalt'] ) ? $in['inhalt'] : '' );
				$seg     = Rules::clean_segment( isset( $in['segment'] ) ? $in['segment'] : 'alle' );
				if ( '' === $subject || '' === trim( wp_strip_all_tags( $text ) ) ) {
					$this->back( array( 'tab' => 'neu', 'id' => $id, 'fehler' => rawurlencode( __( 'Betreff und Text dürfen nicht leer sein.', 'lindenweg16' ) ) ) );
				}
				$id = Store::save_draft( $id, $subject, $text, $seg );

				if ( 'test' === $do ) {
					$to = sanitize_email( isset( $in['test_to'] ) ? $in['test_to'] : '' );
					if ( ! is_email( $to ) ) {
						$this->back( array( 'tab' => 'neu', 'id' => $id, 'fehler' => rawurlencode( __( 'Bitte eine gültige Adresse für den Testversand eintragen.', 'lindenweg16' ) ) ) );
					}
					try {
						$send = Store::get( $id );
						Mailer::send( Mailer::create(), $to, '[Test] ' . $send->betreff, Render::html( $send, null ) );
						$this->back( array( 'tab' => 'neu', 'id' => $id, 'ok' => 'test' ) );
					} catch ( \Throwable $e ) {
						$this->back( array( 'tab' => 'neu', 'id' => $id, 'fehler' => rawurlencode( $e->getMessage() ) ) );
					}
				}

				if ( 'start' === $do ) {
					$send = Store::get( $id );
					if ( ! $send || 'entwurf' !== $send->status ) {
						$this->back( array() );
					}
					if ( ! Config::has_smtp() ) {
						$this->back( array( 'tab' => 'neu', 'id' => $id, 'fehler' => rawurlencode( __( 'Trage zuerst den SMTP-Zugang unter „Einstellungen“ ein.', 'lindenweg16' ) ) ) );
					}
					if ( 0 === count( Store::recipients( $send->segment ) ) ) {
						$this->back( array( 'tab' => 'neu', 'id' => $id, 'fehler' => rawurlencode( __( 'In diesem Segment gibt es keine bestätigten Abonnenten.', 'lindenweg16' ) ) ) );
					}
					Store::start( $send );
					$this->back( array( 'ok' => 'start' ) );
				}

				$this->back( array( 'tab' => 'neu', 'id' => $id, 'ok' => 'draft' ) );
				break;

			case 'delete':
				Store::delete_draft( $id );
				$this->back( array( 'ok' => 'delete' ) );
				break;

			case 'tick':
				$r = Sender::tick();
				$this->back( array( 'ok' => 'tick', 'n' => (int) $r['gesendet'], 'f' => (int) $r['fehler'] ) );
				break;
		}

		$this->back( array() );
	}

	/**
	 * Seite ausgeben.
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'lindenweg16' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reine Anzeige.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'sendungen';
		$ok  = isset( $_GET['ok'] ) ? sanitize_key( wp_unslash( $_GET['ok'] ) ) : '';
		$err = isset( $_GET['fehler'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['fehler'] ) ) ) : '';
		$n   = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0;
		$f   = isset( $_GET['f'] ) ? (int) $_GET['f'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap lw16-wrap"><h1>' . esc_html__( 'Newsletter', 'lindenweg16' ) . '</h1>';

		$messages = array(
			'config' => __( 'Einstellungen gespeichert.', 'lindenweg16' ),
			'smtp'   => __( 'Verbindung und Anmeldung beim Mailserver funktionieren.', 'lindenweg16' ),
			'draft'  => __( 'Entwurf gespeichert.', 'lindenweg16' ),
			'test'   => __( 'Testmail gesendet.', 'lindenweg16' ),
			'start'  => __( 'Versand gestartet. Das erste Paket geht innerhalb von 5 Minuten raus.', 'lindenweg16' ),
			'delete' => __( 'Entwurf gelöscht.', 'lindenweg16' ),
			/* translators: 1: gesendet, 2: Fehler. */
			'tick'   => sprintf( __( 'Paket gesendet: %1$d Mails, %2$d Fehler.', 'lindenweg16' ), $n, $f ),
		);
		if ( isset( $messages[ $ok ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $messages[ $ok ] ) . '</p></div>';
		}
		if ( '' !== $err ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $err ) . '</p></div>';
		}

		$tabs = array(
			'sendungen'     => __( 'Sendungen', 'lindenweg16' ),
			'neu'           => __( 'Neue Sendung', 'lindenweg16' ),
			'einstellungen' => __( 'Einstellungen', 'lindenweg16' ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a class="nav-tab%s" href="%s">%s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => $key ), admin_url( 'admin.php' ) ) ), esc_html( $label ) );
		}
		echo '</nav>';

		if ( 'neu' === $tab ) {
			$this->render_edit();
		} elseif ( 'einstellungen' === $tab ) {
			$this->render_config();
		} else {
			$this->render_list();
		}

		echo '</div>';
	}

	/**
	 * Beginn eines Formulars.
	 *
	 * @param string $do Aktion.
	 */
	protected function form_open( $do ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
	}

	/**
	 * Liste der Sendungen mit Zahlen.
	 */
	protected function render_list() {
		$subs  = Store::subscribers();
		$count = array();
		foreach ( array_keys( $this->segments() ) as $seg ) {
			$count[ $seg ] = count( Store::recipients( $seg ) );
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: alle, 2: Händler, 3: Endkunden. */
				__( 'Bestätigte Abonnenten (Double-Opt-in): %1$d. Davon Händler: %2$d, Endkunden: %3$d.', 'lindenweg16' ),
				count( $subs ),
				$count['haendler'],
				$count['endkunden']
			)
		) . '</p>';

		if ( ! Config::has_smtp() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Noch kein SMTP-Zugang eingetragen. Ohne ihn lässt sich nichts senden: Einstellungen öffnen.', 'lindenweg16' ) . '</p></div>';
		}

		$sends = Store::all();
		if ( ! $sends ) {
			echo '<p>' . esc_html__( 'Noch keine Sendung. Lege unter „Neue Sendung“ die erste an.', 'lindenweg16' ) . '</p>';
			return;
		}

		$labels = array( 'entwurf' => __( 'Entwurf', 'lindenweg16' ), 'laeuft' => __( 'Läuft', 'lindenweg16' ), 'fertig' => __( 'Fertig', 'lindenweg16' ) );
		$seglab = $this->segments();

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Betreff', 'lindenweg16' ), __( 'Segment', 'lindenweg16' ), __( 'Status', 'lindenweg16' ), __( 'Gesendet', 'lindenweg16' ), __( 'Fehler', 'lindenweg16' ), __( 'Abgemeldet seither', 'lindenweg16' ), __( 'Bestellungen', 'lindenweg16' ), __( 'Umsatz', 'lindenweg16' ), '' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $sends as $s ) {
			$u = 'entwurf' === $s->status ? array( 'anzahl' => 0, 'summe' => 0.0 ) : Report::umsatz( $s );
			echo '<tr><td><strong>' . esc_html( $s->betreff ) . '</strong>';
			if ( '' !== $s->utm_campaign ) {
				echo '<br><code>utm_campaign=' . esc_html( $s->utm_campaign ) . '</code>';
			}
			echo '</td><td>' . esc_html( isset( $seglab[ $s->segment ] ) ? strtok( $seglab[ $s->segment ], ' (' ) : $s->segment ) . '</td>';
			echo '<td>' . esc_html( isset( $labels[ $s->status ] ) ? $labels[ $s->status ] : $s->status ) . '</td>';
			echo '<td>' . (int) $s->sent . ( $s->total ? ' / ' . (int) $s->total : '' ) . '</td><td>' . (int) $s->failed . '</td>';
			echo '<td>' . ( 'entwurf' === $s->status ? '–' : (int) Store::unsubscribed_since( $s->id ) ) . '</td>';
			echo '<td>' . (int) $u['anzahl'] . '</td><td>' . esc_html( number_format_i18n( (float) $u['summe'], 2 ) ) . ' €</td><td>';
			if ( 'entwurf' === $s->status ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'neu', 'id' => (int) $s->id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Bearbeiten', 'lindenweg16' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<p class="description">' . esc_html__( 'Umsatz = bezahlte Bestellungen, bei denen WooCommerce die Kampagnenkennung der Sendung als Herkunft gespeichert hat (nach Erstattungen). Öffnungen und Klicks werden bewusst nicht verfolgt.', 'lindenweg16' ) . '</p>';

		$running = array_filter( $sends, function ( $s ) {
			return 'laeuft' === $s->status;
		} );
		if ( $running ) {
			$this->form_open( 'tick' );
			echo '<p><button class="button button-secondary">' . esc_html__( 'Nächstes Paket jetzt senden', 'lindenweg16' ) . '</button> <span class="description">' . esc_html__( 'Sonst geht es automatisch alle 5 Minuten weiter.', 'lindenweg16' ) . '</span></p></form>';
		}
	}

	/**
	 * Entwurf bearbeiten.
	 */
	protected function render_edit() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reine Anzeige.
		$id   = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		$send = $id ? Store::get( $id ) : null;
		if ( $send && 'entwurf' !== $send->status ) {
			$send = null;
			$id   = 0;
		}

		$betreff = $send ? $send->betreff : '';
		$inhalt  = $send ? $send->inhalt : '';
		$segment = $send ? $send->segment : 'alle';
		$me      = wp_get_current_user();
		$batch   = Rules::clamp_batch( Config::get( 'batch' ) );

		$this->form_open( 'draft' );
		echo '<input type="hidden" name="id" value="' . (int) $id . '"><table class="form-table"><tr><th>' . esc_html__( 'Empfänger', 'lindenweg16' ) . '</th><td><select name="segment">';
		foreach ( $this->segments() as $key => $label ) {
			printf( '<option value="%s"%s>%s (%d)</option>', esc_attr( $key ), selected( $segment, $key, false ), esc_html( $label ), count( Store::recipients( $key ) ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Nur Adressen, die ihre Anmeldung per Link bestätigt haben. Händler bekommen den Newsletter nur, wenn sie sich selbst angemeldet haben.', 'lindenweg16' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Betreff', 'lindenweg16' ) . '</th><td><input type="text" name="betreff" class="large-text" maxlength="190" value="' . esc_attr( $betreff ) . '"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Text', 'lindenweg16' ) . '</th><td><textarea name="inhalt" rows="14" class="large-text code">' . esc_textarea( $inhalt ) . '</textarea><p class="description">' . esc_html__( 'Leerzeile = neuer Absatz. Einfaches HTML ist erlaubt (Links, Fettschrift, Bilder). Links auf deine Website bekommen automatisch UTM-Angaben. Abmeldelink und Impressum hängt das Plugin selbst an.', 'lindenweg16' ) . '</p></td></tr></table>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Entwurf speichern', 'lindenweg16' ) . '</button> ';
		echo '<input type="email" name="test_to" value="' . esc_attr( $me->user_email ) . '" class="regular-text"> <button class="button" name="do" value="test">' . esc_html__( 'Testmail senden', 'lindenweg16' ) . '</button></p>';
		echo '<hr><p>' . esc_html(
			sprintf(
				/* translators: %d: Mails je Paket. */
				__( 'Der Versand läuft in Paketen zu %d Mails alle 5 Minuten. Du kannst die Seite danach schließen.', 'lindenweg16' ),
				$batch
			)
		) . '</p>';
		echo '<p><button class="button button-primary" name="do" value="start" onclick="return confirm(\'' . esc_js( __( 'Newsletter jetzt an alle Empfänger des Segments senden? Das lässt sich nicht zurücknehmen.', 'lindenweg16' ) ) . '\')">' . esc_html__( 'Speichern und Versand starten', 'lindenweg16' ) . '</button></p></form>';

		if ( $id ) {
			$this->form_open( 'delete' );
			echo '<input type="hidden" name="id" value="' . (int) $id . '"><p><button class="button-link-delete">' . esc_html__( 'Entwurf löschen', 'lindenweg16' ) . '</button></p></form>';
		}
	}

	/**
	 * Einstellungen.
	 */
	protected function render_config() {
		$c = Config::all();

		if ( class_exists( '\WPMailSMTP\Core' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'WP Mail SMTP ist noch aktiv. Schalte „Auch für alle anderen Mails nutzen“ erst ein, wenn du das Plugin deaktiviert hast, sonst entscheidet WP Mail SMTP über den Versand.', 'lindenweg16' ) . '</p></div>';
		}

		$this->form_open( 'config' );
		echo '<h2>' . esc_html__( 'Absender', 'lindenweg16' ) . '</h2><table class="form-table">';
		$this->row( __( 'Absendername', 'lindenweg16' ), '<input type="text" name="from_name" class="regular-text" value="' . esc_attr( $c['from_name'] ) . '">' );
		$this->row( __( 'Absenderadresse', 'lindenweg16' ), '<input type="email" name="from_email" class="regular-text" value="' . esc_attr( $c['from_email'] ) . '">', __( 'Sie sollte zur Domain deines SMTP-Zugangs gehören, sonst landen Mails eher im Spam.', 'lindenweg16' ) );
		$this->row( __( 'Antwortadresse', 'lindenweg16' ), '<input type="email" name="reply_to" class="regular-text" value="' . esc_attr( $c['reply_to'] ) . '">', __( 'Optional. Leer = Antworten gehen an die Absenderadresse.', 'lindenweg16' ) );
		$this->row( __( 'Rücklaufadresse (Return-Path)', 'lindenweg16' ), '<input type="email" name="bounce" class="regular-text" value="' . esc_attr( $c['bounce'] ) . '">', __( 'Dorthin gehen Meldungen über nicht zustellbare Mails, zum Beispiel bounces@lindenweg16.de. Leer = Absenderadresse.', 'lindenweg16' ) );
		$this->row( __( 'Fußzeile (Anbieterkennzeichnung)', 'lindenweg16' ), '<textarea name="footer" rows="4" class="large-text">' . esc_textarea( $c['footer'] ) . '</textarea>', __( 'Steht unter jeder Mail, mit Name und Anschrift wie im Impressum.', 'lindenweg16' ) );
		echo '</table><h2>' . esc_html__( 'Mailserver (SMTP)', 'lindenweg16' ) . '</h2><table class="form-table">';
		$this->row( __( 'Server', 'lindenweg16' ), '<input type="text" name="smtp_host" class="regular-text" value="' . esc_attr( $c['smtp_host'] ) . '"> Port <input type="number" name="smtp_port" class="small-text" value="' . (int) $c['smtp_port'] . '"> <select name="smtp_secure"><option value="tls"' . selected( $c['smtp_secure'], 'tls', false ) . '>STARTTLS</option><option value="ssl"' . selected( $c['smtp_secure'], 'ssl', false ) . '>SSL/TLS</option><option value="none"' . selected( $c['smtp_secure'], 'none', false ) . '>' . esc_html__( 'ohne', 'lindenweg16' ) . '</option></select>', __( 'IONOS: smtp.ionos.de, Port 587 mit STARTTLS.', 'lindenweg16' ) );
		$this->row( __( 'Benutzer', 'lindenweg16' ), '<input type="text" name="smtp_user" class="regular-text" autocomplete="off" value="' . esc_attr( $c['smtp_user'] ) . '">' );
		$this->row( __( 'Passwort', 'lindenweg16' ), '<input type="password" name="smtp_pass" class="regular-text" autocomplete="new-password" placeholder="' . esc_attr( '' !== $c['smtp_pass'] ? __( '(gespeichert – leer lassen, um es zu behalten)', 'lindenweg16' ) : '' ) . '">', __( 'Wird verschlüsselt gespeichert.', 'lindenweg16' ) );
		$this->row( __( 'Mails je Paket', 'lindenweg16' ), '<input type="number" name="batch" min="1" max="' . (int) Rules::MAX_BATCH . '" class="small-text" value="' . (int) $c['batch'] . '"> ' . esc_html__( 'alle 5 Minuten', 'lindenweg16' ), __( 'Kleine Pakete schonen das Versandlimit des Hosters. Prüfe es bei IONOS, bevor du die Zahl erhöhst.', 'lindenweg16' ) );
		$this->row( __( 'Alle Shop-Mails', 'lindenweg16' ), '<label><input type="checkbox" name="global_smtp" value="1"' . checked( ! empty( $c['global_smtp'] ), true, false ) . '> ' . esc_html__( 'Auch für alle anderen Mails nutzen (Bestellmails, Anmeldebestätigung …)', 'lindenweg16' ) . '</label>', __( 'Ersetzt WP Mail SMTP. Teste erst mit einer Testmail, dann deaktiviere das Plugin.', 'lindenweg16' ) );
		echo '</table><p><button class="button button-primary">' . esc_html__( 'Speichern', 'lindenweg16' ) . '</button></p></form>';

		$this->form_open( 'smtptest' );
		echo '<p><button class="button">' . esc_html__( 'Verbindung zum Mailserver testen', 'lindenweg16' ) . '</button> <span class="description">' . esc_html__( 'Prüft Anmeldung mit den gespeicherten Werten.', 'lindenweg16' ) . '</span></p></form>';
	}

	/**
	 * Tabellenzeile.
	 *
	 * @param string $label Beschriftung.
	 * @param string $html  Feld (bereits maskiert).
	 * @param string $hint  Hinweis.
	 */
	protected function row( $label, $html, $hint = '' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td>' . $html; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( '' !== $hint ) {
			echo '<p class="description">' . esc_html( $hint ) . '</p>';
		}
		echo '</td></tr>';
	}
}
