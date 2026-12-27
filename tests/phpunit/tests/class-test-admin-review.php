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
	}

	/**
	 * RSS-01: the preview page has its own inline inactive warning, so the
	 * global notice doesn't repeat it there.
	 */
	public function test_notice_is_not_repeated_on_the_preview_page() {
		$this->assertSame( '', $this->notice_on( 'posts_page_rss-chat-routing-preview', 'rss-chat-routing-preview' ) );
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
	 * An RSS Chat with no post type setting always sends Posts, so the preview
	 * must not ask it for one.
	 */
	public function test_an_rss_chat_without_the_post_type_setting_sends_posts() {
		$old_parent = new class() {};
		$this->assertTrue( \RSS_Chat_Routing\parent_sends_posts( get_class( $old_parent ) ) );
	}

	/**
	 * An RSS Chat with the setting is asked for it, both ways.
	 */
	public function test_the_post_type_setting_decides_when_rss_chat_has_one() {
		update_option( \RSS_Chat\Plugin::OPTION_SETTINGS, array( 'post_types' => array( 'post' ) ) );
		$this->assertTrue( \RSS_Chat_Routing\parent_sends_posts() );

		update_option( \RSS_Chat\Plugin::OPTION_SETTINGS, array( 'post_types' => array( 'page' ) ) );
		$this->assertFalse( \RSS_Chat_Routing\parent_sends_posts() );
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

		// Links get core's .button sizing; the current page gets core's
		// .tablenav-pages-navspan sizing. Both are 30px in list-tables.css.
		$targets = $xpath->query( './/a | .//*[@aria-current="page"]', $nav->item( 0 ) );
		$this->assertGreaterThan( 1, $targets->length, 'page links rendered' );
		foreach ( $targets as $target ) {
			$label = trim( $target->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
			$token = $target->hasAttribute( 'aria-current' ) ? 'tablenav-pages-navspan' : 'button';
			$this->assertContains( $token, $this->classes( $target ), "core {$token} sizing on {$label}" );
		}
	}

	/**
	 * Render the preview page and return an XPath over its pagination nav.
	 *
	 * @param int $posts Posts to create.
	 * @param int $paged Current page.
	 * @return array{0: \DOMXPath, 1: \DOMElement} XPath and nav element.
	 */
	private function preview_nav( $posts, $paged ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::factory()->post->create_many( $posts );
		$_GET['paged'] = (string) $paged;

		ob_start();
		Editor::render_preview_page();
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>' );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $doc );
		$nav   = $xpath->query( '//nav[contains(@class,"tablenav")]' )->item( 0 );
		$this->assertInstanceOf( \DOMElement::class, $nav, 'the preview paginates' );
		return array( $xpath, $nav );
	}

	/**
	 * Class tokens of an element.
	 *
	 * @param \DOMElement $el Element.
	 * @return string[] Tokens.
	 */
	private function classes( $el ) {
		return preg_split( '/\s+/', trim( $el->getAttribute( 'class' ) ) );
	}

	/**
	 * RSS-02: a link whose URL contains "dots" keeps its button sizing, and
	 * only the class token "dots" marks the ellipsis.
	 */
	public function test_dots_in_a_link_url_keeps_button_sizing() {
		$add_dots = static function ( $link ) {
			return add_query_arg( 'filter', 'dots', $link );
		};
		add_filter( 'paginate_links', $add_dots );
		list( $xpath, $nav ) = $this->preview_nav( 141, 1 );
		remove_filter( 'paginate_links', $add_dots );

		$links = $xpath->query( './/a', $nav );
		$this->assertGreaterThan( 2, $links->length, '8 pages give several links' );
		foreach ( $links as $link ) {
			$this->assertStringContainsString( 'dots', $link->getAttribute( 'href' ), 'the fixture URL contains "dots"' );
			$this->assertContains( 'button', $this->classes( $link ), 'button sizing on ' . $link->getAttribute( 'href' ) );
		}
		$ellipsis = $xpath->query( './/*[contains(concat(" ", @class, " "), " dots ")]', $nav );
		$this->assertSame( 1, $ellipsis->length, 'one ellipsis on page 1 of 8' );
		$this->assertNotContains( 'button', $this->classes( $ellipsis->item( 0 ) ), 'the ellipsis is not a button' );
	}

	/**
	 * RSS-02: the current page takes core's pagination sizing only. Not
	 * `button disabled`, whose gray measures 2.17:1 on WordPress 6.6.
	 */
	public function test_current_page_is_not_styled_as_a_link() {
		list( $xpath, $nav ) = $this->preview_nav( 41, 2 );

		$current = $xpath->query( './/*[@aria-current="page"]', $nav );
		$this->assertSame( 1, $current->length, 'one current page' );
		$el = $current->item( 0 );
		$this->assertSame( 'span', $el->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
		$this->assertFalse( $el->hasAttribute( 'href' ), 'the current page is not a link' );
		$this->assertContains( 'tablenav-pages-navspan', $this->classes( $el ) );
		$this->assertNotContains( 'button', $this->classes( $el ) );
		$this->assertNotContains( 'disabled', $this->classes( $el ) );
	}

	/**
	 * RSS-02: only interactive links get the button class.
	 */
	public function test_only_links_get_the_button_class() {
		list( $xpath, $nav ) = $this->preview_nav( 141, 4 );

		$buttons = $xpath->query( './/*[contains(concat(" ", @class, " "), " button ")]', $nav );
		$this->assertGreaterThan( 2, $buttons->length, 'page links rendered' );
		foreach ( $buttons as $el ) {
			$this->assertSame( 'a', $el->nodeName, 'button class on ' . $el->getAttribute( 'class' ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
		}
		$this->assertSame( $xpath->query( './/a', $nav )->length, $buttons->length, 'every link is a button' );
	}

	/**
	 * RSS-02: the current page's ink and background, from the installed
	 * core stylesheets: core gives .tablenav-pages-navspan no color unless
	 * it is .disabled, so it inherits the body's, which meets 4.5:1.
	 */
	public function test_current_page_contrast_from_core_css() {
		$list_tables = (string) file_get_contents( ABSPATH . 'wp-admin/css/list-tables.css' );
		$common      = (string) file_get_contents( ABSPATH . 'wp-admin/css/common.css' );
		$this->assertStringContainsString( 'tablenav-pages-navspan', $list_tables, 'core list-tables.css is installed' );

		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', preg_replace( '#/\*.*?\*/#s', '', $list_tables ), $rules, PREG_SET_ORDER );
		$navspan_rules = 0;
		foreach ( $rules as $rule ) {
			foreach ( explode( ',', $rule[1] ) as $selector ) {
				if ( false === strpos( $selector, 'tablenav-pages-navspan' ) || false !== strpos( $selector, 'disabled' ) ) {
					continue;
				}
				++$navspan_rules;
				$this->assertDoesNotMatchRegularExpression( '/(^|;)\s*(color|background(-color)?)\s*:/', $rule[2], 'core colors ' . trim( $selector ) );
			}
		}
		$this->assertGreaterThan( 0, $navspan_rules, 'core styles .tablenav-pages-navspan' );

		$this->assertMatchesRegularExpression( '/body\s*\{[^}]*background:\s*#([0-9a-f]{6});[^}]*color:\s*#([0-9a-f]{6});/i', $common );
		preg_match( '/body\s*\{[^}]*background:\s*#([0-9a-f]{6});[^}]*color:\s*#([0-9a-f]{6});/i', $common, $body );
		$ratio = $this->contrast( $body[2], $body[1] );
		$this->assertGreaterThanOrEqual( 4.5, $ratio, sprintf( 'current page #%s on #%s is %.2f:1', $body[2], $body[1], $ratio ) );
	}

	/**
	 * WCAG contrast ratio of two hex colors.
	 *
	 * @param string $a Hex without #.
	 * @param string $b Hex without #.
	 * @return float Ratio.
	 */
	private function contrast( $a, $b ) {
		$lum = static function ( $hex ) {
			$c = array_map(
				static function ( $x ) {
					$x = hexdec( $x ) / 255;
					return $x <= 0.04045 ? $x / 12.92 : ( ( $x + 0.055 ) / 1.055 ) ** 2.4;
				},
				str_split( $hex, 2 )
			);
			return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
		};
		$x   = $lum( $a );
		$y   = $lum( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}
}
