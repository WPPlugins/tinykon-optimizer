<?php
/**
 * WP-CLI: wp tinykon optimize | restore | stats
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class TinyKon_Opt_CLI {

	/**
	 * Optimize images.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : Single attachment ID.
	 *
	 * [--all]
	 * : Include already optimized images (re-run from originals when backups exist).
	 *
	 * ## EXAMPLES
	 *
	 *     wp tinykon optimize
	 *     wp tinykon optimize --id=42
	 */
	public function optimize( $args, $assoc ) {
		$ids   = ! empty( $assoc['id'] ) ? array( (int) $assoc['id'] ) : TinyKon_Opt_Optimizer::pending_ids( ! empty( $assoc['all'] ), 100000 );
		$force = ! empty( $assoc['all'] ) || ! empty( $assoc['id'] );
		$bar   = \WP_CLI\Utils\make_progress_bar( 'Optimizing', count( $ids ) );
		$in    = 0;
		$out   = 0;
		foreach ( $ids as $id ) {
			$res = TinyKon_Opt_Optimizer::optimize( $id, $force );
			if ( is_wp_error( $res ) ) {
				WP_CLI::warning( "#$id: " . $res->get_error_message() );
				if ( in_array( $res->get_error_code(), TinyKon_Opt_Optimizer::FATAL, true ) ) {
					WP_CLI::error( 'Stopping.' );
				}
			} else {
				$in  += (int) $res['in'];
				$out += (int) $res['out'];
			}
			$bar->tick();
		}
		$bar->finish();
		WP_CLI::success( sprintf( '%d images, %s → %s', count( $ids ), size_format( $in ), size_format( $out ) ) );
	}

	/**
	 * Restore originals.
	 *
	 * ## OPTIONS
	 *
	 * --id=<id>
	 * : Attachment ID.
	 */
	public function restore( $args, $assoc ) {
		$res = TinyKon_Opt_Optimizer::restore( (int) $assoc['id'] );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Restored.' );
	}

	/**
	 * Show totals.
	 */
	public function stats() {
		$s = TinyKon_Opt_Optimizer::recount();
		WP_CLI::line( sprintf( 'Images: %d  In: %s  Out: %s  Saved: %s', $s['images'], size_format( $s['in'] ), size_format( $s['out'] ), size_format( max( 0, $s['in'] - $s['out'] ) ) ) );
	}
}
