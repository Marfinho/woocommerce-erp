<?php
/**
 * SEO-Daten der Produkte: Längen, Eindeutigkeit, keine Lieferversprechen.
 *
 * @package Lindenweg16
 */

use PHPUnit\Framework\TestCase;
use Lindenweg16\Erp\ProduktSeoDaten;

require_once dirname( __DIR__ ) . '/includes/Erp/ProduktSeoDaten.php';

/**
 * Prüft die festen SEO-Texte.
 */
class ProduktSeoDatenTest extends TestCase {

	/**
	 * Titel höchstens 60 Zeichen, Beschreibung 120 bis 160, alle verschieden.
	 */
	public function test_laengen_und_eindeutigkeit() {
		$titles = array();
		$descs  = array();

		foreach ( ProduktSeoDaten::produkte() as $slug => $p ) {
			$this->assertLessThanOrEqual( 60, mb_strlen( $p['title'] ), $slug . ' Titel' );
			$this->assertGreaterThanOrEqual( 120, mb_strlen( $p['desc'] ), $slug . ' Beschreibung kurz' );
			$this->assertLessThanOrEqual( 160, mb_strlen( $p['desc'] ), $slug . ' Beschreibung lang' );
			$titles[] = $p['title'];
			$descs[]  = $p['desc'];
		}

		$this->assertCount( count( $titles ), array_unique( $titles ) );
		$this->assertCount( count( $descs ), array_unique( $descs ) );
	}

	/**
	 * Die Texte versprechen weder Lagerware noch eine Lieferfrist.
	 */
	public function test_keine_lager_oder_lieferversprechen() {
		foreach ( ProduktSeoDaten::produkte() as $slug => $p ) {
			$all = implode( ' ', array_map( 'strval', array_filter( $p, 'is_string' ) ) );
			$this->assertDoesNotMatchRegularExpression( '/48\s*h|auf Lager|lieferbar|Lieferzeit|Versand in|kostenlos/iu', $all, $slug );
		}
	}

	/**
	 * Jedes Produkt mit Texten hat Keyword, Schlagwörter und Bild-Alt.
	 */
	public function test_vollstaendige_eintraege() {
		foreach ( ProduktSeoDaten::produkte() as $slug => $p ) {
			$this->assertNotSame( '', $p['keyword'], $slug );
			if ( isset( $p['long'] ) ) {
				$this->assertNotEmpty( $p['tags'], $slug );
				$this->assertNotEmpty( $p['alt'], $slug );
				$this->assertGreaterThan( 500, mb_strlen( $p['long'] ), $slug );
			}
		}
	}
}
