<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
function hp_advance_create(PDO $db,int $id,array $settings):void{
 $db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o||$o['status']==='cancelled')throw new InvalidArgumentException('Auftrag nicht verfügbar.');
 $q=$db->prepare('SELECT 1 FROM hp_invoices WHERE order_id=?');$q->execute([$id]);if($q->fetchColumn())throw new InvalidArgumentException('Rechnung bereits erstellt.');
 $balance=hp_payment_balance($db,$id);if($balance['remaining']<=0)throw new InvalidArgumentException('Keine offene Zahlung.');
 $contract=json_decode($o['contract_snapshot'],true,512,JSON_THROW_ON_ERROR);
 $snapshot=['order_number'=>$o['order_number'],'payment'=>$contract['payment']??'','bank_holder'=>$settings['bank_holder']??'','bank_iban'=>$settings['bank_iban']??'','bank_bic'=>$settings['bank_bic']??'','paypal_email'=>$settings['paypal_email']??''];
 if(!$o['is_test']&&$snapshot['bank_iban']===''&&$snapshot['paypal_email']==='')throw new InvalidArgumentException('Zahlungsdaten fehlen.');
 $db->prepare('INSERT IGNORE INTO hp_payment_requests(order_id,amount_cents,snapshot) VALUES (?,?,?)')->execute([$id,$balance['remaining'],json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
 $db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function hp_cancel_invoice(PDO $db,int $id,string $reason):string{
 if($reason===''||strlen($reason)>255||!preg_match('//u',$reason))throw new InvalidArgumentException('Stornogrund erforderlich.');
 $db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o)throw new InvalidArgumentException('Auftrag fehlt.');
 $q=$db->prepare('SELECT * FROM hp_invoices WHERE order_id=? FOR UPDATE');$q->execute([$id]);$i=$q->fetch();if(!$i)throw new InvalidArgumentException('Rechnung fehlt.');
 $q=$db->prepare('SELECT cancellation_number FROM hp_invoice_cancellations WHERE invoice_id=?');$q->execute([$i['id']]);$existing=$q->fetchColumn();if($existing){$db->commit();return $existing;}
 if($i['mail_status']==='sending')throw new InvalidArgumentException('Rechnungsversand zunächst klären.');
 $s=json_decode($i['snapshot'],true,512,JSON_THROW_ON_ERROR);$number=hp_invoice_number($db,(bool)$o['is_test']);$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
 $items=array_map(static function($x){$x['unit_cents']=-(int)$x['unit_cents'];$x['total_cents']=-(int)$x['total_cents'];return $x;},$s['items']);
 $doc=['quote_number'=>$number,'version'=>1,'request_id'=>$o['request_id'],'recipient_name'=>$s['billing_address'],'valid_until'=>$today,'total_cents'=>-(int)$i['total_cents'],'status'=>'sent','document_title'=>$o['is_test']?'TESTSTORNO':'STORNORECHNUNG','document_reference'=>'Storno zu '.$i['invoice_number'].' vom '.$i['issued_on'].' | Datum: '.$today.' | Leistungsdatum: '.$i['supply_on'],'document_footer'=>'Vollständige Aufhebung der genannten Rechnung.'];
 $pdf=hp_pdf($doc,$items,['name'=>$s['issuer_name'],'address'=>$s['issuer_address'].' | Steuernummer/USt-IdNr.: '.$s['tax_id'],'tax_note'=>$s['tax_note']]);
 $db->prepare('INSERT INTO hp_invoice_cancellations(invoice_id,cancellation_number,issued_on,reason,pdf_snapshot) VALUES (?,?,?,?,?)')->execute([$i['id'],$number,$today,$reason,$pdf]);
 $db->prepare("UPDATE hp_orders SET status='cancelled' WHERE id=?")->execute([$id]);$db->prepare("UPDATE requests SET status='Storniert' WHERE request_id=?")->execute([$o['request_id']]);$db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$o['request_id'],'Rechnung storniert: '.$number]);
 $db->commit();return $number;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function hp_extra_mail(PDO $db,array $config,int $id,string $kind):void{
 if($kind==='advance'){
 $q=$db->prepare("SELECT a.*,o.customer_email,o.is_test,o.status FROM hp_payment_requests a JOIN hp_orders o ON o.id=a.order_id WHERE o.id=?");$q->execute([$id]);$r=$q->fetch();if(!$r||$r['status']==='cancelled')throw new InvalidArgumentException('Zahlungsanforderung nicht verfügbar.');
 if(hp_payment_balance($db,$id)['remaining']!==(int)$r['amount_cents'])throw new InvalidArgumentException('Zahlungsstand geändert. Keine veraltete Anforderung senden.');
 $q=$db->prepare("UPDATE hp_payment_requests SET mail_status='sending' WHERE order_id=? AND mail_status IN ('pending','failed')");$q->execute([$id]);if(!$q->rowCount())return;
 $s=json_decode($r['snapshot'],true,512,JSON_THROW_ON_ERROR);$prefix=$r['is_test']?'[TEST] ':'';
 $body="Zahlungsanforderung (keine Rechnung) zum Auftrag ".$s['order_number']."\nOffener Betrag: ".number_format($r['amount_cents']/100,2,',','.')." EUR\nZahlungsbedingungen: ".$s['payment']."\nKontoinhaber: ".$s['bank_holder']."\nIBAN: ".$s['bank_iban']."\nBIC: ".$s['bank_bic']."\nPayPal: ".$s['paypal_email']."\nVerwendungszweck: ".$s['order_number'];
 $status='failed';try{hp_portal_mail($config,$r['customer_email'],$prefix.'Zahlungsanforderung '.$s['order_number'],$body);$status='sent';}catch(Throwable $e){error_log('HEROPRINT advance mail failed');}
 $db->prepare('UPDATE hp_payment_requests SET mail_status=? WHERE order_id=?')->execute([$status,$id]);if($status==='failed')hp_push_enqueue($db,'mail_failed','advance:'.$id.':'.bin2hex(random_bytes(8)),'/admin/processing.php?order='.$id);
 }elseif($kind==='cancellation'){
 $q=$db->prepare("SELECT c.*,o.customer_email,o.is_test,i.invoice_number FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id JOIN hp_orders o ON o.id=i.order_id WHERE o.id=?");$q->execute([$id]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('Storno fehlt.');
 $q=$db->prepare("UPDATE hp_invoice_cancellations SET mail_status='sending' WHERE id=? AND mail_status IN ('pending','failed')");$q->execute([$r['id']]);if(!$q->rowCount())return;
 $status='failed';try{hp_portal_mail($config,$r['customer_email'],($r['is_test']?'[TEST] ':'').'Stornorechnung '.$r['cancellation_number'],'Anbei die vollständige Stornorechnung zu '.$r['invoice_number'].'.',$r['pdf_snapshot'],$r['cancellation_number'].'.pdf');$status='sent';}catch(Throwable $e){error_log('HEROPRINT cancellation mail failed');}
 $db->prepare('UPDATE hp_invoice_cancellations SET mail_status=? WHERE id=?')->execute([$status,$r['id']]);if($status==='failed')hp_push_enqueue($db,'mail_failed','cancel:'.$id.':'.bin2hex(random_bytes(8)),'/admin/processing.php?order='.$id);
 }else throw new InvalidArgumentException('Mailtyp ungültig.');
}
