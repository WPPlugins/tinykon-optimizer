<?php
/**
 * Delivers photo.jpg.webp / photo.jpg.avif side files to browsers that accept them.
 *
 *  - htaccess: rewrite rules in uploads/.htaccess (Apache / LiteSpeed). Same URL, Vary: Accept.
 *  - picture:  wraps <img> in <picture><source type="image/webp" …> (any server, e.g. Nginx).
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Serve {

	const MARKER = 'TinyKon';

	public static function init() {
		add_action( 'update_option_' . TinyKon_Opt_Settings::OPTION, array( __CLASS__, 'sync' ) );
		add_action( 'add_option_' . TinyKon_Opt_Settings::OPTION, array( __CLASS__, 'sync' ) );

		if ( ! is_admin() && 'alongside' === TinyKon_Opt_Settings::get( 'convert_mode' ) && 'picture' === self::method() ) {
			add_filter( 'wp_content_img_tag', array( __CLASS__, 'picture' ), 20 );
			add_filter( 'post_thumbnail_html', array( __CLASS__, 'picture' ), 20 );
			add_filter( 'wp_get_attachment_image', array( __CLASS__, 'picture' ), 20 );
		}
	}

	public static function server_supports_htaccess() {
		global $is_apache; // true for Apache and LiteSpeed.
		return (bool) $is_apache;
	}

	public static function method() {
		$m = TinyKon_Opt_Settings::get( 'serve_method' );
		if ( 'auto' === $m ) {
			return self::server_supports_htaccess() ? 'htaccess' : 'picture';
		}
		return $m;
	}

	public static function htaccess_path() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . '.htaccess';
	}

	public static function rules() {
		return array(
			'<IfModule mod_mime.c>',
			'  AddType image/webp .webp',
			'  AddType image/avif .avif',
			'</IfModule>',
			'<IfModule mod_rewrite.c>',
			'  RewriteEngine On',
			'  RewriteCond %{HTTP_ACCEPT} image/avif',
			'  RewriteCond %{REQUEST_FILENAME}.avif -f',
			'  RewriteRule ^(.+\.(?:jpe?g|png|gif))$ $1.avif [NC,T=image/avif,E=tkn_alt:1,L]',
			'  RewriteCond %{HTTP_ACCEPT} image/webp',
			'  RewriteCond %{REQUEST_FILENAME}.webp -f',
			'  RewriteRule ^(.+\.(?:jpe?g|png|gif))$ $1.webp [NC,T=image/webp,E=tkn_alt:1,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'  <FilesMatch "\.(?i:jpe?g|png|gif|webp|avif)$">',
			'    Header append Vary Accept',
			'  </FilesMatch>',
			'</IfModule>',
		);
	}

	/** Write or remove the uploads/.htaccess block to match current settings. */
	public static function sync() {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		$want = 'alongside' === TinyKon_Opt_Settings::get( 'convert_mode' ) && 'htaccess' === self::method();
		$file = self::htaccess_path();
		if ( ! $want && ! file_exists( $file ) ) {
			return true;
		}
		if ( ! file_exists( $file ) ) {
			wp_mkdir_p( dirname( $file ) );
			@touch( $file ); // phpcs:ignore
		}
		if ( ! wp_is_writable( $file ) ) {
			return false;
		}
		return insert_with_markers( $file, self::MARKER, $want ? self::rules() : array() );
	}

	public static function remove() {
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		if ( file_exists( self::htaccess_path() ) ) {
			insert_with_markers( self::htaccess_path(), self::MARKER, array() );
		}
	}

	/* ------------------------------------------------------------------ */
	/* <picture>                                                           */
	/* ------------------------------------------------------------------ */

	protected static function alt_url( $url, $ext ) {
		static $base = null;
		if ( null === $base ) {
			$up   = wp_upload_dir( null, false );
			$base = array(
				'path' => trailingslashit( $up['basedir'] ),
				'url'  => (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ),
			);
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$prefix = trailingslashit( $base['url'] );
		if ( '' === $path || 0 !== strpos( $path, $prefix ) ) {
			return '';
		}
		$file = $base['path'] . rawurldecode( substr( $path, strlen( $prefix ) ) );
		return file_exists( $file . '.' . $ext ) ? $url . '.' . $ext : '';
	}

	protected static function attr( $tag, $name ) {
		return preg_match( '/\s' . $name . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ? html_entity_decode( $m[2] ) : '';
	}

	public static function picture( $html ) {
		if ( ! is_string( $html ) || false !== stripos( $html, '<picture' ) || ! preg_match( '/<img\s[^>]*>/i', $html, $m ) ) {
			return $html;
		}
		$img    = $m[0];
		$ext    = TinyKon_Opt_Optimizer::target_format();
		$srcset = self::attr( $img, 'srcset' );
		$sizes  = self::attr( $img, 'sizes' );
		$out    = array();

		if ( $srcset ) {
			foreach ( explode( ',', $srcset ) as $cand ) {
				$parts = preg_split( '/\s+/', trim( $cand ), 2 );
				$alt   = self::alt_url( $parts[0], $ext );
				if ( $alt ) {
					$out[] = $alt . ( isset( $parts[1] ) ? ' ' . $parts[1] : '' );
				}
			}
		} else {
			$alt = self::alt_url( self::attr( $img, 'src' ), $ext );
			if ( $alt ) {
				$out[] = $alt;
			}
		}
		if ( ! $out ) {
			return $html;
		}
		$source = '<source type="image/' . esc_attr( $ext ) . '" srcset="' . esc_attr( implode( ', ', $out ) ) . '"' . ( $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : '' ) . '>';
		return str_replace( $img, '<picture class="tinykon-picture">' . $source . $img . '</picture>', $html );
	}
}
