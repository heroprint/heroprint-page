<?php
declare(strict_types=1);
require __DIR__.'/../lib/database.php';require __DIR__.'/../lib/mobile_create.php';
$db=hp_db(['db_host'=>'127.0.0.1','db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test']);
foreach([1,2] as $pass)foreach(explode(';',file_get_contents(__DIR__.'/../install/010_mobile_workflow.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
function mobile_ok(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);echo "OK: $m\n";}
$id=hp_mobile_create($db,['kind'=>'request','name'=>'CI mobile','email'=>'','phone'=>'0170 12345','title'=>'Anfrage','channel'=>'visit']);
$q=$db->prepare('SELECT client_id FROM requests WHERE request_id=?');$q->execute([$id]);$cid=(int)$q->fetchColumn();mobile_ok($cid>0,'Independent customer without email');
$id2=hp_mobile_create($db,['kind'=>'prototype','client'=>$cid,'title'=>'Zweiter Vorgang','channel'=>'visit']);$q->execute([$id2]);mobile_ok((int)$q->fetchColumn()===$cid,'Multiple requests per customer');
$id3=hp_mobile_create($db,['kind'=>'order','client'=>$cid,'title'=>'Direktauftrag','channel'=>'visit','price'=>'145.00','confirmed'=>'1','delivery'=>'pickup','payment'=>'pickup','mode'=>'test','address'=>['first_name'=>'CI','last_name'=>'Kunde','street'=>'Teststraße','house_number'=>'1','postal_code'=>'12345','city'=>'Testort']]);
$q=$db->prepare('SELECT * FROM hp_orders WHERE request_id=?');$q->execute([$id3]);$o=$q->fetch();mobile_ok((int)$o['total_cents']===14500&&$o['customer_email']===''&&(int)$o['is_test']===1,'Direct test order without email');
mobile_ok(hp_mobile_phase(['status'=>'Neu'],null,null,null,0,false)==='intake','Intake');
mobile_ok(hp_mobile_phase(['status'=>'Neu'],['development'=>'prototype'],null,null,0,false)==='development','Prototype');
mobile_ok(hp_mobile_phase(['status'=>'Neu'],['payment_terms'=>'pickup'],null,$o,14500,false)==='production','Production without prepayment');
mobile_ok(hp_mobile_phase(['status'=>'Neu'],['payment_terms'=>'prepaid'],null,$o,14500,false)==='finance','Prepayment');
