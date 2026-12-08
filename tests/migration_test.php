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
