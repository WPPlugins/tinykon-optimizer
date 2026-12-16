<?php
/**
 * Optimizes one attachment (original + every generated size), with backup / restore.
 *
 * Attachment state lives in post meta `_tinykon`:
 *   status  done|error
 *   level, time, in, out, backup (bool), error
 *   sizes   [ size => [in, out, file] ]
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Optimizer {

	const META      = '_tinykon';
	const STATS     = 'tinykon_optimizer_stats';
	const ASYNC     = 'tinykon_opt_async';
	const PROBE = 'tinykon-probe.txt';

	const MIME_LIST = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/** Errors that make every further request pointless (bulk stops on these). */
	const FATAL = array( 'no_key', 'unauthorized', 'quota_exceeded', 'payment_required', 'http', 'rest_no_route' );

	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 999, 3 );
		add_action( self::ASYNC, array( __CLASS__, 'run_async' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'delete_backups' ), 5 );
	}

	/* ------------------------------------------------------------------ */
	/* Hooks                                                               */
	/* ------------------------------------------------------------------ */

	public static function on_upload( $meta, $id, $context = 'create' ) {
		if ( 'create' === $context && TinyKon_Opt_Settings::get( 'auto' ) && TinyKon_Opt_Settings::get( 'api_key' ) && self::is_supported( $id ) ) {
			// Background: keeps the upload request fast.
			wp_schedule_single_event( time(), self::ASYNC, array( (int) $id ) );
		}
		return $meta;
	}

	public static function run_async( $id ) {
		self::optimize( (int) $id );
	}

	public static function is_supported( $id ) {
		return in_array( get_post_mime_type( $id ), self::MIME_LIST, true );
	}

	public static function state( $id ) {
		$s = get_post_meta( $id, self::META, true );
		return is_array( $s ) ? $s : array();
	}

	/* ------------------------------------------------------------------ */
	/* Files & backups                                                     */
	/* ------------------------------------------------------------------ */

	/** size name => absolute path, unique paths only. */
	public static function files( $id, $meta = null, $respect_skip = true ) {
		$meta = null === $meta ? wp_get_attachment_metadata( $id ) : $meta;
		$main = get_attached_file( $id );
		if ( ! $main || ! file_exists( $main ) ) {
			return array();
		}
		$list = array( 'full' => $main );
		$dir  = dirname( $main );
		$skip = $respect_skip ? (array) TinyKon_Opt_Settings::get( 'skip_sizes' ) : array();
		foreach ( ( is_array( $meta ) && ! empty( $meta['sizes'] ) ? $meta['sizes'] : array() ) as $name => $s ) {
			if ( empty( $s['file'] ) || in_array( $name, $skip, true ) ) {
				continue;
			}
			$p = $dir . '/' . $s['file'];
			if ( file_exists( $p ) && ! in_array( $p, $list, true ) ) {
				$list[ $name ] = $p;
			}
		}
		return $list;
	}

	/**
	 * Private folder for originals: uploads/tinykon-optimizer/backup-<random>/.
	 * The random part is generated once per site and kept in an option, so backup URLs
	 * cannot be guessed even where the server ignores the deny rules below.
	 */
	public static function backup_root() {
		$key = get_option( 'tinykon_opt_backup_key' );
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9]{24}$/', $key ) ) {
			$key = strtolower( wp_generate_password( 24, false, false ) );
			update_option( 'tinykon_opt_backup_key', $key, false );
		}
		$up = wp_upload_dir( null, false );
		return trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'tinykon-optimizer/backup-' . $key;
	}

	/** Folder used by versions before 3.6.1 (read-only fallback for restore / cleanup). */
	protected static function legacy_backup_root() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'tinykon-backup';
	}

	/** Path of $file relative to the uploads folder. */
	protected static function uploads_rel( $file ) {
		$up   = wp_upload_dir( null, false );
		$base = trailingslashit( wp_normalize_path( $up['basedir'] ) );
		$file = wp_normalize_path( $file );
		return 0 === strpos( $file, $base ) ? substr( $file, strlen( $base ) ) : ltrim( $file, '/' );
	}

	public static function backup_path( $file ) {
		return self::backup_root() . '/' . self::uploads_rel( $file );
	}

	/** Existing backup of $file (current or legacy location), or ''. */
	public static function find_backup( $file ) {
		$rel = self::uploads_rel( $file );
		foreach ( array( self::backup_root(), self::legacy_backup_root() ) as $root ) {
			if ( file_exists( $root . '/' . $rel ) ) {
				return $root . '/' . $rel;
			}
		}
		return '';
	}

	/**
	 * Create uploads/tinykon-optimizer/<$sub>/ (and its parent) with deny rules for Apache / LiteSpeed
	 * and an index.php against directory listing. Returns the folder path, or '' when not writable.
	 */
	protected static function private_dir( $sub ) {
		$up     = wp_upload_dir( null, false );
		$parent = trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'tinykon-optimizer';
		$dir    = $parent . '/' . $sub;
		foreach ( array( $parent, $dir ) as $d ) {
			if ( ! is_dir( $d ) ) {
				wp_mkdir_p( $d );
			}
			if ( is_dir( $d ) && ! file_exists( $d . '/.htaccess' ) ) {
				file_put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			if ( is_dir( $d ) && ! file_exists( $d . '/index.php' ) ) {
				file_put_contents( $d . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return is_dir( $dir ) && wp_is_writable( $dir ) ? $dir : '';
	}

	protected static function ensure_backup_root() {
		$dir = self::private_dir( basename( self::backup_root() ) );
		if ( '' !== $dir && ! file_exists( $dir . '/' . self::PROBE ) ) {
			// Harmless marker used by backups_exposed() to test whether this folder is reachable over HTTP.
			file_put_contents( $dir . '/' . self::PROBE, 'tinykon' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return '' !== $dir;
	}

	/**
	 * Does the web server serve files from the backup folder (e.g. Nginx, which ignores .htaccess)?
	 * Checked at most once a day; the settings page shows how to block it when true.
	 */
	public static function backups_exposed( $refresh = false ) {
		$cached = get_transient( 'tinykon_opt_backup_exposed' );
		if ( ! $refresh && false !== $cached ) {
			return 'yes' === $cached;
		}
		$file = self::backup_root() . '/' . self::PROBE;
		if ( ! file_exists( $file ) ) {
			return false; // nothing backed up yet.
		}
		$up      = wp_upload_dir( null, false );
		$url     = str_replace( wp_normalize_path( $up['basedir'] ), $up['baseurl'], wp_normalize_path( $file ) );
		$res     = wp_remote_get( $url, array( 'timeout' => 5, 'redirection' => 0 ) );
		$exposed = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) && 'tinykon' === trim( wp_remote_retrieve_body( $res ) );
		set_transient( 'tinykon_opt_backup_exposed', $exposed ? 'yes' : 'no', DAY_IN_SECONDS );
		return $exposed;
	}

	/**
	 * Work file for a download/restore: uploads/tinykon-optimizer/tmp-<random>/<random>.tmp.
	 * Old leftovers (crash, timeout) are removed on the way. Returns '' when the folder is not writable.
	 */
	protected static function tmp_path() {
		$dir = self::private_dir( 'tmp-' . substr( basename( self::backup_root() ), 7 ) );
		if ( '' === $dir ) {
			return '';
		}
		foreach ( (array) glob( $dir . '/*.tmp' ) as $old ) {
			if ( $old && filemtime( $old ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $old );
			}
		}
		return $dir . '/' . strtolower( wp_generate_password( 16, false, false ) ) . '.tmp';
	}

	/** Move a finished work file over $dest (rename when possible, otherwise copy). */
	protected static function move_into_place( $tmp, $dest ) {
		if ( @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			return true;
		}
		$ok = copy( $tmp, $dest ) && filesize( $dest ) === filesize( $tmp );
		wp_delete_file( $tmp );
		return $ok;
	}

	protected static function backup_file( $file ) {
		if ( '' !== self::find_backup( $file ) ) {
			return true; // never overwrite the true original.
		}
		if ( ! self::ensure_backup_root() ) {
			return false;
		}
		$dest = self::backup_path( $file );
		wp_mkdir_p( dirname( $dest ) );
		if ( ! copy( $file, $dest ) ) {
			return false;
		}
		clearstatcache( true, $dest );
		if ( filesize( $dest ) !== filesize( $file ) ) {
			wp_delete_file( $dest );
			return false;
		}
		return true;
	}

	/** Attachment deleted: remove backups, side files (.webp) and the old-format originals. */
	public static function delete_backups( $id ) {
		$state = self::state( $id );
		if ( empty( $state['sizes'] ) ) {
			return;
		}
		foreach ( $state['sizes'] as $s ) {
			$paths = array();
			foreach ( array( 'file', 'orig' ) as $k ) {
				if ( ! empty( $s[ $k ] ) ) {
					$paths[] = self::find_backup( self::abs( $s[ $k ] ) );
				}
			}
			if ( ! empty( $s['alt'] ) ) {
				$paths[] = self::abs( $s['alt'] );
			}
			if ( ! empty( $s['converted'] ) && ! empty( $s['orig'] ) ) {
				$paths[] = self::abs( $s['orig'] );
			}
			foreach ( array_unique( array_filter( $paths ) ) as $p ) {
				if ( file_exists( $p ) ) {
					wp_delete_file( $p );
				}
			}
		}
	}

	/** Paths are stored relative to uploads so a site move keeps working. */
	public static function rel( $file ) {
		$up   = wp_upload_dir( null, false );
		$base = trailingslashit( wp_normalize_path( $up['basedir'] ) );
		$file = wp_normalize_path( $file );
		return 0 === strpos( $file, $base ) ? substr( $file, strlen( $base ) ) : $file;
	}

	public static function abs( $rel ) {
		if ( '' === $rel || '/' === $rel[0] || preg_match( '#^[A-Za-z]:[\\\\/]#', $rel ) ) {
			return $rel;
		}
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . $rel;
	}

	/* ------------------------------------------------------------------ */
	/* Optimize                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error state array on success.
	 */
	public static function optimize( $id, $force = false ) {
		$id = (int) $id;
		if ( ! self::is_supported( $id ) ) {
			return new WP_Error( 'not_supported', 'این فایل تصویر پشتیبانی‌شده نیست.' );
		}
		$state = self::state( $id );
		if ( ! $force && 'done' === ( $state['status'] ?? '' ) ) {
			return $state + array( 'skipped' => true );
		}

		$lock = 'tinykon_lock_' . $id;
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'locked', 'این تصویر هم‌اکنون در حال پردازش است.' );
		}
		set_transient( $lock, 1, 180 );

		// Re-optimizing: start from the untouched originals when we have them.
		if ( $force && ! empty( $state['backup'] ) ) {
			self::restore( $id );
			$state = array();
		}

		$result = self::do_optimize( $id, $state );
		delete_transient( $lock );
		return $result;
	}

	protected static function is_fatal( WP_Error $e ) {
		return in_array( $e->get_error_code(), self::FATAL, true ) || 0 === strpos( $e->get_error_code(), 'http' );
	}

	/** off | alongside | replace — never convert a file into its own format. */
	public static function convert_mode( $id = 0 ) {
		$mode = (string) TinyKon_Opt_Settings::get( 'convert_mode' );
		if ( ! in_array( $mode, array( 'alongside', 'replace' ), true ) ) {
			return 'off';
		}
		if ( $id && get_post_mime_type( $id ) === self::target_mime() ) {
			return 'off';
		}
		return $mode;
	}

	public static function target_format() {
		return 'avif' === TinyKon_Opt_Settings::get( 'convert_format' ) ? 'avif' : 'webp';
	}

	public static function target_mime() {
		return 'image/' . self::target_format();
	}

	protected static function do_optimize( $id, array $prev ) {
		@set_time_limit( 300 ); // phpcs:ignore
		TinyKon_Opt_Client::$spent = 0;
		$o     = TinyKon_Opt_Settings::get();
		$meta  = wp_get_attachment_metadata( $id );
		$files = self::files( $id, $meta );
		if ( ! $files ) {
			return new WP_Error( 'missing', 'فایل تصویر روی دیسک پیدا نشد.' );
		}
		$mime   = get_post_mime_type( $id );
		$mode   = self::convert_mode( $id );
		$fmt    = self::target_format();
		$tmime  = self::target_mime();
		$sizes  = array();
		$errors = array();
		$backup = (bool) $o['backup'];
		$run    = array(
			'mode'     => $mode,
			'format'   => 'off' === $mode ? '' : $fmt,
			'old_mime' => $mime,
		);

		foreach ( $files as $name => $path ) {
			$in = (int) filesize( $path );

			$params = array(
				'level'         => $o['level'],
				'keep_metadata' => $o['keep_metadata'] ? 'true' : '',
			);
			if ( 'full' === $name && $o['resize'] ) {
				$params['max_width']  = (int) $o['max_width'];
				$params['max_height'] = (int) $o['max_height'];
			}
			$params = apply_filters( 'tinykon_opt_params', $params, $id, $name, $path );

			if ( $backup && ! self::backup_file( $path ) ) {
				$errors[ $name ] = 'ساخت پشتیبان ممکن نشد';
				continue;
			}

			/* --- Replace mode: the attachment moves to the new format. --- */
			if ( 'replace' === $mode ) {
				$res = TinyKon_Opt_Client::shrink( $path, $params + array( 'convert' => $fmt ) );
				if ( is_wp_error( $res ) ) {
					if ( self::is_fatal( $res ) ) {
						$meta = self::apply_replace( $id, $meta, $sizes, $run );
						self::save_state( $id, $prev, $sizes, $errors, $backup, $o['level'], $meta, $run );
						return $res;
					}
					$errors[ $name ] = $res->get_error_message();
					continue;
				}
				$new = self::converted_path( $path, $fmt );
				$out = self::write_file( $new, $res['body'], $tmime );
				if ( is_wp_error( $out ) ) {
					$errors[ $name ] = $out->get_error_message();
					continue;
				}
				$sizes[ $name ] = array(
					'in'        => $in,
					'out'       => $out,
					'file'      => self::rel( $new ),
					'orig'      => self::rel( $path ),
					'converted' => $fmt,
					'width'     => $res['width'],
					'height'    => $res['height'],
				);
				continue;
			}

			/* --- Alongside mode: build photo.jpg.webp from the untouched source first. --- */
			$alt = null;
			if ( 'alongside' === $mode ) {
				$alt = TinyKon_Opt_Client::shrink( $path, $params + array( 'convert' => $fmt ) );
				if ( is_wp_error( $alt ) ) {
					if ( self::is_fatal( $alt ) ) {
						self::save_state( $id, $prev, $sizes, $errors, $backup, $o['level'], $meta, $run );
						return $alt;
					}
					$errors[ $name . ':' . $fmt ] = $alt->get_error_message();
					$alt = null;
				}
			}

			/* --- Compress in place. --- */
			$res = TinyKon_Opt_Client::shrink( $path, $params );
			if ( is_wp_error( $res ) ) {
				if ( self::is_fatal( $res ) ) {
					self::save_state( $id, $prev, $sizes, $errors, $backup, $o['level'], $meta, $run );
					return $res;
				}
				$errors[ $name ] = $res->get_error_message();
				continue;
			}

			$written = self::write_result( $id, $name, $path, $res, $in );
			if ( is_wp_error( $written ) ) {
				$errors[ $name ] = $written->get_error_message();
				continue;
			}

			if ( $alt ) {
				$alt_path = $path . '.' . $fmt;
				// Only a side file this plugin created earlier for the same image may be replaced or removed.
				$ours = ! empty( $prev['sizes'][ $name ]['alt'] ) && self::rel( $alt_path ) === $prev['sizes'][ $name ]['alt'] ? $alt_path : '';
				if ( $alt['out'] < $written['out'] ) {
					$alt_size = self::write_file( $alt_path, $alt['body'], $tmime, $ours );
					if ( is_wp_error( $alt_size ) ) {
						$errors[ $name . ':' . $fmt ] = $alt_size->get_error_message();
					} else {
						$written['alt']      = self::rel( $alt_path );
						$written['alt_size'] = $alt_size;
					}
				} elseif ( $ours && file_exists( $ours ) ) {
					wp_delete_file( $ours );
				}
			}

			$sizes[ $name ] = $written;

			if ( 'full' === $name && ! empty( $written['resized'] ) && is_array( $meta ) ) {
				$meta['width']  = $res['width'];
				$meta['height'] = $res['height'];
			}
		}

		if ( 'replace' === $mode ) {
			$meta = self::apply_replace( $id, $meta, $sizes, $run );
		}
		return self::save_state( $id, $prev, $sizes, $errors, $backup, $o['level'], $meta, $run );
	}

	/** Write bytes to $dest after checking they decode as $mime. Returns size. */
	protected static function write_file( $dest, $body, $mime, $may_replace = '' ) {
		if ( file_exists( $dest ) && wp_normalize_path( $dest ) !== wp_normalize_path( $may_replace ) ) {
			return new WP_Error( 'exists', 'فایلی با همین نام از قبل وجود دارد؛ دست نخورد.' );
		}
		$tmp = self::tmp_path();
		if ( '' === $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'write', 'نوشتن فایل ممکن نشد (دسترسی پوشه uploads را بررسی کنید).' );
		}
		$info = @getimagesize( $tmp ); // phpcs:ignore
		if ( ! $info || $info['mime'] !== $mime ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'invalid', 'پاسخ سرور تصویر معتبری نبود.' );
		}
		if ( ! self::move_into_place( $tmp, $dest ) ) {
			return new WP_Error( 'write', 'ذخیره فایل ممکن نشد.' );
		}
		@chmod( $dest, 0644 ); // phpcs:ignore
		clearstatcache( true, $dest );
		return (int) filesize( $dest );
	}

	/** photo-300x200.jpg → photo-300x200.webp (unique). */
	protected static function converted_path( $path, $fmt ) {
		$dir  = dirname( $path );
		$name = pathinfo( $path, PATHINFO_FILENAME ) . '.' . $fmt;
		if ( file_exists( $dir . '/' . $name ) ) {
			$name = wp_unique_filename( $dir, $name );
		}
		return $dir . '/' . $name;
	}

	/**
	 * Validate + write one compression result in place.
	 *
	 * @return array{in:int,out:int,file:string}|WP_Error
	 */
	protected static function write_result( $id, $name, $path, array $res, $in ) {
		$expected = wp_check_filetype( $path )['type'];
		$tmp      = self::tmp_path();
		if ( '' === $tmp || false === file_put_contents( $tmp, $res['body'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new WP_Error( 'write', 'نوشتن فایل ممکن نشد (دسترسی پوشه uploads را بررسی کنید).' );
		}
		$info = @getimagesize( $tmp ); // phpcs:ignore
		if ( ! $info || ( $expected && $info['mime'] !== $expected ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'invalid', 'پاسخ سرور تصویر معتبری نبود.' );
		}
		$meta    = wp_get_attachment_metadata( $id );
		$resized = 'full' === $name && ! empty( $meta['width'] ) && (int) $info[0] !== (int) $meta['width'];

		if ( $res['out'] < $in || $resized ) {
			$perms = fileperms( $path ) & 0777;
			if ( ! self::move_into_place( $tmp, $path ) ) {
				return new WP_Error( 'write', 'جایگزینی فایل ممکن نشد.' );
			}
			@chmod( $path, $perms ?: 0644 ); // phpcs:ignore
			clearstatcache( true, $path );
			$out = (int) filesize( $path );
		} else {
			wp_delete_file( $tmp );
			$out = $in;
		}

		return array(
			'in'      => $in,
			'out'     => $out,
			'file'    => self::rel( $path ),
			'orig'    => self::rel( $path ),
			'resized' => $resized,
		);
	}

	/** URL path (no host) of a file under uploads — matches absolute and relative links. */
	protected static function url_path( $rel ) {
		$up   = wp_upload_dir( null, false );
		$base = (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH );
		return untrailingslashit( $base ) . '/' . ltrim( $rel, '/' );
	}

	/**
	 * Point the attachment at the converted files and rewrite links in content.
	 */
	protected static function apply_replace( $id, $meta, array $sizes, array &$run ) {
		global $wpdb;
		if ( ! $sizes || ! is_array( $meta ) ) {
			return $meta;
		}
		$map  = array();
		$tmime = self::target_mime();
		foreach ( $sizes as $name => $s ) {
			if ( empty( $s['converted'] ) ) {
				continue;
			}
			$map[ self::url_path( $s['orig'] ) ] = self::url_path( $s['file'] );
			if ( 'full' === $name ) {
				update_attached_file( $id, self::abs( $s['file'] ) );
				$meta['file']     = $s['file'];
				$meta['filesize'] = $s['out'];
				if ( $s['width'] ) {
					$meta['width']  = $s['width'];
					$meta['height'] = $s['height'];
				}
			} elseif ( isset( $meta['sizes'][ $name ] ) ) {
				$meta['sizes'][ $name ]['file']      = wp_basename( $s['file'] );
				$meta['sizes'][ $name ]['mime-type'] = $tmime;
				$meta['sizes'][ $name ]['filesize']  = $s['out'];
			}
		}
		if ( isset( $sizes['full'] ) && ! empty( $sizes['full']['converted'] ) ) {
			$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $tmime ), array( 'ID' => $id ) ); // phpcs:ignore
			clean_post_cache( $id );
		}
		$run['map']      = $map;
		$run['replaced'] = self::replace_urls( $map );

		if ( TinyKon_Opt_Settings::get( 'delete_old' ) ) {
			foreach ( $sizes as $s ) {
				if ( ! empty( $s['converted'] ) && $s['orig'] !== $s['file'] ) {
					wp_delete_file( self::abs( $s['orig'] ) );
				}
			}
			$run['deleted_old'] = true;
		}
		return $meta;
	}

	/** Replace URL paths in post content (+ Elementor JSON). Returns number of rows changed. */
	public static function replace_urls( array $map ) {
		global $wpdb;
		$changed = 0;
		$ids     = array();
		// Longest first so a full-size path never clobbers a longer thumbnail path.
		uksort(
			$map,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $map as $old => $new ) {
			if ( $old === $new || '' === $old ) {
				continue;
			}
			$like = '%' . $wpdb->esc_like( $old ) . '%';
			$ids  = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_content LIKE %s", $like ) ) ); // phpcs:ignore
			$changed += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s", $old, $new, $like ) ); // phpcs:ignore

			$jo = str_replace( '/', '\\/', $old );
			$jn = str_replace( '/', '\\/', $new );
			$changed += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = REPLACE(meta_value, %s, %s) WHERE meta_key = '_elementor_data' AND meta_value LIKE %s", $jo, $jn, '%' . $wpdb->esc_like( $jo ) . '%' ) ); // phpcs:ignore
		}
		foreach ( array_unique( $ids ) as $pid ) {
			clean_post_cache( (int) $pid );
		}
		if ( $changed ) {
			delete_post_meta_by_key( '_elementor_css' ); // Elementor rebuilds its CSS cache.
			do_action( 'tinykon_opt_urls_replaced', $map );
		}
		return $changed;
	}

	protected static function save_state( $id, array $prev, array $sizes, array $errors, $backup, $level, $meta, array $run = array() ) {
		// Keep sizes done in an earlier partial run.
		$all = array_merge( isset( $prev['sizes'] ) ? (array) $prev['sizes'] : array(), $sizes );

		if ( is_array( $meta ) ) {
			foreach ( $sizes as $name => $s ) {
				if ( 'full' === $name ) {
					$meta['filesize'] = $s['out'];
				} elseif ( isset( $meta['sizes'][ $name ] ) ) {
					$meta['sizes'][ $name ]['filesize'] = $s['out'];
				}
			}
			wp_update_attachment_metadata( $id, $meta );
		}

		$in  = 0;
		$out = 0;
		$alt = 0;
		foreach ( $all as $s ) {
			$in  += (int) $s['in'];
			$out += (int) $s['out'];
			$alt += ! empty( $s['alt'] ) ? 1 : 0;
		}
		$map = array_merge( (array) ( $prev['map'] ?? array() ), (array) ( $run['map'] ?? array() ) );
		$state = array(
			'status'      => $all ? 'done' : 'error',
			'level'       => $level,
			'time'        => time(),
			'in'          => $in,
			'out'         => $out,
			'backup'      => $backup || ! empty( $prev['backup'] ),
			'sizes'       => $all,
			'errors'      => $errors,
			'mode'        => $run['mode'] ?? ( $prev['mode'] ?? 'off' ),
			'format'      => $run['format'] ?? ( $prev['format'] ?? '' ),
			'old_mime'    => $prev['old_mime'] ?? ( $run['old_mime'] ?? '' ),
			'alt_count'   => $alt,
			'cost'        => (int) ( $prev['cost'] ?? 0 ) + TinyKon_Opt_Client::$spent,
			'map'         => $map,
			'deleted_old' => ! empty( $run['deleted_old'] ) || ! empty( $prev['deleted_old'] ),
			'version'     => TINYKON_OPTIMIZER_VERSION,
		);
		$state = apply_filters( 'tinykon_opt_state', $state, $id, $prev );
		self::stats_apply( $prev, -1 );
		update_post_meta( $id, self::META, $state );
		self::stats_apply( $state, 1 );
		if ( TinyKon_Opt_Client::$spent > 0 ) {
			$st         = self::stats();
			$st['cost'] = (int) $st['cost'] + TinyKon_Opt_Client::$spent;
			update_option( self::STATS, $st, false );
		}
		return $state;
	}

	/* ------------------------------------------------------------------ */
	/* Restore                                                             */
	/* ------------------------------------------------------------------ */

	public static function restore( $id ) {
		$state = self::state( $id );
		if ( empty( $state['sizes'] ) ) {
			return new WP_Error( 'nothing', 'این تصویر بهینه نشده است.' );
		}
		$replaced = 'replace' === ( $state['mode'] ?? '' );
		if ( empty( $state['backup'] ) && ( ! $replaced || ! empty( $state['deleted_old'] ) ) ) {
			return new WP_Error( 'no_backup', 'برای این تصویر پشتیبانی وجود ندارد.' );
		}
		$meta = wp_get_attachment_metadata( $id );

		// 1) Put every original back first. Nothing is deleted until all copies succeeded,
		//    so a failure (full disk, permissions) never loses an original.
		$plan = array();
		foreach ( $state['sizes'] as $name => $s ) {
			$orig   = self::abs( $s['orig'] ?? $s['file'] );
			$plan[ $name ] = array( $orig, self::find_backup( $orig ) );
			if ( '' !== $plan[ $name ][1] && ( ! is_readable( $plan[ $name ][1] ) || ! wp_is_writable( dirname( $orig ) ) ) ) {
				return new WP_Error( 'restore_failed', 'برگرداندن نسخه اصلی ممکن نشد (دسترسی نوشتن پوشه uploads را بررسی کنید). پشتیبان‌ها سالم مانده‌اند؛ دوباره امتحان کنید.' );
			}
		}
		foreach ( $plan as $name => list( $orig, $backup ) ) {
			if ( '' === $backup ) {
				continue;
			}
			$tmp = self::tmp_path();
			if ( '' === $tmp || ! copy( $backup, $tmp ) || filesize( $tmp ) !== filesize( $backup ) || ! self::move_into_place( $tmp, $orig ) ) {
				if ( '' !== $tmp && file_exists( $tmp ) ) {
					wp_delete_file( $tmp );
				}
				return new WP_Error( 'restore_failed', 'برگرداندن نسخه اصلی ممکن نشد (دسترسی نوشتن پوشه uploads را بررسی کنید). پشتیبان‌ها سالم مانده‌اند؛ دوباره امتحان کنید.' );
			}
			clearstatcache( true, $orig );
		}

		// 2) All originals are back: now clean up and update the attachment.
		do_action( 'tinykon_opt_before_restore', $id, $state );

		if ( $replaced && ! empty( $state['map'] ) ) {
			self::replace_urls( array_flip( $state['map'] ) );
		}

		foreach ( $state['sizes'] as $name => $s ) {
			list( $orig, $backup ) = $plan[ $name ];

			// Converted / side files go away.
			if ( ! empty( $s['converted'] ) && $s['file'] !== ( $s['orig'] ?? '' ) ) {
				wp_delete_file( self::abs( $s['file'] ) );
			}
			if ( ! empty( $s['alt'] ) ) {
				wp_delete_file( self::abs( $s['alt'] ) );
			}
			if ( '' !== $backup ) {
				wp_delete_file( $backup );
			}
			if ( ! file_exists( $orig ) ) {
				continue;
			}
			clearstatcache( true, $orig );

			if ( 'full' === $name && is_array( $meta ) ) {
				if ( ! empty( $s['converted'] ) ) {
					update_attached_file( $id, $orig );
					$meta['file'] = self::rel( $orig );
				}
				$info = @getimagesize( $orig ); // phpcs:ignore
				if ( $info ) {
					$meta['width']  = $info[0];
					$meta['height'] = $info[1];
				}
				$meta['filesize'] = filesize( $orig );
			} elseif ( isset( $meta['sizes'][ $name ] ) ) {
				if ( ! empty( $s['converted'] ) ) {
					$meta['sizes'][ $name ]['file']      = wp_basename( $orig );
					$meta['sizes'][ $name ]['mime-type'] = $state['old_mime'] ?: wp_check_filetype( $orig )['type'];
				}
				$meta['sizes'][ $name ]['filesize'] = filesize( $orig );
			}
		}

		if ( $replaced && ! empty( $state['old_mime'] ) ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_mime_type' => $state['old_mime'] ), array( 'ID' => $id ) ); // phpcs:ignore
			clean_post_cache( $id );
		}

		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( $id, $meta );
		}
		self::stats_apply( $state, -1 );
		delete_post_meta( $id, self::META );
		do_action( 'tinykon_opt_after_restore', $id, $state );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Stats                                                               */
	/* ------------------------------------------------------------------ */

	protected static function stats_apply( $state, $sign ) {
		if ( empty( $state['sizes'] ) ) {
			return;
		}
		$st = self::stats();
		$st['images'] = max( 0, $st['images'] + $sign );
		$st['in']     = max( 0, $st['in'] + $sign * (int) $state['in'] );
		$st['out']    = max( 0, $st['out'] + $sign * (int) $state['out'] );
		update_option( self::STATS, $st, false );
	}

	public static function stats() {
		$st = get_option( self::STATS );
		if ( ! is_array( $st ) ) {
			$st = self::recount();
		}
		return wp_parse_args( $st, array( 'images' => 0, 'in' => 0, 'out' => 0, 'cost' => 0 ) );
	}

	public static function recount() {
		global $wpdb;
		$st   = array( 'images' => 0, 'in' => 0, 'out' => 0 );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ); // phpcs:ignore
		foreach ( $rows as $raw ) {
			$s = maybe_unserialize( $raw );
			if ( is_array( $s ) && ! empty( $s['sizes'] ) ) {
				$st['images']++;
				$st['in']  += (int) $s['in'];
				$st['out'] += (int) $s['out'];
			}
		}
		update_option( self::STATS, $st, false );
		return $st;
	}

	/** Attachment IDs still to do (or all, when $all). */
	public static function pending_ids( $all = false, $limit = 5000, $author = 0 ) {
		global $wpdb;
		$mimes = "'" . implode( "','", array_map( 'esc_sql', self::MIME_LIST ) ) . "'";
		$by    = $author ? $wpdb->prepare( ' AND p.post_author = %d', $author ) : '';
		if ( $all ) {
			$sql = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type IN ($mimes){$by} ORDER BY p.ID DESC LIMIT %d";
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $limit ) ) ); // phpcs:ignore
		}
		$sql = "SELECT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_mime_type IN ($mimes){$by}
			AND ( m.meta_value IS NULL OR m.meta_value NOT LIKE %s )
			ORDER BY p.ID DESC LIMIT %d";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, self::META, '%s:6:"status";s:4:"done"%', $limit ) ) ); // phpcs:ignore
	}

	public static function count_images() {
		global $wpdb;
		$mimes = "'" . implode( "','", array_map( 'esc_sql', self::MIME_LIST ) ) . "'";
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN ($mimes)" ); // phpcs:ignore
	}
}
