<?php
declare(strict_types=1);
require __DIR__.'/../lib/database.php';
require __DIR__.'/../lib/quote_pdf.php';
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "OK: $label\n";}
$db=hp_db(['db_host'=>'127.0.0.1','db_port'=>3306,'db_name'=>'hp_test','db_user'=>'hp_test','db_password'=>'hp_test']);
$id=hp_store($db,'Test Müller','test@example.invalid','','Migrationstest');
foreach(['001_quote_management.sql','002_quote_delivery.sql','003_customers_calculation.sql'] as $name){
 $sql=file_get_contents(__DIR__.'/../install/'.$name);
 foreach(explode(';',$sql) as $statement){$statement=trim($statement);if($statement!=='')$db->exec($statement);}
}
$q=$db->prepare('SELECT name FROM requests WHERE request_id=?');$q->execute([$id]);verify($q->fetchColumn()==='Test Müller','Existing request preserved');
$db->prepare("INSERT INTO hp_quotes(request_id,quote_number,recipient_name,recipient_email,valid_until) VALUES (?,'ANG-TEST-1','Test Müller','test@example.invalid','2099-12-31')")->execute([$id]);$qid=(int)$db->lastInsertId();
$q=$db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,unit_cents,total_cents) VALUES (?,?,?,?,?)');
$q->execute([$qid,'PETG',3,920,2760]);$q->execute([$qid,'CAD',1,1000,1000]);$q->execute([$qid,'Rabatt',1,-100,-100]);
$q=$db->prepare('SELECT SUM(total_cents) FROM hp_quote_items WHERE quote_id=?');$q->execute([$qid]);verify((int)$q->fetchColumn()===3660,'Signed discounts and totals');
$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=?');$q->execute([$qid]);$quote=$q->fetch();$quote['total_cents']=3660;$quote['finalizing']=true;
$q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);
$pdf=hp_pdf($quote,$q->fetchAll(),['name'=>'Test','address'=>'Teststraße 1','tax_note'=>'Test']);
$db->prepare("UPDATE hp_quotes SET pdf_snapshot=?,status='sent',total_cents=3660 WHERE id=?")->execute([$pdf,$qid]);
$q=$db->prepare('SELECT pdf_snapshot FROM hp_quotes WHERE id=?');$q->execute([$qid]);verify($q->fetchColumn()===$pdf,'Binary PDF round trip');
try{$db->prepare('DELETE FROM requests WHERE request_id=?')->execute([$id]);throw new RuntimeException('Unexpected deletion');}catch(PDOException $e){verify($e->getCode()==='23000','Linked request protected');}

require __DIR__.'/../lib/customer_portal.php';
foreach(explode(';',file_get_contents(__DIR__.'/../install/004_customer_portal.sql')) as $statement){if(trim($statement)!=='')$db->exec($statement);}
$db->exec("UPDATE hp_settings SET setting_value='1' WHERE setting_key='portal_enabled'");
foreach(['issuer_name'=>'Test HEROPRINT','issuer_address'=>'Teststraße 1','portal_privacy_url'=>'https://example.invalid/privacy','portal_legal_url'=>'https://example.invalid/legal','portal_test_email'=>'test@example.invalid'] as $k=>$v)$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);
$db->prepare("UPDATE hp_quotes SET delivery_status='sent' WHERE id=?")->execute([$qid]);
$db->prepare("INSERT INTO hp_portal_terms(quote_id,delivery,payment,withdrawal) VALUES (?,'Versand inklusive, 5 Tage','Vorkasse','Testbedingungen – nicht für echte Kunden')")->execute([$qid]);
$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=?');$q->execute([$qid]);$quote=$q->fetch();
$db->beginTransaction();$oldToken=hp_portal_issue_locked($db,$quote,hp_portal_settings($db));$db->commit();
$db->beginTransaction();$token=hp_portal_issue_locked($db,$quote,hp_portal_settings($db));$db->commit();
try{hp_portal_load($db,$oldToken);throw new RuntimeException('Revoked token accepted');}catch(InvalidArgumentException $e){verify(true,'Old token invalidated');}
verify(hp_portal_load($db,$token)['decision']===null,'GET-like load does not accept');
$a=['first_name'=>'Max','last_name'=>'Müller','street'=>'Musterstraße','house_number'=>'12a','postal_code'=>'58239','city'=>'Schwerte'];
$b=array_replace($a,['city'=>'Dortmund','postal_code'=>'44135']);
try{hp_portal_decide($db,$token,'accepted',[],$b);throw new RuntimeException('Invalid address accepted');}catch(InvalidArgumentException $e){verify(true,'Invalid address rejected');}
$r=hp_portal_decide($db,$token,'accepted',$a,$b,'Test');verify($r['created']&&str_starts_with($r['order_number'],'AUF-'),'Order created');
$r2=hp_portal_decide($db,$token,'accepted',$a,$b);verify(!$r2['created']&&$r2['order_number']===$r['order_number'],'Duplicate acceptance idempotent');
$q=$db->prepare('SELECT * FROM hp_orders WHERE quote_id=?');$q->execute([$qid]);$o=$q->fetch();verify(json_decode($o['billing_address'],true)['city']==='Dortmund','Separate billing address stored');verify((int)$o['total_cents']===3660,'Accepted total immutable');verify((int)$o['is_test']===1,'Test order isolated from live metrics');
$q=$db->prepare('SELECT status FROM requests WHERE request_id=?');$q->execute([$id]);verify($q->fetchColumn()==='Angebot angenommen','Request updated');
$db->prepare("UPDATE hp_customer_tokens SET expires_at='2000-01-01 00:00:00' WHERE quote_id=?")->execute([$qid]);try{hp_portal_load($db,$token);throw new RuntimeException('Expired token accepted');}catch(InvalidArgumentException $e){verify(true,'Expired link rejected');}

