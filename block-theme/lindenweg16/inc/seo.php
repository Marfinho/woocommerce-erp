<?php
/**
 * Meta-Beschreibung (Suchergebnis-Text), solange kein SEO-Plugin sie liefert.
 *
 * - Startseite: Text aus Design → Lindenweg16 (mit sinnvoller Vorgabe)
 * - Produkte: eigene Meta-Beschreibung (Feld „SEO“), sonst Kurzbeschreibung; Seiten/Beiträge: Auszug oder Textanfang
 * - Kategorien: Kategoriebeschreibung; Shop: eigener Satz
 *
 * Yoast, Rank Math, AIOSEO, SEOPress, The SEO Framework: Das Theme hält sich
 * raus. Jetpack SEO: Das Theme füllt nur dessen leere Beschreibung.
 *
 * @package Lindenweg16
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vorgabe für die Startseite.
 */
function lindenweg16_default_front_description(): string {
	return __( 'Ordnung für dein Rad: Der Haster Haken aus Haste – eine Holzschiene, viele Module für Helm, Schloss, Handschuhe und Werkzeug. Handgemacht von Lindenweg16.', 'lindenweg16' );
}

/**
 * Ist ein SEO-Plugin aktiv, das selbst Beschreibungen ausgibt?
 */
function lindenweg16_has_seo_plugin(): bool {
	return defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' );
}

/**
 * Jetpack SEO mit eigener Meta-Ausgabe aktiv?
 */
function lindenweg16_jetpack_seo_active(): bool {
	return class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'seo-tools' ) && apply_filters( 'jetpack_seo_meta_tags_enabled', true );
}

/**
 * Text kürzen: ohne HTML, Shortcodes und Zeilenumbrüche, höchstens ~155 Zeichen.
 *
 * @param string $text Rohtext.
 */
function lindenweg16_description_trim( string $text ): string {
	$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $text ) ) ) );

	if ( mb_strlen( $text ) > 158 ) {
		$text = rtrim( mb_substr( $text, 0, 155 ), " ,.;:–-" ) . '…';
	}

	return $text;
}

/**
 * Beschreibung für die aktuelle Seite (leer = keine).
 */
function lindenweg16_meta_description(): string {
	$text = '';

	if ( is_front_page() ) {
		$text = (string) get_theme_mod( 'lindenweg16_meta_description', '' );
		$text = '' !== trim( $text ) ? $text : lindenweg16_default_front_description();
	} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
		$text = __( 'Alle Sets und Module des Haster Haken: handgemachte Fahrrad-Organisation aus Haste. Schiene wählen, Module dazu – fertig ist die aufgeräumte Wand.', 'lindenweg16' );
	} elseif ( is_singular() ) {
		$post = get_post();
		if ( $post && 'product' === $post->post_type && '' !== trim( (string) get_post_meta( $post->ID, '_lw16_seo_desc', true ) ) ) {
			$text = (string) get_post_meta( $post->ID, '_lw16_seo_desc', true );
		} elseif ( $post ) {
			$text = 'product' === $post->post_type && '' !== trim( (string) $post->post_excerpt )
				? (string) $post->post_excerpt
				: ( has_excerpt( $post ) ? (string) $post->post_excerpt : (string) $post->post_content );
		}
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$text = (string) term_description();
	}

	/**
	 * Filtert die Meta-Beschreibung des Themes.
	 *
	 * @param string $text Beschreibung (ungekürzt).
	 */
	$text = (string) apply_filters( 'lindenweg16_meta_description', $text );

	return lindenweg16_description_trim( $text );
}

/**
 * Ausgabe im <head>, wenn weder SEO-Plugin noch Jetpack SEO zuständig ist.
 */
function lindenweg16_print_meta_description(): void {
	if ( lindenweg16_has_seo_plugin() || lindenweg16_jetpack_seo_active() ) {
		return;
	}

	$text = lindenweg16_meta_description();

	if ( '' !== $text ) {
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( $text ) );
	}
}
add_action( 'wp_head', 'lindenweg16_print_meta_description', 1 );

/**
 * Jetpack SEO: leere Beschreibung mit der des Themes füllen.
 *
 * @param mixed $meta Meta-Tags von Jetpack.
 * @return mixed
 */
function lindenweg16_jetpack_meta_description( $meta ) {
	if ( is_array( $meta ) && empty( $meta['description'] ) && ! lindenweg16_has_seo_plugin() ) {
		$text = lindenweg16_meta_description();
		if ( '' !== $text ) {
			$meta['description'] = $text;
		}
	}

	return $meta;
}
add_filter( 'jetpack_seo_meta_tags', 'lindenweg16_jetpack_meta_description' );

/**
 * Eigener Meta-Titel eines Produkts (Feld „SEO“ im Produkt), sonst der Standard.
 *
 * @param string $title Titel von WordPress.
 * @return string
 */
function lindenweg16_product_seo_title( $title ) {
	if ( lindenweg16_has_seo_plugin() || lindenweg16_jetpack_seo_active() || ! function_exists( 'is_product' ) || ! is_product() ) {
		return $title;
	}

	$own = trim( (string) get_post_meta( (int) get_queried_object_id(), '_lw16_seo_title', true ) );

	return '' !== $own ? $own : $title;
}
add_filter( 'pre_get_document_title', 'lindenweg16_product_seo_title', 20 );

/**
 * Feld „SEO“ im Produkt: Meta-Titel, Meta-Beschreibung, Fokus-Keyword.
 */
