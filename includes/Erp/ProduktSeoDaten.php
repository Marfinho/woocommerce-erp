<?php
/**
 * SEO-Texte der Shop-Produkte: Meta-Titel, Meta-Beschreibung, Fokus-Keyword,
 * Kurz- und Langtext, Schlagwörter, Bild-Alt.
 *
 * Schlüssel ist der Produkt-Slug. Die Texte machen keine Aussage zu Lager
 * oder Lieferfrist; die zeigt der Shop selbst aus dem ERP-Bestand.
 *
 * @package Lindenweg16
 */

namespace Lindenweg16\Erp;

defined( 'ABSPATH' ) || exit;

/**
 * Datenquelle für ProduktSeo.
 */
class ProduktSeoDaten {

	/**
	 * Gemeinsame Hinweise unter den Langtexten.
	 */
	const HINWEIS = '<p><strong>Gut zu wissen:</strong> Das System trägt bis 5 kg. Die Teile sind aus PLA gedruckt und für Innenräume gedacht. Ab etwa 33 °C Raumtemperatur kann PLA sich verformen, deshalb nicht hinter einer Scheibe in der Sonne oder in einem heißen Dachraum montieren.</p>';

	/**
	 * Einträge je Slug.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function produkte() {
		return array(
			'garage'                  => array(
				'title'    => 'GARAGE-Set Fahrrad-Wandhalterung | Lindenweg16',
				'desc'     => 'GARAGE-Set: Wandhalterung für Helm, Radschuhe und Zubehör. Holzschiene mit Helmhalter, Schuhhalter (SPD oder SPD-SL) und Ablage. Handgemacht in Haste.',
				'keyword'  => 'Fahrrad Wandhalterung',
				'short'    => '<p>Die modulare Wandhalterung für Fahrradzubehör: Das GARAGE-Set hält Helm, Radschuhe und Kleinkram an einem Platz griffbereit. Zum Set gehören Basismodul, Helmhalter, Schuhhalter (SPD oder SPD-SL) und Multifunktionsablage.</p>',
				'long'     => '<p>Das GARAGE-Set ist eine modulare Wandstation für Helm, Radschuhe und Zubehör. Das Basismodul bildet die senkrechte Holzschiene an der Wand. Daran hängen der Helmhalter, der Schuhhalter und die Multifunktionsablage. Alles hat einen festen Platz, ohne Suchen und ohne Stapeln.</p>
<p><strong>Enthaltene Teile</strong></p>
<ul>
<li>BSM – Basismodul (Holzschiene mit Wandankern)</li>
<li>HMHR – Helmhalter</li>
<li>SHR – Schuhhalter für ein Schuhsystem: SPD oder SPD-SL</li>
<li>MFA – Multifunktionsablage</li>
</ul>
<p><strong>SPD oder SPD-SL?</strong> SPD ist das Cleat-System für Mountainbike- und viele Gravel-Schuhe mit Schraubplatte im Profil. SPD-SL ist das Dreipunkt-System für Rennradschuhe. Wähle oben bei „Schuhsystem“ dein System. Die Auswahl gilt für den Schuhhalter im Set und steht in der Bestellung.</p>
<p><strong>Montage:</strong> Du schraubst die zwei Wandanker an die Wand (Abstand 900 mm), klickst die Schiene mit den vormontierten Haltern ein und klemmst die Module auf der Schiene fest. Sie lassen sich danach in der Höhe frei verschieben. Montagematerial gehört zum Set.</p>
' . self::HINWEIS . '
<p><strong>Nicht enthalten:</strong> Die abgebildete Sportausrüstung (Helm, Schuhe, Handschuhe, Brille, Flaschen) gehört nicht zum Set.</p>',
				'tags'     => array( 'Fahrrad Wandhalterung', 'Garage Ordnung', 'Helmhalter', 'Schuhhalter' ),
				'alt'      => 'GARAGE-Set: Wandhalterung für Fahrradzubehör mit Helmhalter, Schuhhalter und Multifunktionsablage an der Holzschiene',
				'galerie'  => 'GARAGE-Set Wandhalterung für Fahrradzubehör',
			),
			'full-stack'              => array(
				'title'    => 'FULL STACK – komplettes Fahrrad-Wandsystem | Lindenweg16',
				'desc'     => 'FULL STACK: Holzschiene mit Helm-, Schuh-, Brillen- und Flaschenhalter plus Multifunktionsablage. Das komplette Fahrrad-Wandsystem, handgemacht in Haste.',
				'keyword'  => 'Fahrrad Wandsystem',
				'short'    => '<p>Das FULL STACK Set ist die komplette Haster-Haken-Ausstattung: Holzschiene und alle fünf Module für Helm, Schuhe, Brille, Flasche und Kleinkram.</p>',
				'long'     => '<p>Das FULL STACK Set ist die komplette Haster-Haken-Ausstattung. Auf dem Basismodul bekommst du Brillenhalter, Flaschenhalter, Multifunktionsablage, Schuhhalter und Helmhalter. So baust du ein vollständiges, senkrechtes Ordnungssystem für Garage, Studio oder Eingangsbereich.</p>
<p><strong>Enthaltene Teile</strong></p>
<ul>
<li>BSM – Basismodul (Holzschiene mit Wandankern)</li>
<li>BHR – Brillenhalter</li>
<li>FHR – Flaschenhalter</li>
<li>MFA – Multifunktionsablage</li>
<li>SHR – Schuhhalter für ein Schuhsystem: SPD oder SPD-SL</li>
<li>HMHR – Helmhalter</li>
</ul>
<p><strong>SPD oder SPD-SL?</strong> Wähle oben bei „Schuhsystem“ dein System. Die Auswahl gilt für den Schuhhalter im Set und steht in der Bestellung.</p>
<p><strong>Für wen?</strong> Für alle, die gleich das ganze System wollen: eine Schiene, fünf Module, kein Nachkaufen. Brauchst du nur Helm, Schuhe und Ablage, passt das <a href="/produkt/garage/">GARAGE-Set</a> besser.</p>
' . self::HINWEIS . '
<p><strong>Nicht enthalten:</strong> Die abgebildete Sportausrüstung gehört nicht zum Set.</p>',
				'tags'     => array( 'Fahrrad Wandsystem', 'Garage Ordnung', 'Bike Gear' ),
				'alt'      => 'FULL STACK Set: Holzschiene mit Helmhalter, Schuhhalter, Brillenhalter, Flaschenhalter und Multifunktionsablage',
				'galerie'  => 'FULL STACK Set Fahrrad-Wandsystem',
			),
			'daily'                   => array(
				'title'    => 'DAILY-Set: Brillenhalter und Flaschenhalter | Lindenweg16',
				'desc'     => 'DAILY-Set: Holzschiene mit Brillenhalter und Flaschenhalter für Flur oder Garage. Brille und Bidon haben einen festen Platz. Handgemacht in Haste.',
				'keyword'  => 'Brillenhalter Flaschenhalter Wand',
				'short'    => '<p>Das DAILY-Set bringt Ordnung in deinen Alltag: Holzschiene, Brillenhalter und Flaschenhalter hängen dort, wo du sie brauchst.</p>',
				'long'     => '<p>Das DAILY-Set ist für den täglichen Weg ein und aus gedacht. Das Basismodul bildet die senkrechte Holzschiene, der Brillenhalter nimmt deine Brille auf und der Flaschenhalter parkt deine Trinkflasche. So entsteht eine schlanke Ablage direkt an der Wand: ankommen, ablegen, rausgehen. Passend für Flur, Apartment oder Home-Office.</p>
<p><strong>Enthaltene Teile</strong></p>
<ul>
<li>BSM – Basismodul (Holzschiene mit Wandankern)</li>
<li>BHR – Brillenhalter</li>
<li>FHR – Flaschenhalter</li>
</ul>
<p>Weitere Module wie <a href="/produkt/hmhr-helmhalter/">Helmhalter</a> oder <a href="/produkt/shr-schuhhalter/">Schuhhalter</a> klemmst du später auf dieselbe Schiene.</p>
' . self::HINWEIS,
				'tags'     => array( 'Brillenhalter', 'Flaschenhalter', 'Bike Gear' ),
				'alt'      => 'DAILY-Set: Holzschiene mit Brillenhalter und Flaschenhalter an der Wand',
				'galerie'  => 'DAILY-Set mit Brillenhalter und Flaschenhalter',
			),
			'base'                    => array(
				'title'    => 'BASE-Set: Holzschiene mit Brillenhalter | Lindenweg16',
				'desc'     => 'BASE-Set: Holzschiene mit zwei Wandankern und Brillenhalter als Einstieg in das modulare Wandsystem Haster Haken. Handgemacht in Haste.',
				'keyword'  => 'Brillenhalter Wand',
				'short'    => '<p>Das BASE-Set ist der Einstieg in den Haster Haken: Holzschiene mit Wandankern und Brillenhalter, später beliebig erweiterbar.</p>',
				'long'     => '<p>Mit dem BASE-Set legst du das Fundament für dein modulares Ordnungssystem. Es kombiniert das Basismodul mit dem Brillenhalter. Die vertikale Holzschiene und die zwei Wandanker bilden die Achse, an der später weitere Module Platz finden. Für alle, die klein anfangen und Schritt für Schritt ausbauen wollen.</p>
<p><strong>Enthaltene Teile</strong></p>
<ul>
<li>BSM – Basismodul (Holzschiene mit Wandankern)</li>
<li>BHR – Brillenhalter</li>
</ul>
' . self::HINWEIS,
				'tags'     => array( 'Brillenhalter', 'Bike Gear' ),
				'alt'      => 'BASE-Set: Holzschiene mit Brillenhalter an der Wand',
				'galerie'  => 'BASE-Set mit Brillenhalter',
			),
			'bsm-basismodul'          => array(
				'title'    => 'Basismodul: Holzschiene für die Wand | Lindenweg16',
				'desc'     => 'Basismodul BSM: Holzschiene aus Buche mit zwei Wandankern und Montagematerial. Die Tragschiene für alle Haster-Haken-Module. Handgemacht in Haste.',
				'keyword'  => 'Holzschiene Wandmontage',
				'short'    => '<p>Das Basismodul BSM ist die Tragschiene deines Haster-Haken-Systems: zwei Wandanker, Montagematerial und die senkrechte Holzschiene.</p>',
				'long'     => '<p>Das Basismodul BSM ist das Herzstück deines Setups. Es besteht aus zwei gedruckten Wandankern, dem Montagematerial und einer senkrechten Holzschiene aus Buche (Ø 20 mm, 100 cm). An dieser Schiene hängst du Helmhalter, Schuhhalter, Brillenhalter, Flaschenhalter und Multifunktionsablage nach Bedarf.</p>
<p><strong>Montage:</strong> Zwei Wandanker im Abstand von 900 mm anschrauben, die Schiene mit den vormontierten Haltern einklicken, Module aufklemmen. Die Module lassen sich in der Höhe frei verschieben.</p>
' . self::HINWEIS . '
<p>Du kannst jederzeit erweitern: zum Beispiel mit dem <a href="/produkt/hmhr-helmhalter/">Helmhalter</a> oder der <a href="/produkt/mfa-multifunktionsablage/">Multifunktionsablage</a>.</p>',
				'tags'     => array( 'Holzschiene', 'Wandmontage', 'Fahrrad Wandhalterung' ),
				'alt'      => 'Haster Haken Basismodul: Holzschiene aus Buche mit zwei Wandankern',
				'galerie'  => 'Haster Haken Basismodul Holzschiene',
			),
			'hmhr-helmhalter'         => array(
				'title'    => 'Fahrradhelm Wandhalter – Helmhalter HMHR | Lindenweg16',
				'desc'     => 'Helmhalter HMHR für die Wand: Der Fahrradhelm hängt trocken, belüftet und ohne gequetschte Polster an der Haster-Haken-Schiene. Handgemacht in Haste.',
				'keyword'  => 'Helmhalter Wand Fahrrad',
				'short'    => '<p>Der HAKEN HMHR hält deinen Helm sicher, formschonend und sichtbar – statt ihn irgendwo abzulegen.</p>',
				'long'     => '<p>Der HAKEN HMHR ist dafür gemacht, Helme ernst zu nehmen. Die Auflagefläche unterstützt den Helm so, dass Polster und Riemen nicht gequetscht werden und trotzdem alles stabil sitzt. Ob Bike-, Skate- oder Cityhelm: An der Haster-Haken-Schiene hängt er trocken, gut belüftet und immer in Sichtweite.</p>
<p>Der Helmhalter wird auf die Holzschiene des <a href="/produkt/bsm-basismodul/">Basismoduls</a> geklemmt und lässt sich in der Höhe frei verschieben. Ohne Schiene hängt er nicht an der Wand; im <a href="/produkt/garage/">GARAGE-Set</a> ist beides enthalten.</p>
' . self::HINWEIS,
				'tags'     => array( 'Helmhalter', 'Fahrrad Wandhalterung', 'Bike Gear' ),
				'alt'      => 'Haster Haken Helmhalter HMHR mit Fahrradhelm an der Holzschiene',
				'galerie'  => 'Haster Haken Helmhalter HMHR',
			),
			'shr-schuhhalter'         => array(
				'title'    => 'Radschuhe Wandhalter für SPD und SPD-SL | Lindenweg16',
				'desc'     => 'Schuhhalter SHR für Radschuhe an der Wand: als SPD-Version für MTB und Gravel oder SPD-SL für Rennrad. Schuhe trocknen luftig. Handgemacht in Haste.',
				'keyword'  => 'Radschuhe Wandhalter',
				'short'    => '<p>Der HAKEN SHR hält deine Radschuhe – ob Gravel/MTB mit SPD oder Rennrad mit SPD-SL – formstabil, trocken und griffbereit an der Wand.</p>',
				'long'     => '<p>Der HAKEN SHR gibt deinen Radschuhen einen festen Platz an der Haster-Haken-Schiene – statt eines Haufens im Flur. Es gibt ihn in zwei Ausführungen, jeweils mit eigener, auf den Schuh abgestimmter Haltekontur: <strong>SPD</strong> für Gravel- und MTB-Schuhe mit Zwei-Loch-Cleats und <strong>SPD-SL</strong> für Rennradschuhe mit Drei-Loch-Cleats.</p>
<p>Die Schuhe hängen stabil über dem Boden, ohne sich zu verformen, und bekommen rundum Luft, damit sie nach einer nassen Ausfahrt schnell trocknen. Wähle oben das Schuhsystem, das zu deinen Cleats passt.</p>
<p>Der Schuhhalter wird auf die Holzschiene des <a href="/produkt/bsm-basismodul/">Basismoduls</a> geklemmt. Im <a href="/produkt/garage/">GARAGE-Set</a> ist er mit Schiene, Helmhalter und Ablage enthalten.</p>
' . self::HINWEIS,
				'tags'     => array( 'Schuhhalter', 'Radschuhe', 'SPD', 'SPD-SL' ),
				'alt'      => 'Haster Haken Schuhhalter SHR mit Radschuhen an der Holzschiene',
				'galerie'  => 'Haster Haken Schuhhalter SHR für Radschuhe',
			),
			'fhr-flaschenhalter'      => array(
				'title'    => 'Flaschenhalter Wand für Bidon – FHR | Lindenweg16',
				'desc'     => 'Flaschenhalter FHR für die Wand: Bidon oder Trinkflasche hängen fest an der Haster-Haken-Schiene, ohne zu wackeln. Handgemacht in Haste.',
				'keyword'  => 'Flaschenhalter Wand',
				'short'    => '<p>Der HAKEN FHR parkt deine Trinkflasche oder deinen Bidon stabil an der Wand und sorgt dafür, dass sie nicht mehr im Weg steht.</p>',
				'long'     => '<p>Mit dem HAKEN FHR bekommt deine Flasche einen festen Platz. Der Halter nimmt Bidons, Trinkflaschen oder Pfandflaschen sicher auf, ohne zu wackeln oder zu klappern. Ideal für Bike-Garage, Hauswirtschaftsraum oder Werkstatt: Statt lose herumzurollen, hängt deine Flasche ordentlich an der Haster-Haken-Schiene.</p>
<p>Der Flaschenhalter wird auf die Holzschiene des <a href="/produkt/bsm-basismodul/">Basismoduls</a> geklemmt. Zusammen mit dem Brillenhalter bildet er das <a href="/produkt/daily/">DAILY-Set</a>.</p>
' . self::HINWEIS,
				'tags'     => array( 'Flaschenhalter', 'Bidon', 'Bike Gear' ),
				'alt'      => 'Haster Haken Flaschenhalter FHR mit Trinkflasche an der Holzschiene',
				'galerie'  => 'Haster Haken Flaschenhalter FHR',
			),
			'bhr-brillenhalter'       => array(
				'title'    => 'Brillenhalter Wand für Radbrillen – BHR | Lindenweg16',
				'desc'     => 'Brillenhalter BHR für die Wand: Rad-, Sonnen- oder Skibrille liegt sicher und ohne Druckstellen an der Haster-Haken-Schiene. Handgemacht in Haste.',
				'keyword'  => 'Brillenhalter Wand',
				'short'    => '<p>Der HAKEN BHR hält deine Brille sicher, griffbereit und ohne Druckstellen – im Flur, in der Garage oder an der Werkbank.</p>',
				'long'     => '<p>Der HAKEN BHR ist dein Parkplatz für alles, was du vor dem Ride vor die Nase setzt: Radbrille, Goggle, Sonnenbrille. Durch die Form liegt die Brille sicher, ohne Druckstellen auf Bügeln oder Gläsern zu hinterlassen. An der Haster-Haken-Schiene hast du sie immer dort, wo du sie brauchst.</p>
<p>Der Brillenhalter wird auf die Holzschiene des <a href="/produkt/bsm-basismodul/">Basismoduls</a> geklemmt. Im <a href="/produkt/daily/">DAILY-Set</a> ist er zusammen mit dem Flaschenhalter enthalten.</p>
' . self::HINWEIS,
				'tags'     => array( 'Brillenhalter', 'Radbrille', 'Bike Gear' ),
				'alt'      => 'Haster Haken Brillenhalter BHR mit Radbrille an der Holzschiene',
				'galerie'  => 'Haster Haken Brillenhalter BHR',
			),
			'mfa-multifunktionsablage' => array(
				'title'    => 'Multifunktionsablage für die Wand – MFA | Lindenweg16',
				'desc'     => 'Multifunktionsablage MFA: flache Ablage für Gels, Riegel, Handy und Schlüssel an der Haster-Haken-Schiene, 220 × 102 mm. Handgemacht in Haste.',
				'keyword'  => 'Ablage Fahrrad Wand',
				'short'    => '<p>Die HAKEN MFA ist die kleine Ablage an deiner Schiene: Gels, Riegel, Handy oder Schlüssel liegen griffbereit, wenn du zur Tour aufbrichst.</p>',
				'long'     => '<p>Die HAKEN MFA – Multifunktionsablage – ist eine flache Ablage für alles, was vor der Ausfahrt in die Trikottasche wandert: Energiegels, Riegel, Handy, Schlüssel oder Sonnenbrille. Sie wird wie jedes Haster-Haken-Modul an der Holzschiene des <a href="/produkt/bsm-basismodul/">Basismoduls</a> befestigt und lässt sich frei in der Höhe verschieben.</p>
<p>Maße: ca. 220 × 102 mm · Gewicht: 18 g<br>Handgefertigt in Haste.</p>
<p>Die Ablage ist Teil des <a href="/produkt/garage/">GARAGE-Sets</a> und des <a href="/produkt/full-stack/">FULL STACK Sets</a>.</p>
' . self::HINWEIS,
				'tags'     => array( 'Ablage', 'Bike Gear', 'Fahrrad Wandhalterung' ),
				'alt'      => 'Haster Haken Multifunktionsablage MFA mit Handy und Riegeln an der Holzschiene',
				'galerie'  => 'Haster Haken Multifunktionsablage MFA',
			),
			'gutschein'               => array(
				'title'    => 'Geschenkgutschein für Fahrrad-Ordnung | Lindenweg16',
				'desc'     => 'Geschenkgutschein von Lindenweg16: Der Beschenkte sucht sich Module und Sets des Haster Haken selbst aus. Ideal für Radfahrer.',
				'keyword'  => 'Gutschein Fahrradzubehör',
			),
		);
	}

	/**
	 * Texte der Warengruppen (Slug → Beschreibung).
	 *
	 * @return array<string,string>
	 */
	public static function kategorien() {
		return array(
			'module' => 'Module für den Haster Haken: Helmhalter, Schuhhalter, Brillenhalter, Flaschenhalter und Multifunktionsablage. Sie klemmen auf die Holzschiene des Basismoduls und lassen sich frei verschieben. Handgemacht in Haste.',
			'sets'   => 'Sets des Haster Haken: Holzschiene und passende Module in einem Paket, zum Beispiel das GARAGE-Set für Helm, Radschuhe und Zubehör. Handgemacht in Haste.',
		);
	}
}
