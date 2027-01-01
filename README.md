# RSS Chat Routing

Chooses which posts go to [rss.chat](https://rss.chat) (opt in, opt out, by post format and Post Kind, or ask on every post) and brings replies home as real, verified Webmentions.

## First check

Activate RSS Chat and RSS Chat Routing. Open **Posts → RSS Chat routing preview**. Check one included post and one excluded post before you change a rule.

## Documentation

The full docs live at **[courtneyr-dev.github.io/rss-chat-routing](https://courtneyr-dev.github.io/rss-chat-routing/)**:

- [Send your first post to rss.chat](https://courtneyr-dev.github.io/rss-chat-routing/tutorial/first-post/): a step-by-step tutorial from install to first post.
- [How-to guides](https://courtneyr-dev.github.io/rss-chat-routing/how-to/choose-when-posts-send/): choosing when posts are sent, holding one post, routing by format or kind, replies as Webmentions, upgrading, and troubleshooting.
- [Reference](https://courtneyr-dev.github.io/rss-chat-routing/reference/settings/): every setting, the routing decision and its reason codes, the per-post field for REST and Micropub, and compatibility.
- [Explanation](https://courtneyr-dev.github.io/rss-chat-routing/explanation/why-routing-is-separate/): why routing is a separate plugin and how replies come home.

For rss.chat itself, see the official sources:

- [rss.chat](https://rss.chat/) and its launch post, [Introducing rss.chat](http://scripting.com/2026/07/10/161133.html)
- [RSS as a social network](https://source.scripting.com/social.opml) and the [`source` namespace](https://source.scripting.com/)
- Server and client docs in [scripting/rss.chat](https://github.com/scripting/rss.chat), including the [server API](https://github.com/scripting/rss.chat/blob/main/server/docs/api.md)
- The [RSS Chat WordPress plugin](https://github.com/pfefferle/wordpress-rss-chat) this plugin works with

The docs site is built from `docs/` with Astro Starlight and deployed to GitHub Pages by `.github/workflows/docs.yml`.

## Why

[RSS Chat](https://github.com/pfefferle/wordpress-rss-chat) syndicates a post when it carries the core `chat` post format:

```php
if ( 'chat' !== \get_post_format( $post ) ) {
	return;
}
```

The handbook defines that format as "A chat transcript", which describes what a post *contains*. Sending a post to rss.chat is about where it *goes*. Using one for the other means a note has to claim it's a transcript to be syndicated, and Post Formats for Block Themes will badge it as one.

Upstream has been asked whether the check could be filterable: [pfefferle/wordpress-rss-chat#6](https://github.com/pfefferle/wordpress-rss-chat/issues/6).

## What it does

Settings → RSS Chat Routing, plus an **rss.chat** panel in the post sidebar.

**Routing.** Settings → *When to send posts* picks what happens to a post you haven't marked:

- **Only posts I opt in** — nothing is sent until you choose *Include* on a post.
- **Every post unless I opt it out** — every published post is sent unless you choose *Exclude* on it.
- **Decide by post format and kind** — pick up to one default post format and up to one default post kind; either can be empty, and a post matching either one is sent. This is the default mode, and with its chat format default it does exactly what RSS Chat does alone, so activating changes nothing.
- **Ask me on every post** — no default. The editor repeats the choice in the pre-publish checks, open until you pick, and a post left unchosen isn't sent.

Every post keeps a three-state override in the editor — *Use the site default*, *Include in RSS Chat*, *Exclude from RSS Chat* — and an explicit choice always wins. The panel names what the site default does in the current mode and shows the effective result and why ("Included because the post format is Status.").

The decision, in precedence order:

1. Content rss.chat must never syndicate (drafts, other post types, password-protected posts, revisions, autosaves) is never sent, whatever else says.
2. A per-post **exclude** wins.
3. A per-post **include** wins.
4. Otherwise the send mode decides: *opt out* sends, *opt in* and *ask on every post* hold the post, and *format and kind* sends it when it matches the default format **or** the default kind.
5. Otherwise it stays home.

Micropub clients (Outpost among them) can send the override as `mp-rss-chat-routing: inherit | include | exclude`; omitted means inherit and the server-side decision stays authoritative. The same three states ride the REST API (`meta._rss_chat_routing`), where invalid values are rejected with a 400 rather than coerced.

**Replies.** Settings → *Replies from rss.chat* picks one of three modes:

- **Imported comments (legacy)** — RSS Chat's own importer. The default. Since 0.2.2 its replies and likes are sanitized and held for moderation.
- **Verified Webmentions** — replies arrive as real Webmentions sent by the rss.chat server and verified by the [Webmention plugin](https://wordpress.org/plugins/webmention/), which owns moderation, display, and updates. The legacy importer is switched off, and a Webmention whose source matches a reply the legacy importer already stored is rejected, so one remote reply can never become two comments. Needs an rss.chat server that sends Webmentions (see the companion server patch); the settings screen says so plainly until one exists.
- **No reply import** — replies stay on rss.chat.

**Isolation.** Comments that arrived from another network — Webmentions, ActivityPub replies, ATmosphere/Bluesky reactions, pingbacks — are never pushed back out to rss.chat, and rss.chat replies imported as comments are never federated onward (ActivityPub and ATmosphere already refuse foreign comments on their own; this plugin closes the rss.chat direction).

**Permalinks.** Every pushed item carries the post's canonical WordPress permalink in the rss.chat item's `link` field, which is what lets the server point a reply's Webmention back at the right post.

## Abilities

RSS Chat Routing registers these WordPress abilities when the Abilities API is available:

| Ability | Capability | Switch | Default | MCP public |
|---|---|---|---|---|
| `rss-chat-routing/get-route` | `edit_post` on the post | none (read only) | always on | yes |
| `rss-chat-routing/set-route` | `edit_post` on the post | `rss_chat_routing_ability_set_route` | off | no |

- `get-route` returns the post's routing decision and reason, its stored override, and the site's send mode and defaults.
- `set-route` takes a route of `include`, `exclude` or `inherit` and changes where the post's *next* publish or update goes. It sends nothing now and never calls `wp_update_post()`. It dry-runs unless you pass `dry_run: false`.
- `set-route` accepts only posts of the `post` type, the only type the plugin routes. `get-route` accepts any existing post you can edit.
- Turn the switch on under **Settings → RSS Chat Routing → Agent abilities**. While it's off, set-route returns a `rss_chat_routing_ability_disabled` error (HTTP 403) and writes nothing. Both abilities register on every request, whatever the switch says, and need WordPress 6.9 or later.

## Migrating from 0.1.x

Nothing to do. The old `format` / `all` / `none` option shape is read in place: `format` becomes the chat default format, `none` becomes no defaults, and the first ticked kind becomes the default kind. An install still on `all` reads as *Every post unless I opt it out*, so it keeps sending everything, and saving the screen keeps whichever mode is selected. Stored per-post choices (`1`/`0`) keep their meaning forever. Settings changes only affect future publishes; nothing is bulk-syndicated, and excluding an already-synced post neither deletes nor re-sends the remote item.

## How it works

RSS Chat Routing answers `rss_chat_should_syndicate`, `rss_chat_post_item`, `rss_chat_should_push_comment` and `rss_chat_backfeed_enabled` when RSS Chat provides them. Older copies can still route posts, but without `rss_chat_post_item` Routing can't record an attempt. Saving again after a timeout can send a duplicate. [Check your copy of RSS Chat](https://courtneyr-dev.github.io/rss-chat-routing/reference/compatibility/#check-your-copy-of-rss-chat) before upgrading.

The fallback code and Micropub integration work as follows.

- `Router` sits either side of the actions RSS Chat syndicates on and answers `get_post_format()` for that one post, for the length of that one call, via the `get_the_terms` filter. Nothing is stored and nothing is cached wrongly.
- `Link_Shim` re-issues the parent's own `/newpost` request with the permalink added, only for requests to the configured server, only while a post push is in flight.
- `Comment_Gate` answers the parent's "already synced?" question with a sentinel for foreign comments, so inbound interactions are never re-broadcast.
- `Micropub` re-evaluates at `after_micropub` priority 40 — after Outpost's bridges (20) and Post Kinds (30) have set format and kind, which the parent's own hooks fire too early to see — and asks the parent to push. The parent's already-synced guard keeps it idempotent.

The test suite passes against RSS Chat at `6c8bf89` (2026-09-22), the commit CI uses. It fails against older copies such as `2480875`, `ec439ef` and `1bcbbf2`, mostly because the tests use newer RSS Chat code. The send-once record needs the `rss_chat_post_item` filter, which arrived with `ec439ef` (2026-09-11). Against revisions older than upstream PR #2 (`a2a4742`, 2026-07-31), such as `8f5bb19`, `test_a_local_comment_is_still_pushed` fails: those parents post the reply parent as `inReplyToNum`, and upstream switched to `inReplyTo` because older self-hosted servers reject `inReplyToNum` on write.

## Tests

The PHPUnit suite loads the real RSS Chat plugin and asserts on whether it actually pushed:

```bash
composer install
WP_TESTS_DIR=~/.wp-tests/wordpress-tests-lib \
composer test
```

`composer test` fetches RSS Chat at the commit CI uses. To test another copy, set `RSS_CHAT_DIR` to its path.

The editor panel has a headless harness that drives the real script through a stubbed `wp` global:

```bash
node tests/js/panel-harness.js assets/js/editor.js
```

`tests/e2e-env/` holds two wp-env harnesses: `run-webmention-e2e.sh` proves the full round trip (status post → rss.chat item with permalink → reply → verified Webmention comment, idempotent, no echo, no legacy duplicate) against a local patched rss.chat server, and `combo/run-combo-e2e.sh` runs the routing decision with RSS Chat, Webmention, ActivityPub, IndieWeb, ATmosphere, IndieAuth, Micropub, Post Formats for Block Themes, and Post Kinds for IndieWeb all active at once.

## Requires

WordPress 6.6, PHP 7.4, and the RSS Chat plugin. Post Kinds for IndieWeb is optional; without it the kind default is hidden and a stored kind default fails safe. The Webmention plugin is required only for the Verified Webmentions reply mode.
