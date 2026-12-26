---
title: Compatibility
description: "What RSS Chat Routing 0.4.0 requires, which plugins it works with, how it treats Games Collector and game activities, and which RSS Chat filters it answers."
---

## Requirements

| Requirement | Version |
|---|---|
| WordPress | 6.6 or later |
| PHP | 7.4 or later |
| [RSS Chat](https://github.com/pfefferle/wordpress-rss-chat) | required; the test suite runs against its `main` branch |

Without RSS Chat active, the settings screen shows a warning and nothing is sent.

The two agent abilities (`get-route`, `set-route`) need the WordPress Abilities API, which ships in WordPress 6.9. On older versions the plugin works as before without them.

## Optional plugins

| Plugin | What it adds |
|---|---|
| [Post Kinds for IndieWeb](https://github.com/courtneyr-dev/post-kinds-for-indieweb) | The **Default post kind** setting |
| [Webmention](https://wordpress.org/plugins/webmention/) | The **Verified Webmentions** reply mode |
| [Micropub](https://wordpress.org/plugins/micropub/) and [Outpost](https://courtneyr-dev.github.io/outpost/) | The `mp-rss-chat-routing` property, decided after Outpost and Post Kinds set format and kind |
| [Post Formats for Block Themes](https://github.com/courtneyr-dev/post-formats-for-block-themes) | Not required; core post formats work alone. Note that its format detector can assign a format when you pick none, which affects **Decide by post format and kind**. |

Tested together with ActivityPub, ATmosphere, IndieAuth, and IndieWeb active at the same time (`tests/e2e-env/combo/run-combo-e2e.sh`).

## Games Collector and game activities

[Games Collector](https://github.com/jazzsequence/games-collector) keeps a catalog of the games you own, as `gc_game` records. [Post Kinds for IndieWeb](https://github.com/courtneyr-dev/post-kinds-for-indieweb) records plays, wishes, acquisitions and reviews as ordinary posts with a kind. RSS Chat Routing contains no Games Collector code and needs no setting for it.

### Catalog records are never sent

The router decides only for a published `post` (`includes/class-router.php`, line 220), and `Rules::is_eligible()` refuses anything else (`includes/class-rules.php`, lines 355–370). So a `gc_game` record isn't sent on publish, on update, through a Micropub push or in the feed, even with **Include in RSS Chat** set on it, a kind your rules send, or RSS Chat's own settings listing its post type.

### Game activities follow your rules

A play, wish, acquisition or review is a `post`, so it's sent or held like any other post:

| Choice on the activity | Result |
|---|---|
| None | Your **When to send posts** setting decides |
| **Include in RSS Chat** | Sent, in every send mode |
| **Exclude from RSS Chat** | Held, in every send mode |

To send only plays, pick **Decide by post format and kind** and set **Default post kind** to Play. A format default can catch more than you meant: with Post Formats for Block Themes active, plays, wishes and acquisitions get the Status format, so **Default post format: Status** can send all three. No test runs both plugins together. Read from code, not tested: this plugin reads the format at `wp_after_insert_post` and `rest_after_insert_post` (`includes/class-router.php`, lines 55 and 58). A kind sent with the save request gets Status first, but Post Kinds sets a kind taken from the post's first block on `wp_after_insert_post`, at or after that read, so the first publish of such a post may be decided before it's Status.

The item sent to rss.chat links to the activity's own page. Routing never changes the activity's format, kind, route or game details.

### With Games Collector absent or removed

Nothing changes. This plugin stores nothing about the catalog, and each activity keeps its own `_rss_chat_routing` choice after Games Collector is deactivated or deleted.

### What the tests prove

`tests/phpunit/tests/class-test-game-activity-routing.php` runs 33 tests against the real RSS Chat plugin, with the rss.chat request stubbed. Each of the 4 activity kinds runs 8 routing cases, and the sent acquisition never contains its price. One more test publishes, updates, pushes and feeds a catalog record and checks it's never sent. Post Kinds and Games Collector aren't loaded in that suite: it registers the `kind` taxonomy and the `gc_game` post type by name. Publishing a game activity through the REST API isn't tested. Read from the code, not tested: a REST publish reaches the same routing decision, because the router also opens on `rest_after_insert_post` (`includes/class-router.php`, line 58).

## RSS Chat filters this plugin answers

This plugin defines no actions or filters of its own. It answers four of RSS Chat's:

| RSS Chat filter | What RSS Chat Routing returns |
|---|---|
| `rss_chat_should_syndicate` | The [routing decision](/rss-chat-routing/reference/routing-decision/) for the post |
| `rss_chat_post_item` | The item with `link` set to the post's permalink |
| `rss_chat_should_push_comment` | False for comments that arrived from another network |
| `rss_chat_backfeed_enabled` | False unless the reply mode is **Imported comments (legacy)** |

These filters are in RSS Chat's `main` branch since 2026-09-11. For an older copy of RSS Chat without them, the plugin includes stand-ins that produce the same results; the [README](https://github.com/courtneyr-dev/rss-chat-routing#how-it-works) describes how they work.

## Removing the plugin

Deactivating RSS Chat Routing returns RSS Chat to its own rule: only chat-format posts are sent. Everything the plugin stored stays in the database.

Deleting the plugin on the Plugins screen removes its two settings. On a network, it removes them from every site.

| Stored data | What it holds | After you delete the plugin |
|---|---|---|
| `rss_chat_routing` option | The settings screen's choices | Removed |
| `rss_chat_routing_ability_set_route` option | The agent abilities switch | Removed |
| `_rss_chat_routing` post meta | The include or exclude choice on a post | Kept |
| `_rss_chat_routing_receipts` post meta | When a post was sent and how the send ended | Kept |
| `rss_chat_routing_claim_*` options | One marker per post that was sent or may have been sent | Kept |

The last two stop a post from being sent twice. If rss.chat doesn't answer in time, nobody knows whether the post arrived, so the marker holds it back, even after you install the plugin again. The marker only works while RSS Chat Routing is active: on its own, RSS Chat sends a published chat-format post on any save unless the post has an rss.chat ID, and a send that timed out leaves no ID, so editing that post could send it again.

Data that belongs to the RSS Chat plugin, such as your rss.chat account, isn't touched.
