/**
 * Cartnorm Catalog & Pixel — browser events.
 *
 * Loads the Meta Pixel only when tracking is allowed (after consent where the shop needs it), fires the
 * page's events with an event ID and, when server events are on, hands the same event to the shop's own
 * endpoint so the Conversions API copy is counted once. Events waiting for consent are kept for the page
 * view and sent the moment consent is given.
 */
( function () {
	'use strict';

	var C = window.cartnormCp;
	if ( ! C || ! C.pixels || ! C.pixels.length ) {
		return;
	}

	var granted = false;
	var loaded = false;
	var waiting = [];
	var fired = {};
	var K = C.consent || {};

	function readCookie( name ) {
		var parts = document.cookie ? document.cookie.split( '; ' ) : [];
		for ( var i = 0; i < parts.length; i++ ) {
			var eq = parts[ i ].indexOf( '=' );
			if ( parts[ i ].substring( 0, eq ) === name ) {
				try {
					return decodeURIComponent( parts[ i ].substring( eq + 1 ).replace( /\+/g, ' ' ) );
				} catch ( e ) {
					return parts[ i ].substring( eq + 1 );
				}
			}
		}
		return null;
	}

	function writeCookie( name, value, days, domain ) {
		var expires = '';
		if ( days ) {
			var d = new Date();
			d.setTime( d.getTime() + days * 864e5 );
			expires = '; expires=' + d.toUTCString();
		}
		document.cookie = name + '=' + encodeURIComponent( value ) + expires + '; path=' + ( C.path || '/' ) + ( domain ? '; domain=' + domain : '' ) + '; SameSite=Lax' + ( 'https:' === location.protocol ? '; Secure' : '' );
	}

	function newId() {
		if ( window.crypto && window.crypto.randomUUID ) {
			return 'b.' + window.crypto.randomUUID().replace( /-/g, '' );
		}
		return 'b.' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2 ) + Math.random().toString( 36 ).slice( 2 );
	}

	// First-party ad cookies, kept even when the Pixel script itself is blocked (milliseconds, as Meta requires).
	function adCookies() {
		var now = Date.now();
		if ( ! readCookie( '_fbp' ) ) {
			writeCookie( '_fbp', 'fb.1.' + now + '.' + Math.floor( 1e9 + Math.random() * 9e9 ), 90 );
		}
		var m = /[?&]fbclid=([^&#]+)/.exec( location.search );
		if ( m ) {
			var click = decodeURIComponent( m[ 1 ] ).replace( /[^A-Za-z0-9_\-]/g, '' );
			var old = readCookie( '_fbc' );
			if ( click && ( ! old || old.split( '.' ).slice( 3 ).join( '.' ) !== click ) ) {
				writeCookie( '_fbc', 'fb.1.' + now + '.' + click, 90 );
			}
		}
	}

	function loadPixel() {
		if ( loaded ) {
			return;
		}
		loaded = true;
		/* eslint-disable */
		!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
		/* eslint-enable */
		if ( C.ldu ) {
			window.fbq( 'dataProcessingOptions', [ 'LDU' ], 0, 0 );
		}
		for ( var i = 0; i < C.pixels.length; i++ ) {
			window.fbq( 'init', C.pixels[ i ] );
		}
	}

	function toServer( ev ) {
		if ( ! C.rest || ! ev.rest ) {
			return;
		}
		var body = { e: ev.n, id: ev.id, url: location.href };
		for ( var k in ev.rest ) {
			if ( Object.prototype.hasOwnProperty.call( ev.rest, k ) ) {
				body[ k ] = ev.rest[ k ];
			}
		}
		var json = JSON.stringify( body );
		try {
			if ( navigator.sendBeacon && navigator.sendBeacon( C.rest, new Blob( [ json ], { type: 'text/plain' } ) ) ) {
				return;
			}
		} catch ( e ) {}
		if ( window.fetch ) {
			window.fetch( C.rest, { method: 'POST', body: json, headers: { 'Content-Type': 'text/plain' }, credentials: 'same-origin', keepalive: true } ).catch( function () {} );
		}
	}

	function fire( ev ) {
		ev.id = ev.id || newId();
		if ( fired[ ev.n + '|' + ev.id ] ) {
			return;
		}
		if ( ! granted ) {
			waiting.push( ev );
			return;
		}
		fired[ ev.n + '|' + ev.id ] = true;
		loadPixel();
		var data = ev.d || {};
		if ( ev.custom ) {
			window.fbq( 'trackCustom', ev.n, data, { eventID: ev.id } );
		} else {
			window.fbq( 'track', ev.n, data, { eventID: ev.id } );
		}
		toServer( ev );
	}

	// Events the server already sent (add to cart, registration) wait in a short-lived cookie.
	function pending() {
		var raw = readCookie( C.pending );
		if ( ! raw ) {
			return;
		}
		writeCookie( C.pending, '', -1 );
		if ( C.domain ) {
			writeCookie( C.pending, '', -1, C.domain ); // Set by the server with the site's cookie domain.
		}
		var list;
		try {
			list = JSON.parse( raw );
		} catch ( e ) {
			return;
		}
		if ( ! list || ! list.length ) {
			return;
		}
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ] && list[ i ].n && list[ i ].id ) {
				fire( { n: list[ i ].n, id: list[ i ].id, d: list[ i ].d || {}, custom: !! list[ i ].c } );
			}
		}
	}

	function grant() {
		if ( granted ) {
			return;
		}
		granted = true;
		if ( K.required ) {
			writeCookie( K.mirror, '1', 180 );
		}
		if ( loaded && window.fbq ) {
			window.fbq( 'consent', 'grant' ); // Consent given again after a revoke on the same page.
		}
		adCookies();
		var list = waiting;
		waiting = [];
		for ( var i = 0; i < list.length; i++ ) {
			fire( list[ i ] );
		}
	}

	function revoke() {
		if ( K.required ) {
			writeCookie( K.mirror, '0', 180 );
		}
		if ( granted && loaded && window.fbq ) {
			window.fbq( 'consent', 'revoke' );
		}
		granted = false;
	}

	// The shop's cookie banner: answers true (allowed), false (refused) or null (not answered / not found).
	function ask() {
		var s = K.source || 'auto';
		var auto = 'auto' === s;
		var service = K.service || 'facebook-pixel';
		try {
			if ( ( auto || 'borlabs' === s ) && window.BorlabsCookie ) {
				if ( window.BorlabsCookie.Consents && window.BorlabsCookie.Consents.hasConsent ) {
					return !! window.BorlabsCookie.Consents.hasConsent( service );
				}
				if ( window.BorlabsCookie.checkCookieConsent ) {
					return !! window.BorlabsCookie.checkCookieConsent( service );
				}
			}
			if ( ( auto || 'rcb' === s ) && window.consentApi && window.consentApi.consentSync ) {
				var r = window.consentApi.consentSync( service );
				if ( r && 'undefined' !== typeof r.cookieOptIn ) {
					return !! r.cookieOptIn;
				}
			}
			if ( ( auto || 'complianz' === s ) && 'function' === typeof window.cmplz_has_consent ) {
				// Only the visitor's own answer: in opt-out regions Complianz reports consent before any answer.
				if ( 'dismissed' !== readCookie( 'cmplz_banner-status' ) ) {
					return null;
				}
				var cm = readCookie( 'cmplz_marketing' );
				return 'allow' === cm ? true : ( 'deny' === cm ? false : null );
			}
			if ( ( auto || 'cookieyes' === s ) && 'function' === typeof window.getCkyConsent ) {
				var cky = window.getCkyConsent();
				if ( cky && cky.isUserActionCompleted ) {
					return !! ( cky.categories && cky.categories.advertisement );
				}
				return null;
			}
			if ( ( auto || 'wp_consent_api' === s ) && 'function' === typeof window.wp_has_consent && window.wp_consent_type ) {
				// Opt-in mode and the stored answer only: in opt-out mode wp_has_consent() is true before any answer.
				if ( 'optin' !== window.wp_consent_type ) {
					return null;
				}
				var wc = readCookie( ( ( window.consent_api && window.consent_api.cookie_prefix ) || 'wp_consent' ) + '_marketing' );
				return 'allow' === wc ? true : ( 'deny' === wc ? false : null );
			}
			if ( 'cookie' === s && K.cookie ) {
				var v = readCookie( K.cookie );
				if ( null === v ) {
					return null;
				}
				return '' !== v && ! /^(0|no|false|deny|denied|reject|rejected)$/i.test( v );
			}
		} catch ( e ) {}
		return null;
	}

	function check() {
		if ( ! K.required ) {
			grant();
			return;
		}
		var a = ask();
		if ( true === a ) {
			grant();
		} else if ( false === a && granted ) {
			revoke();
		} else if ( false === a && '1' === readCookie( K.mirror ) ) {
			writeCookie( K.mirror, '0', 180 );
		}
	}

	// Banner events (each tool has its own), plus a light poll for tools without events.
	document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
		var d = e && e.detail;
		if ( 'optin' !== window.wp_consent_type ) {
			setTimeout( check, 0 );
			return;
		}
		if ( d && 'allow' === d.marketing ) {
			grant();
		} else if ( d && 'deny' === d.marketing ) {
			revoke();
		}
	} );
	[ 'cmplz_status_change', 'cmplz_enable_category', 'cmplz_revoke', 'cookieyes_consent_update' ].forEach( function ( n ) {
		document.addEventListener( n, function () {
			setTimeout( check, 0 );
		} );
	} );
	[ 'borlabs-cookie-consent-saved', 'borlabs-cookie-after-init' ].forEach( function ( n ) {
		window.addEventListener( n, function () {
			setTimeout( check, 0 );
		} );
	} );
	if ( K.required && window.consentApi && window.consentApi.consent && ( 'auto' === K.source || 'rcb' === K.source ) ) {
		try {
			window.consentApi.consent( K.service || 'facebook-pixel' ).then( grant, function () {} );
		} catch ( e ) {}
	}

	// Classic and block add-to-cart (both leave the event in the cookie).
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'added_to_cart', pending );
	}
	document.body && document.body.addEventListener( 'wc-blocks_added_to_cart', pending );

	check();
	var events = C.events || [];
	for ( var i = 0; i < events.length; i++ ) {
		fire( events[ i ] );
	}
	pending();

	setInterval( function () {
		if ( document.hidden ) {
			return;
		}
		if ( ! granted ) {
			check();
		}
		pending();
	}, 1000 );

	// For other code (e.g. a Borlabs service opt-in snippet): cartnormCp.grant().
	C.grant = grant;
	C.revoke = revoke;
} )();
