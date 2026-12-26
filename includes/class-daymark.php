<?php
/**
 * Route a Mark from Daymark's native create request on its final state.
 *
 * Daymark 0.23.0 inserts a Mark as a published post and classifies it
 * afterwards: wp_insert_post() fires wp_after_insert_post before Daymark
 * saves _daymark_is_mark, the post format and the kind, and before it fires
 * daymark_published. Its create request also ignores a `meta` field, so a
 * routing choice sent there never reaches the post.
 *
 * While that request runs, this class holds every send until Daymark fires
 * daymark_published for the post, and saves an Inherit, Hold or Send sent as
 * `meta._rss_chat_routing` at that point, before any send. The parent's
 * rest_after_insert_post push, which Daymark fires after classifying, then
 * decides from the final state. Marks created outside the REST route
 * (share target, bookmarklet, comment delivery) are not covered; see the
 * upstream contract in the Daymark interoperability project.
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds RSS Chat sends for a Mark until Daymark has classified it.
 */
class Daymark {

	/**
	 * Daymark's native create route.
	 */
	const CREATE_ROUTE = '#^/daymark/v1/marks/?$#';

	/**
	 * The create request in flight, or null.
	 *
	 * @var \WP_REST_Request|null
	 */
	private static $request = null;

	/**
	 * Post IDs Daymark has classified during that request.
	 *
	 * @var array<int, true>
	 */
	private static $classified = array();

	/**
	 * Watch Daymark's create request and its classification hook.
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'begin' ), 10, 3 );
		\add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'end' ), 10, 3 );
		\add_action( 'daymark_published', array( __CLASS__, 'classified' ), 10, 1 );
	}

	/**
	 * Start holding when Daymark's create request begins.
	 *
	 * @param mixed                $response Response so far.
	 * @param array<string, mixed> $handler  Route handler.
	 * @param \WP_REST_Request     $request  Request.
	 * @return mixed
	 */
	public static function begin( $response, $handler, $request ) {
		if (
			$request instanceof \WP_REST_Request
			&& 'POST' === $request->get_method()
			&& \preg_match( self::CREATE_ROUTE, $request->get_route() )
		) {
			self::$request    = $request;
			self::$classified = array();
		}

		return $response;
	}

	/**
	 * Stop holding when that request ends.
	 *
	 * @param mixed                $response Response.
	 * @param array<string, mixed> $handler  Route handler.
	 * @param \WP_REST_Request     $request  Request.
	 * @return mixed
	 */
	public static function end( $response, $handler, $request ) {
		if ( $request === self::$request ) {
			self::$request    = null;
			self::$classified = array();
		}

		return $response;
	}

	/**
	 * Whether a post is waiting for Daymark to finish classifying it.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_pending( $post_id ) {
		return null !== self::$request && ! isset( self::$classified[ (int) $post_id ] );
	}

	/**
	 * Daymark has saved the Mark's type, format and kind. Save the routing
	 * choice from the create request before anything can send.
	 *
	 * @param int $post_id Mark post ID.
	 * @return void
	 */
	public static function classified( $post_id ) {
		$post_id = (int) $post_id;
		if ( null === self::$request || $post_id <= 0 ) {
			return;
		}

		self::$classified[ $post_id ] = true;
		self::store_requested_choice( $post_id, self::$request );
	}

	/**
	 * Save `meta._rss_chat_routing` from the create request, when it is a
	 * known value, the post has no stored choice yet, and the user can edit
	 * the post. Inherit stores nothing.
	 *
	 * @param int              $post_id Mark post ID.
	 * @param \WP_REST_Request $request Daymark's create request.
	 * @return void
	 */
	private static function store_requested_choice( $post_id, $request ) {
		$meta = $request->get_param( 'meta' );
		if ( ! \is_array( $meta ) || ! isset( $meta[ Rules::META_KEY ] ) || ! \is_string( $meta[ Rules::META_KEY ] ) ) {
			return;
		}

		$choice = $meta[ Rules::META_KEY ];
		if ( ! \in_array( $choice, Rules::OVERRIDES, true ) ) {
			return;
		}
		if ( '' !== Rules::override( $post_id ) || ! \current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		\update_post_meta( $post_id, Rules::META_KEY, $choice );
	}
}
