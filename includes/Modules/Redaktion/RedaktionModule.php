<?php
/**
 * Modul Redaktionsplan: Beiträge für Instagram planen und zum Termin veröffentlichen.
 *
 * - Rules.php      Arten, Grenzen, Zustandswechsel,
 * - Store.php      Tabelle redaktion_beitraege,
 * - Instagram.php  Schnittstelle von Instagram,
 * - Publisher.php  Zeitplan alle 5 Minuten,
 * - Erp/Pages/Redaktion.php  Seite im ERP.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Modules\Redaktion;

defined( 'ABSPATH' ) || exit;

use Lindenweg16\Core\Scheduler;

/**
 * Startet die Teile des Moduls.
 */
class RedaktionModule {

	/**
	 * Hooks registrieren.
	 */
	public function register() {
		add_action( Scheduler::HOOK_REDAKTION_TICK, array( Publisher::class, 'tick' ) );
	}
}
