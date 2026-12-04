<?php
/**
 * Quiet Plugins core: the shared "Quiet Plugins" admin menu, its Home screen,
 * and the small set of building blocks every Quiet Plugin screen uses (the
 * tinted header, the tabs). One look, so the plugins feel like one family.
 *
 * A plugin joins by adding itself to the `quiet_plugins_products` filter:
 *
 *     add_filter( 'quiet_plugins_products', function ( $p ) {
 *         $p['trailbook'] = array(
 *             'name'    => 'Trailbook',
 *             'icon'    => 'https://.../icon-128.png',
 *             'tint'    => '#e4f7f5', // header background
 *             'ink'     => '#016a66', // small label on that background
 *             'cap'     => 'manage_options',
 *             'render'  => array( 'Trailbook\\Admin', 'render' ),
 *             'summary' => array( 'Trailbook\\Admin', 'summary' ), // for Home, optional
 *             'badge'   => 0, // int or callable: a count shown in the menu, like "3 broken links"
 *             'color'   => '#0f766e', // the plugin's colour on its reports
 *             'order'   => 20,
 *         );
 *         return $p;
 *     } );
 *
 * @package QuietPlugins
 */

namespace QuietPlugins;

defined( 'ABSPATH' ) || exit;

class Core {

	const MENU = 'quiet-plugins';

	/** Per plugin: where it sits in the admin menu, and an optional own name. */
	const MENU_OPTION = 'quiet_plugins_menu';

	/** Where a plugin can live: inside our menu, its own top-level item, Settings, or Tools. */
	// 'auto' (the default): its own menu item when it's the only Quiet Plugin, under Quiet Plugins once there are two or more.
	const PLACES = array( 'auto', 'quiet', 'top', 'settings', 'tools' );

	private static string $url     = '';
	private static string $version = '';
	private static array $hooks    = array();
	private static ?array $cache   = null;

	public static function init( string $url, string $version ): void {
		self::$url     = $url;
		self::$version = $version;
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		// Late, but before the menu is drawn: by then WordPress has already checked access.
		add_action( 'admin_head', array( __CLASS__, 'tidy_menu' ), PHP_INT_MAX );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		// admin_init runs before options.php and admin-post.php handle the plugin's own
		// settings form, so the redirect after saving already knows the new place.
		add_action( 'admin_init', array( __CLASS__, 'save_menu_prefs' ) );
		add_action( 'admin_init', array( __CLASS__, 'repair_autoload' ), 5 );
		// Plugins screen: our plugins findable as one group, each Pro under its free plugin.
		add_filter( 'views_plugins', array( __CLASS__, 'plugins_view' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'plugins_css' ) );
		add_filter( 'admin_footer_text', array( __CLASS__, 'footer_text' ), 20 );
		// Finding a plugin: "Open" on the Plugins screen, straight to it after activating,
		// and in WordPress's own command search (Ctrl+K).
		add_filter( 'plugin_action_links', array( __CLASS__, 'open_link' ), 10, 2 );
		add_action( 'activated_plugin', array( __CLASS__, 'remember_activation' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'open_after_activation' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'commands' ) );
	}

