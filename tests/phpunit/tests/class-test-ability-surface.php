<?php
/**
 * Pins the plugin's ability surface: schemas, the role matrix, and secrets.
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

/**
 * Every `rss-chat-routing/*` ability keeps its committed schema, grants and
 * denies exactly the roles listed below over PHP and REST, and never returns
 * a stored secret.
 *
 * To accept an intended schema change, run the suite once with
 * RSS_CHAT_ROUTING_UPDATE_SNAPSHOT=1 and commit the rewritten fixture.
 */
class Test_Ability_Surface extends \WP_UnitTestCase {

	const PREFIX = 'rss-chat-routing/';

	const ROLES = array( 'anonymous', 'subscriber', 'author', 'editor', 'administrator' );

	/**
	 * Expected permission for each ability, scenario and role. The same value
	 * is expected from `check_permissions()` and from the REST run endpoint.
	 *
	 * Scenario `own-*` is a post owned by the author; `other-publish` is a
	 * published post owned by a second author. For set-route, `switch-on`
	 * means the "Agent abilities" setting (`rss_chat_routing_ability_set_route`)
	 * is on. It is off by default, and while it is off set-route denies every
	 * role with a 403 error, whatever the input. Both abilities check
	 * `edit_post` on the post named by the input.
	 */
	const MATRIX = array(
		'rss-chat-routing/get-route' => array(
			'own-publish'   => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => true,
				'editor'        => true,
				'administrator' => true,
			),
			'own-private'   => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => true,
				'editor'        => true,
				'administrator' => true,
			),
			'other-publish' => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => false,
				'editor'        => true,
				'administrator' => true,
			),
		),
		'rss-chat-routing/set-route' => array(
			'own-publish:switch-off'  => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => false,
				'editor'        => false,
				'administrator' => false,
			),
			'own-private:switch-off'  => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => false,
				'editor'        => false,
				'administrator' => false,
			),
			'own-publish:switch-on'   => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => true,
				'editor'        => true,
				'administrator' => true,
			),
			'own-private:switch-on'   => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => true,
				'editor'        => true,
				'administrator' => true,
			),
			'other-publish:switch-on' => array(
				'anonymous'     => false,
				'subscriber'    => false,
				'author'        => false,
				'editor'        => true,
				'administrator' => true,
			),
		),
	);

	/**
	 * Attempted HTTP requests in the current test.
	 *
	 * @var int
	 */
	private $http_requests = 0;

	/**
	 * Skip without the Abilities API, reset state, and block live HTTP.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! \function_exists( 'wp_register_ability' ) || ! \function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}

		$this->http_requests = 0;
		\delete_option( Abilities::OPTION_SET_ROUTE );
		\delete_option( Rules::OPTION );
		\wp_set_current_user( 0 );
		\add_filter( 'pre_http_request', array( $this, 'block_http' ), 1, 3 );
	}

	/**
	 * Remove the HTTP guard and state.
	 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
		\delete_option( Abilities::OPTION_SET_ROUTE );
		\delete_option( \RSS_Chat\Plugin::OPTION_ACCOUNT );
		\wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Reject any HTTP request and count it.
	 *
	 * @return \WP_Error
	 */
	public function block_http() {
		++$this->http_requests;

		return new \WP_Error( 'rss_chat_routing_test_http_blocked', 'HTTP is blocked in ability surface tests.' );
	}

	/**
	 * The schemas, readonly flag, show_in_rest and meta.mcp.public of every
	 * ability match the committed snapshot byte for byte, and REST serves the
	 * same schemas.
	 */
	public function test_schema_snapshot_matches_php_and_rest() {
		$surface = array();
		foreach ( $this->own_abilities() as $name => $ability ) {
			$meta             = $ability->get_meta();
			$surface[ $name ] = array(
				'input_schema'  => $ability->get_input_schema(),
				'output_schema' => $ability->get_output_schema(),
				'readonly'      => $meta['annotations']['readonly'] ?? null,
				'show_in_rest'  => $meta['show_in_rest'] ?? null,
				'mcp_public'    => $meta['mcp']['public'] ?? null,
			);
		}
		$actual = \wp_json_encode( $surface, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
		$file   = \dirname( __DIR__, 2 ) . '/fixtures/ability-surface.json';

		if ( \getenv( 'RSS_CHAT_ROUTING_UPDATE_SNAPSHOT' ) ) {
			file_put_contents( $file, $actual ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$this->assertFileExists( $file );
		$this->assertSame( file_get_contents( $file ), $actual, 'The ability surface changed. If intended, regenerate tests/fixtures/ability-surface.json.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->require_abilities_rest();
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( $surface as $name => $expected ) {
			$response = \rest_do_request( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) );
			$this->assertSame( 200, $response->get_status(), $name . ' is not readable over REST.' );

			$data = $response->get_data();
			$this->assertSame( \wp_json_encode( $expected['input_schema'] ), \wp_json_encode( $data['input_schema'] ), $name . ' REST input_schema differs from PHP.' );
			$this->assertSame( \wp_json_encode( $expected['output_schema'] ), \wp_json_encode( $data['output_schema'] ), $name . ' REST output_schema differs from PHP.' );
			$this->assertSame( $expected['readonly'], $data['meta']['annotations']['readonly'], $name . ' REST readonly differs.' );
			$this->assertSame( $expected['show_in_rest'], $data['meta']['show_in_rest'], $name . ' REST show_in_rest differs.' );
			$this->assertSame( $expected['mcp_public'], $data['meta']['mcp']['public'], $name . ' REST mcp.public differs.' );
		}
	}

	/**
	 * Each ability allows and denies exactly the roles in MATRIX, over
	 * `check_permissions()` and the REST run endpoint. A role allowed to
	 * write sends a dry run and must get a 200 dry-run result; a denied role
	 * sends a real write and must be refused. Nothing is stored either way.
	 */
	public function test_role_matrix_php_and_rest() {
		$this->require_abilities_rest();

		$abilities = $this->own_abilities();
		$this->assertSame( \array_keys( $abilities ), \array_keys( self::MATRIX ), 'MATRIX must list every registered ability.' );

		$users = $this->create_role_users();
		$posts = $this->create_posts( $users['author'] );

		foreach ( self::MATRIX as $name => $scenarios ) {
			$ability  = $abilities[ $name ];
			$readonly = true === ( $ability->get_meta()['annotations']['readonly'] ?? null );

			foreach ( $scenarios as $scenario => $roles ) {
				list( $post_key, $switch ) = \array_pad( \explode( ':', $scenario ), 2, '' );

				\delete_option( Abilities::OPTION_SET_ROUTE );
				if ( 'switch-on' === $switch ) {
					\update_option( Abilities::OPTION_SET_ROUTE, true );
				}

				$input = $this->input_for( $name, $posts[ $post_key ] );
				$this->assertSame( self::ROLES, \array_keys( $roles ), $name . ' ' . $scenario . ' must list the five roles.' );

				foreach ( $roles as $role => $expected ) {
					$label = $name . ' ' . $scenario . ' ' . $role;
					\wp_set_current_user( $users[ $role ] );

					$this->assertSame( $expected, $this->php_allows( $ability, $input ), $label . ' (PHP)' );

					// A write the role may perform runs as a dry run.
					$run      = $expected && ! $readonly ? $this->input_for( $name, $posts[ $post_key ], true ) : $input;
					$response = $this->rest_run( $name, $run, $readonly );
					if ( $expected ) {
						$this->assertSame( 200, $response->get_status(), $label . ' (REST)' );
						$this->assertSame( $ability->execute( $run ), $response->get_data(), $label . ' (REST result matches PHP)' );
						if ( ! $readonly ) {
							$this->assertTrue( $response->get_data()['dry_run'], $label . ' (REST dry run)' );
							$this->assertFalse( $response->get_data()['written'], $label . ' (REST dry run wrote nothing)' );
							$this->assertSame( '', (string) \get_post_meta( $posts[ $post_key ], Rules::META_KEY, true ), $label . ' (REST dry run stored no route)' );
						}
					} else {
						$this->assertSame( 0 === $users[ $role ] ? 401 : 403, $response->get_status(), $label . ' (REST)' );
					}
				}
			}
		}

		foreach ( $posts as $post_id ) {
			$this->assertSame( '', (string) \get_post_meta( $post_id, Rules::META_KEY, true ), 'A write stored a route.' );
		}
		$this->assertSame( 0, $this->http_requests );
	}

	/**
	 * No stored secret appears in any ability result, error (every code,
	 * message and data), REST response (status, headers, body), discovery
	 * response, schema, meta, label, description or _doing_it_wrong()
	 * notice, for any role, with set-route switched off and switched on.
	 * Writes run as dry runs.
	 */
	public function test_no_secret_canary_leaks() {
		$this->require_abilities_rest();

		$users    = $this->create_role_users();
		$posts    = $this->create_posts( $users['author'] );
		$canaries = array();

		$canaries['rss_chat_account code']  = $this->canary();
		$canaries['rss_chat_account email'] = $this->canary() . '@example.org';
		\update_option(
			\RSS_Chat\Plugin::OPTION_ACCOUNT,
			array(
				'email'      => $canaries['rss_chat_account email'],
				'code'       => $canaries['rss_chat_account code'],
				'screenname' => 'canary-screenname',
			)
		);

		$canaries['post password'] = $this->canary();
		$posts['protected']        = self::factory()->post->create(
			array(
				'post_author'   => $users['author'],
				'post_status'   => 'publish',
				'post_password' => $canaries['post password'],
			)
		);

		foreach ( self::ROLES as $role ) {
			if ( 'anonymous' === $role ) {
				continue;
			}
			list( $plain, $item )                             = \WP_Application_Passwords::create_new_application_password( $users[ $role ], array( 'name' => 'canary' ) );
			$canaries[ 'application password ' . $role ]      = $plain;
			$canaries[ 'application password hash ' . $role ] = $item['password'];
			$token                                = \WP_Session_Tokens::get_instance( $users[ $role ] )->create( time() + HOUR_IN_SECONDS );
			$canaries[ 'session token ' . $role ] = $token;
			// Core stores the session under hash( 'sha256', $token ), class-wp-session-tokens.php.
			$canaries[ 'session verifier ' . $role ] = \hash( 'sha256', $token );
			$this->assertArrayHasKey( $canaries[ 'session verifier ' . $role ], (array) \get_user_meta( $users[ $role ], 'session_tokens', true ), 'The session verifier is the stored key.' );
		}

		$haystacks = array();
		foreach ( $this->own_abilities() as $name => $ability ) {
			$haystacks[ $name . ' definition' ] = \wp_json_encode( array( $ability->get_label(), $ability->get_description(), $ability->get_input_schema(), $ability->get_output_schema(), $ability->get_meta() ) );
		}

		// Core reports a permission WP_Error through _doing_it_wrong(); scan those too.
		$notices = array();
		$capture = static function ( $function_name, $message ) use ( &$notices ) {
			$notices[] = $function_name . ' ' . $message;
		};
		\add_action( 'doing_it_wrong_run', $capture, 10, 2 );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );

		$dry_runs = 0;
		foreach ( array(
			'off' => false,
			'on'  => true,
		) as $state => $enabled ) {
			\delete_option( Abilities::OPTION_SET_ROUTE );
			if ( $enabled ) {
				\update_option( Abilities::OPTION_SET_ROUTE, true );
			}
			foreach ( self::ROLES as $role ) {
				\wp_set_current_user( $users[ $role ] );
				$haystacks[ "REST list as {$role} switch={$state}" ] = $this->response_blob( \rest_do_request( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities' ) ) );

				foreach ( $this->own_abilities() as $name => $ability ) {
					$readonly                         = true === ( $ability->get_meta()['annotations']['readonly'] ?? null );
					$where                            = "{$name} as {$role} switch={$state}";
					$haystacks[ "REST get {$where}" ] = $this->response_blob( \rest_do_request( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $name ) ) );

					foreach ( $posts as $post_key => $post_id ) {
						$input                                       = $this->input_for( $name, $post_id, true );
						$result                                      = $ability->execute( $input );
						$haystacks[ "PHP {$where} on {$post_key}" ]  = \wp_json_encode( $this->flatten( $result ) );
						$response                                    = $this->rest_run( $name, $input, $readonly );
						$haystacks[ "REST {$where} on {$post_key}" ] = $this->response_blob( $response );
						if ( ! $readonly && \is_array( $result ) && 200 === $response->get_status() ) {
							++$dry_runs;
						}
					}
				}
			}
		}

		\remove_action( 'doing_it_wrong_run', $capture, 10 );
		$haystacks['_doing_it_wrong notices'] = \implode( "\n", $notices );

		// Switched on: author on its three posts, editor and administrator on all four.
		$this->assertSame( 11, $dry_runs, 'set-route must dry-run for every allowed role and post in both channels.' );
		foreach ( $posts as $post_id ) {
			$this->assertSame( '', (string) \get_post_meta( $post_id, Rules::META_KEY, true ), 'A dry run stored a route.' );
		}

		foreach ( $canaries as $label => $value ) {
			$this->assertNotEmpty( $value, 'Canary ' . $label . ' was not seeded.' );
			foreach ( $haystacks as $where => $haystack ) {
				$this->assertFalse( false !== \strpos( (string) $haystack, $value ), 'Canary "' . $label . '" leaked in ' . $where . '.' );
			}
		}
		$this->assertSame( 0, $this->http_requests );
	}

	/**
	 * A WP_Error as plain data, every code with its messages and data.
	 *
	 * @param mixed $result Ability result.
	 * @return mixed
	 */
	private function flatten( $result ) {
		if ( ! \is_wp_error( $result ) ) {
			return $result;
		}
		$errors = array();
		foreach ( $result->get_error_codes() as $code ) {
			$errors[] = array( $code, $result->get_error_messages( $code ), $result->get_all_error_data( $code ) );
		}

		return $errors;
	}

	/**
	 * A REST response as a client sees it: status, headers and body.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return string
	 */
	private function response_blob( $response ) {
		return \wp_json_encode( array( $response->get_status(), $response->get_headers(), \rest_get_server()->response_to_data( $response, false ) ) );
	}

	/**
	 * The plugin's registered abilities, keyed and sorted by name.
	 *
	 * @return \WP_Ability[]
	 */
	private function own_abilities() {
		$own = array();
		foreach ( \wp_get_abilities() as $ability ) {
			if ( 0 === \strpos( $ability->get_name(), self::PREFIX ) ) {
				$own[ $ability->get_name() ] = $ability;
			}
		}
		\ksort( $own );

		return $own;
	}

	/**
	 * A schema-valid input for an ability. By default set-route asks for a
	 * real write (`dry_run` false) so a wrongly allowed REST call would show
	 * up as stored meta.
	 *
	 * @param string $name    Ability name.
	 * @param int    $post_id Post ID.
	 * @param bool   $dry_run Whether set-route asks for a dry run.
	 * @return array
	 */
	private function input_for( $name, $post_id, $dry_run = false ) {
		$inputs = array(
			'rss-chat-routing/get-route' => array( 'post_id' => $post_id ),
			'rss-chat-routing/set-route' => array(
				'post_id' => $post_id,
				'route'   => 'exclude',
				'dry_run' => $dry_run,
			),
		);
		$this->assertArrayHasKey( $name, $inputs, 'Add an input for ' . $name . '.' );

		return $inputs[ $name ];
	}

	/**
	 * Whether `check_permissions()` allows the prepared input.
	 *
	 * @param \WP_Ability $ability Ability.
	 * @param array       $input   Input.
	 * @return bool
	 */
	private function php_allows( $ability, $input ) {
		if ( \method_exists( $ability, 'prepare_input' ) ) {
			$input = $ability->prepare_input( $input );
			$this->assertNotWPError( $input, $ability->get_name() . ' rejected the test input.' );
		}

		return true === $ability->check_permissions( $input );
	}

	/**
	 * Run an ability through the REST run endpoint.
	 *
	 * @param string $name     Ability name.
	 * @param array  $input    Input.
	 * @param bool   $is_readonly Whether the ability is readonly (GET) or not (POST).
	 * @return \WP_REST_Response
	 */
	private function rest_run( $name, $input, $is_readonly ) {
		$request = new \WP_REST_Request( $is_readonly ? 'GET' : 'POST', '/wp-abilities/v1/abilities/' . $name . '/run' );
		if ( $is_readonly ) {
			$request->set_query_params( array( 'input' => $input ) );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( \wp_json_encode( array( 'input' => $input ) ) );
		}

		return \rest_ensure_response( \rest_do_request( $request ) );
	}

	/**
	 * Skip when core doesn't serve the Abilities REST namespace.
	 */
	private function require_abilities_rest() {
		if ( ! \in_array( 'wp-abilities/v1', \rest_get_server()->get_namespaces(), true ) ) {
			$this->markTestSkipped( 'This WordPress version has no wp-abilities/v1 REST namespace.' );
		}
	}

	/**
	 * One user per role; anonymous is user 0.
	 *
	 * @return int[]
	 */
	private function create_role_users() {
		$users = array( 'anonymous' => 0 );
		foreach ( self::ROLES as $role ) {
			if ( 'anonymous' !== $role ) {
				$users[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
			}
		}

		return $users;
	}

	/**
	 * A published and a private post owned by the author, and a published
	 * post owned by another author.
	 *
	 * @param int $author Author user ID.
	 * @return int[]
	 */
	private function create_posts( $author ) {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );

		return array(
			'own-publish'   => self::factory()->post->create(
				array(
					'post_author' => $author,
					'post_status' => 'publish',
				)
			),
			'own-private'   => self::factory()->post->create(
				array(
					'post_author' => $author,
					'post_status' => 'private',
				)
			),
			'other-publish' => self::factory()->post->create(
				array(
					'post_author' => $other,
					'post_status' => 'publish',
				)
			),
		);
	}

	/**
	 * A random value generated at runtime and never printed.
	 *
	 * @return string
	 */
	private function canary() {
		return 'cnry' . \bin2hex( \random_bytes( 16 ) );
	}
}
