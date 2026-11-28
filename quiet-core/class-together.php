<?php
/**
 * How Quiet Plugins talk to each other.
 *
 * Four small tools, so no plugin ever needs to know another one by name:
 *
 * - Signals: "this just happened" (a link was fixed, a list was reordered).
 *   One plugin emits, any other may listen. Nobody listening = nothing happens.
 * - Questions: "does anyone know why this page is gone?". One plugin asks,
 *   every plugin that knows something answers. Nobody answering = empty list.
 * - Requests: "please put this order back". Goes to the plugin that owns the data.
 * - Moments: one look for "another Quiet Plugin knew this", with that plugin's
 *   icon and colours, so people learn to spot it.
 *
 * The list of signals and questions lives in quiet-core/README.md ("Together").
 *
 * @package QuietPlugins
 */

namespace QuietPlugins;

defined( 'ABSPATH' ) || exit;

class Together {

	/** Tell the other plugins something happened. $data is a plain array, documented per signal. */
	public static function emit( string $signal, array $data = array() ): void {
		do_action( 'quiet_plugins_signal_' . $signal, $data );
	}

	public static function on( string $signal, callable $callback, int $priority = 10 ): void {
		add_action( 'quiet_plugins_signal_' . $signal, $callback, $priority );
	}

	/**
	 * Ask the other plugins. Each answer is an array with at least 'product' (slug)
	 * and 'text'; most also have 'actions' (list of [ label, url ]).
	 */
	public static function ask( string $question, array $about = array() ): array {
		$answers = (array) apply_filters( 'quiet_plugins_ask_' . $question, array(), $about );
		return array_values( array_filter( $answers, static fn( $a ) => is_array( $a ) && ! empty( $a['text'] ) ) );
	}

	/** $callback( array $answers, array $about ): array, add yours to $answers and return it. */
	public static function answer( string $question, callable $callback, int $priority = 10 ): void {
		add_filter( 'quiet_plugins_ask_' . $question, $callback, $priority, 2 );
	}

	/**
	 * Ask another plugin to DO something, e.g. "put this order back". The plugin that
	 * owns the data handles it and returns a result (null = nobody handled it).
	 * $data['check'] = true asks "could you, for this user?" without doing it.
	 *
	 * @return mixed
	 */
	public static function request( string $name, array $data = array() ) {
		return apply_filters( 'quiet_plugins_request_' . $name, null, $data );
	}

	/** $callback( $result, array $data ), return null to leave it to another plugin. */
	public static function handle( string $name, callable $callback, int $priority = 10 ): void {
		add_filter( 'quiet_plugins_request_' . $name, $callback, $priority, 2 );
	}

	/**
	 * One answer as HTML: the answering plugin's icon, its name and the sentence,
	 * then its actions as small links.
	 *
	 * @param array $m {
	 *     @type string $product Slug of the plugin that knew this (gives icon + colours).
	 *     @type string $text    Escaped HTML (allowed: strong, em).
	 *     @type array  $actions List of [ label, url ] or [ label, url, extra attributes ].
	 * }
	 */
	public static function moment( array $m ): string {
		ob_start();
		self::print_moment( $m );
		return (string) ob_get_clean();
	}

	/** Prints one answer (see moment() for the shape). Everything is escaped here, where it is printed. */
	public static function print_moment( array $m ): void {
		$products = class_exists( __NAMESPACE__ . '\\Core' ) ? Core::products() : array();
		$p        = $products[ $m['product'] ?? '' ] ?? array();
		$name     = (string) ( $p['label'] ?? $p['name'] ?? '' );
		if ( ! empty( $p['tint'] ) && ! empty( $p['ink'] ) ) {
			echo '<div class="qp-moment" style="' . esc_attr( '--qp-moment-tint:' . $p['tint'] . ';--qp-moment-ink:' . $p['ink'] ) . '">';
		} else {
			echo '<div class="qp-moment">';
		}
		if ( ! empty( $p['icon'] ) ) {
			echo '<img class="qp-moment-icon" src="' . esc_url( $p['icon'] ) . '" alt="" width="20" height="20">';
		}
		echo '<div class="qp-moment-body"><p class="qp-moment-text">';
		if ( '' !== $name ) {
			echo '<span class="qp-moment-from">' . esc_html( $name ) . '</span> ';
		}
		echo wp_kses(
			(string) ( $m['text'] ?? '' ),
			array(
				'strong' => array(),
				'em'     => array(),
			)
		);
		echo '</p>';
		$first = true;
		foreach ( (array) ( $m['actions'] ?? array() ) as $a ) {
			if ( empty( $a[0] ) || empty( $a[1] ) ) {
				continue;
			}
			echo $first ? '<p class="qp-moment-actions">' : ' <span aria-hidden="true">&middot;</span> ';
			echo '<a href="' . esc_url( $a[1] ) . '">' . esc_html( $a[0] ) . '</a>';
			$first = false;
		}
		if ( ! $first ) {
			echo '</p>';
		}
		echo '</div></div>';
	}

	/** Short, readable form of a URL for sentences: no scheme, no trailing slash, max ~60 chars. */
	public static function short_url( string $url ): string {
		$home = untrailingslashit( (string) preg_replace( '#^https?://#i', '', home_url() ) );
		$s    = (string) preg_replace( '#^https?://#i', '', $url );
		if ( '' !== $home && str_starts_with( strtolower( $s ), strtolower( $home ) ) ) {
			$s = substr( $s, strlen( $home ) );
			$s = '' === $s ? '/' : $s;
		}
		$s = '/' === $s ? $s : untrailingslashit( $s );
		return mb_strlen( $s ) > 60 ? mb_substr( $s, 0, 57 ) . '...' : $s;
	}
}
