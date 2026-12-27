<?php
/**
 * Plugin Name:       RSS Chat Routing
 * Plugin URI:        https://github.com/courtneyr-dev/rss-chat-routing
 * Description:       Choose which posts go to rss.chat (opt in, opt out, by post format and Post Kind, or ask on every post) and bring replies home as verified Webmentions.
 * Version:           0.6.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Courtney Robertson
 * Author URI:        https://courtneyr.dev/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rss-chat-routing
 *
 * @package RSS_Chat_Routing
 */

namespace RSS_Chat_Routing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.6.0';
const FILE    = __FILE__;

require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-daymark.php';
require_once __DIR__ . '/includes/class-abilities.php';
require_once __DIR__ . '/includes/class-router.php';
require_once __DIR__ . '/includes/class-receipts.php';
require_once __DIR__ . '/includes/class-link-shim.php';
require_once __DIR__ . '/includes/class-comment-gate.php';
require_once __DIR__ . '/includes/class-reply-import.php';
require_once __DIR__ . '/includes/class-micropub.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-editor.php';

/**
 * Boot the plugin once the parent is known to be loaded.
 *
 * @return void
 */
function bootstrap() {
	Rules::init();
	Daymark::init();
	Abilities::init();
	Settings::init();
	\add_action( 'admin_menu', array( Editor::class, 'add_preview_page' ) );
	Micropub::init();

	if ( ! is_parent_active() ) {
		\add_action( 'admin_notices', __NAMESPACE__ . '\\parent_missing_notice' );
		return;
	}

	Router::init();
	Receipts::init();
	Link_Shim::init();
	Comment_Gate::init();
	Reply_Import::init();
	Micropub::init_push();
	Editor::init();
}
\add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap', 20 );

/**
 * Whether the RSS Chat plugin is loaded.
 *
 * @return bool
 */
function is_parent_active() {
	return \class_exists( '\\RSS_Chat\\Plugin' );
}

/**
 * Whether RSS Chat is set to send Posts.
 *
 * RSS Chat added a choice of post types on September 21, 2026, without a new
 * version number. Copies from before then have no such setting and always send
 * Posts.
 *
 * @param string $parent_class RSS Chat's main class.
 * @return bool
 */
function parent_sends_posts( $parent_class = '\\RSS_Chat\\Plugin' ) {
	if ( ! \method_exists( $parent_class, 'supported_post_types' ) ) {
		return true;
	}
	return \in_array( 'post', $parent_class::supported_post_types(), true );
}

/**
 * Tell the admin the parent plugin is missing.
 *
 * @return void
 */
function parent_missing_notice() {
	global $plugin_page;

	if ( ! \current_user_can( 'activate_plugins' ) ) {
		return;
	}

	// Only where the dependency is relevant: the Plugins screen and this
	// plugin's own screens, not every screen in wp-admin.
	$screen  = \function_exists( 'get_current_screen' ) ? \get_current_screen() : null;
	$on_list = $screen && 'plugins' === $screen->id;
	// The preview page shows its own inline "RSS Chat is inactive" warning.
	$on_own = Settings::SLUG === $plugin_page;
	if ( ! $on_list && ! $on_own ) {
		return;
	}

	\wp_admin_notice(
		\esc_html__( 'RSS Chat Routing needs the RSS Chat plugin to be active. Nothing is being routed until it is.', 'rss-chat-routing' ),
		array(
			'type'        => 'warning',
			'dismissible' => true,
		)
	);
}
