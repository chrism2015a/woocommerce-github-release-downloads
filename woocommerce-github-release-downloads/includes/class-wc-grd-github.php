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
	 * GitLab personal access token.
	 *
	 * @return string
	 */
	public function get_gitlab_token() {
		$token = get_option( WC_GRD_GITLAB_TOKEN_OPTION, '' );
		return is_string( $token ) ? trim( $token ) : '';
	}

	/**
	 * Base URL of the self-hosted GitLab instance (no trailing slash).
	 *
	 * @return string
	 */
	public function get_gitlab_url() {
		$url = get_option( WC_GRD_GITLAB_URL_OPTION, '' );
		return is_string( $url ) ? untrailingslashit( trim( $url ) ) : '';
	}

	/**
	 * Determine the provider for a repository value.
	 *
	 * Recognised inputs:
	 * - "github" / "gitlab" explicit provider + "owner/repo"
	 * - full URLs: https://github.com/owner/repo or https://git.example.com/group/sub/project
	 * - bare "owner/repo" defaults to GitHub (backwards compatible).
	 *
	 * @param string $repo Repository slug or URL.
	 * @return array{0:string,1:string,2:string}|WP_Error provider, owner(or group path), name.
	 */
	public function detect_provider( $repo ) {
		$repo = trim( (string) $repo );

		if ( '' === $repo ) {
			return new WP_Error( 'wc_grd_invalid_repo', __( 'Enter a repository.', 'wc-github-releases' ) );
		}

		// S3 object references are handled by WC_GRD_S3; pass them through
		// untouched so callers that check for "s3://" first never reach the
		// GitHub/GitLab parsers.
		if ( 0 === stripos( $repo, 's3://' ) ) {
			return array( 's3', '', $repo );
		}

		$parts = wp_parse_url( $repo );

		if ( ! empty( $parts['host'] ) ) {
			$path = trim( isset( $parts['path'] ) ? $parts['path'] : '', '/' );
			$path = preg_replace( '/\.git$/', '', $path );

			if ( false !== stripos( $parts['host'], 'github.com' ) ) {
				$bits = explode( '/', $path );
				if ( 2 === count( $bits ) && '' !== $bits[0] && '' !== $bits[1] ) {
					return array( 'github', $bits[0], $bits[1] );
				}
				return new WP_Error( 'wc_grd_invalid_repo', __( 'Invalid GitHub repository URL.', 'wc-github-releases' ) );
			}

			// Any other host is treated as self-hosted GitLab. The project
			// path may be nested (group/subgroup/project).
			$bits = explode( '/', $path );
			if ( count( $bits ) >= 2 && '' !== $bits[0] && '' !== end( $bits ) ) {
				$owner = implode( '/', array_slice( $bits, 0, -1 ) );
				$name  = end( $bits );
				return array( 'gitlab', $owner, $name );
			}

			return new WP_Error(
				'wc_grd_invalid_repo',
				__( 'Invalid GitLab repository URL. Use the full project URL, e.g. https://git.example.com/group/project.', 'wc-github-releases' )
			);
		}

		// Bare slug: owner/repo (GitHub) — backwards compatible.
		$repo = trim( $repo, '/' );
		$bits = explode( '/', $repo );

		if ( 2 !== count( $bits ) || '' === $bits[0] || '' === $bits[1] ) {
			return new WP_Error(
				'wc_grd_invalid_repo',
				__( 'Invalid repository format. Use "owner/repository" for GitHub, or a full URL for self-hosted GitLab.', 'wc-github-releases' )
			);
		}

		return array( 'github', $bits[0], $bits[1] );
	}

	/**
	 * Parse "owner/repo" input into parts.
	 *
	 * Kept for backwards compatibility; prefer detect_provider().
	 *
	 * @param string $repo Repo slug, e.g. "chrism2015a/my-app".
	 * @return array{0:string,1:string}|WP_Error
	 */
	public function parse_repo( $repo ) {
		$detected = $this->detect_provider( $repo );

		if ( is_wp_error( $detected ) ) {
			return $detected;
		}

		if ( 'github' !== $detected[0] ) {
			return new WP_Error(
				'wc_grd_invalid_repo',
				__( 'This repository is not on GitHub.', 'wc-github-releases' )
			);
		}

		return array( $detected[1], $detected[2] );
	}

	/**
	 * Sanitise a stored repository value to its canonical form.
	 *
	 * GitHub is stored as "owner/repo"; self-hosted GitLab is stored as the
	 * full project URL (host + path) because the instance host is needed to
	 * build API calls and verify asset URLs at download time.
	 *
	 * @param string $repo Repo slug or URL.
	 * @return string|WP_Error Canonical repo value.
	 */
	public function canonicalize_repo( $repo ) {
		$detected = $this->detect_provider( $repo );

		if ( is_wp_error( $detected ) ) {
			return $detected;
		}

		if ( 'gitlab' === $detected[0] ) {
			// detect_provider() dropped the scheme/host; rebuild the URL.
			$input = trim( (string) $repo );
			$parts = wp_parse_url( $input );
			$scheme = ! empty( $parts['scheme'] ) ? $parts['scheme'] : 'https';
			$host   = isset( $parts['host'] ) ? $parts['host'] : '';

			if ( '' === $host ) {
				return new WP_Error(
					'wc_grd_invalid_repo',
					__( 'Invalid GitLab repository URL. Use the full project URL, e.g. https://git.example.com/group/project.', 'wc-github-releases' )
				);
			}

			return $scheme . '://' . $host . '/' . $detected[1] . '/' . $detected[2];
		}

		return $detected[1] . '/' . $detected[2];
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
				__( 'GitHub token is not configured. Add one under WooCommerce → GitHub Releases.', 'wc-github-releases' )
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
	 * HTTP helper for a self-hosted GitLab instance.
	 *
	 * @param string $path API path, e.g. "/api/v4/projects/1%2F2/releases".
	 * @return array|WP_Error Decoded JSON body (or list) on success.
	 */
	public function gitlab_api_get( $path ) {
		$token    = $this->get_gitlab_token();
		$base_url = $this->get_gitlab_url();

		if ( empty( $base_url ) ) {
			return new WP_Error(
				'wc_grd_no_gitlab_url',
				__( 'GitLab instance URL is not configured. Add it under WooCommerce → GitHub Releases.', 'wc-github-releases' )
			);
		}

		if ( empty( $token ) ) {
			return new WP_Error(
				'wc_grd_no_token',
				__( 'GitLab token is not configured. Add one under WooCommerce → GitHub Releases.', 'wc-github-releases' )
			);
		}

		$url      = rtrim( $base_url, '/' ) . $path;
		$response = wp_remote_get(
			$url,
			array(
				'headers' => array(
					'PRIVATE-TOKEN' => $token,
					'Accept'        => 'application/json',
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
				__( 'Project or release not found on the GitLab server. Check the project URL and that the token can access it.', 'wc-github-releases' )
			);
		}

		if ( 401 === $code ) {
			return new WP_Error(
				'wc_grd_auth',
				__( 'GitLab rejected the token. Verify the token has read_api scope and access to the project.', 'wc-github-releases' )
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'wc_grd_api_error',
				__( 'GitLab API error. Please try again later.', 'wc-github-releases' )
			);
		}

		return is_array( $body ) ? $body : new WP_Error( 'wc_grd_bad_json', __( 'Unexpected GitLab response.', 'wc-github-releases' ) );
	}

	/**
	 * URL-encode a GitLab project path for use in API routes.
	 *
	 * @param string $path "group/subgroup/project".
	 * @return string
	 */
	public function gitlab_project_ref( $path ) {
		return rawurlencode( $path );
	}

	/**
	 * Fetch releases from a self-hosted GitLab project, normalised to the
	 * same shape the GitHub path produces.
	 *
	 * GitLab's release list does not include asset links, so for each of the
	 * newest releases the evidence links are fetched and package links
	 * (with a URL) are exposed as "assets".
	 *
	 * @param string $path               "group/subgroup/project".
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error List of {tag_name, assets[]} arrays.
	 */
	public function get_gitlab_releases( $repo, $force_bypass_cache = false ) {
		$detected = $this->detect_provider( $repo );
		if ( is_wp_error( $detected ) || 'gitlab' !== $detected[0] ) {
			return is_wp_error( $detected ) ? $detected : new WP_Error( 'wc_grd_invalid_repo', __( 'Invalid GitLab repository URL.', 'wc-github-releases' ) );
		}

		$path      = $detected[1] . '/' . $detected[2];
		$cache_key = 'gitlab_releases_' . strtolower( $path );
		$cache     = get_option( self::CACHE_OPTION, array() );

		if ( ! $force_bypass_cache && isset( $cache[ $cache_key ] ) && $cache[ $cache_key ]['time'] > time() - self::CACHE_LIFETIME ) {
			return $cache[ $cache_key ]['data'];
		}

		$project_ref = $this->gitlab_project_ref( $path );
		$releases_response = $this->gitlab_api_get( "/api/v4/projects/{$project_ref}/releases?per_page=20" );

		if ( is_wp_error( $releases_response ) ) {
			return $releases_response;
		}

		$releases = array();

		foreach ( (array) $releases_response as $release ) {
			if ( ! empty( $release['upcoming_release'] ) ) {
				continue;
			}

			$tag = isset( $release['tag_name'] ) ? $release['tag_name'] : '';
			if ( '' === $tag ) {
				continue;
			}

			$assets = array();

			// 1) Assets embedded in the release payload (GitLab >= 17 exposes
			// "assets" with "links" and "sources"). Uploaded files appear in
			// "links" with a direct_asset_url; older servers put them in
			// "sources" under the "other" format.
			$asset_block = isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array();

			foreach ( isset( $asset_block['links'] ) && is_array( $asset_block['links'] ) ? $asset_block['links'] : array() as $link ) {
				$url = '';
				if ( ! empty( $link['direct_asset_url'] ) ) {
					$url = $link['direct_asset_url'];
				} elseif ( ! empty( $link['url'] ) ) {
					$url = $link['url'];
				}
				if ( empty( $url ) ) {
					continue;
				}

				$name = isset( $link['name'] ) ? $link['name'] : basename( wp_parse_url( $url, PHP_URL_PATH ) );
				if ( '' === $name ) {
					continue;
				}

				$assets[] = array(
					'id'                   => isset( $link['id'] ) ? (int) $link['id'] : 0,
					'name'                 => $name,
					'size'                 => isset( $link['size'] ) ? (int) $link['size'] : 0,
					'browser_download_url' => $url,
					'provider'             => 'gitlab',
				);
			}

			if ( empty( $assets ) ) {
				foreach ( isset( $asset_block['sources'] ) && is_array( $asset_block['sources'] ) ? $asset_block['sources'] : array() as $source ) {
					if ( empty( $source['format'] ) || 'other' !== $source['format'] ) {
						continue;
					}

					$url = isset( $source['url'] ) ? $source['url'] : '';
					if ( empty( $url ) ) {
						continue;
					}

					$name = basename( wp_parse_url( $url, PHP_URL_PATH ) );
					if ( '' === $name ) {
						continue;
					}

					$assets[] = array(
						'id'                   => 0,
						'name'                 => $name,
						'size'                 => 0,
						'browser_download_url' => $url,
						'provider'             => 'gitlab',
					);
				}
			}

			// 2) Uploads referenced from the release description as
			// [label](/uploads/<hash>/<filename>) markdown - files dragged
			// into the release notes. /uploads/... URLs require a browser
			// session, so they are streamed through the authenticated API
			// route /api/v4/projects/{id}/uploads/{upload_id} instead.
			if ( empty( $assets ) ) {
				$description = isset( $release['description'] ) ? (string) $release['description'] : '';

				if ( preg_match_all( '#\\(/uploads/([a-f0-9]+/[A-Za-z0-9._%-]+)\\)#', $description, $matches ) ) {
					$uploads = $this->gitlab_api_get( "/api/v4/projects/{$project_ref}/uploads?per_page=100" );

					if ( ! is_wp_error( $uploads ) ) {
						$seen = array();

						foreach ( (array) $matches[1] as $upload_path ) {
							$fname = basename( rawurldecode( $upload_path ) );

							foreach ( (array) $uploads as $upload ) {
								$uid = isset( $upload['id'] ) ? (int) $upload['id'] : 0;

								if ( $uid <= 0 || isset( $seen[ $uid ] ) ) {
									continue;
								}

								// Match by filename; the uploads list does not
								// reliably include the full_path hash.
								if ( 0 !== strcasecmp( isset( $upload['filename'] ) ? $upload['filename'] : '', $fname ) ) {
									continue;
								}

								$seen[ $uid ] = true;

								$assets[] = array(
									'id'                   => $uid,
									'name'                 => $fname,
									'size'                 => isset( $upload['size'] ) ? (int) $upload['size'] : 0,
									'browser_download_url' => '',
									'provider'             => 'gitlab',
									'is_upload'            => true,
								);
							}
						}
					}
				}
			}
			$releases[] = array(
				'tag_name' => $tag,
				'assets'   => $assets,
			);

			if ( count( $releases ) >= 20 ) {
				break;
			}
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
	 * List asset names for a repo's latest release.
	 *
	 * Releases with no uploaded assets are skipped so the plugin falls
	 * back to the most recent release that actually has files.
	 *
	 * @param string $repo              "owner/repo" or GitLab project URL/path.
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error List of arrays with name/size.
	 */
	public function get_assets( $repo, $force_bypass_cache = false ) {
		// S3 objects are not releases; surface a clear message instead of
		// letting the value fall through to the GitHub/GitLab parsers.
		if ( 0 === stripos( trim( (string) $repo ), 's3://' ) ) {
			return new WP_Error(
				'wc_grd_s3_reference',
				__( 'This product uses an S3 file. Enter the file name in the asset field directly (e.g. my-app.zip).', 'wc-github-releases' )
			);
		}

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
	 * @param string $repo              "owner/repo" or GitLab project URL/path.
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
	 * Dispatches to the GitHub or GitLab API depending on the repository
	 * value (bare "owner/repo" or github.com URL = GitHub; any other full
	 * URL = self-hosted GitLab).
	 *
	 * @param string $repo              "owner/repo" or GitLab project URL/path.
	 * @param bool   $force_bypass_cache Skip the cache.
	 * @return array|WP_Error
	 */
	public function get_releases( $repo, $force_bypass_cache = false ) {
		// S3 references are not releases.
		if ( 0 === stripos( trim( (string) $repo ), 's3://' ) ) {
			return new WP_Error(
				'wc_grd_s3_reference',
				__( 'This product uses an S3 file, which has no releases. Enter the file name in the asset field directly.', 'wc-github-releases' )
			);
		}

		$detected = $this->detect_provider( $repo );
		if ( is_wp_error( $detected ) ) {
			return $detected;
		}

		if ( 'gitlab' === $detected[0] ) {
			return $this->get_gitlab_releases( $repo, $force_bypass_cache );
		}

		$repo = $detected[1] . '/' . $detected[2];

		$cache_key = 'releases_' . $repo;
		$cache     = get_option( self::CACHE_OPTION, array() );

		if ( ! $force_bypass_cache && isset( $cache[ $cache_key ] ) && $cache[ $cache_key ]['time'] > time() - self::CACHE_LIFETIME ) {
			return $cache[ $cache_key ]['data'];
		}

		$response = $this->api_get( '/repos/' . $detected[1] . '/' . $detected[2] . '/releases?per_page=20' );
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
						'provider' => 'github',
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
	 * provider token or the raw asset URL.
	 *
	 * @param int    $order_id   Order ID (recorded for logging).
	 * @param string $repo       "owner/repo" or GitLab project URL/path.
	 * @param string $asset_name Asset file name.
	 * @return string|WP_Error Signed URL.
	 */
	public function get_download_url( $order_id, $repo, $asset_name ) {
		$detected = $this->detect_provider( $repo );
		if ( is_wp_error( $detected ) ) {
			return $detected;
		}

		$expiry = time() + self::DOWNLOAD_LIFETIME;

		$args = array(
			'action' => 'wc_grd_download',
			'o'      => absint( $order_id ),
			'p'      => $detected[0],
			'r'      => $detected[1] . '/' . $detected[2],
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
			if ( in_array( $key, array( 'action', 'key', 'o', 'p', 'r', 'a', 'e' ), true ) ) {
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
		foreach ( array( 'action', 'key', 'o', 'p', 'r', 'a', 'e' ) as $param ) {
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
		return $this->stream_from_url(
			"https://api.github.com/repos/{$owner}/{$name}/releases/assets/{$asset_id}",
			array( 'Authorization' => 'Bearer ' . $this->get_token() ),
			$filename,
			__( 'The file could not be retrieved from GitHub. Please try again.', 'wc-github-releases' )
		);
	}

	/**
	 * Stream a GitLab upload (a file attached to a release via the release
	 * notes) to the browser through the authenticated API route.
	 *
	 * @param string $path     GitLab project path, e.g. "group/project".
	 * @param int    $upload_id Upload ID.
	 * @param string $filename File name to send.
	 * @return true|WP_Error
	 */
	public function stream_gitlab_upload( $path, $upload_id, $filename ) {
		if ( empty( $upload_id ) ) {
			return new WP_Error( 'wc_grd_no_upload', __( 'The upload could not be found.', 'wc-github-releases' ) );
		}

		$project_ref = $this->gitlab_project_ref( $path );

		return $this->stream_from_url(
			rtrim( $this->get_gitlab_url(), '/' ) . "/api/v4/projects/{$project_ref}/uploads/{$upload_id}",
			array( 'PRIVATE-TOKEN' => $this->get_gitlab_token() ),
			$filename,
			__( 'The file could not be retrieved from the GitLab server. Please try again.', 'wc-github-releases' )
		);
	}

	/**
	 * Stream a GitLab release asset to the browser.
	 *
	 * The link URL from the release evidence API is used directly (with the
	 * PRIVATE-TOKEN header). Only URLs on the configured GitLab instance
	 * are accepted, so the token is never sent to a third party.
	 *
	 * @param string $link_url Absolute URL of the release asset.
	 * @param string $filename File name to send.
	 * @return true|WP_Error
	 */
	public function stream_gitlab_asset( $link_url, $filename ) {
		$base = $this->get_gitlab_url();

		if ( empty( $base ) ) {
			return new WP_Error( 'wc_grd_no_gitlab_url', __( 'GitLab instance URL is not configured.', 'wc-github-releases' ) );
		}

		$token = $this->get_gitlab_token();
		if ( empty( $token ) ) {
			return new WP_Error( 'wc_grd_no_token', __( 'GitLab token is not configured.', 'wc-github-releases' ) );
		}

		$link_host = wp_parse_url( $link_url, PHP_URL_HOST );
		$cfg_host  = wp_parse_url( $base, PHP_URL_HOST );

		if ( empty( $link_host ) || strcasecmp( $link_host, (string) $cfg_host ) !== 0 ) {
			return new WP_Error( 'wc_grd_bad_url', __( 'The release asset is not hosted on the configured GitLab server.', 'wc-github-releases' ) );
		}

		return $this->stream_from_url(
			$link_url,
			array( 'PRIVATE-TOKEN' => $token ),
			$filename,
			__( 'The file could not be retrieved from the GitLab server. Please try again.', 'wc-github-releases' )
		);
	}

	/**
	 * Download a URL to a temp file (authenticated) and stream it to the
	 * browser with attachment headers.
	 *
	 * @param string $url          Source URL.
	 * @param array  $headers      Extra request headers (auth).
	 * @param string $filename     File name for Content-Disposition.
	 * @param string $error_msg    Error message on failure.
	 * @return true|WP_Error
	 */
	private function stream_from_url( $url, $headers, $filename, $error_msg ) {
		// Stream to a temp file instead of buffering the whole body in
		// memory: wp_remote_retrieve_body() returns an empty string for
		// streamed responses, which produced empty downloads.
		$tmp = tmpfile(); // phpcs:ignore WordPress.WP.AlternativeFunctions -- temp stream, closed below.
		if ( ! $tmp ) {
			return new WP_Error( 'wc_grd_stream_failed', $error_msg );
		}

		$tmp_path = stream_get_meta_data( $tmp )['uri'];

		$response = wp_remote_get(
			$url,
			array(
				'headers'  => array_merge(
					$headers,
					array(
						'Accept'     => 'application/octet-stream',
						'User-Agent' => 'WooCommerce-GitHub-Releases/' . WC_GRD_VERSION,
					)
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
			return new WP_Error( 'wc_grd_stream_failed', $error_msg );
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