<?php
/**
 * Every outbound delivery leaves a receipt, and nothing sends twice silently.
 *
 * The parent sends a post through API::new_post() and drops any error
 * (class-syndication.php:171-173 at 6c8bf89). Its only guard against a second
 * send is an empty _rss_chat_id, read before a request that may take 15
 * seconds (class-syndication.php:142, class-api.php:174). These tests script
 * the server's answer to each /newpost, count every request that would leave
 * the site, and read the receipt this plugin keeps for the delivery.
 *
 * The race is an interleaving seam, not two PHP processes: process B's whole
 * parent push runs inside process A's in-flight /newpost, after A passed the
 * parent's guard and before A stored a remote ID. B shares no request state
 * with A except the database.
 *
 * @package RSS_Chat_Routing
 * @group rss-chat-routing
 */

namespace RSS_Chat_Routing\Tests;

use WP_REST_Request;
use WP_UnitTestCase;
use RSS_Chat\Plugin;
use RSS_Chat\Syndication;
use RSS_Chat_Routing\Editor;
use RSS_Chat_Routing\Receipts;
use RSS_Chat_Routing\Rules;

/**
 * Receipt reconciliation, retry after a definite failure, ambiguous timeouts.
 */
class Test_Receipts extends WP_UnitTestCase {

	/**
	 * Every /newpost request that would have left the site.
	 *
	 * @var string[]
	 */
	private $newposts = array();

	/**
	 * Scripted answers for the next /newpost requests, in order.
	 *
	 * @var array<int, string|callable>
	 */
	private $script = array();

	/**
	 * Connect the parent and stub the network.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->newposts = array();
		$this->script   = array();

		\add_filter( 'pre_http_request', array( $this, 'stub_http' ), PHP_INT_MAX, 3 );

		Plugin::update_account(
			array(
				'email'      => 'me@example.com',
				'code'       => 'secret-code',
				'screenname' => 'me',
			)
		);
	}

	/**
	 * Reset.
	 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', array( $this, 'stub_http' ), PHP_INT_MAX );
		\delete_option( Rules::OPTION );
		Plugin::clear_account();
		unset( $GLOBALS['post'] );
		\set_current_screen( 'front' );
		\wp_deregister_script( 'rss-chat-routing-editor' );
		parent::tear_down();
	}

	/**
	 * Count /newpost and answer it from the script; refuse everything else.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request args.
	 * @param string $url      Request URL.
	 * @return array|\WP_Error|mixed
	 */
	public function stub_http( $response, $args, $url ) {
		if ( false !== $response ) {
			// Answered earlier in the chain; it never reached this stub.
			return $response;
		}
		if ( false === \strpos( $url, '/newpost' ) ) {
			return new \WP_Error( 'test_network_blocked', 'Tests make no outbound requests.' );
		}

		$this->newposts[] = $url;

		$next = \array_shift( $this->script );
		if ( \is_callable( $next ) ) {
			$next = $next();
		}

		$result = self::answer( null === $next ? 'ok' : $next );

		// The stub stands in for the transport, so it fires what WP_Http
		// fires after every request it runs (class-wp-http.php:422).
		\do_action( 'http_api_debug', $result, 'response', 'WpOrg\\Requests\\Requests', $args, $url );

		return $result;
	}

	/**
	 * Build the reply the server, or the transport, gives for an outcome.
	 *
	 * @param string $outcome ok, no-id, timeout, refused, or an HTTP status.
	 * @return array|\WP_Error
	 */
	private static function answer( $outcome ) {
		if ( 'timeout' === $outcome ) {
			// What WP_Http returns when cURL gives up (class-wp-http.php:424,
			// Requests Transport/Curl.php:491).
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received' );
		}
		if ( 'refused' === $outcome ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to rss.chat port 443 after 3 ms: Could not connect to server' );
		}
		if ( 'conn-reset' === $outcome ) {
			// A transport error this plugin has no rule for.
			return new \WP_Error( 'http_request_failed', 'fsockopen: Connection reset by peer' );
		}

		$headers = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() );

