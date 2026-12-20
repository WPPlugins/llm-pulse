/* global Chart, llmpulseAdmin, wp */
/**
 * LLM Pulse admin: charts, pollers for async work, confirmations, support chat.
 * No build step: plain ES5-compatible JavaScript on WordPress globals.
 */
( function () {
	'use strict';

	var __ = wp.i18n.__;
	var cfg = window.llmpulseAdmin || { restNamespace: 'llmpulse/v1', locale: 'en-US', pollInterval: 4000 };

	function numberFormat( value, decimals ) {
		try {
			return new Intl.NumberFormat( cfg.locale, { maximumFractionDigits: decimals, minimumFractionDigits: 0 } ).format( value );
		} catch ( e ) {
			return String( value );
		}
	}

	/* Annotation markers: vertical dashed lines with a dot on top. */
	var annotationPlugin = {
		id: 'llmpulseAnnotations',
		afterDatasetsDraw: function ( chart ) {
			var notes = chart.config.options.plugins.llmpulseAnnotations || [];
			if ( ! notes.length || ! chart.scales.x ) {
				return;
			}
			var ctx = chart.ctx;
			var labels = chart.data.labels || [];
			var area = chart.chartArea;
			notes.forEach( function ( note ) {
				var idx = -1;
				for ( var i = 0; i < labels.length; i++ ) {
					if ( labels[ i ] <= note.date ) {
						idx = i;
					}
				}
				if ( idx < 0 ) {
					return;
				}
				var x = chart.scales.x.getPixelForValue( idx );
				ctx.save();
				ctx.strokeStyle = note.color || '#6366f1';
				ctx.setLineDash( [ 4, 4 ] );
				ctx.beginPath();
				ctx.moveTo( x, area.top + 6 );
				ctx.lineTo( x, area.bottom );
				ctx.stroke();
				ctx.setLineDash( [] );
				ctx.fillStyle = note.color || '#6366f1';
				ctx.beginPath();
				ctx.arc( x, area.top + 6, 4, 0, Math.PI * 2 );
				ctx.fill();
				ctx.restore();
			} );
		},
	};

	function buildChart( canvas ) {
		var conf;
		try {
			conf = JSON.parse( canvas.getAttribute( 'data-llmpulse-chart' ) );
		} catch ( e ) {
			return;
		}
		if ( typeof Chart === 'undefined' ) {
			return;
		}
		var isDoughnut = conf.type === 'doughnut';
		var datasets = conf.datasets.map( function ( ds ) {
			var copy = Object.assign( {}, ds );
			if ( conf.type === 'line' ) {
				copy.tension = 0.3;
				copy.pointRadius = 2;
				copy.spanGaps = true;
				copy.fill = false;
				copy.backgroundColor = copy.backgroundColor || copy.borderColor;
			}
			if ( conf.type === 'bar' && ! copy.backgroundColor ) {
				copy.backgroundColor = '#2f00ff';
			}
			return copy;
		} );
		var suffix = conf.percent ? '%' : '';
		var options = {
			responsive: true,
			maintainAspectRatio: false,
			animation: false,
			interaction: { mode: isDoughnut ? 'nearest' : 'index', intersect: false },
			plugins: {
				legend: { display: datasets.length > 1 || isDoughnut, position: isDoughnut ? 'right' : 'bottom', labels: { boxWidth: 12 } },
				tooltip: {
					callbacks: {
						label: function ( item ) {
							var v = item.raw;
							var label = item.dataset.label || item.label || '';
							if ( v === null || v === undefined ) {
								return label + ': –';
							}
							return label + ': ' + numberFormat( v, 1 ) + suffix;
						},
						afterBody: function ( items ) {
							var notes = conf.annotations || [];
							if ( ! items.length || ! notes.length ) {
								return '';
							}
							var labels = items[ 0 ].chart.data.labels;
							var i = items[ 0 ].dataIndex;
							var start = labels[ i ];
							var end = labels[ i + 1 ] || '9999-12-31';
							return notes.filter( function ( n ) {
								return n.date >= start && n.date < end;
							} ).map( function ( n ) {
								return '● ' + n.title;
							} );
						},
					},
				},
				llmpulseAnnotations: conf.annotations || [],
			},
		};
		if ( ! isDoughnut ) {
			options.indexAxis = conf.horizontal ? 'y' : 'x';
			options.scales = {
				x: { stacked: !! conf.stacked, grid: { display: false }, ticks: { maxTicksLimit: 10 } },
				y: {
					stacked: !! conf.stacked,
					beginAtZero: true,
					reverse: !! conf.reverse,
					ticks: {
						callback: function ( v ) {
							return numberFormat( v, 1 ) + suffix;
						},
					},
				},
			};
			if ( conf.stacked && conf.percent ) {
				options.scales.y.max = 100; // Shares of a whole: the axis ends at 100%.
			}
			if ( conf.horizontal ) {
				var tmp = options.scales.x;
				options.scales.x = options.scales.y;
				options.scales.y = tmp;
			}
		} else {
			options.cutout = '62%';
		}
		/* eslint-disable no-new */
		new Chart( canvas.getContext( '2d' ), {
			type: conf.type,
			data: { labels: conf.labels, datasets: datasets },
			options: options,
			plugins: [ annotationPlugin ],
		} );
	}

	/* Pollers: GET llmpulse/v1/<path> until { done: true }, then reload. */
	function startPoller( el ) {
		var path = el.getAttribute( 'data-llmpulse-poll' );
		var label = el.querySelector( '.llmpulse-poller__label' );
		var tries = 0;
		function tick() {
			tries++;
			wp.apiFetch( { path: cfg.restNamespace + path } ).then( function ( res ) {
				if ( res && res.status_label && label ) {
					label.textContent = res.status_label;
				}
				if ( res && res.done ) {
					el.classList.add( 'is-done' );
					var spinner = el.querySelector( '.spinner' );
					if ( spinner ) {
						spinner.classList.remove( 'is-active' );
					}
					if ( label ) {
						label.textContent = res.status_label || __( 'Done. Reloading…', 'llm-pulse' );
					}
					window.setTimeout( function () {
						window.location.reload();
					}, 600 );
					return;
				}
				if ( tries < 180 ) {
					window.setTimeout( tick, cfg.pollInterval );
				}
			} ).catch( function () {
				if ( tries < 180 ) {
					window.setTimeout( tick, cfg.pollInterval * 2 );
				}
			} );
		}
		window.setTimeout( tick, cfg.pollInterval );
	}

	/* Support chat on the Help page. */
	function initChat( form ) {
		var log = document.getElementById( 'llmpulse-chat-log' );
		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			var input = form.querySelector( 'textarea' );
			var question = ( input.value || '' ).trim();
			if ( ! question ) {
				return;
			}
			var mine = document.createElement( 'div' );
			mine.className = 'llmpulse-chat__msg is-user';
			mine.textContent = question;
			log.appendChild( mine );
			input.value = '';
			var wait = document.createElement( 'div' );
			wait.className = 'llmpulse-chat__msg is-assistant';
			wait.textContent = __( 'Thinking…', 'llm-pulse' );
			log.appendChild( wait );
			wp.apiFetch( { path: cfg.restNamespace + '/support/ask', method: 'POST', data: { question: question } } ).then( function ( res ) {
				wait.innerHTML = res.html || '';
			} ).catch( function ( err ) {
				wait.textContent = ( err && err.message ) || __( 'LLM Pulse could not answer right now.', 'llm-pulse' );
			} );
		} );
	}

	function onReady() {
		document.querySelectorAll( 'canvas[data-llmpulse-chart]' ).forEach( buildChart );
		document.querySelectorAll( '[data-llmpulse-poll]' ).forEach( startPoller );
		/* Custom dates win over the period: picking a period clears them, or it would not apply. */
		document.querySelectorAll( '.llmpulse-filters select[name=range]' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				select.form.querySelectorAll( 'input[name=from], input[name=to]' ).forEach( function ( input ) {
					input.value = '';
				} );
			} );
		} );
		document.querySelectorAll( 'form[data-confirm]' ).forEach( function ( form ) {
			form.addEventListener( 'submit', function ( ev ) {
				// eslint-disable-next-line no-alert
				if ( ! window.confirm( form.getAttribute( 'data-confirm' ) ) ) {
					ev.preventDefault();
				}
			} );
		} );
		document.querySelectorAll( '[data-llmpulse-copy]' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var target = document.getElementById( btn.getAttribute( 'data-llmpulse-copy' ) );
				if ( target && navigator.clipboard ) {
					navigator.clipboard.writeText( target.value || target.textContent );
					btn.textContent = __( 'Copied', 'llm-pulse' );
				}
			} );
		} );
		document.querySelectorAll( '[data-llmpulse-check-all]' ).forEach( function ( box ) {
			box.addEventListener( 'change', function () {
				var scope = document.getElementById( box.getAttribute( 'data-llmpulse-check-all' ) );
				if ( scope ) {
					scope.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( c ) {
						c.checked = box.checked;
					} );
				}
			} );
		} );
		var chat = document.getElementById( 'llmpulse-chat-form' );
		if ( chat ) {
			initChat( chat );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', onReady );
	} else {
		onReady();
	}
}() );

