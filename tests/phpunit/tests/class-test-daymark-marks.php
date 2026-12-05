<?php
/**
 * Daymark Marks reach rss.chat only from their final saved state.
 *
 * Daymark 0.23.0 (2391a762) creates a Mark by inserting a published post
 * first and classifying it afterwards: class-publisher.php:874 runs
 * wp_insert_post(), which fires wp_after_insert_post, and only then does it
 * write _daymark_is_mark (:929), the post format (:1006), the kind (:1007)
 * and fire daymark_published (:1027). Its REST controller then fires
 * rest_after_insert_post (class-rest-controller.php:1950, :4514). Its create
 * request never reads a `meta` field, so a routing choice sent there is lost.
 *
 * These tests register a stand-in for that route which replays the same
 * order, load the real RSS Chat parent, and count every outbound request
 * through pre_http_request. Nothing leaves the test process.
 *
 * @package RSS_Chat_Routing
 * @group rss-chat-routing
 */

namespace RSS_Chat_Routing\Tests;

use WP_REST_Request;
use WP_UnitTestCase;
use RSS_Chat\Plugin;
use RSS_Chat_Routing\Rules;

/**
 * Routing for Marks created through Daymark's native create request.
 */
class Test_Daymark_Marks extends WP_UnitTestCase {

	/**
	 * Every outbound HTTP request the test process tried to make.
	 *
	 * @var string[]
	 */
	private $requests = array();

	/**
	 * The post's saved state each time the parent built a /newpost item.
	 *
	 * @var array[]
	 */
	private $sends = array();

	/**
	 * Connect the parent, register the stand-in routes, stub the network.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->requests = array();
		$this->sends    = array();

		\add_filter( 'pre_http_request', array( $this, 'stub_http' ), PHP_INT_MAX, 3 );
		\add_filter( 'rss_chat_post_item', array( $this, 'record_send' ), 99, 2 );

		Plugin::update_account(
			array(
				'email'      => 'me@example.com',
				'code'       => 'secret-code',
				'screenname' => 'me',
			)
		);

		// Post Kinds files a post with no kind under Note when it is saved,
		// which is the kind the parent saw in the saved without-pfbt control.
		\register_taxonomy( 'kind', 'post', array( 'public' => true ) );
		\add_action( 'save_post_post', array( $this, 'default_kind' ) );

		Rules::register_meta();

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$GLOBALS['wp_rest_server'] = null;
		\add_action( 'rest_api_init', array( $this, 'register_daymark_routes' ) );
		\rest_get_server();
	}

	/**
	 * Reset.
	 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', array( $this, 'stub_http' ), PHP_INT_MAX );
		\remove_filter( 'rss_chat_post_item', array( $this, 'record_send' ), 99 );
		\remove_action( 'save_post_post', array( $this, 'default_kind' ) );
		\remove_action( 'rest_api_init', array( $this, 'register_daymark_routes' ) );
		$GLOBALS['wp_rest_server'] = null;
		\delete_option( Rules::OPTION );
		Plugin::clear_account();
		\unregister_taxonomy( 'kind' );
		parent::tear_down();
	}

	/**
	 * Count every outbound request; answer /newpost with a synthetic item
	 * and refuse everything else.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request args.
	 * @param string $url      Request URL.
	 * @return array|\WP_Error
	 */
	public function stub_http( $response, $args, $url ) {
		if ( false !== $response ) {
			// The link shim answered with a re-issued request this stub
			// already counted.
			return $response;
		}

		$this->requests[] = $url;

		if ( false === \strpos( $url, '/newpost' ) ) {
			return new \WP_Error( 'test_network_blocked', 'Tests make no outbound requests.' );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
			'body'     => (string) \wp_json_encode(
				array(
					'id'   => 4242,
					'guid' => 'https://rss.chat/?id=4242',
				)
			),
		);
	}

	/**
	 * Record what the post looked like when the parent decided to send it.
	 *
	 * @param array    $item The item payload.
	 * @param \WP_Post $post The post.
	 * @return array
	 */
	public function record_send( $item, $post ) {
		$this->sends[] = array(
			'id'   => $post->ID,
			'mark' => \get_post_meta( $post->ID, '_daymark_is_mark', true ),
			'kind' => \wp_get_object_terms( $post->ID, 'kind', array( 'fields' => 'slugs' ) ),
		);

		return $item;
	}

	/**
	 * Stand-in for Post Kinds' save-time default.
	 *
	 * @param int $post_id Post id.
	 */
	public function default_kind( $post_id ) {
		if ( ! \wp_get_object_terms( $post_id, 'kind', array( 'fields' => 'ids' ) ) ) {
			\wp_set_object_terms( $post_id, 'note', 'kind' );
		}
	}

