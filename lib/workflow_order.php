<?php
declare(strict_types=1);
require_once __DIR__.'/customer_portal.php';
require_once __DIR__.'/quote_pdf.php';
require_once __DIR__.'/order_processing.php';
function hp_workflow_manual_order(PDO $db,string $request,int $qid,array $address,string $channel,string $evidence,string $delivery,string $payment,bool $test):int{
 if(!in_array($channel,['visit','phone','email'],true)||trim($evidence)===''||mb_strlen($evidence)>2000||!in_array($delivery,['pickup','shipping'],true)||!in_array($payment,['prepaid','partial','pickup','later'],true))throw new InvalidArgumentException('Bitte Beauftragung, Lieferart und Zahlungsbedingungen dokumentieren.');
 if($delivery==='shipping'&&$payment==='pickup')throw new InvalidArgumentException('Barzahlung bei Abholung passt nicht zum Versand.');
 $address=hp_portal_address($address);
 $own=!$db->inTransaction();if($own)$db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_quotes WHERE id=? AND request_id=? FOR UPDATE');$q->execute([$qid,$request]);$quote=$q->fetch();if(!$quote)throw new InvalidArgumentException('Angebot fehlt.');
 $q=$db->prepare('SELECT * FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$request]);$r=$q->fetch();if(!$r||$r['archived'])throw new InvalidArgumentException('Aktiver Vorgang fehlt.');
 $q=$db->prepare('SELECT id,quote_id FROM hp_orders WHERE request_id=?');$q->execute([$request]);$existing=$q->fetch();if($existing){if((int)$existing['quote_id']!==$qid)throw new InvalidArgumentException('Anderes Angebot bereits beauftragt.');if($own)$db->commit();return (int)$existing['id'];}
 $q=$db->prepare('SELECT decision FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$qid]);if($q->fetchColumn()!==false)throw new InvalidArgumentException('Angebot bereits entschieden. Neue Version erforderlich.');
 if(!in_array($quote['status'],['draft','sent'],true)||($quote['status']==='sent'&&$quote['delivery_status']==='pending')||$quote['valid_until']<(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Angebot nicht freigabefähig.');
 $q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$items=$q->fetchAll();if(!$items||count($items)>100)throw new InvalidArgumentException('Angebotspositionen fehlen.');
 $sum=array_sum(array_column($items,'total_cents'));if($sum<0||$sum!==(int)$quote['total_cents'])throw new InvalidArgumentException('Angebotssumme ungültig.');
 $settings=hp_portal_settings($db,true);foreach(['issuer_name','issuer_address','tax_note'] as $k)if(empty($settings[$k]))throw new InvalidArgumentException('Unternehmensdaten vervollständigen.');
 if(!$test&&($settings['portal_live']??'0')!=='1')throw new InvalidArgumentException('Echtbetrieb in Einstellungen nicht freigegeben.');
 $q=$db->prepare('SELECT contract_snapshot FROM hp_customer_tokens WHERE quote_id=?');$q->execute([$qid]);$previous=$q->fetchColumn();
 if($previous){$previous=json_decode($previous,true,512,JSON_THROW_ON_ERROR);if((bool)($previous['test_mode']??false)!==$test)throw new InvalidArgumentException('Test-/Echtmodus des Angebots darf nicht geändert werden.');}
 if($quote['status']==='draft'){
 $quote['finalizing']=true;$pdf=hp_pdf($quote,$items,['name'=>$settings['issuer_name'],'address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note']]);
 $db->prepare("UPDATE hp_quotes SET status='sent',pdf_snapshot=?,delivery_status='manual' WHERE id=?")->execute([$pdf,$qid]);
 }elseif(!$quote['pdf_snapshot'])throw new InvalidArgumentException('Angebotsdokument fehlt.');
 $number=hp_portal_order_number($db);
 $snapshot=($previous?:['issuer_name'=>$settings['issuer_name'],'issuer_address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note'],'privacy_url'=>$settings['portal_privacy_url']??'','legal_url'=>$settings['portal_legal_url']??'','test_mode'=>$test])+['quote_number'=>$quote['quote_number'],'version'=>$quote['version'],'valid_until'=>$quote['valid_until'],'items'=>$items,'total_cents'=>$sum,'button'=>'Manuelle Beauftragung'];
 $snapshot['manual_acceptance']=['channel'=>$channel,'evidence'=>$evidence,'at'=>gmdate('c'),'delivery'=>$delivery,'payment'=>$payment];
 $json=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
 $db->prepare("INSERT INTO hp_orders(order_number,quote_id,request_id,total_cents,customer_email,shipping_address,billing_address,customer_note,contract_snapshot,is_test,internal_mail,customer_mail) VALUES (?,?,?,?,?,?,?,?,?,?,'manual','manual')")->execute([$number,$qid,$request,$sum,$quote['recipient_email'],$json($address),$json($address),$evidence,$json($snapshot),(int)$test]);$oid=(int)$db->lastInsertId();
 $db->prepare("INSERT INTO hp_quote_decisions(quote_id,decision) VALUES (?,'accepted')")->execute([$qid]);
 $db->prepare('UPDATE hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id SET t.revoked_at=UTC_TIMESTAMP() WHERE q.request_id=? AND t.revoked_at IS NULL')->execute([$request]);
 $db->prepare("UPDATE requests SET status='Angebot angenommen',amount=? WHERE request_id=?")->execute([number_format($sum/100,2,'.',''),$request]);
 $db->prepare('INSERT INTO hp_workflow(request_id,delivery_method,payment_terms) VALUES (?,?,?) ON DUPLICATE KEY UPDATE delivery_method=VALUES(delivery_method),payment_terms=VALUES(payment_terms)')->execute([$request,$delivery,$payment]);
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$request,'Manuelle Beauftragung: '.$number]);if($own)$db->commit();return $oid;
 }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}
