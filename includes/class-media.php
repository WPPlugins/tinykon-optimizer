<?php
/**
 * Media library integration: list column, attachment details field, single-item AJAX.
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_Media {

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'field' ), 10, 2 );
		add_action( 'wp_ajax_tinykon_one', array( __CLASS__, 'ajax_one' ) );
		add_action( 'wp_ajax_tinykon_restore', array( __CLASS__, 'ajax_restore' ) );
	}

	public static function assets( $hook ) {
		wp_register_style( 'tinykon-opt-admin', TINYKON_OPTIMIZER_URL . 'assets/admin.css', array(), TINYKON_OPTIMIZER_VERSION );
		wp_register_script( 'tinykon-opt-admin', TINYKON_OPTIMIZER_URL . 'assets/admin.js', array( 'jquery' ), TINYKON_OPTIMIZER_VERSION, true );
		wp_localize_script(
			'tinykon-opt-admin',
			'TinyKonOpt',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'tinykon_admin' ),
				'topup'   => TinyKon_Opt_Client::site_url( 'dashboard/' ),
			)
		);
		if ( in_array( $hook, array( 'upload.php', 'post.php', 'media_page_tinykon-bulk', 'settings_page_tinykon-optimizer' ), true ) ) {
			wp_enqueue_style( 'tinykon-opt-admin' );
			wp_enqueue_script( 'tinykon-opt-admin' );
		}
	}

	public static function column( $cols ) {
		$cols['tinykon'] = 'تاینی‌کن';
		return $cols;
	}

	public static function column_value( $col, $id ) {
		if ( 'tinykon' === $col ) {
			echo wp_kses_post( self::status_html( $id ) );
		}
	}

	public static function field( $fields, $post ) {
		if ( TinyKon_Opt_Optimizer::is_supported( $post->ID ) ) {
			wp_enqueue_style( 'tinykon-opt-admin' );
			wp_enqueue_script( 'tinykon-opt-admin' );
			$fields['tinykon'] = array(
				'label' => 'تاینی‌کن',
				'input' => 'html',
				'html'  => self::status_html( $post->ID ),
			);
		}
		return $fields;
	}

	public static function status_html( $id ) {
		if ( ! TinyKon_Opt_Optimizer::is_supported( $id ) ) {
			return '<span class="tkno-muted">—</span>';
		}
		$s   = TinyKon_Opt_Optimizer::state( $id );
		$out = '<div class="tkno-cell" data-tkno-cell="' . (int) $id . '">';
		if ( 'done' === ( $s['status'] ?? '' ) ) {
			$saved = max( 0, $s['in'] - $s['out'] );
			$pct   = $s['in'] ? round( $saved / $s['in'] * 100, 1 ) : 0;
			$out  .= '<strong class="tkno-ok">−' . esc_html( number_format_i18n( $pct, 1 ) ) . '٪</strong> ';
			$out  .= '<span class="tkno-muted">' . esc_html( size_format( $saved, 1 ) ?: '0 B' ) . ' کمتر · ' . count( $s['sizes'] ) . ' اندازه</span>';
			if ( 'replace' === ( $s['mode'] ?? '' ) && ! empty( $s['format'] ) ) {
				$out .= '<br><span class="tkno-badge">→ ' . esc_html( strtoupper( $s['format'] ) ) . '</span>';
			} elseif ( ! empty( $s['alt_count'] ) ) {
				$out .= '<br><span class="tkno-badge">+ ' . esc_html( strtoupper( $s['format'] ) ) . ' × ' . (int) $s['alt_count'] . '</span>';
			}
			$out  .= apply_filters( 'tinykon_opt_status_extra', '', $id, $s );
			if ( ! empty( $s['errors'] ) ) {
				$out .= '<br><span class="tkno-warn" title="' . esc_attr( implode( ' | ', array_map( 'strval', $s['errors'] ) ) ) . '">' . count( $s['errors'] ) . ' اندازه با خطا</span>';
			}
			$out .= '<div class="tkno-actions"><a href="#" data-tkno-one="' . (int) $id . '" data-force="1">بهینه‌سازی دوباره</a>';
			if ( ! empty( $s['backup'] ) ) {
				$out .= ' | <a href="#" data-tkno-restore="' . (int) $id . '">بازگردانی اصل</a>';
			}
			$out .= '</div>';
		} else {
			if ( ! empty( $s['errors'] ) ) {
				$out .= '<span class="tkno-warn">' . esc_html( reset( $s['errors'] ) ) . '</span><br>';
			}
			$out .= '<button type="button" class="button button-small" data-tkno-one="' . (int) $id . '">بهینه‌سازی</button>';
		}
		return $out . '</div>';
	}

	/** The user must be allowed to edit this particular attachment, not just upload files. */
	protected static function guard( $id ) {
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => 'اجازه ویرایش این تصویر را ندارید.' ), 403 );
		}
	}

	public static function ajax_one() {
		check_ajax_referer( 'tinykon_admin' );
		$id = absint( $_POST['id'] ?? 0 );
		self::guard( $id );
		$res = TinyKon_Opt_Optimizer::optimize( $id, ! empty( $_POST['force'] ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				array(
					'message' => $res->get_error_message(),
					'code'    => $res->get_error_code(),
					'fatal'   => in_array( $res->get_error_code(), TinyKon_Opt_Optimizer::FATAL, true ) || 0 === strpos( $res->get_error_code(), 'http' ),
					'html'    => self::status_html( $id ),
				)
			);
		}
		wp_send_json_success( self::summary( $id, $res ) );
	}

	public static function ajax_restore() {
		check_ajax_referer( 'tinykon_admin' );
		$id = absint( $_POST['id'] ?? 0 );
		self::guard( $id );
		$res = TinyKon_Opt_Optimizer::restore( $id );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'html' => self::status_html( $id ) ) );
	}

	public static function summary( $id, $state ) {
		$thumb = wp_get_attachment_image_src( $id, 'thumbnail' );
		return array(
			'id'      => $id,
			'title'   => get_the_title( $id ),
			'thumb'   => $thumb ? $thumb[0] : '',
			'in'      => (int) ( $state['in'] ?? 0 ),
			'out'     => (int) ( $state['out'] ?? 0 ),
			'sizes'   => isset( $state['sizes'] ) ? count( $state['sizes'] ) : 0,
			'errors'  => array_values( (array) ( $state['errors'] ?? array() ) ),
			'skipped' => ! empty( $state['skipped'] ),
			'cost'    => (int) ( $state['cost'] ?? 0 ),
			'format'  => ! empty( $state['format'] ) && ( 'replace' === ( $state['mode'] ?? '' ) || ! empty( $state['alt_count'] ) ) ? ( 'replace' === $state['mode'] ? '→ ' : '+ ' ) . strtoupper( $state['format'] ) : '',
			'html'    => self::status_html( $id ),
		);
	}
}
