<?php
/**
 * Links in ACF fields.
 *
 * We read the stored post meta rather than going through get_fields(). ACF keeps a
 * "_name" => "field_xxx" reference next to every value, also for repeater and
 * flexible content rows ("rows_0_button"), so walking the meta gives us each value
 * with its field type and the exact meta key to write back to when fixing.
 *
 * Covered types: url, link, wysiwyg, oembed. Image/file fields hold attachment ids,
 * not URLs, so there's nothing to break there.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Acf {

	const PREFIX = 'acf:';
	const TYPES  = array( 'url', 'link', 'wysiwyg', 'oembed' );

	public static function available(): bool {
		return class_exists( 'ACF' ) && function_exists( 'acf_get_field' );
	}

	public static function init(): void {
		add_filter( 'linkhound_found_links', array( __CLASS__, 'found_links' ), 10, 2 );
		add_filter( 'linkhound_fix_instance', array( __CLASS__, 'fix_instance' ), 10, 4 );
		add_filter( 'linkhound_source_html', array( __CLASS__, 'source_html' ), 10, 2 );
	}

	public static function found_links( array $found, \WP_Post $post ): array {
		$meta   = get_post_meta( $post->ID );
		$images = (bool) Settings::get( 'check_images' );
		$base   = get_permalink( $post ) ?: '';

		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( '' === $key || '_' === $key[0] || ! isset( $values[0] ) ) {
				continue;
			}
			$field = self::field_for( $key, $meta );
			if ( ! $field ) {
				continue;
			}
			$name  = self::PREFIX . $key;
			$value = maybe_unserialize( $values[0] );

			switch ( $field['type'] ) {
				case 'url':
					$item = is_string( $value ) ? Coverage::item( $value, 'a', $field['label'], $name, $base ) : null;
					break;
				case 'oembed':
					$item = is_string( $value ) ? Coverage::item( $value, 'iframe', $field['label'], $name, $base ) : null;
					break;
				case 'link':
					$url   = is_array( $value ) ? (string) ( $value['url'] ?? '' ) : (string) $value;
					$title = is_array( $value ) && ! empty( $value['title'] ) ? (string) $value['title'] : $field['label'];
					$item  = Coverage::item( $url, 'a', $title, $name, $base );
					break;
				case 'wysiwyg':
					$item = null;
					if ( is_string( $value ) ) {
						foreach ( Extractor::extract( $value, $name, $images, $base ) as $html_item ) {
							$found[] = $html_item;
						}
					}
					break;
				default:
					$item = null;
			}
			if ( $item ) {
				$found[] = $item;
			}
		}
		return $found;
	}

	/**
	 * ACF field definition for a meta key, if it's one of the types we cover.
	 *
	 * @param string     $key  Meta key.
	 * @param array|null $meta All post meta, when we already have it.
	 * @param int        $post_id Used when $meta isn't passed.
	 */
	private static function field_for( string $key, ?array $meta = null, int $post_id = 0 ): ?array {
		// The instances table has room for 64 chars in "field".
		if ( strlen( self::PREFIX . $key ) > 64 ) {
			return null;
		}
		$ref = null === $meta ? get_post_meta( $post_id, '_' . $key, true ) : ( $meta[ '_' . $key ][0] ?? '' );
		if ( ! is_string( $ref ) || ! str_starts_with( $ref, 'field_' ) ) {
			return null;
		}
		$field = acf_get_field( $ref );
		if ( ! is_array( $field ) || ! in_array( $field['type'] ?? '', self::TYPES, true ) ) {
			return null;
		}
		$field['label'] = (string) ( $field['label'] ?? '' );
		return $field;
	}

	public static function fix_instance( $changed, $inst, $op, $transform ) {
		if ( $changed || 'post' !== $inst->object_type || ! str_starts_with( (string) $inst->field, self::PREFIX ) ) {
			return $changed;
		}
		$post_id = (int) $inst->object_id;
		$key     = substr( $inst->field, strlen( self::PREFIX ) );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$field = self::field_for( $key, null, $post_id );
		if ( ! $field ) {
			return false;
		}

		$replace = 'replace' === $op['action'];
		$value   = get_post_meta( $post_id, $key, true );
		$new     = $value;

		switch ( $field['type'] ) {
			case 'url':
			case 'oembed':
				if ( ! is_string( $value ) || trim( $value ) !== $inst->raw_url ) {
					return false;
				}
				$new = $replace ? $op['url'] : '';
				break;
			case 'link':
				if ( is_array( $value ) ) {
					if ( trim( (string) ( $value['url'] ?? '' ) ) !== $inst->raw_url ) {
						return false;
					}
					// Unlinking clears the whole field - a link field without a URL is just a stray title.
					$new = $replace ? array_merge( $value, array( 'url' => $op['url'] ) ) : '';
				} else {
					if ( trim( (string) $value ) !== $inst->raw_url ) {
						return false;
					}
					$new = $replace ? $op['url'] : '';
				}
				break;
			case 'wysiwyg':
				$new = $transform( (string) $value, $inst );
				break;
		}

		if ( $new === $value ) {
			return false;
		}
		update_post_meta( $post_id, $key, wp_slash( $new ) );
		// ACF keeps loaded values in memory, so get_field() later in this request would still see the old one.
		if ( function_exists( 'acf_flush_value_cache' ) ) {
			acf_flush_value_cache( $post_id, $key );
		}
		Scanner::parse_post( $post_id );
		return true;
	}

	public static function source_html( $html, $inst ) {
		if ( 'post' === $inst->object_type && str_starts_with( (string) $inst->field, self::PREFIX ) ) {
			/* translators: %s: custom field name. */
			return Coverage::source_note( (string) $html, sprintf( __( 'field: %s', 'linkhound-broken-link-checker' ), substr( $inst->field, strlen( self::PREFIX ) ) ) );
		}
		return $html;
	}
}
