<?php
/**
 * Block editor integration: renders the GitHub Releases settings in the
 * product editor sidebar using the WooCommerce Blocks store.
 *
 * @package WC_Github_Releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_GRD_Block_Editor {

	const ASSET_PATH = 'wc-grd-product-sidebar';

	/** @var WC_GRD_Github */
	private $github;

	public function __construct( WC_GRD_Github $github ) {
		$this->github = $github;

		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Enqueue the sidebar script on product edit screens only.
	 */
	public function enqueue_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}

		$product_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;

		wp_enqueue_script(
			'wc-grd-product-sidebar',
			plugins_url( 'assets/js/product-sidebar.js', WC_GRD_FILE ),
			array( 'wp-element', 'wp-components', 'wp-data', 'wp-blocks', 'wp-plugins', 'wc-api' ),
			WC_GRD_VERSION,
			true
		);

		wp_localize_script(
			'wc-grd-product-sidebar',
			'wcGrdData',
			array(
				'productId'    => $product_id,
				'repoKey'      => WC_GRD_PRODUCT_KEY,
				'assetKey'     => WC_GRD_ASSET_KEY,
				'repo'         => get_post_meta( $product_id, WC_GRD_PRODUCT_KEY, true ),
				'asset'        => get_post_meta( $product_id, WC_GRD_ASSET_KEY, true ),
				'assetsUrl'    => rest_url( 'wc-grd/v1/assets' ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'i18n'         => array(
					'title'       => __( 'Release Downloads', 'wc-github-releases' ),
					'repoLabel'   => __( 'Repository (owner/repo, GitLab URL or s3://bucket/file)', 'wc-github-releases' ),
					'assetLabel'  => __( 'Release asset', 'wc-github-releases' ),
					'loadAssets'  => __( 'Load assets', 'wc-github-releases' ),
					'loading'     => __( 'Loading…', 'wc-github-releases' ),
					'noAssets'    => __( 'No assets in the latest release.', 'wc-github-releases' ),
					'loaded'      => __( 'Assets loaded.', 'wc-github-releases' ),
					'failed'      => __( 'Failed to load assets.', 'wc-github-releases' ),
					'help'        => __( 'Customers receive this file from the latest release. Newer releases with the same asset name are served automatically.', 'wc-github-releases' ),
				),
			)
		);
	}

	/**
	 * Register a REST route that returns the latest release assets.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'wc-grd/v1',
			'/assets',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_get_assets' ),
				'permission_callback' => function () {
					return current_user_can( 'edit_products' );
				},
				'args'                => array(
					'repo' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * REST handler: latest release assets for a repo.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_get_assets( $request ) {
		$repo = $request->get_param( 'repo' );

		// S3 objects have no listing API; accept the reference as-is.
		if ( 0 === stripos( $repo, 's3://' ) ) {
			$parsed = WC_GRD_S3::parse( $repo );
			if ( is_wp_error( $parsed ) ) {
				return new WP_REST_Response( array( 'message' => $parsed->get_error_message() ), 400 );
			}

			return new WP_REST_Response(
				array(
					'assets' => array(
						array(
							'name'       => basename( $parsed['key'] ),
							'size'       => 0,
							'size_label' => '',
						),
					),
				),
				200
			);
		}

		$assets = $this->github->get_assets( $repo, true );

		if ( is_wp_error( $assets ) ) {
			return new WP_REST_Response(
				array( 'message' => $assets->get_error_message() ),
				400
			);
		}

		$payload = array();
		foreach ( $assets as $asset ) {
			$payload[] = array(
				'name'       => $asset['name'],
				'size'       => $asset['size'],
				'size_label' => $asset['size'] ? size_format( $asset['size'] ) : '',
			);
		}

		return new WP_REST_Response( array( 'assets' => $payload ), 200 );
	}
}