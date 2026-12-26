<?php
/**
 * Reply-import modes, and the one-reply-one-comment guarantee.
 *
 * Three modes, chosen on the settings screen:
 *
 *   legacy      The parent plugin's importer runs as it always has: replies
 *               become ordinary comments marked protocol=rss.chat. The
 *               default — existing installs keep their behavior until the
 *               administrator chooses otherwise.
 *   webmention  Replies are expected to arrive as real, verified Webmentions
 *               (sent by the rss.chat server, received and verified by the
 *               Webmention plugin). The legacy importer is switched off so
 *               the same reply can't be imported twice.
 *   disabled    No replies are imported at all.
 *
 * The cross-mode dedup: an rss.chat reply's Webmention source URL IS its
 * guid (https://server/?id=N), and legacy-imported comments store that guid
 * in comment meta. When a Webmention arrives whose source matches a
 * legacy-imported comment on the same post, it is rejected as a duplicate —
 * the legacy comment stays exactly as it is. That mapping already exists on
 * every legacy comment, so no one-time migration table is needed.
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mode switch and Webmention dedup bridge.
 */
class Reply_Import {

	/**
	 * Hook everything. Called from bootstrap when the parent is active.
	 *
	 * @return void
	 */
	public static function init() {
		self::apply_mode();

		// Re-apply when the settings are saved, so a mode change takes
		// effect in the same request instead of the next one.
		\add_action( 'update_option_' . Rules::OPTION, array( __CLASS__, 'apply_mode' ), 10, 0 );

		\add_filter( 'webmention_comment_data', array( __CLASS__, 'reject_legacy_duplicate' ), 13 );

		// Patched parents ask this filter before importing; stock parents
		// rely on apply_mode() unhooking the importer instead.
		\add_filter( 'rss_chat_backfeed_enabled', array( __CLASS__, 'filter_backfeed_enabled' ) );
	}

	/**
	 * The importer switch, for parents that ask via the filter.
	 *
	 * @param bool $enabled The parent's own answer.
	 * @return bool
	 */
	public static function filter_backfeed_enabled( $enabled ) {
		return $enabled && 'legacy' === Rules::settings()['reply_import'];
	}

	/**
	 * Turn the parent's legacy importer on or off to match the mode.
	 *
	 * The parent registers its cron callback on plugins_loaded 10; this runs
	 * later, so removing all callbacks from its private cron hook is a clean
	 * off-switch. Switching back re-adds a fresh (stateless) importer.
	 *
	 * @return void
	 */
	public static function apply_mode() {
		if ( ! \class_exists( '\\RSS_Chat\\Backfeed' ) ) {
			return;
		}

		$mode = Rules::settings()['reply_import'];

		if ( 'legacy' === $mode ) {
			if ( false === \has_action( \RSS_Chat\Backfeed::HOOK ) ) {
				\add_action( \RSS_Chat\Backfeed::HOOK, array( new \RSS_Chat\Backfeed(), 'run' ) );
			}
			return;
		}

		\remove_all_actions( \RSS_Chat\Backfeed::HOOK );
	}

	/**
	 * Reject a Webmention that duplicates a legacy-imported rss.chat reply.
	 *
	 * Runs after the Webmention plugin's own dedup (priority 12), which
	 * matches earlier *webmention* comments: when that matched, comment_ID
	 * is set and this is an update of a genuine Webmention — pass it
	 * through. Only a source colliding with a comment the legacy importer
	 * created (protocol rss.chat in either stored spelling, same post) is
	 * turned away, which keeps that comment intact instead of
	 * double-importing or rewriting it.
	 *
	 * @param array<string, mixed>|\WP_Error $commentdata Webmention comment data.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reject_legacy_duplicate( $commentdata ) {
		if ( ! \is_array( $commentdata ) ) {
			return $commentdata;
		}
		if ( ! empty( $commentdata['comment_ID'] ) ) {
			return $commentdata;
		}

		$source = '';
		if ( isset( $commentdata['comment_meta']['webmention_source_url'] ) ) {
			$source = (string) $commentdata['comment_meta']['webmention_source_url'];
		} elseif ( isset( $commentdata['source'] ) ) {
			$source = (string) $commentdata['source'];
		}
		if ( '' === $source || empty( $commentdata['comment_post_ID'] ) ) {
			return $commentdata;
		}

		$legacy = \get_comments(
			array(
				'post_id'    => (int) $commentdata['comment_post_ID'],
				'status'     => 'any',
				'number'     => 1,
				'fields'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => \RSS_Chat\Plugin::META_GUID,
						'value'   => self::source_spellings( $source ),
						'compare' => 'IN',
					),
					array(
						'key'     => \RSS_Chat\Plugin::META_PROTOCOL,
						'value'   => self::legacy_protocols(),
						'compare' => 'IN',
					),
				),
			)
		);

		if ( empty( $legacy ) ) {
			return $commentdata;
		}

		return new \WP_Error(
			'rss_chat_routing_duplicate',
			\__( 'This rss.chat reply was already imported as a comment.', 'rss-chat-routing' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Every guid spelling a webmention source could correspond to.
	 *
	 * The server's webmention source is its /item?id=N page, while the item
	 * guid — what legacy comments store — is /?id=N on the same host. Both
	 * name the same reply, so the dedup accepts either.
	 *
	 * @param string $source Webmention source URL.
	 * @return string[]
	 */
	private static function source_spellings( $source ) {
		$guid = self::source_guid( $source );
		return $guid === $source ? array( $source ) : array( $source, $guid );
	}

