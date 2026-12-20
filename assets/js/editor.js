/* global wp, llmpulseEditor */
/**
 * LLM Pulse sidebar for the block editor. Plain JS on WordPress globals.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var _n = wp.i18n._n;
	var components = wp.components;
	var PanelBody = components.PanelBody;
	var Button = components.Button;
	var Spinner = components.Spinner;
	var Notice = components.Notice;
	var TextareaControl = components.TextareaControl;
	var SelectControl = components.SelectControl;
	var editorPkg = wp.editor && wp.editor.PluginSidebar ? wp.editor : wp.editPost;
	var PluginSidebar = editorPkg.PluginSidebar;
	var PluginSidebarMoreMenuItem = editorPkg.PluginSidebarMoreMenuItem;
	var cfg = window.llmpulseEditor || {};
	var NS = 'llmpulse/v1';

	function errorText( err ) {
		if ( err && err.error && err.error.message ) {
			return err.error.message;
		}
		return ( err && err.message ) || __( 'LLM Pulse could not complete the request.', 'llm-pulse' );
	}

	function Icon() {
		return el( 'img', { src: cfg.icon, width: 20, height: 20, alt: '', style: { borderRadius: '4px' } } );
	}

	function Stat( props ) {
		return el( 'div', { className: 'llmpulse-ed-stat' }, el( 'span', { className: 'llmpulse-ed-stat__value' }, props.value ), el( 'span', { className: 'llmpulse-ed-stat__label' }, props.label ) );
	}

	function Spark( props ) {
		var data = props.data || [];
		if ( data.length < 2 ) {
			return null;
		}
		var values = data.map( function ( p ) {
			return Number( p.value ) || 0;
		} );
		var max = Math.max.apply( null, values ) || 1;
		var points = values.map( function ( v, i ) {
			return ( i / ( values.length - 1 ) * 100 ).toFixed( 2 ) + ',' + ( 28 - v / max * 26 ).toFixed( 2 );
		} ).join( ' ' );
		return el( 'svg', { className: 'llmpulse-ed-spark', viewBox: '0 0 100 30', preserveAspectRatio: 'none', 'aria-hidden': true },
			el( 'polyline', { fill: 'none', stroke: 'currentColor', strokeWidth: 2, vectorEffect: 'non-scaling-stroke', points: points } ) );
	}

	function CitationsPanel( props ) {
		var d = props.data;
		if ( ! d.published ) {
			return el( 'p', null, __( 'Publish this page to see how AI assistants cite it.', 'llm-pulse' ) );
		}
		if ( d.error ) {
			return el( Notice, { status: 'warning', isDismissible: false }, d.error.message );
		}
		if ( ! d.cited ) {
			return el( Fragment, null,
				el( 'p', { className: 'llmpulse-ed-empty' }, __( 'No AI answer has cited this page in the last 90 days.', 'llm-pulse' ) ),
				el( 'p', { className: 'description' }, __( 'Optimize it below, or check which prompts it should answer on the Prompts page.', 'llm-pulse' ) ) );
		}
		return el( Fragment, null,
			el( 'div', { className: 'llmpulse-ed-stats' },
				el( Stat, { value: String( d.stats.responses ), label: ( cfg.metrics || {} ).responses || __( 'Citing Responses', 'llm-pulse' ) } ),
				el( Stat, { value: d.stats.citation_rate === null ? '–' : d.stats.citation_rate.toFixed( 1 ) + '%', label: ( cfg.metrics || {} ).citation_rate || __( 'Citation Rate', 'llm-pulse' ) } ),
				el( Stat, { value: d.stats.avg_position ? Number( d.stats.avg_position ).toFixed( 1 ) : '–', label: ( cfg.metrics || {} ).avg_position || __( 'Position', 'llm-pulse' ) } ) ),
			el( Spark, { data: d.series } ),
			el( 'ul', { className: 'llmpulse-ed-models' }, d.models.map( function ( m ) {
				return el( 'li', { key: m.model }, m.logo ? el( 'img', { src: m.logo, width: 14, height: 14, alt: '' } ) : null, ' ', m.label, el( 'strong', null, String( m.count ) ) );
			} ) ),
			d.stats.last_seen ? el( 'p', { className: 'description' }, /* translators: %s: time ago, e.g. 3 days ago. */ sprintf( __( 'Last cited %s.', 'llm-pulse' ), d.stats.last_seen ) ) : null );
	}

	function PromptsPanel( props ) {
		var list = props.data.prompts || [];
		if ( ! list.length ) {
			return el( 'p', { className: 'description' }, __( 'No citing prompts yet.', 'llm-pulse' ) );
		}
		return el( 'ul', { className: 'llmpulse-ed-prompts' }, list.map( function ( p, i ) {
			return el( 'li', { key: i },
				el( 'a', { href: p.answer_url, target: '_blank', rel: 'noopener noreferrer' }, p.text ),
				el( 'span', { className: 'llmpulse-ed-meta' }, p.model_label + ( p.position ? ' · #' + p.position : '' ) + ( p.when ? ' · ' + p.when : '' ) ) );
		} ) );
	}

	function PagePanel( props ) {
		var page = props.data.page;
		if ( ! page ) {
			return el( 'p', { className: 'description' }, __( 'LLM Pulse has not analyzed the content of this page yet.', 'llm-pulse' ) );
		}
		var items = [];
		if ( page.brand_mentioned === true ) {
			items.push( el( Notice, { key: 'b', status: 'success', isDismissible: false }, __( 'This page names your brand: AI answers that cite it can mention you.', 'llm-pulse' ) ) );
		} else if ( page.brand_mentioned === false ) {
			items.push( el( Notice, { key: 'b', status: 'warning', isDismissible: false }, __( 'This page does not name your brand. Answers that cite it may not mention you.', 'llm-pulse' ) ) );
		}
		if ( page.competitors && page.competitors.length ) {
			items.push( el( 'p', { key: 'c' }, /* translators: %s: competitor names. */ sprintf( __( 'Competitors named on this page: %s', 'llm-pulse' ), page.competitors.join( ', ' ) ) ) );
		}
		if ( page.last_crawled ) {
			items.push( el( 'p', { key: 'l', className: 'description' }, /* translators: %s: time ago. */ sprintf( __( 'Last read by LLM Pulse %s.', 'llm-pulse' ), page.last_crawled ) ) );
		}
		return el( Fragment, null, items );
	}

	function TrafficPanel( props ) {
		var bots = props.data.bots || [];
		var refs = props.data.referrals || [];
		return el( Fragment, null,
			el( 'h3', { className: 'llmpulse-ed-h' }, __( 'AI crawlers (30 days)', 'llm-pulse' ) ),
			bots.length ? el( 'ul', null, bots.map( function ( b ) {
				return el( 'li', { key: b.bot }, b.name + ': ', el( 'strong', null, String( b.hits ) ), el( 'span', { className: 'llmpulse-ed-meta' }, ' ' + b.last_seen ) );
			} ) ) : el( 'p', { className: 'description' }, __( 'No AI crawler visited this page yet.', 'llm-pulse' ) ),
			el( 'h3', { className: 'llmpulse-ed-h' }, __( 'Visits from AI assistants (30 days)', 'llm-pulse' ) ),
			refs.length ? el( 'ul', null, refs.map( function ( r ) {
				return el( 'li', { key: r.source }, r.name + ': ', el( 'strong', null, String( r.visits ) ) );
			} ) ) : el( 'p', { className: 'description' }, __( 'No visit from an AI assistant yet.', 'llm-pulse' ) ) );
	}

	function OptimizePanel( props ) {
		var postId = props.postId;
		var task = props.data.task;
		var _s = useState( '' ), instructions = _s[ 0 ], setInstructions = _s[ 1 ];
		var _p = useState( '' ), promptId = _p[ 0 ], setPromptId = _p[ 1 ];
		var _o = useState( [] ), prompts = _o[ 0 ], setPrompts = _o[ 1 ];
		var _b = useState( false ), busy = _b[ 0 ], setBusy = _b[ 1 ];
		var _e = useState( '' ), error = _e[ 0 ], setError = _e[ 1 ];
		var _i = useState( {} ), inserted = _i[ 0 ], setInserted = _i[ 1 ];

		useEffect( function () {
			wp.apiFetch( { path: NS + '/prompts' } ).then( setPrompts ).catch( function () {} );
		}, [] );

		useEffect( function () {
			// Only a generation in flight changes on its own.
			if ( ! task || [ 'pending', 'processing' ].indexOf( task.status ) === -1 ) {
				return undefined;
			}
			var timer = window.setInterval( function () {
				wp.apiFetch( { path: NS + '/status/task/' + encodeURIComponent( task.id ) } ).then( function ( res ) {
					if ( res.done ) {
						window.clearInterval( timer );
						props.reload();
					}
				} );
			}, 4000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [ task && task.id, task && task.status ] );

		function start() {
			setBusy( true );
			setError( '' );
			wp.apiFetch( { path: NS + '/post/' + postId + '/optimize', method: 'POST', data: { instructions: instructions, prompt_id: promptId } } ).then( function () {
				setBusy( false );
				props.reload();
			} ).catch( function ( err ) {
				setBusy( false );
				setError( errorText( err ) );
			} );
		}

		function insert( add ) {
			var blocks = wp.blocks.parse( add.blocks );
			wp.data.dispatch( 'core/block-editor' ).insertBlocks( blocks );
			var next = Object.assign( {}, inserted );
			next[ add.index ] = true;
			setInserted( next );
		}

		function applyMeta( text ) {
			wp.data.dispatch( 'core/editor' ).editPost( { excerpt: text } );
		}

		var children = [];
		if ( ! cfg.canWrite ) {
			return el( 'p', { className: 'description' }, __( 'Your role can read AI insights but not run GEO Writer.', 'llm-pulse' ) );
		}
		if ( task && [ 'pending', 'processing' ].indexOf( task.status ) > -1 && ! task.result ) {
			children.push( el( 'p', { key: 'run' }, el( Spinner, null ), ' ', /* translators: %s: task status. */ sprintf( __( 'GEO Writer is analyzing this page (%s). This takes a few minutes.', 'llm-pulse' ), task.status_label ) ) );
		}
		if ( task && task.result ) {
			var r = task.result;
			children.push( el( 'div', { key: 'res', className: 'llmpulse-ed-result' },
				r.score !== null && r.score !== undefined ? el( 'p', null, el( 'strong', null, /* translators: %s: score from 0 to 10. */ sprintf( __( 'AI readiness of this page: %s/10', 'llm-pulse' ), r.score ) ) ) : null,
				r.assessment ? el( 'p', null, r.assessment ) : null,
				r.updates.length ? el( 'h3', { className: 'llmpulse-ed-h' }, __( 'Priority updates', 'llm-pulse' ) ) : null,
				r.updates.length ? el( 'ol', null, r.updates.map( function ( u, i ) {
					return el( 'li', { key: i, className: 'is-' + ( u.priority || 'medium' ) }, el( 'strong', null, u.section ), ': ', u.recommendation );
				} ) ) : null,
				r.additions.length ? el( 'h3', { className: 'llmpulse-ed-h' }, __( 'Content to add', 'llm-pulse' ) ) : null,
				r.additions.map( function ( add ) {
					return el( 'div', { key: add.index, className: 'llmpulse-ed-addition' },
						el( 'strong', null, add.topic ),
						add.placement ? el( 'p', { className: 'description' }, add.placement ) : null,
						el( 'p', null, add.text.length > 280 ? add.text.slice( 0, 280 ) + '…' : add.text ),
						el( Button, { variant: 'secondary', disabled: !! inserted[ add.index ], onClick: function () {
							insert( add );
						} }, inserted[ add.index ] ? __( 'Inserted at the end', 'llm-pulse' ) : __( 'Insert into the post', 'llm-pulse' ) ) );
				} ),
				r.seo && r.seo.meta_description_recommendations ? el( 'div', { className: 'llmpulse-ed-addition' },
					el( 'strong', null, __( 'Suggested meta description', 'llm-pulse' ) ),
					el( 'p', null, r.seo.meta_description_recommendations ),
					el( Button, { variant: 'secondary', onClick: function () {
						applyMeta( r.seo.meta_description_recommendations );
					} }, __( 'Use as excerpt', 'llm-pulse' ) ) ) : null ) );
		}
		children.push( el( 'div', { key: 'form' },
			prompts.length ? el( SelectControl, {
				label: __( 'Prompt to win (optional)', 'llm-pulse' ),
				value: promptId,
				options: [ { label: __( 'Use the post title as topic', 'llm-pulse' ), value: '' } ].concat( prompts.slice( 0, 60 ).map( function ( p ) {
					return { label: p.text, value: String( p.id ) };
				} ) ),
				onChange: setPromptId,
				__nextHasNoMarginBottom: true,
			} ) : null,
			el( TextareaControl, { label: __( 'Instructions for GEO Writer (optional)', 'llm-pulse' ), value: instructions, onChange: setInstructions, rows: 3, __nextHasNoMarginBottom: true } ),
			error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
			el( Button, { variant: 'primary', isBusy: busy, disabled: busy, onClick: start, className: 'llmpulse-ed-optimize' }, task && task.result ? __( 'Analyze again', 'llm-pulse' ) : __( 'Optimize for AI', 'llm-pulse' ) ) ) );
		return el( Fragment, null, children );
	}

	function ActionsPanel( props ) {
		var _m = useState( '' ), msg = _m[ 0 ], setMsg = _m[ 1 ];
		var postId = props.postId;
		function call( path, data, ok ) {
			setMsg( '' );
			wp.apiFetch( { path: NS + path, method: 'POST', data: data || {} } ).then( function () {
				setMsg( ok );
			} ).catch( function ( err ) {
				setMsg( errorText( err ) );
			} );
		}
		if ( ! cfg.canWrite ) {
			return null;
		}
		var title = wp.data.select( 'core/editor' ).getEditedPostAttribute( 'title' ) || '';
		return el( Fragment, null,
			el( Button, { variant: 'secondary', disabled: ! props.data.published, onClick: function () {
				call( '/post/' + postId + '/technical-report', {}, __( 'Technical GEO analysis started. Results appear on the Technical GEO page in a few minutes.', 'llm-pulse' ) );
			} }, __( 'Run a technical GEO analysis of this URL', 'llm-pulse' ) ),
			el( Button, { variant: 'secondary', disabled: ! props.data.published, onClick: function () {
				call( '/post/' + postId + '/track-url', {}, __( 'This URL is now tracked in your LLM Pulse URL list.', 'llm-pulse' ) );
			} }, __( 'Track this URL in a URL list', 'llm-pulse' ) ),
			el( Button, { variant: 'secondary', onClick: function () {
				call( '/annotations', { title: /* translators: %s: post title. */ sprintf( __( 'Updated: %s', 'llm-pulse' ), title ), description: props.data.url }, __( 'Annotation added to your LLM Pulse timeline.', 'llm-pulse' ) );
			} }, __( 'Mark this change on the LLM Pulse timeline', 'llm-pulse' ) ),
			msg ? el( 'p', { className: 'llmpulse-ed-msg' }, msg ) : null );
	}

	function Sidebar() {
		var postId = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostId();
		}, [] );
		var _d = useState( null ), data = _d[ 0 ], setData = _d[ 1 ];
		var _e = useState( '' ), error = _e[ 0 ], setError = _e[ 1 ];
		var _r = useState( 0 ), rev = _r[ 0 ], setRev = _r[ 1 ];

		useEffect( function () {
			if ( ! postId ) {
				return;
			}
			wp.apiFetch( { path: NS + '/post/' + postId + '/insights' } ).then( function ( res ) {
				setData( res );
				setError( '' );
			} ).catch( function ( err ) {
				setError( errorText( err ) );
			} );
		}, [ postId, rev ] );

		function reload() {
			setRev( rev + 1 );
		}

		var body;
		if ( error ) {
			body = el( PanelBody, null, el( Notice, { status: 'error', isDismissible: false }, error ) );
		} else if ( ! data ) {
			body = el( PanelBody, null, el( Spinner, null ) );
		} else {
			var count = data.cited ? data.stats.responses : 0;
			body = el( Fragment, null,
				el( PanelBody, { title: data.cited ? /* translators: %d: number of AI answers. */ sprintf( _n( 'Cited in %d AI answer', 'Cited in %d AI answers', count, 'llm-pulse' ), count ) : __( 'AI citations', 'llm-pulse' ), initialOpen: true }, el( CitationsPanel, { data: data } ) ),
				el( PanelBody, { title: __( 'Prompts citing this page', 'llm-pulse' ), initialOpen: data.cited }, el( PromptsPanel, { data: data } ) ),
				el( PanelBody, { title: __( 'Brand and competitors on this page', 'llm-pulse' ), initialOpen: false }, el( PagePanel, { data: data } ) ),
				el( PanelBody, { title: __( 'AI crawlers and AI visits', 'llm-pulse' ), initialOpen: false }, el( TrafficPanel, { data: data } ) ),
				el( PanelBody, { title: __( 'Optimize for AI (GEO Writer)', 'llm-pulse' ), initialOpen: ! data.cited || !! data.task, className: 'llmpulse-ed-optimize-panel' }, el( OptimizePanel, { data: data, postId: postId, reload: reload } ) ),
				el( PanelBody, { title: __( 'More actions', 'llm-pulse' ), initialOpen: false }, el( ActionsPanel, { data: data, postId: postId } ) ),
				data.app_url ? el( PanelBody, null, el( 'a', { href: data.app_url, target: '_blank', rel: 'noopener noreferrer' }, __( 'Open in LLM Pulse', 'llm-pulse' ) ) ) : null );
		}
		return el( Fragment, null,
			el( PluginSidebarMoreMenuItem, { target: 'llmpulse-sidebar', icon: el( Icon ) }, 'LLM Pulse' ),
			el( PluginSidebar, { name: 'llmpulse-sidebar', title: 'LLM Pulse', icon: el( Icon ), className: 'llmpulse-sidebar' }, body ) );
	}

	wp.plugins.registerPlugin( 'llmpulse', { render: Sidebar, icon: el( Icon ) } );
}( window.wp ) );
