<?php
/**
 * Link checking.
 *
 * Main goal here is to NOT cry wolf. A link checker that reports working
 * links as broken is worse than no link checker, people just stop looking.
 *
 * So:
 *  - try HEAD first, fall back to GET (lots of servers answer HEAD badly)
 *  - send normal browser headers
 *  - bot walls (LinkedIn 999, Cloudflare challenges, 403/429 etc) end up as
 *    "unverified", not "broken"
 *  - a link has to fail 3 times over at least 12h before we call it broken,
 *    until then it's "suspect"
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Checker {

	const CONFIRM_FAILURES = 3;
	const CONFIRM_SPAN     = 12 * HOUR_IN_SECONDS;

	// Sites that block anything that isn't a real browser. Matched as a suffix,
	// so www.linkedin.com etc. are covered. Add more via the linkhound_bot_blockers filter.
	// TODO: let users add to this list from the settings page.
	const BOT_BLOCKERS = array(
		'linkedin.com', 'lnkd.in', 'amazon.com', 'amazon.co.uk', 'amazon.de', 'amazon.fr', 'amazon.es', 'amazon.it',
		'amazon.se', 'amazon.ca', 'amazon.com.au', 'amzn.to', 'amzn.eu', 'instagram.com', 'facebook.com', 'fb.com',
		'x.com', 'twitter.com', 't.co', 'tiktok.com', 'indeed.com', 'glassdoor.com', 'quora.com', 'medium.com',
		'etsy.com', 'walmart.com', 'bestbuy.com', 'homedepot.com', 'zillow.com', 'yelp.com', 'tripadvisor.com',
		'booking.com', 'airbnb.com', 'reddit.com', 'pinterest.com', 'threads.net',
	);

	// These almost always mean "we don't like bots", not "page is gone".
	// 999 is LinkedIn's own special code.
	const BLOCK_CODES = array( 401, 403, 405, 406, 429, 451, 999 );

	// Redirect hops we follow ourselves, so every hop goes through may_request().
	const MAX_HOPS       = 5;
	const REDIRECT_CODES = array( 301, 302, 303, 307, 308 );

	/** Hosts that count as this site: the hosts of home_url() and site_url(). */
	public static function own_hosts(): array {
		$hosts = array(
			strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
		);
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	/**
	 * The one place that decides internal vs external (indexing, queue, requests,
	 * redirect hops). Subdomains count as external.
	 */
	public static function is_internal_url( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $host && in_array( $host, self::own_hosts(), true );
	}

	/**
	 * Is "Links to other websites" on right now? Reads the stored option, not a
	 * copy cached earlier in this request, so a running batch stops the moment
	 * the admin switches it off.
	 */
	public static function external_allowed(): bool {
		return ! empty( Settings::live()['check_external'] );
	}

	/**
	 * Why this address may not be requested right now, or '' when it may:
	 * 'excluded' = its domain is on the "never check these domains" list,
	 * 'external' = it is another website and checking those is off.
	 * Asked again for every request and every redirect hop, from the stored settings.
	 */
	public static function blocked_reason( string $url ): string {
		$live = Settings::live();
		if ( Settings::host_excluded( (string) wp_parse_url( $url, PHP_URL_HOST ), Settings::excluded_hosts( $live ) ) ) {
			return 'excluded';
		}
		if ( ! self::is_internal_url( $url ) && empty( $live['check_external'] ) ) {
			return 'external';
		}
		return '';
	}

	/** The gate in front of every outgoing request. */
	public static function may_request( string $url ): bool {
		return '' === self::blocked_reason( $url );
	}

	/**
	 * @return array{status:string, http_code:int, final_url:?string, message:string, success:bool, blocked:bool}
	 */
	public static function check( string $url ): array {
		// The person's settings come first: an excluded domain, or another website while
		// checking those is off, is not looked at in any way, whatever queued this link.
		$reason = self::blocked_reason( $url );
		if ( '' !== $reason ) {
			$message = 'excluded' === $reason
				? __( 'Not checked: this domain is on your "Never check these domains" list.', 'linkhound-broken-link-checker' )
				: __( 'Not checked: checking links to other websites is off.', 'linkhound-broken-link-checker' );
			return self::result( DB::UNVERIFIED, 0, null, $message, false, true, true );
		}

		/**
		 * Answer a check without the normal lookup. Return an array shaped like
		 * check()'s result (missing keys get filled in), or null to carry on.
		 * Add-ons use this for URLs they handle themselves, like their own redirects.
		 *
		 * @param array|null $result Null.
		 * @param string     $url    The URL being checked.
		 */
		$pre = apply_filters( 'linkhound_pre_check', null, $url );
		if ( is_array( $pre ) ) {
			return wp_parse_args( $pre, self::result( DB::UNVERIFIED, 0, null, '', false, true ) );
		}

		$internal = self::check_internal( $url );
		if ( $internal ) {
			return $internal;
		}

		$fetch = self::fetch( $url, 'HEAD' );
		if ( null !== $fetch['stopped'] ) {
			return self::stopped_result( $fetch['stopped'] );
		}
		$response = $fetch['response'];
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		// No point retrying with GET if the domain doesn't resolve or it already timed out,
		// that just doubles the wait (learned this the hard way with a 15s delay test URL).
		$hopeless = is_wp_error( $response ) && preg_match( '/resolve|name or service|timed out|valid URL/i', $response->get_error_message() );

		if ( ! $hopeless && ( is_wp_error( $response ) || $code < 200 || $code >= 300 ) ) {
			$fetch = self::fetch( $url, 'GET' );
			if ( null !== $fetch['stopped'] ) {
				return self::stopped_result( $fetch['stopped'] );
			}
			$response = $fetch['response'];
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		}

		$blocker_host = self::is_bot_blocker( $url );

		// Our own site didn't answer. Usually loopback requests are blocked by the host,
		// or all PHP workers are busy (happens a lot on cheap shared hosting and in Local).
		// Doesn't tell us anything about the link, so don't flag it.
		if ( is_wp_error( $response ) && 'linkhound_too_many_redirects' !== $response->get_error_code() && self::is_internal_url( $url ) ) {
			return self::result( DB::UNVERIFIED, 0, null, __( 'Your server could not request its own page (loopback). Check manually.', 'linkhound-broken-link-checker' ), false, true );
		}

		if ( is_wp_error( $response ) ) {
			$msg = $response->get_error_message();
			// wp_safe_remote_request() rejects hosts that don't resolve with a generic message.
			if ( 'http_request_failed' === $response->get_error_code() && str_contains( $msg, 'valid URL' ) ) {
				$host = (string) wp_parse_url( $url, PHP_URL_HOST );
				$msg  = ( $host && gethostbyname( $host ) === $host ) ? 'Could not resolve host' : __( 'Points to a private/internal network address.', 'linkhound-broken-link-checker' );
			}
			// Timeouts on bot-blocking hosts are not evidence of a broken link.
			if ( $blocker_host ) {
				return self::result( DB::UNVERIFIED, 0, null, __( 'Site blocks automated checks - verify manually.', 'linkhound-broken-link-checker' ), false, true );
			}
			return self::result( DB::BROKEN, 0, null, self::friendly_error( $msg ), false );
		}

		$final_url = $fetch['url'];

		if ( $code >= 200 && $code < 300 ) {
			if ( $final_url && self::differs( $url, $final_url ) ) {
				return self::result( DB::REDIRECT, $code, $final_url, __( 'Works, but redirects.', 'linkhound-broken-link-checker' ), true );
			}
			return self::result( DB::OK, $code, null, '', true );
		}

		if ( $blocker_host || in_array( $code, self::BLOCK_CODES, true ) || self::is_challenge( $response ) ) {
			return self::result( DB::UNVERIFIED, $code, null, __( 'Site blocks automated checks - verify manually.', 'linkhound-broken-link-checker' ), false, true );
		}

		/* translators: %d: HTTP status code. */
		$msg = in_array( $code, array( 404, 410 ), true ) ? __( 'Page not found.', 'linkhound-broken-link-checker' ) : sprintf( __( 'Server returned HTTP %d.', 'linkhound-broken-link-checker' ), $code );
		return self::result( DB::BROKEN, $code, $final_url, $msg, false );
	}

	/**
	 * Check a link and save the result.
	 *
	 * Failures don't go straight to "broken", see CONFIRM_FAILURES / CONFIRM_SPAN.
	 */
	public static function check_and_store( object $link ): string {
		// Read the row again: a batch can hold links that a settings change removed a second ago.
		$fresh = DB::get_link( (int) $link->id );
		if ( ! $fresh ) {
			return (string) $link->status;
		}
		$link = $fresh;
		$r    = self::check( $link->url );
		$now = time();

		// Skipped by the gate: keep the old result, just look again tomorrow.
		if ( ! empty( $r['skipped'] ) ) {
			DB::update_link( (int) $link->id, array( 'next_check' => gmdate( 'Y-m-d H:i:s', $now + DAY_IN_SECONDS ) ) );
			return (string) $link->status;
		}

		$data = array(
			'http_code'    => $r['http_code'],
			'final_url'    => $r['final_url'],
			'message'      => mb_substr( $r['message'], 0, 255 ),
			'last_checked' => gmdate( 'Y-m-d H:i:s', $now ),
		);

		if ( $r['success'] || $r['blocked'] ) {
			$data['status']        = $r['status'];
			$data['fail_count']    = 0;
			$data['first_failure'] = null;
			// Random offset so a big site doesn't recheck everything in the same cron run.
			$data['next_check']    = gmdate( 'Y-m-d H:i:s', $now + ( $r['blocked'] ? 7 * DAY_IN_SECONDS : 3 * DAY_IN_SECONDS ) + wp_rand( 0, 6 * HOUR_IN_SECONDS ) );
		} else {
			$fails = (int) $link->fail_count + 1;
			$first = $link->first_failure ? strtotime( $link->first_failure . ' UTC' ) : $now;

			$confirmed = $fails >= self::CONFIRM_FAILURES && ( $now - $first ) >= self::CONFIRM_SPAN;
			// If our own site says 404 we can trust it right away.
			if ( (int) $link->is_internal && in_array( $r['http_code'], array( 404, 410 ), true ) ) {
				$confirmed = true;
			}

			$data['status']        = $confirmed ? DB::BROKEN : DB::SUSPECT;
			$data['fail_count']    = min( 255, $fails );
			$data['first_failure'] = gmdate( 'Y-m-d H:i:s', $first );
			$data['next_check']    = gmdate( 'Y-m-d H:i:s', $now + ( $confirmed ? 3 * DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS ) );
		}

		DB::update_link( (int) $link->id, $data );

		if ( $data['status'] !== $link->status ) {
			/**
			 * A link's status changed, e.g. suspect -> broken, or broken -> ok after a fix.
			 *
			 * @param int    $link_id    Link ID.
			 * @param string $old_status Previous status.
			 * @param string $new_status New status.
			 * @param object $link       The link row as it was before this check.
			 */
			do_action( 'linkhound_link_status_changed', (int) $link->id, (string) $link->status, $data['status'], $link );
		}

		return $data['status'];
	}

	/**
	 * Request a URL and follow redirects by hand, checking the gate before every hop.
	 *
	 * @return array{response:array|\WP_Error, url:?string, stopped:?string} url = where we
	 *         ended up (null if no redirect), stopped = the external URL we refused to visit.
	 */
	private static function fetch( string $url, string $method ): array {
		$current = $url;
		for ( $hop = 0; $hop <= self::MAX_HOPS; $hop++ ) {
			if ( ! self::may_request( $current ) ) {
				return array( 'response' => null, 'url' => $current, 'stopped' => $current );
			}
			$response = self::request( $current, $method );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$location = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );
			if ( is_array( $location ) ) {
				$location = (string) end( $location );
			}
			if ( ! in_array( $code, self::REDIRECT_CODES, true ) || '' === (string) $location ) {
				return array( 'response' => $response, 'url' => $current === $url ? null : $current, 'stopped' => null );
			}
			// Location may be relative or protocol-relative.
			$current = \WP_Http::make_absolute_url( (string) $location, $current );
			if ( 303 === $code ) {
				$method = 'HEAD' === $method ? 'HEAD' : 'GET';
			}
		}
		return array(
			'response' => new \WP_Error( 'linkhound_too_many_redirects', __( 'Too many redirects.', 'linkhound-broken-link-checker' ) ),
			'url'      => null,
			'stopped'  => null,
		);
	}

	/** A link that redirects to an address the settings don't let us visit. We stopped before that hop. */
	private static function stopped_result( string $target ): array {
		$message = 'excluded' === self::blocked_reason( $target )
			? __( 'Redirects to a domain on your "Never check these domains" list. Not followed.', 'linkhound-broken-link-checker' )
			: __( 'Redirects to another website. Not followed, because checking links to other websites is off.', 'linkhound-broken-link-checker' );
		return self::result( DB::UNVERIFIED, 0, $target, $message, false, true );
	}

	private static function request( string $url, string $method ) {
		$args = array(
			'method'              => $method,
			'timeout'             => (int) apply_filters( 'linkhound_request_timeout', 10 ),
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 64 * KB_IN_BYTES, // don't pull down whole PDFs/videos just to see if they exist
			'user-agent'          => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 LinkHound/' . LINKHOUND_VERSION,
			'headers'             => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.9',
			),
		);
		$args = (array) apply_filters( 'linkhound_request_args', $args, $url );
		// Never let the HTTP API follow redirects on its own: fetch() checks every hop.
		$args['redirection'] = 0;
		return wp_safe_remote_request( $url, $args );
	}

	/**
	 * Links to our own site - look them up directly instead of doing an HTTP request.
	 *
	 * Originally this went through HTTP like everything else, but on Local (and plenty
	 * of shared hosts) the site requesting itself just times out while it's busy
	 * running the check. Looking things up in the DB / on disk is instant anyway.
	 *
	 * Returns null if we can't tell, caller then does a normal HTTP check.
	 */
	public static function check_internal( string $url ): ?array {
		if ( ! self::is_internal_url( $url ) ) {
			return null;
		}
		$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$query     = (string) wp_parse_url( $url, PHP_URL_QUERY );

		// Front page.
		if ( '' === $query && rtrim( $path, '/' ) === rtrim( $home_path, '/' ) ) {
			return self::result( DB::OK, 200, null, '', true );
		}
		// The front page of another language (Polylang / WPML): /sv/ or ?lang=sv.
		if ( self::is_language_home( $url ) ) {
			return self::result( DB::OK, 200, null, '', true );
		}

		// Uploaded files: check the disk.
		$uploads  = wp_get_upload_dir();
		$up_path  = (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		if ( $up_path && str_starts_with( $path, trailingslashit( $up_path ) ) ) {
			$file = $uploads['basedir'] . '/' . rawurldecode( substr( $path, strlen( trailingslashit( $up_path ) ) ) );
			$real = realpath( $file );
			$base = realpath( $uploads['basedir'] );
			if ( $real && $base && str_starts_with( $real, $base ) && is_file( $real ) ) {
				return self::result( DB::OK, 200, null, '', true );
			}
			if ( ! $real ) {
				return self::result( DB::BROKEN, 404, null, __( 'File not found in uploads.', 'linkhound-broken-link-checker' ), false );
			}
			return null;
		}

		// Posts, pages, CPTs.
		$post_id = url_to_postid( $url );
		if ( $post_id ) {
			$status = get_post_status( $post_id );
			if ( 'publish' === $status ) {
				return self::result( DB::OK, 200, null, '', true );
			}
			if ( 'trash' === $status ) {
				return self::result( DB::BROKEN, 404, null, __( 'Links to a post in the trash.', 'linkhound-broken-link-checker' ), false );
			}
			if ( in_array( $status, array( 'draft', 'pending', 'private', 'future' ), true ) ) {
				/* translators: %s: post status. */
				return self::result( DB::BROKEN, 404, null, sprintf( __( 'Links to a post that is not published (%s).', 'linkhound-broken-link-checker' ), $status ), false );
			}
		}

		// A post in the trash: WordPress renamed its slug to "slug__trashed", so
		// url_to_postid() can't see it any more. Same page, so we can say what happened.
		if ( self::trashed_post_for( $url ) ) {
			return self::result( DB::BROKEN, 404, null, __( 'Links to a post in the trash.', 'linkhound-broken-link-checker' ), false );
		}

		// Archives, category pages, custom rewrite rules...
		// TODO: could probably resolve these with WP::parse_request() too.
		return null;
	}

	/** The trashed post this URL pointed to before it was trashed, or 0. */
	public static function trashed_post_for( string $url ): int {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return 0;
		}
		$slug = sanitize_title( rawurldecode( basename( $path ) ) );
		foreach ( DB::trashed_ids_by_slug( $slug ) as $id ) {
			// Its address as it was: trashed pages get a ?page_id= permalink, so ask for the published one.
			$post = get_post( (int) $id );
			if ( ! $post ) {
				continue;
			}
			$was_post              = clone $post;
			$was_post->post_status = 'publish';
			$was_post->post_name   = $slug;
			$was = trim( (string) wp_parse_url( (string) get_permalink( $was_post ), PHP_URL_PATH ), '/' );
			if ( strtolower( rawurldecode( $was ) ) === strtolower( rawurldecode( $path ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	private static function is_language_home( string $url ): bool {
		if ( ! class_exists( 'QuietPlugins\\Languages' ) || ! \QuietPlugins\Languages::active() ) {
			return false;
		}
		$norm = static fn( string $u ): string => strtolower( rtrim( (string) preg_replace( '#^https?://(www\.)?#i', '', $u ), '/' ) );
		foreach ( \QuietPlugins\Languages::home_urls() as $home ) {
			if ( $norm( $url ) === $norm( $home ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_bot_blocker( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		foreach ( (array) apply_filters( 'linkhound_bot_blockers', self::BOT_BLOCKERS ) as $suffix ) {
			if ( $host === $suffix || str_ends_with( $host, '.' . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_challenge( $response ): bool {
		$server = strtolower( (string) wp_remote_retrieve_header( $response, 'server' ) );
		if ( wp_remote_retrieve_header( $response, 'cf-mitigated' ) ) {
			return true;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		// A 503 from Cloudflare/Akamai/Sucuri is pretty much always their bot check page.
		return 503 === $code && ( str_contains( $server, 'cloudflare' ) || str_contains( $server, 'akamai' ) || str_contains( $server, 'sucuri' ) );
	}

	// http -> https, www vs non-www and trailing slashes aren't worth showing as a redirect.
	private static function differs( string $a, string $b ): bool {
		$norm = static function ( string $u ): string {
			$u = preg_replace( '#^https?://#i', '', $u );
			$u = preg_replace( '#^www\.#i', '', $u );
			return strtolower( rtrim( $u, '/' ) );
		};
		return $norm( $a ) !== $norm( $b );
	}

	private static function friendly_error( string $msg ): string {
		$m = strtolower( $msg );
		if ( str_contains( $m, 'could not resolve' ) || str_contains( $m, 'resolve host' ) ) {
			return __( 'Domain does not exist (DNS lookup failed).', 'linkhound-broken-link-checker' );
		}
		if ( str_contains( $m, 'timed out' ) || str_contains( $m, 'timeout' ) ) {
			return __( 'Server did not respond in time.', 'linkhound-broken-link-checker' );
		}
		if ( str_contains( $m, 'ssl' ) || str_contains( $m, 'certificate' ) ) {
			return __( 'SSL certificate problem.', 'linkhound-broken-link-checker' );
		}
		if ( str_contains( $m, 'refused' ) ) {
			return __( 'Connection refused.', 'linkhound-broken-link-checker' );
		}
		return mb_substr( $msg, 0, 200 );
	}

	private static function result( string $status, int $code, ?string $final, string $message, bool $success, bool $blocked = false, bool $skipped = false ): array {
		return array(
			'status'    => $status,
			'http_code' => $code,
			'final_url' => $final,
			'message'   => $message,
			'success'   => $success,
			'blocked'   => $blocked,
			'skipped'   => $skipped,
		);
	}
}
