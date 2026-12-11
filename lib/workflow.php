<?php
declare(strict_types=1);
function hp_workflow_options():array{return [
'development'=>['none'=>'Nicht erforderlich','cad'=>'CAD / Entwicklung','prototype'=>'Prototyp','review'=>'Kundenprüfung','change'=>'Änderung erforderlich','approved'=>'Freigegeben'],
'production'=>['none'=>'Nicht begonnen','planned'=>'Geplant','printing'=>'In Produktion','finishing'=>'Nachbearbeitung','ready'=>'Fertig'],
'handover'=>['open'=>'Offen','ready'=>'Abholbereit','collected'=>'Abgeholt','shipped'=>'Versendet','delivered'=>'Zugestellt'],
'delivery_method'=>['unknown'=>'Offen','pickup'=>'Abholung','shipping'=>'Versand'],
'payment_terms'=>['unknown'=>'Offen','prepaid'=>'Vorkasse','partial'=>'Teilzahlung','pickup'=>'Bei Abholung','later'=>'Nachträglich']];}
function hp_workflow_values(array $input):array{
 $out=[];foreach(hp_workflow_options() as $key=>$options){$v=$input[$key]??null;if(!is_string($v)||!isset($options[$v]))throw new InvalidArgumentException('Ungültiger Workflow-Status.');$out[$key]=$v;}return $out;
}
function hp_workflow_next(array $r,?array $w,?array $quote,?array $order,int $remaining,bool $invoiced):string{
 if($r['archived']||in_array($r['status'],['Storniert','Abgelehnt'],true)||($order&&$order['status']==='cancelled'))return 'Archiviert / beendet';
 if($w&&in_array($w['development'],['cad','prototype','review','change'],true))return 'Entwicklung / Kundenfreigabe';
 if(!$order)return !$quote?'Kalkulation oder Prototyp starten':($quote['status']==='draft'?'Angebot fertigstellen':'Kundenentscheidung klären');
 if($order['status']==='completed'&&$remaining<=0&&$invoiced)return 'Abgeschlossen';
 if(($w['payment_terms']??'')==='prepaid'&&$remaining>0&&in_array($w['production']??'none',['none','planned'],true)&&$order['status']==='accepted')return 'Vorkasse prüfen';
 if(!in_array($w['handover']??'open',['collected','shipped','delivered'],true)&&!in_array($order['status'],['shipped','completed'],true))return ($w['production']??'')==='ready'?'Übergabe vorbereiten':'Produktion / Übergabe';
 if(!$invoiced)return 'Rechnung prüfen';
 if($remaining>0)return 'Zahlung offen';
 return 'Abschluss prüfen';
}
function hp_workflow_phone(string $v):string{
 if(strlen($v)>80||!preg_match('/^[0-9+().\/ -]*$/D',$v))throw new InvalidArgumentException('Telefonnummer ungültig.');return $v;
}
function hp_workflow_manual(PDO $db,string $name,string $email,string $phone,string $project,string $channel,string $dev):string{
 if($name===''||strlen($name)>480||strlen($project)>20000||$project===''||($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))||strlen($email)>254||!in_array($channel,['visit','phone','email','other'],true)||!in_array($dev,['none','prototype','cad'],true))throw new InvalidArgumentException('Kontaktdaten oder Projekt ungültig.');
 hp_workflow_phone($phone);
 $year=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y');
 $own=!$db->inTransaction();if($own)$db->beginTransaction();try{
 $db->prepare('INSERT INTO request_sequences(request_year,last_number) VALUES (?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1')->execute([$year]);
 $q=$db->prepare('SELECT last_number FROM request_sequences WHERE request_year=? FOR UPDATE');$q->execute([$year]);$id=sprintf('HP-%04d-%04d',$year,(int)$q->fetchColumn());
 $db->prepare("INSERT INTO requests(request_id,name,email,phone,model_url,project,contact_channel,internal_mail,customer_mail) VALUES (?,?,?,?,'',?,?,'manual','manual')")->execute([$id,$name,$email,$phone,$project,$channel]);
 $db->prepare('INSERT INTO hp_workflow(request_id,development) VALUES (?,?)')->execute([$id,$dev]);
 $db->prepare("INSERT INTO request_history(request_id,event) VALUES (?,'Manuell angelegt')")->execute([$id]);if($own)$db->commit();return $id;
 }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}

function hp_workflow_lane(array $r):string{
 if(!empty($r['archived'])||in_array($r['status'],['Storniert','Abgelehnt'],true)||($r['order_status']??'')==='cancelled')return 'closed';
 if(($r['order_status']??'')==='completed'||$r['status']==='Abgeschlossen')return 'closed';
 if(in_array($r['development']??'', ['cad','prototype','review','change'],true))return 'prototype';
 if(!empty($r['order_id'])){
 if(in_array($r['handover']??'', ['collected','shipped','delivered'],true)||($r['order_status']??'')==='shipped')return 'finance';
 if(($r['handover']??'')==='ready'||($r['production']??'')==='ready')return 'handover';
 return 'production';
 }
 if(!empty($r['quote_id']))return 'quote';
 return 'intake';
}

function hp_mobile_phase(array $r,?array $w,?array $quote,?array $order,int $remaining,bool $invoiced):string{
 $w=$w??[];
 if(!empty($r['archived'])||in_array($r['status']??'',['Abgelehnt','Storniert','Abgeschlossen'],true)||in_array($order['status']??'',['cancelled','completed'],true))return 'closed';
 if(in_array($w['development']??'none',['cad','prototype','review','change'],true))return 'development';
 if(!$order){if($quote||($w['intake_done']??0)||in_array($r['entry_kind']??'',['quote','order'],true)||($w['development']??'')==='approved')return 'quote';return 'intake';}
 if(in_array($w['handover']??'',['collected','shipped','delivered'],true)||($order['status']??'')==='shipped')return 'finance';
 if(($w['payment_terms']??'')==='prepaid'&&$remaining>0&&in_array($w['production']??'none',['none','planned'],true))return 'finance';
 if(($w['production']??'')==='ready'||($w['handover']??'')==='ready')return 'handover';
 return 'production';
}
