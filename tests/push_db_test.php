<?php
declare(strict_types=1);
require __DIR__.'/../lib/database.php';
function verifyPush(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "OK: $label\n";}
$db=hp_db(['db_host'=>'127.0.0.1','db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test']);
foreach(explode(';',file_get_contents(__DIR__.'/../install/008_web_push.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
foreach(explode(';',file_get_contents(__DIR__.'/../install/008_web_push.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
$ids=[];$email='push-ci-'.bin2hex(random_bytes(6)).'@example.invalid';
try{
 $q=$db->prepare('INSERT INTO hp_push_devices(endpoint_hash,endpoint,p256dh,auth_secret,label,events) VALUES (?,?,?,?,?,?)');
 foreach(['request,mail_failed','accepted'] as $events){$ep='https://web.push.apple.com/'.bin2hex(random_bytes(12));$q->execute([hash('sha256',$ep),$ep,'test','test','CI fixture',$events]);$ids[]=(int)$db->lastInsertId();}
 $a=hp_store_unique($db,'CI',$email,'','Push test');$b=hp_store_unique($db,'CI',$email,'','push test');
 verifyPush(!$a['duplicate']&&$b['duplicate']&&$a['request_id']===$b['request_id'],'Deduplication reuses request');
 $count=$db->prepare('SELECT COUNT(*) FROM hp_push_queue WHERE device_id=?');
 $count->execute([$ids[0]]);verifyPush((int)$count->fetchColumn()===1,'One request notification');
 $count->execute([$ids[1]]);verifyPush((int)$count->fetchColumn()===0,'Event preferences honored');
 hp_push_enqueue($db,'accepted','CI-1','/admin/orders.php?order=1');hp_push_enqueue($db,'accepted','CI-1','/admin/orders.php?order=1');
 $count->execute([$ids[1]]);verifyPush((int)$count->fetchColumn()===1,'Repeated queue event ignored');
 hp_push_enqueue($db,'test','CI-2','/admin/notifications.php',$ids[0]);
 $count->execute([$ids[0]]);verifyPush((int)$count->fetchColumn()===2,'Device-specific test');
 hp_mail_status($db,$a['request_id'],'internal','failed');
 $count->execute([$ids[0]]);verifyPush((int)$count->fetchColumn()===3,'Failed SMTP status produces event');
 $db->prepare('DELETE FROM hp_push_devices WHERE id=?')->execute([$ids[0]]);
 $count->execute([$ids[0]]);verifyPush((int)$count->fetchColumn()===0,'Device removal cascades queue');
}finally{foreach($ids as $id)$db->prepare('DELETE FROM hp_push_devices WHERE id=?')->execute([$id]);$db->prepare('DELETE FROM requests WHERE email=?')->execute([$email]);}
