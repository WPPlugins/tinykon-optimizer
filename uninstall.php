<?php
/**
 * Uninstall: remove settings and stats. Optimized files and backups stay on disk on purpose
 * (deleting backups would make restore impossible); remove wp-content/uploads/tinykon-optimizer manually if wanted.
 *
 * @package TinyKon_Optimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'tinykon_optimizer' );
delete_option( 'tinykon_optimizer_stats' );
