<?php
declare(strict_types=1);
require_once __DIR__.'/client_accounts.php';
require_once __DIR__.'/workflow.php';
require_once __DIR__.'/workflow_order.php';
function hp_mobile_create(PDO $db,array $v):string{
 $kind=$v['kind']??'';if(!in_array($kind,['request','prototype','quote','order'],true))throw new InvalidArgumentException('Einstieg wählen.');
 $title=trim((string)($v['title']??''));$project=trim((string)($v['project']??''));if($title===''||strlen($title)>180||strlen($project)>20000)throw new InvalidArgumentException('Projektbezeichnung prüfen.');
 $channel=$v['channel']??'visit';$db->beginTransaction();try{
 $cid=(int)($v['client']??0);
 $address=null;if($kind==='order')$address=hp_portal_address(is_array($v['address']??null)?$v['address']:[]);
 if(!$cid)$cid=hp_client_create($db,trim((string)($v['name']??'')),trim((string)($v['email']??'')),trim((string)($v['phone']??'')),$address);
 $c=hp_client_get($db,$cid);$id=hp_workflow_manual($db,$c['display_name'],$c['email'],$c['phone'],$project?:$title,$channel,$kind==='prototype'?'prototype':'none');
 $db->prepare('UPDATE requests SET client_id=?,entry_kind=?,project_title=? WHERE request_id=?')->execute([$cid,$kind,$title,$id]);
 if(in_array($kind,['quote','order'],true)){
 $settings=hp_portal_settings($db);$until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+'.max(1,min(365,(int)($settings['valid_days']??14))).' days')->format('Y-m-d');
 $amount=0;if($kind==='order'){
 $raw=(string)($v['price']??'');if(!preg_match('/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D',$raw)||($v['confirmed']??'')!=='1')throw new InvalidArgumentException('Preis und verbindliche Beauftragung bestätigen.');
 $amount=(int)round((float)str_replace(',','.',$raw)*100);
 }
 $db->prepare('INSERT INTO hp_quotes(request_id,recipient_name,recipient_email,valid_until,total_cents) VALUES (?,?,?,?,?)')->execute([$id,$c['display_name'],$c['email'],$until,$amount]);$qid=(int)$db->lastInsertId();
 $number=sprintf('ANG-%s-%04d',substr($until,0,4),$qid);$db->prepare('UPDATE hp_quotes SET quote_number=? WHERE id=?')->execute([$number,$qid]);
 if($kind==='order'){
 $db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) VALUES (?,?,1,0,0,0,0,?,?)')->execute([$qid,$title,$amount,$amount]);
 hp_workflow_manual_order($db,$id,$qid,$address,$channel,$project?:$title,(string)($v['delivery']??''),(string)($v['payment']??''),($v['mode']??'test')!=='live');
 $db->prepare("UPDATE hp_workflow SET production='planned',intake_done=1 WHERE request_id=?")->execute([$id]);
 }
 }
 $db->commit();return $id;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
