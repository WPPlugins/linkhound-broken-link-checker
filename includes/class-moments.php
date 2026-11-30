<?php
/**
 * The moments where LinkHound speaks up outside its own screen, or brings in what
 * another Quiet Plugin knows.
 *
 * - Trashing a page that other pages link to: those links are checked right away
 *   and the Pages screen says so, with Undo (which puts the page back exactly as
 *   it was, so the links work again at once).
 * - A broken link to your own site explains itself: "Old pricing is in the trash"
 *   with Restore, plus who did it and when if an activity log knows (the Together
 *   question "why_broken").
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Moments {

	const NOTICE = 'linkhound_trash_notice_';

	/** post id => URL variants, captured before trashing mangles the slug. */
	private static $before = array();

	public static function init(): void {
		add_action( 'wp_trash_post', array( __CLASS__, 'before_trash' ) );
		add_action( 'trashed_post', array( __CLASS__, 'trashed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'untrashed' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 20, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_linkhound_untrash', array( __CLASS__, 'undo_trash' ) );
		add_filter( 'quiet_plugins_ask_links_to', array( __CLASS__, 'links_to' ), 10, 2 );
		add_filter( 'quiet_plugins_ask_links_http', array( __CLASS__, 'links_http' ), 10, 2 );
	}

	/**
	 * Together question "links_http": how many links on the site start with http://?
	 * (GooseWatch asks when the home page loads something over http://: those are the places to look.)
	 * A count of addresses is not private; cron has no user to ask.
	 */
	public static function links_http( $answers, $about ) {
		$answers = (array) $answers;
		if ( ! wp_doing_cron() && ! current_user_can( 'edit_posts' ) ) {
			return $answers;
		}
		$count = DB::count_http_links();
		if ( ! $count ) {
			return $answers;
		}
		$answers[] = array(
			'product' => 'linkhound',
			'count'   => $count,
			/* translators: %s: number of links. */
			'text'    => esc_html( sprintf( _n( '%s link on your site starts with http://.', '%s links on your site start with http://.', $count, 'linkhound-broken-link-checker' ), number_format_i18n( $count ) ) ),
			'actions' => array(
				array( __( 'See the links', 'linkhound-broken-link-checker' ), add_query_arg( array( 'page' => 'linkhound', 's' => rawurlencode( 'http://' ) ), admin_url( 'admin.php' ) ) ),
			),
		);
		return $answers;
	}

	/**
	 * Together question "links_to": how many places on the site link to this page?
	 * (MeerScout asks when a page is hidden from search: links to it lead nowhere useful.)
	 * $about: post_id. The answer's 'count' is a number, 'text' escaped HTML.
	 */
	public static function links_to( $answers, $about ) {
		$answers = (array) $answers;
		$about   = (array) $about;
		$post    = get_post( (int) ( $about['post_id'] ?? 0 ) );
		// A count of links isn't private; cron (a weekly site check) has no user to ask.
		if ( ! $post instanceof \WP_Post || ( ! wp_doing_cron() && ! current_user_can( 'edit_posts' ) ) ) {
			return $answers;
		}
		$urls  = self::url_variants( self::public_url( $post ) );
		$count = self::places( self::links( $urls ), $post->ID );
		if ( ! $count ) {
			return $answers;
		}
		$path      = (string) wp_parse_url( self::public_url( $post ), PHP_URL_PATH );
		$answers[] = array(
			'product' => 'linkhound',
			'count'   => $count,
			/* translators: %s: number of pages. */
			'text'    => esc_html( sprintf( _n( '%s place on your site links to this page.', '%s places on your site link to this page.', $count, 'linkhound-broken-link-checker' ), number_format_i18n( $count ) ) ),
			'actions' => array(
				array( __( 'See the links', 'linkhound-broken-link-checker' ), add_query_arg( array( 'page' => 'linkhound', 's' => rawurlencode( '' !== $path ? $path : $post->post_name ) ), admin_url( 'admin.php' ) ) ),
			),
		);
		return $answers;
	}

	/* ------------------------------------------------------------------
	 * Trash: check right away, tell the person, offer Undo
	 * ------------------------------------------------------------------ */

	public static function before_trash( $post_id ): void {
		$post_id = (int) $post_id;
		if ( 'publish' === get_post_status( $post_id ) ) {
			self::$before[ $post_id ] = self::url_variants( self::public_url( get_post( $post_id ) ) );
		}
	}

	/**
	 * The address the post has (or had) while published. Drafts and trashed pages
	 * get a ?page_id= permalink, but links on the site use the pretty one.
	 */
	private static function public_url( $post ): string {
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$p              = clone $post;
		$p->post_status = 'publish';
		// "slug__trashed", or "slug__trashed-2" when that address was already in the trash.
		if ( preg_match( '/^(.*)__trashed(-\d+)?$/', (string) $p->post_name, $m ) ) {
			$want         = (string) get_post_meta( $p->ID, '_wp_desired_post_slug', true );
			$p->post_name = '' !== $want ? $want : $m[1];
		}
		return '' === (string) $p->post_name ? '' : (string) get_permalink( $p );
	}

	public static function trashed( $post_id ): void {
		$post_id = (int) $post_id;
		$urls    = self::$before[ $post_id ] ?? array();
		unset( self::$before[ $post_id ] );
		$links = self::links( $urls );
		if ( ! $links ) {
			return;
		}
		$places = self::places( $links, $post_id );
		self::recheck( $links );
		if ( ! $places || ! get_current_user_id() ) {
			return;
		}
		// Bulk trash: one notice for all of them.
		$key   = self::NOTICE . get_current_user_id();
		$queue = get_transient( $key );
		$queue = is_array( $queue ) ? $queue : array();
		$queue[ $post_id ] = array(
			'title'  => (string) get_the_title( $post_id ),
			'places' => $places,
			'path'   => (string) wp_parse_url( $urls[0], PHP_URL_PATH ),
		);
		set_transient( $key, $queue, 10 * MINUTE_IN_SECONDS );
	}

	/** Back from the trash (or published again): links to it are fine again, show that now. */
	public static function untrashed( $post_id ): void {
		self::recheck( self::links( self::url_variants( self::public_url( get_post( (int) $post_id ) ) ) ) );
	}

	/** Unpublished or published again: same instant recheck as trash/untrash. */
	public static function status_changed( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || $new_status === $old_status || 'trash' === $new_status || 'trash' === $old_status ) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		self::recheck( self::links( self::url_variants( self::public_url( $post ) ) ) );
	}

	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit' !== $screen->base || ! get_current_user_id() ) {
			return;
		}
		$key   = self::NOTICE . get_current_user_id();
		$queue = get_transient( $key );
		if ( ! is_array( $queue ) || ! $queue ) {
			return;
		}
		delete_transient( $key );
		if ( ! class_exists( 'QuietPlugins\\Together' ) ) {
			return;
		}
		if ( class_exists( 'QuietPlugins\\Core' ) ) {
			\QuietPlugins\Core::enqueue_style(); // admin_notices runs after the head on purpose; the style still loads in the footer.
		}

		$ids    = array_map( 'intval', array_keys( $queue ) );
		$places = array_sum( array_column( $queue, 'places' ) );
		if ( 1 === count( $queue ) ) {
			$one  = reset( $queue );
			$text = sprintf(
				/* translators: 1: number of places. 2: page title. */
				esc_html( _n( '%1$s place on your site links to %2$s, so that link is broken now.', '%1$s places on your site link to %2$s, so those links are broken now.', $places, 'linkhound-broken-link-checker' ) ),
				'<strong>' . esc_html( number_format_i18n( $places ) ) . '</strong>',
				'<strong>' . esc_html( $one['title'] ) . '</strong>'
			);
			$see  = Admin::url( array( 's' => untrailingslashit( $one['path'] ) ) );
		} else {
			$text = sprintf(
				/* translators: 1: number of places. 2: number of pages. */
				esc_html__( '%1$s places on your site link to the %2$s items you just trashed, so those links are broken now.', 'linkhound-broken-link-checker' ),
				'<strong>' . esc_html( number_format_i18n( $places ) ) . '</strong>',
				esc_html( number_format_i18n( count( $queue ) ) )
			);
			$see  = Admin::url( array( 'status' => DB::BROKEN ) );
		}
		$actions = array();
		if ( array_filter( $ids, static fn( $id ) => current_user_can( 'delete_post', $id ) ) ) {
			$actions[] = array( _n( 'Undo, put it back', 'Undo, put them back', count( $ids ), 'linkhound-broken-link-checker' ), self::undo_url( $ids ) );
		}
		if ( current_user_can( Admin::CAP ) ) {
			$actions[] = array( __( 'See the links in LinkHound', 'linkhound-broken-link-checker' ), $see );
		}
		echo '<div class="notice notice-warning is-dismissible">';
		\QuietPlugins\Together::print_moment(
			array(
				'product' => 'linkhound',
				'text'    => $text,
				'actions' => $actions,
			)
		);
		echo '</div>';
	}

	public static function undo_url( array $ids ): string {
		$ids = implode( ',', array_map( 'intval', $ids ) );
		return wp_nonce_url( add_query_arg( array( 'action' => 'linkhound_untrash', 'ids' => $ids ), admin_url( 'admin-post.php' ) ), 'linkhound_untrash_' . $ids );
	}

	/**
	 * Undo = back exactly as it was. WordPress's own "restore" makes it a draft,
	 * which would leave every link to it broken.
	 */
	public static function undo_trash(): void {
		$raw = isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '';
		check_admin_referer( 'linkhound_untrash_' . $raw );
		if ( ! preg_match( '/^\d+(,\d+)*$/', $raw ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'linkhound-broken-link-checker' ) );
		}
		$ids  = array_filter( array_map( 'absint', explode( ',', $raw ) ) );
		$type = 'post';
		$done = 0;
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		foreach ( $ids as $id ) {
			if ( 'trash' === get_post_status( $id ) && current_user_can( 'delete_post', $id ) && wp_untrash_post( $id ) ) {
				$type = (string) get_post_type( $id );
				++$done;
			}
		}
		remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		$back = wp_get_referer();
		if ( ! $back || str_contains( $back, 'admin-post.php' ) ) {
			$back = admin_url( 'edit.php?post_type=' . $type );
		}
		wp_safe_redirect( add_query_arg( 'untrashed', $done, remove_query_arg( array( 'trashed', 'ids', 'untrashed' ), $back ) ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * "Why is this link broken?"
	 * ------------------------------------------------------------------ */

	/**
	 * HTML under a broken link to our own site: what happened to the page it points
	 * to, and what other Quiet Plugins know about it. '' when there's nothing to say.
	 */
	public static function why( object $link ): string {
		if ( ! (int) $link->is_internal || ! in_array( $link->status, array( DB::BROKEN, DB::SUSPECT ), true ) ) {
			return '';
		}
		$path = trim( (string) wp_parse_url( $link->url, PHP_URL_PATH ), '/' );
		$slug = '' === $path ? '' : sanitize_title( rawurldecode( (string) basename( $path ) ) );
		if ( '' === $slug ) {
			return '';
		}
		$post = self::find_post( $slug );
		$out  = '';
		if ( $post && 'trash' === $post->post_status && current_user_can( 'delete_post', $post->ID ) ) {
			$out .= '<p class="lh-why">' . sprintf(
				/* translators: %s: page title. */
				esc_html__( '%s is in the trash.', 'linkhound-broken-link-checker' ),
				'<strong>' . esc_html( get_the_title( $post ) ) . '</strong>'
			) . ' <a href="' . esc_url( self::undo_url( array( $post->ID ) ) ) . '">' . esc_html__( 'Put it back', 'linkhound-broken-link-checker' ) . '</a></p>';
		} elseif ( $post && 'publish' !== $post->post_status && current_user_can( 'edit_post', $post->ID ) ) {
			$out .= '<p class="lh-why">' . sprintf(
				/* translators: %s: page title. */
				esc_html__( '%s isn\'t published.', 'linkhound-broken-link-checker' ),
				'<strong>' . esc_html( get_the_title( $post ) ) . '</strong>'
			) . ' <a href="' . esc_url( (string) get_edit_post_link( $post->ID ) ) . '">' . esc_html__( 'Open it', 'linkhound-broken-link-checker' ) . '</a></p>';
		}

		if ( class_exists( 'QuietPlugins\\Together' ) ) {
			$answers = \QuietPlugins\Together::ask(
				'why_broken',
				array(
					'url'       => (string) $link->url,
					'slug'      => $slug,
					'post_id'   => $post ? (int) $post->ID : 0,
					'post_type' => $post ? (string) $post->post_type : '',
				)
			);
			foreach ( array_slice( $answers, 0, 2 ) as $a ) {
				$out .= \QuietPlugins\Together::moment( $a );
			}
		}
		return $out;
	}

	/** The post a broken internal URL most likely meant: same slug, not published (or trashed). */
	private static function find_post( string $slug ): ?\WP_Post {
		$id = DB::unpublished_id_by_slug( $slug );
		return $id ? get_post( $id ) : null;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/** The ways a link to this URL may be written: with/without slash, http/https. */
	private static function url_variants( string $url ): array {
		if ( '' === $url ) {
			return array();
		}
		$out = array();
		foreach ( array( $url, (string) preg_replace( '#^https?://#i', 'https://', $url ), (string) preg_replace( '#^https?://#i', 'http://', $url ) ) as $u ) {
			$out[] = trailingslashit( $u );
			$out[] = untrailingslashit( $u );
		}
		return array_values( array_unique( $out ) );
	}

	private static function links( array $urls ): array {
		return $urls ? DB::links_by_hashes( array_map( array( DB::class, 'hash' ), $urls ) ) : array();
	}

	/** How many other posts (and menus, builders...) use these links. */
	private static function places( array $links, int $except ): int {
		$seen = array();
		foreach ( $links as $l ) {
			foreach ( DB::get_instances( (int) $l->id ) as $i ) {
				if ( 'post' === $i->object_type && (int) $i->object_id === $except ) {
					continue;
				}
				$seen[ $i->object_type . ':' . $i->object_id ] = true;
			}
		}
		return count( $seen );
	}

	/** Internal links are answered from the database, so this is instant. */
	private static function recheck( array $links ): void {
		foreach ( $links as $l ) {
			Checker::check_and_store( $l );
		}
	}
}
