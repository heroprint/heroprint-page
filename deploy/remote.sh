#!/bin/sh
# Run only over authenticated SSH, never from the public webroot.
set -eu
umask 077
mode="$1"; id="$2"; expected_hash="${3:-}"
case "$id" in ''|*[!0-9A-Za-z-]*) exit 2;; esac
root=""
for candidate in "$HOME/home" "$PWD/home" /home; do
 if [ -f "$candidate/index.html" ] && [ -f "$candidate/lib/database.php" ] && [ -r "$candidate/../heroprint-private/contact-config.php" ]; then root="$(cd "$candidate" && pwd -P)"; break; fi
done
[ -n "$root" ] || { echo HP_ROOT_UNAVAILABLE; exit 2; }
private="$(cd "$root/../heroprint-private" && pwd -P)"
dir="$private/deploy"
mkdir -p "$dir"
chmod 700 "$dir"
exec 9>"$dir/.lock"
flock -n 9 || { echo HP_DEPLOY_BUSY; exit 2; }
stage="$dir/$id"
case "$mode" in
 prepare)
  mkdir "$stage"; chmod 700 "$stage"; echo HP_STAGE_READY;;
 install)
  [ -d "$stage" ] && [ -f "$stage/bundle.tar.gz" ] || exit 2
  [ "$(sha256sum "$stage/bundle.tar.gz" | cut -d ' ' -f1)" = "$expected_hash" ] || { echo HP_CHECKSUM_FAILED; exit 2; }
  mkdir "$stage/unpacked"
  tar -xzf "$stage/bundle.tar.gz" -C "$stage/unpacked"
  # The runner is part of the CI-verified, checksum-pinned bundle.
  php "$stage/unpacked/runner.php" install "$root" "$private" "$stage"
  ;;
 rollback)
  [ -f "$stage/unpacked/runner.php" ] || exit 2
  php "$stage/unpacked/runner.php" rollback "$root" "$private" "$stage"
  ;;
 *) exit 2;;
esac
