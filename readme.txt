=== RSS Chat Routing ===
Contributors: courane01
Tags: rss, rss chat, webmention, indieweb, syndication
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Choose which posts go to rss.chat, and bring replies home as verified Webmentions.

== Description ==

Send posts to rss.chat by opting in, by opting out, by post format or Post Kind, or by asking on every post. Replies come home as verified Webmentions.

This plugin works with the RSS Chat plugin: https://github.com/pfefferle/wordpress-rss-chat

Read the documentation: https://courtneyr-dev.github.io/rss-chat-routing/

== Changelog ==

### 0.6.0

* **Routing preview.** Open Posts → RSS Chat routing preview even if your copy of RSS Chat predates September 21, 2026. [Check which features your version supports](https://courtneyr-dev.github.io/rss-chat-routing/reference/compatibility/#check-your-copy-of-rss-chat).
* **Permalinks.** If a request has a nested query value, the plugin now leaves it unchanged. Adding a link back to the post used to stop with a PHP error.
* **Plugin removal.** Deleting the plugin removes its two settings on every site. Each post keeps its routing choice and any record of a previous send. Copies of RSS Chat from before September 11, 2026 don’t keep that record.
* **Developer tools.** Both routing abilities declare that they work within the site. WordPress 7.2 and earlier ignore this annotation.

[Full RSS Chat Routing changelog](https://github.com/courtneyr-dev/rss-chat-routing/blob/main/CHANGELOG.md)
