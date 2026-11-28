<?php
/**
 * Bring settings over from Broken Link Checker, once.
 *
 * Only shows when that plugin's settings are still in the database. Reads its
 * "exclude links containing" list and its notification email, shows exactly what
 * would change, and imports on one click. Nothing is read from it otherwise.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Blc_Import {

	// Set once the admin imported or said no thanks: the box doesn't come back.
	const DONE = 'linkhound_blc_imported';

	// Its settings live in one of these, stored as JSON (the second one by older versions).
	const SOURCES = array( 'wsblc_general_options', 'wsblc_options' );

	public static function init(): void {
		add_action( 'admin_post_linkhound_blc_import', array( __CLASS__, 'handle' ) );
	}

	/** Broken Link Checker's general settings, or null when there are none. */
	public static function source(): ?array {
		foreach ( self::SOURCES as $name ) {
			$raw = get_option( $name );
			if ( is_string( $raw ) && '' !== $raw ) {
				$raw = json_decode( $raw, true );
			}
			if ( is_array( $raw ) && $raw ) {
				return $raw;
			}
		}
		return null;
	}

	/**
	 * What an import would change, or null when there is nothing to bring over.
	 *
	 * @param array|null $source Settings to read (tests pass their own). Default: source().
	 */
	public static function plan( ?array $source = null ): ?array {
		$source = $source ?? self::source();
		if ( ! $source ) {
			return null;
		}
		$settings = Settings::all();
		$current  = Settings::excluded_hosts( $settings );
		$hosts    = array();
		$widened  = array(); // host => the entry it came from, when that entry was more than a domain.
		$skipped  = array();

		foreach ( (array) ( $source['exclusion_list'] ?? array() ) as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			$host = self::host_of( $entry );
			if ( '' === $host ) {
				$skipped[] = $entry;
				continue;
			}
			if ( in_array( $host, $current, true ) || in_array( $host, $hosts, true ) ) {
				continue;
			}
			$hosts[] = $host;
			if ( strtolower( $entry ) !== $host ) {
				$widened[ $host ] = $entry;
			}
		}

		$email = sanitize_email( (string) ( $source['notification_email_address'] ?? '' ) );
		$email = ( '' !== $email && $email !== $settings['email_to'] ) ? $email : '';
		$off   = array_key_exists( 'send_email_notifications', $source ) && empty( $source['send_email_notifications'] ) && ! empty( $settings['email_digest'] );

		if ( ! $hosts && '' === $email && ! $off ) {
			return null;
		}
		return array(
			'hosts'   => $hosts,
			'widened' => $widened,
			'skipped' => $skipped,
			'email'   => $email,
			'off'     => $off,
		);
	}

	/**
	 * The domain in one of its entries, or '' when the entry isn't a domain or an address.
	 * It matches parts of addresses ("/wp-content/"), LinkHound skips whole domains.
	 */
	public static function host_of( string $entry ): string {
		$host = Settings::clean_host( $entry );
		return preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host ) ? $host : '';
	}

	/** The box on the Settings tab. Prints nothing when there is nothing to import. */
	public static function print_box(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows "Imported." after our own redirect; nothing is changed.
		if ( isset( $_GET['blc_imported'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Imported from Broken Link Checker. LinkHound applies it right away.', 'linkhound-broken-link-checker' ) . '</p></div>';
		}
		if ( get_option( self::DONE ) ) {
			return;
		}
		$plan = self::plan();
		if ( null === $plan ) {
			return;
		}
		?>
		<div class="notice notice-info inline lh-import">
			<p><strong><?php esc_html_e( 'Moving from Broken Link Checker?', 'linkhound-broken-link-checker' ); ?></strong>
			<?php esc_html_e( 'Its settings are still on this site. LinkHound can bring these over:', 'linkhound-broken-link-checker' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $plan['hosts'] as $host ) : ?>
					<li>
						<?php
						if ( isset( $plan['widened'][ $host ] ) ) {
							/* translators: 1: domain, 2: the entry it came from. */
							echo esc_html( sprintf( __( 'Never check %1$s (from "%2$s": LinkHound skips the whole domain)', 'linkhound-broken-link-checker' ), $host, $plan['widened'][ $host ] ) );
						} else {
							/* translators: %s: domain. */
							echo esc_html( sprintf( __( 'Never check %s', 'linkhound-broken-link-checker' ), $host ) );
						}
						?>
					</li>
				<?php endforeach; ?>
				<?php if ( '' !== $plan['email'] ) : ?>
					<?php /* translators: %s: email address. */ ?>
					<li><?php echo esc_html( sprintf( __( 'Send the weekly email to %s', 'linkhound-broken-link-checker' ), $plan['email'] ) ); ?></li>
				<?php endif; ?>
				<?php if ( $plan['off'] ) : ?>
					<li><?php esc_html_e( 'Turn the weekly email off (emails were off in Broken Link Checker)', 'linkhound-broken-link-checker' ); ?></li>
				<?php endif; ?>
			</ul>
			<?php if ( $plan['skipped'] ) : ?>
				<?php /* translators: %s: comma-separated list of entries. */ ?>
				<p class="description"><?php echo esc_html( sprintf( __( 'Left out, because they are parts of addresses and not domains: %s', 'linkhound-broken-link-checker' ), implode( ', ', $plan['skipped'] ) ) ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="linkhound_blc_import" />
				<?php wp_nonce_field( 'linkhound_blc_import' ); ?>
				<p>
					<button type="submit" name="linkhound_blc" value="import" class="button button-primary"><?php esc_html_e( 'Import', 'linkhound-broken-link-checker' ); ?></button>
					<button type="submit" name="linkhound_blc" value="dismiss" class="button-link"><?php esc_html_e( 'No thanks', 'linkhound-broken-link-checker' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'linkhound-broken-link-checker' ) );
		}
		check_admin_referer( 'linkhound_blc_import' );

		$choice = isset( $_POST['linkhound_blc'] ) ? sanitize_key( wp_unslash( $_POST['linkhound_blc'] ) ) : '';
		$args   = array( 'tab' => 'settings' );
		if ( 'import' === $choice ) {
			self::apply( self::plan() );
			$args['blc_imported'] = 1;
		}
		update_option( self::DONE, time(), false );
		wp_safe_redirect( Admin::url( $args ) );
		exit;
	}

	/**
	 * Write a plan into LinkHound's settings, through the normal save (cleaned and
	 * applied at once, like a save from the Settings tab).
	 */
	public static function apply( ?array $plan ): void {
		if ( null === $plan ) {
			return;
		}
		$s     = Settings::all();
		$hosts = array_merge( Settings::excluded_hosts( $s ), $plan['hosts'] );
		Settings::save(
			array(
				'post_types'     => $s['post_types'],
				'check_external' => $s['check_external'],
				'check_images'   => $s['check_images'],
				'email_digest'   => $plan['off'] ? 0 : $s['email_digest'],
				'email_to'       => '' !== $plan['email'] ? $plan['email'] : $s['email_to'],
				'excluded_hosts' => implode( "\n", $hosts ),
			)
		);
	}
}