require __DIR__.'/../lib/order_processing.php';require __DIR__.'/../lib/order_mail.php';
foreach(explode(';',file_get_contents(__DIR__.'/../install/005_order_processing.sql')) as $statement){if(trim($statement)!=='')$db->exec($statement);}
$oid=(int)$o['id'];$today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');$key=bin2hex(random_bytes(32));
verify(hp_payment_book($db,$oid,1000,'paypal','test',$today,$key)['remaining']===2660,'Partial payment');
verify(hp_payment_book($db,$oid,1000,'paypal','test',$today,$key)['paid']===1000,'Duplicate payment ignored');
verify(hp_payment_book($db,$oid,2660,'bank','test',$today)['status']==='paid','Fully paid');
verify(hp_payment_book($db,$oid,-100,'bank','test refund',$today)['remaining']===100,'Refund');
try{hp_payment_book($db,$oid,-99999,'bank','invalid',$today);throw new RuntimeException('Invalid refund accepted');}catch(InvalidArgumentException $e){verify(true,'Excess refund rejected');}
$invoice=hp_invoice_create($db,$oid,$today,hp_portal_settings($db));verify(str_starts_with($invoice['invoice_number'],'TEST-RE-'),'Separate test invoice number');
verify(hp_invoice_create($db,$oid,$today,hp_portal_settings($db))['invoice_number']===$invoice['invoice_number'],'Invoice idempotency');
$q=$db->prepare('SELECT pdf_snapshot FROM hp_invoices WHERE order_id=?');$q->execute([$oid]);verify(str_contains($q->fetchColumn(),'TESTRECHNUNG'),'Invoice PDF title');
hp_shipment_book($db,$oid,'DHL','123456789');hp_shipment_book($db,$oid,'DHL','123456789');
$q=$db->prepare('SELECT status FROM hp_orders WHERE id=?');$q->execute([$oid]);verify($q->fetchColumn()==='shipped','Shipment updates order');
$url=hp_order_access_issue($db,$oid);parse_str(parse_url($url,PHP_URL_QUERY),$args);verify((int)hp_order_access_load($db,$args['token'])['id']===$oid,'Order link');
hp_order_access_issue($db,$oid);try{hp_order_access_load($db,$args['token']);throw new RuntimeException('Old order token accepted');}catch(InvalidArgumentException $e){verify(true,'Order token rotated');}

require __DIR__.'/../lib/inbound_mail.php';foreach(explode(';',file_get_contents(__DIR__.'/../install/006_inbound_mail.sql')) as $statement){if(trim($statement)!=='')$db->exec($statement);}
verify(hp_inbound_match($db,'Re: ['.$id.']','test@example.invalid')===$id,'Inbound routing');verify(hp_inbound_match($db,$id,'other@example.invalid')===null,'Unknown sender not assigned');

require __DIR__.'/../lib/billing_extra.php';foreach(explode(';',file_get_contents(__DIR__.'/../install/007_billing_extra.sql')) as $statement){if(trim($statement)!=='')$db->exec($statement);}
$cn=hp_cancel_invoice($db,$oid,'Teststorno');verify($cn!==$invoice['invoice_number'],'Cancellation has own number');verify(hp_cancel_invoice($db,$oid,'Teststorno')===$cn,'Cancellation idempotent');$q=$db->prepare('SELECT pdf_snapshot FROM hp_invoice_cancellations WHERE cancellation_number=?');$q->execute([$cn]);verify(str_contains($q->fetchColumn(),'TESTSTORNO'),'Cancellation PDF');

