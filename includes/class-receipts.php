<?php
/**
 * Keep a receipt for every outbound delivery, so nothing sends twice silently.
 *
 * The parent sends a post with API::new_post() and drops any error
 * (class-syndication.php:171-173 at 6c8bf89). Its only guard against a second
 * send is an empty _rss_chat_id, read before a request that may run for 15
 * seconds (class-syndication.php:142, class-api.php:174). Two requests that
 * pass that read together both send, and a timeout leaves nothing behind.
 *
 * This class names each delivery by (post ID, destination, account). Before
 * the parent's /newpost leaves the site it claims that key with INSERT IGNORE
 * on the options table, as the parent's backfeed lease does: the unique index
 * on option_name lets one request through. It then records how the request
 * ended:
 *
 * - sent:    a 2xx with a numeric id, the reply the parent stores.
 * - failed:  the server said no (4xx, or rss.chat's 503 error signal,
 *            class-api.php:185), cURL never connected (errno 6 or 7), or
 *            WordPress never ran the request (a blocked host, or another
 *            pre_http_request filter answered it). The claim is released,
 *            so the next save sends again.
 * - unknown: anything else, a timeout (cURL 28) first. The item may exist on
 *            rss.chat, so the claim stays and nothing sends until retry() is
 *            called on purpose.
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delivery receipts and the claim that keeps a send single.
 */
class Receipts {

	/**
	 * Post meta holding this post's receipts, keyed by delivery key.
	 */
	const META_KEY = '_rss_chat_routing_receipts';

	/**
	 * Option name prefix of a delivery claim.
	 */
	const CLAIM_PREFIX = 'rss_chat_routing_claim_';

	/**
	 * Request arg that marks this class's own re-issued request.
	 */
	const REQUEST_ARG = 'rss_chat_routing_delivery';

	/**
	 * Seconds after which a send still marked sending reads as unknown: the
	 * request that owned it ended without recording an outcome.
	 */
	const STALE_AFTER = 60;

	/**
	 * The cURL errors raised before a connection opened, so nothing was sent.
	 */
	const NEVER_CONNECTED = array( 6, 7 );

	/**
	 * Post whose /newpost item the parent just built, or 0.
	 *
	 * @var int
	 */
	private static $armed = 0;

	/**
	 * Whether WordPress ran the claimed request: http_api_debug fired for it.
	 *
	 * @var bool
	 */
	private static $reached = false;

	/**
	 * Hook the parent's last step before a post send, and the send itself.
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'rss_chat_post_item', array( __CLASS__, 'arm' ), PHP_INT_MAX, 2 );
		// After the link shim (10), so the claimed request is the final one.
		\add_filter( 'pre_http_request', array( __CLASS__, 'deliver' ), 11, 3 );
		\add_action( 'http_api_debug', array( __CLASS__, 'reached' ), 10, 4 );
	}

	/**
	 * Note that WordPress ran the claimed request. WP_Http fires this after
	 * every request it runs, and for a blocked host or a bad URL, but not
	 * when a pre_http_request filter answers instead (class-wp-http.php:259-422).
	 *
	 * @param mixed                $response HTTP response or WP_Error.
	 * @param string               $context  Context.
	 * @param string               $transport Transport class.
	 * @param array<string, mixed> $args     Request args.
	 * @return void
	 */
	public static function reached( $response, $context, $transport, $args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- action signature.
		if ( \is_array( $args ) && isset( $args[ self::REQUEST_ARG ] ) ) {
			self::$reached = true;
		}
	}

	/**
	 * The parent is about to send this post: its own guards have passed.
	 *
	 * @param array<string, mixed> $item The item payload.
	 * @param \WP_Post             $post The post.
	 * @return array<string, mixed>
	 */
	public static function arm( $item, $post ) {
		self::$armed = $post instanceof \WP_Post ? (int) $post->ID : 0;
		return $item;
	}

