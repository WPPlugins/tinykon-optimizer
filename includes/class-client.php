<?php
/**
 * HTTP client for the TinyKon API.
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Client {

	/** Toman spent by requests since the last reset (wallet billing). */
	public static $spent = 0;

	protected static function headers() {
		$key = (string) TinyKon_Opt_Settings::get( 'api_key' );
		return array(
			// Both headers: some Apache/CGI setups drop Authorization.
			'Authorization' => 'Bearer ' . $key,
			'X-Api-Key'     => $key,
			'User-Agent'    => 'TinyKon-WP/' . TINYKON_OPTIMIZER_VERSION . '; ' . home_url(),
		);
	}

	protected static function url( $path ) {
		return untrailingslashit( (string) TinyKon_Opt_Settings::get( 'api_url' ) ) . '/' . ltrim( $path, '/' );
	}

	protected static function error_from( $res ) {
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'http', 'ارتباط با سرور تاینی‌کن برقرار نشد: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$msg  = is_array( $body ) && ! empty( $body['message'] ) ? $body['message'] : 'خطای ' . $code;
		$err  = is_array( $body ) && ! empty( $body['code'] ) ? $body['code'] : 'http_' . $code;
		return new WP_Error( $err, $msg, array( 'status' => $code ) );
	}

	protected static function track( $cost ) {
		self::$spent += max( 0, $cost );
		return $cost;
	}

	/** Site that issued the key (for "top up" / "get a key" links). */
	public static function site_url( $path = 'dashboard/' ) {
		$api  = untrailingslashit( (string) TinyKon_Opt_Settings::get( 'api_url' ) );
		$site = preg_replace( '#/(wp-json/[^/]+|[A-Za-z0-9_-]+)/v1/?$#', '', $api );
		return trailingslashit( $site ) . ltrim( $path, '/' );
	}

	/** Account summary, cached briefly so admin pages stay fast. */
	public static function usage_cached( $force = false ) {
		$key = 'tinykon_opt_usage';
		if ( ! $force ) {
			$c = get_transient( $key );
			if ( is_array( $c ) ) {
				return $c;
			}
		}
		$u = self::usage();
		if ( ! is_wp_error( $u ) ) {
			set_transient( $key, $u, 5 * MINUTE_IN_SECONDS );
		}
		return $u;
	}

	public static function usage() {
		if ( ! TinyKon_Opt_Settings::get( 'api_key' ) ) {
			return new WP_Error( 'no_key', 'کلید API وارد نشده است.' );
		}
		$res = wp_remote_get( self::url( 'usage' ), array( 'headers' => self::headers(), 'timeout' => 20 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return self::error_from( $res );
		}
		return json_decode( wp_remote_retrieve_body( $res ), true );
	}

	/**
	 * Send one file, get optimized bytes back.
	 *
	 * @param string $path   Local file.
	 * @param array  $params level, convert, max_width, max_height, keep_metadata …
	 * @return array{body:string,type:string,in:int,out:int,width:int,height:int}|WP_Error
	 */
	public static function shrink( $path, array $params ) {
		if ( ! TinyKon_Opt_Settings::get( 'api_key' ) ) {
			return new WP_Error( 'no_key', 'کلید API وارد نشده است.' );
		}
		$bytes = file_get_contents( $path ); // phpcs:ignore
		if ( false === $bytes ) {
			return new WP_Error( 'read', 'خواندن فایل ممکن نشد: ' . basename( $path ) );
		}
		$params['response'] = 'binary';

		$boundary = 'tkn' . wp_generate_password( 24, false );
		$body     = '';
		foreach ( $params as $k => $v ) {
			if ( '' === $v || null === $v || false === $v ) {
				continue;
			}
			$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n" . ( true === $v ? '1' : $v ) . "\r\n";
		}
		$type  = wp_check_filetype( $path );
		$mime  = $type['type'] ? $type['type'] : 'application/octet-stream';
		$name  = str_replace( '"', '', basename( $path ) );
		$body .= "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"$name\"\r\nContent-Type: $mime\r\n\r\n" . $bytes . "\r\n--$boundary--\r\n";

		$res = wp_remote_post(
			self::url( 'shrink' ),
			array(
				'headers' => self::headers() + array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
				'body'    => $body,
				'timeout' => 90,
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return self::error_from( $res );
		}
		$out = wp_remote_retrieve_body( $res );
		return array(
			'body'   => $out,
			'type'   => (string) wp_remote_retrieve_header( $res, 'x-tinykon-output-type' ),
			'in'     => (int) wp_remote_retrieve_header( $res, 'x-tinykon-input-size' ),
			'out'    => strlen( $out ),
			'width'  => (int) wp_remote_retrieve_header( $res, 'x-tinykon-output-width' ),
			'height' => (int) wp_remote_retrieve_header( $res, 'x-tinykon-output-height' ),
			'usage'   => (string) wp_remote_retrieve_header( $res, 'x-tinykon-usage' ),
			'billing' => (string) wp_remote_retrieve_header( $res, 'x-tinykon-billing' ),
			'cost'    => self::track( (int) wp_remote_retrieve_header( $res, 'x-tinykon-cost' ) ),
		);
	}
}
