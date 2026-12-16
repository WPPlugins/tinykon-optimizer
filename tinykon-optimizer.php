<?php
/**
 * Plugin Name:       TinyKon Optimizer
 * Plugin URI:        https://tinykon.ir/wordpress-plugin/
 * Description:       Compress your Media Library images and convert them to WebP or AVIF with the TinyKon service: bulk and automatic optimization, backups and one-click restore.
 * Version:           3.6.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            TinyKon
 * Author URI:        https://tinykon.ir
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tinykon-optimizer
 *
 * @package TinyKon_Optimizer
 */

defined( 'ABSPATH' ) || exit;

define( 'TINYKON_OPTIMIZER_VERSION', '3.6.2' );
define( 'TINYKON_OPTIMIZER_FILE', __FILE__ );
define( 'TINYKON_OPTIMIZER_DIR', plugin_dir_path( __FILE__ ) );
define( 'TINYKON_OPTIMIZER_URL', plugin_dir_url( __FILE__ ) );
// Replaced by the build with the real service URL (deploy/build.py).
define( 'TINYKON_OPTIMIZER_DEFAULT_API', 'https://tinykon.ir/api/v1' );

require_once TINYKON_OPTIMIZER_DIR . 'includes/class-settings.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-client.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-optimizer.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-media.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-bulk.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-serve.php';
require_once TINYKON_OPTIMIZER_DIR . 'includes/class-account.php';

add_action(
	'plugins_loaded',
	function () {
		TinyKon_Opt_Settings::init();
		TinyKon_Opt_Optimizer::init();
		TinyKon_Opt_Media::init();
		TinyKon_Opt_Bulk::init();
		TinyKon_Opt_Serve::init();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once TINYKON_OPTIMIZER_DIR . 'includes/class-cli.php';
			WP_CLI::add_command( 'tinykon', 'TinyKon_Opt_CLI' );
		}
	}
);

register_activation_hook(
	__FILE__,
	function () {
		add_option( TinyKon_Opt_Settings::OPTION, TinyKon_Opt_Settings::defaults() );
		TinyKon_Opt_Serve::sync();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		TinyKon_Opt_Serve::remove();
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'options-general.php?page=tinykon-optimizer' ) ) . '">تنظیمات</a>',
			'<a href="' . esc_url( admin_url( 'upload.php?page=tinykon-bulk' ) ) . '">بهینه‌سازی گروهی</a>'
		);
		return $links;
	}
);
