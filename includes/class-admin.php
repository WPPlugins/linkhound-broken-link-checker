<?php
/**
 * Admin UI: Quiet Plugins > LinkHound, a links list and a settings tab.
 * No dashboard widgets, and the only notice outside this screen is the one-time
 * "links just broke" line after trashing a page (class-moments.php). The menu,
 * header and tabs come from the shared Quiet Plugins core (quiet-core/).
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

require_once LINKHOUND_DIR . 'includes/class-list-table.php';

class Admin {

	const CAP = 'edit_others_posts';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_linkhound_save_settings', array( __CLASS__, 'save_settings' ) );
		Blc_Import::init();
		add_action( 'admin_post_linkhound_enable_external', array( __CLASS__, 'enable_external' ) );

		foreach ( array( 'scan', 'recheck', 'edit', 'unlink', 'ignore', 'unignore' ) as $action ) {
			add_action( 'wp_ajax_linkhound_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( LINKHOUND_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	/** A suggestion for the site's privacy policy (Settings > Privacy > policy guide). */
	public static function privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'LinkHound checks the links in your content. It does not collect or store any data about your visitors, sets no cookies and sends nothing to its author.', 'linkhound-broken-link-checker' ) . '</p>'
			. '<p>' . esc_html__( 'If you turn on "Links to other websites", your server requests each linked address to see whether it still works. Those websites receive the address, your server\'s IP address and standard browser-style request headers, as with any visit. No information about your visitors is sent.', 'linkhound-broken-link-checker' ) . '</p>';
		wp_add_privacy_policy_content( 'LinkHound', wp_kses_post( $text ) );
	}

	/** Only if the shared core somehow isn't there: the old top-level menu, so nothing is lost. */
	public static function menu(): void {
		if ( class_exists( 'QuietPlugins\\Core' ) ) {
			return;
		}
		add_menu_page(
			__( 'LinkHound', 'linkhound-broken-link-checker' ),
			__( 'LinkHound', 'linkhound-broken-link-checker' ),
			self::CAP,
			'linkhound',
			array( __CLASS__, 'render' ),
			'dashicons-admin-links',
			81
		);
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'linkhound' ), $args ), admin_url( 'admin.php' ) );
	}

	/** The admin page hook of our screen (works with or without the shared menu). */
	public static function is_our_screen( string $hook ): bool {
		$ours = class_exists( 'QuietPlugins\\Core' ) ? \QuietPlugins\Core::hook( 'linkhound' ) : 'toplevel_page_linkhound';
		return '' !== $hook && $hook === $ours;
	}

	public static function headline( int $broken ): string {
		return $broken
			/* translators: %s: number of broken links. */
			? sprintf( _n( '%s link needs you', '%s links need you', $broken, 'linkhound-broken-link-checker' ), number_format_i18n( $broken ) )
			: __( 'No broken links', 'linkhound-broken-link-checker' );
	}

	/** For the Quiet Plugins home. */
	public static function summary(): array {
		$c      = DB::status_counts();
		$broken = (int) $c[ DB::BROKEN ];
		return array(
			'line'      => __( 'Broken link checker', 'linkhound-broken-link-checker' ),
			/* translators: %s: number of broken links. */
			'attention' => $broken ? sprintf( _n( '%s broken link', '%s broken links', $broken, 'linkhound-broken-link-checker' ), number_format_i18n( $broken ) ) : '',
			'stats'     => array(
				array( number_format_i18n( $broken ), __( 'broken', 'linkhound-broken-link-checker' ), $broken ? 'bad' : '' ),
				array( number_format_i18n( (int) $c['all'] ), __( 'links watched', 'linkhound-broken-link-checker' ) ),
				array( number_format_i18n( (int) $c[ DB::REDIRECT ] ), __( 'redirects', 'linkhound-broken-link-checker' ) ),
			),
		);
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Broken links', 'linkhound-broken-link-checker' ) . '</a>' );
		return $links;
	}

	public static function assets( string $hook ): void {
		if ( ! self::is_our_screen( $hook ) ) {
			return;
		}
		wp_enqueue_style( 'linkhound-admin', LINKHOUND_URL . 'assets/admin.css', array(), LINKHOUND_VERSION );
		wp_enqueue_script(
			'linkhound-admin',
			LINKHOUND_URL . 'assets/admin.js',
			array(),
			LINKHOUND_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'linkhound-admin',
			'LinkHound',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'linkhound' ),
				'i18n'  => array(
					'scanning'   => __( 'Scanning...', 'linkhound-broken-link-checker' ),
					'parsing'    => __( 'Finding links in your content...', 'linkhound-broken-link-checker' ),
					/* translators: %d: number of links left to check. */
					'checking'   => __( 'Checking links... %d left', 'linkhound-broken-link-checker' ),
					'done'       => __( 'Scan complete.', 'linkhound-broken-link-checker' ),
					'busy'       => __( 'Server is busy - pausing a moment...', 'linkhound-broken-link-checker' ),
					'newUrl'     => __( 'New URL:', 'linkhound-broken-link-checker' ),
					'confirmUnlink' => __( 'Remove this link from every post that uses it? The link text is kept. (Where revisions are on, one is saved, so you can undo.)', 'linkhound-broken-link-checker' ),
					/* translators: %d: number of selected links. */
					'confirmUnlinkMany' => __( 'Remove these %d links from every post that uses them? The link text is kept. (Where revisions are on, one is saved, so you can undo.)', 'linkhound-broken-link-checker' ),
					'error'      => __( 'Something went wrong. Please reload the page.', 'linkhound-broken-link-checker' ),
				),
			)
		);
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link that only picks which tab to show; nothing is changed.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'links';
		if ( 'pro' === $tab ) {
			$tab = 'alerts'; // Pro's old "Alerts & Schedule" tab, from old links and emails.
		}
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'links';
		}
		$c       = DB::status_counts();
		$sub     = array(
			/* translators: %s: number of links. */
			sprintf( _n( '%s link watched', '%s links watched', (int) $c['all'], 'linkhound-broken-link-checker' ), number_format_i18n( (int) $c['all'] ) ),
		);
		if ( $c[ DB::SUSPECT ] ) {
			/* translators: %s: number of links. */
			$sub[] = sprintf( __( '%s being confirmed', 'linkhound-broken-link-checker' ), number_format_i18n( (int) $c[ DB::SUSPECT ] ) );
		}
		$actions = array(); // Scan now sits above the counts on the Links tab.
		$core    = class_exists( 'QuietPlugins\\Core' );
		?>
		<div class="wrap qp-wrap linkhound">
			<?php
			if ( $core ) {
				\QuietPlugins\Core::header( 'linkhound', self::headline( (int) $c[ DB::BROKEN ] ), implode( " \u{00B7} ", $sub ), $actions );
			} else {
				echo '<h1>' . esc_html__( 'LinkHound - Broken Link Checker', 'linkhound-broken-link-checker' ) . '</h1>';
			}
			?>
			<div class="qp-body">
				<?php
				if ( $core ) {
					\QuietPlugins\Core::tabs(
						$tabs,
						$tab,
						array( __CLASS__, 'tab_url' ),
						__( 'LinkHound sections', 'linkhound-broken-link-checker' ),
						'links' === $tab ? array( __CLASS__, 'print_scan_controls' ) : null // Scan now on the tabs' line, at the right.
					);
				} elseif ( 'links' === $tab ) {
					self::print_scan_controls();
				}

				if ( 'links' === $tab ) {
					self::render_links();
				} else {
					$panel = static function () use ( $tab ): void {
						echo '<div class="qp-panel">';
						if ( 'settings' === $tab ) {
							self::render_settings();
						} else {
							do_action( 'linkhound_render_tab_' . $tab );
						}
						echo '</div>';
					};
					if ( 'settings' === $tab && $core ) {
						\QuietPlugins\Core::settings_layout( 'linkhound', $panel ); // Pro card beside it, only when Pro isn't installed.
					} else {
						$panel();
					}
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Our header and tabs around someone else's screen, with $tab shown as active.
	 * Add-ons call frame_open(), print their own screen, then call frame_close(),
	 * so their extra screens look like part of LinkHound.
	 */
	public static function frame_open( string $tab ): void {
		if ( ! class_exists( 'QuietPlugins\\Core' ) ) {
			echo '<div class="wrap">';
			return;
		}
		$c = DB::status_counts();
		echo '<div class="wrap qp-wrap linkhound qp-framed">';
		/* translators: %s: number of links. */
		\QuietPlugins\Core::header( 'linkhound', self::headline( (int) $c[ DB::BROKEN ] ), sprintf( _n( '%s link watched', '%s links watched', (int) $c['all'], 'linkhound-broken-link-checker' ), number_format_i18n( (int) $c['all'] ) ) );
		echo '<div class="qp-body">';
		\QuietPlugins\Core::tabs(
			self::tabs(),
			$tab,
			array( __CLASS__, 'tab_url' ),
			__( 'LinkHound sections', 'linkhound-broken-link-checker' )
		);
		echo '<div class="qp-panel">';
	}

	/** Closes what frame_open() opened. */
	public static function frame_close(): void {
		echo class_exists( 'QuietPlugins\\Core' ) ? '</div></div></div>' : '</div>';
	}

	/** Where a tab links to. Add-ons can point a tab elsewhere (Pro: License -> the account screen). */
	public static function tab_url( string $id ): string {
		$url = 'links' === $id ? self::url() : self::url( array( 'tab' => $id ) );
		return (string) apply_filters( 'linkhound_tab_url', $url, $id );
	}

	/**
	 * Tabs on our admin page. Add-ons can add their own and render them on
	 * the linkhound_render_tab_{id} action.
	 */
	public static function tabs(): array {
		$tabs  = array( 'links' => __( 'Links', 'linkhound-broken-link-checker' ) );
		$extra = (array) apply_filters( 'linkhound_admin_tabs', array() );
		foreach ( $extra as $id => $label ) {
			$id = sanitize_key( $id );
			if ( $id && ! isset( $tabs[ $id ] ) && 'settings' !== $id ) {
				$tabs[ $id ] = (string) $label;
			}
		}
		// Settings hold the email address and can only be saved by an administrator, so only they see the tab.
		if ( current_user_can( 'manage_options' ) ) {
			$tabs['settings'] = __( 'Settings', 'linkhound-broken-link-checker' );
		}
		// Same order in every Quiet Plugin: main view, features, Alerts, Reports, Settings, License.
		return class_exists( 'QuietPlugins\\Core' ) ? \QuietPlugins\Core::order_tabs( $tabs ) : $tabs;
	}

	/** Prints Scan now and its progress text (on the tabs' line). */
	public static function print_scan_controls(): void {
		$p    = Scanner::progress();
		$text = '';
		if ( $p['parsing'] || $p['due'] ) {
			/* translators: %d: number of links waiting to be checked. */
			$text = sprintf( __( 'Background scan in progress, %d links waiting.', 'linkhound-broken-link-checker' ), (int) $p['due'] );
		}
		?>
		<span class="lh-scan">
			<span id="linkhound-progress" aria-live="polite"><?php echo esc_html( $text ); ?></span>
			<button type="button" class="button button-primary" id="linkhound-scan"><?php esc_html_e( 'Scan now', 'linkhound-broken-link-checker' ); ?></button>
		</span>
		<?php
	}

	private static function render_links(): void {
		$p = Scanner::progress();
		$c = $p['counts'];
		?>
		<div class="linkhound-summary">
			<div class="lh-stat lh-broken"><span><?php esc_html_e( 'Broken', 'linkhound-broken-link-checker' ); ?></span><strong><?php echo (int) $c[ DB::BROKEN ]; ?></strong></div>
			<div class="lh-stat lh-suspect"><span><?php esc_html_e( 'Being confirmed', 'linkhound-broken-link-checker' ); ?></span><strong><?php echo (int) $c[ DB::SUSPECT ]; ?></strong></div>
			<div class="lh-stat lh-redirect"><span><?php esc_html_e( 'Redirects', 'linkhound-broken-link-checker' ); ?></span><strong><?php echo (int) $c[ DB::REDIRECT ]; ?></strong></div>
			<div class="lh-stat lh-ok"><span><?php esc_html_e( 'Working', 'linkhound-broken-link-checker' ); ?></span><strong><?php echo (int) $c[ DB::OK ]; ?></strong></div>
		</div>
		<p class="description lh-explain">
			<?php esc_html_e( 'A failing link is only marked "Broken" after it fails 3 times over at least 12 hours - so a site that is down for a few minutes is not reported as broken. A missing page on your own site is marked right away. Sites that block automated checks (LinkedIn, Amazon, ...) are listed as "Couldn\'t verify".', 'linkhound-broken-link-checker' ); ?>
		</p>
		<?php if ( ! Settings::get( 'check_external' ) ) : ?>
			<div class="lh-optin">
				<p><strong><?php esc_html_e( 'Only links to your own site are checked right now.', 'linkhound-broken-link-checker' ); ?></strong></p>
				<p><?php esc_html_e( 'To check links to other websites, your server has to visit each of those addresses (the full URL, including anything after the "?") and look at the response. Like any visit, those websites see your server\'s IP address. Nothing is sent to me. You can turn this off again, or skip specific domains, under Settings.', 'linkhound-broken-link-checker' ); ?></p>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="linkhound_enable_external" />
						<?php wp_nonce_field( 'linkhound_enable_external' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Check links to other websites too', 'linkhound-broken-link-checker' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<form method="get">
			<input type="hidden" name="page" value="linkhound" />
			<?php
			$table = new List_Table();
			$table->prepare_items();
			$table->views();
			$table->search_box( __( 'Search URLs', 'linkhound-broken-link-checker' ), 'linkhound-search' );
			$table->display();
			?>
		</form>
		<?php
	}

	private static function render_settings(): void {
		$s     = Settings::all();
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		?>
		<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows "Settings saved." after our own redirect; nothing is changed. ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'linkhound-broken-link-checker' ); ?></p></div>
		<?php endif; ?>
		<?php Blc_Import::print_box(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="linkhound_save_settings" />
			<?php wp_nonce_field( 'linkhound_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Content to scan', 'linkhound-broken-link-checker' ); ?></th>
					<td>
						<?php foreach ( $types as $type ) : ?>
							<label><input type="checkbox" name="linkhound[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, $s['post_types'], true ) ); ?> /> <?php echo esc_html( $type->labels->name ); ?></label><br />
						<?php endforeach; ?>
						<p class="description">
							<?php
							/* translators: %s: list of link sources, e.g. "Elementor, ACF, Menus". */
							echo esc_html( sprintf( __( 'Also found and fixed: links in %s. Elementor and ACF are picked up automatically when those plugins are active.', 'linkhound-broken-link-checker' ), implode( ', ', Coverage::active_sources() ) ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'What to check', 'linkhound-broken-link-checker' ); ?></th>
					<td>
						<label><input type="checkbox" name="linkhound[check_external]" value="1" <?php checked( $s['check_external'] ); ?> /> <?php esc_html_e( 'Links to other websites', 'linkhound-broken-link-checker' ); ?></label><br />
							<p class="description lh-indent"><?php esc_html_e( 'Off by default. When on, your server visits each linked address (the full URL) to see if it still works, so those websites see your server\'s IP address.', 'linkhound-broken-link-checker' ); ?></p>
						<label><input type="checkbox" name="linkhound[check_images]" value="1" <?php checked( $s['check_images'] ); ?> /> <?php esc_html_e( 'Images', 'linkhound-broken-link-checker' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="lh-excluded"><?php esc_html_e( 'Never check these domains', 'linkhound-broken-link-checker' ); ?></label></th>
					<td><textarea id="lh-excluded" name="linkhound[excluded_hosts]" rows="4" class="large-text" placeholder="example.com"><?php echo esc_textarea( $s['excluded_hosts'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One domain per line. Subdomains are included. Applies the moment you save: links to these domains are removed from the list, never requested again, and a redirect that leads to one of them is not followed.', 'linkhound-broken-link-checker' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email', 'linkhound-broken-link-checker' ); ?></th>
					<td>
						<label><input type="checkbox" name="linkhound[email_digest]" value="1" <?php checked( $s['email_digest'] ); ?> /> <?php esc_html_e( 'Send a weekly email when broken links are found', 'linkhound-broken-link-checker' ); ?></label><br />
						<input type="email" name="linkhound[email_to]" value="<?php echo esc_attr( $s['email_to'] ); ?>" class="regular-text" />
						<p class="description"><?php esc_html_e( 'On by default, to the site\'s admin address. The email is sent by your own site and only lists the broken links.', 'linkhound-broken-link-checker' ); ?></p>
					</td>
				</tr>
			</table>
			<?php
			/**
			 * Add-ons add their own settings sections here (a heading and a form-table),
			 * saved together with ours: see the linkhound_settings_saved action.
			 */
			do_action( 'linkhound_settings_sections' );
			?>
			<?php \QuietPlugins\Core::menu_fields( 'linkhound' ); ?>
			<p class="description"><?php esc_html_e( 'Privacy: LinkHound runs on your server and sends nothing to me. It only requests the links it checks: links to your own site, and links to other websites only when that is turned on above.', 'linkhound-broken-link-checker' ); ?></p>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'linkhound-broken-link-checker' ) );
		}
		check_admin_referer( 'linkhound_settings' );

		// Only our own fields are read, each one cleaned here. Settings::save() then checks
		// them against what is allowed, and applies a changed scope at once.
		Settings::save(
			array(
				'post_types'     => isset( $_POST['linkhound']['post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['linkhound']['post_types'] ) ) : array(),
				'check_external' => ! empty( $_POST['linkhound']['check_external'] ),
				'check_images'   => ! empty( $_POST['linkhound']['check_images'] ),
				'email_digest'   => ! empty( $_POST['linkhound']['email_digest'] ),
				'email_to'       => isset( $_POST['linkhound']['email_to'] ) ? sanitize_email( wp_unslash( $_POST['linkhound']['email_to'] ) ) : '',
				'excluded_hosts' => isset( $_POST['linkhound']['excluded_hosts'] ) ? sanitize_textarea_field( wp_unslash( $_POST['linkhound']['excluded_hosts'] ) ) : '',
			)
		);
		// Add-ons save their part of the same form here (nonce and capability are checked above).
		do_action( 'linkhound_settings_saved' );
		wp_safe_redirect( self::url( (array) apply_filters( 'linkhound_settings_redirect_args', array( 'tab' => 'settings', 'saved' => 1 ) ) ) );
		exit;
	}

	/** The "check external links too" button on the Links tab. */
	public static function enable_external(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'linkhound-broken-link-checker' ) );
		}
		check_admin_referer( 'linkhound_enable_external' );

		if ( ! Settings::get( 'check_external' ) ) {
			Settings::set( 'check_external', 1 ); // Starts a fresh scan too, see Settings::store().
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	// ---------- AJAX ----------
	// Every handler checks the nonce itself, then the capability, then reads its own fields.

	private static function require_cap(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
	}

	private static function link_or_fail( int $id ): object {
		$link = DB::get_link( $id );
		if ( ! $link ) {
			wp_send_json_error( 'not_found', 404 );
		}
		return $link;
	}

	public static function ajax_scan(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		if ( ! empty( $_POST['restart'] ) ) {
			Scanner::restart();
		}
		wp_send_json_success( Scanner::run( 15 ) );
	}

	public static function ajax_recheck(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		$link = self::link_or_fail( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		// Manual recheck: user is looking at it, so one success clears it, one failure does not confirm.
		wp_send_json_success( array( 'status' => Checker::check_and_store( $link ) ) );
	}

	public static function ajax_edit(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		$link    = self::link_or_fail( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		$new_url = isset( $_POST['url'] ) ? esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['url'] ) ) ), array( 'http', 'https' ) ) : '';
		// A link in content: it has to be a full web address.
		if ( '' === $new_url || ! wp_parse_url( $new_url, PHP_URL_HOST ) ) {
			wp_send_json_error( 'invalid_url', 400 );
		}
		wp_send_json_success( array( 'changed' => Fixer::replace_url( (int) $link->id, $new_url ) ) );
	}

	public static function ajax_unlink(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		$link = self::link_or_fail( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		wp_send_json_success( array( 'changed' => Fixer::unlink( (int) $link->id ) ) );
	}

	public static function ajax_ignore(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		$link = self::link_or_fail( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		DB::update_link( (int) $link->id, array( 'ignored' => 1 ) );
		wp_send_json_success();
	}

	public static function ajax_unignore(): void {
		check_ajax_referer( 'linkhound', 'nonce' );
		self::require_cap();
		$link = self::link_or_fail( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 );
		DB::update_link(
			(int) $link->id,
			array(
				'ignored'    => 0,
				'next_check' => '1970-01-01 00:00:00',
			)
		);
		wp_send_json_success();
	}
}
