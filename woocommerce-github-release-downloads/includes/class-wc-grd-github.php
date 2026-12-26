<?php
/**
 * GitHub API client: fetches releases from private repositories and serves files securely.
 *
 * @package WC_Github_Releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_GRD_Github {

	const CACHE_OPTION      = 'wc_grd_release_cache';
	const CACHE_LIFETIME    = DAY_IN_SECONDS;  // Re-check GitHub at most once per day.
	const DOWNLOAD_LIFETIME = WEEK_IN_SECONDS; // Signed download links expire after 7 days.

	/**
	 * The personal access token used for private repos.
	 *
	 * @return string
	 */
	public function get_token() {
		$token = get_option( WC_GRD_TOKEN_OPTION, '' );
		return is_string( $token ) ? trim( $token ) : '';
	}

	/**
	 * Parse "owner/repo" input into parts.
	 *
	 * @param string $repo Repo slug, e.g. "chrism2015a/my-app".
	 * @return array{0:string,1:string}|WP_Error
	 */
	public function parse_repo( $repo ) {
		$repo = trim( (string) $repo );

		// Accept full URLs too.
		if ( false !== strpos( $repo, 'github.com' ) ) {
			$parts = wp_parse_url( $repo );
			$path  = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';
			$repo  = $path;
		}

		$repo = trim( $repo, '/' );
		$bits = explode( '/', $repo );

		if ( 2 !== count( $bits ) || '' === $bits[0] || '' === $bits[1] ) {
			return new WP_Error(
				'wc_grd_invalid_repo',
				__( 'Invalid repository format. Use "owner/repository".', 'wc-github-releases' )
			);
		}

		$owner = preg_replace( '/[^A-Za-z0-9_.-]/', '', $bits[0] );
		$name  = preg_replace( '/[^A-Za-z0-9_.-]/', '', $bits[1] );

		if ( empty( $owner ) || empty( $name ) ) {
			return new WP_Error(
				'wc_grd_invalid_repo',
				__( 'Invalid repository name.', 'wc-github-releases' )
			);
		}

		return array( $owner, $name );
	}

	/**
	 * HTTP helper for the GitHub API.
	 *
	 * @param string $path API path, e.g. "/repos/owner/name/releases/latest".
	 * @return array|WP_Error Decoded JSON body on success.
	 */
	public function api_get( $path ) {
		$token = $this->get_token();

		if ( empty( $token ) ) {
			return new WP_Error(
				'wc_grd_no_token',
				__( 'GitHub token is not configured. Add one under WooCommerce → Settings → Integration.', 'wc-github-releases' )
			);
		}

		$url    = 'https://api.github.com' . $path;
		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/vnd.github+json',
					'User-Agent'    => 'WooCommerce-GitHub-Releases/' . WC_GRD_VERSION,
				),
				'timeout' => 20,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 404 === $code ) {
			return new WP_Error(
				'wc_grd_not_found',
				__( 'Repository or release not found. Check the repository name and that the token can access it.', 'wc-github-releases' )
			);
		}

		if ( 401 === $code ) {
			return new WP_Error(
				'wc_grd_auth',
				__( 'GitHub rejected the token. Verify the token has access to the repository - classic tokens need the repo scope.', 'wc-github-releases' )
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'wc_grd_api_error',
				__( 'GitHub API error. Please try again later.', 'wc-github-releases' )
			);
		}

		return is_array( $body ) ? $body : new WP_Error( 'wc_grd_bad_json', __( 'Unexpected GitHub response.', 'wc-github-releases' ) );
	}

	/**
	 * Get the latest release for a repo (cached daily).
	 *
	 * @param string $repo      "owner/repo".
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error Release object.
	 */
	public function get_latest_release( $repo, $force_bypass_cache = false ) {
		$parsed = $this->parse_repo( $repo );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		list( $owner, $name ) = $parsed;
		$cache_key = strtolower( $owner . '/' . $name );

		if ( ! $force_bypass_cache ) {
			$cache = get_option( self::CACHE_OPTION, array() );
			if ( isset( $cache[ $cache_key ] ) && ( time() - $cache[ $cache_key ]['time'] ) < self::CACHE_LIFETIME ) {
				return $cache[ $cache_key ]['data'];
			}
		}

		$release = $this->api_get( "/repos/{$owner}/{$name}/releases/latest" );

		if ( is_wp_error( $release ) ) {
			return $release;
		}

		if ( empty( $release['assets'] ) || ! is_array( $release['assets'] ) ) {
			return new WP_Error(
				'wc_grd_no_assets',
				__( 'The latest release has no downloadable assets attached.', 'wc-github-releases' )
			);
		}

		$cache           = is_array( get_option( self::CACHE_OPTION, array() ) ) ? get_option( self::CACHE_OPTION, array() ) : array();
		$cache[ $cache_key ] = array(
			'time' => time(),
			'data' => $release,
		);
		update_option( self::CACHE_OPTION, $cache, false );

		return $release;
	}

	/**
	 * List asset names for a repo's latest release.
	 *
	 * Releases with no uploaded assets are skipped so the plugin falls
	 * back to the most recent release that actually has files.
	 *
	 * @param string $repo              "owner/repo".
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error List of arrays with name/size.
	 */
	public function get_assets( $repo, $force_bypass_cache = false ) {
		$release = $this->find_release_with_assets( $repo, $force_bypass_cache );
		if ( is_wp_error( $release ) ) {
			return $release;
		}

		$assets = array();
		foreach ( $release['assets'] as $asset ) {
			if ( ! empty( $asset['name'] ) ) {
				$assets[] = array(
					'name' => $asset['name'],
					'size' => isset( $asset['size'] ) ? (int) $asset['size'] : 0,
				);
			}
		}

		return $assets;
	}

	/**
	 * Walk recent releases until one has at least one uploaded asset.
	 *
	 * Many CI pipelines create releases without attaching files (or attach
	 * them afterwards); customers should always get the newest release that
	 * actually contains the file.
	 *
	 * @param string $repo              "owner/repo".
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error Release with a non-empty assets array.
	 */
	public function find_release_with_assets( $repo, $force_bypass_cache = false ) {
		$releases = $this->get_releases( $repo, $force_bypass_cache );
		if ( is_wp_error( $releases ) ) {
			return $releases;
		}

		foreach ( $releases as $release ) {
			if ( ! empty( $release['assets'] ) ) {
				return $release;
			}
		}

		return new WP_Error(
			'wc_grd_no_assets',
			__( 'No release in this repository has any uploaded files yet. Publish a release with the file attached as a release asset.', 'wc-github-releases' )
		);
	}

	/**
	 * List recent non-draft, non-prerelease releases with their assets.
	 *
	 * @param string $repo              "owner/repo".
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error
	 */
	public function get_releases( $repo, $force_bypass_cache = false ) {
		$cache_key = 'releases_' . $repo;
		$cache     = get_option( self::CACHE_OPTION, array() );

		if ( ! $force_bypass_cache && isset( $cache[ $cache_key ] ) && $cache[ $cache_key ]['time'] > time() - self::CACHE_LIFETIME ) {
			return $cache[ $cache_key ]['data'];
		}

		$parsed = $this->parse_repo( $repo );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$response = $this->api_get( '/repos/' . $parsed[0] . '/' . $parsed[1] . '/releases?per_page=20' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$releases = array();
		foreach ( (array) $response as $item ) {
			if ( ! empty( $item['draft'] ) || ! empty( $item['prerelease'] ) ) {
				continue;
			}

			$assets = array();
			foreach ( (array) ( isset( $item['assets'] ) ? $item['assets'] : array() ) as $asset ) {
				if ( ! empty( $asset['name'] ) ) {
					$assets[] = array(
						'id'     => isset( $asset['id'] ) ? (int) $asset['id'] : 0,
						'name'   => $asset['name'],
						'size'   => isset( $asset['size'] ) ? (int) $asset['size'] : 0,
						'browser_download_url' => isset( $asset['browser_download_url'] ) ? $asset['browser_download_url'] : '',
					);
				}
			}

			$releases[] = array(
				'tag_name' => isset( $item['tag_name'] ) ? $item['tag_name'] : '',
				'assets'   => $assets,
			);
		}

		if ( ! is_array( $cache ) ) {
			$cache = array();
		}
		$cache[ $cache_key ] = array(
			'time' => time(),
			'data' => $releases,
		);
		update_option( self::CACHE_OPTION, $cache );

		return $releases;
	}

	/**
	 * Find a specific asset within the newest release that has files.
	 *
	 * @param string $repo      "owner/repo".
	 * @param string $asset_name Asset file name to look for.
	 * @return array|WP_Error Asset object.
	 */
	public function find_asset( $repo, $asset_name ) {
		$assets = $this->get_assets( $repo );
		if ( is_wp_error( $assets ) ) {
			return $assets;
		}

		foreach ( $assets as $asset ) {
			if ( 0 === strcasecmp( $asset['name'], $asset_name ) ) {
				return $asset;
			}
		}

		return new WP_Error(
			'wc_grd_asset_missing',
			__( 'The configured asset was not found in the latest release. Pick a new asset or publish a new release.', 'wc-github-releases' )
		);
	}

	/**
	 * Create a signed, expiring download URL for an asset.
	 *
	 * The URL points at admin-ajax.php so the customer never sees the
	 * GitHub token or the raw GitHub asset URL.
	 *
	 * @param int    $order_id   Order ID (recorded for logging).
	 * @param string $repo       "owner/repo".
	 * @param string $asset_name Asset file name.
	 * @return string|WP_Error Signed URL.
	 */
	public function get_download_url( $order_id, $repo, $asset_name ) {
		$parsed = $this->parse_repo( $repo );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		list( $owner, $name ) = $parsed;
		$expiry = time() + self::DOWNLOAD_LIFETIME;

		$args = array(
			'action' => 'wc_grd_download',
			'o'      => absint( $order_id ),
			'r'      => $owner . '/' . $name,
			'a'      => rawurlencode( $asset_name ),
			'e'      => $expiry,
		);

		// Sign the canonical parameter string (same order/format the
		// verifier rebuilds) rather than relying on add_query_arg, which
		// can re-encode values differently on some hosts.
		$signature = $this->sign( $args );

		$pairs = array();
		foreach ( $args as $key => $value ) {
			$pairs[] = $key . '=' . rawurlencode( (string) $value );
		}
		$pairs[] = 's=' . $signature;

		return admin_url( 'admin-ajax.php' ) . '?' . implode( '&', $pairs );
	}

	/**
	 * Verify a signature against the raw query string, for hosts that
	 * normalise/re-encode query parameters before PHP sees them.
	 *
	 * @param string $query_string Raw QUERY_STRING from the server.
	 * @return bool
	 */
	private function verify_raw_signature( $query_string ) {
		$query_string = (string) $query_string;

		if ( '' === $query_string || false === strpos( $query_string, 's=' ) ) {
			return false;
		}

		$pairs = explode( '&', $query_string );
		$base  = array();
		$sig   = '';

		foreach ( $pairs as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$key   = rawurldecode( $parts[0] );
			$value = isset( $parts[1] ) ? rawurldecode( $parts[1] ) : '';

			if ( 's' === $key ) {
				$sig = $value;
				continue;
			}

			// Only parameters that are part of the signed set.
			if ( in_array( $key, array( 'action', 'key', 'o', 'r', 'a', 'e' ), true ) ) {
				$base[ $key ] = $value;
			}
		}

		if ( '' === $sig || empty( $base ) ) {
			return false;
		}

		return hash_equals( $this->sign( $base ), $sig );
	}

	/**
	 * Build the HMAC signature for download args.
	 *
	 * @param array $args Unsigned args.
	 * @return string
	 */
	public function sign( $args ) {
		unset( $args['s'] );
		ksort( $args );
		$pairs = array();
		foreach ( $args as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}
		return hash_hmac( 'sha256', implode( '&', $pairs ), wp_salt( 'auth' ) );
	}

	/**
	 * Validate an incoming download request.
	 *
	 * @param array $args Request args from $_GET.
	 * @return true|WP_Error
	 */
	public function validate_download_request( $args ) {
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'wc_grd_bad_signature', __( 'Invalid download link.', 'wc-github-releases' ) );
		}

		// Only the parameters listed here are part of the signature.
		// "action" is the WordPress AJAX router parameter and is included
		// in the signed URL, so accept it when present.
		$signed = array();
		foreach ( array( 'action', 'key', 'o', 'r', 'a', 'e' ) as $param ) {
			if ( isset( $args[ $param ] ) ) {
				$signed[ $param ] = $args[ $param ];
			}
		}

		if ( ! empty( $signed['s'] ) && hash_equals( $this->sign( $signed ), (string) $signed['s'] ) ) {
			// Signature verified.
		} else {
			// Fallback: some hosts (security modules, CDNs) re-encode or
			// normalise query parameters (e.g. %2F <-> /), which changes the
			// string being signed. Retry using the raw query string exactly
			// as received, which is immune to that re-encoding.
			if ( ! $this->verify_raw_signature( isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				return new WP_Error( 'wc_grd_bad_signature', __( 'Invalid download link.', 'wc-github-releases' ) );
			}
		}

		if ( empty( $args['e'] ) || time() > (int) $args['e'] ) {
			return new WP_Error( 'wc_grd_expired', __( 'This download link has expired. Please request a new one from your order page.', 'wc-github-releases' ) );
		}

		if ( empty( $args['r'] ) || empty( $args['a'] ) ) {
			return new WP_Error( 'wc_grd_missing_args', __( 'Invalid download link.', 'wc-github-releases' ) );
		}

		return true;
	}

	/**
	 * Stream an asset to the browser. Uses the API's asset download URL
	 * with Accept: application/octet-stream, which redirects to a short
	 * lived, token-signed blob URL on GitHub's CDN.
	 *
	 * @param string $owner      Repo owner.
	 * @param string $name       Repo name.
	 * @param int    $asset_id   GitHub asset ID.
	 * @param string $filename   File name to send.
	 * @return true|WP_Error
	 */
	public function stream_asset( $owner, $name, $asset_id, $filename ) {
		$token = $this->get_token();

		if ( empty( $token ) ) {
			return new WP_Error( 'wc_grd_no_token', __( 'GitHub token is not configured.', 'wc-github-releases' ) );
		}

		$url = "https://api.github.com/repos/{$owner}/{$name}/releases/assets/{$asset_id}";

		// Stream to a temp file instead of buffering the whole body in
		// memory: wp_remote_retrieve_body() returns an empty string for
		// streamed responses, which produced empty downloads.
		$tmp = tmpfile(); // phpcs:ignore WordPress.WP.AlternativeFunctions -- temp stream, closed below.
		if ( ! $tmp ) {
			return new WP_Error( 'wc_grd_stream_failed', __( 'The file could not be retrieved from GitHub. Please try again.', 'wc-github-releases' ) );
		}

		$tmp_path = stream_get_meta_data( $tmp )['uri'];

		$response = wp_remote_get(
			$url,
			array(
				'headers'  => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/octet-stream',
					'User-Agent'    => 'WooCommerce-GitHub-Releases/' . WC_GRD_VERSION,
				),
				'timeout'  => 120,
				'filename' => $tmp_path,
				'stream'   => true,
				'blocking' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return new WP_Error( 'wc_grd_stream_failed', __( 'The file could not be retrieved from GitHub. Please try again.', 'wc-github-releases' ) );
		}

		$size = filesize( $tmp_path );

		header( 'Content-Type: application/octet-stream', true, 200 );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( $size ) {
			header( 'Content-Length: ' . $size );
		}
		header( 'Cache-Control: private, max-age=0, must-revalidate' );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file stream.
		while ( ! feof( $tmp ) && false !== ( $chunk = fread( $tmp, 8192 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			echo $chunk;
			flush();
		}
		// phpcs:enable

		fclose( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}