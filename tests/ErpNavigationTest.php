<?php
/**
 * Navigation der ERP-Oberfläche muss zu den alten Seiten und Rechten passen.
 *
 * Der leise Fehler: Das Menü zeigt „Material“ mit einem feinen Recht, das
 * nur `lw16_capture` voraussetzt, die Seite verlangt aber
 * `lw16_manage_production`. Nach dem Speichern bekäme die Person den
 * Menüpunkt, im eingebetteten Fenster aber „Keine Berechtigung“.
 *
 * @package Lindenweg16
 */

use Lindenweg16\Erp\Navigation;
use Lindenweg16\Erp\Permissions;
use Lindenweg16\Modules\Betrieb\BetriebModule;
use PHPUnit\Framework\TestCase;

/**
 * Tests für Navigation.
 */
class ErpNavigationTest extends TestCase {

	public function test_every_item_points_to_a_known_permission_and_area() {
		foreach ( Navigation::items() as $id => $item ) {
			$this->assertSame( $id, $item['id'] );
			$this->assertTrue( Permissions::exists( $item['perm'] ), "$id: Recht {$item['perm']} fehlt im Katalog" );
			$this->assertArrayHasKey( $item['area'], Navigation::areas(), $id );
			$this->assertSame( Permissions::catalog()[ $item['perm'] ]['group'], $item['area'], "$id liegt in einem anderen Bereich als sein Recht" );
		}
	}

	public function test_each_permission_with_a_page_has_exactly_one_item() {
		$count = array();
		foreach ( Navigation::items() as $id => $item ) {
			// Sammellisten zeigen nur, was das Recht der eigentlichen Seite ohnehin erlaubt.
			if ( in_array( $id, Navigation::OVERVIEWS, true ) ) {
				continue;
			}
			$count[ $item['perm'] ] = ( isset( $count[ $item['perm'] ] ) ? $count[ $item['perm'] ] : 0 ) + 1;
		}

		foreach ( $count as $perm => $n ) {
			$this->assertSame( 1, $n, "$perm öffnet mehrere Seiten" );
		}
	}

	public function test_native_items_need_no_target_and_legacy_items_do() {
		foreach ( Navigation::items() as $id => $item ) {
			if ( 'native' === $item['kind'] ) {
				$this->assertSame( '', $item['target'], $id );
			} else {
				$this->assertNotSame( '', $item['target'], $id );
			}
		}
	}

	public function test_permission_covers_the_cap_the_old_page_requires() {
		foreach ( Navigation::items() as $id => $item ) {
			$pages = BetriebModule::pages();
			$slug  = '' !== $item['alt'] ? $item['alt'] : $item['target'];

			if ( ! isset( $pages[ $slug ] ) ) {
				continue;
			}

			$required = $pages[ $slug ][1];
			$caps     = Permissions::catalog()[ $item['perm'] ]['caps'];

			$this->assertContains( $required, $caps, "$id: Seite verlangt $required, das Recht {$item['perm']} setzt es nicht voraus" );
		}
	}

	public function test_every_betrieb_page_is_reachable_or_deliberately_left_out() {
		$linked = array();
		foreach ( Navigation::items() as $item ) {
			$linked[] = $item['target'];
			$linked[] = $item['alt'];
		}

		// Das Dashboard ist die Startseite; die Etikett-Jobs ein Reiter.
		$ignored = array( BetriebModule::MENU_SLUG );

		foreach ( array_keys( BetriebModule::pages() ) as $slug ) {
			if ( in_array( $slug, $ignored, true ) ) {
				continue;
			}
			$this->assertContains( $slug, $linked, "$slug fehlt in der ERP-Navigation" );
		}
	}

	public function test_visible_filters_by_permission_and_drops_empty_areas() {
		$tree = Navigation::visible(
			function ( $perm ) {
				return 'verkauf.versand' === $perm;
			}
		);

		$this->assertSame( array( 'verkauf' ), array_keys( $tree ) );
		$this->assertSame( 'versand', $tree['verkauf'][0]['id'] );
	}

	public function test_legacy_path() {
		$this->assertSame( 'admin.php?page=lw16-betrieb-lager', Navigation::legacy_path( Navigation::find( 'lager' ) ) );
		$this->assertSame( 'edit.php?post_type=product', Navigation::legacy_path( Navigation::find( 'shop-produkte' ) ) );
		$this->assertSame( '', Navigation::legacy_path( Navigation::find( 'rechte' ) ) );
	}

	public function test_native_page_keeps_its_classic_page_gated_and_reachable() {
		$this->assertSame( 'versand', Navigation::find_by_page( 'lw16-betrieb-versand' )['id'] );
		$this->assertSame( 'admin.php?page=lw16-betrieb-druckfarm', Navigation::legacy_path( Navigation::find( 'druckfarm' ) ) );
	}

	public function test_find_by_page_ignores_shop_pages() {
		$this->assertSame( 'lager', Navigation::find_by_page( 'lw16-betrieb-lager' )['id'] );
		$this->assertNull( Navigation::find_by_page( 'wc-orders' ) );
		$this->assertNull( Navigation::find_by_page( '' ) );
	}

