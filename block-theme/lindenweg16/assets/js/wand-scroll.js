/**
 * Lindenweg16 – wand-scroll.js
 *
 * Steuert die Wand-Animation der Startseite. Das Pattern setzt die Klasse
 * .is-aktiv, wenn keine Bewegungsreduzierung gewünscht ist. Ohne diese Klasse
 * (oder ohne Skript) bleibt die fertige Wand sichtbar.
 */
( function () {
	'use strict';

	var spur = document.querySelector( '[data-lw16-wand]' );
	if ( ! spur ) {
		return;
	}

	var mq = window.matchMedia( '(prefers-reduced-motion: reduce)' );
	var buehne = spur.querySelector( '.lw16-wand__buehne' );
	var szene = spur.querySelector( '.lw16-wand__szene' );
	var stange = spur.querySelector( '.lw16-wand__stange' );
	var module = Array.prototype.slice.call( spur.querySelectorAll( '.lw16-wand__modul' ) );
	var textBox = spur.querySelector( '[data-lw16-wand-text]' );
	var elKicker = spur.querySelector( '[data-lw16-wand-zaehler]' );
	var elTitel = spur.querySelector( '[data-lw16-wand-titel]' );
	var elText = spur.querySelector( '[data-lw16-wand-beschreibung]' );
	var elPreis = spur.querySelector( '[data-lw16-wand-preis]' );
	var elAktionen = spur.querySelector( '[data-lw16-wand-aktionen]' );
	var bar = spur.querySelector( '[data-lw16-wand-bar]' );
	var schritte = [];

	try {
		schritte = JSON.parse( spur.getAttribute( 'data-schritte' ) || '[]' );
	} catch ( e ) {
		schritte = [];
	}
	if ( ! buehne || ! szene || schritte.length < module.length + 3 ) {
		spur.classList.remove( 'is-aktiv' );
		return;
	}

	var SZENE_H = 3000;
	var T0 = 0.08; // Stange beginnt
	var TR = 0.12; // Dauer Stange
	var T1 = 0.26; // erstes Modul
	var TM = 0.125; // Abstand der Module
	var cams = module.map( function ( m ) { return parseFloat( m.getAttribute( 'data-cy' ) ); } );
	var cur = 0;
	var target = 0;
	var raf = 0;
	var schritt = -1;
	var wechsel = 0;

	function clamp( x, a, b ) {
		return Math.min( b === undefined ? 1 : b, Math.max( a === undefined ? 0 : a, x ) );
	}
	function ease( t ) {
		return t * t * ( 3 - 2 * t );
	}

	function camY( p ) {
		var pts = [ [ 0, 300 ], [ T1, 300 ] ];
		cams.forEach( function ( cy, i ) {
			pts.push( [ T1 + TM * i + TM * 0.5, cy ] );
		} );
		pts.push( [ 1, cams[ cams.length - 1 ] + 120 ] );
		for ( var i = 1; i < pts.length; i++ ) {
			if ( p <= pts[ i ][ 0 ] ) {
				var a = pts[ i - 1 ];
				var b = pts[ i ];
				return a[ 1 ] + ( b[ 1 ] - a[ 1 ] ) * ease( clamp( ( p - a[ 0 ] ) / ( b[ 0 ] - a[ 0 ] ) ) );
			}
		}
		return pts[ pts.length - 1 ][ 1 ];
	}

	function setText( i ) {
		var s = schritte[ i ];
		elKicker.textContent = s.kicker || '';
		elTitel.textContent = s.titel || '';
		elText.textContent = s.text || '';
		elPreis.textContent = s.preis || '';
		elPreis.hidden = ! s.preis;
		elAktionen.textContent = '';
		[ [ s.url, s.link, 'is-style-primary' ], [ s.url2, s.link2, 'is-style-soft' ] ].forEach( function ( b ) {
			if ( ! b[ 0 ] || ! b[ 1 ] ) {
				return;
			}
			var wrap = document.createElement( 'div' );
			wrap.className = 'wp-block-button ' + b[ 2 ];
			var a = document.createElement( 'a' );
			a.className = 'wp-block-button__link wp-element-button';
			a.href = b[ 0 ];
			a.textContent = b[ 1 ];
			wrap.appendChild( a );
			elAktionen.appendChild( wrap );
		} );
	}

	function zeigeSchritt( i ) {
		if ( i === schritt ) {
			return;
		}
		var erste = schritt < 0;
		schritt = i;
		if ( erste ) {
			setText( i );
			return;
		}
		textBox.classList.add( 'is-wechsel' );
		window.clearTimeout( wechsel );
		wechsel = window.setTimeout( function () {
			setText( schritt );
			textBox.classList.remove( 'is-wechsel' );
		}, 160 );
	}

	function render( p ) {
		var w = buehne.clientWidth;
		var h = buehne.clientHeight;
		var breit = w >= 900;
		var kBasis = breit ? Math.min( 1.05, ( w * 0.6 ) / 1000, h / 820 ) : Math.min( 1.05, w / 940 );
		var mitteX = breit ? w * 0.67 : w * 0.5;
		var mitteY = breit ? 0.48 : 0.36;
		// Zum Schluss zieht die Kamera zurück und zeigt die ganze Wand.
		// Am Anfang steht die fertige Wand, dann baut sie sich neu auf.
		var z = Math.max( 1 - ease( clamp( ( p - 0.03 ) / 0.15 ) ), ease( clamp( ( p - 0.86 ) / 0.12 ) ) );
		var kGanz = Math.min( kBasis, ( h - ( breit ? 60 : 250 ) ) / 2000 );
		var k = kBasis + ( kGanz - kBasis ) * z;
		var cy = camY( p ) * ( 1 - z ) + 1330 * z;
		var mY = mitteY + ( ( breit ? 0.5 : 0.4 ) - mitteY ) * z;
		var ty = h * mY - cy * k;
		ty = Math.min( 0, Math.max( ty, h - SZENE_H * k ) );

		szene.style.setProperty( '--wand-k', k.toFixed( 4 ) );
		szene.style.setProperty( '--wand-x', ( mitteX - 600 * k ).toFixed( 1 ) + 'px' );
		szene.style.setProperty( '--wand-y', ty.toFixed( 1 ) + 'px' );

		var r = ease( clamp( ( p - T0 ) / TR ) );
		stange.style.opacity = 1;
		stange.style.transform = '';

		var last = -1;
		module.forEach( function ( m, i ) {
			var t = ease( clamp( ( p - ( T1 - 0.02 + TM * i ) ) / ( TM * 0.7 ) ) );
			var sicht = Math.max( t, 1 - ease( clamp( ( p - 0.04 ) / 0.11 ) ) );
			m.style.opacity = sicht;
			m.style.transform = 'translateY(' + ( ( 1 - sicht ) * -34 ).toFixed( 1 ) + 'px)';
			if ( t > 0.5 ) {
				last = i;
			}
		} );

		var s = p > 0.94 ? schritte.length - 1 : last >= 0 ? 2 + last : r > 0.5 ? 1 : 0;
		zeigeSchritt( s );
		bar.style.transform = 'scaleX(' + p.toFixed( 4 ) + ')';
	}

	function fortschritt() {
		var rect = spur.getBoundingClientRect();
		var weg = spur.offsetHeight - buehne.offsetHeight;
		return weg > 0 ? clamp( -rect.top / weg ) : 0;
	}

	function schleife() {
		cur += ( target - cur ) * 0.14;
		if ( Math.abs( target - cur ) < 0.0004 ) {
			cur = target;
		}
		render( cur );
		raf = cur !== target ? window.requestAnimationFrame( schleife ) : 0;
	}

	function beiScroll() {
		target = fortschritt();
		if ( ! raf ) {
			raf = window.requestAnimationFrame( schleife );
		}
	}

	function an() {
		spur.classList.add( 'is-aktiv' );
		window.addEventListener( 'scroll', beiScroll, { passive: true } );
		window.addEventListener( 'resize', beiScroll );
		target = cur = fortschritt();
		render( cur );
	}

	function aus() {
		spur.classList.remove( 'is-aktiv' );
		window.removeEventListener( 'scroll', beiScroll );
		window.removeEventListener( 'resize', beiScroll );
		[ stange ].concat( module ).forEach( function ( el ) {
			el.style.opacity = '';
			el.style.transform = '';
		} );
	}

	if ( ! mq.matches ) {
		an();
	}
	var aendert = function () {
		if ( mq.matches ) {
			aus();
		} else {
			an();
		}
	};
	if ( mq.addEventListener ) {
		mq.addEventListener( 'change', aendert );
	}
}() );
