<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
function hp_payment_balance(PDO $db,int $id):array{
 $q=$db->prepare('SELECT o.total_cents,COALESCE((SELECT SUM(p.amount_cents) FROM hp_payments p WHERE p.order_id=o.id),0) paid FROM hp_orders o WHERE o.id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('Auftrag fehlt.');
 $total=(int)$r['total_cents'];$paid=(int)$r['paid'];return ['total'=>$total,'paid'=>$paid,'remaining'=>$total-$paid,'status'=>$paid>$total?'overpaid':($paid===$total?'paid':($paid>0?'partial':'open'))];
}
function hp_payment_book(PDO $db,int $id,int $amount,string $method,string $reference,string $date,?string $key=null):array{
 if($amount===0||abs($amount)>999999999||!in_array($method,['bank','paypal','cash','other'],true)||strlen($reference)>255)throw new InvalidArgumentException('Zahlung ungültig.');
 $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Berlin'));if(!$d||$d->format('Y-m-d')!==$date||$date>(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Buchungsdatum ungültig.');
 $db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o)throw new InvalidArgumentException('Auftrag fehlt.');
 if($key!==null){if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new InvalidArgumentException('Buchungsschlüssel ungültig.');$q=$db->prepare('SELECT id FROM hp_payments WHERE booking_key=? AND order_id=?');$q->execute([$key,$id]);if($q->fetchColumn()){$result=hp_payment_balance($db,$id);$db->commit();return $result;}}
 $before=hp_payment_balance($db,$id);
 if($before['paid']+$amount<0)throw new InvalidArgumentException('Rückzahlung übersteigt Zahlungseingang.');
 $db->prepare('INSERT INTO hp_payments(order_id,amount_cents,method,reference,booked_on,booking_key) VALUES (?,?,?,?,?,?)')->execute([$id,$amount,$method,$reference,$date,$key]);
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$o['request_id'],($amount>0?'Zahlung':'Rückzahlung').' '.number_format(abs($amount)/100,2,',','.').' EUR']);
 $after=hp_payment_balance($db,$id);$db->commit();return $after;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function hp_tracking_url(string $carrier,string $code):string{
 if(!preg_match('/^[A-Za-z0-9 -]{1,100}$/D',$code))throw new InvalidArgumentException('Sendungsnummer ungültig.');
 $c=rawurlencode($code);
 return match($carrier){
 'DHL'=>'https://www.dhl.de/de/privatkunden/dhl-sendungsverfolgung.html?piececode='.$c,
 'UPS'=>'https://www.ups.com/track?tracknum='.$c,
 default=>throw new InvalidArgumentException('Paketdienst ungültig.')
 };
}
function hp_invoice_number(PDO $db,bool $test):string{
 if(!$db->inTransaction())throw new LogicException('Transaction required');
 $year=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y');
 $db->prepare('INSERT INTO hp_invoice_sequences(invoice_year,is_test,last_number) VALUES (?,?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1')->execute([$year,(int)$test]);
 $q=$db->prepare('SELECT last_number FROM hp_invoice_sequences WHERE invoice_year=? AND is_test=? FOR UPDATE');$q->execute([$year,(int)$test]);return sprintf('%sRE-%04d-%04d',$test?'TEST-':'',$year,(int)$q->fetchColumn());
}