/* SEO hub helpers: character counters and JSON-LD templates. */
( function () {
	function init() {
		document.querySelectorAll( '[data-llmpulse-count]' ).forEach( function ( el ) {
			if ( el.dataset.llmpulseCounted ) {
				return;
			}
			el.dataset.llmpulseCounted = '1';
			var out = document.createElement( 'span' );
			out.className = 'description llmpulse-count';
			el.insertAdjacentElement( 'afterend', out );
			var update = function () {
				var n = el.value.length;
				var max = parseInt( el.getAttribute( 'data-llmpulse-count' ), 10 );
				out.textContent = n + ' / ' + max;
				out.style.color = n > max ? '#b32d2e' : '';
			};
			el.addEventListener( 'input', update );
			update();
		} );
		document.querySelectorAll( 'select.llmpulse-schema-template' ).forEach( function ( sel ) {
			sel.addEventListener( 'change', function () {
				var target = document.getElementById( sel.getAttribute( 'data-target' ) );
				if ( sel.value && target ) {
					if ( ! target.value.trim() || window.confirm( sel.options[ sel.selectedIndex ].text + '?' ) ) {
						target.value = sel.value;
						target.dispatchEvent( new Event( 'input' ) );
					}
				}
				sel.value = '';
			} );
		} );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