	/**
	 * Stand-ins for Daymark 0.23.0's create and update routes.
	 */
	public function register_daymark_routes() {
		$can_publish = function () {
			return \current_user_can( 'publish_posts' );
		};

		\register_rest_route(
			'daymark/v1',
			'/marks',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_mark' ),
				'permission_callback' => $can_publish,
			)
		);

		\register_rest_route(
			'daymark/v1',
			'/marks/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'update_mark' ),
				'permission_callback' => $can_publish,
			)
		);
	}

	/**
	 * Daymark_Publisher::publish() without publish helpers, in its order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function create_mark( WP_REST_Request $request ) {
		$post_data = array(
			'post_type'    => 'post',
			'post_status'  => (string) $request->get_param( 'status' ),
			'post_author'  => \get_current_user_id(),
			'post_title'   => '',
			'post_content' => '<!-- wp:image /--><!-- wp:video /--><!-- wp:paragraph --><p>Synthetic mixed-media Mark</p><!-- /wp:paragraph -->',
		);

		$publish_at = $request->get_param( 'publish_at' );
		if ( $publish_at ) {
			$post_data['post_status']   = 'future';
			$post_data['post_date_gmt'] = $publish_at;
			$post_data['post_date']     = \get_date_from_gmt( $publish_at );
		}

		// class-publisher.php:874. A published Mark fires wp_after_insert_post here.
		$post_id = \wp_insert_post( $post_data, true );

		// Lines 929 and 934 of class-publisher.php.
		\update_post_meta( $post_id, '_daymark_is_mark', '1' );
		\update_post_meta( $post_id, '_daymark_primary_type', 'mixed' );

		// Lines 1006 and 1007: mixed media stays Standard without Post Formats.
		\set_post_format( $post_id, false );
		\wp_set_object_terms( $post_id, 'photo', 'kind' );

		// Line 1027.
		\do_action( 'daymark_published', $post_id, array( 'post_id' => $post_id ) );

		// class-rest-controller.php:1950 → :4514.
		\do_action( 'rest_after_insert_post', \get_post( $post_id ), $request, true );

		return array( 'id' => $post_id );
	}

	/**
	 * Daymark_Publisher::update() publishing a draft, in its order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function update_mark( WP_REST_Request $request ) {
		$post_id = (int) $request['id'];

		// Format, update, then kind: class-publisher.php lines 1336, 1394 and 1477.
		\set_post_format( $post_id, false );
		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		\wp_set_object_terms( $post_id, 'photo', 'kind' );

		\do_action( 'rest_after_insert_post', \get_post( $post_id ), $request, false );

		return array( 'id' => $post_id );
	}

	/**
	 * Send one JSON REST request and fail loudly on an error response.
	 *
	 * @param string $route   Route.
	 * @param array  $payload JSON body.
	 * @return array
	 */
	private function rest( $route, array $payload ) {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) \wp_json_encode( $payload ) );

		$response = \rest_do_request( $request );
		$this->assertFalse( $response->is_error(), $route . ' ' . \wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Create a Mark through the native create request.
	 *
	 * @param array $payload Extra payload fields.
	 * @return int Post id.
	 */
	private function create( array $payload = array() ) {
		$data = $this->rest( '/daymark/v1/marks', $payload + array( 'status' => 'publish' ) );
		$this->assertGreaterThan( 0, (int) $data['id'], 'The stand-in did not create a Mark.' );

		return (int) $data['id'];
	}

	/**
	 * Every send happened after Daymark finished classifying the Mark.
	 */
	private function assertSendsUsedFinalState() {
		foreach ( $this->sends as $send ) {
			$this->assertSame( '1', $send['mark'], 'A send fired before Daymark saved _daymark_is_mark.' );
			$this->assertSame( array( 'photo' ), $send['kind'], 'A send fired before Daymark saved the Photo kind.' );
		}
	}

	/**
	 * A fresh Hold in the native create request produces no outbound HTTP.
	 */
	public function test_fresh_hold_in_native_create_sends_nothing() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'opt_out' ) );

		$post_id = $this->create( array( 'meta' => array( Rules::META_KEY => 'exclude' ) ) );

		$this->assertSame( array(), $this->requests, 'A held Mark made an outbound request.' );
		$this->assertSame( 'exclude', \get_post_meta( $post_id, Rules::META_KEY, true ) );
		$this->assertSame( '', (string) \get_post_meta( $post_id, Plugin::META_ID, true ) );
	}

	/**
	 * A Mark that ends up Photo never matches a Note-only rule.
	 */
	public function test_final_photo_mark_under_note_rule_sends_nothing() {
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'rules',
				'default_format' => '',
				'default_kind'   => 'note',
			)
		);

		$post_id = $this->create();

		$this->assertSame( array( 'photo' ), \wp_get_object_terms( $post_id, 'kind', array( 'fields' => 'slugs' ) ) );
		$this->assertSame( array(), $this->requests, 'A final Photo Mark was sent under a Note-only rule.' );
	}

	/**
	 * An explicit Send in the native create request sends once, with a receipt.
	 */
	public function test_explicit_send_in_native_create_sends_once() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'per_post' ) );

		$post_id = $this->create( array( 'meta' => array( Rules::META_KEY => 'include' ) ) );

		$this->assertCount( 1, $this->requests, 'An explicit Send did not produce exactly one request.' );
		$this->assertSame( 'include', \get_post_meta( $post_id, Rules::META_KEY, true ) );
		$this->assertSame( 4242, (int) \get_post_meta( $post_id, Plugin::META_ID, true ) );
		$this->assertSendsUsedFinalState();
	}

	/**
	 * An inherited send waits for Daymark's final classification.
	 */
	public function test_inherited_standard_send_uses_final_state() {
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'rules',
				'default_format' => 'standard',
				'default_kind'   => '',
			)
		);

		$this->create();

		$this->assertCount( 1, $this->requests );
		$this->assertSendsUsedFinalState();
	}

	/**
	 * An inherited Photo rule still sends a Photo Mark once.
	 */
	public function test_inherited_photo_rule_sends_once() {
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'rules',
				'default_format' => '',
				'default_kind'   => 'photo',
			)
		);

		$this->create();

		$this->assertCount( 1, $this->requests );
		$this->assertSendsUsedFinalState();
	}

	/**
	 * Draft to publish: a Hold or Send saved through core REST is honored.
	 */
	public function test_draft_choice_saved_through_core_rest_is_honored() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'opt_out' ) );

		$held = $this->create( array( 'status' => 'draft' ) );
		$this->rest( '/wp/v2/posts/' . $held, array( 'meta' => array( Rules::META_KEY => 'exclude' ) ) );
		$this->rest( '/daymark/v1/marks/' . $held, array( 'status' => 'publish' ) );

		$this->assertSame( array(), $this->requests, 'A stored Hold was sent.' );

		\update_option( Rules::OPTION, array( 'send_mode' => 'per_post' ) );

		$sent = $this->create( array( 'status' => 'draft' ) );
		$this->rest( '/wp/v2/posts/' . $sent, array( 'meta' => array( Rules::META_KEY => 'include' ) ) );
		$this->rest( '/daymark/v1/marks/' . $sent, array( 'status' => 'publish' ) );

		$this->assertCount( 1, $this->requests, 'A stored Send did not send exactly once.' );
		$this->assertSame( 4242, (int) \get_post_meta( $sent, Plugin::META_ID, true ) );
	}

	/**
	 * Scheduled: the choice from the create request applies when it goes live.
	 */
	public function test_scheduled_mark_honors_choice_from_create() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'per_post' ) );

		$post_id = $this->create(
			array(
				'publish_at' => \gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				'meta'       => array( Rules::META_KEY => 'include' ),
			)
		);

		$this->assertSame( 'future', \get_post_status( $post_id ) );
		$this->assertSame( array(), $this->requests, 'A scheduled Mark was sent early.' );

		\wp_publish_post( $post_id );

		$this->assertCount( 1, $this->requests, 'A scheduled Send did not send exactly once.' );
		$this->assertSendsUsedFinalState();
	}

	/**
	 * A scheduled Mark that ends up Photo never matches a Note-only rule.
	 */
	public function test_scheduled_photo_mark_under_note_rule_sends_nothing() {
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'rules',
				'default_format' => '',
				'default_kind'   => 'note',
			)
		);

		$post_id = $this->create( array( 'publish_at' => \gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		\wp_publish_post( $post_id );

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * An unknown value in the create request is not stored and changes nothing.
	 */
	public function test_unknown_choice_in_create_is_ignored() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'opt_out' ) );

		$post_id = $this->create( array( 'meta' => array( Rules::META_KEY => 'yes' ) ) );

		$this->assertSame( '', \get_post_meta( $post_id, Rules::META_KEY, true ) );
		$this->assertCount( 1, $this->requests, 'Inherit under opt-out should still send once.' );
		$this->assertSendsUsedFinalState();
	}

	/**
	 * An ordinary editor post keeps its prior routing, even right after a Mark.
	 */
	public function test_ordinary_editor_post_keeps_prior_routing() {
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'rules',
				'default_format' => '',
				'default_kind'   => 'note',
			)
		);

		$this->create();
		$this->assertSame( array(), $this->requests );

		$data = $this->rest(
			'/wp/v2/posts',
			array(
				'title'   => 'An ordinary note',
				'content' => 'Body copy.',
				'status'  => 'publish',
			)
		);

		$this->assertCount( 1, $this->requests, 'An ordinary Note stopped sending.' );
		$this->assertSame( 4242, (int) \get_post_meta( (int) $data['id'], Plugin::META_ID, true ) );
	}
}
