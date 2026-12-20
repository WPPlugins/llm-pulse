/**
 * SEO box of the classic editor: character counters and JSON-LD templates.
 */
( function () {
	document.querySelectorAll( '.llmpulse-seo-metabox [data-llmpulse-count]' ).forEach( function ( el ) {
		var out = document.createElement( 'span' );
		out.className = 'description llmpulse-count';
		el.parentNode.appendChild( out );
		var update = function () {
			var n = el.value.length, max = parseInt( el.getAttribute( 'data-llmpulse-count' ), 10 );
			out.textContent = ' ' + n + ' / ' + max;
			out.style.color = n > max ? '#b32d2e' : '';
		};
		el.addEventListener( 'input', update );
		update();
	} );
	document.querySelectorAll( '.llmpulse-seo-metabox .llmpulse-schema-template' ).forEach( function ( sel ) {
		sel.addEventListener( 'change', function () {
			var target = document.getElementById( sel.getAttribute( 'data-target' ) );
			if ( sel.value && target && ( ! target.value.trim() || window.confirm( sel.options[ sel.selectedIndex ].text ) ) ) {
				target.value = sel.value;
			}
			sel.value = '';
		} );
	} );
} )();
