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
  select_php
  # Hold a native PHP lock across checksum, tar extraction and installation.
  "$php_cli" -r '
   [$script,$root,$private,$stage,$expected]=$argv;
   umask(0077);
   $lock=fopen($private."/deploy/.lock","c");
   if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){echo "HP_DEPLOY_BUSY\n";exit(2);}
   if(!preg_match("/^[a-f0-9]{64}$/D",$expected)||!hash_equals($expected,hash_file("sha256",$stage."/bundle.tar.gz"))){echo "HP_CHECKSUM_FAILED\n";exit(2);}
   if(!mkdir($stage."/unpacked",0700)){echo "HP_STAGE_CREATE_FAILED\n";exit(2);}
   // STRATO exposes tar, but its PharData extraction failed. Keep the PHP lock.
   $proc=proc_open(["tar","-xzf",$stage."/bundle.tar.gz","-C",$stage."/unpacked"],[0=>["file","/dev/null","r"],1=>["file",$stage."/extract.log","w"],2=>["file",$stage."/extract-error.log","w"]],$pipes);
   if(!is_resource($proc)||proc_close($proc)!==0){echo "HP_TAR_EXTRACTION_FAILED\n";exit(2);}
   foreach(["runner.php","008_web_push.sql","009_workflow.sql","010_mobile_workflow.sql","webroot/admin/index.php","webroot/lib/database.php","webroot/index.html"] as $file){
    if(!is_file($stage."/unpacked/".$file)){echo "HP_ARCHIVE_INCOMPLETE\n";exit(2);}
   }
   echo "HP_EXTRACTION_OK\n";
   $argv=["runner.php","install",$root,$private,$stage];$argc=count($argv);
   require $stage."/unpacked/runner.php";
  ' "$root" "$private" "$stage" "$expected_hash"
  ;;
 rollback)
  [ -f "$stage/unpacked/runner.php" ] || exit 2
  select_php
  "$php_cli" -r '
   [$script,$root,$private,$stage]=$argv;
   $lock=fopen($private."/deploy/.lock","c");
   if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){echo "HP_DEPLOY_BUSY\n";exit(2);}
   $argv=["runner.php","rollback",$root,$private,$stage];$argc=count($argv);
   require $stage."/unpacked/runner.php";
  ' "$root" "$private" "$stage"
  ;;
 *) exit 2;;
esac
