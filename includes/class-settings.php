<?php
/**
 * Plugin settings (one small option, loaded with WordPress's own).
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'linkhound_settings';

	/** Settings that decide what gets looked at. Changing one takes effect at once. */
	const SCOPE = array( 'post_types', 'check_external', 'check_images', 'excluded_hosts' );

	public static function defaults(): array {
		return array(
			'post_types'     => array( 'post', 'page' ),
			// Off until the admin turns it on: checking means our server visits
			// other people's sites, so that's their call to make.
			'check_external' => 0,
			'check_images'   => 1,
			'email_digest'   => 1,
			'email_to'       => get_option( 'admin_email' ),
			'excluded_hosts' => '',
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * The settings as they are stored this very moment, not the copy this request
	 * started with. The request gate asks here, so a batch that is already running
	 * stops the moment the admin switches something off.
	 */
	public static function live(): array {
		$saved = DB::stored_option( self::OPTION );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function save( array $input ): void {
		$public_types = get_post_types( array( 'public' => true ) );
		$types        = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) ), $public_types ) );

		$clean = array(
			'post_types'     => $types ?: array( 'post', 'page' ),
			'check_external' => empty( $input['check_external'] ) ? 0 : 1,
			'check_images'   => empty( $input['check_images'] ) ? 0 : 1,
			'email_digest'   => empty( $input['email_digest'] ) ? 0 : 1,
			'email_to'       => sanitize_email( (string) ( $input['email_to'] ?? '' ) ) ?: get_option( 'admin_email' ),
			// Stored as clean host names, one per line, so what is shown is what is applied.
			'excluded_hosts' => implode( "\n", self::hosts_from( sanitize_textarea_field( (string) ( $input['excluded_hosts'] ?? '' ) ) ) ),
		);
		self::store( $clean );
	}

	/** Flip a single setting without touching the rest. */
	public static function set( string $key, $value ): void {
		$all         = self::all();
		$all[ $key ] = $value;
		self::store( $all );
	}

	private static function store( array $new ): void {
		$old = self::all();
		update_option( self::OPTION, $new, true ); // Small and read on every request.
		foreach ( self::SCOPE as $key ) {
			if ( self::as_text( $old[ $key ] ?? '' ) !== self::as_text( $new[ $key ] ?? '' ) ) {
				Scanner::scope_changed();
				break;
			}
		}
	}

	/** A setting as text, so 1 and '1' (an older save) count as the same value. */
	private static function as_text( $value ): string {
		return is_array( $value ) ? implode( ',', array_map( 'strval', $value ) ) : (string) $value;
	}

	/** Post types to scan: the ones picked in settings, plus whatever add-ons add. */
	public static function post_types(): array {
		/**
		 * Post types whose content gets scanned, e.g. page builder templates.
		 *
		 * @param string[] $types Post type names from the settings page.
		 */
		$types = (array) apply_filters( 'linkhound_post_types', (array) self::get( 'post_types' ) );
		return array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) ) ?: array( 'post', 'page' );
	}

	/**
	 * The "never check these domains" list as clean host names.
	 *
	 * @param array|null $settings Settings to read from (pass live() at request time). Default: all().
	 */
	public static function excluded_hosts( ?array $settings = null ): array {
		$settings = $settings ?? self::all();
		return self::hosts_from( (string) ( $settings['excluded_hosts'] ?? '' ) );
	}

	private static function hosts_from( string $text ): array {
		$hosts = array_map( array( __CLASS__, 'clean_host' ), (array) preg_split( '/[\s,]+/', $text ) );
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	/**
	 * A host name the way we compare it: lowercase, and nothing but the name. People
	 * paste "https://Example.com/page" or "*.example.com", and both mean example.com.
	 */
	public static function clean_host( string $entry ): string {
		$host = strtolower( trim( $entry ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host ); // Scheme.
		$host = (string) preg_replace( '#[/?\#].*$#', '', $host );             // Path, query, fragment.
		$host = (string) preg_replace( '#^.*@#', '', $host );                  // user:pass@.
		$host = (string) preg_replace( '#:\d+$#', '', $host );                 // Port.
		$host = trim( ltrim( $host, '*' ), '.' );
		// Names with other alphabets are compared in their ASCII form, like a browser sends them.
		if ( '' !== $host && preg_match( '/[^\x20-\x7e]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = is_string( $ascii ) && '' !== $ascii ? strtolower( $ascii ) : $host;
		}
		return $host;
	}

	/**
	 * Is this host, or the domain it belongs to, on the "never check" list?
	 *
	 * @param string   $host     Any host name.
	 * @param string[] $excluded From excluded_hosts().
	 */
	public static function host_excluded( string $host, array $excluded ): bool {
		$host = self::clean_host( $host );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $excluded as $ex ) {
			if ( $host === $ex || str_ends_with( $host, '.' . $ex ) ) {
				return true;
			}
		}
		return false;
	}
}