		if ( 'ok' === $outcome || 'no-id' === $outcome ) {
			$body = 'ok' === $outcome ? array(
				'id'   => 4242,
				'guid' => 'https://rss.chat/?id=4242',
			) : array( 'guid' => '' );

			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => $headers,
				'body'     => (string) \wp_json_encode( $body ),
			);
		}

		return array(
			'response' => array( 'code' => (int) $outcome ),
			'headers'  => $headers,
			'body'     => 'Server error.',
		);
	}

	/**
	 * Publish a plain post the site sends everything from.
	 *
	 * @return int Post ID.
	 */
	private function publish() {
		\update_option(
			Rules::OPTION,
			array(
				'mode'  => 'all',
				'kinds' => array(),
			)
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Hello network',
				'post_content' => 'Body copy.',
			)
		);

		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Save the post again, which runs the parent's publish hooks again.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function save_again( $post_id ) {
		\wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Body copy, edited.',
			)
		);
	}

	/**
	 * The receipt for this post's delivery to the connected account.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function receipt( $post_id ) {
		return \class_exists( Receipts::class ) ? Receipts::get( $post_id ) : array();
	}

	/**
	 * One field of the receipt, or '' when there is none.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Field name.
	 * @return mixed
	 */
	private function receipt_field( $post_id, $field ) {
		$receipt = $this->receipt( $post_id );
		return isset( $receipt[ $field ] ) ? $receipt[ $field ] : '';
	}

	/**
	 * (a) A second request for the same post, account and destination that
	 * arrives while the first send is in flight sends nothing.
	 */
	public function test_concurrent_hooks_send_once(): void {
		$post_id = 0;

		$this->script = array(
			function () use ( &$post_id ) {
				// Process B: the parent's whole publish hook for the same
				// post, before A has a remote ID to store.
				$this->assertSame( '', (string) \get_post_meta( $post_id, Plugin::META_ID, true ), 'precondition: A has stored nothing yet' );
				( new Syndication() )->push_from_insert( $post_id, \get_post( $post_id ) );
				return 'ok';
			},
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Hello network',
				'post_content' => 'Body copy.',
			)
		);
		\update_option(
			Rules::OPTION,
			array(
				'mode'  => 'all',
				'kinds' => array(),
			)
		);
		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$this->assertCount( 1, $this->newposts, 'B must not send while A is in flight' );
		$this->assertSame( 4242, (int) \get_post_meta( $post_id, Plugin::META_ID, true ) );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 4242, $this->receipt_field( $post_id, 'remote_id' ) );
		$this->assertSame( 1, $this->receipt_field( $post_id, 'attempts' ) );
	}

	/**
	 * (b) A definite failure records failed; the next save retries once and
	 * records sent; later saves send nothing.
	 *
	 * @dataProvider definite_failures
	 *
	 * @param string $outcome Scripted failure.
	 * @param int    $status  HTTP status the receipt should carry.
	 */
	public function test_definite_failure_then_one_retry( $outcome, $status ): void {
		$this->script = array( $outcome, 'ok' );

		$post_id = $this->publish();

		$this->assertCount( 1, $this->newposts );
		$this->assertSame( '', (string) \get_post_meta( $post_id, Plugin::META_ID, true ) );
		$this->assertSame( 'failed', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( $status, $this->receipt_field( $post_id, 'status' ) );

		$this->save_again( $post_id );

		$this->assertCount( 2, $this->newposts, 'the retry sends exactly once' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 4242, $this->receipt_field( $post_id, 'remote_id' ) );
		$this->assertSame( 2, $this->receipt_field( $post_id, 'attempts' ) );

		$this->save_again( $post_id );

		$this->assertCount( 2, $this->newposts, 'a sent delivery never sends again' );
	}

	/**
	 * Answers that prove the item was not created.
	 *
	 * @return array[]
	 */
	public static function definite_failures(): array {
		return array(
			'rss.chat error signal, 503' => array( '503', 503 ),
			'request rejected, 400'      => array( '400', 400 ),
			'never connected, cURL 7'    => array( 'refused', 0 ),
		);
	}

	/**
	 * (c) An ambiguous answer records unknown. Saving again sends nothing; a
	 * deliberate retry sends once.
	 *
	 * @dataProvider ambiguous_outcomes
	 *
	 * @param string $outcome Scripted answer.
	 */
	public function test_ambiguous_outcome_holds_until_deliberate_retry( $outcome ): void {
		$this->script = array( $outcome, 'ok' );

		$post_id = $this->publish();

		$this->assertCount( 1, $this->newposts );
		$this->assertSame( 'unknown', $this->receipt_field( $post_id, 'state' ) );

		$this->save_again( $post_id );
		$this->save_again( $post_id );

		$this->assertCount( 1, $this->newposts, 'no silent second send' );
		$this->assertSame( 'unknown', $this->receipt_field( $post_id, 'state' ) );

		$this->assertTrue( \class_exists( Receipts::class ), 'a deliberate retry exists' );
		Receipts::retry( $post_id );

		$this->assertCount( 2, $this->newposts, 'the deliberate retry sends once' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 4242, (int) \get_post_meta( $post_id, Plugin::META_ID, true ) );
	}

	/**
	 * Answers that leave it open whether rss.chat created the item.
	 *
	 * @return array[]
	 */
	public static function ambiguous_outcomes(): array {
		return array(
			'timeout, cURL 28'             => array( 'timeout' ),
			'gateway timeout, 504'         => array( '504' ),
			'2xx without an id'            => array( 'no-id' ),
			'unrecognized transport error' => array( 'conn-reset' ),
		);
	}

	/**
	 * A request WordPress refused before it left the site is failed, not
	 * unknown: the claim is released and the next save sends once.
	 *
	 * @dataProvider refused_before_leaving
	 *
	 * @param string $code       WP_Error code the refusal carries.
	 * @param bool   $core_debug Whether WP_Http fires http_api_debug for it.
	 */
	public function test_request_refused_before_leaving_is_failed( $code, $core_debug ): void {
		$refuse = static function ( $response, $args, $url ) use ( $code, $core_debug ) {
			if ( false !== $response || false === \strpos( $url, '/newpost' ) ) {
				return $response;
			}
			$error = new \WP_Error( $code, 'Not sent.' );
			if ( $core_debug ) {
				// As WP_Http does for a blocked host (class-wp-http.php:286).
				\do_action( 'http_api_debug', $error, 'response', 'WpOrg\\Requests\\Requests', $args, $url );
			}
			return $error;
		};

		\add_filter( 'pre_http_request', $refuse, 12, 3 );
		$post_id = $this->publish();
		\remove_filter( 'pre_http_request', $refuse, 12 );

		$this->assertCount( 0, $this->newposts, 'nothing left the site' );
		$this->assertSame( 'failed', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( $code, $this->receipt_field( $post_id, 'error' ) );

		$this->save_again( $post_id );

		$this->assertCount( 1, $this->newposts, 'the next save sends once' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
	}

	/**
	 * Refusals that prove no connection was made.
	 *
	 * @return array[]
	 */
	public static function refused_before_leaving(): array {
		return array(
			'WP_HTTP_BLOCK_EXTERNAL'          => array( 'http_request_not_executed', true ),
			'another pre_http_request filter' => array( 'another_plugin_said_no', false ),
		);
	}

	/**
	 * A deliberate retry that runs while the first send is still in flight
	 * leaves that send's claim alone and sends nothing.
	 */
	public function test_retry_during_an_in_flight_send_sends_nothing(): void {
		$post_id = 0;

		$this->script = array(
			function () use ( &$post_id ) {
				$this->assertSame( 'sending', $this->receipt_field( $post_id, 'state' ), 'precondition: A is in flight' );
				Receipts::retry( $post_id );
				return 'ok';
			},
		);

		// Create first, so the post ID is known while A is in flight.
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		\update_option(
			Rules::OPTION,
			array(
				'mode'  => 'all',
				'kinds' => array(),
			)
		);
		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$this->assertCount( 1, $this->newposts, 'the retry must not release a claim a send still holds' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 1, $this->receipt_field( $post_id, 'attempts' ) );
	}

	/**
	 * A sending record blocks a retry until it is STALE_AFTER seconds old,
	 * the same rule get() uses to read it as unknown.
	 */
	public function test_sending_record_blocks_a_retry_until_stale(): void {
		$this->script = array( 'timeout', 'ok' );

		$post_id = $this->publish();
		$this->assertSame( 'unknown', $this->receipt_field( $post_id, 'state' ) );

		$all = \get_post_meta( $post_id, Receipts::META_KEY, true );
		$key = \array_key_first( $all );

		$all[ $key ]['state']   = 'sending';
		$all[ $key ]['updated'] = \time();
		\update_post_meta( $post_id, Receipts::META_KEY, $all );

		Receipts::retry( $post_id );
		$this->assertCount( 1, $this->newposts, 'a fresh send still owns the claim' );
		$this->assertSame( 'sending', $this->receipt_field( $post_id, 'state' ) );

		$all[ $key ]['updated'] = \time() - Receipts::STALE_AFTER - 1;
		\update_post_meta( $post_id, Receipts::META_KEY, $all );
		$this->assertSame( 'unknown', $this->receipt_field( $post_id, 'state' ) );

		Receipts::retry( $post_id );
		$this->assertCount( 2, $this->newposts, 'a stale send can be retried once' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
	}

	/**
	 * When another filter answers the post's /newpost, the next /newpost in
	 * the request, a comment reply, is not recorded as the post's delivery
	 * and does not hold the post.
	 */
	public function test_short_circuited_post_send_does_not_claim_the_next_request(): void {
		$hold = static function ( $response, $args, $url ) {
			if ( false !== $response || false === \strpos( $url, '/newpost' ) ) {
				return $response;
			}
			return new \WP_Error( 'another_plugin_said_no', 'Not sent.' );
		};

		\add_filter( 'pre_http_request', $hold, 5, 3 );
		$post_id = $this->publish();
		\remove_filter( 'pre_http_request', $hold, 5 );
		$this->assertCount( 0, $this->newposts );

		// The parent's comment reply path (class-syndication.php:246).
		( new \RSS_Chat\API() )->new_post(
			array(
				'inReplyTo'   => 77,
				'description' => 'A reply.',
			)
		);
		$this->assertCount( 1, $this->newposts );
		$this->assertNotSame( 'sent', $this->receipt_field( $post_id, 'state' ), 'a reply is not the post' );

		$this->save_again( $post_id );

		$this->assertCount( 2, $this->newposts, 'the post still sends' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
	}

	/**
	 * The retry link for this post, as an editor would follow it.
	 *
	 * @param string $html Markup holding the link.
	 * @return array Query args of the link, or empty.
	 */
	private static function retry_link( $html ) {
		if ( ! \preg_match( '#href="([^"]*admin-post\.php[^"]*)"#', $html, $match ) ) {
			return array();
		}
		$query = array();
		\parse_str( (string) \wp_parse_url( \html_entity_decode( $match[1] ), PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * An unknown delivery shows in the post's row, with a nonced retry link.
	 * A sent post shows neither.
	 */
	public function test_unknown_delivery_shows_in_the_post_list(): void {
		$this->script = array( 'timeout' );
		$unknown      = $this->publish();
		$sent         = $this->publish();

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		\ob_start();
		Editor::render_route_column( 'rss-chat-route', $unknown );
		$html = (string) \ob_get_clean();

		$this->assertStringContainsString( 'Delivery unknown', $html );
		$query = self::retry_link( $html );
		$this->assertSame( 'rss_chat_routing_retry', $query['action'] ?? '' );
		$this->assertSame( (string) $unknown, $query['post'] ?? '' );
		$this->assertSame( 1, \wp_verify_nonce( $query['_wpnonce'] ?? '', 'rss_chat_routing_retry_' . $unknown ) );

		\ob_start();
		Editor::render_route_column( 'rss-chat-route', $sent );
		$html = (string) \ob_get_clean();

		$this->assertStringNotContainsString( 'Delivery unknown', $html );
		$this->assertSame( array(), self::retry_link( $html ) );
	}

	/**
	 * The edit screen tells the author about an unknown delivery: an admin
	 * notice in the classic editor, a notice in the block editor. Someone who
	 * can't edit the post sees neither.
	 */
	public function test_unknown_delivery_shows_on_the_edit_screen(): void {
		$this->script = array( 'timeout' );
		$post_id      = $this->publish();

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$GLOBALS['post'] = \get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- post.php sets it; the test stands in.
		\set_current_screen( 'post' );
		// Core marks the post screen as the block editor by default.
		\get_current_screen()->is_block_editor( false );

		\ob_start();
		\do_action( 'admin_notices' );
		$html = (string) \ob_get_clean();

		$this->assertStringContainsString( 'ended without a clear answer', $html );
		$this->assertSame( 'rss_chat_routing_retry', self::retry_link( $html )['action'] ?? '' );

		// The block editor gets a core/notices notice instead of the admin notice.
		\get_current_screen()->is_block_editor( true );
		\ob_start();
		\do_action( 'admin_notices' );
		$this->assertStringNotContainsString( 'ended without a clear answer', (string) \ob_get_clean() );

		Editor::enqueue();
		$after = \implode( "\n", (array) \wp_scripts()->get_data( 'rss-chat-routing-editor', 'after' ) );

		$this->assertStringContainsString( 'createNotice', $after );
		$this->assertStringContainsString( 'rss_chat_routing_retry', $after );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		\get_current_screen()->is_block_editor( false );

		\ob_start();
		\do_action( 'admin_notices' );
		$this->assertStringNotContainsString( 'ended without a clear answer', (string) \ob_get_clean() );
	}

	/**
	 * The retry action sends once for an editor with a valid nonce, and
	 * never without the nonce or without edit_post on the post.
	 */
	public function test_retry_action_checks_nonce_and_capability(): void {
		$this->script = array( 'timeout', 'ok' );
		$post_id      = $this->publish();

		$this->assertTrue( \method_exists( Editor::class, 'retry_delivery' ), 'a retry action exists' );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( Editor::retry_delivery( $post_id, \wp_create_nonce( 'rss_chat_routing_retry_' . $post_id ) ) );
		$this->assertCount( 1, $this->newposts, 'no edit_post, no send' );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Editor::retry_delivery( $post_id, 'not-a-nonce' ) );
		$this->assertCount( 1, $this->newposts, 'no nonce, no send' );

		$this->assertTrue( Editor::retry_delivery( $post_id, \wp_create_nonce( 'rss_chat_routing_retry_' . $post_id ) ) );
		$this->assertCount( 2, $this->newposts, 'the retry sends once' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
	}

	/**
	 * (d) An accepted receipt that turns up after an unknown send is found
	 * before the retry, and the retry sends nothing.
	 */
	public function test_accepted_receipt_blocks_a_retry(): void {
		$this->script = array( 'timeout' );

		$post_id = $this->publish();
		$this->assertSame( 'unknown', $this->receipt_field( $post_id, 'state' ) );

		// rss.chat did create the item; its ID reaches the post.
		\update_post_meta( $post_id, Plugin::META_ID, 5151 );

		$this->assertTrue( \class_exists( Receipts::class ), 'a deliberate retry exists' );
		Receipts::retry( $post_id );

		$this->assertCount( 1, $this->newposts, 'the retry found the receipt and sent nothing' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 5151, $this->receipt_field( $post_id, 'remote_id' ) );
	}

	/**
	 * (d) A sent receipt still blocks a send after the parent's own remote ID
	 * is gone, on a save and on a deliberate retry.
	 */
	public function test_sent_receipt_blocks_a_resend_without_the_parent_id(): void {
		$post_id = $this->publish();
		$this->assertCount( 1, $this->newposts );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );

		\delete_post_meta( $post_id, Plugin::META_ID );

		$this->save_again( $post_id );
		$this->assertCount( 1, $this->newposts, 'the receipt blocks the save' );

		$this->assertTrue( \class_exists( Receipts::class ), 'a deliberate retry exists' );
		Receipts::retry( $post_id );
		$this->assertCount( 1, $this->newposts, 'the receipt blocks the retry' );
		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
	}

	/**
	 * A post the parent delivered before receipts existed reads as sent, and
	 * its stored routing choice is left as it was.
	 */
	public function test_earlier_delivery_reads_as_sent(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		\update_post_meta( $post_id, Rules::META_KEY, 'include' );
		\update_post_meta( $post_id, Plugin::META_ID, 4141 );

		$this->assertSame( 'sent', $this->receipt_field( $post_id, 'state' ) );
		$this->assertSame( 4141, $this->receipt_field( $post_id, 'remote_id' ) );
		$this->assertSame( 'include', Rules::override( $post_id ) );
		$this->assertCount( 0, $this->newposts );
	}

	/**
	 * (e) An ordinary post published through the editor's REST route routes
	 * as it did before receipts: same sends, same payload, choice untouched.
	 *
	 * @dataProvider ordinary_posts
	 *
	 * @param string $format   Post format.
	 * @param string $override Stored routing choice.
	 * @param int    $sends    Expected /newpost requests.
	 */
	public function test_ordinary_editor_post_routes_as_before( $format, $override, $sends ): void {
		\update_option(
			Rules::OPTION,
			array(
				'mode'  => 'format',
				'kinds' => array(),
			)
		);
		Rules::register_meta();
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$params = array(
			'title'   => 'Hello network',
			'content' => 'Body copy.',
			'status'  => 'publish',
			'format'  => $format,
		);
		if ( '' !== $override ) {
			$params['meta'] = array( Rules::META_KEY => $override );
		}

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_body_params( $params );
		$response = \rest_get_server()->dispatch( $request );

		$this->assertSame( 201, $response->get_status() );
		$post_id = (int) $response->get_data()['id'];

		$this->assertCount( $sends, $this->newposts );
		$this->assertSame( $override, Rules::override( $post_id ) );
		$this->assertSame( 'standard' === $format ? false : $format, \get_post_format( $post_id ) );

		if ( 1 === $sends ) {
			$query = array();
			\parse_str( (string) \wp_parse_url( $this->newposts[0], PHP_URL_QUERY ), $query );
			$item = \json_decode( $query['jsontext'], true );
			$this->assertSame( \get_permalink( $post_id ), $item['link'] );
			$this->assertSame( 'Hello network', $item['title'] );
			$this->assertSame( 4242, (int) \get_post_meta( $post_id, Plugin::META_ID, true ) );
		} else {
			$this->assertSame( '', (string) \get_post_meta( $post_id, Plugin::META_ID, true ) );
		}
	}

	/**
	 * Ordinary posts and what they did before receipts.
	 *
	 * @return array[]
	 */
	public static function ordinary_posts(): array {
		return array(
			'chat, inherit'     => array( 'chat', '', 1 ),
			'standard, inherit' => array( 'standard', '', 0 ),
			'standard, send'    => array( 'standard', 'include', 1 ),
			'chat, hold'        => array( 'chat', 'exclude', 0 ),
		);
	}
}
