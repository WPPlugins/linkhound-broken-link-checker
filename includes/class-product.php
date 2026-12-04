<?php
/**
 * LinkHound's entry in the shared Quiet Plugins menu. Loaded on every request
 * (not only in wp-admin), because the shared reports also run from cron.
 *
 * @package LinkHound
 */

namespace LinkHound;

defined( 'ABSPATH' ) || exit;

class Product {

	/** Our entry in the shared Quiet Plugins menu. */
	public static function product( array $products ): array {
		$products['linkhound'] = array(
			'name'    => 'LinkHound',
			'icon'    => LINKHOUND_URL . 'assets/icon-128.png',
			'tint'    => '#fff3ea',
			'ink'     => '#a8420b',
			'cap'     => 'edit_others_posts' /* Admin::CAP */,
			'render'  => array( 'LinkHound\\Admin', 'render' ),
			'summary' => array( 'LinkHound\\Admin', 'summary' ),
			'badge'   => static fn() => (int) DB::status_counts()[ DB::BROKEN ],
			'order'   => 10,
			'dashicon' => 'dashicons-admin-links',
			'file'     => LINKHOUND_FILE,
			'search'   => __( 'broken links link checker redirects', 'linkhound-broken-link-checker' ),
			'help'    => 'https://quietplugins.com/linkhound/help/',
			'reviews' => 'https://wordpress.org/support/plugin/linkhound-broken-link-checker/reviews/#new-post',
			'color'   => '#c2410c', // LinkHound orange, on its reports.
			// Shown once, quietly, in our own Settings tab. LinkHound Pro sets 'active'.
			'pro'     => array(
				'url'      => 'https://quietplugins.com/linkhound/#plans',
				'title'    => __( 'Hear about broken links the moment they happen', 'linkhound-broken-link-checker' ),
				'features' => array(
					__( 'Instant alerts by email, Slack, Discord or webhook', 'linkhound-broken-link-checker' ),
					__( 'A 404 log of the missing pages visitors run into', 'linkhound-broken-link-checker' ),
					__( 'Redirects: send old addresses to the right page in one click', 'linkhound-broken-link-checker' ),
					__( 'Branded client reports, scheduled full scans and CSV export', 'linkhound-broken-link-checker' ),
				),
			),
		);
		return $products;
	}
}
