<?php
/**
 * Links list table.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class List_Table extends \WP_List_Table {

	private string $status;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
			)
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link that only picks which list to show; nothing is changed.
		$this->status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( 'all' !== $this->status && 'ignored' !== $this->status && ! isset( self::labels()[ $this->status ] ) ) {
			$this->status = ''; // Not a list we have.
		}
		if ( '' === $this->status ) {
			$counts       = DB::status_counts();
			$this->status = $counts[ DB::BROKEN ] ? DB::BROKEN : 'all';
		}
	}

	public static function labels(): array {
		return array(
			DB::BROKEN     => __( 'Broken', 'linkhound-broken-link-checker' ),
			DB::SUSPECT    => __( 'Being confirmed', 'linkhound-broken-link-checker' ),
			DB::REDIRECT   => __( 'Redirects', 'linkhound-broken-link-checker' ),
			DB::UNVERIFIED => __( 'Couldn\'t verify', 'linkhound-broken-link-checker' ),
			DB::OK         => __( 'Working', 'linkhound-broken-link-checker' ),
			DB::PENDING    => __( 'Not checked yet', 'linkhound-broken-link-checker' ),
		);
	}

	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox" />',
			'url'     => __( 'URL', 'linkhound-broken-link-checker' ),
			'status'  => __( 'Status', 'linkhound-broken-link-checker' ),
			'sources' => __( 'Found in', 'linkhound-broken-link-checker' ),
			'checked' => __( 'Last checked', 'linkhound-broken-link-checker' ),
		);
	}

	/**
	 * The same actions as under each link, for many at once. admin.js runs them
	 * one link at a time through the same requests the row links use.
	 */
	protected function get_bulk_actions(): array {
		$actions = array(
			'recheck' => __( 'Recheck', 'linkhound-broken-link-checker' ),
		);
		if ( 'ignored' === $this->status ) {
			$actions['unignore'] = __( 'Stop ignoring', 'linkhound-broken-link-checker' );
		} else {
			$actions['ignore'] = __( 'Not broken / ignore', 'linkhound-broken-link-checker' );
		}
		$actions['unlink'] = __( 'Unlink', 'linkhound-broken-link-checker' );
		return $actions;
	}

	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="lh-cb-%1$d">%2$s</label><input type="checkbox" id="lh-cb-%1$d" class="lh-cb" name="link[]" value="%1$d" />',
			(int) $item->id,
			/* translators: %s: a link's URL. */
			esc_html( sprintf( __( 'Select %s', 'linkhound-broken-link-checker' ), $item->url ) )
		);
	}

	protected function get_views(): array {
		$counts = DB::status_counts();
		$base   = admin_url( 'admin.php?page=linkhound' );
		$views  = array();

		$all = array( 'all' => __( 'All', 'linkhound-broken-link-checker' ) ) + self::labels() + array( 'ignored' => __( 'Ignored', 'linkhound-broken-link-checker' ) );
		foreach ( $all as $key => $label ) {
			if ( ! in_array( $key, array( 'all', DB::BROKEN ), true ) && ! $counts[ $key ] ) {
				continue;
			}
			$views[ $key ] = sprintf(
				'<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', $key, $base ) ),
				$this->status === $key ? 'current' : '',
				esc_html( $label ),
				(int) $counts[ $key ]
			);
		}
		return $views;
	}

	public function prepare_items(): void {
		$per     = 50;
		$page    = $this->get_pagenum();
		$ignored = 'ignored' === $this->status;
		$status  = ( $ignored || 'all' === $this->status ) ? '' : $this->status; // Checked against our own list in the constructor.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the search box of a list; nothing is changed.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';

		$total       = DB::count_list( $ignored, $status, $search );
		$this->items = DB::list_links( $ignored, $status, $search, $per, ( $page - 1 ) * $per );

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => $per ) );
	}

	public function no_items(): void {
		if ( DB::BROKEN === $this->status ) {
			esc_html_e( 'No broken links found.', 'linkhound-broken-link-checker' );
		} else {
			esc_html_e( 'No links here yet. Click "Scan now" to start.', 'linkhound-broken-link-checker' );
		}
	}

	protected function column_url( $item ): string {
		$id      = (int) $item->id;
		$actions = array(
			'edit'    => sprintf( '<a href="#" class="lh-act" data-act="edit" data-id="%d" data-url="%s">%s</a>', $id, esc_attr( $item->url ), esc_html__( 'Edit URL', 'linkhound-broken-link-checker' ) ),
			'unlink'  => sprintf( '<a href="#" class="lh-act" data-act="unlink" data-id="%d">%s</a>', $id, esc_html__( 'Unlink', 'linkhound-broken-link-checker' ) ),
			'recheck' => sprintf( '<a href="#" class="lh-act" data-act="recheck" data-id="%d">%s</a>', $id, esc_html__( 'Recheck', 'linkhound-broken-link-checker' ) ),
		);
		if ( $item->ignored ) {
			$actions['unignore'] = sprintf( '<a href="#" class="lh-act" data-act="unignore" data-id="%d">%s</a>', $id, esc_html__( 'Stop ignoring', 'linkhound-broken-link-checker' ) );
		} else {
			$actions['ignore'] = sprintf( '<a href="#" class="lh-act" data-act="ignore" data-id="%d">%s</a>', $id, esc_html__( 'Not broken / ignore', 'linkhound-broken-link-checker' ) );
		}
		if ( DB::REDIRECT === $item->status && $item->final_url ) {
			$actions['edit'] = sprintf( '<a href="#" class="lh-act" data-act="edit" data-id="%d" data-url="%s">%s</a>', $id, esc_attr( $item->final_url ), esc_html__( 'Update to final URL', 'linkhound-broken-link-checker' ) );
		}

		$out = sprintf( '<a href="%1$s" target="_blank" rel="noopener noreferrer" class="lh-url">%2$s</a>', esc_url( $item->url ), esc_html( $item->url ) );
		if ( DB::REDIRECT === $item->status && $item->final_url ) {
			$out .= '<br /><span class="lh-final">-> ' . esc_html( $item->final_url ) . '</span>';
		}
		/**
		 * Extra row actions under a link, e.g. "Fix with redirect". Add-ons handle their own clicks.
		 *
		 * @param array  $actions HTML links keyed by action name.
		 * @param object $item    The link row.
		 */
		$actions = (array) apply_filters( 'linkhound_row_actions', $actions, $item );
		// Whatever an add-on put in, only safe link markup goes out.
		$actions = array_map( static fn( $html ) => wp_kses_post( (string) $html ), $actions );

		// "Old pricing is in the trash. Put it back" + what other Quiet Plugins know.
		return $out . $this->row_actions( $actions ) . Moments::why( $item );
	}

	protected function column_status( $item ): string {
		$labels = self::labels();
		$label  = $labels[ $item->status ] ?? $item->status;
		$out    = sprintf( '<span class="lh-badge lh-%s">%s</span>', esc_attr( $item->status ), esc_html( $label ) );
		if ( $item->http_code ) {
			$out .= ' <code>' . (int) $item->http_code . '</code>';
		}
		if ( $item->message ) {
			$out .= '<br /><small>' . esc_html( $item->message ) . '</small>';
		}
		if ( DB::SUSPECT === $item->status ) {
			/* translators: %d: number of failed checks. */
			$out .= '<br /><small>' . esc_html( sprintf( __( 'Failed %d of 3 checks', 'linkhound-broken-link-checker' ), (int) $item->fail_count ) ) . '</small>';
		}
		return $out;
	}

	protected function column_sources( $item ): string {
		$instances = DB::get_instances( (int) $item->id );
		$out       = array();
		foreach ( array_slice( $instances, 0, 3 ) as $inst ) {
			$title = get_the_title( (int) $inst->object_id ) ?: __( '(no title)', 'linkhound-broken-link-checker' );
			$edit  = get_edit_post_link( (int) $inst->object_id );
			$text  = $inst->anchor ? ' <small>"' . esc_html( wp_trim_words( $inst->anchor, 8 ) ) . '"</small>' : '';
			if ( 'img' === $inst->tag ) {
				$text = ' <small>(' . esc_html__( 'image', 'linkhound-broken-link-checker' ) . ')</small>';
			}
			$html = ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . $text;

			/**
			 * Change how one source is shown, e.g. for links that live in menus or custom fields.
			 * Links and simple text markup only: it goes through wp_kses_post().
			 *
			 * @param string $html Default HTML (post title + anchor text).
			 * @param object $inst Row from the instances table.
			 */
			$out[] = wp_kses_post( (string) apply_filters( 'linkhound_source_html', $html, $inst ) );
		}
		if ( count( $instances ) > 3 ) {
			/* translators: %d: number of additional posts. */
			$out[] = '<small>' . esc_html( sprintf( __( '+ %d more', 'linkhound-broken-link-checker' ), count( $instances ) - 3 ) ) . '</small>';
		}
		return implode( '<br />', $out );
	}

	protected function column_checked( $item ): string {
		if ( ! $item->last_checked ) {
			return '-';
		}
		/* translators: %s: human-readable time difference. */
		return esc_html( sprintf( __( '%s ago', 'linkhound-broken-link-checker' ), human_time_diff( strtotime( $item->last_checked . ' UTC' ) ) ) );
	}
}
