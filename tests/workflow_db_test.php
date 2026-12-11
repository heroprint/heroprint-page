<?php
declare(strict_types=1);
require __DIR__.'/../lib/database.php';
require __DIR__.'/../lib/workflow.php';
require __DIR__.'/../lib/workflow_order.php';
$db=hp_db(['db_host'=>'127.0.0.1','db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test']);
function ok(bool $v,string $m):void{if(!$v)throw new RuntimeException($m);echo "OK: $m\n";}
foreach([1,2] as $pass)foreach(explode(';',file_get_contents(__DIR__.'/../install/009_workflow.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
$id=hp_workflow_manual($db,'CI Kunde','','0170 123456','CI prototype','visit','prototype');
$q=$db->prepare('SELECT phone,email FROM requests WHERE request_id=?');$q->execute([$id]);$r=$q->fetch();ok($r['phone']==='0170 123456'&&$r['email']==='','Manual contact without email');
$web=hp_store_unique($db,'CI Web','workflow-ci@example.invalid','','Workflow phone',600,'0123 4567');$q->execute([$web['request_id']]);ok($q->fetch()['phone']==='0123 4567','Website phone persisted');
ok(hp_workflow_lane(['status'=>'Neu','development'=>'prototype'])==='prototype','Prototype board lane');
ok(hp_workflow_lane(['status'=>'In Produktion','order_id'=>1,'production'=>'ready'])==='handover','Pickup board lane');
ok(hp_workflow_lane(['status'=>'Versendet','order_id'=>1,'order_status'=>'shipped'])==='finance','Shipped to financial follow-up');
echo "Workflow migration and contact tests passed\n";

require_once __DIR__.'/../lib/order_mail.php';
foreach(['issuer_name'=>'CI HEROPRINT','issuer_address'=>'Teststraße 1, 12345 Testort','tax_note'=>'CI Test'] as $k=>$v)$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);
$until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+7 days')->format('Y-m-d');
$db->prepare("INSERT INTO hp_quotes(request_id,quote_number,recipient_name,recipient_email,valid_until,total_cents) VALUES (?,?,?,'',?,14500)")->execute([$id,'CI-'.bin2hex(random_bytes(5)),'CI Kunde',$until]);$qid=(int)$db->lastInsertId();
$db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) VALUES (?,?,1,0,0,0,0,14500,14500)')->execute([$qid,'CI Bauteil']);
$address=['first_name'=>'CI','last_name'=>'Kunde','street'=>'Teststraße','house_number'=>'1','postal_code'=>'12345','city'=>'Testort'];
$oid=hp_workflow_manual_order($db,$id,$qid,$address,'visit','CI documented acceptance','pickup','pickup',true);
ok($oid>0&&hp_workflow_manual_order($db,$id,$qid,$address,'visit','CI duplicate','pickup','pickup',true)===$oid,'Manual order idempotency');
ok(hp_payment_balance($db,$oid)['remaining']===14500,'No mandatory prepayment');
$db->prepare("UPDATE hp_workflow SET development='approved',production='ready' WHERE request_id=?")->execute([$id]);
hp_workflow_pickup($db,$id,'ready',false,'');
$key=bin2hex(random_bytes(32));hp_workflow_pickup($db,$id,'collected',true,$key);hp_workflow_pickup($db,$id,'collected',true,$key);
ok(hp_payment_balance($db,$oid)['remaining']===0,'Pickup and cash booked once');
$blocked=false;try{hp_workflow_complete($db,$id);}catch(InvalidArgumentException $e){$blocked=true;}ok($blocked,'No completion before invoice');
$invoice=hp_invoice_create($db,$oid,(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'),hp_portal_settings($db));ok(str_starts_with($invoice['invoice_number'],'TEST-'),'Test invoice numbering');
hp_workflow_complete($db,$id);$q=$db->prepare('SELECT status FROM hp_orders WHERE id=?');$q->execute([$oid]);ok($q->fetchColumn()==='completed','End-to-end manual workflow completed');