function lindenweg16_product_seo_box(): void {
	add_meta_box(
		'lw16-seo',
		__( 'SEO (Suchergebnis)', 'lindenweg16' ),
		static function ( $post ): void {
			wp_nonce_field( 'lw16_seo_box', 'lw16_seo_nonce' );
			$fields = array(
				'_lw16_seo_title'   => array( __( 'Meta-Titel (bis 60 Zeichen)', 'lindenweg16' ), 70 ),
				'_lw16_seo_desc'    => array( __( 'Meta-Beschreibung (bis 160 Zeichen)', 'lindenweg16' ), 200 ),
				'_lw16_seo_keyword' => array( __( 'Fokus-Keyword', 'lindenweg16' ), 60 ),
			);
			foreach ( $fields as $key => $def ) {
				printf(
					'<p><label for="%1$s"><strong>%2$s</strong></label><br><input type="text" class="widefat" id="%1$s" name="%1$s" maxlength="%3$d" value="%4$s"></p>',
					esc_attr( $key ),
					esc_html( $def[0] ),
					(int) $def[1],
					esc_attr( (string) get_post_meta( $post->ID, $key, true ) )
				);
			}
		},
		'product',
		'normal',
		'low'
	);
}
add_action( 'add_meta_boxes', 'lindenweg16_product_seo_box' );

/**
 * SEO-Felder des Produkts speichern.
 *
 * @param int $post_id Produkt.
 */
function lindenweg16_product_seo_save( $post_id ): void {
	if ( ! isset( $_POST['lw16_seo_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['lw16_seo_nonce'] ) ), 'lw16_seo_box' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	foreach ( array( '_lw16_seo_title', '_lw16_seo_desc', '_lw16_seo_keyword' ) as $key ) {
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}
}
add_action( 'save_post_product', 'lindenweg16_product_seo_save' );

/**
 * Sprechende Seitentitel für Startseite, Shop und Produktkategorien.
 *
 * @param string $title Titel von WordPress.
 * @return string
 */
function lindenweg16_page_seo_title( $title ) {
	if ( lindenweg16_has_seo_plugin() || lindenweg16_jetpack_seo_active() ) {
		return $title;
	}

	if ( is_front_page() ) {
		return __( 'Haster Haken: Wandhalter für dein Radzubehör | Lindenweg16', 'lindenweg16' );
	}

	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return __( 'Shop: Fahrrad-Wandsystem und Halter | Lindenweg16', 'lindenweg16' );
	}

	if ( function_exists( 'is_product_category' ) && is_product_category( 'module' ) ) {
		return __( 'Halter für Helm, Radschuhe und Brille | Lindenweg16', 'lindenweg16' );
	}

	if ( function_exists( 'is_product_category' ) && is_product_category( 'sets' ) ) {
		return __( 'Wandhalter-Sets für Radzubehör | Lindenweg16', 'lindenweg16' );
	}

	return $title;
}
add_filter( 'pre_get_document_title', 'lindenweg16_page_seo_title', 20 );

/**
 * Canonical für Übersichtsseiten – WordPress setzt ihn nur auf Einzelseiten.
 */
function lindenweg16_archive_canonical(): void {
	if ( lindenweg16_has_seo_plugin() || is_singular() || is_search() ) {
		return;
	}

	$url = '';

	if ( function_exists( 'is_shop' ) && is_shop() ) {
		$url = (string) get_permalink( wc_get_page_id( 'shop' ) );
	} elseif ( is_category() || is_tag() || is_tax() ) {
		$link = get_term_link( get_queried_object() );
		$url  = is_wp_error( $link ) ? '' : (string) $link;
	} elseif ( is_home() && ! is_front_page() ) {
		$url = (string) get_permalink( (int) get_option( 'page_for_posts' ) );
	}

	if ( '' === $url ) {
		return;
	}

	$page = (int) get_query_var( 'paged' );
	if ( $page > 1 ) {
		$url = trailingslashit( $url ) . 'page/' . $page . '/';
	}

	printf( '<link rel="canonical" href="%s">' . "\n", esc_url( $url ) );
}
add_action( 'wp_head', 'lindenweg16_archive_canonical', 2 );

/**
 * Testseiten gehören nicht in Suchmaschinen.
 *
 * @param array $robots Angaben für Suchmaschinen.
 * @return array
 */
function lindenweg16_noindex_test_pages( $robots ) {
	if ( is_page( 'startseite-test' ) ) {
		$robots['noindex'] = true;
	}

	return $robots;
}
add_filter( 'wp_robots', 'lindenweg16_noindex_test_pages' );

/**
 * Testseite aus der Sitemap nehmen.
 *
 * @param array  $args      Abfrage.
 * @param string $post_type Inhaltstyp.
 * @return array
 */
function lindenweg16_sitemap_pages( $args, $post_type ) {
	if ( 'page' === $post_type ) {
		$test = get_page_by_path( 'startseite-test' );
		if ( $test ) {
			$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), array( $test->ID ) );
		}
	}

	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'lindenweg16_sitemap_pages', 10, 2 );

/**
 * Keine Autorenliste in der Sitemap: Sie nennt nur Benutzernamen.
 *
 * @param mixed  $provider Anbieter.
 * @param string $name     Name.
 * @return mixed
 */
function lindenweg16_sitemap_no_users( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'lindenweg16_sitemap_no_users', 10, 2 );