function hp_workflow_pickup(PDO $db,string $request,string $action,bool $cash,string $key):void{
 if(!in_array($action,['ready','collected'],true)||($cash&&$action!=='collected'))throw new InvalidArgumentException('Übergabe ungültig.');
 $own=!$db->inTransaction();if($own)$db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE request_id=? FOR UPDATE');$q->execute([$request]);$o=$q->fetch();if(!$o||in_array($o['status'],['cancelled','shipped','completed'],true))throw new InvalidArgumentException('Auftrag nicht abholfähig.');
 $q=$db->prepare('SELECT * FROM hp_workflow WHERE request_id=? FOR UPDATE');$q->execute([$request]);$w=$q->fetch();
 if(!$w||$w['delivery_method']!=='pickup')throw new InvalidArgumentException('Bitte zuerst Abholung als Lieferart wählen.');
 if($w['handover']==='collected'){if($own)$db->commit();return;}
 if($action==='collected'&&$w['handover']!=='ready')throw new InvalidArgumentException('Bitte zuerst Abholbereitschaft dokumentieren.');
 if($action==='ready'&&$w['production']!=='ready')throw new InvalidArgumentException('Produktion zuerst als fertig markieren.');
 if($cash){
 if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new InvalidArgumentException('Buchungsschlüssel ungültig.');
 $balance=hp_payment_balance($db,(int)$o['id']);$amount=$balance['remaining'];
 if($amount>0)$db->prepare("INSERT INTO hp_payments(order_id,amount_cents,method,reference,booked_on,booking_key) VALUES (?,?,'cash','Bar bei Abholung',?,?)")->execute([$o['id'],$amount,(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'),$key]);
 }
 $db->prepare('UPDATE hp_workflow SET handover=? WHERE request_id=?')->execute([$action,$request]);
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$request,($action==='ready'?'Abholbereit':'Persönlich abgeholt').($cash?' / offene Summe bar erhalten':'')]);
 if($own)$db->commit();
 }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}
function hp_workflow_complete(PDO $db,string $request):void{
 $own=!$db->inTransaction();if($own)$db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE request_id=? FOR UPDATE');$q->execute([$request]);$o=$q->fetch();if(!$o||$o['status']==='cancelled')throw new InvalidArgumentException('Aktiver Auftrag fehlt.');
 $q=$db->prepare('SELECT handover FROM hp_workflow WHERE request_id=? FOR UPDATE');$q->execute([$request]);$handover=$q->fetchColumn();
 if(!in_array($handover,['collected','shipped','delivered'],true)&&$o['status']!=='shipped')throw new InvalidArgumentException('Übergabe oder Versand fehlt.');
 $balance=hp_payment_balance($db,(int)$o['id']);if($balance['remaining']!==0)throw new InvalidArgumentException('Zahlungssaldo muss ausgeglichen sein.');
 $q=$db->prepare('SELECT i.id FROM hp_invoices i LEFT JOIN hp_invoice_cancellations c ON c.invoice_id=i.id WHERE i.order_id=? AND c.invoice_id IS NULL');$q->execute([$o['id']]);if(!$q->fetchColumn())throw new InvalidArgumentException('Gültige Rechnung fehlt.');
 $db->prepare("UPDATE hp_orders SET status='completed' WHERE id=?")->execute([$o['id']]);$db->prepare("UPDATE requests SET status='Abgeschlossen' WHERE request_id=?")->execute([$request]);$db->prepare("INSERT INTO request_history(request_id,event) VALUES (?,'Vorgang abgeschlossen')")->execute([$request]);if($own)$db->commit();
 }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}
