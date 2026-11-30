<?php
/**
 * DB stuff. Two small tables (links + where they are used).
 * Kept out of wp_options on purpose, big sites can have 50k+ links.
 *
 * Every SQL statement of the plugin lives in this file.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

// Our own two tables have no WordPress API, so they are queried directly, and a few
// lookups in core tables have no API either (see each method). Table names go in as
// %i identifiers and every value as a placeholder: no variable is ever written into SQL.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class DB {

	const SCHEMA_VERSION = '1';

	// Link statuses.
	const PENDING    = 'pending';     // Not checked yet.
	const OK         = 'ok';
	const REDIRECT   = 'redirect';    // Works, but redirects elsewhere.
	const SUSPECT    = 'suspect';     // Failed, waiting for confirmation re-checks.
	const BROKEN     = 'broken';      // Failed repeatedly over time = confirmed.
	const UNVERIFIED = 'unverified';  // Site blocks automated checks (LinkedIn, Amazon, Cloudflare...).

	public static function links_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'linkhound_links';
	}

	public static function instances_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'linkhound_instances';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$links   = self::links_table();
		$inst    = self::instances_table();

		dbDelta(
			"CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url text NOT NULL,
				url_hash char(40) NOT NULL,
				host varchar(191) NOT NULL DEFAULT '',
				is_internal tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'pending',
				http_code smallint(5) NOT NULL DEFAULT 0,
				final_url text NULL,
				message varchar(255) NOT NULL DEFAULT '',
				fail_count tinyint(3) unsigned NOT NULL DEFAULT 0,
				first_failure datetime NULL,
				last_checked datetime NULL,
				next_check datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
				ignored tinyint(1) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash),
				KEY status (status),
				KEY next_check (next_check),
				KEY host (host)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$inst} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				link_id bigint(20) unsigned NOT NULL,
				object_id bigint(20) unsigned NOT NULL,
				object_type varchar(20) NOT NULL DEFAULT 'post',
				field varchar(64) NOT NULL DEFAULT 'post_content',
				tag varchar(10) NOT NULL DEFAULT 'a',
				raw_url text NOT NULL,
				anchor varchar(255) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY link_id (link_id),
				KEY object (object_type, object_id)
			) {$charset};"
		);

		update_option( 'linkhound_db_version', self::SCHEMA_VERSION, true ); // Read on every request.
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'linkhound_db_version' ) !== self::SCHEMA_VERSION ) {
			self::install();
		}
	}

	public static function hash( string $url ): string {
		return sha1( $url );
	}

	/**
	 * An option exactly as it is stored right now. get_option() answers from the copy
	 * WordPress loaded when the request started, which is too old for a long batch.
	 *
	 * @return mixed|null Null when the option was never saved.
	 */
	public static function stored_option( string $name ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/** Insert link if new; return its id. */
	public static function upsert_link( string $url ): int {
		global $wpdb;
		$hash  = self::hash( $url );
		$table = self::links_table();

		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $table, $hash ) );
		if ( $id ) {
			return (int) $id;
		}

		$wpdb->insert(
			$table,
			array(
				'url'         => $url,
				'url_hash'    => $hash,
				'host'        => substr( Settings::clean_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ), 0, 191 ),
				'is_internal' => (int) Checker::is_internal_url( $url ),
				'status'      => self::PENDING,
				'next_check'  => '1970-01-01 00:00:00',
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Replace all link instances for one object. */
	public static function replace_instances( string $object_type, int $object_id, array $found ): void {
		global $wpdb;
		$inst = self::instances_table();

		$wpdb->delete(
			$inst,
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			)
		);

		foreach ( $found as $item ) {
			$link_id = self::upsert_link( $item['url'] );
			$wpdb->insert(
				$inst,
				array(
					'link_id'     => $link_id,
					'object_id'   => $object_id,
					'object_type' => $object_type,
					'field'       => $item['field'],
					'tag'         => $item['tag'],
					'raw_url'     => $item['raw'],
					'anchor'      => mb_substr( $item['anchor'], 0, 255 ),
				)
			);
		}
	}

	public static function delete_instances_for( string $object_type, int $object_id ): void {
		global $wpdb;
		$wpdb->delete(
			self::instances_table(),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			)
		);
	}

	/** Forget every instance of one kind of source (menus are indexed from scratch on each full scan). */
	public static function delete_instances_of_type( string $object_type ): void {
		global $wpdb;
		$wpdb->delete( self::instances_table(), array( 'object_type' => $object_type ) );
	}

	/** Published "Custom Link" menu items: the only menu items with an address of their own. */
	public static function custom_menu_item_ids(): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_menu_item_type'
					WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND m.meta_value = 'custom'",
					$wpdb->posts,
					$wpdb->postmeta
				)
			)
		);
	}

	/** Remove links no longer used anywhere. */
	public static function delete_orphans(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l LEFT JOIN %i i ON i.link_id = l.id WHERE i.id IS NULL', self::links_table(), self::instances_table() ) );
	}

	/**
	 * Forget, right now, everything the settings say we must not look at any more:
	 * posts that are gone, unpublished or of a type that is no longer scanned, images
	 * when images are off, and every link to a "never check" domain.
	 *
	 * @param string[] $post_types Post types that are scanned.
	 * @param bool     $images     Whether images are checked.
	 * @param string[] $excluded   "Never check" hosts, already cleaned.
	 */
	public static function forget_out_of_scope( array $post_types, bool $images, array $excluded ): void {
		global $wpdb;
		$links = self::links_table();
		$inst  = self::instances_table();

		$wpdb->query( $wpdb->prepare( "DELETE i FROM %i i LEFT JOIN %i p ON p.ID = i.object_id WHERE i.object_type = 'post' AND ( p.ID IS NULL OR p.post_status <> 'publish' )", $inst, $wpdb->posts ) );

		$indexed = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.post_type FROM %i i INNER JOIN %i p ON p.ID = i.object_id WHERE i.object_type = 'post'", $inst, $wpdb->posts ) );
		foreach ( array_diff( $indexed, $post_types ) as $type ) {
			$wpdb->query( $wpdb->prepare( "DELETE i FROM %i i INNER JOIN %i p ON p.ID = i.object_id WHERE i.object_type = 'post' AND p.post_type = %s", $inst, $wpdb->posts, $type ) );
		}

		if ( ! $images ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE tag = 'img'", $inst ) );
		}

		foreach ( $excluded as $host ) {
			$sub = '%.' . $wpdb->esc_like( $host );
			$wpdb->query( $wpdb->prepare( 'DELETE i FROM %i i INNER JOIN %i l ON l.id = i.link_id WHERE l.host = %s OR l.host LIKE %s', $inst, $links, $host, $sub ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE host = %s OR host LIKE %s', $links, $host, $sub ) );
		}

		self::delete_orphans();
	}

	public static function get_link( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::links_table(), $id ) ) ?: null;
	}

	/** Not-ignored links with these URL hashes (one URL written a few ways). */
	public static function links_by_hashes( array $hashes ): array {
		global $wpdb;
		$out = array();
		foreach ( array_unique( array_filter( array_map( 'strval', $hashes ) ) ) as $hash ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ignored = 0 AND url_hash = %s', self::links_table(), $hash ) );
			if ( $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	public static function get_instances( int $link_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE link_id = %d', self::instances_table(), $link_id ) );
	}

	/**
	 * Links due for checking, max $per_host per host so one slow site can't hog a batch.
	 * With "links to other websites" off, only links to this site are ever due.
	 */
	public static function due_links( int $limit, int $per_host = 2 ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ignored = 0 AND ( %d = 1 OR is_internal = 1 ) AND next_check <= %s ORDER BY next_check ASC LIMIT %d',
				self::links_table(),
				Checker::external_allowed() ? 1 : 0,
				current_time( 'mysql', true ),
				$limit * 5
			)
		);

		$out   = array();
		$hosts = array();
		foreach ( (array) $rows as $row ) {
			$hosts[ $row->host ] = ( $hosts[ $row->host ] ?? 0 ) + 1;
			if ( $hosts[ $row->host ] > $per_host ) {
				continue;
			}
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public static function count_due(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE ignored = 0 AND ( %d = 1 OR is_internal = 1 ) AND next_check <= %s',
				self::links_table(),
				Checker::external_allowed() ? 1 : 0,
				current_time( 'mysql', true )
			)
		);
	}

	public static function update_link( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::links_table(), $data, array( 'id' => $id ) );
	}

	/** How many of the links LinkHound knows (and is not told to ignore) start with http://, not https://. */
	public static function count_http_links(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ignored = 0 AND url LIKE %s', self::links_table(), $wpdb->esc_like( 'http://' ) . '%' ) );
	}

	/** Counts per status, plus 'ignored' and 'all'. */
	public static function status_counts(): array {
		global $wpdb;
		$table  = self::links_table();
		$counts = array_fill_keys( array( self::PENDING, self::OK, self::REDIRECT, self::SUSPECT, self::BROKEN, self::UNVERIFIED, 'ignored', 'all' ), 0 );

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) c FROM %i WHERE ignored = 0 GROUP BY status', $table ) ) as $row ) {
			$counts[ $row->status ] = (int) $row->c;
			$counts['all']         += (int) $row->c;
		}
		$counts['ignored'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ignored = 1', $table ) );
		return $counts;
	}

	/**
	 * One page of the links list.
	 *
	 * @param bool   $ignored Ignored links, or the ones that are not.
	 * @param string $status  One status, or '' for all.
	 * @param string $search  Part of a URL, or '' for all.
	 */
	public static function list_links( bool $ignored, string $status, string $search, int $per_page, int $offset ): array {
		global $wpdb;
		$like = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ignored = %d AND ( %s = '' OR status = %s ) AND ( %s = '' OR url LIKE %s )
				ORDER BY FIELD( status, 'broken', 'suspect', 'unverified', 'redirect', 'pending', 'ok' ), id DESC LIMIT %d OFFSET %d",
				self::links_table(),
				$ignored ? 1 : 0,
				$status,
				$status,
				$like,
				$like,
				$per_page,
				$offset
			)
		);
	}

	/** How many links list_links() has in total, for the page numbers. */
	public static function count_list( bool $ignored, string $status, string $search ): int {
		global $wpdb;
		$like = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ignored = %d AND ( %s = '' OR status = %s ) AND ( %s = '' OR url LIKE %s )",
				self::links_table(),
				$ignored ? 1 : 0,
				$status,
				$status,
				$like,
				$like
			)
		);
	}

	/** The newest confirmed broken links, for the weekly email. */
	public static function broken_links( int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, message FROM %i WHERE status = %s AND ignored = 0 ORDER BY id DESC LIMIT %d', self::links_table(), self::BROKEN, $limit ) );
	}

	/**
	 * The next published posts after $after_id, oldest first: [ ID, post_type ].
	 * (WP_Query can't page by "ID greater than", and offsets get slow on big sites.)
	 */
	public static function next_posts( int $after_id, int $limit ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM %i WHERE ID > %d AND post_status = 'publish' ORDER BY ID ASC LIMIT %d", $wpdb->posts, $after_id, $limit ) );
	}

	/**
	 * IDs of trashed posts that had this slug. WordPress renames it to "slug__trashed",
	 * or "slug__trashed-2" when another page with that address is already in the trash.
	 */
	public static function trashed_ids_by_slug( string $slug ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status = 'trash' AND ( post_name = %s OR post_name LIKE %s ) ORDER BY post_modified_gmt DESC LIMIT 5", $wpdb->posts, $slug . '__trashed', $wpdb->esc_like( $slug . '__trashed-' ) . '%' ) ) );
	}

	/** The newest post that has (or had) this slug and is not published, or 0. */
	public static function unpublished_id_by_slug( string $slug ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_wp_desired_post_slug'
				WHERE p.post_type NOT IN ('revision','nav_menu_item','attachment') AND p.post_status <> 'publish'
				AND ( p.post_name = %s OR p.post_name = %s OR m.meta_value = %s )
				ORDER BY p.post_modified_gmt DESC LIMIT 1",
				$wpdb->posts,
				$wpdb->postmeta,
				$slug,
				$slug . '__trashed',
				$slug
			)
		);
	}

	public static function drop_tables(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::instances_table() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::links_table() ) );
	}

	/** Leftover "links just broke" notices (they expire on their own after 10 minutes). */
	public static function delete_notices(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_linkhound_trash_notice_' ) . '%', $wpdb->esc_like( '_transient_timeout_linkhound_trash_notice_' ) . '%' ) );
	}
}