	public function test_every_native_item_has_a_screen_in_the_app() {
		$js = file_get_contents( dirname( __DIR__ ) . '/assets/erp/erp.js' );

		// Seiten in eigenen Dateien melden sich mit pages['<id>'] an.
		foreach ( (array) glob( dirname( __DIR__ ) . '/assets/erp/pages/*.js' ) as $file ) {
			$js .= "\n" . file_get_contents( $file );
		}

		foreach ( Navigation::items() as $id => $item ) {
			if ( 'native' === $item['kind'] ) {
				$this->assertTrue(
					false !== strpos( $js, "f.item.id === '$id'" ) || false !== strpos( $js, "pages['$id']" ),
					"$id hat keine native Seite"
				);
			}
		}
	}

	public function test_module_pages_are_covered_by_their_permission_cap() {
		$caps = \Lindenweg16\Admin\Menu::page_caps();

		// Die Kasse war die letzte eingebettete Plugin-Seite; ohne eingebettete
		// Plugin-Seiten ist die Schleife leer, der Test soll trotzdem gelten.
		$this->addToAssertionCount( 1 );

		foreach ( Navigation::items() as $id => $item ) {
			if ( ! isset( $caps[ $item['target'] ] ) ) {
				continue;
			}
			$this->assertContains( $caps[ $item['target'] ], Permissions::catalog()[ $item['perm'] ]['caps'], "$id: Seite verlangt {$caps[ $item['target'] ]}" );
		}
	}

	public function test_every_menu_page_is_in_the_navigation() {
		$linked = array();
		foreach ( Navigation::items() as $item ) {
			$linked[] = $item['target'];
			// Native Seiten bleiben über ihre alte Seite (alt) erreichbar.
			$linked[] = $item['alt'];
		}

		foreach ( array_keys( \Lindenweg16\Admin\Menu::page_caps() ) as $slug ) {
			if ( LW16_MENU_SLUG === $slug ) {
				$slug = 'lindenweg16';
			}
			$this->assertContains( $slug, $linked, "$slug fehlt in der ERP-Navigation" );
		}
	}

	public function test_jede_seite_hat_einen_platz_und_der_platz_gibt_es() {
		$sections = Navigation::sections();

		foreach ( Navigation::items() as $id => $item ) {
			list( $section, $tab ) = Navigation::place( $id );

			$this->assertArrayHasKey( $section, $sections, $id );

			// Alles außer dem Profilmenü hängt an einem Reiter.
			if ( 'profil' !== $section ) {
				$this->assertNotSame( '', $tab, "$id braucht einen Reiter" );
			}
		}
	}

	public function test_das_layout_nennt_nur_bekannte_seiten() {
		$items = Navigation::items();

		foreach ( array_keys( Navigation::layout() ) as $id ) {
			$this->assertArrayHasKey( $id, $items, "Layout nennt unbekannte Seite $id" );
		}
	}

	public function test_links_stehen_hoechstens_sechs_bereiche() {
		$rail = array_filter(
			Navigation::sections(),
			function ( $s ) {
				return $s[3];
			}
		);

		$this->assertLessThanOrEqual( 6, count( $rail ) );
	}

	public function test_die_plaetze_zeigen_nur_erlaubtes_und_lassen_leere_weg() {
		$tree = Navigation::sections_visible(
			function ( $perm ) {
				return 'verkauf.versand' === $perm;
			}
		);

		$this->assertSame( array( 'verkauf' ), array_keys( $tree ) );
		$this->assertSame( 'versand', $tree['verkauf'][0]['items'][0]['id'] );
	}

	public function test_seiten_eines_reiters_liegen_beieinander() {
		$tree = Navigation::sections_visible(
			function () {
				return true;
			}
		);

		$labels = array();
		foreach ( $tree['verkauf'] as $tab ) {
			$labels[] = $tab['label'];
		}

		$this->assertSame( array_unique( $labels ), $labels, 'Jeder Reiter nur einmal' );
		$this->assertContains( 'Aufträge', $labels );
	}

	public function test_keine_seite_ist_doppelt_eingetragen() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Erp/Navigation.php' );
		preg_match_all( "/self::item\( '([a-z0-9-]+)'/", $src, $m );

		$this->assertSame( array_unique( $m[1] ), $m[1], 'Eine Seite steht mehrfach in Navigation::items()' );
	}

	public function test_keine_funktion_in_erp_js_wird_durch_eine_variable_ueberdeckt() {
		// Eine „var clock“ neben „function clock()“ hat die Workflow-Seite lahmgelegt.
		$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/erp/erp.js' );

		preg_match_all( '/^\tfunction ([A-Za-z0-9_]+)\(/m', $js, $fn );
		preg_match_all( '/^\tvar ([A-Za-z0-9_]+)\s*=/m', $js, $vars );

		$this->assertSame( array(), array_values( array_intersect( $fn[1], $vars[1] ) ), 'Funktion und Variable mit demselben Namen' );
	}
}