	/**
	 * Claim the delivery, send it, and record how it ended.
	 *
	 * @param mixed                $response Short-circuit value from earlier filters.
	 * @param array<string, mixed> $args     Request args.
	 * @param string               $url      Request URL.
	 * @return mixed
	 */
	public static function deliver( $response, $args, $url ) {
		if ( isset( $args[ self::REQUEST_ARG ] ) || 0 !== \strpos( $url, \RSS_Chat\Plugin::server_url() . '/newpost' ) ) {
			return $response;
		}

		// The arm is for this /newpost only, even when another filter
		// answered it: the next one may be a comment reply.
		$post_id     = self::$armed;
		self::$armed = 0;
		if ( false !== $response || 0 === $post_id ) {
			return $response;
		}

		$key = self::key( $post_id );

		if ( ! self::claim( $key ) ) {
			return new \WP_Error(
				'rss_chat_routing_delivery_held',
				\__( 'This post already has a delivery to rss.chat that was sent, is in flight, or ended without a clear answer.', 'rss-chat-routing' )
			);
		}

		$record = self::get( $post_id );
		self::write(
			$post_id,
			$key,
			array(
				'state'    => 'sending',
				'status'   => 0,
				'error'    => '',
				'attempts' => ( isset( $record['attempts'] ) ? (int) $record['attempts'] : 0 ) + 1,
			)
		);

		$args[ self::REQUEST_ARG ] = $key;
		self::$reached             = false;
		$result                    = \wp_remote_request( $url, $args );

		$outcome = self::classify( $result, self::$reached );
		self::write( $post_id, $key, $outcome );
		if ( 'failed' === $outcome['state'] ) {
			self::release( $key );
		}

		return $result;
	}

	/**
	 * Sort a /newpost result into sent, failed or unknown.
	 *
	 * @param array<string, mixed>|\WP_Error $result  The HTTP API result.
	 * @param bool                           $reached Whether WordPress ran the request.
	 * @return array{state:string,status:int,error:string,remote_id?:int}
	 */
	public static function classify( $result, $reached = true ) {
		if ( \is_wp_error( $result ) ) {
			// WP_Http turns transport failures into http_request_failed with
			// the transport's message (class-wp-http.php:424); cURL's names
			// its errno (Requests Transport/Curl.php:491). A blocked host is
			// http_request_not_executed (class-wp-http.php:284). An error
			// WordPress never ran came from a pre_http_request filter.
			$errno    = \preg_match( '/^cURL error (\d+):/', $result->get_error_message(), $match ) ? (int) $match[1] : 0;
			$not_sent = ! $reached
				|| 'http_request_not_executed' === $result->get_error_code()
				|| \in_array( $errno, self::NEVER_CONNECTED, true );

			return array(
				'state'  => $not_sent ? 'failed' : 'unknown',
				'status' => 0,
				'error'  => $errno > 0 ? 'curl_' . $errno : (string) $result->get_error_code(),
			);
		}

		$status = (int) \wp_remote_retrieve_response_code( $result );

		if ( $status >= 200 && $status < 300 ) {
			$body = \json_decode( (string) \wp_remote_retrieve_body( $result ), true );
			if ( \is_array( $body ) && isset( $body['id'] ) && (int) $body['id'] > 0 ) {
				return array(
					'state'     => 'sent',
					'status'    => $status,
					'error'     => '',
					'remote_id' => (int) $body['id'],
				);
			}

			return array(
				'state'  => 'unknown',
				'status' => $status,
				'error'  => 'no_remote_id',
			);
		}

		$definite = ( $status >= 400 && $status < 500 ) || 503 === $status;

		return array(
			'state'  => $definite ? 'failed' : 'unknown',
			'status' => $status,
			'error'  => 'http_' . $status,
		);
	}

	/**
	 * Send an unknown or failed delivery again, on purpose.
	 *
	 * An accepted receipt, the parent's remote ID or a sent record, is
	 * reconciled first and blocks the send. So does a send still in flight:
	 * a sending record younger than STALE_AFTER owns the claim.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> The receipt afterwards.
	 */
	public static function retry( $post_id ) {
		$post = \get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		$post_id = (int) $post->ID;
		$key     = self::key( $post_id );
		$record  = self::get( $post_id );
		$remote  = (int) \get_post_meta( $post_id, \RSS_Chat\Plugin::META_ID, true );

		if ( $remote > 0 || ( isset( $record['state'] ) && 'sent' === $record['state'] ) ) {
			self::claim( $key );
			self::write(
				$post_id,
				$key,
				array(
					'state'     => 'sent',
					'remote_id' => $remote > 0 ? $remote : (int) $record['remote_id'],
				)
			);
			return self::get( $post_id );
		}

		if ( isset( $record['state'] ) && 'sending' === $record['state'] ) {
			// get() reads a stale sending record as unknown, so this one is live.
			return $record;
		}

		$attempts = isset( $record['attempts'] ) ? (int) $record['attempts'] : 0;

		self::release( $key );
		Router::push_now( $post );

		$after = self::get( $post_id );
		if ( isset( $record['state'] ) && 'unknown' === $record['state']
			&& ( isset( $after['attempts'] ) ? (int) $after['attempts'] : 0 ) === $attempts ) {
			// Nothing went out (held, ineligible, disconnected): keep the hold.
			self::claim( $key );
		}

		return self::get( $post_id );
	}