	/** The product whose main plugin file is $file (plugins/x/x.php form), or ''. */
	private static function product_for_file( string $file ): string {
		foreach ( self::products() as $slug => $p ) {
			if ( '' !== (string) $p['file'] && plugin_basename( (string) $p['file'] ) === $file ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * "Open" first among a plugin's links on the Plugins screen: wherever it sits in
	 * the menu, this leads to it.
	 *
	 * @param array  $links The row's action links.
	 * @param string $file  The plugin file.
	 */
	public static function open_link( $links, $file ) {
		$slug = self::product_for_file( (string) $file );
		if ( '' === $slug || ! is_array( $links ) || ! current_user_can( self::products()[ $slug ]['cap'] ) ) {
			return $links;
		}
		array_unshift( $links, '<a href="' . esc_url( self::url( $slug ) ) . '">' . esc_html__( 'Open', 'linkhound-broken-link-checker' ) . '</a>' );
		return $links;
	}

	/**
	 * Note which plugin was just activated, to open it on the next screen. Not when
	 * several are activated at once, network-wide, or outside a normal admin click.
	 *
	 * @param string $plugin       The plugin file.
	 * @param bool   $network_wide Activated for the whole network.
	 */
	public static function remember_activation( $plugin, $network_wide = false ): void {
		static $seen = 0;
		if ( $network_wide || ! is_admin() || ! get_current_user_id() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$key = 'quiet_plugins_open_' . get_current_user_id();
		// A second activation in the same request = several at once: open none of them.
		if ( ++$seen > 1 ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, (string) $plugin, MINUTE_IN_SECONDS );
	}

	/** The screen after activating one of ours: go straight to it. */
	public static function open_after_activation(): void {
		$key = 'quiet_plugins_open_' . get_current_user_id();
		$file = get_transient( $key );
		if ( false === $file ) {
			return;
		}
		delete_transient( $key );
		if ( wp_doing_ajax() ) {
			return;
		}
		$slug = self::product_for_file( (string) $file );
		if ( '' === $slug || ! current_user_can( self::products()[ $slug ]['cap'] ) ) {
			return;
		}
		wp_safe_redirect( self::url( $slug ) );
		exit;
	}

	/** Each plugin in WordPress's command search (Ctrl+K), for people who can open it. */
	public static function commands(): void {
		if ( ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return;
		}
		$items = array();
		foreach ( self::visible_products() as $slug => $p ) {
			$items[] = array(
				'name'   => 'quiet-plugins/open-' . $slug,
				/* translators: %s: plugin name as shown in the admin menu. */
				'label'  => sprintf( __( 'Open %s', 'linkhound-broken-link-checker' ), $p['label'] ),
				'search' => trim( implode( ' ', array( $p['label'], $p['name'], (string) $p['search'] ) ) ),
				'url'    => self::url( (string) $slug ),
			);
		}
		if ( ! $items ) {
			return;
		}
		wp_register_script( 'quiet-plugins-commands', false, array( 'wp-commands', 'wp-data' ), self::$version, true );
		wp_enqueue_script( 'quiet-plugins-commands' );
		$data = wp_json_encode( $items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		wp_add_inline_script(
			'quiet-plugins-commands',
			'(function(items){var s=window.wp&&wp.commands&&wp.commands.store;if(!s||!wp.data){return;}items.forEach(function(c){wp.data.dispatch(s).registerCommand({name:c.name,label:c.label,searchLabel:c.search,callback:function(o){if(o&&o.close){o.close();}window.location.href=c.url;}});});})(' . $data . ');'
		);
	}

	/** The contact page, with the plugin already picked when there is one. */
	public static function contact_url( string $slug = '' ): string {
		$url = 'https://quietplugins.com/contact/';
		return ( '' !== $slug && self::MENU !== $slug ) ? add_query_arg( 'plugin', rawurlencode( $slug ), $url ) : $url;
	}

	/**
	 * Under each plugin's own screens, where WordPress puts its thank-you line:
	 * a way to reach me about that plugin. Home has its own line in the page.
	 *
	 * @param string $text WordPress's footer text.
	 */
	public static function footer_text( $text ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$slug   = $screen ? array_search( (string) $screen->id, self::$hooks, true ) : false;
		if ( false === $slug || self::MENU === $slug ) {
			return $text;
		}
		$p = self::products()[ $slug ] ?? null;
		if ( ! $p ) {
			return $text;
		}
		$line = sprintf(
			'<span class="qp-footer-contact">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a></span>',
			/* translators: %s: plugin name. */
			esc_html( sprintf( __( 'A question, a problem or an idea about %s?', 'linkhound-broken-link-checker' ), $p['name'] ) ),
			esc_url( self::contact_url( (string) $slug ) ),
			esc_html__( 'Write to me', 'linkhound-broken-link-checker' ),
			esc_html__( '(opens in a new tab)', 'linkhound-broken-link-checker' )
		);
		// A review link, only once the plugin is listed (product key 'reviews'). One quiet
		// sentence in the footer: no notice, no timer, nothing to dismiss, for praise or not.
		$reviews = (string) ( $p['reviews'] ?? '' );
		if ( '' !== $reviews ) {
			$line .= sprintf(
				' <span class="qp-footer-review">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s<span class="screen-reader-text"> %4$s</span></a></span>',
				esc_html__( 'Liked it, or not?', 'linkhound-broken-link-checker' ),
				esc_url( $reviews ),
				esc_html__( 'Leave a review on WordPress.org', 'linkhound-broken-link-checker' ),
				esc_html__( '(opens in a new tab)', 'linkhound-broken-link-checker' )
			);
		}
		return $line;
	}

	/** The search the "Quiet Plugins" view uses: our Author name, shown by WordPress's own search. */
	const PLUGINS_SEARCH = 'Quiet Plugins';

	/**
	 * Installed plugins by Quiet Plugins: [ plugin file => folder ]. Recognised by
	 * the Author header, so a new plugin joins without being listed anywhere.
	 */
	public static function own_plugins(): array {
		static $own = null;
		if ( null === $own ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$own = array();
			foreach ( get_plugins() as $file => $data ) {
				if ( 'Quiet Plugins' === trim( (string) ( $data['Author'] ?? '' ) ) ) {
					$own[ $file ] = dirname( $file );
				}
			}
		}
		return $own;
	}

	/** Grouping only helps when there's more than one of ours. */
	private static function group_plugins(): bool {
		return count( self::own_plugins() ) > 1;
	}

	/** Link to the Plugins screen showing only ours. */
	public static function plugins_url(): string {
		return add_query_arg(
			array(
				'plugin_status' => 'all',
				's'             => rawurlencode( self::PLUGINS_SEARCH ),
			),
			admin_url( 'plugins.php' )
		);
	}

	public static function plugins_view( array $views ): array {
		if ( ! self::group_plugins() || ! current_user_can( 'activate_plugins' ) ) {
			return $views;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks the current view.
		$current = isset( $_GET['s'] ) && self::PLUGINS_SEARCH === sanitize_text_field( wp_unslash( $_GET['s'] ) );
		$views['quiet-plugins'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( self::plugins_url() ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Quiet Plugins', 'linkhound-broken-link-checker' ),
			esc_html( number_format_i18n( count( self::own_plugins() ) ) )
		);
		return $views;
	}

	/** "Add-on for LinkHound" under each Pro add-on, next to its version. */
	public static function plugin_row_meta( array $meta, $file ): array {
		$own = self::own_plugins();
		if ( ! isset( $own[ $file ] ) || ! self::group_plugins() || ! str_ends_with( $own[ $file ], '-pro' ) ) {
			return $meta;
		}
		$base = substr( $own[ $file ], 0, -4 );
		foreach ( $own as $other_file => $folder ) {
			if ( $other_file !== $file && str_starts_with( $folder, $base . '-' ) ) {
				$name = (string) ( get_plugins()[ $other_file ]['Name'] ?? '' );
				$name = trim( explode( ' - ', $name )[0] );
				/* translators: %s: the free plugin's name, e.g. "LinkHound". */
				array_unshift( $meta, esc_html( sprintf( __( 'Add-on for %s', 'linkhound-broken-link-checker' ), $name ) ) );
				break;
			}
		}
		return $meta;
	}

	/** Pro add-ons sit indented under their free plugin, so a pair reads as one. */
	public static function plugins_css( $hook ): void {
		if ( 'plugins.php' !== $hook || ! self::group_plugins() ) {
			return;
		}
		$rules = array();
		foreach ( self::own_plugins() as $folder ) {
			if ( str_ends_with( $folder, '-pro' ) ) {
				$slug    = sanitize_title( $folder );
				$rules[] = '.plugins tr[data-slug="' . $slug . '"] .plugin-title { padding-left: 28px; position: relative; }'
					. '.plugins tr[data-slug="' . $slug . '"] .plugin-title::before { content: ""; position: absolute; left: 12px; top: 10px; width: 10px; height: 10px; border-left: 2px solid #c3c4c7; border-bottom: 2px solid #c3c4c7; border-bottom-left-radius: 4px; }';
			}
		}
		if ( $rules ) {
			// A style with no file of its own: just these few rules, added the WordPress way.
			wp_register_style( 'quiet-plugins-addons', false, array(), self::$version );
			wp_enqueue_style( 'quiet-plugins-addons' );
			wp_add_inline_style( 'quiet-plugins-addons', implode( '', $rules ) );
		}
	}

	/**
	 * Small settings that a plugin reads on every page view should load with
	 * WordPress's own options in one query, not one query each. Each plugin lists
	 * them on the `quiet_plugins_autoload` filter as [ option => default ]: an
	 * existing row is switched to autoload, a missing one is created with the
	 * default (null = leave missing). Checked on wp-admin page loads against
	 * WordPress' own list of autoloaded options, so it costs nothing when all is
	 * well and heals itself if something saved one of them the slow way.
	 */
	public static function repair_autoload(): void {
		$options = (array) apply_filters( 'quiet_plugins_autoload', array() );
		if ( ! $options || wp_doing_ajax() ) {
			return;
		}
		$loaded = wp_load_alloptions();
		$switch = array();
		foreach ( $options as $name => $default ) {
			$name = (string) $name;
			if ( array_key_exists( $name, $loaded ) ) {
				continue;
			}
			if ( false !== get_option( $name ) ) {
				$switch[ $name ] = true;
			} elseif ( null !== $default ) {
				add_option( $name, $default, '', true );
			}
		}
		if ( $switch && function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( $switch );
		}
	}

	private static function menu_prefs(): array {
		$prefs = get_option( self::MENU_OPTION, array() );
		$prefs = is_array( $prefs ) ? $prefs : array();
		// Before 'auto' existed, saving any Settings form stored 'quiet' without anyone
		// choosing it. Read those as 'auto' once, so a lone plugin gets its own menu item.
		if ( (int) ( $prefs['_v'] ?? 0 ) < 2 && is_admin() ) {
			foreach ( $prefs as $slug => $row ) {
				if ( is_array( $row ) && 'quiet' === ( $row['where'] ?? '' ) ) {
					$prefs[ $slug ]['where'] = 'auto';
				}
			}
			$prefs['_v'] = 2;
			update_option( self::MENU_OPTION, $prefs, true );
		}
		return $prefs;
	}

	/** What the person picked: auto, quiet, top, settings or tools. */
	public static function choice( string $slug ): string {
		$where = (string) ( self::menu_prefs()[ $slug ]['where'] ?? 'auto' );
		return in_array( $where, self::PLACES, true ) ? $where : 'auto';
	}

	/** Where a plugin lives in the admin menu right now: quiet, top, settings or tools. */
	public static function place( string $slug ): string {
		$where = self::choice( $slug );
		if ( 'auto' === $where ) {
			// Alone, a "Quiet Plugins" menu only hides the plugin from someone who doesn't know the name.
			return count( self::products() ) > 1 ? 'quiet' : 'top';
		}
		return $where;
	}

	/** The admin file a place hangs under (for menu highlighting). */
	private static function parent_of( string $slug ): string {
		switch ( self::place( $slug ) ) {
			case 'top':
				return $slug;
			case 'settings':
				return 'options-general.php';
			case 'tools':
				return 'tools.php';
		}
		return self::MENU;
	}

	/**
	 * Under Settings, WordPress prints its own "Settings saved." after options.php
	 * (wp-admin/options-head.php). Plugins skip theirs then, so it doesn't show twice.
	 */
	public static function wp_shows_saved_notice(): bool {
		return 'options-general.php' === ( $GLOBALS['parent_file'] ?? '' );
	}

	/** Products that still sit inside the Quiet Plugins menu. */
	private static function inside( array $products ): array {
		return array_filter( $products, static fn( $slug ) => 'quiet' === self::place( (string) $slug ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * The "In the admin menu" rows for a plugin's Settings form. They post their own
	 * fields and nonce, and save_menu_prefs() picks them up whatever form they're in.
	 * The name field only shows when the product allows renaming ('rename' => true).
	 */
	public static function menu_fields( string $slug ): void {
		$p = self::products()[ $slug ] ?? null;
		if ( ! $p || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$where  = self::choice( $slug );
		$custom = (string) ( self::menu_prefs()[ $slug ]['name'] ?? '' );
		$places = array(
			'auto'     => __( 'On its own, or under Quiet Plugins when you have more than one', 'linkhound-broken-link-checker' ),
			'quiet'    => __( 'Always under Quiet Plugins', 'linkhound-broken-link-checker' ),
			'top'      => __( 'Always as its own menu item', 'linkhound-broken-link-checker' ),
			'settings' => __( 'Under Settings', 'linkhound-broken-link-checker' ),
			'tools'    => __( 'Under Tools', 'linkhound-broken-link-checker' ),
		);
		?>
		<h2><?php esc_html_e( 'In the admin menu', 'linkhound-broken-link-checker' ); ?></h2>
		<input type="hidden" name="quiet_plugins_menu_slug" value="<?php echo esc_attr( $slug ); ?>">
		<?php wp_nonce_field( 'quiet_plugins_menu_' . $slug, 'quiet_plugins_menu_nonce', false ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="qp-menu-where"><?php esc_html_e( 'Where to find it', 'linkhound-broken-link-checker' ); ?></label></th>
				<td>
					<select id="qp-menu-where" name="quiet_plugins_menu_where">
						<?php foreach ( $places as $value => $text ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $where, $value ); ?>><?php echo esc_html( $text ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Keep it with your other Quiet Plugins, or put it where you look for this kind of tool.', 'linkhound-broken-link-checker' ); ?></p>
				</td>
			</tr>
			<?php if ( ! empty( $p['rename'] ) ) : ?>
				<tr>
					<th scope="row"><label for="qp-menu-name"><?php esc_html_e( 'Name in the menu', 'linkhound-broken-link-checker' ); ?></label></th>
					<td>
						<input type="text" id="qp-menu-name" name="quiet_plugins_menu_name" class="regular-text" maxlength="40" value="<?php echo esc_attr( $custom ); ?>" placeholder="<?php echo esc_attr( $p['name'] ); ?>">
						<p class="description">
							<?php
							/* translators: %s: the plugin's own name. */
							echo esc_html( sprintf( __( 'Call it what it does, like "Broken links" or "Page order". Leave empty to keep "%s". Only changes what people see in wp-admin.', 'linkhound-broken-link-checker' ), $p['name'] ) );
							?>
						</p>
					</td>
				</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	public static function save_menu_prefs(): void {
		if ( ! isset( $_POST['quiet_plugins_menu_slug'], $_POST['quiet_plugins_menu_nonce'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['quiet_plugins_menu_nonce'] ) ), 'quiet_plugins_menu_' . sanitize_key( wp_unslash( $_POST['quiet_plugins_menu_slug'] ) ) ) ) {
			return;
		}
		$slug = sanitize_key( wp_unslash( $_POST['quiet_plugins_menu_slug'] ) );
		$p    = self::products()[ $slug ] ?? null;
		if ( ! $p ) {
			return;
		}
		$prefs = self::menu_prefs();
		$row   = is_array( $prefs[ $slug ] ?? null ) ? $prefs[ $slug ] : array();
		$where = isset( $_POST['quiet_plugins_menu_where'] ) ? sanitize_key( wp_unslash( $_POST['quiet_plugins_menu_where'] ) ) : 'auto';

		$row['where'] = in_array( $where, self::PLACES, true ) ? $where : 'auto';
		// A product that switched renaming off keeps whatever name was stored before.
		if ( ! empty( $p['rename'] ) && isset( $_POST['quiet_plugins_menu_name'] ) ) {
			$row['name'] = mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['quiet_plugins_menu_name'] ) ) ), 0, 40 );
		}
		$prefs[ $slug ] = $row;
		update_option( self::MENU_OPTION, $prefs );
		self::$cache = null;
	}

	/**
	 * The menu shows Home and one entry per plugin, nothing else. Extra pages that
	 * other code hangs under it (an add-on's own screens) stay reachable, they just aren't listed: they belong inside their plugin.
	 */
	public static function tidy_menu(): void {
		global $submenu;
		// Every plugin moved out: the menu itself goes. It stays registered (and is only
		// removed here, after the access check) so Home and add-on pages keep working.
		if ( ! self::inside( self::visible_products() ) ) {
			remove_menu_page( self::MENU );
			// Its submenu too: WordPress looks up a page's parent there after our
			// parent_file filter, and would undo the highlight of the plugin's new place.
			unset( $submenu[ self::MENU ] );
			return;
		}
		if ( empty( $submenu[ self::MENU ] ) ) {
			return;
		}
		$keep = array_merge( array( self::MENU ), array_keys( self::inside( self::products() ) ) );
		foreach ( $submenu[ self::MENU ] as $i => $item ) {
			if ( ! in_array( (string) ( $item[2] ?? '' ), $keep, true ) ) {
				unset( $submenu[ self::MENU ][ $i ] );
			}
		}
	}

	/** On a hidden page, which plugin does it belong to? linkhound-pro-account -> linkhound. */
	private static function owner_of_current_page(): string {
		global $plugin_page;
		$page = (string) $plugin_page;
		if ( '' === $page || self::MENU === $page || isset( self::products()[ $page ] ) ) {
			return '';
		}
		$best = '';
		foreach ( self::products() as $slug => $p ) {
			if ( str_starts_with( $page, $slug . '-' ) && strlen( $slug ) > strlen( $best ) ) {
				$best = $slug;
			}
		}
		return $best;
	}

	public static function parent_file( $file ) {
		$owner = self::owner_of_current_page();
		return $owner ? self::parent_of( $owner ) : $file;
	}

	public static function submenu_file( $file ) {
		$owner = self::owner_of_current_page();
		return $owner ? $owner : $file;
	}

	/** Every Quiet Plugin that registered itself, in menu order. */
	public static function products(): array {
		if ( null !== self::$cache && did_action( 'admin_menu' ) ) {
			return self::$cache;
		}
		$out = array();
		foreach ( (array) apply_filters( 'quiet_plugins_products', array() ) as $slug => $p ) {
			if ( empty( $p['name'] ) || empty( $p['render'] ) ) {
				continue;
			}
			$out[ sanitize_key( $slug ) ] = wp_parse_args(
				$p,
				array(
					'icon'    => '',
					'tint'    => '#eaf1ff',
					'ink'     => '#1a43ab',
					'cap'     => 'manage_options',
					'order'   => 50,
					'summary' => null,
					'badge'   => 0,
					'color'   => '#2457d6', // Report accent: dark enough for text on white.
					'pro'      => array(), // url, title, features[], active (the Pro add-on sets active).
					'rename'   => true, // Own menu name (free in every Quiet Plugin). A product may set false to opt out.
					'dashicon' => 'dashicons-admin-generic', // Used when it's its own top-level menu item.
					'file'     => '', // The plugin's main file: "Open" link, open after activation.
					'search'   => '', // Extra words for the command search, like "broken links".
				)
			);
			// 'label' is what people see in wp-admin; 'name' stays the plugin's own name
			// (reports, emails, the Pro card).
			$key                  = sanitize_key( $slug );
			$custom               = (string) ( self::menu_prefs()[ $key ]['name'] ?? '' );
			$out[ $key ]['label'] = ( ! empty( $out[ $key ]['rename'] ) && '' !== $custom ) ? $custom : $out[ $key ]['name'];
		}
		uasort( $out, static fn( $a, $b ) => (int) $a['order'] <=> (int) $b['order'] );
		self::$cache = $out;
		return $out;
	}

	/** Products the current user may open. */
	public static function visible_products(): array {
		return array_filter( self::products(), static fn( $p ) => current_user_can( $p['cap'] ) );
	}

	public static function menu(): void {
		$visible = self::visible_products();
		if ( ! $visible ) {
			return;
		}
		// The menu uses a capability this person actually has, so an editor who may
		// only read the activity log still gets the menu (with just that in it).
		$cap = current_user_can( 'manage_options' ) ? 'manage_options' : reset( $visible )['cap'];

		$badges = array();
		$total  = 0;
		foreach ( $visible as $slug => $p ) {
			// The plugin's own count ("2 broken links") plus any update waiting for it.
			$badges[ $slug ] = max( 0, (int) ( is_callable( $p['badge'] ) ? call_user_func( $p['badge'] ) : $p['badge'] ) ) + count( self::updates( $slug ) );
			if ( 'quiet' === self::place( $slug ) ) {
				$total += $badges[ $slug ]; // Only what's inside counts on "Quiet Plugins".
			}
		}

		add_menu_page( 'Quiet Plugins', 'Quiet Plugins' . self::badge( $total ), $cap, self::MENU, array( __CLASS__, 'render_home' ), self::menu_icon(), '80.5' );
		self::$hooks['home'] = (string) add_submenu_page( self::MENU, 'Quiet Plugins', __( 'Home', 'linkhound-broken-link-checker' ), $cap, self::MENU, array( __CLASS__, 'render_home' ) );

		foreach ( self::products() as $slug => $p ) {
			$title = $p['label'];
			$item  = esc_html( $title ) . self::badge( $badges[ $slug ] ?? 0 ); // WordPress prints menu titles as HTML.
			switch ( self::place( $slug ) ) {
				case 'top':
					$hook = add_menu_page( $title, $item, $p['cap'], $slug, $p['render'], $p['dashicon'], (string) ( 80.5 + (int) $p['order'] / 1000 ) );
					break;
				case 'settings':
					$hook = add_submenu_page( 'options-general.php', $title, $item, $p['cap'], $slug, $p['render'] );
					break;
				case 'tools':
					$hook = add_submenu_page( 'tools.php', $title, $item, $p['cap'], $slug, $p['render'] );
					break;
				default:
					$hook = add_submenu_page( self::MENU, $title, $item, $p['cap'], $slug, $p['render'] );
			}
			self::$hooks[ $slug ] = (string) $hook;
		}
	}

	/**
	 * Updates waiting for a product's plugins (the free plugin and its Pro), from
	 * WordPress's own update check: [ [ 'name' => 'LinkHound Pro', 'version' => '0.3.0' ], ... ].
	 * Empty for people who can't update plugins.
	 */
	public static function updates( string $slug ): array {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return array();
		}
		$check = get_site_transient( 'update_plugins' );
		if ( ! is_object( $check ) || empty( $check->response ) ) {
			return array();
		}
		$out = array();
		foreach ( self::own_plugins() as $file => $folder ) {
			if ( ( $folder === $slug || str_starts_with( $folder, $slug . '-' ) ) && isset( $check->response[ $file ] ) ) {
				$name  = (string) ( get_plugins()[ $file ]['Name'] ?? $folder );
				$out[] = array(
					'name'    => trim( explode( ' - ', $name )[0] ),
					'version' => (string) ( $check->response[ $file ]->new_version ?? '' ),
				);
			}
		}
		return $out;
	}

	/** WordPress's Plugins screen, showing only our plugins that have an update. */
	public static function update_url(): string {
		return add_query_arg(
			array(
				'plugin_status' => 'upgrade',
				's'             => rawurlencode( self::PLUGINS_SEARCH ),
			),
			admin_url( 'plugins.php' )
		);
	}

	/** Prints "Update available: LinkHound Pro 0.3.0" as a link to the update (nothing when there is none). */
	public static function print_update_notice( string $slug ): void {
		$updates = self::updates( $slug );
		if ( ! $updates ) {
			return;
		}
		$parts = array();
		foreach ( $updates as $u ) {
			$parts[] = trim( $u['name'] . ' ' . $u['version'] );
		}
		printf(
			'<a class="qp-update" href="%1$s"><span class="dashicons dashicons-update" aria-hidden="true"></span>%2$s</a>',
			esc_url( self::update_url() ),
			/* translators: %s: plugin name and new version, e.g. "LinkHound 0.3.1". */
			esc_html( sprintf( _n( 'Update available: %s', 'Updates available: %s', count( $parts ), 'linkhound-broken-link-checker' ), implode( ', ', $parts ) ) )
		);
	}

	/** WordPress's own count bubble, the same one Plugins and Comments use. */
	private static function badge( int $n ): string {
		return $n > 0 ? ' <span class="awaiting-mod"><span class="pending-count">' . (int) $n . '</span></span>' : '';
	}

	/** The admin page hook of a product's screen ('' before admin_menu). */
	public static function hook( string $slug ): string {
		return self::$hooks[ $slug ] ?? '';
	}

	/**
	 * Is there a Quiet Plugins Home to go back to? The menu disappears when every
	 * plugin was moved elsewhere (own menu item, Settings, Tools).
	 */
	public static function home_available(): bool {
		foreach ( self::visible_products() as $slug => $p ) {
			if ( 'quiet' === self::place( $slug ) ) {
				return true;
			}
		}
		// No menu, but an add-on's Home tab (settings export) must stay reachable.
		return count( (array) apply_filters( 'quiet_plugins_home_tabs', array( 'overview' => '' ) ) ) > 1;
	}

	/** Link to a product's screen. Safe to call anywhere, cron and email included. */
	public static function url( string $slug = self::MENU, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	public static function assets( $hook ): void {
		// Our screens, and hidden pages that belong to one of our plugins (an add-on's own pages).
		if ( ! in_array( $hook, self::$hooks, true ) && '' === self::owner_of_current_page() ) {
			return;
		}
		self::enqueue_style();
	}

	/** The shared stylesheet on any other screen, e.g. for a Together moment in a notice on Pages. */
	public static function enqueue_style(): void {
		wp_enqueue_style( 'quiet-plugins-core', self::$url . 'assets/quiet.css', array(), self::$version );
	}

	/**
	 * The tinted header each screen starts with. The headline is the one thing to
	 * know right now, in plain words ("3 links need you").
	 *
	 * @param array $actions Optional: [ ['label' => '', 'url' => '', 'primary' => bool], ... ]. Leave
	 *                       'url' out and give an 'id' for a script-driven <button> instead of a link.
	 */
	public static function header( string $slug, string $headline, string $subline = '', array $actions = array() ): void {
		$p = self::products()[ $slug ] ?? null;
		if ( self::MENU === $slug ) {
			$p = array(
				'name' => 'Quiet Plugins',
				'icon' => self::$url . 'assets/quiet-plugins.svg',
				'tint' => '#eaf1ff',
				'ink'  => '#1a43ab',
			);
		}
		if ( ! $p ) {
			return;
		}
		?>
		<header class="qp-hero" style="--qp-tint: <?php echo esc_attr( $p['tint'] ); ?>; --qp-hue: <?php echo esc_attr( $p['ink'] ); ?>;">
			<?php if ( $p['icon'] ) : ?>
				<img class="qp-hero-icon" src="<?php echo esc_url( $p['icon'] ); ?>" alt="" width="56" height="56">
			<?php endif; ?>
			<div class="qp-hero-text">
				<p class="qp-eyebrow">
					<?php if ( self::MENU !== $slug && self::home_available() ) : ?>
						<a class="qp-eyebrow-home" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Quiet Plugins', 'linkhound-broken-link-checker' ); ?></a>
						<span class="qp-eyebrow-sep" aria-hidden="true">&rsaquo;</span>
					<?php endif; ?>
					<?php echo esc_html( $p['label'] ?? $p['name'] ); ?>
				</p>
				<h1><?php echo esc_html( $headline ); ?></h1>
				<?php if ( '' !== $subline ) : ?>
					<p class="qp-subline"><?php echo esc_html( $subline ); ?></p>
				<?php endif; ?>
			</div>
			<?php
			$help   = self::help_url( $slug );
			$update = self::MENU !== $slug && self::updates( $slug );
			if ( $actions || '' !== $help || $update ) :
				?>
				<div class="qp-hero-actions">
					<?php
					if ( $update ) {
						self::print_update_notice( $slug );
					}
					?>
					<?php if ( '' !== $help ) : ?>
						<a class="qp-help" href="<?php echo esc_url( $help ); ?>" target="_blank" rel="noopener noreferrer">
							<span class="dashicons dashicons-editor-help" aria-hidden="true"></span>
							<?php
							/* translators: %s: plugin name. */
							echo esc_html( sprintf( __( 'How to use %s', 'linkhound-broken-link-checker' ), $p['name'] ) );
							?>
							<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'linkhound-broken-link-checker' ); ?></span>
						</a>
					<?php endif; ?>
					<?php foreach ( $actions as $a ) : ?>
						<?php $class = 'qp-btn' . ( empty( $a['primary'] ) ? '' : ' qp-btn-primary' ); ?>
						<?php if ( empty( $a['url'] ) ) : ?>
							<button type="button" class="<?php echo esc_attr( $class ); ?>" id="<?php echo esc_attr( (string) ( $a['id'] ?? '' ) ); ?>"><?php echo esc_html( $a['label'] ); ?></button>
						<?php else : ?>
							<a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $a['url'] ); ?>"><?php echo esc_html( $a['label'] ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</header>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * "Better together" items, one group per plugin whose feature it is (the item's
	 * 'lead'; old items without one count for their last product). Each group shows
	 * that plugin's icon first, then every plugin it works with, and lists what
	 * they do together, so three plugins working together are one row, not three.
	 *
	 * @return array<int, array{title: string, icons: string[], items: array}>
	 */
	public static function together_groups( array $together, array $cards ): array {
		$groups = array();
		foreach ( $together as $t ) {
			$products = array_values( array_filter( (array) ( $t['products'] ?? array() ), static fn( $s ) => isset( $cards[ $s ] ) ) );
			if ( ! $products ) {
				continue;
			}
			$lead = (string) ( $t['lead'] ?? end( $products ) );
			if ( ! isset( $groups[ $lead ] ) ) {
				$groups[ $lead ] = array(
					'products' => array( $lead ),
					'items'    => array(),
				);
			}
			$groups[ $lead ]['products'] = array_values( array_unique( array_merge( $groups[ $lead ]['products'], $products ) ) );
			$groups[ $lead ]['items'][]  = $t;
		}
		$out = array();
		foreach ( $groups as $lead => $g ) {
			$partners = array();
			$icons    = array();
			foreach ( $g['products'] as $slug ) {
				if ( $slug === $lead || ! isset( $cards[ $slug ] ) ) {
					continue;
				}
				$partners[] = (string) ( $cards[ $slug ]['name'] ?? $slug );
				if ( ! empty( $cards[ $slug ]['icon'] ) ) {
					$icons[] = $cards[ $slug ]['icon'];
				}
			}
			$name  = (string) ( $cards[ $lead ]['name'] ?? $lead );
			$out[] = array(
				'name'     => $name,
				'icon'     => (string) ( $cards[ $lead ]['icon'] ?? '' ),
				'partners' => $icons,
				/* translators: 1: a plugin, 2: the plugins it works with, e.g. "LinkHound and PeckOrder". */
				'title'    => sprintf( __( '%1$s works with %2$s', 'linkhound-broken-link-checker' ), $name, wp_sprintf_l( '%l', $partners ) ),
				'items'    => $g['items'],
			);
		}
		return $out;
	}

	/**
	 * The plugin's how-to page (product key 'help'), optionally at a section:
	 * help_url( 'meerscout', 'placeholders' ). Empty when the product has none.
	 */
	public static function help_url( string $slug, string $section = '' ): string {
		$url = (string) ( self::products()[ $slug ]['help'] ?? '' );
		if ( '' === $url ) {
			return '';
		}
		return '' !== $section ? $url . '#' . sanitize_title( $section ) : $url;
	}

	/**
	 * Segmented tabs.
	 *
	 * @param array<string, string> $tabs id => label.
	 * @param callable              $url  fn( string $id ): string.
	 * @param \Closure|array|null   $aside Prints something for this tab on the tabs' line (it does its own escaping).
	 */
	public static function tabs( array $tabs, string $current, callable $url, string $label = '', $aside = null ): void {
		$aside = ( $aside instanceof \Closure || is_array( $aside ) ) && is_callable( $aside ) ? $aside : null;
		if ( count( $tabs ) < 2 ) {
			if ( $aside ) {
				call_user_func( $aside );
			}
			return;
		}
		if ( $aside ) {
			// Something for this tab, like a "Scan now" button, on the tabs' line at the right.
			echo '<div class="qp-tabs-row">';
		}
		echo '<nav class="qp-tabs" aria-label="' . esc_attr( $label ) . '">';
		foreach ( $tabs as $id => $text ) {
			$active = $id === $current;
			printf(
				'<a class="qp-tab%s" href="%s"%s>%s</a>',
				$active ? ' is-active' : '',
				esc_url( $url( (string) $id ) ),
				$active ? ' aria-current="page"' : '',
				esc_html( $text )
			);
		}
		echo '</nav>';
		if ( $aside ) {
			echo '<div class="qp-tabs-aside">';
			call_user_func( $aside );
			echo '</div></div>';
		}
	}

	/**
	 * The one tab order every Quiet Plugin uses, so people always know where to look:
	 * the main view, then the plugin's own feature tabs, then Alerts, Reports,
	 * Settings and License, in that order (whichever of them exist).
	 */
	public static function order_tabs( array $tabs ): array {
		$tail = array( 'alerts', 'reports', 'settings', 'license' );
		$main = array_slice( $tabs, 0, 1, true );
		$mid  = array();
		$end  = array();
		foreach ( array_slice( $tabs, 1, null, true ) as $id => $label ) {
			if ( in_array( (string) $id, $tail, true ) ) {
				$end[ $id ] = $label;
			} else {
				$mid[ $id ] = $label;
			}
		}
		uksort( $end, static fn( $a, $b ) => array_search( (string) $a, $tail, true ) <=> array_search( (string) $b, $tail, true ) );
		return $main + $mid + $end;
	}

	/**
	 * Hidden first submit button for forms with extra "Save and ..." buttons:
	 * pressing Enter in a field then just saves, instead of sending a test.
	 */
	public static function default_submit(): void {
		echo '<button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true">' . esc_html__( 'Save Changes', 'linkhound-broken-link-checker' ) . '</button>';
	}

	/** Whether pro_card() would show anything (Pro not installed). */
	public static function has_pro_card( string $slug ): bool {
		$p   = self::products()[ $slug ] ?? null;
		$pro = is_array( $p['pro'] ?? null ) ? $p['pro'] : array();
		return $pro && empty( $pro['active'] ) && ! empty( $pro['url'] );
	}

	/**
	 * The Settings tab layout: the settings panel ($main prints it), with the
	 * "what Pro adds" card beside it on the right when Pro isn't installed, so it's
	 * seen without scrolling. On narrow screens the card goes below.
	 */
	public static function settings_layout( string $slug, callable $main ): void {
		if ( ! self::has_pro_card( $slug ) ) {
			call_user_func( $main );
			return;
		}
		echo '<div class="qp-with-aside"><div class="qp-main">';
		call_user_func( $main );
		echo '</div><aside class="qp-aside">';
		self::pro_card( $slug );
		echo '</aside></div>';
	}

	/**
	 * A calm "what Pro adds" card for the free plugin's Settings tab. Shows only
	 * when the product says it has a Pro version and that Pro isn't active.
	 * No notices, no pop-ups, nothing outside our own screen.
	 */
	public static function pro_card( string $slug ): void {
		if ( ! self::has_pro_card( $slug ) ) {
			return;
		}
		$p   = self::products()[ $slug ];
		$pro = $p['pro'];
		?>
		<section class="qp-card qp-pro-card">
			<p class="qp-eyebrow"><?php echo esc_html( $p['name'] . ' Pro' ); ?></p>
			<?php if ( ! empty( $pro['title'] ) ) : ?>
				<h2><?php echo esc_html( $pro['title'] ); ?></h2>
			<?php endif; ?>
			<?php if ( ! empty( $pro['features'] ) ) : ?>
				<ul>
					<?php foreach ( (array) $pro['features'] as $f ) : ?>
						<li><?php echo esc_html( (string) $f ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<a class="qp-btn" href="<?php echo esc_url( $pro['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See what Pro adds', 'linkhound-broken-link-checker' ); ?></a>
		</section>
		<?php
	}

	/** "Good evening, Anna", by the site's clock, with the person's first name when there is one. */
	public static function greeting(): string {
		$user = wp_get_current_user();
		$name = trim( (string) ( $user->first_name ?? '' ) );
		$name = '' !== $name ? $name : trim( (string) ( $user->display_name ?? '' ) );
		$hour = (int) wp_date( 'G' );
		if ( $hour >= 5 && $hour < 12 ) {
			$hello = __( 'Good morning', 'linkhound-broken-link-checker' );
		} elseif ( $hour >= 12 && $hour < 18 ) {
			$hello = __( 'Good afternoon', 'linkhound-broken-link-checker' );
		} else {
			$hello = __( 'Good evening', 'linkhound-broken-link-checker' );
		}
		/* translators: 1: "Good morning" etc., 2: the person's first name. */
		return '' !== $name ? sprintf( __( '%1$s, %2$s', 'linkhound-broken-link-checker' ), $hello, $name ) : $hello;
	}

	public static function render_home(): void {
		$visible = self::visible_products();
		$cards   = array();
		$alerts  = array();
		foreach ( $visible as $slug => $p ) {
			$sum = is_callable( $p['summary'] ) ? (array) call_user_func( $p['summary'] ) : array();
			if ( ! empty( $sum['attention'] ) ) {
				$alerts[] = (string) $sum['attention'];
			}
			$cards[ $slug ] = $p + array( 'sum' => $sum );
		}

		// A calm hello; what needs a look goes underneath, the cards have the details.
		$headline = self::greeting();
		$subline  = $alerts
			/* translators: %s: things that need attention, e.g. "3 broken links". */
			? sprintf( __( '%s could use a look. Everything else is quiet.', 'linkhound-broken-link-checker' ), implode( ', ', $alerts ) )
			: __( 'All quiet. Everything from Quiet Plugins on this site, in one place.', 'linkhound-broken-link-checker' );
		$together = (array) apply_filters( 'quiet_plugins_together', array() );

		/**
		 * Tabs on Quiet Plugins > Home, after "Overview". Add-ons add [ id => label ] and
		 * render through the quiet_plugins_home_tab_{id} action. One tab = no tab bar.
		 *
		 * @param array<string, string> $tabs Tabs so far.
		 */
		$tabs = (array) apply_filters( 'quiet_plugins_home_tabs', array( 'overview' => __( 'Overview', 'linkhound-broken-link-checker' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';
		?>
		<div class="wrap qp-wrap">
			<?php self::header( self::MENU, $headline, $subline ); ?>
			<div class="qp-body">
				<?php self::tabs( $tabs, $tab, static fn( string $id ): string => 'overview' === $id ? self::url() : self::url( self::MENU, array( 'tab' => $id ) ), __( 'Quiet Plugins', 'linkhound-broken-link-checker' ) ); ?>
				<?php if ( 'overview' !== $tab ) : ?>
					<?php
					/** Renders an add-on's Home tab (see quiet_plugins_home_tabs). */
					do_action( 'quiet_plugins_home_tab_' . $tab );
					?>
				</div>
			</div>
					<?php
					return;
				endif;
				?>
				<h2 class="qp-section-title"><?php esc_html_e( 'Installed plugins', 'linkhound-broken-link-checker' ); ?></h2>
				<div class="qp-products">
					<?php foreach ( $cards as $slug => $c ) : ?>
						<section class="qp-card qp-product">
							<div class="qp-product-head">
								<?php if ( $c['icon'] ) : ?>
									<img src="<?php echo esc_url( $c['icon'] ); ?>" alt="" width="52" height="52">
								<?php endif; ?>
								<div class="qp-product-name">
									<h2>
										<?php echo esc_html( $c['label'] ); ?>
										<?php if ( ! empty( $c['pro']['active'] ) ) : ?>
											<span class="qp-pill qp-pill-pro">Pro</span>
										<?php endif; ?>
									</h2>
									<?php if ( ! empty( $c['sum']['line'] ) ) : ?>
										<p><?php echo esc_html( $c['sum']['line'] ); ?></p>
									<?php endif; ?>
								</div>
								<a class="qp-btn" href="<?php echo esc_url( self::url( $slug ) ); ?>"><?php esc_html_e( 'Open', 'linkhound-broken-link-checker' ); ?></a>
							</div>
							<?php if ( ! empty( $c['sum']['stats'] ) ) : ?>
								<dl class="qp-stats">
									<?php foreach ( (array) $c['sum']['stats'] as $stat ) : ?>
										<div<?php echo empty( $stat[2] ) ? '' : ' class="is-' . esc_attr( $stat[2] ) . '"'; ?>>
											<dt><?php echo esc_html( $stat[1] ); ?></dt>
											<?php if ( ! empty( $stat[3] ) ) : // Optional 4th item: where the number leads. ?>
											<dd><a href="<?php echo esc_url( (string) $stat[3] ); ?>"><?php echo esc_html( $stat[0] ); ?></a></dd>
										<?php else : ?>
											<dd><?php echo esc_html( $stat[0] ); ?></dd>
										<?php endif; ?>
										</div>
									<?php endforeach; ?>
								</dl>
							<?php endif; ?>
							<?php self::print_update_notice( $slug ); ?>
							<?php if ( ! empty( $c['pro']['url'] ) && empty( $c['pro']['active'] ) ) : ?>
								<p class="qp-pro-line"><a href="<?php echo esc_url( $c['pro']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( /* translators: %s: plugin name. */ __( 'Get more with %s Pro', 'linkhound-broken-link-checker' ), $c['name'] ) ); ?></a></p>
							<?php endif; ?>
						</section>
					<?php endforeach; ?>
				</div>

				<?php if ( $together ) : ?>
					<section class="qp-card qp-together">
						<h2><?php esc_html_e( 'Better together', 'linkhound-broken-link-checker' ); ?></h2>
						<p class="qp-muted"><?php esc_html_e( 'Because these plugins are installed side by side, they share a few things.', 'linkhound-broken-link-checker' ); ?></p>
						<ul>
							<?php foreach ( self::together_groups( $together, $cards ) as $g ) : ?>
								<li class="qp-together-group">
									<span class="qp-together-icons" aria-hidden="true">
										<span class="qp-together-lead">
											<?php if ( '' !== $g['icon'] ) : ?>
												<img src="<?php echo esc_url( $g['icon'] ); ?>" alt="" width="36" height="36">
											<?php endif; ?>
										</span>
										<svg class="qp-together-join" viewBox="0 0 24 24" width="18" height="18"><path d="M8 12h8M12 8v8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
										<span class="qp-together-partners">
											<?php foreach ( $g['partners'] as $src ) : ?>
												<img src="<?php echo esc_url( $src ); ?>" alt="" width="30" height="30">
											<?php endforeach; ?>
										</span>
									</span>
									<span class="qp-together-text">
										<strong><?php echo esc_html( $g['name'] ); ?><span class="screen-reader-text"> (<?php echo esc_html( $g['title'] ); ?>)</span></strong>
										<span class="qp-together-items">
											<?php foreach ( $g['items'] as $t ) : ?>
												<span class="qp-together-item">
													<b><?php echo esc_html( (string) ( $t['title'] ?? '' ) ); ?></b>
													<?php echo esc_html( (string) ( $t['text'] ?? '' ) ); ?>
												</span>
											<?php endforeach; ?>
										</span>
									</span>
									<span class="qp-pill"><?php esc_html_e( 'On', 'linkhound-broken-link-checker' ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					</section>
				<?php endif; ?>

				<?php
				/**
				 * Extra sections at the bottom of Quiet Plugins > Home (add-ons use this,
				 * e.g. for shared settings).
				 */
				do_action( 'quiet_plugins_home_sections' );
				?>
				<p class="qp-contact">
					<?php esc_html_e( 'A question, a problem or an idea?', 'linkhound-broken-link-checker' ); ?>
					<a href="<?php echo esc_url( self::contact_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Write to me', 'linkhound-broken-link-checker' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'linkhound-broken-link-checker' ); ?></span></a>
				</p>
			</div>
		</div>
		<?php
	}

	/** The moon, one colour, so WordPress can tint it like its own menu icons. */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><path fill="black" d="M40 12a21 21 0 1 0 12 32 17 17 0 1 1-12-32z"/><circle fill="black" cx="46" cy="20" r="4"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- menu icon, the documented way.
	}
}
