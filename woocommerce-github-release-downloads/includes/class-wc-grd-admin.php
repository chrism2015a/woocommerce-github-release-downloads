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
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_wc_grd_save_token', array( $this, 'handle_save_token' ) );
		add_action( 'wp_ajax_wc_grd_load_assets', array( $this, 'ajax_load_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WC_GRD_FILE ), array( $this, 'plugin_action_links' ) );
		add_action( 'init', array( $this, 'register_product_panel_fallback' ) );
	}

	/**
	 * Add a "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$url    = admin_url( 'admin.php?page=wc-grd-settings' );
		$link   = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'wc-github-releases' ) . '</a>';
		return array_merge( array( $link ), (array) $links );
	}

	/**
	 * Register a dedicated settings page under the WooCommerce menu.
	 */
	public function register_settings_page() {
		add_submenu_page(
			'woocommerce',
			__( 'GitHub Release Downloads', 'wc-github-releases' ),
			__( 'GitHub Releases', 'wc-github-releases' ),
			'manage_woocommerce',
			'wc-grd-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Render the dedicated settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wc-github-releases' ) );
		}

		$saved = isset( $_GET['settings-updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WooCommerce GitHub Release Downloads', 'wc-github-releases' ); ?></h1>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wc-github-releases' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wc_grd_save_token" />
				<?php wp_nonce_field( 'wc_grd_save_token', 'wc_grd_nonce' ); ?>

				<h2 class="title"><?php esc_html_e( 'GitHub', 'wc-github-releases' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="wc_grd_token"><?php esc_html_e( 'GitHub Personal Access Token', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="password" name="<?php echo esc_attr( WC_GRD_TOKEN_OPTION ); ?>" id="wc_grd_token"
									value="<?php echo esc_attr( $this->github->get_token() ); ?>"
									class="regular-text" autocomplete="new-password" />
								<p class="description">
									<?php esc_html_e( 'Create a classic token with the "repo" scope (or a fine-grained token with Contents: Read-only on the private repositories). The token is stored on this site only and never sent to customers.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>

				<h2 class="title"><?php esc_html_e( 'Self-hosted GitLab (optional)', 'wc-github-releases' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="wc_grd_gitlab_url"><?php esc_html_e( 'GitLab Instance URL', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="url" name="<?php echo esc_attr( WC_GRD_GITLAB_URL_OPTION ); ?>" id="wc_grd_gitlab_url"
									value="<?php echo esc_attr( $this->github->get_gitlab_url() ); ?>"
									class="regular-text" placeholder="https://git.example.com" />
								<p class="description">
									<?php esc_html_e( 'Base URL of your self-hosted GitLab server. Products can then use the full project URL, e.g. https://git.example.com/group/project.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wc_grd_gitlab_token"><?php esc_html_e( 'GitLab Personal Access Token', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="password" name="<?php echo esc_attr( WC_GRD_GITLAB_TOKEN_OPTION ); ?>" id="wc_grd_gitlab_token"
									value="<?php echo esc_attr( $this->github->get_gitlab_token() ); ?>"
									class="regular-text" autocomplete="new-password" />
								<p class="description">
									<?php esc_html_e( 'A token with "read_api" scope and access to the project. Stored on this site only and never sent to customers.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>

				<h2 class="title"><?php esc_html_e( 'S3-compatible storage (optional)', 'wc-github-releases' ); ?></h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="wc_grd_s3_endpoint"><?php esc_html_e( 'S3 Endpoint URL', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="url" name="<?php echo esc_attr( WC_GRD_S3_ENDPOINT_OPTION ); ?>" id="wc_grd_s3_endpoint"
									value="<?php echo esc_attr( WC_GRD_S3::get_option( 'endpoint' ) ); ?>"
									class="regular-text" placeholder="https://s3.example.com" />
								<p class="description">
									<?php esc_html_e( 'Base URL of your S3-compatible server (e.g. a Silo instance). Products can then reference files as s3://bucket/path/to/file.zip.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wc_grd_s3_region"><?php esc_html_e( 'S3 Region', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="text" name="<?php echo esc_attr( WC_GRD_S3_REGION_OPTION ); ?>" id="wc_grd_s3_region"
									value="<?php echo esc_attr( WC_GRD_S3::get_option( 'region', 'us-east-1' ) ); ?>"
									class="small-text" placeholder="us-east-1" />
								<p class="description">
									<?php esc_html_e( 'Most self-hosted S3 servers accept any region; "us-east-1" is the usual default.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wc_grd_s3_bucket"><?php esc_html_e( 'Default Bucket', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="text" name="<?php echo esc_attr( WC_GRD_S3_BUCKET_OPTION ); ?>" id="wc_grd_s3_bucket"
									value="<?php echo esc_attr( WC_GRD_S3::get_option( 'bucket' ) ); ?>"
									class="regular-text" placeholder="downloads" />
								<p class="description">
									<?php esc_html_e( 'Optional. Used when a product URL is in virtual-host style (bucket.endpoint).', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wc_grd_s3_access_key"><?php esc_html_e( 'S3 Access Key', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="text" name="<?php echo esc_attr( WC_GRD_S3_ACCESS_KEY_OPTION ); ?>" id="wc_grd_s3_access_key"
									value="<?php echo esc_attr( WC_GRD_S3::get_option( 'access_key' ) ); ?>"
									class="regular-text" autocomplete="off" />
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wc_grd_s3_secret_key"><?php esc_html_e( 'S3 Secret Key', 'wc-github-releases' ); ?></label>
							</th>
							<td>
								<input type="password" name="<?php echo esc_attr( WC_GRD_S3_SECRET_KEY_OPTION ); ?>" id="wc_grd_s3_secret_key"
									value="<?php echo esc_attr( WC_GRD_S3::get_option( 'secret_key' ) ); ?>"
									class="regular-text" autocomplete="new-password" />
								<p class="description">
									<?php esc_html_e( 'Used only to sign short-lived presigned download URLs. Stored on this site only and never sent to customers.', 'wc-github-releases' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>

				<?php submit_button( __( 'Save Changes', 'wc-github-releases' ) ); ?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'How to use', 'wc-github-releases' ); ?></h2>
			<ol style="list-style:decimal inside;max-width:600px;">
				<li><?php esc_html_e( 'Paste a GitHub token above (and a GitLab URL + token if you use self-hosted GitLab), then save.', 'wc-github-releases' ); ?></li>
				<li><?php esc_html_e( 'Edit a product and open the "GitHub Releases" tab in the product data panel (or the plugin panel in the block editor sidebar).', 'wc-github-releases' ); ?></li>
				<li><?php esc_html_e( 'For GitHub enter owner/repository; for self-hosted GitLab paste the full project URL; for S3 use s3://bucket/path/file.zip. Pick the release asset (e.g. my-app.zip).', 'wc-github-releases' ); ?></li>
				<li><?php esc_html_e( 'Publish a release with that asset attached. Buyers then get a secure, expiring download link on their order page and in order emails.', 'wc-github-releases' ); ?></li>
			</ol>
		</div>
		<?php
	}

	/**
	 * Handle the settings form submission.
	 */
	public function handle_save_token() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'wc-github-releases' ) );
		}

		check_admin_referer( 'wc_grd_save_token', 'wc_grd_nonce' );

		$token = isset( $_POST[ WC_GRD_TOKEN_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_TOKEN_OPTION ] ) ) : '';
		update_option( WC_GRD_TOKEN_OPTION, $token );

		$gitlab_token = isset( $_POST[ WC_GRD_GITLAB_TOKEN_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_GITLAB_TOKEN_OPTION ] ) ) : '';
		update_option( WC_GRD_GITLAB_TOKEN_OPTION, $gitlab_token );

		$gitlab_url = isset( $_POST[ WC_GRD_GITLAB_URL_OPTION ] ) ? esc_url_raw( trim( wp_unslash( $_POST[ WC_GRD_GITLAB_URL_OPTION ] ) ) ) : '';
		update_option( WC_GRD_GITLAB_URL_OPTION, $gitlab_url );

		$s3_endpoint = isset( $_POST[ WC_GRD_S3_ENDPOINT_OPTION ] ) ? esc_url_raw( trim( wp_unslash( $_POST[ WC_GRD_S3_ENDPOINT_OPTION ] ) ) ) : '';
		update_option( WC_GRD_S3_ENDPOINT_OPTION, $s3_endpoint );

		$s3_region = isset( $_POST[ WC_GRD_S3_REGION_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_S3_REGION_OPTION ] ) ) : 'us-east-1';
		update_option( WC_GRD_S3_REGION_OPTION, $s3_region );

		$s3_bucket = isset( $_POST[ WC_GRD_S3_BUCKET_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_S3_BUCKET_OPTION ] ) ) : '';
		update_option( WC_GRD_S3_BUCKET_OPTION, $s3_bucket );

		$s3_access_key = isset( $_POST[ WC_GRD_S3_ACCESS_KEY_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_S3_ACCESS_KEY_OPTION ] ) ) : '';
		update_option( WC_GRD_S3_ACCESS_KEY_OPTION, $s3_access_key );

		$s3_secret_key = isset( $_POST[ WC_GRD_S3_SECRET_KEY_OPTION ] ) ? sanitize_text_field( wp_unslash( $_POST[ WC_GRD_S3_SECRET_KEY_OPTION ] ) ) : '';
		update_option( WC_GRD_S3_SECRET_KEY_OPTION, $s3_secret_key );

		wp_safe_redirect( admin_url( 'admin.php?page=wc-grd-settings&settings-updated=1' ) );
		exit;
	}

	/**
	 * Keep the option registered for backwards compatibility with
	 * WooCommerce's generic settings API consumers.
	 */
	public function register_settings() {
		register_setting(
			'woocommerce_settings',
			WC_GRD_TOKEN_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			)
		);
	}

	/**
	 * Add a "GitHub Releases" tab to the product data panel.
	 *
	 * Shown for every product type (including virtual/downloadable), because
	 * software products are usually sold as virtual goods.
	 */
	public function add_product_tab( $tabs ) {
		$tabs['wc_grd'] = array(
			'label'  => __( 'GitHub Releases', 'wc-github-releases' ),
			'target' => 'wc_grd_product_data',
			'class'  => array(),
		);
		return $tabs;
	}

	/**
	 * Register the product meta keys so the block editor (which saves via
	 * the REST API) neither strips nor rejects them. show_in_rest must be
	 * true, otherwise the sidebar panel's saveEntityRecord() calls silently
	 * drop these fields and nothing is stored.
	 */
	public function register_product_panel_fallback() {
		if ( function_exists( 'register_post_meta' ) ) {
			register_post_meta(
				'product',
				WC_GRD_PRODUCT_KEY,
				array(
					'single'            => true,
					'type'              => 'string',
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
			register_post_meta(
				'product',
				WC_GRD_ASSET_KEY,
				array(
					'single'            => true,
					'type'              => 'string',
					'show_in_rest'      => true,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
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

		if ( ! empty( $repo ) && 0 === stripos( $repo, 's3://' ) ) {
			// S3: the saved asset name is the only option.
			if ( ! empty( $asset ) ) {
				$assets = array( array( 'name' => $asset, 'size' => 0 ) );
			}
		} elseif ( ! empty( $repo ) ) {
			$assets = $this->github->get_assets( $repo );
			if ( is_wp_error( $assets ) ) {
				$error = $assets->get_error_message();
				$assets = array();
			}
		}

		$nonce = wp_create_nonce( 'wc_grd_assets_' . $post_id );
		?>
		<div id="wc_grd_product_data" class="panel woocommerce_options_panel">
			<div class="options_group">
				<p class="form-field">
					<label for="wc_grd_repo"><?php esc_html_e( 'Repository', 'wc-github-releases' ); ?></label>
					<input type="text" name="<?php echo esc_attr( WC_GRD_PRODUCT_KEY ); ?>" id="wc_grd_repo"
						value="<?php echo esc_attr( $repo ); ?>" placeholder="owner/repo, GitLab URL or s3://bucket/file" class="input-text wc_grd_repo_input" style="width:60%;" autocomplete="off" />
					<span class="description"><?php esc_html_e( 'Private repository whose latest release should be offered with this product. GitHub: owner/repository (e.g. chrism2015a/bambuddy-live-print) or a github.com URL. Self-hosted GitLab: the full project URL (e.g. https://git.example.com/group/project). S3: a reference like s3://bucket/path/file.zip, served via short-lived presigned URLs.', 'wc-github-releases' ); ?></span>
				</p>

				<p class="form-field">
					<label for="wc_grd_asset"><?php esc_html_e( 'Release Asset', 'wc-github-releases' ); ?></label>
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
					<button type="button" class="button" id="wc_grd_load_assets" style="margin-left:8px;">
						<?php esc_html_e( 'Load assets', 'wc-github-releases' ); ?>
					</button>
					<span class="description" id="wc_grd_asset_status">
						<?php
						echo $error
							? '<span style="color:#d63638;">' . esc_html( $error ) . '</span>'
							: esc_html__( 'Enter the repository above and click "Load assets" to fetch the files from its latest release. Customers receive the file with this exact name; newer releases with the same asset name are served automatically.', 'wc-github-releases' );
						?>
					</span>
				</p>
			</div>

			<script type="text/javascript">
			(function () {
				var btn = document.getElementById( 'wc_grd_load_assets' );
				var repoInput = document.getElementById( 'wc_grd_repo' );
				var assetSelect = document.getElementById( 'wc_grd_asset' );
				var status = document.getElementById( 'wc_grd_asset_status' );
				if ( ! btn ) { return; }

				btn.addEventListener( 'click', function () {
					var repo = ( repoInput.value || '' ).trim();
					if ( ! repo ) {
						status.innerHTML = '<span style="color:#d63638;"><?php echo esc_js( __( 'Enter a repository first (owner/repository).', 'wc-github-releases' ) ); ?></span>';
						return;
					}

					btn.disabled = true;
					status.textContent = '<?php echo esc_js( __( 'Loading assets…', 'wc-github-releases' ) ); ?>';

					var body = new URLSearchParams();
					body.append( 'action', 'wc_grd_load_assets' );
					body.append( 'product', '<?php echo esc_js( $post_id ); ?>' );
					body.append( 'repo', repo );
					body.append( '_wpnonce', '<?php echo esc_js( $nonce ); ?>' );

					fetch( ajaxurl, {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
						body: body.toString()
					} )
						.then( function ( r) { return r.json(); } )
						.then( function ( data ) {
							btn.disabled = false;
							if ( ! data || ! data.success ) {
								status.innerHTML = '<span style="color:#d63638;"><?php echo esc_js( __( 'Could not load assets.', 'wc-github-releases' ) ); ?></span>';
								return;
							}
							assetSelect.innerHTML = '';
							var placeholder = document.createElement( 'option' );
							placeholder.value = '';
							placeholder.textContent = '<?php echo esc_js( __( '— Select an asset —', 'wc-github-releases' ) ); ?>';
							assetSelect.appendChild( placeholder );
							( data.data.assets || [] ).forEach( function ( asset ) {
								var opt = document.createElement( 'option' );
								opt.value = asset.name;
								opt.textContent = asset.name + ( asset.size_label ? ' (' + asset.size_label + ')' : '' );
								assetSelect.appendChild( opt );
							} );
							status.textContent = '<?php echo esc_js( __( 'Assets loaded. Pick one and update the product to save.', 'wc-github-releases' ) ); ?>';
						} )
						.catch( function () {
							btn.disabled = false;
							status.innerHTML = '<span style="color:#d63638;"><?php echo esc_js( __( 'Request failed. Check the GitHub token and repository name.', 'wc-github-releases' ) ); ?></span>';
						} );
				} );
			} );
			</script>
		</div>
		<?php
	}

	/**
	 * AJAX: return the latest release assets for a repo.
	 */
	public function ajax_load_assets() {
		$post_id = isset( $_POST['product'] ) ? absint( $_POST['product'] ) : 0;

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'wc-github-releases' ) ), 403 );
		}

		check_ajax_referer( 'wc_grd_assets_' . $post_id );

		$repo = isset( $_POST['repo'] ) ? sanitize_text_field( wp_unslash( $_POST['repo'] ) ) : '';

		// S3 objects: no listing API assumed; the product field is the
		// source of truth, so just confirm the reference is usable.
		if ( 0 === stripos( $repo, 's3://' ) ) {
			$parsed = WC_GRD_S3::parse( $repo );
			if ( is_wp_error( $parsed ) ) {
				wp_send_json_error( array( 'message' => $parsed->get_error_message() ), 400 );
			}

			wp_send_json_success(
				array(
					'assets' => array(
						array(
							'name'       => basename( $parsed['key'] ),
							'size_label' => '',
						),
					),
				)
			);
		}

		$assets = $this->github->get_assets( $repo );

		if ( is_wp_error( $assets ) ) {
			wp_send_json_error( array( 'message' => $assets->get_error_message() ), 400 );
		}

		$payload = array();
		foreach ( $assets as $asset ) {
			$payload[] = array(
				'name'       => $asset['name'],
				'size_label' => $asset['size'] ? size_format( $asset['size'] ) : '',
			);
		}

		wp_send_json_success( array( 'assets' => $payload ) );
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
			if ( 0 === stripos( $repo, 's3://' ) ) {
				// Keep S3 references as entered; parse() validates them at
				// download time.
			} else {
				$canonical = $this->github->canonicalize_repo( $repo );
				if ( is_wp_error( $canonical ) ) {
					return; // Leave the previous value intact on bad input.
				}
				$repo = $canonical;
			}
		}

		update_post_meta( $post_id, WC_GRD_PRODUCT_KEY, $repo );
		update_post_meta( $post_id, WC_GRD_ASSET_KEY, $asset );
	}

}