#!/usr/bin/env bash
# Build a WHMCS-installable zip of the ovhsync registrar module.
#
# Usage: scripts/build-zip.sh [output.zip]   (default: dist/ovhsync.zip)
#
# The zip holds modules/registrars/ovhsync/ (with its vendor folder) from the
# git-tracked files, so it unpacks straight into the WHMCS root. The script
# then lists the zip and fails if an expected file is missing or anything
# outside the module folder slipped in.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
out="${1:-dist/ovhsync.zip}"
case "$out" in
    /*) ;;
    *) out="$PWD/$out" ;;
esac
module="modules/registrars/ovhsync"

command -v zip >/dev/null || { echo "zip is not installed" >&2; exit 1; }
command -v unzip >/dev/null || { echo "unzip is not installed" >&2; exit 1; }

cd "$root"
test -f "$module/vendor/autoload.php" || { echo "$module/vendor is missing: run composer install --no-dev" >&2; exit 1; }

mkdir -p "$(dirname "$out")"
tmp="$(mktemp "${out}.XXXXXX")"
rm -f "$tmp"
trap 'rm -f "$tmp"' EXIT

# Tracked files only: no stray local edits, caches or editor files.
git ls-files -z -- "$module" | xargs -0 zip -q -X "$tmp"

listing="$(unzip -Z1 "$tmp")"
status=0
for expected in \
    "$module/ovhsync.php" \
    "$module/vendor/autoload.php" \
    "$module/vendor/composer/autoload_real.php" \
    "$module/vendor/ovh/ovh/src/Api.php" \
    "$module/vendor/guzzlehttp/guzzle/src/Client.php"; do
    if grep -qxF "$expected" <<<"$listing"; then
        echo "ok      $expected"
    else
        echo "MISSING $expected" >&2
        status=1
    fi
done
stray="$(grep -v "^$module/" <<<"$listing" || true)"
if [[ -n "$stray" ]]; then
    echo "Files outside $module/ in the zip:" >&2
    echo "$stray" >&2
    status=1
fi
[[ $status -eq 0 ]] || exit 1

mv "$tmp" "$out"
trap - EXIT
echo "Built $out ($(wc -l <<<"$listing") files, $(du -h "$out" | cut -f1))"
