<?php
/**
 * Quiet Plugins core loader.
 *
 * Every Quiet Plugin ships its own copy of this folder. They all register here,
 * and on plugins_loaded only the NEWEST copy is loaded, so two plugins never
 * fight over the shared menu or class names.
 *
 * @package QuietPlugins
 */

defined( 'ABSPATH' ) || exit;

// Bump this (and QP_CORE_VERSION in class-core.php) whenever the core changes.
$quiet_plugins_core_this = array(
	'version' => '1.7.4',
	'dir'     => __DIR__ . '/',
	'url'     => plugin_dir_url( __FILE__ ),
);

if ( empty( $GLOBALS['quiet_plugins_core'] ) || version_compare( $quiet_plugins_core_this['version'], $GLOBALS['quiet_plugins_core']['version'], '>' ) ) {
	$GLOBALS['quiet_plugins_core'] = $quiet_plugins_core_this;
}
unset( $quiet_plugins_core_this );

if ( ! function_exists( 'quiet_plugins_core_boot' ) ) {
	/** Loads the newest registered copy. Runs once, early on plugins_loaded. */
	function quiet_plugins_core_boot(): void {
		if ( class_exists( 'QuietPlugins\\Core' ) || empty( $GLOBALS['quiet_plugins_core'] ) ) {
			return;
		}
		require_once $GLOBALS['quiet_plugins_core']['dir'] . 'class-core.php';
		require_once $GLOBALS['quiet_plugins_core']['dir'] . 'class-languages.php';
		require_once $GLOBALS['quiet_plugins_core']['dir'] . 'class-together.php';
		QuietPlugins\Core::init( $GLOBALS['quiet_plugins_core']['url'], $GLOBALS['quiet_plugins_core']['version'] );
	}
	add_action( 'plugins_loaded', 'quiet_plugins_core_boot', 1 );
}
// Included late (e.g. on the request that activates the plugin)? Boot now.
if ( did_action( 'plugins_loaded' ) ) {
	quiet_plugins_core_boot();
}