	/**
	 * The receipt for this post's delivery to the connected account.
	 *
	 * A post the parent delivered before receipts existed has no record and
	 * reads as sent from its remote ID.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> Empty when nothing was ever sent.
	 */
	public static function get( $post_id ) {
		$post_id = (int) $post_id;
		$all     = \get_post_meta( $post_id, self::META_KEY, true );
		$key     = self::key( $post_id );

		if ( \is_array( $all ) && isset( $all[ $key ] ) && \is_array( $all[ $key ] ) ) {
			$record = $all[ $key ];
			if ( 'sending' === $record['state'] && \time() - (int) $record['updated'] > self::STALE_AFTER ) {
				$record['state'] = 'unknown';
			}
			return $record;
		}

		$remote = (int) \get_post_meta( $post_id, \RSS_Chat\Plugin::META_ID, true );
		if ( $remote > 0 ) {
			return self::record(
				$post_id,
				array(
					'state'     => 'sent',
					'remote_id' => $remote,
				)
			);
		}

		return array();
	}

	/**
	 * The delivery key: post, destination server and account.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function key( $post_id ) {
		$account = \RSS_Chat\Plugin::get_account();
		return \md5( (int) $post_id . '|' . \RSS_Chat\Plugin::server_url() . '|' . \strtolower( (string) $account['email'] ) );
	}

	/**
	 * A full receipt record. The account is the public screenname; the email
	 * and login code never leave the parent's option.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $fields  Fields to set.
	 * @return array<string, mixed>
	 */
	private static function record( $post_id, array $fields ) {
		$account = \RSS_Chat\Plugin::get_account();

		return \array_merge(
			array(
				'post_id'     => (int) $post_id,
				'destination' => \RSS_Chat\Plugin::server_url(),
				'account'     => (string) $account['screenname'],
				'state'       => '',
				'remote_id'   => 0,
				'status'      => 0,
				'error'       => '',
				'attempts'    => 0,
				'updated'     => \time(),
			),
			$fields
		);
	}

	/**
	 * Merge fields into this delivery's receipt.
	 *
	 * @param int                  $post_id Post ID.
	 * @param string               $key     Delivery key.
	 * @param array<string, mixed> $fields  Fields to set.
	 * @return void
	 */
	private static function write( $post_id, $key, array $fields ) {
		$all = \get_post_meta( $post_id, self::META_KEY, true );
		$all = \is_array( $all ) ? $all : array();
		$old = isset( $all[ $key ] ) && \is_array( $all[ $key ] ) ? $all[ $key ] : array();

		$fields['updated'] = \time();
		$all[ $key ]       = self::record( $post_id, \array_merge( $old, $fields ) );

		\update_post_meta( $post_id, self::META_KEY, $all );
	}

	/**
	 * Take the delivery claim, unless another request holds it.
	 *
	 * @param string $key Delivery key.
	 * @return bool Whether this request owns the claim.
	 */
	private static function claim( $key ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
				self::CLAIM_PREFIX . $key,
				(string) \time(),
				'off'
			)
		);

		\wp_cache_delete( self::CLAIM_PREFIX . $key, 'options' );
		\wp_cache_delete( 'notoptions', 'options' );

		return 1 === (int) $inserted;
	}

	/**
	 * Give the claim back, so the next send may go.
	 *
	 * @param string $key Delivery key.
	 * @return void
	 */
	private static function release( $key ) {
		\delete_option( self::CLAIM_PREFIX . $key );
	}
}
