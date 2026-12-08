<?php
declare(strict_types=1);
function hp_payment_balance(PDO $db,int $id):array{
 $q=$db->prepare('SELECT o.total_cents,COALESCE((SELECT SUM(p.amount_cents) FROM hp_payments p WHERE p.order_id=o.id),0) paid FROM hp_orders o WHERE o.id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('Auftrag fehlt.');
 $total=(int)$r['total_cents'];$paid=(int)$r['paid'];return ['total'=>$total,'paid'=>$paid,'remaining'=>$total-$paid,'status'=>$paid>$total?'overpaid':($paid===$total?'paid':($paid>0?'partial':'open'))];
}
function hp_payment_book(PDO $db,int $id,int $amount,string $method,string $reference,string $date):array{
 if($amount===0||abs($amount)>999999999||!in_array($method,['bank','paypal','cash','other'],true)||strlen($reference)>255)throw new InvalidArgumentException('Zahlung ungültig.');
 $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Berlin'));if(!$d||$d->format('Y-m-d')!==$date||$date>(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Buchungsdatum ungültig.');
 $db->beginTransaction();try{
 $q=$db->prepare('SELECT * FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$id]);$o=$q->fetch();if(!$o)throw new InvalidArgumentException('Auftrag fehlt.');
 $before=hp_payment_balance($db,$id);
 if($before['paid']+$amount<0)throw new InvalidArgumentException('Rückzahlung übersteigt Zahlungseingang.');
 $db->prepare('INSERT INTO hp_payments(order_id,amount_cents,method,reference,booked_on) VALUES (?,?,?,?,?)')->execute([$id,$amount,$method,$reference,$date]);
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
