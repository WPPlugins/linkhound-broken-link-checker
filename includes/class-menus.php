<?php
/**
 * Custom links in nav menus.
 *
 * Only "Custom Link" items have a URL of their own. Items pointing at a page or a
 * category follow it around, and WordPress drops them when the target is deleted,
 * so those can't break.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Menus {

	const TYPE  = 'menu_item';
	const FIELD = '_menu_item_url';

	public static function init(): void {
		// Runs at the end of every full parse, right before unused links get cleaned up.
		add_action( 'linkhound_parse_complete', array( __CLASS__, 'index_all' ) );
		add_action( 'wp_update_nav_menu_item', array( __CLASS__, 'on_item_saved' ), 10, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ) );

		add_filter( 'linkhound_fix_instance', array( __CLASS__, 'fix_instance' ), 10, 3 );
		add_filter( 'linkhound_source_html', array( __CLASS__, 'source_html' ), 10, 2 );
		add_filter( 'linkhound_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
	}

	public static function index_all(): void {
		// Start clean so items deleted while we weren't looking don't linger.
		DB::delete_instances_of_type( self::TYPE );
		foreach ( DB::custom_menu_item_ids() as $id ) {
			self::index_item( $id );
		}
	}

	public static function index_item( int $id ): void {
		$found = array();
		if ( 'custom' === get_post_meta( $id, '_menu_item_type', true ) && 'publish' === get_post_status( $id ) ) {
			$item = Coverage::item( (string) get_post_meta( $id, self::FIELD, true ), 'a', (string) get_post_field( 'post_title', $id ), self::FIELD, home_url( '/' ) );
			if ( $item ) {
				$found = Scanner::filter_found( array( $item ) );
			}
		}

		if ( $found ) {
			DB::replace_instances( self::TYPE, $id, $found );
		} else {
			DB::delete_instances_for( self::TYPE, $id );
		}
	}

	public static function on_item_saved( $menu_id, $item_id ): void {
		self::index_item( (int) $item_id );
	}

	public static function on_deleted( $post_id ): void {
		DB::delete_instances_for( self::TYPE, (int) $post_id );
	}

	public static function fix_instance( $changed, $inst, $op ) {
		if ( $changed || self::TYPE !== $inst->object_type ) {
			return $changed;
		}
		// No unlink: removing a menu item would also orphan its sub-items. The row
		// action is hidden for menu-only links, see row_actions().
		if ( 'replace' !== $op['action'] || ! current_user_can( 'edit_theme_options' ) ) {
			return false;
		}
		$id = (int) $inst->object_id;
		if ( trim( (string) get_post_meta( $id, self::FIELD, true ) ) !== $inst->raw_url ) {
			return false;
		}
		update_post_meta( $id, self::FIELD, esc_url_raw( $op['url'] ) );
		self::index_item( $id );
		return true;
	}

	public static function source_html( $html, $inst ) {
		if ( self::TYPE !== $inst->object_type ) {
			return $html;
		}
		$menus = wp_get_object_terms( (int) $inst->object_id, 'nav_menu' );
		$menu  = $menus && ! is_wp_error( $menus ) ? $menus[0] : null;
		/* translators: %s: menu name. */
		$label = sprintf( __( 'Menu: %s', 'linkhound-broken-link-checker' ), $menu ? $menu->name : __( '(unknown)', 'linkhound-broken-link-checker' ) );
		$out   = $menu && current_user_can( 'edit_theme_options' )
			? '<a href="' . esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . (int) $menu->term_id ) ) . '">' . esc_html( $label ) . '</a>'
			: esc_html( $label );
		if ( $inst->anchor ) {
			$out .= ' <small>"' . esc_html( wp_trim_words( $inst->anchor, 8 ) ) . '"</small>';
		}
		return $out;
	}

	public static function row_actions( array $actions, $item ): array {
		if ( ! isset( $actions['unlink'] ) ) {
			return $actions;
		}
		$instances = DB::get_instances( (int) $item->id );
		if ( ! $instances ) {
			return $actions;
		}
		foreach ( $instances as $inst ) {
			if ( self::TYPE !== $inst->object_type ) {
				return $actions;
			}
		}
		unset( $actions['unlink'] );
		return $actions;
	}
}
