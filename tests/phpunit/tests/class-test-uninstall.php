<?php
/**
 * Deleting the plugin removes its settings and keeps what people chose.
 *
 * @package RSS_Chat_Routing
 * @group rss-chat-routing
 */

namespace RSS_Chat_Routing\Tests;

use WP_UnitTestCase;
use RSS_Chat\Plugin;
use RSS_Chat_Routing\Abilities;
use RSS_Chat_Routing\Receipts;
use RSS_Chat_Routing\Rules;

/**
 * Runs uninstall.php and reads what is left in the database.
 */
class Test_Uninstall extends WP_UnitTestCase {

	/**
	 * Number of /newpost requests that would have left the site.
	 *
	 * @var int
	 */
	private $sends = 0;

	/**
	 * Connect RSS Chat and answer every send with a timeout.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->sends = 0;
		\add_filter( 'pre_http_request', array( $this, 'time_out' ), PHP_INT_MAX, 3 );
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
		\remove_filter( 'pre_http_request', array( $this, 'time_out' ), PHP_INT_MAX );
		\delete_option( Rules::OPTION );
		\delete_option( Abilities::OPTION_SET_ROUTE );
		Plugin::clear_account();
		parent::tear_down();
	}

	/**
	 * Count a send and time out, so RSS Chat can't tell whether it arrived.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request args.
	 * @param string $url      Request URL.
	 * @return \WP_Error|mixed
	 */
	public function time_out( $response, $args, $url ) {
		if ( false !== $response ) {
			return $response;
		}

		$error = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received' );
		if ( false !== \strpos( $url, '/newpost' ) ) {
			++$this->sends;
			// WP_Http fires this after every request it runs.
			\do_action( 'http_api_debug', $error, 'response', 'WpOrg\\Requests\\Requests', $args, $url );
		}

		return $error;
	}

	/**
	 * Run uninstall.php the way WordPress does.
	 *
	 * @return void
	 */
	private function uninstall() {
		if ( ! \defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			\define( 'WP_UNINSTALL_PLUGIN', 'rss-chat-routing/rss-chat-routing.php' );
		}
		include \dirname( __DIR__, 3 ) . '/uninstall.php';
	}

	/**
	 * Which of the plugin's two settings have a row in the database.
	 *
	 * @return string[]
	 */
	private function stored_settings() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name IN (%s, %s) ORDER BY option_name",
				'rss_chat_routing',
				'rss_chat_routing_ability_set_route'
			)
		);
	}

	/**
	 * Save both settings with values that aren't the defaults.
	 *
	 * @return void
	 */
	private function save_settings() {
		\update_option( Rules::OPTION, array( 'send_mode' => 'opt_out' ) );
		\update_option( Abilities::OPTION_SET_ROUTE, true );
	}

	/**
	 * Both settings go. RSS Chat's own account stays.
	 */
	public function test_uninstall_removes_the_settings() {
		$this->save_settings();
		$this->assertCount( 2, $this->stored_settings(), 'precondition: both settings are stored' );

		$this->uninstall();

		$this->assertSame( array(), $this->stored_settings() );
		$this->assertSame( 'me', Plugin::get_account()['screenname'], "RSS Chat's account isn't this plugin's to remove" );
	}

	/**
	 * A person's choice for a post stays, whichever way they chose.
	 */
	public function test_uninstall_keeps_the_choice_made_for_a_post() {
		$choices = array();
		foreach ( array( 'include', 'exclude' ) as $route ) {
			$post_id = self::factory()->post->create();
			\update_post_meta( $post_id, Rules::META_KEY, $route );
			$choices[ $post_id ] = $route;
		}

		$this->uninstall();
		\wp_cache_flush();

		foreach ( $choices as $post_id => $route ) {
			$this->assertSame( $route, \get_post_meta( $post_id, Rules::META_KEY, true ) );
		}
	}

	/**
	 * A send that timed out may have reached rss.chat. Deleting the plugin and
	 * installing it again must not send that post a second time.
	 */
	public function test_reinstalling_does_not_resend_a_post_that_timed_out() {
		$this->save_settings();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertSame( 1, $this->sends, 'precondition: publishing sent the post once' );
		$this->assertSame( 'unknown', Receipts::get( $post_id )['state'], 'precondition: nobody knows whether it arrived' );

		$this->uninstall();
		\wp_cache_flush();
		$this->save_settings();
		\wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Edited after installing the plugin again.',
			)
		);

		$this->assertSame( 1, $this->sends, 'the edit sent nothing' );
		$this->assertSame( 'unknown', Receipts::get( $post_id )['state'], 'the record of the first send is still there' );
	}

	/**
	 * On a network, every site's settings go.
	 */
	public function test_uninstall_removes_the_settings_on_every_site() {
		if ( ! \is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with WP_MULTISITE=1.' );
		}

		$site_id = self::factory()->blog->create();
		$this->save_settings();
		\switch_to_blog( $site_id );
		$this->save_settings();
		\restore_current_blog();

		$this->uninstall();

		$this->assertSame( array(), $this->stored_settings(), 'the main site' );
		\switch_to_blog( $site_id );
		$left = $this->stored_settings();
		\restore_current_blog();
		$this->assertSame( array(), $left, 'the second site' );
	}
}