$actions=hp_quote_mail_actions(hp_portal_url(str_repeat('a',64)));$html=hp_mail_action_html($actions);
verify(str_contains($html,'Angebot annehmen')&&str_contains($html,'Angebot ablehnen'),'Both offer actions present');
verify(str_contains($html,'&amp;intent=decline'),'Decline URL escaped');
verify(str_contains(hp_mail_action_text($actions),'intent=decline'),'Plain text decline link');
verify(str_contains($url,'/angebot/index.php?view=order&token='),'Order URL uses existing portal entry');
verify(is_file(__DIR__.'/../lib/order_status_page.php'),'Order status handler present');

$handler=file_get_contents(__DIR__.'/../lib/order_status_page.php');verify(!preg_match('/function\\s+(h|money)\\s*\\(/',$handler),'Order status helpers do not collide with quote portal');

$confirmationUrl=hp_order_access_issue($db,$oid);$orderNumber=$o['order_number'];verify(hp_order_confirmation_link($db,$confirmationUrl,$orderNumber)===$confirmationUrl,'Confirmation reuses email status link');verify(hp_order_confirmation_link($db,$confirmationUrl,'AUF-WRONG')===null,'Confirmation rejects mismatched order');verify(hp_order_confirmation_link($db,'https://example.invalid/',$orderNumber)===null,'Confirmation rejects external URL');hp_order_access_issue($db,$oid);verify(hp_order_confirmation_link($db,$confirmationUrl,$orderNumber)===null,'Confirmation does not revive rotated link');

require __DIR__.'/../lib/reporting.php';
$range=hp_report_range($today,$today);$testReport=hp_report($db,$range,true);$liveReport=hp_report($db,$range,false);
verify($testReport['totals']['received']===3660,'Reporting received payments');
verify($testReport['totals']['refunded']===100,'Reporting refunds');
verify($testReport['totals']['net']===3560,'Reporting net cash');
verify($testReport['totals']['invoice_net']===0,'Reporting invoice cancellation offsets');
verify($testReport['totals']['orders']===0,'Cancelled orders excluded from order volume');
verify($testReport['cancelled_paid']===3560,'Cancelled order payments visible');
verify($testReport['accepted']===1,'Test acceptance counted');
verify($liveReport['totals']['received']===0&&$liveReport['accepted']===0,'Test data excluded from live reporting');
verify(hp_report_range('2026-03-29','2026-03-29')['start_utc']==='2026-03-28 23:00:00','Berlin DST start boundary');
verify(hp_report_range('2026-03-29','2026-03-29')['end_utc']==='2026-03-29 22:00:00','Berlin DST end boundary');
verify(hp_report_previous_range(hp_report_range('2024-02-29','2024-02-29'))['from']==='2023-02-28','Leap day comparison');
verify(hp_report_csv_cell('=SUM(1,2)')==="'=SUM(1,2)",'CSV formula protection');
verify(hp_report_decimal(-100)==='-1,00','Negative numeric CSV value');
try{hp_report_range('2026-02-30','2026-03-01');throw new RuntimeException('Invalid report date accepted');}catch(InvalidArgumentException $e){verify(true,'Invalid report date rejected');}
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');$db->beginTransaction();hp_report($db,$range,true);$db->commit();verify(!$db->inTransaction(),'Read-only report transaction');

require __DIR__.'/../lib/test_cleanup.php';
$plan=hp_cleanup_plan($db);$counts=hp_cleanup_counts($db,$plan);verify($counts['orders']===1&&$counts['hp_invoices']===1,'Test cleanup preview');
try{hp_cleanup_execute($db,hp_cleanup_fingerprint($plan,$counts));throw new RuntimeException('Active portal cleanup allowed');}catch(InvalidArgumentException $e){verify(true,'Active portal blocks cleanup');}
$db->exec("UPDATE hp_settings SET setting_value='0' WHERE setting_key='portal_enabled'");
try{hp_cleanup_execute($db,str_repeat('0',64));throw new RuntimeException('Stale preview accepted');}catch(InvalidArgumentException $e){verify(true,'Stale cleanup preview rejected');}
hp_cleanup_execute($db,hp_cleanup_fingerprint($plan,$counts));verify((int)$db->query('SELECT COUNT(*) FROM hp_orders WHERE is_test=1')->fetchColumn()===0,'Test orders removed');verify((int)$db->query('SELECT COUNT(*) FROM hp_invoice_cancellations')->fetchColumn()===0,'Test cancellations removed');$q=$db->prepare('SELECT archived FROM requests WHERE request_id=?');$q->execute([$id]);verify($q->fetchColumn()!==false,'Original request retained');verify((int)$db->query('SELECT COUNT(*) FROM hp_invoice_sequences')->fetchColumn()>0,'Invoice sequence retained');
