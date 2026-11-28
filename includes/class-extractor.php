<?php
/**
 * Pulls links/images/iframes out of post HTML.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Extractor {

	/**
	 * @param string $html     HTML to parse.
	 * @param string $field    Field name the HTML came from (stored for fixing).
	 * @param bool   $images   Include <img> sources.
	 * @param string $base_url Base for resolving relative URLs.
	 * @return array<int, array{url:string, raw:string, tag:string, anchor:string, field:string}>
	 */
	public static function extract( string $html, string $field = 'post_content', bool $images = true, string $base_url = '' ): array {
		if ( '' === trim( $html ) || ! preg_match( '/<(a|img|iframe)\b/i', $html ) ) {
			return array();
		}
		$base_url = $base_url ?: home_url( '/' );

		// The xml encoding prefix is the old trick to stop DOMDocument mangling UTF-8.
		// Wrapping in a div because loadHTML gets weird with fragments that start with text.
		$doc = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"?><div>' . $html . '</div>', LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$targets = array( 'a' => 'href', 'iframe' => 'src' );
		if ( $images ) {
			$targets['img'] = 'src';
		}

		$out  = array();
		$seen = array();
		foreach ( $targets as $tag => $attr ) {
			foreach ( $doc->getElementsByTagName( $tag ) as $node ) {
				$raw = trim( (string) $node->getAttribute( $attr ) );
				$url = self::normalize( $raw, $base_url );
				if ( null === $url ) {
					continue;
				}
				$key = $tag . '|' . $raw;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;

				$anchor = 'img' === $tag
					? (string) $node->getAttribute( 'alt' )
					: trim( preg_replace( '/\s+/', ' ', (string) $node->textContent ) );

				$out[] = array(
					'url'    => $url,
					'raw'    => $raw,
					'tag'    => $tag,
					'anchor' => $anchor,
					'field'  => $field,
				);
			}
		}
		return $out;
	}

	/**
	 * Normalise a URL to an absolute http(s) URL, or null if it should not be checked.
	 */
	public static function normalize( string $raw, string $base_url ): ?string {
		if ( '' === $raw || '#' === $raw[0] ) {
			return null;
		}
		if ( preg_match( '/^(mailto|tel|sms|javascript|data|ftp|file|skype|whatsapp|callto):/i', $raw ) ) {
			return null;
		}
		// Shortcodes / template tags left in content.
		if ( str_contains( $raw, '[' ) || str_contains( $raw, '{{' ) ) {
			return null;
		}

		$url = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( str_starts_with( $url, '//' ) ) {
			$scheme = wp_parse_url( $base_url, PHP_URL_SCHEME ) ?: 'https';
			$url    = $scheme . ':' . $url;
		} elseif ( ! preg_match( '#^https?://#i', $url ) ) {
			if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ) {
				return null; // Some other scheme.
			}
			$url = self::resolve_relative( $url, $base_url );
		}

		// Drop fragment; it never affects the HTTP response.
		$url = preg_replace( '/#.*$/', '', $url );
		// Encode spaces and other unsafe characters minimally.
		$url = str_replace( ' ', '%20', $url );

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host ) {
			return null;
		}
		return $url;
	}

	private static function resolve_relative( string $rel, string $base ): string {
		$parts  = wp_parse_url( $base );
		$scheme = $parts['scheme'] ?? 'https';
		$host   = $parts['host'] ?? '';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$root   = $scheme . '://' . $host . $port;

		if ( str_starts_with( $rel, '/' ) ) {
			return $root . $rel;
		}
		if ( str_starts_with( $rel, '?' ) ) {
			return $root . ( $parts['path'] ?? '/' ) . $rel;
		}
		$dir = isset( $parts['path'] ) ? preg_replace( '#/[^/]*$#', '/', $parts['path'] ) : '/';
		$path = $dir . $rel;

		// Resolve ./ and ../ segments.
		$segments = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '..' === $seg ) {
				array_pop( $segments );
			} elseif ( '.' !== $seg ) {
				$segments[] = $seg;
			}
		}
		return $root . '/' . ltrim( implode( '/', $segments ), '/' );
	}
}
