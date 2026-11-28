<?php
/**
 * Weekly email digest - only sent when there are confirmed broken links.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Notifier {

	const CRON_HOOK = 'linkhound_weekly_digest';

	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'send_digest' ) );
		if ( Settings::get( 'email_digest' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::CRON_HOOK );
			}
		} else {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	public static function send_digest(): void {
		// Asked again when the email is due: switched off means not one more email.
		if ( empty( Settings::live()['email_digest'] ) ) {
			return;
		}
		$broken = DB::broken_links( 25 );
		if ( ! $broken ) {
			return;
		}
		$total = DB::status_counts()[ DB::BROKEN ];
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: 1: number of broken links, 2: site name. */
		$subject = sprintf( _n( '[LinkHound] %1$d broken link on %2$s', '[LinkHound] %1$d broken links on %2$s', $total, 'linkhound-broken-link-checker' ), $total, $site );

		$lines = array();
		foreach ( $broken as $b ) {
			$lines[] = '- ' . $b->url . ( $b->message ? '  (' . $b->message . ')' : '' );
		}
		$body = implode( "\n", $lines ) . "\n\n" . __( 'Fix them here:', 'linkhound-broken-link-checker' ) . ' ' . admin_url( 'admin.php?page=linkhound&status=broken' );

		$to = sanitize_email( (string) Settings::live()['email_to'] );
		if ( '' !== $to ) {
			wp_mail( $to, $subject, $body );
		}
	}
}