function hp_invoice_create(PDO $db,int $id,string $supply,array $settings):array{
 $today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');$date=DateTimeImmutable::createFromFormat('!Y-m-d',$supply);
 if(!$date||$date->format('Y-m-d')!==$supply||$supply>$today)throw new InvalidArgumentException('Tatsächliches Leistungsdatum erforderlich. Keine Vorausrechnung als Schlussrechnung.');
 $db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o||$o['status']==='cancelled')throw new InvalidArgumentException('Auftrag nicht abrechenbar.');
 $q=$db->prepare('SELECT id,invoice_number FROM hp_invoices WHERE order_id=?');$q->execute([$id]);$existing=$q->fetch();if($existing){$db->commit();return $existing;}
 if(!$o['is_test']&&(($settings['invoice_live_enabled']??'0')!=='1'||empty($settings['invoice_tax_id'])))throw new InvalidArgumentException('Rechnungsfreigabe und Steuernummer fehlen.');
 $c=json_decode($o['contract_snapshot'],true,512,JSON_THROW_ON_ERROR);
 if(empty($c['issuer_name'])||empty($c['issuer_address'])||empty($c['tax_note'])||empty($c['items']))throw new InvalidArgumentException('Rechnungsdaten unvollständig.');
 $address=hp_address_text(json_decode($o['billing_address'],true,512,JSON_THROW_ON_ERROR));
 $number=hp_invoice_number($db,(bool)$o['is_test']);
 $snapshot=['order_number'=>$o['order_number'],'invoice_number'=>$number,'issued_on'=>$today,'supply_on'=>$supply,'issuer_name'=>$c['issuer_name'],'issuer_address'=>$c['issuer_address'],'tax_id'=>$o['is_test']?'TEST':$settings['invoice_tax_id'],'tax_note'=>$c['tax_note'],'billing_address'=>$address,'items'=>$c['items'],'total_cents'=>(int)$o['total_cents'],'is_test'=>(bool)$o['is_test']];
 $q=['quote_number'=>$number,'version'=>1,'request_id'=>$o['request_id'],'recipient_name'=>$address,'valid_until'=>$today,'total_cents'=>$o['total_cents'],'status'=>'sent','document_title'=>$o['is_test']?'TESTRECHNUNG':'RECHNUNG','document_reference'=>'Auftrag: '.$o['order_number'].' | Rechnungsdatum: '.$today.' | Leistungsdatum: '.$supply,'document_footer'=>'Rückfragen bitte mit Rechnungsnummer.'];
 $pdf=hp_pdf($q,$c['items'],['name'=>$c['issuer_name'],'address'=>$c['issuer_address'].' | Steuer-ID: '.$snapshot['tax_id'],'tax_note'=>$c['tax_note']]);
 $db->prepare('INSERT INTO hp_invoices(order_id,invoice_number,issued_on,supply_on,total_cents,snapshot,pdf_snapshot) VALUES (?,?,?,?,?,?,?)')->execute([$id,$number,$today,$supply,$o['total_cents'],json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$pdf]);$iid=(int)$db->lastInsertId();
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$o['request_id'],'Rechnung erstellt: '.$number]);$db->commit();return ['id'=>$iid,'invoice_number'=>$number];
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function hp_shipment_book(PDO $db,int $id,string $carrier,string $code):void{
 hp_tracking_url($carrier,$code);$db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o||in_array($o['status'],['cancelled','completed'],true))throw new InvalidArgumentException('Auftrag nicht versandfähig.');
 $q=$db->prepare('SELECT carrier,tracking_number FROM hp_shipments WHERE order_id=?');$q->execute([$id]);$old=$q->fetch();
 if($old){if($old['carrier']!==$carrier||$old['tracking_number']!==$code)throw new InvalidArgumentException('Versand bereits dokumentiert. Korrektur separat erforderlich.');$db->commit();return;}
 $db->prepare('INSERT INTO hp_shipments(order_id,carrier,tracking_number,shipped_at) VALUES (?,?,?,UTC_TIMESTAMP())')->execute([$id,$carrier,$code]);
 $db->prepare("UPDATE hp_orders SET status='shipped' WHERE id=?")->execute([$id]);$db->prepare("UPDATE requests SET status='Versendet' WHERE request_id=?")->execute([$o['request_id']]);$db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$o['request_id'],'Versand: '.$carrier.' '.$code]);$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function hp_processing_mail(PDO $db,array $config,int $id,string $kind):void{
 $spec=match($kind){'invoice'=>['hp_invoices','mail_status','order_id'],'shipment'=>['hp_shipments','notification_status','order_id'],'payment'=>['hp_payments','notification_status','id'],default=>throw new InvalidArgumentException('Mailtyp ungültig.')};
 [$table,$col,$key]=$spec;if($kind==='invoice'){$db->beginTransaction();try{$q=$db->prepare('SELECT id FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$q=$db->prepare('SELECT 1 FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id WHERE i.order_id=?');$q->execute([$id]);if($q->fetchColumn())throw new InvalidArgumentException('Rechnung storniert.');$q=$db->prepare("UPDATE hp_invoices SET mail_status='sending' WHERE order_id=? AND mail_status IN ('pending','failed')");$q->execute([$id]);$claimed=$q->rowCount();$db->commit();if(!$claimed)return;}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}}else{$q=$db->prepare("UPDATE $table SET $col='sending' WHERE $key=? AND $col IN ('pending','failed')");$q->execute([$id]);if(!$q->rowCount())return;}
 $q=$db->prepare("SELECT x.*,o.customer_email,o.order_number,o.is_test FROM $table x JOIN hp_orders o ON o.id=x.order_id WHERE x.$key=?");$q->execute([$id]);$r=$q->fetch();$status='failed';
 try{
 $prefix=$r['is_test']?'[TEST] ':'';
 if($kind==='invoice')hp_portal_mail($config,$r['customer_email'],$prefix.'Rechnung '.$r['invoice_number'],'Anbei deine Rechnung zum Auftrag '.$r['order_number'].'.',$r['pdf_snapshot'],$r['invoice_number'].'.pdf');
 elseif($kind==='shipment')hp_portal_mail($config,$r['customer_email'],$prefix.'Versand '.$r['order_number'],"Dein Auftrag wurde versendet.\n".$r['carrier']." · ".$r['tracking_number']."\n".hp_tracking_url($r['carrier'],$r['tracking_number']));
 else hp_portal_mail($config,$r['customer_email'],$prefix.'Zahlungsinformation '.$r['order_number'],($r['amount_cents']>0?'Zahlungseingang: ':'Rückzahlung: ').number_format(abs($r['amount_cents'])/100,2,',','.').' EUR');
 $status='sent';
 }catch(Throwable $e){error_log('HEROPRINT processing mail: '.get_class($e));}
 $db->prepare("UPDATE $table SET $col=? WHERE $key=?")->execute([$status,$id]);
 if($status==='failed')hp_push_enqueue($db,'mail_failed','processing:'.$kind.':'.$id.':'.bin2hex(random_bytes(8)),'/admin/processing.php?order='.(int)$r['order_id']);
}

function hp_order_access_issue(PDO $db,int $id):string{
 $token=bin2hex(random_bytes(32));
 $db->prepare('INSERT INTO hp_order_access(order_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 90 DAY)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at)')->execute([$id,hash('sha256',$token)]);
 return 'https://www.heroprint.de/angebot/index.php?view=order&token='.$token;
}
function hp_order_access_load(PDO $db,string $token):array{
 if(!preg_match('/^[a-f0-9]{64}$/D',$token))throw new InvalidArgumentException('Ungültiger Link.');
 $q=$db->prepare('SELECT o.id,o.order_number,o.status,o.total_cents,o.is_test FROM hp_order_access a JOIN hp_orders o ON o.id=a.order_id WHERE a.token_hash=? AND a.expires_at>=UTC_TIMESTAMP()');$q->execute([hash('sha256',$token)]);$o=$q->fetch();if(!$o)throw new InvalidArgumentException('Link abgelaufen.');return $o;
}

/** A confirmation page may reuse its original link, never rotate or regenerate it. */
function hp_order_confirmation_link(PDO $db,mixed $url,string $number):?string{
 if(!is_string($url)||!preg_match('~^https://www\\.heroprint\\.de/angebot/index\\.php\\?view=order&token=([a-f0-9]{64})$~D',$url,$m))return null;
 try{$o=hp_order_access_load($db,$m[1]);return $o['order_number']===$number?$url:null;}catch(InvalidArgumentException $e){return null;}
}
