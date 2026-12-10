#!/bin/sh
set -eu
umask 077
mode="$1"; id="dispatch"
root=""
for candidate in "$HOME/home" "$PWD/home" /home; do
 if [ -f "$candidate/lib/push_worker.php" ] && [ -r "$candidate/../heroprint-private/contact-config.php" ]; then root="$(cd "$candidate" && pwd -P)"; break; fi
done
[ -n "$root" ] || { echo HP_ROOT_UNAVAILABLE; exit 2; }
private="$(cd "$root/../heroprint-private" && pwd -P)"
dir="$private/push-setup"
stage="$dir/$id"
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
select_php
[ "$mode" = dispatch ] || exit 2
"$php_cli" -r '
try{
 $config=require "../heroprint-private/contact-config.php";
 require "lib/database.php";
 $db=hp_db($config);
 if(!hp_push_ready($config))throw new RuntimeException("NOT_READY");
 echo "HP_DEVICES ".(int)$db->query("SELECT COUNT(*) FROM hp_push_devices")->fetchColumn()."\n";
 echo "HP_QUEUE_BEFORE ".(int)$db->query("SELECT COUNT(*) FROM hp_push_queue")->fetchColumn()."\n";
 $result=hp_push_dispatch($db,$config,20);
 echo "HP_PUSH_RESULT ".json_encode($result)."\n";
 echo "HP_QUEUE_AFTER ".(int)$db->query("SELECT COUNT(*) FROM hp_push_queue")->fetchColumn()."\n";
 if($result["retry"]>0){echo "HP_PUSH_RETRY_REQUIRED\n";exit(3);}
 if($result["dropped"]>0){echo "HP_PUSH_SUBSCRIPTION_EXPIRED_OR_INVALID\n";exit(4);}
 if($result["sent"]===0){echo "HP_NO_DUE_NOTIFICATION\n";exit(5);}
 echo "HP_PUSH_ACCEPTED_BY_PROVIDER\n";
}catch(Throwable $e){echo "HP_PUSH_DISPATCH_FAILED ".get_class($e)."\n";exit(2);}
' 2>/dev/null
