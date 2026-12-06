<?php
/**
 * Game activities and the Games Collector catalog, routed against the real
 * RSS Chat plugin.
 *
 * Post Kinds files play, acquisition, wish and review activities as ordinary
 * `post` posts with a term in its `kind` taxonomy (post-kinds-for-indieweb
 * main 4ee6bdfe, includes/class-taxonomy.php:34). Games Collector keeps its
 * catalog in the `gc_game` post type. Neither plugin runs in this suite, so
 * set_up() registers the taxonomy and the post type by name, with no code
 * from either plugin.
 *
 * Fixtures come from the shared Games Collector fixture list: FX-A1, FX-A5,
 * FX-A6, FX-A7 and FX-C1. Their IDs are synthetic (9000001 and up) and no
 * request leaves the test: pre_http_request answers /newpost.
 *
 * @package RSS_Chat_Routing
 * @group rss-chat-routing
 */

namespace RSS_Chat_Routing\Tests;

use WP_UnitTestCase;
use RSS_Chat\Plugin;
use RSS_Chat_Routing\Router;
use RSS_Chat_Routing\Rules;

/**
 * Inherit, Hold and Send on game activities; no route for a catalog record.
 */
class Test_Game_Activity_Routing extends WP_UnitTestCase {

	/**
	 * Games Collector's catalog post type.
	 */
	const CATALOG_TYPE = 'gc_game';

	/**
	 * The game reference meta key. Post Kinds hasn't named it yet; this is the
	 * proposed default from the shared contract.
	 */
	const GAME_REF_META = '_pkiw_game_ref';

	/**
	 * Post Kinds' acquisition price meta key (class-meta-fields.php:779, with
	 * the `_pkiw_` prefix).
	 */
	const PRICE_META = '_pkiw_acquisition_price';

