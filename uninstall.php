<?php
/**
 * Uninstall handler
 *
 * Runs when someone deletes the plugin. Removes the plugin's two settings.
 *
 * Kept on purpose:
 * - `_rss_chat_routing`, the choice a person made for a post.
 * - `_rss_chat_routing_receipts` and the `rss_chat_routing_claim_*` options,
 *   the record of what was sent. When a send times out, only its claim stops
 *   the post from going to rss.chat a second time after a reinstall.
 * - Everything RSS Chat stores, which belongs to that plugin.
 *
 * @package RSS_Chat_Routing
 */

// Abort if not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$rss_chat_routing_site_ids = is_multisite()
	? get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	)
	: array( get_current_blog_id() );

foreach ( $rss_chat_routing_site_ids as $rss_chat_routing_site_id ) {
	if ( is_multisite() ) {
		switch_to_blog( $rss_chat_routing_site_id );
	}

	delete_option( 'rss_chat_routing' );
	delete_option( 'rss_chat_routing_ability_set_route' );

	if ( is_multisite() ) {
		restore_current_blog();
	}
}
