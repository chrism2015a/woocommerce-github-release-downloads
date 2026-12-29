<?php
/**
 * Frontend: shows the download button on order pages and streams the file
 * through admin-ajax with an HMAC-signed, expiring link.
 *
 * @package WC_Github_Releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_GRD_Frontend {

	/** @var WC_GRD_Github */
	private $github;

	public function __construct( WC_GRD_Github $github ) {
		$this->github = $github;

		add_action( 'woocommerce_view_order', array( $this, 'render_order_downloads' ), 10, 1 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'render_email_downloads' ), 10, 2 );

		add_action( 'wp_ajax_wc_grd_download', array( $this, 'handle_download' ) );
		add_action( 'wp_ajax_nopriv_wc_grd_download', array( $this, 'handle_download' ) );
	}

	/**
	 * Find the GitHub download attached to an order item.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @return array|null Config with repo, asset and product name.
	 */
	private function get_item_config( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return null;
		}

		$product_id = $item->get_product_id();
		$repo       = get_post_meta( $product_id, WC_GRD_PRODUCT_KEY, true );
		$asset      = get_post_meta( $product_id, WC_GRD_ASSET_KEY, true );

		if ( empty( $repo ) ) {
			return null;
		}

		// S3 products only need the repository reference; the file name is
		// taken from the reference itself when no asset is set.
		if ( 0 === stripos( $repo, 's3://' ) ) {
			if ( empty( $asset ) ) {
				$parsed = WC_GRD_S3::parse( $repo );
				$asset  = is_wp_error( $parsed ) ? '' : basename( $parsed['key'] );
			}

			if ( empty( $asset ) ) {
				return null;
			}
		} elseif ( empty( $asset ) ) {
			return null;
		}

		return array(
			'repo'  => $repo,
			'asset' => $asset,
			'name'  => $item->get_name(),
		);
	}

	/**
	 * Download button on the "View order" page (My account → Orders → View).
	 *
	 * @param int $order_id Order ID.
	 */
	public function render_order_downloads( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Only show to the order owner (or admins).
		if ( ! current_user_can( 'view_order', $order ) ) {
			return;
		}

		$items = $order->get_items();
		$html  = '';

		foreach ( $items as $item_id => $item ) {
			$config = $this->get_item_config( $item );
			if ( ! $config ) {
				continue;
			}

			$url = $this->get_item_download_url( $order_id, $config );
			if ( is_wp_error( $url ) ) {
				continue;
			}

			$valid_until = date_i18n( get_option( 'date_format' ), time() + WC_GRD_Github::DOWNLOAD_LIFETIME );

			$html .= '<p class="wc-grd-order-download">' .
				'<a href="' . esc_url( $url ) . '" class="button wc-grd-download-button" download>' .
				esc_html__( 'Download', 'wc-github-releases' ) . ' &mdash; ' . esc_html( $config['name'] ) .
				'</a> <span class="wc-grd-asset-name">(' . esc_html( $config['asset'] ) . ')</span>' .
				'<br /><small class="wc-grd-link-expiry">' .
				esc_html__( 'Link valid until', 'wc-github-releases' ) . ' ' . esc_html( $valid_until ) .
				'</small>' .
				'</p>';
		}

		if ( $html ) {
			echo '<section class="woocommerce-customer-details wc-grd-downloads"><h2>' .
				esc_html__( 'Your Downloads', 'wc-github-releases' ) . '</h2>' . wp_kses_post( $html ) . '</section>';
		}
	}

	/**
	 * Download button inside the processed/completed order emails.
	 *
	 * @param WC_Order $order Order object.
	 * @param bool     $sent_to_admin Whether the email is sent to admin.
	 */
	public function render_email_downloads( $order, $sent_to_admin ) {
		if ( $sent_to_admin ) {
			return;
		}

		$html = '';

		foreach ( $order->get_items() as $item ) {
			$config = $this->get_item_config( $item );
			if ( ! $config ) {
				continue;
			}

			$url = $this->get_item_download_url( $order->get_id(), $config );
			if ( is_wp_error( $url ) ) {
				continue;
			}

			$html .= '<p><a href="' . esc_url( $url ) . '"><strong>' .
				esc_html__( 'Download your purchase', 'wc-github-releases' ) . ':</strong> ' .
				esc_html( $config['name'] ) . '</a></p>';
		}

		echo wp_kses_post( $html );
	}

	/**
	 * Resolve the download URL for an item config, dispatching to S3
	 * presigned URLs or the signed admin-ajax streaming route.
	 *
	 * @param int   $order_id Order ID (for logging).
	 * @param array $config   Item config with repo/asset/name.
	 * @return string|WP_Error
	 */
	public function get_item_download_url( $order_id, $config ) {
		if ( 0 === stripos( $config['repo'], 's3://' ) ) {
			$parsed = WC_GRD_S3::parse( $config['repo'] );
			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			return WC_GRD_S3::presigned_url( $parsed['bucket'], $parsed['key'] );
		}

		return $this->github->get_download_url( $order_id, $config['repo'], $config['asset'] );
	}

	/**
	 * Handle the signed download request and stream the file.
	 */
	public function handle_download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- requests are HMAC-signed and time-limited.
		$valid = $this->github->validate_download_request( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

		if ( is_wp_error( $valid ) ) {
			wp_die( esc_html( $valid->get_error_message() ), '', array( 'response' => 403 ) );
		}

		$repo     = sanitize_text_field( isset( $_GET['r'] ) ? wp_unslash( $_GET['r'] ) : '' );
		$asset    = sanitize_text_field( rawurldecode( wp_unslash( isset( $_GET['a'] ) ? $_GET['a'] : '' ) ) );
		$provider = sanitize_key( isset( $_GET['p'] ) ? wp_unslash( $_GET['p'] ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Links signed before provider support existed have no "p" param;
		// fall back to auto-detection from the repo value.
		if ( ! in_array( $provider, array( 'github', 'gitlab' ), true ) ) {
			$detected  = $this->github->detect_provider( $repo );
			$provider  = is_wp_error( $detected ) ? 'github' : $detected[0];
		}

		$parsed = $this->github->parse_repo( $repo );
		if ( is_wp_error( $parsed ) ) {
			// parse_repo() only accepts GitHub; for GitLab use detection.
			if ( 'gitlab' === $provider ) {
				$detected = $this->github->detect_provider( $repo );
				$parsed   = is_wp_error( $detected ) ? null : array( $detected[1], $detected[2] );
			}
		}

		if ( ! $parsed ) {
			wp_die( esc_html__( 'Invalid download link.', 'wc-github-releases' ), '', array( 'response' => 400 ) );
		}

		// Resolve the concrete asset (id) from the live release data.
		// Uses the release-walking helper so repositories whose newest
		// releases have no attached files still resolve correctly.
		$release = $this->github->find_release_with_assets( $repo, true );
		if ( is_wp_error( $release ) ) {
			wp_die( esc_html( $release->get_error_message() ), '', array( 'response' => 404 ) );
		}

		$found = null;
		foreach ( $release['assets'] as $asset_obj ) {
			if ( isset( $asset_obj['name'] ) && 0 === strcasecmp( $asset_obj['name'], $asset ) ) {
				$found = $asset_obj;
				break;
			}
		}

		if ( ! $found ) {
			wp_die(
				esc_html__( 'This file is no longer available in the latest release. Please contact support.', 'wc-github-releases' ),
				'',
				array( 'response' => 404 )
			);
		}

		if ( 'gitlab' === $provider ) {
			if ( ! empty( $found['is_upload'] ) ) {
				// Uploads referenced from the release notes are streamed
				// through the authenticated API route, since the public
				// /uploads/... URL requires a browser session.
				$detected = $this->github->detect_provider( $repo );
				$path     = is_wp_error( $detected ) ? '' : $detected[1] . '/' . $detected[2];
				$result   = $this->github->stream_gitlab_upload( $path, (int) $found['id'], $asset );
			} else {
				$link_url = isset( $found['browser_download_url'] ) ? $found['browser_download_url'] : '';
				if ( empty( $link_url ) ) {
					wp_die(
						esc_html__( 'This file is no longer available in the latest release. Please contact support.', 'wc-github-releases' ),
						'',
						array( 'response' => 404 )
					);
				}
				$result = $this->github->stream_gitlab_asset( $link_url, $asset );
			}
		} else {
			if ( empty( $found['id'] ) ) {
				wp_die(
					esc_html__( 'This file is no longer available in the latest release. Please contact support.', 'wc-github-releases' ),
					'',
					array( 'response' => 404 )
				);
			}
			$result = $this->github->stream_asset( $parsed[0], $parsed[1], (int) $found['id'], $asset );
		}

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 502 ) );
		}
	}
}