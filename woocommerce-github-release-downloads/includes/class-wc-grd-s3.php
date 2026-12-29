<?php
/**
 * S3-compatible storage provider: presigned GET URLs for any S3-compatible
 * instance (Silo, MinIO, Wasabi, R2, ...). No AWS SDK required — the SigV4
 * signing is implemented directly so the plugin stays dependency-free.
 *
 * @package WC_Github_Releases
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_GRD_S3 {

	const OPTION_PREFIX = 'wc_grd_s3_';

	/**
	 * Get an S3 option value.
	 *
	 * @param string $key     Option suffix, e.g. "endpoint".
	 * @param string $default Default when unset.
	 * @return string
	 */
	public static function get_option( $key, $default = '' ) {
		$value = get_option( self::OPTION_PREFIX . $key, $default );
		return is_string( $value ) ? trim( $value ) : $default;
	}

	/**
	 * Whether S3 delivery is configured.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::get_option( 'endpoint' )
			&& '' !== self::get_option( 'bucket' )
			&& '' !== self::get_option( 'access_key' )
			&& '' !== self::get_option( 'secret_key' );
	}

	/**
	 * Recognise an S3 object reference.
	 *
	 * Accepted forms:
	 * - s3://bucket/path/to/file.zip
	 * - https://endpoint/bucket/path/to/file.zip (virtual-host or path-style)
	 *
	 * @param string $value Raw product field value.
	 * @return array|WP_Error {bucket, key} or error.
	 */
	public static function parse( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return new WP_Error( 'wc_grd_s3_empty', __( 'Enter an S3 object, e.g. s3://bucket/path/to/file.zip.', 'wc-github-releases' ) );
		}

		// s3://bucket/key
		if ( 0 === stripos( $value, 's3://' ) ) {
			$rest = substr( $value, 5 );
			$pos  = strpos( $rest, '/' );

			if ( false === $pos || '' === $rest[ $pos + 1 ] ) {
				return new WP_Error( 'wc_grd_s3_bad', __( 'Invalid S3 reference. Use s3://bucket/path/to/file.zip.', 'wc-github-releases' ) );
			}

			return array(
				'bucket' => substr( $rest, 0, $pos ),
				'key'    => substr( $rest, $pos + 1 ),
			);
		}

		// https:// URL — must match the configured endpoint so we know the
		// bucket/key split is unambiguous.
		$endpoint = untrailingslashit( self::get_option( 'endpoint' ) );

		if ( '' === $endpoint ) {
			return new WP_Error( 'wc_grd_s3_no_endpoint', __( 'S3 endpoint is not configured. Add it under WooCommerce → GitHub Releases.', 'wc-github-releases' ) );
		}

		$parts = wp_parse_url( $value );

		if ( empty( $parts['host'] ) ) {
			return new WP_Error( 'wc_grd_s3_bad', __( 'Invalid S3 URL.', 'wc-github-releases' ) );
		}

		$endpoint_host = wp_parse_url( $endpoint, PHP_URL_HOST );
		$path          = trim( (string) ( isset( $parts['path'] ) ? $parts['path'] : '' ), '/' );

		// Path-style: endpoint host, first path segment is the bucket.
		if ( strcasecmp( $parts['host'], (string) $endpoint_host ) === 0 ) {
			$pos = strpos( $path, '/' );

			if ( false === $pos || '' === $path ) {
				return new WP_Error( 'wc_grd_s3_bad', __( 'Invalid S3 URL. Use s3://bucket/path/to/file.zip.', 'wc-github-releases' ) );
			}

			return array(
				'bucket' => substr( $path, 0, $pos ),
				'key'    => substr( $path, $pos + 1 ),
			);
		}

		// Virtual-host-style: bucket.endpoint host.
		$bucket_prefix = self::get_option( 'bucket' );
		if ( '' !== $bucket_prefix && 0 === strcasecmp( $parts['host'], $bucket_prefix . '.' . (string) $endpoint_host ) ) {
			if ( '' === $path ) {
				return new WP_Error( 'wc_grd_s3_bad', __( 'Invalid S3 URL.', 'wc-github-releases' ) );
			}

			return array(
				'bucket' => $bucket_prefix,
				'key'    => $path,
			);
		}

		return new WP_Error(
			'wc_grd_s3_unknown_host',
			__( 'The S3 URL does not match the configured endpoint. Use s3://bucket/path/to/file.zip.', 'wc-github-releases' )
		);
	}

	/**
	 * Build a presigned GET URL for an object.
	 *
	 * Implements AWS Signature Version 4 query-string signing, which every
	 * S3-compatible server (including Silo) supports.
	 *
	 * @param string $bucket Bucket name.
	 * @param string $key    Object key.
	 * @param int    $expires Lifetime in seconds.
	 * @return string|WP_Error
	 */
	public static function presigned_url( $bucket, $key, $expires = WEEK_IN_SECONDS ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'wc_grd_s3_not_configured', __( 'S3 is not configured. Add the endpoint, bucket and credentials under WooCommerce → GitHub Releases.', 'wc-github-releases' ) );
		}

		$endpoint   = untrailingslashit( self::get_option( 'endpoint' ) );
		$region     = self::get_option( 'region', 'us-east-1' );
		$access_key = self::get_option( 'access_key' );
		$secret_key = self::get_option( 'secret_key' );

		$expires = max( 60, (int) $expires );

		$endpoint_parts = wp_parse_url( $endpoint );
		$scheme         = ! empty( $endpoint_parts['scheme'] ) ? $endpoint_parts['scheme'] : 'https';
		$host           = isset( $endpoint_parts['host'] ) ? $endpoint_parts['host'] : '';
		$base_path      = isset( $endpoint_parts['path'] ) ? rtrim( $endpoint_parts['path'], '/' ) : '';

		if ( '' === $host ) {
			return new WP_Error( 'wc_grd_s3_bad_endpoint', __( 'The configured S3 endpoint URL is invalid.', 'wc-github-releases' ) );
		}

		// Path-style addressing works with every S3-compatible server.
		$encoded_key   = self::uri_encode( $key, false );
		$canonical_uri = $base_path . '/' . $bucket . '/' . $encoded_key;

		$amz_date   = gmdate( 'Ymd\THis\Z' );
		$date_stamp = gmdate( 'Ymd' );

		// Canonical query parameters must be sorted by name and URI-encoded
		// (RFC 3986). The same string is used both for signing and in the
		// final URL, so ordering/encoding always agrees.
		$credential = rawurlencode( $access_key . '/' . $date_stamp . '/' . $region . '/s3/aws4_request' );

		$params = array(
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $credential,
			'X-Amz-Date'          => rawurlencode( $amz_date ),
			'X-Amz-Expires'       => rawurlencode( (string) $expires ),
			'X-Amz-SignedHeaders' => 'host',
		);
		ksort( $params );

		$pairs = array();
		foreach ( $params as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		$canonical_query = implode( '&', $pairs );

		$canonical_request = "GET\n" . $canonical_uri . "\n" . $canonical_query . "\nhost:" . $host . "\n\nhost\nUNSIGNED-PAYLOAD";

		$scope           = $date_stamp . '/' . $region . '/s3/aws4_request';
		$string_to_sign  = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$signing_key = self::hmac( 'AWS4' . $secret_key, $date_stamp );
		$signing_key = self::hmac( $signing_key, $region );
		$signing_key = self::hmac( $signing_key, 's3' );
		$signing_key = self::hmac( $signing_key, 'aws4_request' );

		$signature = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		return $scheme . '://' . $host . $base_path . '/' . $bucket . '/' . $encoded_key
			. '?' . $canonical_query
			. '&X-Amz-Signature=' . $signature;
	}

	/**
	 * RFC 3986 URI encoding (S3 requires %2F for slashes in the key path
	 * segment to stay literal, but path separators themselves remain /).
	 *
	 * @param string $string Input.
	 * @param bool   $encode_slashes Whether to encode "/" as well.
	 * @return string
	 */
	private static function uri_encode( $string, $encode_slashes = true ) {
		$encoded = rawurlencode( $string );

		if ( ! $encode_slashes ) {
			$encoded = str_replace( '%2F', '/', $encoded );
		}

		return $encoded;
	}

	/**
	 * Raw HMAC helper (hash_hmac with raw output for key derivation).
	 *
	 * @param string $key   Key.
	 * @param string $message Message.
	 * @return string
	 */
	private static function hmac( $key, $message ) {
		return hash_hmac( 'sha256', $message, $key, true );
	}
}