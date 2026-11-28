<?php
/**
 * Clean removal: drop tables, options, scheduled tasks and leftover notices.
 * On a network, for every site.
 *
 * @package LinkHound
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-db.php';

/** Everything LinkHound stored on the current site. */
function linkhound_uninstall_site(): void {
	LinkHound\DB::drop_tables();
	LinkHound\DB::delete_notices();

	foreach ( array( 'linkhound_settings', 'linkhound_db_version', 'linkhound_parse_cursor', 'linkhound_coverage', 'linkhound_blc_imported' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'linkhound_lock' );
	wp_clear_scheduled_hook( 'linkhound_cron' );
	wp_clear_scheduled_hook( 'linkhound_weekly_digest' );

	// Our place and name in the admin menu. The option is shared by all Quiet Plugins,
	// so only our own entry goes (and the option once it's empty).
	$menu = get_option( 'quiet_plugins_menu' );
	if ( is_array( $menu ) && isset( $menu['linkhound'] ) ) {
		unset( $menu['linkhound'] );
		if ( $menu ) {
			update_option( 'quiet_plugins_menu', $menu );
		} else {
			delete_option( 'quiet_plugins_menu' );
		}
	}
}

if ( is_multisite() ) {
	$linkhound_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $linkhound_sites as $linkhound_site_id ) {
		switch_to_blog( (int) $linkhound_site_id );
		linkhound_uninstall_site();
		restore_current_blog();
	}
} else {
	linkhound_uninstall_site();
}
