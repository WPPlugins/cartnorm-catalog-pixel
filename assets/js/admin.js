/**
 * Settings screen: select the feed URL / report on click for easy copying.
 */
( function () {
	'use strict';
	document.querySelectorAll( '.cartnorm-cp-copy' ).forEach( function ( el ) {
		el.addEventListener( 'focus', function () {
			el.select();
		} );
	} );
} )();
