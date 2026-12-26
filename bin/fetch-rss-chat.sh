#!/usr/bin/env bash
# Put RSS Chat where the tests look for it, at the commit ci.yml pins. Does nothing if RSS_CHAT_DIR is set.
set -euo pipefail
[ -z "${RSS_CHAT_DIR:-}" ] || exit 0
cd "$(dirname "$0")/.."
dir=vendor/wordpress-rss-chat
ref=$(sed -n '/repository: pfefferle\/wordpress-rss-chat/{n;s/.*ref: \([0-9a-f]\{40\}\).*/\1/p;}' .github/workflows/ci.yml | head -n 1)
[ -n "$ref" ] || { echo "No pinned RSS Chat commit in .github/workflows/ci.yml." >&2; exit 1; }
if [ "$(git -C "$dir" rev-parse HEAD 2>/dev/null || true)" != "$ref" ]; then
	mkdir -p "$dir"
	git -C "$dir" init -q
	git -C "$dir" fetch -q --depth 1 https://github.com/pfefferle/wordpress-rss-chat.git "$ref"
	git -C "$dir" checkout -q FETCH_HEAD
fi
# A checkout keeps local edits, so the right commit alone doesn't mean the right files.
changes=$(git -C "$dir" status --porcelain)
if [ -n "$changes" ]; then
	printf '%s\n' "$dir has local changes, so the tests wouldn't run against the RSS Chat that CI uses:" "$changes" \
		"Delete that folder and run this again, or set RSS_CHAT_DIR to test your edited copy." >&2
	exit 1
fi
