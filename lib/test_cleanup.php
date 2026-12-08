<?php
declare(strict_types=1);
// Only explicitly classified test orders and test portal quotes are eligible.
// Request records and unclassified quote versions are deliberately retained.
function hp_cleanup_plan(PDO $db):array{
 $orders=$db->query("SELECT id,order_number,request_id,quote_id FROM hp_orders WHERE is_test=1 ORDER BY id")->fetchAll();
 $quotes=$db->query("SELECT q.id,q.quote_number,q.version,q.request_id FROM hp_quotes q JOIN hp_customer_tokens t ON t.quote_id=q.id LEFT JOIN hp_orders o ON o.quote_id=q.id WHERE JSON_UNQUOTE(JSON_EXTRACT(t.contract_snapshot,'$.test_mode'))='true' AND (o.id IS NULL OR o.is_test=1) ORDER BY q.id")->fetchAll();
 $ids=array_unique(array_merge(array_column($quotes,'id'),array_column($orders,'quote_id')));
 $blocked=[];
 foreach($ids as $id){
  $q=$db->prepare("SELECT COUNT(*) FROM hp_quotes WHERE parent_id=? AND id NOT IN (SELECT quote_id FROM hp_customer_tokens WHERE JSON_UNQUOTE(JSON_EXTRACT(contract_snapshot,'$.test_mode'))='true')");$q->execute([$id]);if((int)$q->fetchColumn())$blocked[]=(int)$id;
 }
 return ['orders'=>$orders,'quotes'=>$quotes,'quote_ids'=>array_values(array_map('intval',$ids)),'blocked'=>$blocked];
}
function hp_cleanup_counts(PDO $db,array $plan):array{
 $counts=['orders'=>count($plan['orders']),'quotes'=>count($plan['quote_ids'])];
 foreach(['hp_payments','hp_shipments','hp_invoices','hp_payment_requests','hp_order_access'] as $table){
 $n=0;$q=$db->prepare("SELECT COUNT(*) FROM $table WHERE order_id=?");foreach($plan['orders'] as $o){$q->execute([$o['id']]);$n+=(int)$q->fetchColumn();}$counts[$table]=$n;
 }
 $n=0;$q=$db->prepare('SELECT COUNT(*) FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id WHERE i.order_id=?');foreach($plan['orders'] as $o){$q->execute([$o['id']]);$n+=(int)$q->fetchColumn();}$counts['hp_invoice_cancellations']=$n;
 foreach(['hp_quote_items','hp_quote_mail_attempts','hp_portal_terms','hp_customer_tokens','hp_quote_decisions'] as $table){$n=0;$column=$table==='hp_quote_items'||$table==='hp_quote_mail_attempts'||$table==='hp_portal_terms'||$table==='hp_customer_tokens'||$table==='hp_quote_decisions'?'quote_id':'id';$q=$db->prepare("SELECT COUNT(*) FROM $table WHERE $column=?");foreach($plan['quote_ids'] as $id){$q->execute([$id]);$n+=(int)$q->fetchColumn();}$counts[$table]=$n;}
 return $counts;
}
function hp_cleanup_fingerprint(array $plan,array $counts):string{return hash('sha256',json_encode([$plan,$counts],JSON_THROW_ON_ERROR));}
function hp_cleanup_execute(PDO $db,string $fingerprint):array{
 $db->beginTransaction();try{
 // Require the portal disabled, and lock settings and all affected request/quote/order rows.
 $q=$db->query("SELECT setting_value FROM hp_settings WHERE setting_key='portal_enabled' FOR UPDATE");if($q->fetchColumn()!=='0')throw new InvalidArgumentException('Kundenportal vor der Bereinigung deaktivieren.');
 $plan=hp_cleanup_plan($db);
 $requests=array_unique(array_merge(array_column($plan['orders'],'request_id'),array_column($plan['quotes'],'request_id')));sort($requests);
 foreach($requests as $rid){$q=$db->prepare('SELECT request_id FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$rid]);$q->fetchColumn();$q=$db->prepare('SELECT id FROM hp_quotes WHERE request_id=? FOR UPDATE');$q->execute([$rid]);$q->fetchAll();$q=$db->prepare('SELECT id FROM hp_orders WHERE request_id=? FOR UPDATE');$q->execute([$rid]);$q->fetchAll();}
 $plan=hp_cleanup_plan($db);$counts=hp_cleanup_counts($db,$plan);
 if(!hash_equals(hp_cleanup_fingerprint($plan,$counts),$fingerprint))throw new InvalidArgumentException('Daten geändert. Bitte Vorschau neu laden.');
 if($plan['blocked'])throw new InvalidArgumentException('Testangebot hat nicht eindeutig als Test markierte Folgeversion. Keine Löschung durchgeführt.');
 // A test invoice must have its explicit test number, including cancellation.
 foreach($plan['orders'] as $o){
 $id=(int)$o['id'];$q=$db->prepare("SELECT COUNT(*) FROM hp_invoices i LEFT JOIN hp_invoice_cancellations c ON c.invoice_id=i.id WHERE i.order_id=? AND (i.invoice_number NOT LIKE 'TEST-RE-%' OR (c.id IS NOT NULL AND c.cancellation_number NOT LIKE 'TEST-RE-%') OR i.mail_status='sending' OR c.mail_status='sending')");$q->execute([$id]);if((int)$q->fetchColumn())throw new InvalidArgumentException('Nicht eindeutig als Test gekennzeichnete Rechnung oder laufender Versand.');
 $q=$db->prepare("SELECT COUNT(*) FROM hp_orders WHERE id=? AND (is_test<>1 OR internal_mail='sending' OR customer_mail='sending')");$q->execute([$id]);if((int)$q->fetchColumn())throw new InvalidArgumentException('Auftrag nicht löschbar.');
 foreach(['hp_payments'=>'notification_status','hp_shipments'=>'notification_status','hp_payment_requests'=>'mail_status'] as $table=>$col){$q=$db->prepare("SELECT COUNT(*) FROM $table WHERE order_id=? AND $col='sending'");$q->execute([$id]);if((int)$q->fetchColumn())throw new InvalidArgumentException('Laufender Mailversand.');}
 $db->prepare('DELETE c FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id WHERE i.order_id=?')->execute([$id]);
 foreach(['hp_payments','hp_shipments','hp_invoices','hp_payment_requests','hp_order_access'] as $table)$db->prepare("DELETE FROM $table WHERE order_id=?")->execute([$id]);
 $q=$db->prepare('DELETE FROM hp_orders WHERE id=? AND is_test=1');$q->execute([$id]);if($q->rowCount()!==1)throw new RuntimeException('Order changed');
 }
 // Delete descendants first without modifying retained quotes.
 $remaining=$plan['quote_ids'];
 while($remaining){$progress=false;foreach($remaining as $index=>$id){
 $q=$db->prepare('SELECT COUNT(*) FROM hp_quotes WHERE parent_id=?');$q->execute([$id]);if((int)$q->fetchColumn())continue;
 $q=$db->prepare("SELECT COUNT(*) FROM hp_quote_mail_attempts WHERE quote_id=? AND status='pending'");$q->execute([$id]);if((int)$q->fetchColumn())throw new InvalidArgumentException('Unklarer Angebotsversand.');
 foreach(['hp_quote_items','hp_quote_mail_attempts','hp_portal_terms','hp_customer_tokens','hp_quote_decisions'] as $table)$db->prepare("DELETE FROM $table WHERE quote_id=?")->execute([$id]);
 $db->prepare('DELETE FROM hp_quotes WHERE id=?')->execute([$id]);unset($remaining[$index]);$progress=true;
 }if(!$progress)throw new InvalidArgumentException('Verknüpfte Angebotsversionen verhindern Löschung.');}
 foreach($requests as $rid){
 $q=$db->prepare('SELECT COUNT(*) FROM hp_quotes WHERE request_id=?');$q->execute([$rid]);$hasQuotes=(int)$q->fetchColumn()>0;
 $q=$db->prepare('SELECT COUNT(*) FROM hp_orders WHERE request_id=?');$q->execute([$rid]);if(!(int)$q->fetchColumn()&&!$hasQuotes){
 // Preserve original request and history, but archive the now-empty test workflow.
 $db->prepare("UPDATE requests SET archived=1 WHERE request_id=?")->execute([$rid]);
 }
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$rid,'Testdatenbereinigung: eindeutig markierte Testvorgänge entfernt']);
 }
 $db->commit();return $counts;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
