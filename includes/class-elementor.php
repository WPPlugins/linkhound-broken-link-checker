<?php
/**
 * Links inside Elementor pages.
 *
 * Elementor renders pages from the _elementor_data JSON. post_content only holds a
 * plain copy it writes for search engines, so editing links there does nothing on
 * the front end. For Elementor pages we drop the post_content links and read the
 * JSON instead, and fixes go back into the JSON.
 *
 * The JSON is a tree of elements with free-form settings, and every widget names
 * its fields differently. Rather than keeping a list of widgets we look for three
 * shapes that cover nearly all of them:
 * - objects with a "url" key (link controls, and media controls which also have "id")
 * - strings holding HTML (text editor, headings with links...)
 * - plain URL strings in keys ending in "_url" (video widgets and the like)
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Elementor {

	const META    = '_elementor_data';
	const LIBRARY = 'elementor_library';

	// Template types that end up on the live site (Theme Builder and popups).
	const SITE_TEMPLATES = array( 'header', 'footer', 'single', 'single-post', 'single-page', 'archive', 'search-results', 'error-404', 'loop-item', 'popup' );

	// Elementor's own bookkeeping inside settings - never user content.
	const SKIP_KEYS = array( '__dynamic__', '__globals__' );

	// Text-ish settings that make a decent anchor for a link control next to them.
	const ANCHOR_KEYS = array( 'text', 'title', 'title_text', 'button_text', 'link_text', 'heading', 'description_text' );

	public static function available(): bool {
		return defined( 'ELEMENTOR_VERSION' );
	}

	public static function init(): void {
		add_filter( 'linkhound_found_links', array( __CLASS__, 'found_links' ), 10, 2 );
		add_filter( 'linkhound_fix_instance', array( __CLASS__, 'fix_instance' ), 10, 4 );
		add_filter( 'linkhound_source_html', array( __CLASS__, 'source_html' ), 10, 2 );
		add_filter( 'linkhound_post_types', array( __CLASS__, 'post_types' ) );

		// The editor saves over AJAX and writes the meta on its own, so don't wait for save_post.
		add_action( 'added_post_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
	}

	public static function meta_changed( $meta_id, $post_id, $meta_key ): void {
		if ( self::META === $meta_key && ! wp_is_post_revision( (int) $post_id ) ) {
			Scanner::parse_post( (int) $post_id );
		}
	}

	/** Builder data for a post, or null if it isn't built with Elementor. */
	public static function data( int $post_id ): ?array {
		if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return null;
		}
		$raw  = get_post_meta( $post_id, self::META, true );
		$data = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		return is_array( $data ) && $data ? $data : null;
	}

	// Theme Builder headers, footers etc. show on many pages, so a broken link there hurts most.
	public static function post_types( array $types ): array {
		$types[] = self::LIBRARY;
		return $types;
	}

	public static function found_links( array $found, \WP_Post $post ): array {
		if ( self::LIBRARY === $post->post_type && ! in_array( get_post_meta( $post->ID, '_elementor_template_type', true ), self::SITE_TEMPLATES, true ) ) {
			// Saved sections/pages in the library aren't shown anywhere until someone inserts them.
			return array();
		}

		$data = self::data( (int) $post->ID );
		if ( null === $data ) {
			return $found;
		}

		$found = array_values(
			array_filter(
				$found,
				static function ( $item ) {
					return 'post_content' !== $item['field'];
				}
			)
		);

		$out = array();
		self::collect( $data, $out, (bool) Settings::get( 'check_images' ), get_permalink( $post ) ?: '' );

		// Same link used in ten buttons on one page = one row is plenty.
		$seen = array();
		foreach ( $out as $item ) {
			$key = $item['tag'] . '|' . $item['raw'];
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$found[]      = $item;
			}
		}
		return $found;
	}

	/**
	 * @param string $ctx Tag for typed URLs found below this point ('img' inside image props).
	 */
	private static function collect( array $node, array &$out, bool $images, string $base, string $ctx = 'a' ): void {
		foreach ( $node as $key => $value ) {
			if ( in_array( $key, self::SKIP_KEYS, true ) ) {
				continue;
			}

			if ( is_array( $value ) && self::is_typed_url( $value ) ) {
				if ( 'a' === $ctx || $images ) {
					$item = Coverage::item( $value['value'], $ctx, '', self::META, $base );
					if ( $item ) {
						$out[] = $item;
					}
				}
				continue;
			}

			if ( is_array( $value ) ) {
				$tag = self::url_object_tag( $value );
				if ( null === $tag ) {
					self::collect( $value, $out, $images, $base, self::typed_context( $value, $ctx ) );
				} elseif ( 'a' === $tag || $images ) {
					$item = Coverage::item( $value['url'], $tag, self::anchor_for( $node, $value ), self::META, $base );
					if ( $item ) {
						$out[] = $item;
					}
				}
				continue;
			}

			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			if ( self::is_html( $value ) ) {
				foreach ( Extractor::extract( $value, self::META, $images, $base ) as $item ) {
					$out[] = $item;
				}
			} elseif ( self::is_url_setting( $key, $value ) ) {
				$item = Coverage::item( $value, 'a', '', self::META, $base );
				if ( $item ) {
					$out[] = $item;
				}
			}
		}
	}

	/**
	 * Link and media controls are objects with a "url". Media ones also carry the
	 * attachment "id", which is how we tell an image from a link.
	 *
	 * @return string|null 'a', 'img', or null if it's not a URL object.
	 */
	private static function url_object_tag( array $value ): ?string {
		if ( ! isset( $value['url'] ) || ! is_string( $value['url'] ) || '' === trim( $value['url'] ) ) {
			return null;
		}
		return array_key_exists( 'id', $value ) ? 'img' : 'a';
	}

	/**
	 * Elementor 4 "atomic" widgets wrap every value: {"$$type": "url", "value": "https://..."}.
	 * Links nest it under link.destination, images under image-src.url.
	 */
	private static function is_typed_url( array $value ): bool {
		return isset( $value['$$type'] ) && 'url' === $value['$$type'] && isset( $value['value'] ) && is_string( $value['value'] ) && '' !== trim( $value['value'] );
	}

	private static function typed_context( array $value, string $ctx ): string {
		$type = $value['$$type'] ?? '';
		return in_array( $type, array( 'image', 'image-src', 'background-image-overlay' ), true ) ? 'img' : $ctx;
	}

	private static function is_html( string $value ): bool {
		return (bool) preg_match( '/<(a|img|iframe)\b/i', $value );
	}

	private static function is_url_setting( $key, string $value ): bool {
		return is_string( $key ) && str_ends_with( $key, '_url' ) && preg_match( '#^(https?:)?//#i', trim( $value ) );
	}

	private static function anchor_for( array $settings, array $value ): string {
		if ( ! empty( $value['alt'] ) && is_string( $value['alt'] ) ) {
			return $value['alt'];
		}
		foreach ( self::ANCHOR_KEYS as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				return wp_trim_words( wp_strip_all_tags( $settings[ $key ] ), 12, '...' );
			}
		}
		return '';
	}

	public static function fix_instance( $changed, $inst, $op, $transform ) {
		if ( $changed || 'post' !== $inst->object_type || self::META !== $inst->field ) {
			return $changed;
		}
		$post_id = (int) $inst->object_id;
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$data = self::data( $post_id );
		if ( null === $data ) {
			return false;
		}

		$hit = false;
		self::fix_walk( $data, $inst, $op, $transform, $hit );
		if ( ! $hit ) {
			return false; // Already fixed by an earlier instance of the same link.
		}

		// Same encoding Elementor uses. The meta hook above re-parses the post.
		update_post_meta( $post_id, self::META, wp_slash( wp_json_encode( $data ) ) );
		self::clear_cache( $post_id );
		return true;
	}

	private static function fix_walk( array &$node, object $inst, array $op, callable $transform, bool &$hit, string $ctx = 'a' ): void {
		$replace  = 'replace' === $op['action'];
		$clear_id = false;

		foreach ( $node as $key => &$value ) {
			if ( in_array( $key, self::SKIP_KEYS, true ) ) {
				continue;
			}

			if ( is_array( $value ) && self::is_typed_url( $value ) ) {
				if ( trim( $value['value'] ) === $inst->raw_url ) {
					$value['value'] = $replace ? $op['url'] : '';
					// Same as below: an image with an attachment id ignores its url.
					$clear_id = 'img' === $ctx;
					$hit      = true;
				}
				continue;
			}

			if ( is_array( $value ) ) {
				$tag = self::url_object_tag( $value );
				if ( null === $tag ) {
					self::fix_walk( $value, $inst, $op, $transform, $hit, self::typed_context( $value, $ctx ) );
				} elseif ( trim( $value['url'] ) === $inst->raw_url ) {
					$value['url'] = $replace ? $op['url'] : '';
					if ( 'img' === $tag ) {
						// Elementor renders media from the attachment id when there is one,
						// so the id has to follow the url or the change won't show.
						$value['id'] = $replace ? ( attachment_url_to_postid( $op['url'] ) ?: '' ) : '';
					}
					$hit = true;
				}
				continue;
			}

			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}
			if ( self::is_html( $value ) ) {
				$new = $transform( $value, $inst );
				if ( $new !== $value ) {
					$value = $new;
					$hit   = true;
				}
			} elseif ( self::is_url_setting( $key, $value ) && trim( $value ) === $inst->raw_url ) {
				$value = $replace ? $op['url'] : '';
				$hit   = true;
			}
		}
		unset( $value );

		if ( $clear_id && array_key_exists( 'id', $node ) ) {
			$node['id'] = null;
		}
	}

	// Elementor caches generated CSS (background images live there) and, on newer
	// versions, rendered element HTML. Both would keep showing the old link.
	private static function clear_cache( int $post_id ): void {
		delete_post_meta( $post_id, '_elementor_element_cache' );
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	public static function source_html( $html, $inst ) {
		if ( 'post' === $inst->object_type && self::META === $inst->field ) {
			return Coverage::source_note( (string) $html, 'Elementor' );
		}
		return $html;
	}
}
