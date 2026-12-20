/**
 * LLM Pulse SEO panel for the block editor: SEO title and meta description
 * with a search result preview and length meters, robots and canonical,
 * share image, structured data type and custom JSON-LD with templates.
 * Only the parts whose feature is on (and not owned by another SEO plugin)
 * are shown.
 */
( function ( wp, data ) {
	if ( ! wp || ! wp.plugins || ! data ) {
		return;
	}
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var C = wp.components;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	var MediaUpload = wp.blockEditor && wp.blockEditor.MediaUpload;
	var MediaUploadCheck = wp.blockEditor && wp.blockEditor.MediaUploadCheck;
	if ( ! Panel ) {
		return;
	}
	var K = data.keys;
	var parts = data.parts || {};

	function render( template, title ) {
		var out = String( template )
			.split( '%title%' ).join( title )
			.split( '%sep%' ).join( data.separator )
			.split( '%site%' ).join( data.site )
			.split( '%tagline%' ).join( data.tagline )
			.split( '%page%' ).join( '' );
		return out.replace( /\s+/g, ' ' ).trim();
	}

	function Meter( props ) {
		var n = props.value.length;
		var status = n === 0 ? 'empty' : ( n < props.min ? 'short' : ( n > props.max ? 'long' : 'good' ) );
		var labels = {
			empty: __( 'Empty: a fallback is used', 'llm-pulse' ),
			short: __( 'A bit short', 'llm-pulse' ),
			long: __( 'May be cut in search results', 'llm-pulse' ),
			good: __( 'Good length', 'llm-pulse' )
		};
		var pct = Math.min( 100, Math.round( ( n / props.max ) * 100 ) );
		return el( 'div', { className: 'llmpulse-seo-meter is-' + status },
			el( 'div', { className: 'llmpulse-seo-meter__bar' }, el( 'span', { style: { width: pct + '%' } } ) ),
			/* translators: 1: characters used, 2: recommended maximum, 3: status. */
			el( 'small', null, sprintf( _n( '%1$d / %2$d character. %3$s', '%1$d / %2$d characters. %3$s', props.max, 'llm-pulse' ), n, props.max, labels[ status ] ) )
		);
	}

	function Light( props ) {
		var a = props.result;
		var status = a ? a.status : 'none';
		return el( 'span', { className: 'llmpulse-light is-' + status, title: props.kind + ( a ? ': ' + a.score : '' ) },
			el( 'span', { className: 'llmpulse-light__dot', 'aria-hidden': 'true' } ),
			props.kind + ( a ? ' ' + a.score : '' ),
			el( 'span', { className: 'screen-reader-text' }, a ? ': ' + ( data.labels[ status ] || status ) : '' )
		);
	}

	function Checks( props ) {
		if ( ! props.result ) {
			return null;
		}
		return el( 'ul', { className: 'llmpulse-checks' }, props.result.checks.map( function ( c ) {
			return el( 'li', { key: c.id, className: 'is-' + c.status },
				el( 'span', { className: 'llmpulse-light__dot', 'aria-hidden': 'true' } ), ' ', c.text );
		} ) );
	}

	function Analysis( props ) {
		var state = useState( null );
		var timer = useRef( null );
		var p = props.post;
		var meta = p.meta;
		var input = JSON.stringify( [ p.title, p.content, p.slug, meta[ K.title ], meta[ K.description ], meta[ K.focus ] ] );
		useEffect( function () {
			clearTimeout( timer.current );
			if ( state[ 0 ] ) {
				// Keep showing the last result while the new one loads.
				state[ 1 ]( Object.assign( {}, state[ 0 ], { stale: true } ) );
			}
			timer.current = setTimeout( function () {
				apiFetch( {
					path: '/llmpulse/v1/seo/analysis',
					method: 'POST',
					data: {
						post_id: p.id,
						title: p.title,
						content: p.content,
						slug: p.slug,
						seo_title: meta[ K.title ] || '',
						description: meta[ K.description ] || '',
						focus: meta[ K.focus ] || ''
					}
				} ).then( function ( r ) { state[ 1 ]( r ); } ).catch( function () {} );
			}, 1200 );
			return function () { clearTimeout( timer.current ); };
		}, [ input ] );
		var r = state[ 0 ];
		var prompts = data.prompts || [];
		return el( 'div', { className: 'llmpulse-analysis' + ( r && r.stale ? ' is-loading' : '' ) },
			el( 'div', { className: 'llmpulse-analysis__lights' },
				el( Light, { kind: 'SEO', result: r && r.seo } ),
				el( Light, { kind: 'GEO', result: r && r.geo } )
			),
			el( C.TextControl, {
				label: __( 'Focus keyphrase or target prompt', 'llm-pulse' ),
				value: meta[ K.focus ] || '',
				list: prompts.length ? 'llmpulse-prompts' : undefined,
				help: prompts.length ? __( 'Pick one of the prompts you track in LLM Pulse, or type a keyphrase.', 'llm-pulse' ) : __( 'The keyphrase or question this page should win.', 'llm-pulse' ),
				onChange: function ( v ) { props.set( K.focus, v ); }
			} ),
			prompts.length ? el( 'datalist', { id: 'llmpulse-prompts' }, prompts.map( function ( t, i ) { return el( 'option', { key: i, value: t } ); } ) ) : null,
			r ? el( Fragment, null,
				el( C.PanelRow, null, el( 'strong', null, 'GEO · ' + ( data.labels[ r.geo.status ] || '' ) ) ),
				el( Checks, { result: r.geo } ),
				el( C.PanelRow, null, el( 'strong', null, 'SEO · ' + ( data.labels[ r.seo.status ] || '' ) ) ),
				el( Checks, { result: r.seo } )
			) : el( C.Spinner, null )
		);
	}

	function SeoPanel() {
		var post = useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return {
				meta: ed.getEditedPostAttribute( 'meta' ) || {},
				title: ed.getEditedPostAttribute( 'title' ) || '',
				excerpt: ed.getEditedPostAttribute( 'excerpt' ) || '',
				link: ed.getPermalink ? ed.getPermalink() : '',
				status: ed.getEditedPostAttribute( 'status' ),
				id: ed.getCurrentPostId(),
				slug: ed.getEditedPostAttribute( 'slug' ) || '',
				content: parts.analysis ? ed.getEditedPostContent() : ''
			};
		}, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;
		var schemaError = useState( '' );
		var meta = post.meta;
		var set = function ( key, value ) {
			var m = {};
			m[ key ] = value;
			editPost( { meta: m } );
		};
		var children = [];
		if ( parts.analysis ) {
			children.push( el( Analysis, { key: 'analysis', post: post, set: set } ) );
		}

		if ( parts.meta ) {
			var seoTitle = meta[ K.title ] || '';
			var desc = meta[ K.description ] || '';
			var shownTitle = render( seoTitle || data.template, post.title );
			var shownDesc = desc || post.excerpt || __( 'Search engines will pick text from the page.', 'llm-pulse' );
			children.push(
				el( 'div', { key: 'preview', className: 'llmpulse-seo-preview', 'aria-label': __( 'Search result preview', 'llm-pulse' ) },
					el( 'div', { className: 'llmpulse-seo-preview__url' }, post.link || data.home ),
					el( 'div', { className: 'llmpulse-seo-preview__title' }, shownTitle.length > 62 ? shownTitle.slice( 0, 60 ) + '…' : shownTitle ),
					el( 'div', { className: 'llmpulse-seo-preview__desc' }, shownDesc.length > 160 ? shownDesc.slice( 0, 157 ) + '…' : shownDesc )
				),
				el( C.TextControl, {
					key: 'title',
					label: __( 'SEO title', 'llm-pulse' ),
					value: seoTitle,
					placeholder: render( data.template, post.title ),
					help: sprintf( /* translators: %s: list of variables. */ __( 'Variables: %s.', 'llm-pulse' ), '%title%, %sep%, %site%, %tagline%, %page%' ),
					onChange: function ( v ) { set( K.title, v ); }
				} ),
				el( Meter, { key: 'tm', value: shownTitle, min: 30, max: 60 } ),
				el( C.TextareaControl, {
					key: 'desc',
					label: __( 'Meta description', 'llm-pulse' ),
					value: desc,
					placeholder: post.excerpt,
					rows: 3,
					onChange: function ( v ) { set( K.description, v ); }
				} ),
				el( Meter, { key: 'dm', value: desc, min: 120, max: 158 } ),
				el( C.ToggleControl, {
					key: 'noindex',
					label: __( 'Hide from search engines (noindex)', 'llm-pulse' ),
					checked: !! meta[ K.noindex ],
					onChange: function ( v ) { set( K.noindex, v ); }
				} ),
				el( C.ToggleControl, {
					key: 'nofollow',
					label: __( 'Do not follow links (nofollow)', 'llm-pulse' ),
					checked: !! meta[ K.nofollow ],
					onChange: function ( v ) { set( K.nofollow, v ); }
				} ),
				el( C.TextControl, {
					key: 'canonical',
					type: 'url',
					label: __( 'Canonical URL', 'llm-pulse' ),
					value: meta[ K.canonical ] || '',
					placeholder: post.link,
					onChange: function ( v ) { set( K.canonical, v ); }
				} )
			);
		}

		if ( parts.social && MediaUpload ) {
			var img = meta[ K.ogImage ] || 0;
			children.push(
				el( 'div', { key: 'og', className: 'llmpulse-seo-field' },
					el( 'p', { className: 'components-base-control__label' }, __( 'Share image', 'llm-pulse' ) ),
					el( MediaUploadCheck, null,
						el( MediaUpload, {
							onSelect: function ( media ) { set( K.ogImage, media.id ); },
							allowedTypes: [ 'image' ],
							value: img,
							render: function ( o ) {
								return el( Fragment, null,
									el( C.Button, { variant: 'secondary', onClick: o.open }, img ? __( 'Replace image', 'llm-pulse' ) : __( 'Choose image', 'llm-pulse' ) ),
									img ? el( C.Button, { variant: 'link', isDestructive: true, onClick: function () { set( K.ogImage, 0 ); } }, __( 'Remove', 'llm-pulse' ) ) : null
								);
							}
						} )
					),
					el( 'p', { className: 'description' }, img ? sprintf( /* translators: %d: attachment ID. */ __( 'Image #%d', 'llm-pulse' ), img ) : __( 'Empty: the featured image.', 'llm-pulse' ) )
				)
			);
		}

		if ( parts.schema ) {
			var types = data.schemaTypes || {};
			children.push( el( C.SelectControl, {
				key: 'stype',
				label: __( 'Structured data type', 'llm-pulse' ),
				value: meta[ K.schemaType ] || '',
				options: Object.keys( types ).map( function ( k ) { return { value: k, label: types[ k ] }; } ),
				onChange: function ( v ) { set( K.schemaType, v ); }
			} ) );
		}

		if ( parts.custom_schema ) {
			var tpl = data.templates || {};
			var json = meta[ K.schema ] || '';
			children.push(
				el( C.SelectControl, {
					key: 'tpl',
					label: __( 'Custom structured data', 'llm-pulse' ),
					value: '',
					options: [ { value: '', label: __( 'Insert a template…', 'llm-pulse' ) } ].concat( Object.keys( tpl ).map( function ( k ) { return { value: k, label: k }; } ) ),
					onChange: function ( k ) {
						if ( k && tpl[ k ] && ( ! json.trim() || window.confirm( __( 'Replace the current JSON-LD with this template?', 'llm-pulse' ) ) ) ) {
							set( K.schema, tpl[ k ] );
							schemaError[ 1 ]( '' );
						}
					}
				} ),
				el( C.TextareaControl, {
					key: 'json',
					className: 'llmpulse-seo-json',
					label: 'JSON-LD',
					value: json,
					rows: 10,
					help: schemaError[ 0 ] || sprintf( /* translators: %s: list of variables. */ __( 'Variables: %s. Invalid JSON is not saved.', 'llm-pulse' ), '{{title}}, {{url}}, {{description}}, {{image}}, {{date_published}}, {{date_modified}}, {{author}}, {{site_name}}, {{site_url}}, {{logo}}, {{org_id}}' ),
					onChange: function ( v ) {
						set( K.schema, v );
						if ( ! v.trim() ) {
							schemaError[ 1 ]( '' );
							return;
						}
						try {
							var parsed = JSON.parse( v );
							schemaError[ 1 ]( parsed && typeof parsed === 'object' && ( parsed[ '@type' ] || parsed[ '@graph' ] || Array.isArray( parsed ) ) ? '' : __( 'Every item needs a "@type" (for example "FAQPage").', 'llm-pulse' ) );
						} catch ( e ) {
							/* translators: %s: JSON parser message. */
							schemaError[ 1 ]( sprintf( __( 'This is not valid JSON: %s', 'llm-pulse' ), e.message ) );
						}
					}
				} )
			);
			if ( 'publish' === post.status && post.link ) {
				children.push( el( 'p', { key: 'test' },
					el( C.ExternalLink, { href: 'https://search.google.com/test/rich-results?url=' + encodeURIComponent( post.link ) }, __( 'Google Rich Results Test', 'llm-pulse' ) )
				) );
			}
		}

		return el( Panel, { name: 'llmpulse-seo', title: __( 'SEO (LLM Pulse)', 'llm-pulse' ), className: 'llmpulse-seo-panel' }, children );
	}

	wp.plugins.registerPlugin( 'llmpulse-seo', { render: SeoPanel, icon: null } );
} )( window.wp, window.llmpulseSeo );
