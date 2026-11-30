<?php
/**
 * Plugin Name:       LinkHound - Broken Link Checker
 * Plugin URI:        https://quietplugins.com/linkhound/
 * Description:       Finds broken links and images on your site. Runs on your own server with no account, and re-checks failing links before it reports them.
 * Version:           0.3.3
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Quiet Plugins
 * Author URI:        https://quietplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       linkhound-broken-link-checker
 */

defined( 'ABSPATH' ) || exit;

define( 'LINKHOUND_VERSION', '0.3.3' );
define( 'LINKHOUND_FILE', __FILE__ );
define( 'LINKHOUND_DIR', plugin_dir_path( __FILE__ ) );
define( 'LINKHOUND_URL', plugin_dir_url( __FILE__ ) );

// The shared Quiet Plugins menu and admin look. Only the newest copy across all
// Quiet Plugins is loaded, see quiet-core/load.php.
require_once LINKHOUND_DIR . 'quiet-core/load.php';
define( 'LINKHOUND_QUIET_MENU', true ); // Add-ons: our screen lives under Quiet Plugins now.

require_once LINKHOUND_DIR . 'includes/class-db.php';
require_once LINKHOUND_DIR . 'includes/class-settings.php';
require_once LINKHOUND_DIR . 'includes/class-extractor.php';
require_once LINKHOUND_DIR . 'includes/class-checker.php';
require_once LINKHOUND_DIR . 'includes/class-scanner.php';
require_once LINKHOUND_DIR . 'includes/class-fixer.php';
require_once LINKHOUND_DIR . 'includes/class-notifier.php';
require_once LINKHOUND_DIR . 'includes/class-moments.php';
require_once LINKHOUND_DIR . 'includes/class-product.php';
require_once LINKHOUND_DIR . 'includes/class-coverage.php';
require_once LINKHOUND_DIR . 'includes/class-elementor.php';
require_once LINKHOUND_DIR . 'includes/class-acf.php';
require_once LINKHOUND_DIR . 'includes/class-menus.php';

add_filter( 'quiet_plugins_products', array( 'LinkHound\\Product', 'product' ) );
// Settings read on every page view: load them with WordPress's own options (see Core::repair_autoload()).
add_filter( 'quiet_plugins_autoload', static fn( $o ) => $o + array( 'linkhound_db_version' => null, 'linkhound_settings' => null, 'linkhound_coverage' => null ) );

if ( is_admin() ) {
	require_once LINKHOUND_DIR . 'includes/class-admin.php';
	require_once LINKHOUND_DIR . 'includes/class-blc-import.php';
}

register_activation_hook( __FILE__, array( 'LinkHound\\Scanner', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LinkHound\\Scanner', 'deactivate' ) );

add_action(
	'init',
	static function () {
		LinkHound\DB::maybe_upgrade();
		LinkHound\Coverage::init();
		LinkHound\Scanner::init();
		LinkHound\Notifier::init();
		LinkHound\Moments::init();
		if ( is_admin() ) {
			LinkHound\Admin::init();
		}
	}
);
