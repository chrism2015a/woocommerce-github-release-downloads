<?php
/**
 * Admin: settings page, product meta box, asset refresh actions.
 *
 * @package WC_Github_Releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_GRD_Admin {

	/** @var WC_GRD_Github */
	private $github;

	public function __construct( WC_GRD_Github $github ) {
		$this->github = $github;

		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_tab' ), 20, 1 );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_meta' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_wc_grd_refresh_assets', array( $this, 'handle_refresh_assets' ) );
	}

	/**
	 * Register the WooCommerce settings section + fields.
	 */
	public function register_settings() {
		add_settings_section(
			'wc_grd_section',
			__( 'GitHub Release Downloads', 'wc-github-releases' ),
			'__return_false',
			'woocommerce'
		);

		register_setting(
			'woocommerce_settings',
			WC_GRD_TOKEN_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);

		add_settings_field(
			WC_GRD_TOKEN_OPTION,
			__( 'GitHub Personal Access Token', 'wc-github-releases' ),
			array( $this, 'render_token_field' ),
			'woocommerce',
			'wc_grd_section'
		);
	}

	public function render_token_field() {
		$value = get_option( WC_GRD_TOKEN_OPTION, '' );
		printf(
			'<input type="password" name="%1$s" id="%1$s" value="%2$s" class="input-text regular-text" autocomplete="new-password" />',
			esc_attr( WC_GRD_TOKEN_OPTION ),
			esc_attr( $value )
		);
		echo '<p class="description">' .
			esc_html__( 'Create a classic token with the "repo" scope (or a fine-grained token with Contents: Read on the private repositories). The token is stored on this site only and never sent to customers.', 'wc-github-releases' ) .
			'</p>';
	}

	/**
	 * Add a "GitHub Releases" tab to the product data panel.
	 */
	public function add_product_tab( $tabs ) {
		$tabs['wc_grd'] = array(
			'label'  => __( 'GitHub Releases', 'wc-github-releases' ),
			'target' => 'wc_grd_product_data',
			'class'  => array( 'hide_if_virtual', 'hide_if_downloadable' ),
		);
		return $tabs;
	}

	/**
	 * Render the product tab fields.
	 */
	public function render_product_panel() {
		$post_id     = get_the_ID();
		$repo        = get_post_meta( $post_id, WC_GRD_PRODUCT_KEY, true );
		$asset       = get_post_meta( $post_id, WC_GRD_ASSET_KEY, true );
		$assets      = array();
		$error       = null;

		if ( ! empty( $repo ) ) {
			$assets = $this->github->get_assets( $repo );
			if ( is_wp_error( $assets ) ) {
				$error = $assets->get_error_message();
				$assets = array();
			}
		}

		$refresh_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wc_grd_refresh_assets&product=' . $post_id ),
			'wc_grd_refresh_' . $post_id
		);
		?>
		<div id="wc_grd_product_data" class="panel woocommerce_options_panel">
			<div class="options_group">
				<p class="form-field">
					<label for="wc_grd_repo"><?php esc_html_e( 'GitHub Repository', 'wc-github-releases' ); ?></label>
					<input type="text" name="<?php echo esc_attr( WC_GRD_PRODUCT_KEY ); ?>" id="wc_grd_repo"
						value="<?php echo esc_attr( $repo ); ?>" placeholder="owner/repository" class="input-text wc_input_price" style="width:60%;" />
					<span class="description"><?php esc_html_e( 'Private repository whose latest release should be offered with this product. Format: owner/repository.', 'wc-github-releases' ); ?></span>
				</p>

				<p class="form-field">
					<label for="wc_grd_asset"><?php esc_html_e( 'Release Asset', 'wc-github-releases' ); ?></label>
					<?php if ( empty( $assets ) ) : ?>
						<select name="<?php echo esc_attr( WC_GRD_ASSET_KEY ); ?>" id="wc_grd_asset" class="wc_select" style="width:60%;" disabled="disabled">
							<option value=""><?php esc_html_e( '— No assets available —', 'wc-github-releases' ); ?></option>
						</select>
					<?php else : ?>
						<select name="<?php echo esc_attr( WC_GRD_ASSET_KEY ); ?>" id="wc_grd_asset" class="wc_select" style="width:60%;">
							<option value=""><?php esc_html_e( '— Select an asset —', 'wc-github-releases' ); ?></option>
							<?php foreach ( $assets as $asset_item ) : ?>
								<option value="<?php echo esc_attr( $asset_item['name'] ); ?>" <?php selected( $asset, $asset_item['name'] ); ?>>
									<?php
									echo esc_html( $asset_item['name'] );
									echo $asset_item['size'] ? ' (' . size_format( $asset_item['size'] ) . ')' : '';
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<a href="<?php echo esc_url( $refresh_url ); ?>" class="button" style="margin-left:8px;">
							<?php esc_html_e( 'Refresh asset list', 'wc-github-releases' ); ?>
						</a>
					<?php endif; ?>
					<span class="description">
						<?php
						echo $error
							? '<span style="color:#d63638;">' . esc_html( $error ) . '</span>'
							: esc_html__( 'Customers receive the file with this exact name from the latest release. When a newer release is published, the same asset name is served automatically.', 'wc-github-releases' );
						?>
					</span>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Save product meta.
	 *
	 * @param int $post_id Product ID.
	 */
	public function save_product_meta( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$repo = isset( $_POST[ WC_GRD_PRODUCT_KEY ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_PRODUCT_KEY ] ) ) : '';
		$asset = isset( $_POST[ WC_GRD_ASSET_KEY ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_ASSET_KEY ] ) ) : '';

		if ( ! empty( $repo ) ) {
			$parsed = $this->github->parse_repo( $repo );
			if ( is_wp_error( $parsed ) ) {
				return; // Leave the previous value intact on bad input.
			}
			$repo = $parsed[0] . '/' . $parsed[1];
		}

		update_post_meta( $post_id, WC_GRD_PRODUCT_KEY, $repo );
		update_post_meta( $post_id, WC_GRD_ASSET_KEY, $asset );
	}

	/**
	 * Handle "Refresh asset list" from the product edit screen.
	 */
	public function handle_refresh_assets() {
		$product_id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;

		if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wc-github-releases' ) );
		}

		check_admin_referer( 'wc_grd_refresh_' . $product_id );

		// Bust the cached release so the redirect lands on fresh data.
		delete_option( WC_GRD_Github::CACHE_OPTION );

		wp_safe_redirect(
			add_query_arg(
				array(
					'post' => $product_id,
					'tab'  => 'wc_grd',
				),
				admin_url( 'post.php' )
			)
		);
		exit;
	}
}