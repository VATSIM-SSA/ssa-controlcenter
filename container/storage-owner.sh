#!/bin/sh
# VATSSA: hand storage back to the web server user where an artisan run as root may have left
# root-owned files: all of framework/ (cache, sessions, views) and logs/, plus the top three levels
# of the tree (a volume first created by root). The uploads below that are never walked, so a large
# volume does not slow a start or a deploy (Sourcery on PR 72/73).
#
# Usage: storage-owner.sh STORAGE_DIR [USER]. CHOWN may name another command (the tests print instead).
set -u
dir="$1"
user="${2:-www-data}"
chown_cmd="${CHOWN:-chown}"

[ -d "$dir" ] || exit 0

for sub in "$dir/framework" "$dir/logs"; do
    if [ -d "$sub" ] && [ -n "$(find "$sub" ! -user "$user" -print -quit)" ]; then
        $chown_cmd -R "$user:$user" "$sub" || echo "WARNING: could not hand $sub to $user; cache and sessions will fail" >&2
    fi
done

if [ -n "$(find "$dir" -maxdepth 3 ! -user "$user" -print -quit)" ]; then
    find "$dir" -maxdepth 3 ! -user "$user" -exec $chown_cmd "$user:$user" {} + || echo "WARNING: could not hand $dir to $user; uploads may fail" >&2
fi
exit 0
