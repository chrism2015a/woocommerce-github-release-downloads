<?php
/**
 * Plugin Name:       WooCommerce GitHub Release Downloads
 * Description:       Attach a private GitHub repository to WooCommerce products and give customers a secure, expiring download link for the latest release asset.
 * Version:           1.4.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Mottershead IT Services
 * License:           GPL-2.0-or-later
 * Text Domain:       wc-github-releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WC_GRD_VERSION', '1.4.1' );
define( 'WC_GRD_FILE', __FILE__ );
define( 'WC_GRD_DIR', plugin_dir_path( __FILE__ ) );
define( 'WC_GRD_TOKEN_OPTION', 'wc_grd_github_token' );
define( 'WC_GRD_GITLAB_TOKEN_OPTION', 'wc_grd_gitlab_token' );
define( 'WC_GRD_GITLAB_URL_OPTION', 'wc_grd_gitlab_url' );
define( 'WC_GRD_S3_ENDPOINT_OPTION', 'wc_grd_s3_endpoint' );
define( 'WC_GRD_S3_REGION_OPTION', 'wc_grd_s3_region' );
define( 'WC_GRD_S3_BUCKET_OPTION', 'wc_grd_s3_bucket' );
define( 'WC_GRD_S3_ACCESS_KEY_OPTION', 'wc_grd_s3_access_key' );
define( 'WC_GRD_S3_SECRET_KEY_OPTION', 'wc_grd_s3_secret_key' );
define( 'WC_GRD_PRODUCT_KEY', '_wc_grd_github_repo' );
define( 'WC_GRD_ASSET_KEY', '_wc_grd_github_asset' );
define( 'WC_GRD_DOWNLOAD_KEY', '_wc_grd_github_download' );

require_once WC_GRD_DIR . 'includes/class-wc-grd-github.php';
require_once WC_GRD_DIR . 'includes/class-wc-grd-s3.php';
require_once WC_GRD_DIR . 'includes/class-wc-grd-admin.php';
require_once WC_GRD_DIR . 'includes/class-wc-grd-frontend.php';
require_once WC_GRD_DIR . 'includes/class-wc-grd-block-editor.php';

/**
 * Main plugin singleton.
 */
final class WC_Github_Releases {

	/** @var WC_Github_Releases|null */
	private static $instance = null;

	/** @var WC_GRD_Github */
	public $github;

	/** @var WC_GRD_Admin */
	public $admin;

	/** @var WC_GRD_Frontend */
	public $frontend;

	/** @var WC_GRD_Block_Editor */
	public $block_editor;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->github       = new WC_GRD_Github();
		$this->admin        = new WC_GRD_Admin( $this->github );
		$this->frontend     = new WC_GRD_Frontend( $this->github );
		$this->block_editor = new WC_GRD_Block_Editor( $this->github );
	}
}

add_action( 'plugins_loaded', 'wc_grd_init', 5 );

function wc_grd_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'WooCommerce GitHub Release Downloads requires WooCommerce to be installed and active.', 'wc-github-releases' ) .
				'</p></div>';
		} );
		return;
	}
	WC_Github_Releases::instance();
}

register_activation_hook(
	WC_GRD_FILE,
	function () {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'wc-github-releases';

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			file_put_contents(
				$dir . '/.htaccess',
				"Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>"
			);
		}

		add_option( 'wc_grd_activated', '1' );
	}
);

register_deactivation_hook( WC_GRD_FILE, function () {
	wp_clear_scheduled_hook( 'wc_grd_daily_cache_refresh' );
} );