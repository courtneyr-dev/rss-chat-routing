#!/usr/bin/env bash
# Put RSS Chat where the tests look for it, at the commit ci.yml pins. Does nothing if RSS_CHAT_DIR is set.
set -euo pipefail
[ -z "${RSS_CHAT_DIR:-}" ] || exit 0
cd "$(dirname "$0")/.."
dir=vendor/wordpress-rss-chat
workflow=.github/workflows/ci.yml
ref=$(sed -n '/repository: pfefferle\/wordpress-rss-chat/{n;s/.*ref: \([0-9a-f]\{40\}\).*/\1/p;}' "$workflow" | head -n 1)
[ -n "$ref" ] || { echo "No pinned RSS Chat commit in $workflow." >&2; exit 1; }
# Without its own .git, Git would answer for the repository around the folder.
head=
[ ! -e "$dir/.git" ] || head=$(git -C "$dir" rev-parse -q --verify HEAD || true)
if [ "$head" != "$ref" ]; then
	# Moving off a commit made here would leave that edit out of the tests without a word.
	if [ -n "$head" ] && [ -z "$(git -C "$dir" for-each-ref --contains "$head" refs/remotes)" ] &&
		[ -z "$(git log --all --format=%h -S "$head" -- "$workflow")" ]; then
		printf '%s\n' "$dir is on $head, which isn't on a remote branch and was never pinned in $workflow." \
			"To go back to the pinned commit, save your work somewhere else, delete that folder and run this again." \
			"To test your commit instead, set RSS_CHAT_DIR to its folder." >&2
		exit 1
	fi
	mkdir -p "$dir"
	git -C "$dir" init -q
	git -C "$dir" fetch -q --depth 1 https://github.com/pfefferle/wordpress-rss-chat.git "$ref"
	git -C "$dir" checkout -q FETCH_HEAD
fi
# A checkout keeps local edits, so the right commit alone doesn't mean the right files.
changes=$(git -C "$dir" status --porcelain --untracked-files=normal)
if [ -n "$changes" ]; then
	printf '%s\n' "$dir has local changes, so the tests wouldn't run against the RSS Chat that CI uses:" "$changes" \
		"Delete that folder and run this again, or set RSS_CHAT_DIR to test your edited copy." >&2
	exit 1
fi
