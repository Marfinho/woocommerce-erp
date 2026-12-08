/**
 * Ruhige Stile: kleine Verknüpfungen zwischen Zeichnung und Liste.
 *
 * Montageplan: Zeigst du auf eine Zeile der Stückliste, leuchtet das Modul in
 * der Zeichnung auf – und umgekehrt.
 * Werkzeugwand: Module, die schon im Warenkorb liegen, füllen ihren Platz an
 * der Wand (Warenkorb über die Store API von WooCommerce).
 *
 * Ohne JavaScript bleibt alles lesbar und klickbar.
 */
( function () {
	'use strict';

	function verknuepfen( wurzel ) {
		var teile = wurzel.querySelectorAll( '[data-modul]' );

		function setzen( modul, an ) {
			teile.forEach( function ( el ) {
				if ( el.getAttribute( 'data-modul' ) === modul ) {
					el.classList.toggle( 'is-aktiv', an );
				}
			} );
		}

		teile.forEach( function ( el ) {
			var modul = el.getAttribute( 'data-modul' );
			[ 'mouseenter', 'focusin' ].forEach( function ( ev ) {
				el.addEventListener( ev, function () {
					setzen( modul, true );
				} );
			} );
			[ 'mouseleave', 'focusout' ].forEach( function ( ev ) {
				el.addEventListener( ev, function () {
					setzen( modul, false );
				} );
			} );
		} );
	}

	function wandFuellen( wand ) {
		if ( ! window.fetch ) {
			return;
		}

		var basis = ( window.wpApiSettings && window.wpApiSettings.root ) || ( wand.getAttribute( 'data-rest' ) || '/wp-json/' );

		window.fetch( basis + 'wc/store/v1/cart', { credentials: 'same-origin' } )
			.then( function ( antwort ) {
				return antwort.ok ? antwort.json() : null;
			} )
			.then( function ( warenkorb ) {
				if ( ! warenkorb || ! warenkorb.items ) {
					return;
				}

				var belegt = {};
				warenkorb.items.forEach( function ( item ) {
					var link = String( item.permalink || '' ).replace( /\/$/, '' );
					var slug = link.substring( link.lastIndexOf( '/' ) + 1 );
					belegt[ slug.split( '-' )[ 0 ] ] = true;
				} );

				var anzahl = 0;
				wand.querySelectorAll( '[data-modul]' ).forEach( function ( el ) {
					var voll = !! belegt[ el.getAttribute( 'data-modul' ) ];
					el.classList.toggle( 'is-belegt', voll );
					if ( voll && el.matches( '.lw16-wand__platz' ) ) {
						anzahl++;
					}
				} );

				var status = document.querySelector( '[data-wand-status]' );
				if ( status && anzahl ) {
					status.textContent = status.getAttribute( 'data-vorlage' ).replace( '%d', anzahl );
				}
			} )
			.catch( function () {} );
	}

	function start() {
		document.querySelectorAll( '[data-lw16-plan]' ).forEach( verknuepfen );
		document.querySelectorAll( '[data-lw16-wand]' ).forEach( function ( wand ) {
			verknuepfen( wand );
			wandFuellen( wand );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
