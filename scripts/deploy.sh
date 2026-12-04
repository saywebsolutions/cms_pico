#!/bin/sh
# Deploy the last commit to a Nextcloud server over ssh.
#
#   scripts/deploy.sh <ssh-host> [site-url]
#
# Backs the installed app up to the ssh user's home, copies the committed files
# and vendor/ over it,
# runs the repair step (which publishes the themes) and flushes the page cache.
# With a site URL it counts the sitemap's URLs and the feed's entries before
# and after, and fails when a count changed: an app deploy must not lose pages.
#
# Needs passwordless sudo on the server. NEXTCLOUD (default /var/www/nextcloud)
# and WEB_USER (default www-data) say where and as whom Nextcloud runs.
# Files that are gone from the tree stay on the server: the copy never deletes.
set -eu

[ $# -ge 1 ] || { sed -n '2,5p' "$0" >&2; exit 2; }
host=$1
site=${2:-}
nextcloud=${NEXTCLOUD:-/var/www/nextcloud}
web_user=${WEB_USER:-www-data}
cd "$(dirname "$0")/.."

counts() {
    [ -n "$site" ] || return 0
    sitemap=$(curl -fsS "$site/sitemap.xml" | grep -o '<loc>' | wc -l)
    feed=$(curl -fsS "$site/feed" | grep -o '<entry>' | wc -l)
    echo "sitemap $sitemap feed $feed"
}

before=$(counts)
stamp=$(date -u +%Y%m%d-%H%M%S)

ssh "$host" "sudo tar -czf cms_pico-backup-$stamp.tar.gz -C $nextcloud/apps cms_pico"
echo "backup: $host:cms_pico-backup-$stamp.tar.gz"

# The last commit, never the working tree (so nothing uncommitted goes live), plus the installed
# dependencies; never the published themes.
tree=$(mktemp -d)
trap 'rm -rf "$tree"' EXIT
git archive HEAD | tar -x -C "$tree"
rm -rf "$tree/appdata_public"
rsync -a --rsync-path='sudo rsync' "$tree/" vendor "$host:$nextcloud/apps/cms_pico/"
ssh "$host" "set -e
    sudo chown -R $web_user: $nextcloud/apps/cms_pico
    cd $nextcloud
    sudo -u $web_user php occ -q maintenance:repair
    sudo -u $web_user php occ -q config:app:set cms_pico page_cache_salt --value=$stamp"
echo "deployed $(git rev-parse --short HEAD) to $host"

[ -n "$site" ] || exit 0
sleep 2
after=$(counts)
echo "before: $before"
echo "after:  $after"
[ "$before" = "$after" ] || { echo "the counts changed: look at the site, the backup is on the server" >&2; exit 1; }
