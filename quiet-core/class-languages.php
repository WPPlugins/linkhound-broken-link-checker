<?php
/**
 * Multilingual sites: one small answer box for every Quiet Plugin, whichever
 * translation plugin the site uses. Polylang is asked through its pll_*
 * functions, WPML through its documented wpml_* hooks (other plugins that
 * implement those hooks work too). Without either, every method says
 * "no languages" and the plugins behave exactly as on a one-language site.
 *
 * Language codes are the short slugs both plugins use: "en", "sv", "de".
 *
 * @package QuietPlugins
 */

namespace QuietPlugins;

defined( 'ABSPATH' ) || exit;

// This class talks to WPML through WPML's own documented hooks (wpml_*), which by
// design don't carry our prefix.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

class Languages {

	/** 'polylang', 'wpml' or '' (none). */
	public static function plugin(): string {
		if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_get_post_language' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_active_languages' ) ) {
			return 'wpml';
		}
		return '';
	}

	/** True when the site really has more than one language. */
	public static function active(): bool {
		return count( self::all() ) > 1;
	}

	/** code => display name, in the site's own language order. */
	public static function all(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$out = array();
		switch ( self::plugin() ) {
			case 'polylang':
				$slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
				$names = (array) pll_languages_list( array( 'fields' => 'name' ) );
				foreach ( $slugs as $i => $slug ) {
					$out[ (string) $slug ] = (string) ( $names[ $i ] ?? $slug );
				}
				break;
			case 'wpml':
				foreach ( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) as $code => $l ) {
					$out[ (string) $code ] = (string) ( $l['native_name'] ?? $l['translated_name'] ?? $code );
				}
				break;
		}
		// Only cache a real answer: early calls can come before the languages are loaded.
		if ( $out ) {
			$cache = $out;
		}
		return $out;
	}

	public static function name( string $code ): string {
		return self::all()[ $code ] ?? strtoupper( $code );
	}

	public static function default(): string {
		switch ( self::plugin() ) {
			case 'polylang':
				return (string) pll_default_language( 'slug' );
			case 'wpml':
				return (string) apply_filters( 'wpml_default_language', null );
		}
		return '';
	}

	/** The language of the page being shown on the front end ('' without a translation plugin). */
	public static function current(): string {
		switch ( self::plugin() ) {
			case 'polylang':
				return (string) pll_current_language( 'slug' );
			case 'wpml':
				return (string) apply_filters( 'wpml_current_language', null );
		}
		return '';
	}

	/**
	 * The language chosen in the admin's own language filter (Polylang's admin
	 * bar menu, WPML's language switcher). '' when it's set to "all languages".
	 */
	public static function admin_filter(): string {
		switch ( self::plugin() ) {
			case 'polylang':
				$lang = pll_current_language( 'slug' );
				return is_string( $lang ) ? $lang : '';
			case 'wpml':
				$lang = (string) apply_filters( 'wpml_current_language', null );
				return 'all' === $lang ? '' : $lang;
		}
		return '';
	}

	public static function post_type_translated( string $type ): bool {
		switch ( self::plugin() ) {
			case 'polylang':
				return (bool) pll_is_translated_post_type( $type );
			case 'wpml':
				return (bool) apply_filters( 'wpml_is_translated_post_type', false, $type );
		}
		return false;
	}

	public static function taxonomy_translated( string $taxonomy ): bool {
		switch ( self::plugin() ) {
			case 'polylang':
				return (bool) pll_is_translated_taxonomy( $taxonomy );
			case 'wpml':
				return (bool) apply_filters( 'wpml_is_translated_taxonomy', false, $taxonomy );
		}
		return false;
	}

	/** code => that language's home page URL ("/sv/", "?lang=sv" or another domain). */
	public static function home_urls(): array {
		$out = array();
		foreach ( array_keys( self::all() ) as $code ) {
			switch ( self::plugin() ) {
				case 'polylang':
					$out[ $code ] = (string) pll_home_url( $code );
					break;
				case 'wpml':
					$out[ $code ] = (string) apply_filters( 'wpml_permalink', home_url( '/' ), $code, true );
					break;
			}
		}
		return array_filter( $out );
	}

	/** Language of one post ('' when it has none). */
	public static function post_language( int $post_id ): string {
		switch ( self::plugin() ) {
			case 'polylang':
				$lang = pll_get_post_language( $post_id, 'slug' );
				return is_string( $lang ) ? $lang : '';
			case 'wpml':
				$d = apply_filters( 'wpml_post_language_details', null, $post_id );
				return is_array( $d ) && ! empty( $d['language_code'] ) ? (string) $d['language_code'] : '';
		}
		return '';
	}

	/**
	 * Languages of many posts at once: id => code. Polylang keeps languages as
	 * terms, so priming the term cache turns this into one query; WPML caches its
	 * own per-post answers.
	 */
	public static function post_languages( array $ids, string $type ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		if ( 'polylang' === self::plugin() ) {
			update_object_term_cache( $ids, $type );
		}
		foreach ( $ids as $id ) {
			$out[ $id ] = self::post_language( $id );
		}
		return $out;
	}

	/** Language of one term ('' when it has none). */
	public static function term_language( int $term_id, string $taxonomy ): string {
		switch ( self::plugin() ) {
			case 'polylang':
				$lang = pll_get_term_language( $term_id, 'slug' );
				return is_string( $lang ) ? $lang : '';
			case 'wpml':
				// WPML keys terms by term_taxonomy_id.
				$term = get_term( $term_id, $taxonomy );
				if ( ! $term || is_wp_error( $term ) ) {
					return '';
				}
				$d = apply_filters(
					'wpml_element_language_details',
					null,
					array(
						'element_id'   => (int) $term->term_taxonomy_id,
						'element_type' => $taxonomy,
					)
				);
				return is_object( $d ) && ! empty( $d->language_code ) ? (string) $d->language_code : '';
		}
		return '';
	}

	/** lang => post id, the post itself included. Empty when not translated. */
	public static function post_translations( int $post_id ): array {
		switch ( self::plugin() ) {
			case 'polylang':
				return array_map( 'intval', (array) pll_get_post_translations( $post_id ) );
			case 'wpml':
				$type = get_post_type( $post_id );
				if ( ! $type ) {
					return array();
				}
				$trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $type );
				$out  = array();
				foreach ( (array) apply_filters( 'wpml_get_element_translations', null, $trid, 'post_' . $type ) as $code => $t ) {
					if ( is_object( $t ) && ! empty( $t->element_id ) ) {
						$out[ (string) $code ] = (int) $t->element_id;
					}
				}
				return $out;
		}
		return array();
	}

	/**
	 * Did the site owner ask the translation plugin to keep the page order the
	 * same in every language? (Polylang: Languages > Settings > Synchronization >
	 * "Page order"; WPML: "Synchronize page order for translations".)
	 */
	public static function syncs_post_order(): bool {
		switch ( self::plugin() ) {
			case 'polylang':
				$opt = get_option( 'polylang' );
				return is_array( $opt ) && in_array( 'menu_order', (array) ( $opt['sync'] ?? array() ), true );
			case 'wpml':
				return (bool) apply_filters( 'wpml_setting', false, 'sync_page_ordering' );
		}
		return false;
	}

	/**
	 * Runs $fn with the translation plugin's "current language" set to $lang, so
	 * queries that the plugin filters by language (get_terms in the admin) return
	 * that language. $lang '' means all languages.
	 */
	public static function in_language( string $lang, callable $fn ) {
		if ( 'wpml' !== self::plugin() ) {
			return $fn(); // Polylang takes a 'lang' query argument instead; see Peckorder\Order.
		}
		$before = (string) apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', '' === $lang ? 'all' : $lang );
		try {
			return $fn();
		} finally {
			do_action( 'wpml_switch_language', $before );
		}
	}
}
