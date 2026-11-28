<?php
/**
 * Background scanning.
 *
 * Everything runs in small chunks with a time limit so we never hog the server.
 * If load is high we just skip the run and try again in 5 min. There's also a
 * lock so two cron runs (or cron + the "Scan now" button) can't overlap.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Scanner {

	const CRON_HOOK  = 'linkhound_cron';
	const CURSOR_OPT = 'linkhound_parse_cursor'; // Last parsed post ID, or 'done'.
	const LOCK       = 'linkhound_lock';

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_run' ) );

		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete_post' ) );
		add_action( 'trashed_post', array( __CLASS__, 'on_delete_post' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'linkhound_5min', self::CRON_HOOK );
		}
	}

	public static function activate(): void {
		DB::install();
		update_option( self::CURSOR_OPT, 0, false );
		// Not scheduling cron here on purpose - our 5 min interval isn't registered yet
		// during activation. init() picks it up on the next page load.
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( Notifier::CRON_HOOK );
		delete_transient( self::LOCK );
	}

	public static function cron_schedules( array $s ): array {
		$s['linkhound_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (LinkHound)', 'linkhound-broken-link-checker' ),
		);
		return $s;
	}

	public static function cron_run(): void {
		self::run( (int) apply_filters( 'linkhound_cron_budget', 20 ) );
	}

	/**
	 * Do as much as we can in $budget seconds, then stop.
	 *
	 * @param int $budget Seconds.
	 * @return array Progress info (also used by the Scan now button).
	 */
	public static function run( int $budget = 20 ): array {
		if ( self::server_busy() ) {
			return self::progress( array( 'skipped' => 'load' ) );
		}
		if ( get_transient( self::LOCK ) ) {
			return self::progress( array( 'skipped' => 'locked' ) );
		}
		set_transient( self::LOCK, 1, $budget + 30 );

		$deadline = microtime( true ) + $budget;
		$parsed   = 0;
		$checked  = 0;

		try {
			// Finding links in post content is cheap, but give it max half the time anyway.
			$parse_deadline = microtime( true ) + $budget / 2;
			while ( microtime( true ) < $parse_deadline ) {
				$n = self::parse_batch( 25 );
				$parsed += $n;
				if ( 0 === $n ) {
					break;
				}
			}

			// Then check links. Stop 10s early since one slow request can take that long.
			// TODO: Requests::request_multiple() would make this a lot faster on big sites.
			while ( microtime( true ) < $deadline - 10 ) {
				$links = DB::due_links( 5 );
				if ( ! $links ) {
					break;
				}
				foreach ( $links as $link ) {
					Checker::check_and_store( $link );
					++$checked;
					if ( microtime( true ) >= $deadline - 10 ) {
						break;
					}
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}

		return self::progress( array( 'parsed' => $parsed, 'checked' => $checked ) );
	}

	/** Go through the next published posts and parse the ones we scan. Returns how many it went through (0 = done). */
	public static function parse_batch( int $n ): int {
		$cursor = get_option( self::CURSOR_OPT, 0 );
		if ( 'done' === $cursor ) {
			return 0;
		}

		$types = Settings::post_types();
		$posts = DB::next_posts( (int) $cursor, $n * 4 );

		if ( ! $posts ) {
			update_option( self::CURSOR_OPT, 'done', false );
			// Last chance for add-ons to index things that aren't posts (menus, widgets...)
			// before links nobody uses any more get cleaned up.
			do_action( 'linkhound_parse_complete' );
			self::forget_out_of_scope();
			return 0;
		}

		$parsed = 0;
		$last   = (int) $cursor;
		foreach ( $posts as $post ) {
			$last = (int) $post->ID;
			if ( in_array( (string) $post->post_type, $types, true ) ) {
				self::parse_post( $last );
				if ( ++$parsed >= $n ) {
					break;
				}
			}
		}
		update_option( self::CURSOR_OPT, $last, false );
		return count( $posts );
	}

	/** Drop, right now, every link the current settings don't cover. */
	public static function forget_out_of_scope(): void {
		$live = Settings::live();
		DB::forget_out_of_scope( Settings::post_types(), ! empty( $live['check_images'] ), Settings::excluded_hosts( $live ) );
	}

	/**
	 * A setting that decides what gets looked at was changed. It applies at once: what
	 * is out of scope is forgotten now, and everything is read again in the background.
	 */
	public static function scope_changed(): void {
		self::forget_out_of_scope();
		self::restart();
	}

	public static function parse_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		if ( 'publish' !== $post->post_status || ! in_array( $post->post_type, Settings::post_types(), true ) ) {
			DB::delete_instances_for( 'post', $post_id );
			return;
		}

		$found = Extractor::extract( (string) $post->post_content, 'post_content', (bool) Settings::get( 'check_images' ), get_permalink( $post ) ?: '' );

		/**
		 * Add links from other places in the post (page builder data, custom fields...).
		 * Items need the same shape Extractor returns. Anything with a field other than
		 * 'post_content' must also be fixable via the linkhound_fix_instance filter.
		 *
		 * @param array    $found Links found so far.
		 * @param \WP_Post $post  The post being parsed.
		 */
		$found = (array) apply_filters( 'linkhound_found_links', $found, $post );
		$found = self::filter_found( $found );

		DB::replace_instances( 'post', $post_id, $found );
	}

	/**
	 * Drop links the settings say we shouldn't check (external off, excluded hosts...).
	 * Public so add-ons indexing non-post sources (menus) get the same rules.
	 */
	public static function filter_found( array $found ): array {
		$live     = Settings::live();
		$external = ! empty( $live['check_external'] );
		$excluded = Settings::excluded_hosts( $live );

		return array_values(
			array_filter(
				$found,
				static function ( $item ) use ( $external, $excluded ) {
					$internal = Checker::is_internal_url( (string) $item['url'] );
					if ( ! $external && ! $internal ) {
						return false;
					}
					// Admin/login links always redirect to login - not useful to check.
					if ( $internal && preg_match( '#/(wp-admin|wp-login\.php)(/|\?|$)#', (string) wp_parse_url( $item['url'], PHP_URL_PATH ) . '/' ) ) {
						return false;
					}
					if ( Settings::host_excluded( (string) wp_parse_url( $item['url'], PHP_URL_HOST ), $excluded ) ) {
						return false;
					}
					return (bool) apply_filters( 'linkhound_should_check', true, $item );
				}
			)
		);
	}

	public static function on_save_post( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		self::parse_post( $post_id );
	}

	public static function on_delete_post( int $post_id ): void {
		DB::delete_instances_for( 'post', $post_id );
	}

	/** Start a full re-parse of all content. Existing check results are kept. */
	public static function restart(): void {
		update_option( self::CURSOR_OPT, 0, false );
		do_action( 'linkhound_rescan_started' );
	}

	public static function server_busy(): bool {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}
		$load = sys_getloadavg();
		if ( ! is_array( $load ) || ! isset( $load[0] ) ) {
			return false;
		}
		return $load[0] > (float) apply_filters( 'linkhound_max_load', 6.0 );
	}

	public static function progress( array $extra = array() ): array {
		$cursor = get_option( self::CURSOR_OPT, 0 );
		return array_merge(
			array(
				'parsing' => 'done' !== $cursor,
				'due'     => DB::count_due(),
				'counts'  => DB::status_counts(),
			),
			$extra
		);
	}
}