	/**
	 * Decoded /newpost payloads, one per request, in order.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * Connect an account, stand in for Post Kinds and Games Collector, stub
	 * the network.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->sent = array();
		\add_filter( 'pre_http_request', array( $this, 'stub_http' ), 10, 3 );

		Plugin::update_account(
			array(
				'email'      => 'me@example.com',
				'code'       => 'secret-code',
				'screenname' => 'me',
			)
		);

		// Public, with formats and kinds, so nothing but the router's own
		// type check stands between a catalog record and rss.chat.
		\register_post_type(
			self::CATALOG_TYPE,
			array(
				'public'   => true,
				'supports' => array( 'title', 'editor', 'thumbnail', 'post-formats' ),
			)
		);
		\register_taxonomy(
			'kind',
			array( 'post', self::CATALOG_TYPE ),
			array(
				'public'       => true,
				'hierarchical' => false,
			)
		);
	}

	/**
	 * Reset.
	 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', array( $this, 'stub_http' ), 10 );
		\delete_option( Rules::OPTION );
		\delete_option( Plugin::OPTION_SETTINGS );
		Plugin::clear_account();
		\unregister_taxonomy( 'kind' );
		\unregister_post_type( self::CATALOG_TYPE );
		parent::tear_down();
	}

	/**
	 * Record each /newpost payload and answer with a synthetic item.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request args.
	 * @param string $url      Request URL.
	 * @return array|mixed
	 */
	public function stub_http( $response, $args, $url ) {
		if ( false !== $response || false === \strpos( $url, '/newpost' ) ) {
			return $response;
		}

		$query = array();
		\wp_parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$item = isset( $query['jsontext'] ) ? \json_decode( (string) $query['jsontext'], true ) : null;

		$this->sent[] = \is_array( $item ) ? $item : array();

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
	 * Game references for FX-W1 and FX-W3.
	 *
	 * @param string $work       FX-W1 or FX-W3.
	 * @param int    $catalog_id Catalog record ID, or 0 for none.
	 * @return array
	 */
	private function game_ref( $work, $catalog_id = 0 ) {
		$works = array(
			'FX-W1' => array(
				'ids'      => array(
					array(
						'provider' => 'bgg',
						'type'     => 'boardgame',
						'id'       => '9000001',
					),
				),
				'snapshot' => array(
					'title' => 'Harbor Lights',
					'url'   => 'https://boardgamegeek.com/boardgame/9000001',
					'year'  => 1998,
				),
			),
			'FX-W3' => array(
				'ids'      => array(
					array(
						'provider' => 'bgg',
						'type'     => 'boardgameexpansion',
						'id'       => '9000003',
					),
				),
				'expands'  => 'bgg:boardgame:9000001',
				'snapshot' => array(
					'title' => 'Harbor Lights: Storm Season',
					'url'   => 'https://boardgamegeek.com/boardgameexpansion/9000003',
					'year'  => 2000,
				),
			),
		);

		$ref          = $works[ $work ];
		$ref['match'] = 'selected';
		if ( $catalog_id ) {
			$ref['catalog'] = array(
				'plugin'  => 'games-collector',
				'post_id' => $catalog_id,
			);
		}

		return $ref;
	}

	/**
	 * FX-C1: a catalog record for Harbor Lights with all six `_gc_` keys and
	 * a featured image, saved as a draft so each test chooses when it
	 * publishes.
	 *
	 * @return int Post ID.
	 */
	private function catalog_record() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => self::CATALOG_TYPE,
				'post_status'  => 'draft',
				'post_title'   => 'Harbor Lights',
				'post_content' => 'Catalog copy.',
			)
		);

		$meta = array(
			'_gc_min_players' => 2,
			'_gc_max_players' => 4,
			'_gc_age'         => 10,
			'_gc_link'        => 'https://www.boardgamegeek.com/boardgame/9000001/',
			'_gc_bgg_id'      => '9000001',
			'_gc_time'        => '45-60',
		);
		foreach ( $meta as $key => $value ) {
			\update_post_meta( $post_id, $key, $value );
		}

		$image_id = self::factory()->attachment->create(
			array(
				'post_parent'    => $post_id,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Harbor Lights cover',
			)
		);
		\update_post_meta( $post_id, '_thumbnail_id', $image_id );

		$this->assertSame( self::CATALOG_TYPE, \get_post_type( $post_id ), 'FX-C1 is not a catalog record.' );
		$this->assertCount( 6, \array_filter( \array_keys( \get_post_meta( $post_id ) ), array( $this, 'is_gc_key' ) ), 'FX-C1 is missing a _gc_ key.' );

		return $post_id;
	}

	/**
	 * Whether a meta key belongs to Games Collector.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function is_gc_key( $key ) {
		return 0 === \strpos( $key, '_gc_' );
	}

	/**
	 * Publish a game activity: a draft `post` with its kind term, game
	 * reference and override, then the publish transition.
	 *
	 * @param string $fixture  FX-A1, FX-A5, FX-A6 or FX-A7.
	 * @param string $override '' (Inherit), 'exclude' (Hold) or 'include' (Send).
	 * @return array{0: int, 1: array} Post ID and the game reference written.
	 */
	private function publish_activity( $fixture, $override ) {
		$catalog_id = 0;
		if ( 'FX-A1' === $fixture || 'FX-A7' === $fixture ) {
			$catalog_id = $this->catalog_record();
			\wp_update_post(
				array(
					'ID'          => $catalog_id,
					'post_status' => 'publish',
				)
			);
		}

		$activities = array(
			'FX-A1' => array( 'play', 'Played Harbor Lights', $this->game_ref( 'FX-W1', $catalog_id ) ),
			'FX-A5' => array( 'wish', 'Want Storm Season', $this->game_ref( 'FX-W3' ) ),
			'FX-A6' => array( 'acquisition', 'Got Storm Season', $this->game_ref( 'FX-W3' ) ),
			'FX-A7' => array( 'review', 'Harbor Lights, reviewed', $this->game_ref( 'FX-W1', $catalog_id ) ),
		);

		list( $kind, $title, $ref ) = $activities[ $fixture ];

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => 'Body copy.',
			)
		);

		\wp_set_object_terms( $post_id, $kind, 'kind' );
		\update_post_meta( $post_id, self::GAME_REF_META, $ref );
		if ( 'FX-A6' === $fixture ) {
			\update_post_meta( $post_id, self::PRICE_META, '30.00' );
		}
		if ( '' !== $override ) {
			\update_post_meta( $post_id, Rules::META_KEY, $override );
		}

		$this->assertSame( array( $kind ), \wp_get_object_terms( $post_id, 'kind', array( 'fields' => 'slugs' ) ), "$fixture has no $kind kind." );
		$this->assertSame( $override, Rules::override( $post_id ), "$fixture did not store its override." );
		$this->assertSame( array(), $this->sent, 'Something was sent before the activity published.' );

		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return array( $post_id, $ref );
	}

	/**
	 * Every activity fixture crossed with every override case.
	 *
	 * Each Hold and Send case shares its site settings with an Inherit case
	 * that decides the other way, so the override alone flips the result.
	 *
	 * @return array[] fixture, kind, override, settings, expected send, expected reason.
	 */
	public static function activity_routes(): array {
		$fixtures = array(
			'FX-A1 play'        => array( 'FX-A1', 'play' ),
			'FX-A5 wish'        => array( 'FX-A5', 'wish' ),
			'FX-A6 acquisition' => array( 'FX-A6', 'acquisition' ),
			'FX-A7 review'      => array( 'FX-A7', 'review' ),
		);

		// Settings use '%kind%' for the activity's own kind.
		$cases = array(
			'Inherit, kind default matches' => array( '', 'rules', '%kind%', true, 'kind-default' ),
			'Hold, kind default matches'    => array( 'exclude', 'rules', '%kind%', false, 'override-exclude' ),
			'Inherit, kind default misses'  => array( '', 'rules', 'note', false, 'no-match' ),
			'Send, kind default misses'     => array( 'include', 'rules', 'note', true, 'override-include' ),
			'Inherit, opt out'              => array( '', 'opt_out', '', true, 'opt-out-default' ),
			'Hold, opt out'                 => array( 'exclude', 'opt_out', '', false, 'override-exclude' ),
			'Inherit, opt in'               => array( '', 'opt_in', '', false, 'opt-in-default' ),
			'Send, opt in'                  => array( 'include', 'opt_in', '', true, 'override-include' ),
		);

		$rows = array();
		foreach ( $fixtures as $fixture_label => $fixture ) {
			foreach ( $cases as $case_label => $case ) {
				list( $override, $mode, $default_kind, $send, $reason ) = $case;

				$rows[ "$fixture_label: $case_label" ] = array(
					$fixture[0],
					$fixture[1],
					$override,
					array(
						'send_mode'      => $mode,
						'default_format' => '',
						'default_kind'   => '%kind%' === $default_kind ? $fixture[1] : $default_kind,
					),
					$send,
					$reason,
				);
			}
		}

		return $rows;
	}

	/**
	 * A game activity goes to rss.chat exactly when Inherit, Hold or Send says
	 * so, and the send carries the activity, not its catalog record.
	 *
	 * @dataProvider activity_routes
	 *
	 * @param string $fixture  Activity fixture ID.
	 * @param string $kind     Its kind slug.
	 * @param string $override Stored override.
	 * @param array  $settings Site settings.
	 * @param bool   $send     Whether it should be sent.
	 * @param string $reason   The decision reason expected.
	 */
	public function test_game_activity_honors_its_route( $fixture, $kind, $override, $settings, $send, $reason ): void {
		\update_option( Rules::OPTION, $settings );
		$this->assertSame( $settings['send_mode'], Rules::settings()['send_mode'], 'The send mode did not save.' );
		$this->assertSame( $settings['default_kind'], Rules::settings()['default_kind'], 'The default kind did not save.' );

		list( $post_id, $ref ) = $this->publish_activity( $fixture, $override );
		$post                  = \get_post( $post_id );

		$decision = Rules::decision( $post );
		$this->assertSame( $reason, $decision['reason'] );
		$this->assertSame( $send, $decision['send'] );

		if ( $send ) {
			$this->assertCount( 1, $this->sent, "$fixture was not sent exactly once." );
			$this->assertSame( \get_permalink( $post_id ), $this->sent[0]['link'] ?? null, 'The send is not this activity.' );
			$this->assertSame( '4242', Router::delivery_id( $post_id ) );
		} else {
			$this->assertSame( array(), $this->sent, "$fixture was sent." );
			$this->assertSame( '', Router::delivery_id( $post_id ) );
		}

		// Routing reads the activity and writes nothing back to it.
		$this->assertFalse( \get_post_format( $post_id ), 'The post format changed.' );
		$this->assertSame( array( $kind ), \wp_get_object_terms( $post_id, 'kind', array( 'fields' => 'slugs' ) ) );
		$this->assertSame( $override, Rules::override( $post_id ) );
		$this->assertSame( $ref, \get_post_meta( $post_id, self::GAME_REF_META, true ) );
		$this->assertFalse( \has_filter( 'get_the_terms', array( Router::class, 'answer' ) ), 'The format stand-in stayed engaged.' );

		// The payload never names the catalog record or the private price.
		foreach ( $this->sent as $item ) {
			$payload = (string) \wp_json_encode( $item );
			$this->assertStringNotContainsString( '30.00', $payload );
			$this->assertStringNotContainsString( 'boardgamegeek.com', $payload );
			$this->assertStringNotContainsString( self::CATALOG_TYPE, $payload );
		}
	}


	/**
	 * A catalog record never routes: not on publish, not on update, not
	 * through the Micropub push, not in the feed. It is public, chat-format,
	 * carries a kind the site sends and an Include override, and RSS Chat's
	 * own settings list its post type, so only the router's type check holds
	 * it. A plain post published under the same settings is the control.
	 */
	public function test_catalog_record_never_routes(): void {
		\update_option( Plugin::OPTION_SETTINGS, array( 'post_types' => array( 'post', self::CATALOG_TYPE ) ) );
		\update_option(
			Rules::OPTION,
			array(
				'send_mode'      => 'opt_out',
				'default_format' => 'chat',
				'default_kind'   => 'acquisition',
			)
		);

		$this->assertContains( self::CATALOG_TYPE, Plugin::supported_post_types(), 'RSS Chat does not list the catalog type.' );
		$this->assertTrue( Plugin::is_connected(), 'RSS Chat is not connected.' );
		$this->assertTrue( \is_object_in_taxonomy( self::CATALOG_TYPE, 'kind' ), 'The catalog type has no kinds.' );

		$catalog_id = $this->catalog_record();
		\set_post_format( $catalog_id, 'chat' );
		\wp_set_object_terms( $catalog_id, 'acquisition', 'kind' );
		\update_post_meta( $catalog_id, Rules::META_KEY, 'include' );

		$this->assertSame( 'chat', \get_post_format( $catalog_id ), 'FX-C1 has no chat format.' );
		$this->assertTrue( \has_term( 'acquisition', 'kind', $catalog_id ), 'FX-C1 has no acquisition kind.' );

		// Publish.
		\wp_update_post(
			array(
				'ID'          => $catalog_id,
				'post_status' => 'publish',
			)
		);
		$catalog = \get_post( $catalog_id );
		$this->assertSame( 'publish', $catalog->post_status );
		$this->assertSame( '', $catalog->post_password );
		$this->assertSame( array(), $this->sent, 'Publishing a catalog record sent it.' );

		// Edit while published.
		\wp_update_post(
			array(
				'ID'         => $catalog_id,
				'post_title' => 'Harbor Lights (second printing)',
			)
		);
		$this->assertSame( array(), $this->sent, 'Updating a catalog record sent it.' );

		// The Micropub path pushes directly.
		Router::push_now( \get_post( $catalog_id ) );
		$this->assertSame( array(), $this->sent, 'push_now() sent a catalog record.' );

		$decision = Rules::decision( \get_post( $catalog_id ) );
		$this->assertSame( 'ineligible', $decision['reason'] );
		$this->assertFalse( Router::filter_should_syndicate( true, \get_post( $catalog_id ) ) );
		$this->assertSame( '', Router::delivery_id( $catalog_id ) );
		$this->assertSame( 'chat', \get_post_format( $catalog_id ), 'Routing changed the catalog format.' );

		// The feed adds no rss.chat provenance to it.
		$GLOBALS['post'] = \get_post( $catalog_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		\setup_postdata( $GLOBALS['post'] );
		\ob_start();
		\do_action( 'rss2_item' );
		$output = (string) \ob_get_clean();
		\wp_reset_postdata();

		$this->assertNull( Router::feed_provenance( \get_post( $catalog_id ) ) );
		$this->assertStringNotContainsString( 'source:', $output );
		$this->assertFalse( \has_filter( 'get_the_terms', array( Router::class, 'answer' ) ), 'The format stand-in stayed engaged.' );

		// Control: a post under the same settings is sent, so the zero above
		// is the router's answer and not a dead stub.
		$control_id = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Played Harbor Lights',
				'post_content' => 'Body copy.',
			)
		);
		\wp_update_post(
			array(
				'ID'          => $control_id,
				'post_status' => 'publish',
			)
		);

		$this->assertCount( 1, $this->sent, 'The control post was not sent exactly once.' );
		$this->assertSame( \get_permalink( $control_id ), $this->sent[0]['link'] ?? null );
		$this->assertSame( '', Router::delivery_id( $catalog_id ) );
	}
}
