/**
 * Google product category search field (category screens, settings).
 */
( function () {
	'use strict';
	var cfg = window.cartnormCpGpc;
	if ( ! cfg ) {
		return;
	}

	function bind( box ) {
		var search = box.querySelector( '.cartnorm-cp-gpc-search' );
		var hidden = box.querySelector( '.cartnorm-cp-gpc-id' );
		var list = box.querySelector( '.cartnorm-cp-gpc-list' );
		if ( ! search || ! hidden || ! list || search.dataset.bound ) {
			return;
		}
		search.dataset.bound = '1';
		var timer = null;
		var seq = 0;

		function close() {
			list.innerHTML = '';
			list.classList.remove( 'is-open' );
		}

		function choose( id, label ) {
			hidden.value = id;
			search.value = id ? id + ' – ' + label : '';
			close();
		}

		search.addEventListener( 'input', function () {
			var q = search.value.trim();
			if ( '' === q ) {
				hidden.value = '';
			}
			clearTimeout( timer );
			if ( q.length < 2 ) {
				close();
				return;
			}
			timer = setTimeout( function () {
				var mine = ++seq;
				var url = cfg.url + '?action=cartnorm_cp_gpc&nonce=' + encodeURIComponent( cfg.nonce ) + '&q=' + encodeURIComponent( q );
				fetch( url, { credentials: 'same-origin' } )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( res ) {
						if ( mine !== seq ) {
							return;
						}
						list.innerHTML = '';
						var items = res && res.success ? res.data : [];
						items.forEach( function ( it ) {
							var b = document.createElement( 'button' );
							b.type = 'button';
							b.className = 'cartnorm-cp-gpc-item';
							b.textContent = it.id + ' – ' + it.label;
							b.addEventListener( 'click', function () {
								choose( it.id, it.label );
							} );
							list.appendChild( b );
						} );
						list.classList.toggle( 'is-open', items.length > 0 );
					} )
					.catch( close );
			}, 250 );
		} );
		search.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				close();
			}
		} );
		document.addEventListener( 'click', function ( e ) {
			if ( ! box.contains( e.target ) ) {
				close();
			}
		} );
	}

	function scan() {
		document.querySelectorAll( '.cartnorm-cp-gpc-search' ).forEach( function ( el ) {
			bind( el.parentNode );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', scan );
	} else {
		scan();
	}
} )();
