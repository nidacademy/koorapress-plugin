/* Koora AutoWriter: OpenRouter model picker on the Settings screen. */
( function () {
	'use strict';

	// Live Generation panel: refresh while articles are being written in the background.
	var gen = document.getElementById( 'kaw-gen' );
	if ( gen && window.KAW && window.KAW.jobsNonce ) {
		var wasActive = parseInt( gen.dataset.active || '0', 10 ) > 0;
		var poll = function () {
			var body = new FormData();
			body.append( 'action', 'kaw_jobs' );
			body.append( '_ajax_nonce', window.KAW.jobsNonce );
			fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( ! res || ! res.success ) {
						return;
					}
					gen.innerHTML = res.data.html;
					var active = res.data.active > 0;
					if ( wasActive && ! active ) {
						// A job just finished: reload so stats and Recent articles update.
						window.location.reload();
						return;
					}
					wasActive = active;
					if ( active ) {
						setTimeout( poll, 4000 );
					}
				} )
				.catch( function () { setTimeout( poll, 8000 ); } );
		};
		if ( wasActive ) {
			setTimeout( poll, 3000 );
		}
	}

	var root = document.querySelector( '[data-kaw-model-picker]' );
	if ( ! root || ! window.KAW ) {
		return;
	}

	var input  = root.querySelector( '#kaw-model' );
	var btn    = root.querySelector( '[data-kaw-load]' );
	var panel  = root.querySelector( '.kaw-model-panel' );
	var search = root.querySelector( '[data-kaw-search]' );
	var sort   = root.querySelector( '[data-kaw-sort]' );
	var list   = root.querySelector( '[data-kaw-list]' );
	var foot   = root.querySelector( '[data-kaw-foot]' );
	var info   = root.querySelector( '[data-kaw-info]' );
	var models = null;

	function money( v ) {
		if ( ! v ) {
			return 'free';
		}
		return '$' + ( v < 1 ? v.toFixed( 2 ) : v.toFixed( v < 10 ? 2 : 1 ) );
	}

	function ctx( n ) {
		if ( ! n ) {
			return '';
		}
		return n >= 1000000 ? ( n / 1000000 ).toFixed( n % 1000000 ? 1 : 0 ) + 'M' : Math.round( n / 1000 ) + 'K';
	}

	// Rough cost of one ~700-word article: ~1.5K tokens in, ~1.3K tokens out.
	function perArticle( m ) {
		return ( m.in * 1500 + m.out * 1300 ) / 1000000;
	}

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	}

	function showInfo() {
		info.textContent = '';
		if ( ! models ) {
			return;
		}
		var m = models.find( function ( x ) {
			return x.id === input.value.trim();
		} );
		if ( ! m ) {
			if ( input.value.trim() ) {
				info.appendChild( el( 'span', 'kaw-badge is-amber', 'Model ID not found on OpenRouter' ) );
			}
			return;
		}
		info.appendChild( el( 'span', 'kaw-badge is-green', m.name ) );
		info.appendChild( el( 'span', 'kaw-badge', 'In ' + money( m.in ) + ' / Out ' + money( m.out ) + ' per 1M tokens' ) );
		if ( m.context ) {
			info.appendChild( el( 'span', 'kaw-badge', ctx( m.context ) + ' context' ) );
		}
		info.appendChild( el( 'span', 'kaw-badge is-blue', '≈ $' + perArticle( m ).toFixed( 4 ) + ' per article' ) );
	}

	function render() {
		var q     = search.value.trim().toLowerCase();
		var terms = q ? q.split( /\s+/ ) : [];
		var rows  = models.filter( function ( m ) {
			var hay = ( m.id + ' ' + m.name ).toLowerCase() + ( ! m.in && ! m.out ? ' free' : '' );
			return terms.every( function ( t ) {
				return hay.indexOf( t ) !== -1;
			} );
		} );

		if ( 'price' === sort.value ) {
			rows.sort( function ( a, b ) {
				return perArticle( a ) - perArticle( b );
			} );
		} else if ( 'context' === sort.value ) {
			rows.sort( function ( a, b ) {
				return b.context - a.context;
			} );
		}

		list.textContent = '';
		var shown = rows.slice( 0, 200 );
		shown.forEach( function ( m ) {
			var row = el( 'button', 'kaw-model-item' + ( m.id === input.value.trim() ? ' is-selected' : '' ) );
			row.type = 'button';
			row.setAttribute( 'role', 'option' );
			row.dataset.id = m.id;

			var left = el( 'span', 'kaw-model-main' );
			left.appendChild( el( 'span', 'kaw-model-name', m.name ) );
			left.appendChild( el( 'span', 'kaw-model-id', m.id ) );
			row.appendChild( left );

			var right = el( 'span', 'kaw-model-meta' );
			right.appendChild( el( 'span', 'kaw-model-price', ! m.in && ! m.out ? 'Free' : money( m.in ) + ' / ' + money( m.out ) ) );
			right.appendChild( el( 'span', 'kaw-model-ctx', ( m.context ? ctx( m.context ) + ' ctx · ' : '' ) + '≈$' + perArticle( m ).toFixed( 3 ) + '/article' ) );
			row.appendChild( right );
			list.appendChild( row );
		} );

		if ( ! rows.length ) {
			list.appendChild( el( 'div', 'kaw-model-empty', 'No models match “' + search.value + '”.' ) );
		}
		foot.textContent = 'Showing ' + shown.length + ' of ' + rows.length + ' matching · ' + models.length + ' models total · prices per 1M tokens (input / output)';
	}

	function open() {
		panel.hidden = false;
		render();
		search.focus();
		var sel = list.querySelector( '.is-selected' );
		if ( sel ) {
			sel.scrollIntoView( { block: 'nearest' } );
		}
	}

	function close() {
		panel.hidden = true;
	}

	function load( refresh ) {
		btn.disabled = true;
		btn.classList.add( 'is-loading' );
		btn.querySelector( 'span:last-child' ).textContent = 'Loading…';

		var body = new FormData();
		body.append( 'action', 'kaw_models' );
		body.append( '_ajax_nonce', window.KAW.nonce );
		if ( refresh ) {
			body.append( 'refresh', '1' );
		}

		return fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( res && res.data ? res.data : 'Request failed' );
				}
				models = res.data;
				showInfo();
				open();
			} )
			.catch( function ( err ) {
				info.textContent = '';
				info.appendChild( el( 'span', 'kaw-badge is-red', 'Could not load models: ' + err.message ) );
			} )
			.finally( function () {
				btn.disabled = false;
				btn.classList.remove( 'is-loading' );
				btn.querySelector( 'span:last-child' ).textContent = models ? 'Browse' : 'Load';
			} );
	}

	btn.addEventListener( 'click', function () {
		if ( models ) {
			panel.hidden ? open() : close();
		} else {
			load( false );
		}
	} );

	search.addEventListener( 'input', render );
	sort.addEventListener( 'change', render );

	list.addEventListener( 'click', function ( e ) {
		var row = e.target.closest( '.kaw-model-item' );
		if ( ! row ) {
			return;
		}
		input.value = row.dataset.id;
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		showInfo();
		close();
	} );

	input.addEventListener( 'input', showInfo );

	search.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			close();
			btn.focus();
		} else if ( 'Enter' === e.key ) {
			// Don't submit the settings form; pick the first match instead.
			e.preventDefault();
			var first = list.querySelector( '.kaw-model-item' );
			if ( first ) {
				first.click();
			}
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( ! panel.hidden && ! root.contains( e.target ) ) {
			close();
		}
	} );
} )();
