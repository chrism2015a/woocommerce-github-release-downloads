( function () {
	'use strict';

	var element = wp.element;
	var components = wp.components;
	var data = wp.data;
	var blocks = wp.blocks;
	var cfg = window.wcGrdData || {};
	var i18n = cfg.i18n || {};

	function registerPlugin() {
		if ( ! cfg.productId ) {
			return;
		}

		var Sidebar = function () {
			var metaEntity = 'postType/product/' + cfg.productId;
			var meta = data.useSelect( function ( select ) {
				return select( 'core' ).getEntityRecord( 'postType', 'product', cfg.productId );
			}, [] );

			var savedMeta = ( meta && meta.meta ) ? meta.meta : {};

			var repoState = element.useState( savedMeta[ cfg.repoKey ] || cfg.repo || '' );
			var repoValue = repoState[ 0 ];
			var setRepoValue = repoState[ 1 ];

			var assetState = element.useState( savedMeta[ cfg.assetKey ] || cfg.asset || '' );
			var assetValue = assetState[ 0 ];
			var setAssetValue = assetState[ 1 ];

			var assetsState = element.useState( [] );
			var assets = assetsState[ 0 ];
			var setAssets = assetsState[ 1 ];

			var statusState = element.useState( '' );
			var status = statusState[ 0 ];
			var setStatus = statusState[ 1 ];

			var loadingState = element.useState( false );
			var loading = loadingState[ 0 ];
			var setLoading = loadingState[ 1 ];

			function persist( key, value ) {
				var nextMeta = Object.assign( {}, savedMeta );
				nextMeta[ key ] = value;

				data.dispatch( 'core' ).saveEntityRecord(
					'postType',
					'product',
					cfg.productId,
					{ meta: nextMeta }
				).then( function () {
					setStatus( '' );
				} ).catch( function () {
					setStatus( i18n.failed || 'Failed to save.' );
				} );
			}

			function loadAssets() {
				if ( ! repoValue ) {
					setStatus( i18n.noRepo || 'Enter a repository first (owner/repository).' );
					return;
				}

				setLoading( true );
				setStatus( i18n.loading || 'Loading…' );

				fetch(
					cfg.assetsUrl + '?repo=' + encodeURIComponent( repoValue ),
					{
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': cfg.nonce }
					}
				)
					.then( function ( r ) {
						return r.json().then( function ( body ) {
							return { ok: r.ok, body: body };
						} );
					} )
					.then( function ( result ) {
						setLoading( false );
						if ( ! result.ok || ! result.body || ! result.body.assets ) {
							setAssets( [] );
							setStatus( ( result.body && result.body.message ) || i18n.failed );
							return;
						}
						setAssets( result.body.assets );
						setStatus( i18n.loaded || 'Assets loaded.' );
					} )
					.catch( function () {
						setLoading( false );
						setAssets( [] );
						setStatus( i18n.failed );
					} );
			}

			return wp.element.createElement(
				'div',
				null,
				wp.element.createElement( components.BaseControl, {
					label: i18n.repoLabel || 'Repository',
					help: i18n.help || ''
				},
					wp.element.createElement( components.TextControl, {
						__nextHasNoMarginBottom: true,
						value: repoValue,
						onChange: function ( value ) {
							setRepoValue( value );
						},
						onBlur: function () {
							persist( cfg.repoKey, repoValue );
						},
						placeholder: 'owner/repo, GitLab URL or s3://bucket/file',
						disabled: loading
					} )
				),
				wp.element.createElement( 'div', { style: { marginTop: '16px' } },
					wp.element.createElement( components.BaseControl, {
						label: i18n.assetLabel || 'Release asset'
					},
						assets.length
							? wp.element.createElement( components.SelectControl, {
								__nextHasNoMarginBottom: true,
								value: assetValue,
								options: [ { value: '', label: '—' } ].concat(
									assets.map( function ( a ) {
										return {
											value: a.name,
											label: a.size_label ? a.name + ' (' + a.size_label + ')' : a.name
										};
									} )
								),
								onChange: function ( value ) {
									setAssetValue( value );
									persist( cfg.assetKey, value );
								}
							} )
							: wp.element.createElement( components.TextControl, {
								__nextHasNoMarginBottom: true,
								value: assetValue,
								onChange: function ( value ) {
									setAssetValue( value );
								},
								onBlur: function () {
									persist( cfg.assetKey, assetValue );
								},
								placeholder: 'e.g. my-app.zip',
								disabled: loading
							} )
					),
					wp.element.createElement( components.Button, {
						isSmall: true,
						variant: 'secondary',
						style: { marginTop: '8px' },
						isBusy: loading,
						disabled: loading,
						onClick: loadAssets
					}, i18n.loadAssets || 'Load assets' ),
					status
						? wp.element.createElement(
							'p',
							{
								style: {
									marginTop: '8px',
									color: /fail|error|no assets|enter/i.test( status ) ? '#d63638' : '#1d7a46'
								}
							},
							status
						)
						: null
				)
			);
		};

		if ( wp.plugins && wp.plugins.registerPlugin ) {
			wp.plugins.registerPlugin( 'wc-grd-product-sidebar', {
				render: function () {
					return wp.element.createElement(
						blocks.PrivateSiteControls,
						null,
						wp.element.createElement(
							components.PluginSidebar,
							{
								name: 'wc-grd-product-sidebar',
								title: i18n.title || 'GitHub Releases',
								icon: 'github'
							},
							wp.element.createElement( Sidebar, null )
						)
					);
				}
			} );
		}
	}

	if ( element && element.ready ) {
		element.ready( registerPlugin );
	} else {
		registerPlugin();
	}
} )();