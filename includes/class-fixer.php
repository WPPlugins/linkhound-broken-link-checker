<?php
/**
 * Fix actions: change a URL or remove a link everywhere it is used.
 * Goes through wp_update_post() so a revision is saved and users can undo.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Fixer {

	/**
	 * Replace the link's URL in every post that uses it.
	 *
	 * @return int Number of posts changed.
	 */
	public static function replace_url( int $link_id, string $new_url ): int {
		$new_url = esc_url_raw( $new_url );
		if ( ! $new_url ) {
			return 0;
		}
		return self::apply(
			$link_id,
			static function ( string $content, object $inst ) use ( $new_url ): string {
				foreach ( self::raw_variants( $inst->raw_url ) as $raw ) {
					$content = preg_replace(
						'/(\s(?:href|src)\s*=\s*)(["\'])' . preg_quote( $raw, '/' ) . '\2/i',
						'${1}${2}' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), esc_attr( $new_url ) ) . '${2}',
						$content
					);
				}
				return $content;
			},
			array(
				'action' => 'replace',
				'url'    => $new_url,
			)
		);
	}

	/**
	 * Remove the link but keep its text. Broken images are removed entirely.
	 *
	 * @return int Number of posts changed.
	 */
	public static function unlink( int $link_id ): int {
		return self::apply(
			$link_id,
			static function ( string $content, object $inst ): string {
				foreach ( self::raw_variants( $inst->raw_url ) as $raw ) {
					$q = preg_quote( $raw, '#' );
					if ( 'a' === $inst->tag ) {
						$content = preg_replace( '#<a\s[^>]*?href\s*=\s*(["\'])' . $q . '\1[^>]*>(.*?)</a>#is', '$2', $content );
					} else {
						$content = preg_replace( '#<' . $inst->tag . '\s[^>]*?src\s*=\s*(["\'])' . $q . '\1[^>]*>(\s*</' . $inst->tag . '>)?#is', '', $content );
					}
				}
				return $content;
			},
			array( 'action' => 'unlink' )
		);
	}

	private static function apply( int $link_id, callable $transform, array $op ): int {
		$changed = 0;
		$by_post = array();
		$link    = DB::get_link( $link_id );
		$edited  = array();
		foreach ( DB::get_instances( $link_id ) as $inst ) {
			if ( 'post' === $inst->object_type && 'post_content' === $inst->field ) {
				$by_post[ (int) $inst->object_id ][] = $inst;
				continue;
			}

			/**
			 * Fix a link we don't know how to edit ourselves (page builder data, menus...).
			 * Return true if you changed something.
			 *
			 * @param bool     $changed   Whether the instance was fixed.
			 * @param object   $inst      Row from the instances table.
			 * @param array    $op        array( 'action' => 'replace', 'url' => $new ) or array( 'action' => 'unlink' ).
			 * @param callable $transform The HTML transform we'd use on post_content, handy if the field holds HTML.
			 */
			if ( apply_filters( 'linkhound_fix_instance', false, $inst, $op, $transform ) ) {
				++$changed;
			}
		}

		// Tell the other Quiet Plugins first, so an activity log can write "fixed a
		// broken link on Pricing" instead of a plain "edited Pricing".
		self::signal( 'link_fixing', $link, $op, array_keys( $by_post ) );

		foreach ( $by_post as $post_id => $instances ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$content = (string) $post->post_content;
			foreach ( $instances as $inst ) {
				$content = $transform( $content, $inst );
			}
			if ( $content !== $post->post_content ) {
				wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $content ) ) );
				++$changed; // save_post hook re-parses the post.
				$edited[] = (int) $post_id;
			}
		}

		DB::delete_orphans();
		if ( $changed ) {
			self::signal( 'link_fixed', $link, $op, $edited, $changed - count( $edited ) );
		}
		return $changed;
	}

	/**
	 * Together signals "link_fixing" (before) and "link_fixed" (after).
	 * Data: product, link_id, url (old), new_url ('' when removed), how ('replace'|'unlink'),
	 * status (before the fix), posts (ids), other (fixes outside post content: menus, builders).
	 */
	private static function signal( string $signal, ?object $link, array $op, array $posts, int $other = 0 ): void {
		if ( ! $link || ! class_exists( 'QuietPlugins\\Together' ) ) {
			return;
		}
		\QuietPlugins\Together::emit(
			$signal,
			array(
				'product' => 'linkhound',
				'link_id' => (int) $link->id,
				'url'     => (string) $link->url,
				'new_url' => 'replace' === ( $op['action'] ?? '' ) ? (string) $op['url'] : '',
				'how'     => (string) ( $op['action'] ?? '' ),
				'status'  => (string) $link->status,
				'posts'   => array_values( array_map( 'intval', $posts ) ),
				'other'   => $other,
			)
		);
	}

	// DOMDocument gives us "a=1&b=2" but the saved post content usually has "&amp;"
	// (or "&#038;" if it went through wptexturize at some point). Try all of them.
	private static function raw_variants( string $raw ): array {
		return array_unique( array( $raw, str_replace( '&', '&amp;', $raw ), str_replace( '&', '&#038;', $raw ) ) );
	}
}
