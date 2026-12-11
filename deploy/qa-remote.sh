#!/bin/sh
set -eu
umask 077
mode="$1"; id="$2"; expected_hash="${3:-}"
case "$id" in ''|*[!0-9A-Za-z-]*) exit 2;; esac
root=""
for candidate in "$HOME/home" "$PWD/home" /home; do
 if [ -f "$candidate/admin/index.php" ] && [ -r "$candidate/../heroprint-private/contact-config.php" ]; then root="$(cd "$candidate" && pwd -P)"; break; fi
done
[ -n "$root" ] || exit 2
private="$(cd "$root/../heroprint-private" && pwd -P)"
dir="$private/qa-deploy"; mkdir -p "$dir"; chmod 700 "$dir"
stage="$dir/$id"
case "$mode" in
 prepare) mkdir "$stage"; chmod 700 "$stage"; echo HP_QA_STAGE_READY;;
 install)
  trap 'rm -f "$stage/qa-credentials.json"' EXIT
  chmod 600 "$stage/qa-credentials.json"
  php_cli=""
  for executable in /opt/RZphp84/bin/php-cli /opt/RZphp85/bin/php-cli /opt/RZphp83/bin/php-cli /opt/RZphp82/bin/php-cli php8.4 php8.3 php; do
   if command -v "$executable" >/dev/null 2>&1 && "$executable" -r 'exit(PHP_SAPI==="cli"&&PHP_VERSION_ID>=80200&&in_array("mysql",PDO::getAvailableDrivers(),true)?0:1);'; then php_cli="$executable"; break; fi
  done
  [ -n "$php_cli" ] || exit 2
  "$php_cli" -r '
  [$script,$root,$private,$stage,$expected]=$argv;
  $lock=fopen($private."/qa-deploy/.lock","c");if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit(2);
  if(!preg_match("/^[a-f0-9]{64}$/D",$expected)||!hash_equals($expected,hash_file("sha256",$stage."/bundle.tar.gz")))exit(2);
  if(!mkdir($stage."/unpacked",0700))exit(2);
  $proc=proc_open(["tar","-xzf",$stage."/bundle.tar.gz","-C",$stage."/unpacked"],[0=>["file","/dev/null","r"],1=>["file","/dev/null","w"],2=>["file","/dev/null","w"]],$pipes);
  if(!is_resource($proc)||proc_close($proc)!==0)exit(2);
  $argv=["qa-install.php",$root,$private,$stage];$argc=count($argv);
  require $stage."/unpacked/qa-install.php";
  ' "$root" "$private" "$stage" "$expected_hash"
  ;;
 *) exit 2;;
esac
