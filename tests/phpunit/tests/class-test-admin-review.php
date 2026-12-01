<?php
/**
 * Wave 9 admin review: the dependency notice's scope (RSS-01) and the
 * preview pagination's target size (RSS-02).
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing\Tests;

use WP_UnitTestCase;
use RSS_Chat_Routing\Editor;

/**
 * Renders the real notice and preview page.
 */
class Test_Admin_Review extends WP_UnitTestCase {

	/**
	 * Restore the globals each test changes.
	 */
	public function tear_down() {
		global $plugin_page;
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global the test set.
		unset( $_GET['paged'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Render the missing-parent notice on a screen.
	 *
	 * @param string      $screen Screen ID.
	 * @param string|null $page   Plugin page slug, when the screen is a plugin page.
	 * @return string Notice markup.
	 */
	private function notice_on( $screen, $page = null ) {
		global $plugin_page;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( $screen );
		$plugin_page = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin.php sets it on plugin pages; the test stands in.
		ob_start();
		\RSS_Chat_Routing\parent_missing_notice();
		return (string) ob_get_clean();
	}

	/**
	 * RSS-01: the notice shows on Plugins, and can be dismissed.
	 */
	public function test_notice_shows_and_can_be_dismissed_on_the_plugins_screen() {
		$html = $this->notice_on( 'plugins' );
		$this->assertStringContainsString( 'RSS Chat Routing needs the RSS Chat plugin', $html );
		$this->assertMatchesRegularExpression( '/class="[^"]*\bnotice-warning\b[^"]*\bis-dismissible\b/', $html );
	}

	/**
	 * RSS-01: the notice shows on this plugin's settings and preview screens.
	 */
	public function test_notice_shows_on_the_plugins_own_screens() {
		$this->assertStringContainsString( 'RSS Chat Routing needs', $this->notice_on( 'settings_page_rss-chat-routing', 'rss-chat-routing' ) );
		$this->assertStringContainsString( 'RSS Chat Routing needs', $this->notice_on( 'posts_page_rss-chat-routing-preview', 'rss-chat-routing-preview' ) );
	}

	/**
	 * RSS-01: the notice stays off core and other plugins' screens.
	 */
	public function test_notice_stays_off_core_and_other_plugin_screens() {
		$this->assertSame( '', $this->notice_on( 'dashboard' ) );
		$this->assertSame( '', $this->notice_on( 'options-general' ) );
		$this->assertSame( '', $this->notice_on( 'settings_page_other-plugin', 'other-plugin' ) );
	}

	/**
	 * RSS-02: preview page links use core's 30px pagination buttons.
	 */
	public function test_preview_page_links_use_core_pagination_buttons() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::factory()->post->create_many( 21 );
		$_GET['paged'] = '1';

		ob_start();
		Editor::render_preview_page();
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $doc );

		$nav = $xpath->query( '//nav[contains(@class,"tablenav")]' );
		$this->assertSame( 1, $nav->length, 'the preview paginates 21 posts' );
		$this->assertSame( 1, $xpath->query( './/*[contains(concat(" ", @class, " "), " tablenav-pages ")]', $nav->item( 0 ) )->length, 'pagination sits in tablenav-pages' );

		$targets = $xpath->query( './/a | .//*[@aria-current="page"]', $nav->item( 0 ) );
		$this->assertGreaterThan( 1, $targets->length, 'page links rendered' );
		foreach ( $targets as $target ) {
			$label = trim( $target->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
			$this->assertMatchesRegularExpression( '/(^|\s)button(\s|$)/', $target->getAttribute( 'class' ), 'core button sizing on ' . $label );
		}
	}
}
