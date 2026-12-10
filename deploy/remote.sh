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
# Discover the CLI independently of the web PHP handler; verify the actual PDO connection.
select_php() {
 cd "$root"
 for executable in /opt/RZphp84/bin/php-cli /opt/RZphp85/bin/php-cli /opt/RZphp83/bin/php-cli /opt/RZphp82/bin/php-cli /opt/RZphp86/bin/php-cli php8.4-cli php8.3-cli php8.5-cli php8.4 php84 php8.3 php83 php8.2 php82 php /usr/bin/php8.4 /usr/bin/php84 /usr/bin/php8.3 /usr/bin/php83 /usr/bin/php8.2 /usr/bin/php82 /opt/RZphp84/bin/php /opt/RZphp83/bin/php /opt/RZphp82/bin/php /usr/local/bin/php8.4 /usr/local/bin/php84; do
  command -v "$executable" >/dev/null 2>&1 || continue
  if "$executable" -r 'try{if(PHP_SAPI!=="cli"||PHP_VERSION_ID<80200||!class_exists("PDO")||!in_array("mysql",PDO::getAvailableDrivers(),true))exit(1);$c=require "../heroprint-private/contact-config.php";require "lib/database.php";$d=hp_db($c);exit((int)$d->query("SELECT 1")->fetchColumn()===1?0:1);}catch(Throwable $e){exit(1);}' >/dev/null 2>&1; then
   php_cli="$executable"; return
  fi
 done
 echo HP_COMPATIBLE_PHP_UNAVAILABLE; exit 2
}
case "$mode" in
 prepare)
  mkdir "$stage"; chmod 700 "$stage"; echo HP_STAGE_READY;;
 install)
  [ -d "$stage" ] && [ -f "$stage/bundle.tar.gz" ] || exit 2
  [ "$(sha256sum "$stage/bundle.tar.gz" | cut -d ' ' -f1)" = "$expected_hash" ] || { echo HP_CHECKSUM_FAILED; exit 2; }
  mkdir "$stage/unpacked"
  tar -xzf "$stage/bundle.tar.gz" -C "$stage/unpacked"
  # The runner is part of the CI-verified, checksum-pinned bundle.
  select_php
  "$php_cli" "$stage/unpacked/runner.php" install "$root" "$private" "$stage"
  ;;
 rollback)
  [ -f "$stage/unpacked/runner.php" ] || exit 2
  select_php
  "$php_cli" "$stage/unpacked/runner.php" rollback "$root" "$private" "$stage"
  ;;
 *) exit 2;;
esac
