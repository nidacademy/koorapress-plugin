/* KooraPress Plugin admin: model pickers, image providers, Generate form, live Generation panel. */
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

	if ( ! window.KAW ) {
		return;
	}

	// One model list shared by every picker on the page.
	var models = null;
	var modelsLoading = null;
	/* Models of the connected Text AI providers (1.1.7), for the model switcher lists. */
	var directModels = null;
	// A key connected or removed on this page changes the list: load it again next time (1.1.23).
	document.addEventListener( 'kaw-providers', function () {
		directModels = null;
	} );
	function fetchDirectModels() {
		if ( directModels ) {
			return Promise.resolve( directModels );
		}
		var body = new FormData();
		body.append( 'action', 'kaw_switch_models' );
		body.append( '_ajax_nonce', window.KAW.nonce );
		return fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				directModels = res && res.success ? res.data : [];
				return directModels;
			} )
			.catch( function () {
				directModels = [];
				return directModels;
			} );
	}

	function fetchModels( refresh ) {
		if ( models && ! refresh ) {
			return Promise.resolve( models );
		}
		if ( modelsLoading ) {
			return modelsLoading;
		}
		var body = new FormData();
		body.append( 'action', 'kaw_models' );
		body.append( '_ajax_nonce', window.KAW.nonce );
		if ( refresh ) {
			body.append( 'refresh', '1' );
		}
		modelsLoading = fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					throw new Error( res && res.data ? res.data : 'Request failed' );
				}
				models = res.data;
				return models;
			} )
			.finally( function () {
				modelsLoading = null;
			} );
		return modelsLoading;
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

	document.querySelectorAll( '[data-kaw-model-picker]' ).forEach( picker );
	document.querySelectorAll( '[data-kaw-multi-picker]' ).forEach( multiPicker );
	document.querySelectorAll( '[data-kaw-img-picker]' ).forEach( imagePicker );
	providers();
	document.querySelectorAll( '[data-kaw-tmodel]' ).forEach( textModelField );
	document.querySelectorAll( '[data-kaw-lsel]' ).forEach( logoSelect );
	notesToggle();
	genFrom();
	document.querySelectorAll( '[data-kaw-feedpick]' ).forEach( feedPick );
	drawers();
	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( '[data-kaw-unlock]' );
		if ( b && b.closest( '.kaw-wizard' ) ) {
			b.closest( '.kaw-wizard' ).classList.remove( 'is-locked' ); // 1.1.28: show the automation steps again.
		}
	} );
	scheduler();
	wizards();
	myLinks();

	/* Settings → My links: add and remove rows. */
	function myLinks() {
		var box = document.querySelector( '[data-kaw-mylinks]' );
		if ( ! box ) {
			return;
		}
		var rows  = box.querySelector( '[data-kaw-mylinks-rows]' );
		var tpl   = box.querySelector( '[data-kaw-mylink-template]' );
		var empty = box.querySelector( '[data-kaw-mylinks-empty]' );
		var next  = parseInt( box.dataset.next || '0', 10 );
		var sync  = function () {
			empty.hidden = rows.children.length > 0;
		};
		box.querySelector( '[data-kaw-mylink-add]' ).addEventListener( 'click', function () {
			var wrap = document.createElement( 'div' );
			wrap.innerHTML = tpl.innerHTML.replace( /__i__/g, String( next++ ) );
			var row = wrap.firstElementChild;
			rows.appendChild( row );
			row.querySelector( 'input' ).focus();
			sync();
		} );
		rows.addEventListener( 'click', function ( e ) {
			var x = e.target.closest( '[data-kaw-mylink-remove]' );
			if ( x ) {
				x.closest( '[data-kaw-mylink]' ).remove();
				sync();
			}
		} );
	}

	/* Step-by-step screens (Generate, Automation): one step at a time, Back / Next, review at the end. */
	function wizards() {
		document.querySelectorAll( '[data-kaw-wizard]' ).forEach( function ( wz ) {
			var steps  = [].slice.call( wz.querySelectorAll( '.kaw-step' ) );
			var nav    = wz.querySelector( '[data-kaw-wnav]' );
			var prev   = wz.querySelector( '[data-kaw-prev]' );
			var next   = wz.querySelector( '[data-kaw-next]' );
			var finish = wz.querySelector( '[data-kaw-finish]' );
			var count  = wz.querySelector( '[data-kaw-wcount]' );
			var key    = 'kaw-wiz-' + wz.dataset.kawWizard;
			var cur    = 0;
			var items  = [];
			if ( ! steps.length || ! nav ) {
				return;
			}
			try {
				var saved = parseInt( window.sessionStorage.getItem( key ), 10 );
				if ( saved >= 0 && saved < steps.length ) {
					cur = saved;
				}
			} catch ( e ) {}

			steps.forEach( function ( st, i ) {
				var li = el( 'li' );
				var b  = el( 'button' );
				b.type = 'button';
				b.appendChild( el( 'span', 'kaw-wnum', String( i + 1 ) ) );
				b.appendChild( el( 'span', 'kaw-wlabel', st.dataset.title ) );
				b.title = st.dataset.title;
				b.addEventListener( 'click', function () {
					go( i );
				} );
				li.appendChild( b );
				nav.appendChild( li );
				items.push( li );
			} );
			wz.classList.add( 'is-ready' );

			// Generate: after sending, the page reloads with an empty form, so start again at
			// step 1 and point at the new article in the Generation panel.
			if ( 'generate' === wz.dataset.kawWizard ) {
				var gform = wz.querySelector( 'form' );
				if ( gform ) {
					gform.addEventListener( 'submit', function () {
						try {
							window.sessionStorage.setItem( key, '0' );
							window.sessionStorage.setItem( 'kaw-gen-sent', '1' );
						} catch ( e ) {}
					} );
				}
				var sent = false;
				try {
					sent = '1' === window.sessionStorage.getItem( 'kaw-gen-sent' );
					window.sessionStorage.removeItem( 'kaw-gen-sent' );
				} catch ( e ) {}
				if ( sent ) {
					cur = 0;
					var fresh = document.querySelector( '.kaw-job.is-queued, .kaw-job.is-running' );
					if ( fresh ) {
						fresh.classList.add( 'is-new' );
						var r = fresh.getBoundingClientRect();
						if ( r.top > window.innerHeight || r.bottom < 0 ) {
							fresh.scrollIntoView( { block: 'center' } );
						}
					}
				}
			}

			function go( i, scroll ) {
				cur = Math.max( 0, Math.min( steps.length - 1, i ) );
				var last = cur === steps.length - 1;
				steps.forEach( function ( st, j ) {
					st.classList.toggle( 'is-current', j === cur );
				} );
				items.forEach( function ( li, j ) {
					li.className = j < cur ? 'is-done' : ( j === cur ? 'is-current' : '' );
				} );
				prev.disabled = 0 === cur;
				next.hidden   = last;
				finish.hidden = ! last;
				count.textContent = 'Step ' + ( cur + 1 ) + ' of ' + steps.length;
				if ( last ) {
					summary();
				}
				try {
					window.sessionStorage.setItem( key, String( cur ) );
				} catch ( e ) {}
				if ( scroll && wz.getBoundingClientRect().top < 0 ) {
					wz.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			}

			next.addEventListener( 'click', function () {
				var bad = [].slice.call( steps[ cur ].querySelectorAll( 'input, select, textarea' ) ).filter( function ( f ) {
					return f.willValidate && ! f.checkValidity();
				} );
				if ( bad.length ) {
					bad[ 0 ].reportValidity();
					return;
				}
				go( cur + 1, true );
			} );
			prev.addEventListener( 'click', function () {
				go( cur - 1, true );
			} );
			// A required field on another step: jump there so the browser can show the message.
			wz.addEventListener( 'invalid', function ( e ) {
				var st = e.target.closest( '.kaw-step' );
				if ( st && steps.indexOf( st ) !== cur ) {
					go( steps.indexOf( st ) );
				}
			}, true );

			function value( field ) {
				var box = field.children[ 1 ];
				if ( ! box ) {
					return '';
				}
				var fixed = box.matches( '[data-kaw-review]' ) ? box : box.querySelector( '[data-kaw-review]' ); // A value with its own short form.
				if ( fixed ) {
					return fixed.getAttribute( 'data-kaw-review' );
				}
				var one = box.querySelector( '[data-kaw-multi-picker][data-single]' ); // One-model picker (1.1.14).
				if ( one ) {
					var mv = one.querySelector( '[data-kaw-mm-value]' ).value.trim().replace( /^openrouter::/, '' );
					var me = one.querySelector( '[data-kaw-mm-empty]' );
					return mv || ( me ? me.textContent.trim() : '—' );
				}
				var radio = box.querySelector( 'input[type=radio]:checked' );
				if ( radio ) {
					var strong = radio.closest( 'label' ).querySelector( 'strong' );
					return strong ? strong.textContent.trim() : radio.value;
				}
				var parts = [];
				var asked = false; // The field has a box to fill (an empty one shows "—", not its help text).
				box.querySelectorAll( 'select' ).forEach( function ( s ) {
					if ( s.closest( '.kaw-model-panel' ) ) {
						return; // The model browser's own sort menu.
					}
					if ( s.selectedIndex >= 0 ) {
						parts.push( s.options[ s.selectedIndex ].text );
					}
				} );
				box.querySelectorAll( '.kaw-switch' ).forEach( function ( sw ) {
					var cb = sw.querySelector( 'input[type=checkbox]' );
					parts.push( ( cb && cb.checked ? 'On' : 'Off' ) + ': ' + sw.textContent.trim() );
				} );
				var inline = box.querySelector( '.kaw-inline-fields' );
				if ( inline && ! box.querySelector( 'select' ) ) {
					var c = inline.cloneNode( true );
					c.querySelectorAll( 'input' ).forEach( function ( inp ) {
						inp.replaceWith( document.createTextNode( inp.value ) );
					} );
					parts.push( c.textContent.replace( /\s+/g, ' ' ).trim() );
				} else {
					box.querySelectorAll( 'input[type=text], input[type=number], input:not([type])' ).forEach( function ( inp ) {
						if ( inp.disabled ) {
							return;
						}
						asked = true;
						if ( inp.value ) {
							parts.push( inp.value );
						} else if ( /^(Default|Model)/.test( inp.placeholder ) ) {
							parts.push( inp.placeholder );
						}
					} );
				}
				box.querySelectorAll( 'textarea' ).forEach( function ( ta ) {
					var v = ta.value.trim();
					var lines = v ? v.split( /\n+/ ).length : 0;
					parts.push( ! v ? '—' : ( lines > 2 ? lines + ' lines' : ( v.length > 70 ? v.slice( 0, 70 ) + '…' : v ) ) );
				} );
				if ( ! parts.length && asked ) {
					parts.push( '—' );
				}
				if ( ! parts.length ) {
					parts.push( box.textContent.replace( /\s+/g, ' ' ).replace( /(Manage RSS feeds|Open Schedule) →/, '' ).trim() );
				}
				return parts.join( ' · ' );
			}

			function summary() {
				var box = steps[ steps.length - 1 ].querySelector( '[data-kaw-summary]' );
				if ( ! box ) {
					return;
				}
				box.textContent = '';
				steps.slice( 0, -1 ).forEach( function ( st, i ) {
					var fields = [].slice.call( st.querySelectorAll( '.kaw-field' ) ).filter( function ( f ) {
						var pub = f.closest( '.kaw-pub' );
						if ( pub && f.closest( pub.classList.contains( 'is-plan' ) ? '.kaw-pub-hand' : '.kaw-pub-plan' ) ) {
							return false; // The Publishing values not in use.
						}
						return ! f.closest( '[hidden]' );
					} );
					if ( ! fields.length && ! st.dataset.summary ) {
						return;
					}
					var sec  = el( 'div', 'kaw-review-sec' );
					var head = el( 'div', 'kaw-review-head' );
					head.appendChild( el( 'strong', '', ( i + 1 ) + '. ' + st.dataset.title ) );
					var edit = el( 'button', 'kaw-link-btn', 'Edit' );
					edit.type = 'button';
					edit.addEventListener( 'click', function () {
						go( i, true );
					} );
					head.appendChild( edit );
					sec.appendChild( head );
					var dl = el( 'dl' );
					if ( ! fields.length ) {
						dl.appendChild( el( 'dt', '', st.dataset.title ) );
						dl.appendChild( el( 'dd', '', st.dataset.summary ) );
					}
					fields.forEach( function ( f ) {
						var label = f.children[ 0 ] ? f.children[ 0 ].textContent.trim() : '';
						dl.appendChild( el( 'dt', '', label ) );
						dl.appendChild( el( 'dd', '', value( f ) || '—' ) );
					} );
					sec.appendChild( dl );
					box.appendChild( sec );
				} );
			}

			go( cur );
		} );
	}

	/* Schedule: day columns with removable time chips, an add-slot row and Clear all. */
	function scheduler() {
		// Tabs: one automation's card at a time.
		var tabs = document.querySelector( '[data-kaw-sched-tabs]' );
		if ( tabs ) {
			var links = tabs.querySelectorAll( '[data-kaw-sched-tab]' );
			var show  = function ( id ) {
				links.forEach( function ( l ) {
					l.classList.toggle( 'is-active', l.dataset.kawSchedTab === id );
				} );
				document.querySelectorAll( '[data-kaw-sched]' ).forEach( function ( c ) {
					c.hidden = c.dataset.kawSched !== id;
				} );
				try {
					window.sessionStorage.setItem( 'kaw-sched-tab', id );
				} catch ( e ) {}
			};
			links.forEach( function ( l ) {
				l.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					show( l.dataset.kawSchedTab );
				} );
			} );
			var start = ( window.location.hash || '' ).replace( '#sched-', '' );
			try {
				start = start || window.sessionStorage.getItem( 'kaw-sched-tab' ) || '';
			} catch ( e ) {}
			show( document.querySelector( '[data-kaw-sched="' + start + '"]' ) ? start : links[ 0 ].dataset.kawSchedTab );
		}

		document.querySelectorAll( '[data-kaw-sched]' ).forEach( function ( card ) {
			var days = card.querySelectorAll( '.kaw-day' );
			var countEl = card.querySelector( '[data-kaw-week-count]' );
			function recount() {
				if ( ! countEl ) {
					return;
				}
				var n = 0;
				days.forEach( function ( d ) {
					if ( d.querySelector( '[data-kaw-day-toggle]' ).checked ) {
						n += read( d ).length;
					}
				} );
				countEl.textContent = n + ' posting ' + ( 1 === n ? 'time' : 'times' ) + ' a week';
			}

			function read( day ) {
				var v = day.querySelector( '[data-kaw-day-times]' ).value.trim();
				return v ? v.split( /\s*,\s*/ ) : [];
			}
			function write( day, list ) {
				var uniq = list.filter( function ( x, i ) {
					return x && list.indexOf( x ) === i;
				} ).sort();
				day.querySelector( '[data-kaw-day-times]' ).value = uniq.join( ', ' );
				draw( day );
				recount();
			}
			function draw( day ) {
				var box  = day.querySelector( '[data-kaw-slots]' );
				var list = read( day );
				box.textContent = '';
				if ( ! list.length ) {
					box.appendChild( el( 'span', 'kaw-slot-empty', '—' ) );
					return;
				}
				list.forEach( function ( tm ) {
					var chip = el( 'span', 'kaw-slot' );
					chip.appendChild( el( 'span', '', tm ) );
					var x = el( 'button', 'kaw-slot-x', '×' );
					x.type = 'button';
					x.setAttribute( 'aria-label', 'Remove ' + tm );
					x.addEventListener( 'click', function () {
						write( day, read( day ).filter( function ( y ) {
							return y !== tm;
						} ) );
						card.classList.add( 'is-dirty' );
					} );
					chip.appendChild( x );
					box.appendChild( chip );
				} );
			}

			days.forEach( function ( day ) {
				draw( day );
				var tg = day.querySelector( '[data-kaw-day-toggle]' );
				tg.addEventListener( 'change', function () {
					day.classList.toggle( 'is-off', ! tg.checked );
					recount();
					var lbl = day.querySelector( '[data-kaw-day-label]' );
					if ( lbl ) {
						lbl.textContent = tg.checked ? 'On' : 'Off';
					}
					card.classList.add( 'is-dirty' );
				} );
				// "+ Add" under a day: a time box that adds its value to that day.
				var plus = day.querySelector( '[data-kaw-day-plus]' );
				var tin  = day.querySelector( '[data-kaw-day-time]' );
				if ( plus && tin ) {
					plus.addEventListener( 'click', function () {
						plus.hidden = true;
						tin.hidden  = false;
						tin.value   = '';
						tin.focus();
						if ( tin.showPicker ) {
							try {
								tin.showPicker();
							} catch ( e ) {}
						}
					} );
					var done = function () {
						if ( /^\d{2}:\d{2}/.test( tin.value ) ) {
							write( day, read( day ).concat( [ tin.value.slice( 0, 5 ) ] ) );
							card.classList.add( 'is-dirty' );
						}
						tin.hidden  = true;
						plus.hidden = false;
					};
					tin.addEventListener( 'change', done );
					tin.addEventListener( 'blur', done );
					tin.addEventListener( 'keydown', function ( e ) {
						if ( 'Enter' === e.key ) {
							e.preventDefault();
							done();
						} else if ( 'Escape' === e.key ) {
							tin.value = '';
							done();
						}
					} );
				}
			} );

			card.querySelector( '[data-kaw-add-slot]' ).addEventListener( 'click', function () {
				var h    = parseInt( card.querySelector( '[data-kaw-add-hour]' ).value, 10 ) % 12;
				var m    = parseInt( card.querySelector( '[data-kaw-add-min]' ).value, 10 );
				var pm   = 'pm' === card.querySelector( '[data-kaw-add-ampm]' ).value;
				var tm   = ( '0' + ( h + ( pm ? 12 : 0 ) ) ).slice( -2 ) + ':' + ( '0' + m ).slice( -2 );
				var dsel = card.querySelector( '[data-kaw-add-day]' ).value;
				days.forEach( function ( day ) {
					var isOn = day.querySelector( '[data-kaw-day-toggle]' ).checked;
					if ( 'all' === dsel || ( 'on' === dsel && isOn ) || day.dataset.day === dsel ) {
						write( day, read( day ).concat( [ tm ] ) );
					}
				} );
				card.classList.add( 'is-dirty' );
			} );

			card.querySelector( '[data-kaw-clear-all]' ).addEventListener( 'click', function () {
				if ( window.confirm( 'Remove every posting time of this schedule? Nothing changes until you click Save.' ) ) {
					days.forEach( function ( day ) {
						write( day, [] );
					} );
					card.classList.add( 'is-dirty' );
				}
			} );
		} );
	}

	/**
	 * Model switcher lists: chosen models in order (move up / down, remove) and a
	 * "Load models" dropdown of OpenRouter's free or paid models with tick boxes.
	 */
	function multiPicker( root ) {
		var kind   = root.dataset.kind;
		var value  = root.querySelector( '[data-kaw-mm-value]' );
		var listEl = root.querySelector( '[data-kaw-mm-list]' );
		var empty  = root.querySelector( '[data-kaw-mm-empty]' );
		var btn    = root.querySelector( '[data-kaw-mm-load]' );
		var note   = root.querySelector( '[data-kaw-mm-note]' );
		var panel  = root.querySelector( '.kaw-mm-panel' );
		var search = panel.querySelector( '[data-kaw-search]' );
		var sort   = panel.querySelector( '[data-kaw-sort]' );
		var done   = panel.querySelector( '[data-kaw-mm-done]' );
		var list   = panel.querySelector( '[data-kaw-list]' );
		var foot   = panel.querySelector( '[data-kaw-foot]' );
		var single = '1' === root.dataset.single;
		var pinOR  = '1' === root.dataset.pinOr;
		var chosen = value.value.split( /\s+/ ).filter( Boolean ).map( function ( id ) {
			return id.replace( /^openrouter::/, '' );
		} );
		if ( single ) {
			chosen = chosen.slice( 0, 1 );
		}
		var prov   = panel.querySelector( '[data-kaw-mm-prov]' );
		var pool   = null;
		var provs  = [];
		var hasOR  = false;
		function readProvs() {
			try {
				provs = JSON.parse( root.dataset.providers || '[]' );
			} catch ( e ) {
				provs = [];
			}
			hasOR = provs.some( function ( p ) {
				return 'openrouter' === p.id;
			} );
		}
		readProvs();
		// A provider was connected or removed on this screen: its models are offered from now on.
		document.addEventListener( 'kaw-providers', function ( e ) {
			root.dataset.providers = JSON.stringify( e.detail || [] );
			readProvs();
			pool = null;
		} );
		var status = {};
		try {
			status = JSON.parse( root.dataset.status || '{}' ) || {};
		} catch ( e ) {
			status = {};
		}
		// Last error of a model (1.1.13): "⚠ High demand · 12 minutes ago", message on hover.
		function statusBadge( id ) {
			var st = status[ id ];
			if ( ! st ) {
				return null;
			}
			var b = el( 'span', 'kaw-badge is-amber kaw-mstatus-badge', '⚠ ' + st.label + ' · ' + st.ago );
			b.title = st.message;
			return b;
		}
		function provLabel( id ) {
			var pid = /::/.test( id ) ? id.split( '::' )[0] : 'openrouter';
			var p   = provs.find( function ( x ) {
				return x.id === pid;
			} );
			return p ? p.label : ( 'openrouter' === pid ? 'OpenRouter' : pid );
		}

		function isFree( m ) {
			return /:free$/.test( m.id );
		}
		function mine( m ) {
			if ( 'all' === kind ) {
				// Every model the provider offers; OpenRouter's routers and zero-priced non-text models are left out.
				return !! m.provider || ( 'openrouter/auto' !== m.id && 'openrouter/free' !== m.id && ( isFree( m ) || m.in > 0 || m.out > 0 ) );
			}
			if ( m.provider ) {
				return 'free' === kind ? !! m.tier : true; // Free list: providers with a free allowance; paid list: all of them.
			}
			return 'free' === kind ? isFree( m ) : ! isFree( m ) && ( m.in > 0 || m.out > 0 );
		}
		function inProv( m ) {
			var v = prov ? prov.value : '';
			return ! v ? 'all' !== kind : ( 'openrouter' === v ? ! m.provider : m.provider === v );
		}
		function find( id ) {
			return pool ? pool.find( function ( m ) {
				return m.id === id;
			} ) : null;
		}
		function money( v ) {
			return '$' + ( v < 10 ? v.toFixed( 2 ) : v.toFixed( 1 ) );
		}
		function price( m ) {
			if ( m.provider && ( null === m.in || null === m.out ) ) {
				return 'Price unknown';
			}
			if ( m.provider && ! m.in && ! m.out ) {
				return 'Free allowance';
			}
			return isFree( m ) ? 'Free' : money( m.in ) + ' / ' + money( m.out );
		}
		function ctx( n ) {
			return n >= 1000000 ? ( n / 1000000 ).toFixed( n % 1000000 ? 1 : 0 ) + 'M' : Math.round( n / 1000 ) + 'K';
		}
		// "(free)" is on every free model's name; the list already says they are free.
		function short( name ) {
			return 'free' === kind ? name.replace( /\s*\(free\)\s*$/i, '' ) : name;
		}

		function iconBtn( icon, label, act ) {
			var b = el( 'button', 'kaw-icon-btn' );
			b.type = 'button';
			b.dataset.act = act;
			b.setAttribute( 'aria-label', label );
			b.title = label;
			var i = el( 'span', 'dashicons dashicons-' + icon );
			i.setAttribute( 'aria-hidden', 'true' );
			b.appendChild( i );
			return b;
		}

		function save() {
			value.value = chosen.map( function ( id ) {
				return pinOR && ! /::/.test( id ) ? 'openrouter::' + id : id; // Picked by hand: goes first.
			} ).join( '\n' );
			value.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		function drawChosen() {
			listEl.textContent = '';
			chosen.forEach( function ( id, i ) {
				var m   = find( id );
				var row = el( 'li', 'kaw-mm-row' );
				row.dataset.id = id;
				row.appendChild( el( 'span', 'kaw-mm-num', String( i + 1 ) ) );
				var main = el( 'span', 'kaw-model-main' );
				main.appendChild( el( 'span', 'kaw-model-name', m ? short( m.provider ? m.name.replace( /^[^:]+:\s*/, '' ) : m.name ) : id.replace( /^[a-z]+::/, '' ) ) );
				main.title = ( m ? m.name + ' · ' : '' ) + id;
				main.appendChild( el( 'span', 'kaw-model-id', id ) );
				row.appendChild( main );
				var meta = el( 'span', 'kaw-mm-meta' );
				var gone = /::/.test( id ) || ( 'all' === kind && ! hasOR );
				if ( 'all' === kind ) {
					meta.appendChild( el( 'span', 'kaw-badge', provLabel( id ) ) );
				}
				if ( statusBadge( id ) ) {
					meta.appendChild( statusBadge( id ) );
				}
				if ( pool && ! m ) {
					meta.appendChild( el( 'span', 'kaw-badge is-amber', gone ? 'Not connected' : 'Not found' ) );
					meta.title = gone ? 'This provider has no key in Settings → Text AI: the switcher skips it.' : 'Not on OpenRouter any more: the switcher skips it.';
				} else if ( m && ( 'paid' === kind || 'all' === kind ) ) {
					meta.appendChild( el( 'span', 'kaw-model-price', price( m ) ) );
				}
				row.appendChild( meta );
				var acts = el( 'span', 'kaw-mm-acts' );
				var up   = iconBtn( 'arrow-up-alt2', 'Move up', 'up' );
				var down = iconBtn( 'arrow-down-alt2', 'Move down', 'down' );
				up.disabled   = 0 === i;
				down.disabled = i === chosen.length - 1;
				if ( ! single ) {
					acts.appendChild( up );
					acts.appendChild( down );
				}
				if ( ! single || '1' === root.dataset.allowEmpty ) {
					acts.appendChild( iconBtn( 'no-alt', single ? 'Use the default model' : 'Remove', 'remove' ) );
				}
				row.appendChild( acts );
				listEl.appendChild( row );
			} );
			empty.hidden = chosen.length > 0;
			if ( single && btn ) {
				label( chosen.length ? 'Change model' : 'Choose model' );
			}
		}

		listEl.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '[data-act]' );
			if ( ! b ) {
				return;
			}
			var id = b.closest( '.kaw-mm-row' ).dataset.id;
			var i  = chosen.indexOf( id );
			if ( 'remove' === b.dataset.act ) {
				chosen.splice( i, 1 );
			} else {
				var j = 'up' === b.dataset.act ? i - 1 : i + 1;
				if ( j < 0 || j >= chosen.length ) {
					return;
				}
				chosen[ i ] = chosen[ j ];
				chosen[ j ] = id;
			}
			save();
			drawChosen();
			if ( ! panel.hidden ) {
				render();
			}
		} );

		function render() {
			var terms = search.value.trim().toLowerCase().split( /\s+/ ).filter( Boolean );
			var rows  = pool.filter( mine ).filter( inProv ).filter( function ( m ) {
				var hay = ( m.id + ' ' + m.name ).toLowerCase();
				return terms.every( function ( t ) {
					return hay.indexOf( t ) !== -1;
				} );
			} );
			if ( 'price' === sort.value ) {
				rows.sort( function ( a, b ) {
					return a.out - b.out || a.in - b.in;
				} );
			} else if ( 'context' === sort.value ) {
				rows.sort( function ( a, b ) {
					return b.context - a.context;
				} );
			}
			list.textContent = '';
			var shown = rows.slice( 0, 300 );
			shown.forEach( function ( m ) {
				var on  = chosen.indexOf( m.id ) !== -1;
				var row = el( 'button', 'kaw-model-item kaw-mm-item' + ( on ? ' is-selected' : '' ) );
				row.type = 'button';
				row.setAttribute( 'role', 'option' );
				row.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				row.dataset.id = m.id;
				row.appendChild( el( 'span', 'kaw-mm-check' + ( on ? ' is-on' : '' ) ) );
				var left = el( 'span', 'kaw-model-main' );
				left.appendChild( el( 'span', 'kaw-model-name', short( m.provider ? m.name.replace( /^[^:]+:\s*/, '' ) : m.name ) ) );
				left.appendChild( el( 'span', 'kaw-model-id', m.id ) );
				row.appendChild( left );
				var right = el( 'span', 'kaw-model-meta' );
				if ( statusBadge( m.id ) ) {
					right.appendChild( statusBadge( m.id ) );
				}
				right.appendChild( el( 'span', 'kaw-model-price', price( m ) ) );
				right.appendChild( el( 'span', 'kaw-model-ctx', ( m.context ? ctx( m.context ) + ' context' : '' ) + ( ! m.json ? ' · no JSON mode' : '' ) ) );
				row.appendChild( right );
				list.appendChild( row );
			} );
			if ( ! rows.length ) {
				list.appendChild( el( 'div', 'kaw-model-empty', search.value ? 'No models match “' + search.value + '”.' : 'No models found.' ) );
			}
			foot.textContent = chosen.length + ' chosen · ' + rows.length + ( 'all' === kind ? '' : ' ' + kind ) + ' models' + ( rows.length > shown.length ? ' (first ' + shown.length + ' shown; search to narrow)' : '' ) + ( 'free' !== kind ? ' · prices per 1M tokens (input / output)' : '' );
		}

		list.addEventListener( 'click', function ( e ) {
			var row = e.target.closest( '.kaw-mm-item' );
			if ( ! row ) {
				return;
			}
			var i = chosen.indexOf( row.dataset.id );
			if ( single ) {
				chosen = [ row.dataset.id ]; // One model: picking it closes the list.
				save();
				drawChosen();
				setOpen( false );
				btn.focus();
				return;
			}
			if ( i === -1 ) {
				chosen.push( row.dataset.id );
			} else {
				chosen.splice( i, 1 );
			}
			save();
			drawChosen();
			render();
		} );

		function setOpen( on ) {
			panel.hidden = ! on;
			btn.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
			if ( on ) {
				render();
				search.focus();
			}
		}

		function label( text ) {
			btn.querySelector( 'span:last-child' ).textContent = text;
		}

		// OpenRouter's list plus the connected providers' models.
		function loadPool() {
			return Promise.all( [
				'all' === kind && ! hasOR ? Promise.resolve( [] ) : fetchModels( false ).catch( function () {
					return [];
				} ),
				'all' === kind && ! provs.some( function ( p ) {
					return 'openrouter' !== p.id;
				} ) ? Promise.resolve( [] ) : fetchDirectModels(),
			] ).then( function ( r ) {
				pool = ( r[0] || [] ).concat( r[1] || [] );
				if ( ! pool.length ) {
					throw new Error( 'no models found' );
				}
				if ( prov && 'all' === kind ) {
					// Step 1: the provider (only connected ones); step 2: its models.
					prov.textContent = '';
					provs.forEach( function ( p ) {
						prov.appendChild( new Option( p.label, p.id ) );
					} );
					if ( chosen.length ) {
						var cp = /::/.test( chosen[0] ) ? chosen[0].split( '::' )[0] : 'openrouter';
						if ( provs.some( function ( p ) {
							return p.id === cp;
						} ) ) {
							prov.value = cp;
						}
					}
					prov.hidden = false;
				} else if ( prov ) {
					var seen = {};
					prov.textContent = '';
					[ [ '', 'All providers' ] ].concat( ( r[0] || [] ).length ? [ [ 'openrouter', 'OpenRouter' ] ] : [] ).forEach( function ( o ) {
						prov.appendChild( new Option( o[1], o[0] ) );
					} );
					( r[1] || [] ).forEach( function ( m ) {
						if ( ! seen[ m.provider ] && mine( m ) ) {
							seen[ m.provider ] = 1;
							prov.appendChild( new Option( m.name.split( ':' )[0], m.provider ) );
						}
					} );
					prov.hidden = prov.options.length < 3;
				}
				return pool;
			} );
		}

		btn.addEventListener( 'click', function () {
			if ( pool ) {
				setOpen( panel.hidden );
				return;
			}
			if ( 'all' === kind && ! provs.length ) {
				note.textContent = 'Connect a provider in Text AI above first.';
				return;
			}
			btn.disabled = true;
			label( 'Loading…' );
			note.textContent = '';
			loadPool()
				.then( function () {
					drawChosen();
					setOpen( true );
				} )
				.catch( function ( err ) {
					note.textContent = 'Could not load models: ' + err.message;
				} )
				.finally( function () {
					btn.disabled = false;
					label( single ? ( chosen.length ? 'Change model' : 'Choose model' ) : ( 'all' === kind ? 'Add models' : 'Load models' ) );
				} );
		} );

		done.addEventListener( 'click', function () {
			setOpen( false );
			btn.focus();
		} );
		search.addEventListener( 'input', render );
		sort.addEventListener( 'change', render );
		if ( prov ) {
			prov.addEventListener( 'change', render );
		}
		search.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key || 'Enter' === e.key ) {
				// Enter must not submit the settings form.
				e.preventDefault();
				if ( 'Escape' === e.key ) {
					setOpen( false );
					btn.focus();
				}
			}
		} );
		document.addEventListener( 'click', function ( e ) {
			// composedPath(): ticking redraws the list, so e.target may already be detached.
			if ( ! panel.hidden && e.composedPath().indexOf( root ) === -1 ) {
				setOpen( false );
			}
		} );

		drawChosen();
		// Show names and prices of models already chosen (the list is cached on the server).
		if ( chosen.length ) {
			loadPool().then( drawChosen ).catch( function () {} );
		}
	}

	function picker( root ) {
	var input  = root.querySelector( '[data-kaw-model-input]' );
	var btn    = root.querySelector( '[data-kaw-load]' );
	var panel  = root.querySelector( '.kaw-model-panel' );
	var search = root.querySelector( '[data-kaw-search]' );
	var sort   = root.querySelector( '[data-kaw-sort]' );
	var list   = root.querySelector( '[data-kaw-list]' );
	var foot   = root.querySelector( '[data-kaw-foot]' );
	var info   = root.querySelector( '[data-kaw-info]' );
	var loaded = false;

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
		return fetchModels( refresh )
			.then( function () {
				loaded = true;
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
				btn.querySelector( 'span:last-child' ).textContent = 'Browse';
			} );
	}

	btn.addEventListener( 'click', function () {
		if ( loaded ) {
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
	}

	/* Image provider select + model box (Generate, Automation). */
	function imagePicker( root ) {
		var sel   = root.querySelector( '[data-kaw-img-provider]' );
		var model = root.querySelector( '[data-kaw-img-model]' );
		if ( ! sel || ! model ) {
			return;
		}
		sel.addEventListener( 'change', function () {
			var id   = sel.value;
			var list = id ? document.getElementById( 'kaw-models-' + id ) : null;
			model.disabled = ! id;
			model.value    = '';
			model.setAttribute( 'list', list ? list.id : '' );
			model.placeholder = id ? 'Model: ' + ( list && list.dataset.default ? list.dataset.default : 'provider default' ) : 'Model: provider default';
		} );
	}

	/* Settings → Text AI and Image providers: order arrows, Test and Load buttons. */
	function providers() {
		document.querySelectorAll( '[data-kaw-providers]' ).forEach( function ( box ) {
			if ( 'text' === box.dataset.kawProviders ) {
				textAI( box );
			} else {
				providerBox( box );
			}
		} );
	}

	/* A select with the chosen provider's logo beside it (1.1.4). */
	function logoSelect( box ) {
		var sel   = box.querySelector( 'select' );
		var slot  = box.querySelector( '[data-kaw-lsel-logo]' );
		var logos = box.querySelector( '[data-kaw-lsel-logos]' );
		if ( ! sel || ! slot || ! logos ) {
			return;
		}
		function sync() {
			slot.textContent = '';
			var src = null;
			logos.content.querySelectorAll( '[data-value]' ).forEach( function ( n ) {
				if ( n.dataset.value === sel.value ) {
					src = n.firstElementChild;
				}
			} );
			if ( src ) {
				slot.appendChild( src.cloneNode( true ) );
			}
			box.classList.toggle( 'has-logo', !! src );
		}
		sel.addEventListener( 'change', sync );
		sync();
	}

	/* Generate / Automation → Text model (1.1.3): a connected provider, the default order, or another OpenRouter model. */
	function textModelField( box ) {
		var sel   = box.querySelector( '[data-kaw-tmodel-select]' );
		var other = box.querySelector( '[data-kaw-tmodel-other]' );
		var input = other.querySelector( '[data-kaw-model-input]' );
		var name  = box.querySelector( '[data-kaw-tmodel-name]' ).value;
		var slot  = box.querySelector( '[data-kaw-tmodel-logo]' );
		var logos = box.querySelector( '[data-kaw-tmodel-logos]' );
		function sync() {
			var isOther = '__other' === sel.value;
			var pid     = sel.options[ sel.selectedIndex ].dataset.pid || '';
			other.hidden = ! isOther;
			if ( isOther ) {
				sel.removeAttribute( 'name' );
				input.name = name;
			} else {
				sel.name = name;
				input.removeAttribute( 'name' );
			}
			slot.textContent = '';
			var src = pid && ! isOther ? logos.content.querySelector( '[data-pid="' + pid + '"] .kaw-ta-logo' ) : null;
			if ( src ) {
				slot.appendChild( src.cloneNode( true ) );
			}
			box.classList.toggle( 'has-logo', !! src );
		}
		sel.addEventListener( 'change', function () {
			sync();
			if ( '__other' === sel.value ) {
				input.focus();
			}
		} );
		sync();
	}

	/* Settings → Text AI (1.1.2): provider tiles (Connect, Manage key, Test, model list, Use for writing). */
	function textAI( grid ) {
		var panel  = grid.closest( '.kaw-ta' ) || document;
		var writer = panel.querySelector( '[data-kaw-writer]' );
		var none   = panel.querySelector( '[data-kaw-writer-none]' );

		// One provider writes (1.1.9); backups live in Model switcher.
		function setWriter( pid, saved ) {
			if ( ! writer ) {
				return;
			}
			writer.value = pid;
			grid.querySelectorAll( '[data-kaw-provider]' ).forEach( function ( t ) {
				var on   = '' !== pid && t.dataset.kawProvider === pid;
				var pill = t.querySelector( '[data-kaw-pill] span:last-child' );
				var use  = t.querySelector( '[data-kaw-use]' );
				t.classList.toggle( 'is-writer', on );
				if ( pill ) {
					pill.textContent = on ? 'Writes' : 'Connected';
				}
				if ( use ) {
					use.hidden = on;
				}
			} );
			if ( none ) {
				none.hidden = '' !== pid;
			}
			if ( ! saved ) {
				var d = panel.querySelector( '[data-kaw-dirty]' );
				if ( d ) {
					d.hidden = false;
				}
			}
		}

		// The model list loads the first time it is opened (free request, cached for a day).
		grid.addEventListener( 'focusin', loadList );
		grid.addEventListener( 'pointerdown', loadList );
		function loadList( e ) {
			var sel = e.target.closest( 'select[data-kaw-load-models]' );
			if ( ! sel || sel.dataset.kawLoaded ) {
				return;
			}
			sel.dataset.kawLoaded = '1';
			var tile = sel.closest( '[data-kaw-provider]' );
			var wait = document.createElement( 'option' );
			wait.disabled    = true;
			wait.textContent = 'Loading models…';
			sel.appendChild( wait );
			textPost( textForm( tile, 'kaw_text_models' ) ).then( function ( res ) {
				wait.remove();
				if ( ! res || ! res.success ) {
					sel.dataset.kawLoaded = '';
					return;
				}
				var have = {};
				Array.prototype.forEach.call( sel.options, function ( o ) {
					have[ o.value ] = true;
				} );
				res.data.forEach( function ( id ) {
					if ( ! have[ id ] ) {
						var o = document.createElement( 'option' );
						o.value = o.textContent = id;
						sel.appendChild( o );
					}
				} );
			} ).catch( function () {
				wait.remove();
				sel.dataset.kawLoaded = '';
			} );
		}

		grid.addEventListener( 'click', function ( e ) {
			var tile = e.target.closest( '[data-kaw-provider]' );
			if ( ! tile ) {
				return;
			}
			if ( e.target.closest( '[data-kaw-use]' ) ) {
				setWriter( tile.dataset.kawProvider, false );
				return;
			}
			var test   = e.target.closest( '[data-kaw-test]' );
			var manage = e.target.closest( '[data-kaw-manage]' );
			var conn   = e.target.closest( '[data-kaw-connect]' );
			var disc   = e.target.closest( '[data-kaw-disconnect]' );
			var keybox = tile.querySelector( '[data-kaw-keybox]' );
			if ( test ) {
				runTextTest( tile, test );
			} else if ( manage && keybox ) {
				keybox.hidden = ! keybox.hidden;
				manage.setAttribute( 'aria-expanded', keybox.hidden ? 'false' : 'true' );
				if ( ! keybox.hidden ) {
					keybox.querySelector( 'input' ).focus();
				}
			} else if ( conn ) {
				if ( keybox && keybox.hidden ) {
					keybox.hidden = false;
					conn.querySelector( 'span:last-child' ).textContent = 'Save and connect';
					keybox.querySelector( 'input' ).focus();
					return;
				}
				saveKey( tile, conn, false );
			} else if ( disc ) {
				if ( window.confirm( 'Remove the ' + tile.dataset.kawLabel + ' key from this site?' ) ) {
					saveKey( tile, disc, true );
				}
			}
		} );
		grid.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key && e.target.matches( '[data-kaw-key], [data-kaw-account]' ) ) {
				e.preventDefault(); // Enter would submit the whole Settings form.
				var b = e.target.closest( '[data-kaw-provider]' ).querySelector( '[data-kaw-connect]' );
				if ( b ) {
					b.click();
				}
			}
		} );

		function saveKey( tile, btn, remove ) {
			var out  = tile.querySelector( '[data-kaw-test-out]' );
			var body = textForm( tile, 'kaw_text_key' );
			var text = btn.querySelector( 'span:last-child' );
			var was  = text.textContent;
			if ( remove ) {
				body.append( 'remove', '1' );
			}
			btn.disabled     = true;
			text.textContent = remove ? 'Removing…' : 'Checking the key…';
			out.textContent  = '';
			textPost( body ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					out.appendChild( el( 'span', 'kaw-badge is-red', ( res && res.data ? res.data : 'No answer.' ) ) );
					return;
				}
				var pid = tile.dataset.kawProvider;
				var t   = document.createElement( 'template' );
				t.innerHTML = res.data.tile;
				var fresh = t.content.firstElementChild;
				tile.replaceWith( fresh );
				if ( res.data.first ) {
					setWriter( pid, true );
				} else if ( res.data.removed && '1' !== fresh.dataset.kawConnected && writer && writer.value === pid ) {
					setWriter( '', true ); // Its key is gone: it no longer writes.
				} else if ( writer ) {
					setWriter( writer.value, true );
				}
				var list = [];
				grid.querySelectorAll( '[data-kaw-provider]' ).forEach( function ( t ) {
					if ( '1' === t.dataset.kawConnected ) {
						list.push( { id: t.dataset.kawProvider, label: t.dataset.kawLabel } );
					}
				} );
				document.dispatchEvent( new CustomEvent( 'kaw-providers', { detail: list } ) );
				var note = fresh.querySelector( '[data-kaw-test-out]' );
				note.appendChild( el( 'span', 'kaw-badge is-green', res.data.message + ( res.data.removed ? '' : ' Choose its models in Default model or Model switcher.' ) ) );
				fresh.classList.add( 'is-new' );
			} ).catch( function ( err ) {
				out.appendChild( el( 'span', 'kaw-badge is-red', err.message ) );
			} ).finally( function () {
				if ( btn.isConnected ) {
					btn.disabled     = false;
					text.textContent = was;
				}
			} );
		}
	}

	function providerBox( box ) {
		var text   = 'text' === box.dataset.kawProviders;
		var prefix = text ? 'kaw-tmodels-' : 'kaw-models-';
		box.addEventListener( 'click', function ( e ) {
			var up   = e.target.closest( '[data-kaw-up]' );
			var down = e.target.closest( '[data-kaw-down]' );
			var test = e.target.closest( '[data-kaw-test]' );
			var load = e.target.closest( '[data-kaw-tload]' );
			var row  = e.target.closest( '[data-kaw-provider]' );
			if ( ! row ) {
				return;
			}
			if ( load ) {
				e.preventDefault();
				loadTextModels( row, load );
				return;
			}
			if ( up || down ) {
				// Buttons sit inside <summary>: don't open or close the row.
				e.preventDefault();
				var sib = up ? prevRow( row ) : nextRow( row );
				if ( sib ) {
					var list = document.getElementById( prefix + row.dataset.kawProvider );
					if ( up ) {
						box.insertBefore( row, sib );
					} else {
						box.insertBefore( row, sib.nextSibling && sib.nextSibling.tagName === 'DATALIST' ? sib.nextSibling.nextSibling : sib.nextSibling );
					}
					if ( list ) {
						box.insertBefore( list, row.nextSibling );
					}
					row.classList.add( 'is-moved' );
					setTimeout( function () {
						row.classList.remove( 'is-moved' );
					}, 600 );
				}
				return;
			}
			if ( test ) {
				if ( text ) {
					runTextTest( row, test );
				} else {
					runTest( row, test );
				}
			}
		} );

		function prevRow( r ) {
			var p = r.previousElementSibling;
			while ( p && ! p.matches( '[data-kaw-provider]' ) ) {
				p = p.previousElementSibling;
			}
			return p;
		}
		function nextRow( r ) {
			var n = r.nextElementSibling;
			while ( n && ! n.matches( '[data-kaw-provider]' ) ) {
				n = n.nextElementSibling;
			}
			return n;
		}
	}

	/* Values typed in a Text AI row, for its Test and Load buttons. */
	function textForm( row, action ) {
		var body = new FormData();
		var get  = function ( sel ) {
			var f = row.querySelector( sel );
			return f ? f.value : '';
		};
		body.append( 'action', action );
		body.append( '_ajax_nonce', window.KAW.textNonce );
		body.append( 'provider', row.dataset.kawProvider );
		body.append( 'key', get( '[data-kaw-key]' ) );
		body.append( 'model', get( '[data-kaw-model]' ) || get( '[data-kaw-model-input]' ) );
		body.append( 'account', get( '[data-kaw-account]' ) );
		if ( row.querySelector( '[data-kaw-effort]' ) ) {
			body.append( 'effort', get( '[data-kaw-effort]' ) );
		}
		return body;
	}

	function textPost( body ) {
		return fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( r ) {
			return r.json();
		} );
	}

	function runTextTest( row, btn ) {
		var out = row.querySelector( '[data-kaw-test-out]' );
		btn.disabled = true;
		btn.querySelector( 'span:last-child' ).textContent = 'Testing…';
		out.textContent = '';
		out.appendChild( el( 'span', 'kaw-sub', 'Sending one short request…' ) );
		textPost( textForm( row, 'kaw_text_test' ) )
			.then( function ( res ) {
				out.textContent = '';
				if ( ! res || ! res.success ) {
					out.appendChild( el( 'span', 'kaw-badge is-red', 'Failed: ' + ( res && res.data ? res.data : 'no answer' ) ) );
					return;
				}
				out.appendChild( el( 'span', 'kaw-badge is-green', res.data.message ) );
			} )
			.catch( function ( err ) {
				out.textContent = '';
				out.appendChild( el( 'span', 'kaw-badge is-red', 'Failed: ' + err.message ) );
			} )
			.finally( function () {
				btn.disabled = false;
				btn.querySelector( 'span:last-child' ).textContent = 'Test';
			} );
	}

	function loadTextModels( row, btn ) {
		var out  = row.querySelector( '[data-kaw-test-out]' );
		var list = document.getElementById( 'kaw-tmodels-' + row.dataset.kawProvider );
		var box  = row.querySelector( '[data-kaw-model]' );
		btn.disabled = true;
		out.textContent = '';
		textPost( textForm( row, 'kaw_text_models' ) )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					out.appendChild( el( 'span', 'kaw-badge is-red', 'Could not load models: ' + ( res && res.data ? res.data : 'no answer' ) ) );
					return;
				}
				if ( list ) {
					list.textContent = '';
					res.data.forEach( function ( id ) {
						var o = document.createElement( 'option' );
						o.value = id;
						list.appendChild( o );
					} );
				}
				out.appendChild( el( 'span', 'kaw-badge is-green', res.data.length + ' models loaded: click the Model box to pick one.' ) );
				if ( box ) {
					box.focus();
				}
			} )
			.catch( function ( err ) {
				out.appendChild( el( 'span', 'kaw-badge is-red', 'Could not load models: ' + err.message ) );
			} )
			.finally( function () {
				btn.disabled = false;
			} );
	}

	function runTest( row, btn ) {
		var out  = row.querySelector( '[data-kaw-test-out]' );
		var body = new FormData();
		var get  = function ( sel ) {
			var f = row.querySelector( sel );
			return f ? f.value : '';
		};
		body.append( 'action', 'kaw_img_test' );
		body.append( '_ajax_nonce', window.KAW.imgNonce );
		body.append( 'provider', row.dataset.kawProvider );
		body.append( 'key', get( '[data-kaw-key]' ) );
		body.append( 'model', get( '[data-kaw-model]' ) );
		if ( row.querySelector( '[data-kaw-account]' ) ) {
			body.append( 'account', get( '[data-kaw-account]' ) );
		}
		btn.disabled = true;
		btn.querySelector( 'span:last-child' ).textContent = 'Testing…';
		out.textContent = '';
		out.appendChild( el( 'span', 'kaw-sub', 'Making a test image. This can take up to a minute…' ) );
		fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( res ) {
				out.textContent = '';
				if ( ! res || ! res.success ) {
					out.appendChild( el( 'span', 'kaw-badge is-red', 'Failed: ' + ( res && res.data ? res.data : 'no answer' ) ) );
					return;
				}
				var img = el( 'img' );
				img.src = res.data.image;
				img.alt = 'Test image';
				out.appendChild( img );
				out.appendChild( el( 'span', 'kaw-badge is-green', res.data.message ) );
			} )
			.catch( function ( err ) {
				out.textContent = '';
				out.appendChild( el( 'span', 'kaw-badge is-red', 'Failed: ' + err.message ) );
			} )
			.finally( function () {
				btn.disabled = false;
				btn.querySelector( 'span:last-child' ).textContent = 'Test';
			} );
	}

	/* Generate → Write from: Keyword or Feed (1.1.16). */
	function genFrom() {
		var radios = document.querySelectorAll( 'input[name="g[from]"]' );
		if ( ! radios.length ) {
			return;
		}
		var kw = document.getElementById( 'kaw-g-keyword' );
		function show() {
			var cur = document.querySelector( 'input[name="g[from]"]:checked' );
			var val = cur ? cur.value : 'keyword';
			document.querySelectorAll( '[data-kaw-from]' ).forEach( function ( box ) {
				box.hidden = box.dataset.kawFrom !== val;
			} );
			if ( kw ) {
				kw.required = 'keyword' === val;
			}
		}
		radios.forEach( function ( r ) {
			r.addEventListener( 'change', show );
		} );
		show();
	}

	/* Side drawers (Up next → Swap / Edit, 1.1.24): open from a button, close with ×, Cancel, the shade or Esc. */
	function drawers() {
		var shade = null;
		var open  = null;
		function close() {
			if ( ! open ) {
				return;
			}
			var d = open;
			d.classList.remove( 'is-open' );
			open = null;
			setTimeout( function () {
				d.hidden = true;
			}, 220 );
			if ( shade ) {
				shade.remove();
				shade = null;
			}
		}
		document.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '[data-kaw-drawer-open]' );
			if ( b ) {
				var d = document.getElementById( b.getAttribute( 'data-kaw-drawer-open' ) );
				if ( ! d ) {
					return;
				}
				close();
				shade = el( 'div', 'kaw-drawer-shade' );
				shade.addEventListener( 'click', close );
				document.body.appendChild( shade );
				d.hidden = false;
				open = d;
				requestAnimationFrame( function () {
					d.classList.add( 'is-open' );
				} );
				var f = d.querySelector( 'select, input:not([type=hidden]), button[data-kaw-feedpick-load]' );
				if ( f ) {
					f.focus();
				}
				return;
			}
			if ( e.target.closest( '[data-kaw-drawer-close]' ) ) {
				close();
			}
		} );
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				close();
			}
		} );
	}

	/* Generate → Feed: load the feed titles and pick one. */
	function feedPick( root ) {
		var value  = root.querySelector( '[data-kaw-feedpick-value]' );
		var chosen = root.querySelector( '[data-kaw-feedpick-chosen]' );
		var btn    = root.querySelector( '[data-kaw-feedpick-load]' );
		var panel  = root.querySelector( '[data-kaw-feedpick-panel]' );
		var search = root.querySelector( '[data-kaw-feedpick-search]' );
		var list   = root.querySelector( '[data-kaw-feedpick-list]' );
		var items  = null;
		var form   = root.closest( 'form' );
		function label( t ) {
			btn.querySelector( 'span:last-child' ).textContent = t;
		}
		function draw() {
			var q = search.value.trim().toLowerCase();
			list.textContent = '';
			var shown = items.filter( function ( it ) {
				return ! q || it.title.toLowerCase().indexOf( q ) !== -1 || it.source.toLowerCase().indexOf( q ) !== -1;
			} );
			if ( ! shown.length ) {
				list.appendChild( el( 'li', 'kaw-feedpick-none', items.length ? 'No title matches.' : 'No feed titles in the last 7 days. Add or refresh feeds under RSS Feeds.' ) );
				return;
			}
			shown.forEach( function ( it ) {
				var li = el( 'li', 'kaw-feedpick-item' + ( String( it.id ) === value.value ? ' is-on' : '' ) );
				li.tabIndex = 0;
				li.dataset.id = it.id;
				li.appendChild( el( 'strong', '', it.title ) );
				var meta = el( 'span', 'kaw-feedpick-meta', it.source + ( it.ago ? ' · ' + it.ago : '' ) );
				if ( it.used ) {
					meta.appendChild( el( 'span', 'kaw-badge', it.used ) );
				}
				li.appendChild( meta );
				list.appendChild( li );
			} );
		}
		function pick( id ) {
			var it = items.filter( function ( x ) {
				return String( x.id ) === String( id );
			} )[0];
			if ( ! it ) {
				return;
			}
			value.value = it.id;
			root.setAttribute( 'data-kaw-review', it.title + ' (' + it.source + ')' ); // Review shows only the chosen title.
			chosen.textContent = '';
			chosen.appendChild( el( 'strong', '', it.title ) );
			chosen.appendChild( el( 'span', 'kaw-feedpick-meta', it.source + ( it.ago ? ' · ' + it.ago : '' ) ) );
			chosen.hidden = false;
			panel.hidden = true;
			label( 'Change title' );
		}
		list.addEventListener( 'click', function ( e ) {
			var li = e.target.closest( '[data-id]' );
			if ( li ) {
				pick( li.dataset.id );
			}
		} );
		list.addEventListener( 'keydown', function ( e ) {
			var li = e.target.closest( '[data-id]' );
			if ( li && ( 'Enter' === e.key || ' ' === e.key ) ) {
				e.preventDefault();
				pick( li.dataset.id );
			}
		} );
		search.addEventListener( 'input', draw );
		btn.addEventListener( 'click', function () {
			if ( items ) {
				panel.hidden = ! panel.hidden;
				if ( ! panel.hidden ) {
					search.focus();
				}
				return;
			}
			btn.disabled = true;
			label( 'Loading titles…' );
			var body = new FormData();
			body.append( 'action', 'kaw_feed_titles' );
			body.append( '_ajax_nonce', window.KAW.nonce );
			fetch( window.KAW.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( res ) {
					if ( ! res || ! res.success ) {
						throw new Error( res && res.data ? res.data : 'Could not load the titles.' );
					}
					items = res.data || [];
					draw();
					panel.hidden = false;
					search.focus();
					label( value.value ? 'Change title' : 'Hide titles' );
				} )
				.catch( function ( err ) {
					label( 'Get titles from feeds' );
					list.textContent = '';
					list.appendChild( el( 'li', 'kaw-feedpick-none', err.message ) );
					panel.hidden = false;
				} )
				.finally( function () {
					btn.disabled = false;
				} );
		} );
		if ( form ) {
			form.addEventListener( 'submit', function ( e ) {
				var cur = form.querySelector( 'input[name="g[from]"]:checked' );
				if ( cur && 'feed' === cur.value && ! value.value ) {
					e.preventDefault();
					alert( 'Choose a title from your feeds first.' );
				}
			} );
		}
	}

	/* Generate: show the notes box only for "My notes". */
	function notesToggle() {
		var notes = document.querySelector( '[data-kaw-notes]' );
		if ( ! notes ) {
			return;
		}
		document.querySelectorAll( 'input[name="g[sources]"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				notes.hidden = 'notes' !== r.value || ! r.checked;
				var ta = notes.querySelector( 'textarea' );
				ta.required = ! notes.hidden;
			} );
		} );
	}
} )();

