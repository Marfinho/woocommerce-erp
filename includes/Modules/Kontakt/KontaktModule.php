<?php
/**
 * Modul Kontakt: eigenes Kontaktformular (Shortcode `[lw16_kontakt]`), ohne Zusatz-Plugin.
 *
 * - Spam-Schutz ohne Fremddienst: Köderfeld, Mindestzeit zwischen Laden und Absenden
 *   (vom Browser gemessen, also auch mit Seiten-Cache nutzbar), höchstens 2 Links, Begrenzung je Adresse.
 * - Einwilligung: Pflichtfeld mit Link zur Datenschutzerklärung; der Zeitpunkt wird mitgespeichert.
 * - Jede Anfrage steht im ERP (Verkauf → Kontaktanfragen) und geht als Mail an die Firmenadresse,
 *   mit der Adresse des Absenders als Antwortadresse.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Kontakt;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Log;
use Lindenweg16\Core\Settings;

/**
 * Formular, Annahme und DSGVO-Löschung.
 */
class KontaktModule {

	const ACTION     = 'lw16_kontakt';
	const RATE_LIMIT = 5;

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_shortcode( 'lw16_kontakt', array( $this, 'render' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
	}

	/**
	 * Tabellenname.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'lw16_kontaktanfragen';
	}

	/**
	 * Empfängeradresse der Anfragen.
	 *
	 * @return string
	 */
	public static function recipient() {
		$to = sanitize_email( (string) Settings::get( 'firma_email', '' ) );

		return is_email( $to ) ? $to : (string) get_option( 'admin_email' );
	}

	/**
	 * Formular als HTML.
	 *
	 * @return string
	 */
	public function render() {
		$state = isset( $_GET['lw16_kontakt'] ) ? sanitize_key( wp_unslash( $_GET['lw16_kontakt'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$old   = array();
		$err   = array();

		if ( 'ok' === $state ) {
			return '<div class="lw16-kontakt lw16-kontakt--ok" id="kontakt" role="status"><p><strong>' . esc_html__( 'Danke für deine Nachricht!', 'lindenweg16' ) . '</strong> '
				. esc_html__( 'Wir melden uns so schnell wie möglich bei dir.', 'lindenweg16' ) . '</p></div>';
		}

		if ( 'fehler' === $state && ! empty( $_GET['k'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$saved = get_transient( 'lw16_kontakt_' . sanitize_key( wp_unslash( $_GET['k'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( is_array( $saved ) ) {
				$old = isset( $saved['clean'] ) ? (array) $saved['clean'] : array();
				$err = isset( $saved['errors'] ) ? (array) $saved['errors'] : array();
			}
		}

		$privacy = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		$field   = static function ( $key ) use ( $old ) {
			return isset( $old[ $key ] ) ? (string) $old[ $key ] : '';
		};
		$error   = static function ( $key ) use ( $err ) {
			return isset( $err[ $key ] ) ? '<span class="lw16-kontakt__fehler" role="alert">' . esc_html( $err[ $key ] ) . '</span>' : '';
		};

		ob_start();
		?>
		<form class="lw16-kontakt" id="kontakt" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<style>.lw16-kontakt label{display:block;margin:0 0 1rem}.lw16-kontakt input[type=text],.lw16-kontakt input[type=email],.lw16-kontakt textarea{display:block;width:100%;max-width:36rem;padding:.6rem;box-sizing:border-box}.lw16-kontakt__fehler{display:block;color:#b32d2e;font-size:.9em}.lw16-kontakt__falle{position:absolute;left:-9999px;height:0;overflow:hidden}.lw16-kontakt--ok{padding:1rem;border:1px solid #2e7d32}</style>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="ts" value="">
			<input type="hidden" name="tn" value="">
			<?php if ( 'fehler' === $state && $err ) : ?>
				<p class="lw16-kontakt__fehler" role="alert"><?php esc_html_e( 'Bitte prüfe deine Angaben.', 'lindenweg16' ); ?></p>
			<?php endif; ?>
			<label><?php esc_html_e( 'Name', 'lindenweg16' ); ?>
				<input type="text" name="name" required maxlength="100" autocomplete="name" value="<?php echo esc_attr( $field( 'name' ) ); ?>">
				<?php echo $error( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</label>
			<label><?php esc_html_e( 'E-Mail', 'lindenweg16' ); ?>
				<input type="email" name="email" required maxlength="190" autocomplete="email" value="<?php echo esc_attr( $field( 'email' ) ); ?>">
				<?php echo $error( 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</label>
			<label><?php esc_html_e( 'Nachricht', 'lindenweg16' ); ?>
				<textarea name="nachricht" rows="6" required minlength="10" maxlength="5000"><?php echo esc_textarea( $field( 'nachricht' ) ); ?></textarea>
				<?php echo $error( 'nachricht' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</label>
			<div class="lw16-kontakt__falle" aria-hidden="true">
				<label><?php esc_html_e( 'Bitte leer lassen', 'lindenweg16' ); ?>
					<input type="text" name="website" tabindex="-1" autocomplete="off" value="">
				</label>
			</div>
			<label>
				<input type="checkbox" name="einwilligung" value="1" required>
				<?php
				if ( $privacy ) {
					printf(
						/* translators: %s: Link zur Datenschutzerklärung. */
						esc_html__( 'Ich habe die %s gelesen und willige ein, dass meine Angaben zur Bearbeitung meiner Anfrage gespeichert werden. Die Einwilligung kann ich jederzeit widerrufen.', 'lindenweg16' ),
						'<a href="' . esc_url( $privacy ) . '" target="_blank" rel="noopener">' . esc_html__( 'Datenschutzerklärung', 'lindenweg16' ) . '</a>'
					);
				} else {
					esc_html_e( 'Ich willige ein, dass meine Angaben zur Bearbeitung meiner Anfrage gespeichert werden. Die Einwilligung kann ich jederzeit widerrufen.', 'lindenweg16' );
				}
				?>
				<?php echo $error( 'einwilligung' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</label>
			<p><button type="submit" class="wp-element-button"><?php esc_html_e( 'Absenden', 'lindenweg16' ); ?></button></p>
			<noscript><p class="lw16-kontakt__fehler"><?php esc_html_e( 'Zum Absenden braucht das Formular JavaScript. Du kannst uns auch direkt eine Mail schreiben.', 'lindenweg16' ); ?></p></noscript>
			<script>
				(function () {
					var f = document.currentScript.closest('form');
					f.elements.ts.value = String(Date.now());
					f.addEventListener('submit', function () { f.elements.tn.value = String(Date.now()); });
				})();
			</script>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Absender zurück auf die Seite schicken.
	 *
	 * @param string $state ok | fehler.
	 * @param string $k     Schlüssel der gemerkten Eingaben.
	 */
	protected function back( $state, $k = '' ) {
		$url = wp_get_referer();
		$url = $url ? $url : home_url( '/' );
		$url = remove_query_arg( array( 'lw16_kontakt', 'k' ), $url );
		$url = add_query_arg( array_filter( array( 'lw16_kontakt' => $state, 'k' => $k ) ), $url ) . '#kontakt';
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Eine Einsendung annehmen.
	 */
	public function handle() {
		$in = array();
		foreach ( array( 'name', 'email', 'nachricht', 'website', 'ts', 'tn', 'einwilligung' ) as $key ) {
			$in[ $key ] = isset( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- offenes Formular für Besucher, Seiten-Cache.
		}

		// Spam: scheinbar angenommen, nichts gespeichert, keine Mail.
		if ( Rules::is_spam( $in ) ) {
			$this->back( 'ok' );
		}

		// Begrenzung je Adresse (Hash der IP-Adresse, nicht gespeichert).
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore
		$rkey = 'lw16_kontakt_rate_' . md5( $ip . wp_salt() );
		$n    = (int) get_transient( $rkey );
		if ( $n >= self::RATE_LIMIT ) {
			$this->back( 'ok' );
		}

		$check = Rules::check( $in );
		if ( $check['errors'] ) {
			$k = wp_generate_password( 12, false );
			set_transient( 'lw16_kontakt_' . $k, $check, 10 * MINUTE_IN_SECONDS );
			$this->back( 'fehler', $k );
		}

		set_transient( $rkey, $n + 1, HOUR_IN_SECONDS );

		global $wpdb;
		$c   = $check['clean'];
		$now = current_time( 'mysql' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'name'            => sanitize_text_field( $c['name'] ),
				'email'           => sanitize_email( $c['email'] ),
				'nachricht'       => sanitize_textarea_field( $c['nachricht'] ),
				'status'          => 'neu',
				'mail_ok'         => 0,
				'einwilligung_am' => $now,
				'erstellt_am'     => $now,
			)
		);
		$id = (int) $wpdb->insert_id;

		$sent = wp_mail(
			self::recipient(),
			/* translators: %s: Name des Absenders. */
			sprintf( __( 'Kontaktformular: %s', 'lindenweg16' ), $c['name'] ),
			sprintf(
				/* translators: 1: Name, 2: E-Mail, 3: Nachricht, 4: Nummer. */
				__( "Neue Nachricht über das Kontaktformular.\n\nName: %1\$s\nE-Mail: %2\$s\n\n%3\$s\n\n–\nGespeichert im ERP unter Verkauf → Kontaktanfragen (Nr. %4\$d). Antworten geht direkt auf diese Mail.", 'lindenweg16' ),
				$c['name'],
				$c['email'],
				$c['nachricht'],
				$id
			),
			array( 'Reply-To: ' . $c['name'] . ' <' . $c['email'] . '>' )
		);

		if ( $id ) {
			$wpdb->update( self::table(), array( 'mail_ok' => $sent ? 1 : 0 ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( ! $sent ) {
			Log::attention( 'kontakt', 'Kontaktanfrage #' . $id . ' gespeichert, aber die Benachrichtigung per Mail ging nicht raus.' );
		}

		$this->back( 'ok' );
	}

	/**
	 * DSGVO-Löschung: Anfragen einer Adresse entfernen.
	 *
	 * @param array $erasers Löscher.
	 * @return array
	 */
	public static function eraser( $erasers ) {
		$erasers['lw16-kontakt'] = array(
			'eraser_friendly_name' => __( 'Kontaktanfragen', 'lindenweg16' ),
			'callback'             => static function ( $email ) {
				global $wpdb;
				$n = $wpdb->delete( self::table(), array( 'email' => sanitize_email( (string) $email ) ) ); // phpcs:ignore WordPress.DB

				return array(
					'items_removed'  => (bool) $n,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				);
			},
		);

		return $erasers;
	}
}
