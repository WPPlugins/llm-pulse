/* global wp */
/**
 * Editor side of the LLM Pulse blocks: server-side rendered previews.
 */
( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var SSR = wp.serverSideRender;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var RangeControl = wp.components.RangeControl;
	var TextControl = wp.components.TextControl;
	var icon = el( 'svg', { viewBox: '0 0 20 20', xmlns: 'http://www.w3.org/2000/svg' }, el( 'path', { d: 'M3 1h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V3a2 2 0 0 1 2-2Zm8 3.2L7.9 12.2l-1.66-2.6H1.5v1.8h3.75l2.95 4.6 3.12-7.75 1.35 1.95h5.83v-1.8h-4.9z', fill: '#2f00ff' } ) );

	function rangeControl( props ) {
		return el( SelectControl, {
			label: __( 'Period', 'llm-pulse' ),
			value: String( props.attributes.range || 30 ),
			options: [
				{ label: __( 'Last 7 days', 'llm-pulse' ), value: '7' },
				{ label: __( 'Last 30 days', 'llm-pulse' ), value: '30' },
				{ label: __( 'Last 90 days', 'llm-pulse' ), value: '90' },
			],
			onChange: function ( v ) {
				props.setAttributes( { range: parseInt( v, 10 ) } );
			},
		} );
	}

	function register( name, title, description, attributes, controls ) {
		wp.blocks.registerBlockType( name, {
			apiVersion: 3,
			title: title,
			description: description,
			category: 'widgets',
			icon: icon,
			attributes: attributes,
			edit: function ( props ) {
				return el( 'div', useBlockProps(),
					el( InspectorControls, null, el( PanelBody, { title: __( 'Settings', 'llm-pulse' ) }, controls( props ) ) ),
					el( SSR, { block: name, attributes: props.attributes } ) );
			},
			save: function () {
				return null;
			},
		} );
	}

	register( 'llmpulse/visibility-badge', __( 'AI Visibility badge', 'llm-pulse' ), __( 'Shows one LLM Pulse metric of your brand.', 'llm-pulse' ), {
		metric: { type: 'string', default: 'ai_visibility_score' },
		range: { type: 'number', default: 30 },
	}, function ( props ) {
		return [
			el( SelectControl, {
				key: 'm',
				label: __( 'Metric', 'llm-pulse' ),
				value: props.attributes.metric,
				options: [
					{ label: __( 'AI Visibility Score', 'llm-pulse' ), value: 'ai_visibility_score' },
					{ label: __( 'Mention Rate', 'llm-pulse' ), value: 'visibility' },
					{ label: __( 'Share of Voice', 'llm-pulse' ), value: 'share_of_voice' },
					{ label: __( 'Mentions', 'llm-pulse' ), value: 'mentions' },
					{ label: __( 'Citations', 'llm-pulse' ), value: 'citations' },
				],
				onChange: function ( v ) {
					props.setAttributes( { metric: v } );
				},
			} ),
			el( 'div', { key: 'r' }, rangeControl( props ) ),
		];
	} );

	register( 'llmpulse/kpis', __( 'AI visibility KPIs', 'llm-pulse' ), __( 'Mention Rate, AI Visibility Score, Mentions and Citations.', 'llm-pulse' ), {
		range: { type: 'number', default: 30 },
	}, rangeControl );

	register( 'llmpulse/share-of-voice', __( 'AI Share of Voice', 'llm-pulse' ), __( 'Your Share of Voice against competitors in AI answers.', 'llm-pulse' ), {
		range: { type: 'number', default: 30 },
	}, rangeControl );

	register( 'llmpulse/cited-posts', __( 'Most cited by AI', 'llm-pulse' ), __( 'Your articles that AI assistants cite the most.', 'llm-pulse' ), {
		count: { type: 'number', default: 5 },
		title: { type: 'string', default: '' },
	}, function ( props ) {
		return [
			el( RangeControl, {
				key: 'c',
				label: __( 'Number of articles', 'llm-pulse' ),
				value: props.attributes.count,
				min: 1,
				max: 20,
				onChange: function ( v ) {
					props.setAttributes( { count: v } );
				},
			} ),
			el( TextControl, {
				key: 't',
				label: __( 'Title', 'llm-pulse' ),
				value: props.attributes.title,
				onChange: function ( v ) {
					props.setAttributes( { title: v } );
				},
			} ),
		];
	} );
}( window.wp ) );
