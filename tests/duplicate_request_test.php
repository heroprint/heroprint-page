<?php
declare(strict_types=1);
require __DIR__.'/../lib/database.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
check(hp_request_fingerprint('A@example.com','',' Hallo   Welt ')===hp_request_fingerprint('a@example.com','','hallo welt'),'Normalization');
check(hp_request_fingerprint('a@example.com','https://example.com/A','x')!==hp_request_fingerprint('a@example.com','https://example.com/a','x'),'URL case');
$db=hp_db(['db_host'=>'127.0.0.1','db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test']);
$email='duplicate-'.bin2hex(random_bytes(6)).'@example.com';
$a=hp_store_unique($db,'Test',$email,'','Kasseneinsatz');
$b=hp_store_unique($db,'Test',strtoupper($email),'',' kasseneinsatz ');
check(!$a['duplicate'] && $b['duplicate'] && $a['request_id']===$b['request_id'],'Duplicate must reuse ID');
$c=hp_store_unique($db,'Test',$email,'','Anderes Projekt');
$d=hp_store_unique($db,'Test',$email,'https://example.com/model','Kasseneinsatz');
check(!$c['duplicate'] && !$d['duplicate'],'Distinct requests must be accepted');
$db->prepare('UPDATE requests SET created_at=TIMESTAMPADD(SECOND,-601,CURRENT_TIMESTAMP) WHERE request_id=?')->execute([$a['request_id']]);
$e=hp_store_unique($db,'Test',$email,'','Kasseneinsatz');
check(!$e['duplicate'],'Expired request must be accepted');
$db->prepare('DELETE FROM requests WHERE email=?')->execute([$email]);
echo "Duplicate request tests passed\n";
