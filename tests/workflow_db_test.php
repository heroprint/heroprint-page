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