	/**
	 * Use the same source identity when comparing saved replies.
	 *
	 * @param string $source Webmention source URL or stored GUID.
	 * @return string
	 */
	private static function source_guid( $source ) {
		$parts = \wp_parse_url( $source );
		if ( isset( $parts['path'], $parts['query'] ) && '/item' === $parts['path'] ) {
			return \str_replace( '/item?', '/?', $source );
		}

		return $source;
	}

	/**
	 * Every value a legacy-imported comment's `protocol` meta can hold.
	 *
	 * The parent writes Plugin::PROTOCOL ('rss.chat'), but the Webmention
	 * plugin registers `protocol` comment meta with sanitize_key, so while
	 * that plugin is active the stored value is 'rsschat'. Replies imported
	 * with and without it carry different spellings; both match, and
	 * neither is rewritten.
	 *
	 * @return string[]
	 */
	private static function legacy_protocols() {
		return \array_values(
			\array_unique(
				array(
					\RSS_Chat\Plugin::PROTOCOL,
					\sanitize_key( \RSS_Chat\Plugin::PROTOCOL ),
				)
			)
		);
	}

	/**
	 * Summarize recent local source matches without contacting the server.
	 *
	 * @return array{checked: int, duplicate_groups: int, limited: bool}
	 */
	private static function local_duplicates() {
		$summary = array(
			'checked'          => 0,
			'duplicate_groups' => 0,
			'limited'          => false,
		);
		if ( ! is_parent_active() ) {
			return $summary;
		}

		$limit     = 250;
		$protocols = self::legacy_protocols();
		$comments  = \get_comments(
			array(
				'status'     => 'any',
				'number'     => $limit + 1,
				'orderby'    => 'comment_ID',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					array(
						'relation' => 'AND',
						array(
							'key'     => \RSS_Chat\Plugin::META_PROTOCOL,
							'value'   => $protocols,
							'compare' => 'IN',
						),
						array(
							'key'     => \RSS_Chat\Plugin::META_GUID,
							'compare' => 'EXISTS',
						),
					),
					array(
						'key'     => 'webmention_source_url',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$summary['limited'] = \count( $comments ) > $limit;
		$groups             = array();
		foreach ( \array_slice( $comments, 0, $limit ) as $comment ) {
			$id     = $comment->comment_ID;
			$legacy = \in_array( \get_comment_meta( $id, \RSS_Chat\Plugin::META_PROTOCOL, true ), $protocols, true );
			$source = \get_comment_meta( $id, $legacy ? \RSS_Chat\Plugin::META_GUID : 'webmention_source_url', true );
			if ( ! \is_string( $source ) || '' === $source ) {
				continue;
			}
			$key                      = $comment->comment_post_ID . ':' . self::source_guid( $source );
			$groups[ $key ]['count']  = ( $groups[ $key ]['count'] ?? 0 ) + 1;
			$groups[ $key ]['legacy'] = $legacy || ! empty( $groups[ $key ]['legacy'] );
			++$summary['checked'];
		}

		foreach ( $groups as $group ) {
			if ( $group['legacy'] && $group['count'] > 1 ) {
				++$summary['duplicate_groups'];
			}
		}

		return $summary;
	}

	/**
	 * What webmention mode has to work with on the current site.
	 *
	 * @return array<string, mixed>
	 */
	public static function status() {
		return array(
			'mode'                     => Rules::settings()['reply_import'],
			'webmention_plugin_active' => \class_exists( '\\Webmention\\Receiver' ) || \function_exists( 'webmention_init' ),
			'server_support_confirmed' => false,
			'local_duplicates'         => self::local_duplicates(),
		);
	}
}
