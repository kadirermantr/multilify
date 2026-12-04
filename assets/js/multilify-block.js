/**
 * Multilify Language Switcher block (editor).
 *
 * The block is dynamic: PHP renders it through the same switcher as the
 * shortcode, so the editor only previews that output and edits two toggles.
 * Plain wp.* globals and no JSX, because the plugin has no build step.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var ToggleControl = wp.components.ToggleControl;
	var Disabled = wp.components.Disabled;
	var ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'multilify/language-switcher', {
		title: __( 'Language Switcher', 'multilify' ),
		description: __( 'Links to the current page in every language of the site.', 'multilify' ),
		category: 'widgets',
		icon: 'translation',
		keywords: [
			__( 'language', 'multilify' ),
			__( 'translate', 'multilify' ),
			__( 'switcher', 'multilify' ),
		],
		// Repeated from block.json: an editor that does not load the server's
		// block definitions would otherwise drop both toggles on save.
		attributes: {
			showFlag: { type: 'boolean', default: true },
			showName: { type: 'boolean', default: true },
		},

		edit: function ( props ) {
			var attributes = props.attributes;

			// The renderer never prints an empty link, so turning off the last
			// visible part turns the other one back on instead of doing nothing.
			function toggle( key, other ) {
				return function ( value ) {
					var next = {};

					next[ key ] = value;

					if ( ! value && ! attributes[ other ] ) {
						next[ other ] = true;
					}

					props.setAttributes( next );
				};
			}

			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Display', 'multilify' ) },
						el( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Show flags', 'multilify' ),
							checked: attributes.showFlag,
							onChange: toggle( 'showFlag', 'showName' ),
						} ),
						el( ToggleControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Show names', 'multilify' ),
							checked: attributes.showName,
							onChange: toggle( 'showName', 'showFlag' ),
						} )
					)
				),
				// Disabled keeps a click on a preview link from leaving the editor.
				el(
					Disabled,
					null,
					el( ServerSideRender, {
						block: 'multilify/language-switcher',
						attributes: attributes,
						// The wrapper above already carries the colors and spacing;
						// sent along too, the preview doubled the padding. 6.2+.
						skipBlockSupportAttributes: true,
					} )
				)
			);
		},

		save: function () {
			return null;
		},
	} );
}( window.wp ) );
