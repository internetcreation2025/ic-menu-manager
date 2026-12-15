/* IC Menu Manager — builder interactions */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		// When a top-level menu item is blocked, its sub-items are moot: disable them.
		var tops = document.querySelectorAll( '.icmm-top-cb' );
		tops.forEach( function ( top ) {
			var block = top.closest( '.icmm-menu-block' );
			if ( ! block ) {
				return;
			}
			var subs = block.querySelectorAll( '.icmm-subs input[type="checkbox"]' );

			function sync() {
				subs.forEach( function ( sub ) {
					sub.disabled = top.checked;
					if ( top.checked ) {
						sub.checked = false;
					}
				} );
			}

			top.addEventListener( 'change', sync );
			sync();
		} );

		// Dashboard tiles: a section blocked in the sidebar panel can't be a tile.
		// Disabled (not unticked) so unblocking it brings the tile choice back.
		var tileCbs = document.querySelectorAll( '.icmm-tile-cb' );
		tileCbs.forEach( function ( tile ) {
			var top = null;
			tops.forEach( function ( t ) {
				if ( t.value === tile.value ) {
					top = t;
				}
			} );
			if ( ! top ) {
				return;
			}
			function syncTile() {
				tile.disabled = top.checked;
			}
			top.addEventListener( 'change', syncTile );
			syncTile();
		} );

		// Tile wording boxes (v1.4.0): only shown for ticked tiles in a branded group.
		var builder = document.querySelector( '.icmm-builder' );
		var brandedToggle = document.querySelector( '.icmm-branded-toggle' );
		if ( builder && brandedToggle ) {
			var syncBranded = function () {
				builder.classList.toggle( 'is-branded', brandedToggle.checked );
			};
			brandedToggle.addEventListener( 'change', syncBranded );
			syncBranded();
		}
		document.querySelectorAll( '.icmm-tile-row' ).forEach( function ( row ) {
			var cb = row.querySelector( '.icmm-tile-cb' );
			if ( ! cb ) {
				return;
			}
			var syncRow = function () {
				row.classList.toggle( 'is-ticked', cb.checked && ! cb.disabled );
			};
			cb.addEventListener( 'change', syncRow );
			// A sidebar block can disable the tile: re-check after any change.
			document.addEventListener( 'change', syncRow );
			syncRow();
		} );

		// Branding tab: Media Library pickers.
		document.querySelectorAll( '.icmm-media' ).forEach( function ( box ) {
			var input = box.querySelector( 'input[type="hidden"]' );
			var preview = box.querySelector( '.icmm-media-preview' );
			var pick = box.querySelector( '.icmm-media-pick' );
			var clear = box.querySelector( '.icmm-media-clear' );
			var frame = null;
			var min = parseInt( box.getAttribute( 'data-min' ) || '0', 10 );
			var error = null;
			if ( ! input || ! pick || ! window.wp || ! wp.media ) {
				return;
			}
			// Site icon only: shows the chosen icon in the Preview card's browser tab.
			var setTabIcon = function ( url ) {
				var slot = min ? document.querySelector( '.icmm-pv-favicon' ) : null;
				if ( ! slot ) {
					return;
				}
				slot.innerHTML = '';
				if ( url ) {
					var icon = document.createElement( 'img' );
					icon.src = url;
					icon.alt = '';
					slot.appendChild( icon );
				} else {
					var dash = document.createElement( 'span' );
					dash.className = 'dashicons dashicons-wordpress-alt';
					slot.appendChild( dash );
				}
			};
			var showError = function ( text ) {
				if ( ! error ) {
					error = document.createElement( 'p' );
					error.className = 'icmm-media-error';
					error.setAttribute( 'role', 'alert' );
					box.querySelector( '.icmm-media-actions' ).after( error );
				}
				error.textContent = text;
				error.hidden = ! text;
			};
			var empty = function () {
				preview.innerHTML = '';
				var span = document.createElement( 'span' );
				span.className = 'icmm-media-empty';
				span.textContent = 'No image chosen';
				preview.appendChild( span );
			};
			pick.addEventListener( 'click', function () {
				if ( ! frame ) {
					frame = wp.media( {
						title: box.getAttribute( 'data-title' ) || 'Choose image',
						library: { type: 'image' },
						button: { text: 'Use this image' },
						multiple: false
					} );
					frame.on( 'select', function () {
						var file = frame.state().get( 'selection' ).first().toJSON();
						if ( min && ( file.width !== file.height || file.width < min ) ) {
							showError( 'That image is ' + file.width + ' × ' + file.height + ' pixels. The site icon must be square and at least ' + min + ' × ' + min + '.' );
							return;
						}
						showError( '' );
						var size = file.sizes && ( file.sizes.medium || file.sizes.full );
						var small = file.sizes && ( file.sizes.thumbnail || file.sizes.medium || file.sizes.full );
						setTabIcon( small ? small.url : file.url );
						input.value = file.id;
						preview.innerHTML = '';
						var img = document.createElement( 'img' );
						img.src = size ? size.url : file.url;
						img.alt = '';
						preview.appendChild( img );
						pick.textContent = 'Change image';
						clear.hidden = false;
					} );
				}
				frame.open();
			} );
			clear.addEventListener( 'click', function () {
				input.value = '';
				empty();
				showError( '' );
				setTabIcon( '' );
				pick.textContent = 'Choose image';
				clear.hidden = true;
			} );
		} );

		// Branding tab: live colour preview, using the same maths as the PHP.
		var brandForm = document.querySelector( '.icmm-branding' );
		var pv = document.querySelector( '.icmm-brand-preview' );
		var mainIn = document.querySelector( '[data-role="colour_main"]' );
		var accentIn = document.querySelector( '[data-role="colour_accent"]' );
		if ( brandForm && pv && mainIn && accentIn ) {
			var rgb = function ( hex ) {
				hex = hex.replace( '#', '' );
				return [ 0, 2, 4 ].map( function ( i ) {
					return parseInt( hex.substr( i, 2 ), 16 );
				} );
			};
			var toHex = function ( c ) {
				return '#' + c.map( function ( v ) {
					v = Math.max( 0, Math.min( 255, Math.round( v ) ) );
					return ( v < 16 ? '0' : '' ) + v.toString( 16 );
				} ).join( '' );
			};
			var mix = function ( a, b, t ) {
				var x = rgb( a ), y = rgb( b );
				return toHex( [ 0, 1, 2 ].map( function ( i ) {
					return x[ i ] + ( y[ i ] - x[ i ] ) * t;
				} ) );
			};
			var lum = function ( hex ) {
				var c = rgb( hex ).map( function ( v ) {
					v = v / 255;
					return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
				} );
				return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
			};
			var contrast = function ( a, b ) {
				var l1 = lum( a ), l2 = lum( b );
				return ( Math.max( l1, l2 ) + 0.05 ) / ( Math.min( l1, l2 ) + 0.05 );
			};
			var textOn = function ( bg ) {
				return contrast( bg, '#ffffff' ) >= 4.5 ? '#ffffff' : '#1d2327';
			};
			var paint = function () {
				var main = mainIn.value, accent = accentIn.value;
				var onMain = textOn( main );
				var vars = {
					main: main,
					'on-main': onMain,
					'on-main-muted': onMain === '#ffffff' ? 'rgba(255,255,255,.78)' : 'rgba(29,35,39,.78)',
					accent: accent,
					'on-accent': textOn( accent ),
					page: mix( accent, '#ffffff', 0.96 ),
					line: contrast( main, '#ffffff' ) >= 3 ? mix( main, '#ffffff', 0.86 ) : '#dcdcde'
				};
				Object.keys( vars ).forEach( function ( k ) {
					pv.style.setProperty( '--icmm-' + k, vars[ k ] );
				} );
				brandForm.style.setProperty( '--icmm-pv-main', main );
				[ mainIn, accentIn ].forEach( function ( el ) {
					var code = el.parentNode.querySelector( '.icmm-colour-hex' );
					if ( code ) {
						code.textContent = el.value;
					}
				} );
			};
			mainIn.addEventListener( 'input', paint );
			accentIn.addEventListener( 'input', paint );
			paint();
		}

		// Master switch: green edge when on.
		var sw = document.querySelector( '.icmm-switch input' );
		if ( sw ) {
			sw.addEventListener( 'change', function () {
				sw.closest( '.icmm-switch-card' ).classList.toggle( 'is-on', sw.checked );
			} );
		}

		// Bulk user assignment: live filter + select-all/none of shown users.
		var filter = document.querySelector( '.icmm-user-filter' );
		var multi  = document.querySelector( '.icmm-user-multiselect' );
		if ( filter && multi ) {
			filter.addEventListener( 'input', function () {
				var q = filter.value.toLowerCase();
				Array.prototype.forEach.call( multi.options, function ( o ) {
					o.hidden = q && o.text.toLowerCase().indexOf( q ) === -1;
				} );
			} );
		}
		if ( multi ) {
			var all = document.querySelector( '.icmm-select-all' );
			var none = document.querySelector( '.icmm-select-none' );
			if ( all ) {
				all.addEventListener( 'click', function () {
					Array.prototype.forEach.call( multi.options, function ( o ) {
						if ( ! o.hidden ) {
							o.selected = true;
						}
					} );
				} );
			}
			if ( none ) {
				none.addEventListener( 'click', function () {
					Array.prototype.forEach.call( multi.options, function ( o ) {
						o.selected = false;
					} );
				} );
			}
		}

		// Menu Order tab: drag to reorder, plus ↑/↓ buttons. Each row carries its
		// own hidden order[] input, so the DOM order IS the submitted order — no
		// serialisation needed.
		var orderList = document.querySelector( '.icmm-order-list' );
		if ( orderList ) {
			var dragging = null;

			orderList.addEventListener( 'dragstart', function ( e ) {
				var li = e.target.closest( '.icmm-order-item' );
				if ( ! li ) {
					return;
				}
				dragging = li;
				li.classList.add( 'icmm-dragging' );
				if ( e.dataTransfer ) {
					e.dataTransfer.effectAllowed = 'move';
				}
			} );

			orderList.addEventListener( 'dragend', function () {
				if ( dragging ) {
					dragging.classList.remove( 'icmm-dragging' );
				}
				dragging = null;
			} );

			orderList.addEventListener( 'dragover', function ( e ) {
				if ( ! dragging ) {
					return;
				}
				e.preventDefault();
				var after = afterElement( orderList, e.clientY );
				if ( null === after ) {
					orderList.appendChild( dragging );
				} else if ( after !== dragging ) {
					orderList.insertBefore( dragging, after );
				}
			} );

			function afterElement( container, y ) {
				var items = Array.prototype.slice.call(
					container.querySelectorAll( '.icmm-order-item:not(.icmm-dragging)' )
				);
				var closest = { offset: -Infinity, el: null };
				items.forEach( function ( el ) {
					var box = el.getBoundingClientRect();
					var offset = y - box.top - box.height / 2;
					if ( offset < 0 && offset > closest.offset ) {
						closest = { offset: offset, el: el };
					}
				} );
				return closest.el;
			}

			orderList.addEventListener( 'click', function ( e ) {
				var up = e.target.closest( '.icmm-move-up' );
				var down = e.target.closest( '.icmm-move-down' );
				if ( ! up && ! down ) {
					return;
				}
				e.preventDefault();
				var li = e.target.closest( '.icmm-order-item' );
				if ( ! li ) {
					return;
				}
				if ( up && li.previousElementSibling ) {
					orderList.insertBefore( li, li.previousElementSibling );
				} else if ( down && li.nextElementSibling ) {
					orderList.insertBefore( li.nextElementSibling, li );
				}
			} );
		}
	} );
} )();
