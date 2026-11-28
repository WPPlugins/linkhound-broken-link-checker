<?php
/**
 * Links outside post content: Elementor pages, ACF fields and nav menus.
 *
 * Each source only switches on when its plugin is active. Menus are always there.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Coverage {

	// Bump when a source starts finding links it didn't before, so sites re-parse once.
	const VERSION = '3';
	const OPTION  = 'linkhound_coverage';

	public static function init(): void {
		$active = array( 'menus' );

		if ( Elementor::available() ) {
			Elementor::init();
			$active[] = 'elementor';
		}
		if ( Acf::available() ) {
			Acf::init();
			$active[] = 'acf';
		}
		Menus::init();

		// Existing posts were parsed without these sources. Re-parse once when a source
		// is added (first install, Elementor or ACF activated later).
		$signature = self::VERSION . ':' . implode( ',', $active );
		if ( get_option( self::OPTION ) !== $signature ) {
			update_option( self::OPTION, $signature, true ); // Read on every request.
			Scanner::restart();
		}
	}

	/** Names of the sources that are currently covered, for the settings screen. */
	public static function active_sources(): array {
		$out = array();
		if ( Elementor::available() ) {
			$out[] = 'Elementor';
		}
		if ( Acf::available() ) {
			$out[] = 'ACF';
		}
		$out[] = __( 'Menus', 'linkhound-broken-link-checker' );
		return $out;
	}

	/**
	 * Build a found-link item in the same shape Extractor returns.
	 *
	 * @return array|null Null when the URL isn't something we check.
	 */
	public static function item( string $raw, string $tag, string $anchor, string $field, string $base ): ?array {
		$raw = trim( $raw );
		$url = Extractor::normalize( $raw, $base ?: home_url( '/' ) );
		if ( null === $url ) {
			return null;
		}
		return array(
			'url'    => $url,
			'raw'    => $raw,
			'tag'    => $tag,
			'anchor' => trim( wp_strip_all_tags( $anchor ) ),
			'field'  => $field,
		);
	}

	/** Small grey label after a source in the links table, e.g. "(Elementor)". */
	public static function source_note( string $html, string $note ): string {
		return $html . ' <small class="lh-source-note">(' . esc_html( $note ) . ')</small>';
	}
}