/* Copy buttons (data-kaw-copy): copy the text, then say so on the button for a moment. */
document.addEventListener( 'click', function ( e ) {
	var b = e.target.closest && e.target.closest( '[data-kaw-copy]' );
	if ( ! b ) { return; }
	var text = b.getAttribute( 'data-kaw-copy' );
	var done = function () { var old = b.textContent; b.textContent = 'Copied'; setTimeout( function () { b.textContent = old; }, 1500 ); };
	var fallback = function () {
		var ta = document.createElement( 'textarea' );
		ta.value = text; ta.setAttribute( 'readonly', '' ); ta.style.position = 'fixed'; ta.style.opacity = '0';
		document.body.appendChild( ta ); ta.select();
		var ok = false;
		try { ok = document.execCommand( 'copy' ); } catch ( err ) {}
		ta.remove();
		if ( ok ) { done(); } else { b.textContent = 'Select and copy'; }
	};
	if ( navigator.clipboard && window.isSecureContext ) {
		navigator.clipboard.writeText( text ).then( done, fallback );
	} else {
		fallback();
	}
} );

/* Publishing step: choosing "Schedule" while posting times exist shows the values from the schedule;
   Draft or Publish shows the hand-set articles per day and writing hours. */
document.addEventListener( 'change', function ( e ) {
	var r = e.target;
	if ( ! r || 'radio' !== r.type || ! /\[(kw_)?publish_mode\]$/.test( r.name ) ) { return; }
	var box = r.closest( '.kaw-pub' );
	if ( box && box.hasAttribute( 'data-kaw-plan' ) ) {
		box.classList.toggle( 'is-plan', 'schedule' === r.value );
	}
} );
