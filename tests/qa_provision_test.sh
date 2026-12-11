#!/usr/bin/env bash
set -euo pipefail
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/home" "$tmp/heroprint-private" "$tmp/stage/unpacked"
export MYSQL_PWD=test-root-only
mariadb -h127.0.0.1 -uroot <<'SQL'
CREATE DATABASE hp_qa_ci;
CREATE USER 'hp_qa_ci'@'%' IDENTIFIED BY 'qa_ci_only';
GRANT ALL ON hp_qa_ci.* TO 'hp_qa_ci'@'%';
SQL
unset MYSQL_PWD
cat > "$tmp/heroprint-private/contact-config.php" <<'PHP'
<?php return ['db_host'=>'127.0.0.1','db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test','admin_username'=>'ci','admin_password_hash'=>password_hash('ci-test',PASSWORD_DEFAULT)];
PHP
python3 deploy/build-qa.py "$tmp/stage/unpacked/webroot"
cp -a install "$tmp/stage/unpacked/"
printf '%s' '{"db_host":"127.0.0.1","db_name":"hp_qa_ci","db_user":"hp_qa_ci","db_password":"qa_ci_only"}' > "$tmp/stage/qa-credentials.json"
php deploy/qa-install.php "$tmp/home" "$tmp/heroprint-private" "$tmp/stage" | grep -Fx HP_QA_INSTALL_OK
test ! -f "$tmp/stage/qa-credentials.json"
php -r '
 $root=$argv[1];
 $c=require $root."/heroprint-private/qa/contact-config.php";
 require $root."/home/qa/lib/database.php";
 $db=hp_qa_db($c);
 if((int)$db->query("SELECT COUNT(*) FROM requests")->fetchColumn()!==3)exit(1);
 if((int)$db->query("SELECT COUNT(*) FROM hp_orders WHERE is_test=1")->fetchColumn()!==1)exit(1);
 if((int)$db->query("SELECT COUNT(*) FROM hp_orders WHERE is_test=0")->fetchColumn()!==0)exit(1);
 require $root."/home/qa/lib/order_mail.php";
 hp_portal_mail($c,"qa@example.invalid","test","test");
 hp_push_enqueue($db,"request","test");
 if((int)$db->query("SELECT COUNT(*) FROM hp_push_queue")->fetchColumn()!==0)exit(1);
 require $root."/home/qa/lib/inbound_mail.php";
 if(hp_inbound_sync($db,$c)!==0)exit(1);
 echo "QA isolation and simulation OK\n";
' "$tmp"
# Deliberate collision: installer must refuse before connecting.
mkdir -p "$tmp/collision/unpacked"
printf '%s' '{"db_host":"127.0.0.1","db_name":"hp_test","db_user":"hp_test","db_password":"hp_test"}' > "$tmp/collision/qa-credentials.json"
if php deploy/qa-install.php "$tmp/home" "$tmp/heroprint-private" "$tmp/collision" > "$tmp/collision.log" 2>&1; then exit 1; fi
grep -Fx 'HP_QA_FAILED QA_PRODUCTION_COLLISION' "$tmp/collision.log"
