<?php
declare(strict_types=1);
try{
require __DIR__.'/bootstrap.php';
require dirname(__DIR__).'/lib/quote_pdf.php';
require dirname(__DIR__).'/lib/customer_portal.php';
require_once dirname(__DIR__).'/lib/order_mail.php';
$settings=$db->query('SELECT setting_key,setting_value FROM hp_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$materials=$db->query('SELECT * FROM hp_materials ORDER BY name')->fetchAll();
$view=g('view');$request=g('request');$qid=(int)g('quote');$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf();$action=p('action');$request=p('request');$qid=(int)p('quote');
 if($action==='customer_save'){
  $email=p('customer_email');$name=p('customer_name');$company=p('company');$phone=p('phone');$notes=p('customer_notes');
  if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||$name===''||strlen($name)>480||strlen($company)>255||strlen($phone)>80||strlen($notes)>20000)throw new InvalidArgumentException('Kundendaten ungültig.');
  $q=$db->prepare('SELECT COUNT(*) FROM requests WHERE email=?');$q->execute([$email]);if(!(int)$q->fetchColumn())throw new InvalidArgumentException('Kunde nicht gefunden.');
  $db->prepare('INSERT INTO hp_customers(email,display_name,company,phone,notes) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),company=VALUES(company),phone=VALUES(phone),notes=VALUES(notes)')->execute([$email,$name,$company,$phone,$notes]);
  redirect('quotes.php?view=customers&customer='.rawurlencode($email));
 }
 if($action==='settings'){
  $db->beginTransaction();
  foreach(['material_cents_kg','print_cents_hour','cad_cents_hour'] as $k){$value=cents(p($k));$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$value,$k]);}
  foreach(['issuer_name','issuer_address','tax_note'] as $k){$v=p($k);if(strlen($v)>255)throw new InvalidArgumentException('Text zu lang.');$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);}
  $days=filter_var(p('valid_days'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);if(!$days)throw new InvalidArgumentException('Gültigkeit ungültig.');
  $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='valid_days'")->execute([$days]);$db->commit();redirect('quotes.php?view=settings');
 }
 if($action==='material'){
  $name=p('name');if($name===''||strlen($name)>100)throw new InvalidArgumentException('Materialname ungültig.');
  $db->prepare('INSERT INTO hp_materials(name,cents_kg) VALUES (?,?) ON DUPLICATE KEY UPDATE cents_kg=VALUES(cents_kg)')->execute([$name,cents(p('price'))]);redirect('quotes.php?view=settings');
 }
 if($action==='message'){
  $q=$db->prepare('SELECT email FROM requests WHERE request_id=? AND archived=0');$q->execute([$request]);$recipient=$q->fetchColumn();
  $subject=p('subject');$body=p('body');
  if(!$recipient||!filter_var($recipient,FILTER_VALIDATE_EMAIL)||$subject===''||strlen($subject)>150||preg_match('/[\r\n]/',$subject)||$body===''||strlen($body)>20000)throw new InvalidArgumentException('Nachricht ungültig.');
  $subject='['.$request.'] '.$subject;
  $db->prepare('INSERT INTO hp_messages(request_id,recipient,subject,body) VALUES (?,?,?,?)')->execute([$request,$recipient,$subject,$body]);$mid=(int)$db->lastInsertId();
  $status='failed';
  try {
   require_once dirname(__DIR__).'/vendor/phpmailer/src/Exception.php';
   require_once dirname(__DIR__).'/vendor/phpmailer/src/PHPMailer.php';
   require_once dirname(__DIR__).'/vendor/phpmailer/src/SMTP.php';
   $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
   $mail->isSMTP();$mail->Host='smtp.strato.de';$mail->Port=465;$mail->SMTPSecure='ssl';$mail->SMTPAuth=true;
   $mail->Username='anfrage@heroprint.de';$mail->Password=$config['smtp_password'];$mail->Timeout=12;$mail->CharSet='UTF-8';
   $mail->setFrom('anfrage@heroprint.de','HEROPRINT');$mail->addAddress($recipient);$mail->addReplyTo('anfrage@heroprint.de','HEROPRINT');
   $mail->Subject=$subject;$mail->isHTML(false);$mail->Body=$body."\n\nHEROPRINT · www.heroprint.de\nAnfrage: ".$request;
   $mail->send();$status='sent';
  }catch(Throwable $e){error_log('HEROPRINT outbound message failed: '.get_class($e));}
  $db->prepare('UPDATE hp_messages SET status=? WHERE id=?')->execute([$status,$mid]);if($status==='failed')hp_push_enqueue($db,'mail_failed','message:'.$mid,'/admin/quotes.php?view=messages&request='.rawurlencode($request));
  redirect('quotes.php?view=messages&request='.rawurlencode($request));
 }
 if(in_array($action,['send_quote','revise'],true)){
  $db->beginTransaction();$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=? FOR UPDATE');$q->execute([$qid]);$old=$q->fetch();if(!$old)throw new InvalidArgumentException('Angebot fehlt.');
  $q=$db->prepare('SELECT archived FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$old['request_id']]);if((int)$q->fetchColumn()!==0)throw new InvalidArgumentException('Archivierte Anfrage zuerst wiederherstellen.');
  $q=$db->prepare('SELECT 1 FROM hp_orders WHERE request_id=?');$q->execute([$old['request_id']]);if($q->fetchColumn())throw new InvalidArgumentException('Anfrage bereits beauftragt.');
  if($action==='revise'){
   if($old['status']!=='sent'||$old['delivery_status']==='pending')throw new InvalidArgumentException('Nur freigegebene Angebote mit geklärtem Versandstatus versionieren.');
   $until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+'.max(1,min(365,(int)$settings['valid_days'])).' days')->format('Y-m-d');
   $db->prepare('INSERT INTO hp_quotes(request_id,version,parent_id,recipient_name,recipient_email,valid_until,total_cents) VALUES (?,?,?,?,?,?,?)')->execute([$old['request_id'],$old['version']+1,$qid,$old['recipient_name'],$old['recipient_email'],$until,$old['total_cents']]);$new=(int)$db->lastInsertId();
   $db->prepare('UPDATE hp_quotes SET quote_number=? WHERE id=?')->execute([sprintf('ANG-%s-%04d',(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y'),$new),$new]);
   $db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) SELECT ?,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents FROM hp_quote_items WHERE quote_id=?')->execute([$new,$qid]);$db->commit();redirect('quotes.php?quote='.$new);
  }
  $q=$db->prepare('SELECT 1 FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$qid]);if($q->fetchColumn())throw new InvalidArgumentException('Angebot bereits entschieden.');
  if(!filter_var($old['recipient_email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Empfänger ungültig.');
  if($old['valid_until']<(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Angebot abgelaufen. Neue Version erstellen.');
  if($old['status']==='draft'){
   if(empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note']))throw new InvalidArgumentException('Bitte Absender und Steuerhinweis in Einstellungen hinterlegen.');
   $q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$lines=$q->fetchAll();if(count($lines)>100)throw new InvalidArgumentException('Maximal 100 Positionen pro Angebot.');if(!$lines)throw new InvalidArgumentException('Angebot ohne Positionen.');
   $old['finalizing']=true;$pdf=hp_pdf($old,$lines,['name'=>$settings['issuer_name'],'address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note']]);
   $db->prepare("UPDATE hp_quotes SET status='sent',pdf_snapshot=?,delivery_status='pending' WHERE id=?")->execute([$pdf,$qid]);
  }elseif($old['status']==='sent'&&$old['delivery_status']==='failed'&&$old['pdf_snapshot']){
   $pdf=$old['pdf_snapshot'];$db->prepare("UPDATE hp_quotes SET delivery_status='pending' WHERE id=?")->execute([$qid]);
  }else throw new InvalidArgumentException('Angebot bereits freigegeben oder Versandstatus unklar.');
  $settings=hp_portal_settings($db,true);$portalLink='';
  if(($settings['portal_enabled']??'0')==='1'&&hp_portal_recipient_allowed($settings,$old['recipient_email'])){$portalLink=hp_portal_url(hp_portal_issue_locked($db,$old,$settings));}
  else{
   if(p('pdf_only')!=='1')throw new InvalidArgumentException('Kein Angebotslink möglich: Kundenportal deaktiviert oder Empfänger nicht als Testadresse freigegeben. Bitte Portaleinstellungen prüfen oder PDF-Versand ausdrücklich wählen.');
   $db->prepare('UPDATE hp_customer_tokens SET revoked_at=UTC_TIMESTAMP() WHERE quote_id=?')->execute([$qid]);
  }
  $db->prepare('INSERT INTO hp_quote_mail_attempts(quote_id) VALUES (?)')->execute([$qid]);$attempt=(int)$db->lastInsertId();$db->commit();
  $status='failed';
  $subject='['.$old['request_id'].'] Angebot '.$old['quote_number'].' / V'.$old['version'];
  $body="Hallo ".$old['recipient_name'].",\n\nvielen Dank für deine Anfrage. Im Anhang findest du dein individuelles Angebot. Bitte antworte bei Rückfragen oder zur Annahme auf diese E-Mail und nenne die Angebotsnummer.\n\nViele Grüße\nHEROPRINT";
  if($portalLink!=='')$body="Hallo ".$old['recipient_name'].",\n\nvielen Dank für deine Anfrage. Im Anhang findest du dein individuelles Angebot. Über die folgenden Schaltflächen kannst du das Angebot annehmen oder ablehnen. Die Entscheidung bestätigst du auf der Angebotsseite.\n\nViele Grüße\nHEROPRINT";
  try{
   require_once dirname(__DIR__).'/vendor/phpmailer/src/Exception.php';require_once dirname(__DIR__).'/vendor/phpmailer/src/PHPMailer.php';require_once dirname(__DIR__).'/vendor/phpmailer/src/SMTP.php';
   $mail=new \PHPMailer\PHPMailer\PHPMailer(true);$mail->isSMTP();$mail->Host='smtp.strato.de';$mail->Port=465;$mail->SMTPSecure='ssl';$mail->SMTPAuth=true;$mail->Username='anfrage@heroprint.de';$mail->Password=$config['smtp_password'];$mail->Timeout=12;$mail->CharSet='UTF-8';
   $mail->setFrom('anfrage@heroprint.de','HEROPRINT');$mail->addAddress($old['recipient_email']);$mail->addReplyTo('anfrage@heroprint.de');$mail->Subject=$subject;$mail->isHTML(true);$actions=$portalLink!==''?hp_quote_mail_actions($portalLink):[];$mail->AltBody=$body.hp_mail_action_text($actions);$mail->Body='<div style="font-family:Arial,sans-serif;max-width:640px;margin:auto"><h1 style="background:#0b1019;color:#24c9ed;padding:24px">HEROPRINT</h1><h2>Dein individuelles Angebot</h2><p>'.nl2br(h($body)).'</p>'.hp_mail_action_html($actions).'</div>';$mail->addStringAttachment($pdf,$old['quote_number'].'-V'.$old['version'].'.pdf','base64','application/pdf');$mail->send();$status='sent';
  }catch(Throwable $e){error_log('HEROPRINT quote mail failed: '.get_class($e));}
  $db->beginTransaction();$db->prepare('UPDATE hp_quote_mail_attempts SET status=? WHERE id=?')->execute([$status,$attempt]);$db->prepare("UPDATE hp_quotes SET delivery_status=?,sent_at=IF(?='sent',CURRENT_TIMESTAMP,sent_at) WHERE id=?")->execute([$status,$status,$qid]);
  $db->prepare('INSERT INTO hp_messages(request_id,recipient,subject,body,status) VALUES (?,?,?,?,?)')->execute([$old['request_id'],$old['recipient_email'],$subject,$portalLink!==''?$body."\n[Persönliche Annahme- und Ablehnungslinks nicht gespeichert]":$body,$status]);
  if($status==='sent'){
   $db->prepare("UPDATE requests SET status='Angebot erstellt' WHERE request_id=? AND status IN ('Neu','In Prüfung')")->execute([$old['request_id']]);
   $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$old['request_id'],'Angebot per SMTP angenommen: '.$old['quote_number']]);
  }$db->commit();if($status==='failed')hp_push_enqueue($db,'mail_failed','quote:'.$attempt,'/admin/quotes.php?quote='.$qid);redirect('quotes.php?quote='.$qid);
 }
 if($action==='new'){
  $q=$db->prepare('SELECT * FROM requests WHERE request_id=? AND archived=0');$q->execute([$request]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('Anfrage fehlt.');
  $until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+'.max(1,min(365,(int)$settings['valid_days'])).' days')->format('Y-m-d');
  $db->beginTransaction();$db->prepare('INSERT INTO hp_quotes(request_id,recipient_name,recipient_email,valid_until) VALUES (?,?,?,?)')->execute([$request,$r['name'],$r['email'],$until]);$qid=(int)$db->lastInsertId();
  $number=sprintf('ANG-%s-%04d',(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y'),$qid);$db->prepare('UPDATE hp_quotes SET quote_number=? WHERE id=?')->execute([$number,$qid]);$db->commit();redirect('quotes.php?quote='.$qid);
 }
 if($action==='quote_details'){
  $date=p('valid_until');$d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('Europe/Berlin'));
  if(!$d||$d->format('Y-m-d')!==$date||$date<(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Gültigkeitsdatum ungültig.');
  $db->prepare("UPDATE hp_quotes SET valid_until=? WHERE id=? AND status='draft'")->execute([$date,$qid]);redirect('quotes.php?quote='.$qid);
 }
 if(in_array($action,['add','remove'],true)){
  $db->beginTransaction();$q=$db->prepare("SELECT * FROM hp_quotes WHERE id=? AND status='draft' FOR UPDATE");$q->execute([$qid]);$quote=$q->fetch();if(!$quote)throw new InvalidArgumentException('Nur Entwürfe sind bearbeitbar.');
  if($action==='remove')$db->prepare('DELETE FROM hp_quote_items WHERE id=? AND quote_id=?')->execute([(int)p('item'),$qid]);
  else{
   $q=$db->prepare('SELECT COUNT(*) FROM hp_quote_items WHERE quote_id=?');$q->execute([$qid]);if((int)$q->fetchColumn()>=100)throw new InvalidArgumentException('Maximal 100 Positionen pro Angebot.');
   $label=p('label');$qty=filter_var(p('quantity'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);if(!$qty||$label===''||strlen($label)>255)throw new InvalidArgumentException('Position ungültig.');
   $grams=0;$minutes=0;$mat=0;$print=0;$kind=p('kind');
   if(!in_array($kind,['print','cad','fixed','discount'],true))throw new InvalidArgumentException('Positionstyp ungültig.');
   if($kind==='print'){
    if(!preg_match('/^\d{1,7}(?:[.,]\d{1,3})?$/D',p('grams')))throw new InvalidArgumentException('Materialmenge ungültig.');
    $grams=(float)str_replace(',','.',p('grams'));$minutes=filter_var(p('minutes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);if($minutes===false)throw new InvalidArgumentException('Druckzeit ungültig.');
    $mat=cents(p('material_rate'));$print=cents(p('print_rate'));$unit=(int)round($grams*$mat/1000+$minutes*$print/60);
    if(p('material_id')!==''){$q=$db->prepare('SELECT name FROM hp_materials WHERE id=?');$q->execute([(int)p('material_id')]);$materialName=$q->fetchColumn();if($materialName===false)throw new InvalidArgumentException('Material nicht gefunden.');$label.=' · '.$materialName;}
    if(p('override_price')!=='')$unit=cents(p('override_price'));
   }elseif($kind==='cad'){
    $minutes=filter_var(p('minutes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);if(!$minutes)throw new InvalidArgumentException('CAD-Zeit ungültig.');
    $print=cents(p('cad_rate'));$unit=(int)round($minutes*$print/60);$qty=1;
   }elseif($kind==='discount'){
    $qty=1;$unit=-cents(p('unit_price'));if($unit===0)throw new InvalidArgumentException('Rabatt muss größer null sein.');
   }else{$unit=cents(p('unit_price'));}
   if(strlen($label)>255||$unit>99999999||$unit*$qty>999999999)throw new InvalidArgumentException('Position zu groß.');
   $db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$qid,$label,$qty,$grams,$minutes,$mat,$print,$unit,$unit*$qty]);
  }
  $q=$db->prepare('SELECT COALESCE(SUM(total_cents),0) FROM hp_quote_items WHERE quote_id=?');$q->execute([$qid]);$total=(int)$q->fetchColumn();
  if($total<0||$total>999999999)throw new InvalidArgumentException('Gesamtsumme außerhalb des erlaubten Bereichs. Bitte Rabatt oder Positionen prüfen.');
  $db->prepare('UPDATE hp_quotes SET total_cents=? WHERE id=?')->execute([$total,$qid]);$db->prepare('DELETE FROM hp_portal_terms WHERE quote_id=?')->execute([$qid]);$db->commit();redirect('quotes.php?quote='.$qid);
 }
 throw new InvalidArgumentException('Unbekannte Aktion.');
}
$quote=null;$items=[];if($qid){$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=?');$q->execute([$qid]);$quote=$q->fetch();if(!$quote){http_response_code(404);exit('Angebot nicht gefunden.');}$request=$quote['request_id'];$q=$db->prepare('SELECT decision FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$qid]);$quoteDecision=$q->fetchColumn();$q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$items=$q->fetchAll();}
if($quote&&in_array(g('pdf'),['1','preview'],true)){
 if($quote['pdf_snapshot'])$pdf=$quote['pdf_snapshot'];else{
 if(empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note']))throw new InvalidArgumentException('Bitte Absender und Steuerhinweis hinterlegen.');
 $pdf=hp_pdf($quote,$items,['name'=>$settings['issuer_name'],'address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note']]);}
 if(g('pdf')==='preview'){header_remove('X-Frame-Options');header('X-Frame-Options: SAMEORIGIN');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");}
 header('Content-Type: application/pdf');header('Content-Disposition: '.(g('pdf')==='preview'?'inline':'attachment').'; filename="'.($quote['status']==='draft'?'Entwurf-':'').$quote['quote_number'].'.pdf"');echo $pdf;exit;
}
$r=null;if($request!==''){$q=$db->prepare('SELECT * FROM requests WHERE request_id=?');$q->execute([$request]);$r=$q->fetch();}
$messages=[];$messageRequests=[];$conversation=[];$inboundAvailable=true;
if($view==='messages'){
 $messageRequests=$db->query('SELECT request_id,name,email FROM requests WHERE archived=0 ORDER BY created_at DESC LIMIT 200')->fetchAll();
 $q=$db->prepare('SELECT * FROM hp_messages '.($request!==''?'WHERE request_id=? ':'').'ORDER BY id DESC LIMIT 100');$q->execute($request!==''?[$request]:[]);$messages=$q->fetchAll();
 foreach($messages as $m)$conversation[]=['date'=>$m['created_at'],'direction'=>'Ausgehend','subject'=>$m['subject'],'body'=>$m['body'],'party'=>$m['recipient'],'status'=>$m['status']];
 try{
 $q=$db->prepare('SELECT * FROM hp_inbound_mail '.($request!==''?'WHERE request_id=? ':'').'ORDER BY id DESC LIMIT 100');$q->execute($request!==''?[$request]:[]);
 foreach($q->fetchAll() as $m)$conversation[]=['date'=>$m['imported_at'],'direction'=>'Eingehend (Importzeit)','subject'=>$m['subject'],'body'=>$m['body'],'party'=>$m['sender'],'status'=>'Importiert'];
 }catch(PDOException $e){if($e->getCode()!=='42S02')throw $e;$inboundAvailable=false;}
 usort($conversation,static fn($a,$b)=>strcmp($a['date'],$b['date']));
}
$customers=[];$customer=null;$customerRequests=[];$customerQuotes=[];$customerMessages=[];
if($view==='customers'){
 $search=substr(g('search'),0,200);$email=g('customer');
 $q=$db->prepare("SELECT r.email,COALESCE(c.display_name,MAX(r.name)) display_name,COUNT(*) request_count,MAX(r.created_at) last_request FROM requests r LEFT JOIN hp_customers c ON c.email=r.email GROUP BY r.email,c.display_name HAVING r.email LIKE ? OR MAX(r.name LIKE ?) = 1 OR c.display_name LIKE ? ORDER BY last_request DESC LIMIT 200");$q->execute(array_fill(0,3,'%'.$search.'%'));$customers=$q->fetchAll();
 if($email!==''){
  $q=$db->prepare('SELECT * FROM requests WHERE email=? ORDER BY created_at DESC LIMIT 200');$q->execute([$email]);$customerRequests=$q->fetchAll();
  if($customerRequests){$q=$db->prepare('SELECT * FROM hp_customers WHERE email=?');$q->execute([$email]);$customer=$q->fetch()?:['email'=>$email,'display_name'=>$customerRequests[0]['name'],'company'=>'','phone'=>'','notes'=>''];
   $q=$db->prepare('SELECT id,quote_number,version,status,delivery_status,total_cents FROM hp_quotes WHERE request_id IN (SELECT request_id FROM requests WHERE email=?) ORDER BY id DESC LIMIT 200');$q->execute([$email]);$customerQuotes=$q->fetchAll();
   $q=$db->prepare('SELECT m.* FROM hp_messages m JOIN requests r ON r.request_id=m.request_id WHERE r.email=? ORDER BY m.id DESC LIMIT 100');$q->execute([$email]);$customerMessages=$q->fetchAll();
  }
 }
}
$q=$db->prepare('SELECT id,request_id,quote_number,recipient_name,status,total_cents FROM hp_quotes '.($request!==''?'WHERE request_id=? ':'').'ORDER BY id DESC LIMIT 100');$q->execute($request!==''?[$request]:[]);$quotes=$q->fetchAll();
}catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();error_log('HEROPRINT quotes: '.get_class($e));http_response_code($e instanceof InvalidArgumentException?400:503);exit($e instanceof InvalidArgumentException?h($e->getMessage()):'Angebotsmodul nicht verfügbar. Migration und Konfiguration prüfen.');}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>HEROPRINT Angebote</title><link rel="stylesheet" href="admin.css?v=2.2"><script defer src="quote-editor.js"></script><link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#090e17"><meta name="apple-mobile-web-app-capable" content="yes"><script defer src="admin-app.js?v=2.2"></script></head><body><main><header><div><strong class="brand">HEROPRINT</strong><small>PROJECT MANAGEMENT · 2.0</small></div><a href="./">Zur Anfrageverwaltung</a></header><?php require_once __DIR__.'/components/navigation.php'; hp_admin_nav(($view==='customers'?'customers':($view==='messages'?'messages':($view==='settings'?'settings':'quotes')))); ?>
<?php if($view==='settings'):?><h1>Einstellungen</h1><section class="panel"><form method="post"><?=token()?><div class="quote-grid"><?php foreach(['material_cents_kg'=>'Material €/kg','print_cents_hour'=>'Druck €/h','cad_cents_hour'=>'CAD €/h'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" type="number" step=".01" min="0" required value="<?=h((int)$settings[$k]/100)?>"></label><?php endforeach;?><label>Angebotsgültigkeit (Tage)<input name="valid_days" type="number" min="1" max="365" value="<?=h($settings['valid_days'])?>"></label></div><?php foreach(['issuer_name'=>'Vollständiger Firmenname / Inhaber','issuer_address'=>'Geschäftsanschrift','tax_note'=>'Steuerhinweis (vor Versand prüfen)'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" maxlength="255" value="<?=h($settings[$k]??'')?>"></label><?php endforeach;?><button name="action" value="settings">Speichern</button></form></section><section class="panel"><h2>Materialstammdaten</h2><?php foreach($materials as $m):?><p><?=h($m['name'])?> · <?=euro((int)$m['cents_kg'])?>/kg</p><?php endforeach;?><form method="post"><?=token()?><label>Material<input name="name" required></label><label>Preis €/kg<input name="price" type="number" step=".01" min="0" required></label><button name="action" value="material">Anlegen / aktualisieren</button></form></section>
<?php elseif($view==='customers'):?><h1>Kunden</h1><section class="panel"><form method="get" class="filters"><input type="hidden" name="view" value="customers"><input name="search" value="<?=h($search)?>" placeholder="Name oder E-Mail suchen"><button>Suche</button></form><?php foreach($customers as $c):?><a class="entity-row" href="quotes.php?view=customers&amp;customer=<?=h(rawurlencode($c['email']))?>"><span><strong><?=h($c['display_name'])?></strong><small><?=h($c['email'])?></small></span><span><?=h($c['request_count'])?> Anfragen ›</span></a><?php endforeach;?></section>
<?php if($customer):?><section class="panel"><h2>Kundenstammdaten</h2><form method="post"><?=token()?><input type="hidden" name="customer_email" value="<?=h($customer['email'])?>"><p><?=h($customer['email'])?></p><label>Name<input name="customer_name" value="<?=h($customer['display_name'])?>" required maxlength="120"></label><label>Firma<input name="company" value="<?=h($customer['company'])?>" maxlength="255"></label><label>Telefon<input name="phone" value="<?=h($customer['phone'])?>" maxlength="80"></label><label>Interne Notizen<textarea name="customer_notes" maxlength="5000"><?=h($customer['notes'])?></textarea></label><button class="primary" name="action" value="customer_save">Speichern</button></form></section>
<section class="panel"><h2>Anfragen</h2><?php foreach($customerRequests as $cr):?><p><a href="quotes.php?request=<?=h($cr['request_id'])?>"><?=h($cr['request_id'])?></a> · <?=h($cr['status'])?> · <?=h($cr['created_at'])?> UTC</p><p class="project"><?=h($cr['project'])?></p><?php endforeach;?></section>
<section class="panel"><h2>Angebote</h2><?php foreach($customerQuotes as $cq):?><p><a href="quotes.php?quote=<?=h($cq['id'])?>"><?=h($cq['quote_number'])?></a> · V<?=h($cq['version'])?> · <?=h($cq['delivery_status'])?> · <?=euro((int)$cq['total_cents'])?></p><?php endforeach;?></section>
<section class="panel"><h2>Kommunikation</h2><?php foreach($customerMessages as $cm):?><p><small><?=h($cm['created_at'])?> UTC · <?=h($cm['status'])?></small><strong><?=h($cm['subject'])?></strong></p><p class="project"><?=h($cm['body'])?></p><?php endforeach;?></section><?php endif;?>
<?php elseif($view==='messages'):?><h1>Kommunikation</h1><nav class="section-tabs" aria-label="Nachrichten"><a href="inbox.php">Posteingang</a><a href="quotes.php?view=messages" aria-current="page">Ausgang</a></nav><section class="panel"><form method="get"><input type="hidden" name="view" value="messages"><label>Anfrage auswählen<select name="request"><option value="">Alle Nachrichten</option><?php foreach($messageRequests as $mr):?><option value="<?=h($mr['request_id'])?>" <?=$request===$mr['request_id']?'selected':''?>><?=h($mr['request_id'].' · '.$mr['name'])?></option><?php endforeach;?></select></label><button>Öffnen</button></form></section><?php if($r&&!$r['archived']):?><section class="panel"><h2>Nachricht an <?=h($r['name'])?></h2><p><?=h($r['email'])?></p><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($request)?>"><label>Betreff<input name="subject" required maxlength="150"></label><label>Nachricht<textarea name="body" required rows="6" maxlength="5000"></textarea></label><button class="primary" name="action" value="message">E-Mail senden</button></form></section><?php endif;?><section class="panel"><h2>Konversation</h2><?php if(!$inboundAvailable):?><p>Posteingang nicht eingerichtet; nur ausgehende Nachrichten verfügbar.</p><?php endif;?><?php foreach($conversation as $m):?><article class="conversation-message <?=$m['direction']==='Ausgehend'?'outgoing':'incoming'?>"><small><?=h($m['direction'])?> · <?=h($m['date'])?> UTC · <?=h($m['status'])?></small><strong><?=h($m['subject'])?></strong><small><?=h($m['party'])?></small><p class="project"><?=h($m['body'])?></p></article><?php endforeach;?><?php if(!$conversation):?><p>Noch keine Nachrichten.</p><?php endif;?><small>Die Reihenfolge eingehender Nachrichten basiert auf dem Importzeitpunkt.</small></section><?php else:?><h1>Angebote</h1><?php if($r):?><section class="panel"><b><?=h($r['request_id'])?> · <?=h($r['name'])?></b><p><a href="quotes.php?view=messages&amp;request=<?=h($request)?>">Kundennachricht schreiben →</a></p><p class="project"><?=h($r['project'])?></p><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($request)?>"><button class="primary" name="action" value="new">Neues Angebot</button></form></section><?php else:?><p>Neue Angebote aus einer Anfrage heraus anlegen.</p><?php endif;?>
<?php if($quote):?><section class="panel quote-workspace"><nav class="section-tabs" aria-label="Angebotsschritte"><a href="#positions">1 Positionen</a><?php if($quote['status']==='draft'):?><a href="#calculation">2 Kalkulation</a><?php endif;?><a href="#review">3 Prüfen &amp; versenden</a></nav><h2><?=h($quote['quote_number'])?> · Version <?=h($quote['version'])?></h2><p><?=h($quote['recipient_name'])?> · gültig bis <?=h($quote['valid_until'])?></p><div class="wrap-table" id="positions"><table class="quote-items"><tr><th>Leistung</th><th>Menge</th><th>Einzelpreis</th><th>Gesamt</th></tr><?php foreach($items as $item):?><tr><td><?=h($item['label'])?><?php if($quote['status']==='draft'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="item" value="<?=h($item['id'])?>"><button name="action" value="remove">Entfernen</button></form><?php endif;?></td><td><?=h($item['quantity'])?></td><td><?=euro((int)$item['unit_cents'])?></td><td><?=euro((int)$item['total_cents'])?></td></tr><?php endforeach;?></table></div><?php require_once __DIR__.'/components/conversation.php';hp_admin_conversation($db,$quote['request_id']);?><div class="quote-summary"><div><small>Gesamtbetrag</small><p class="quote-total"><?=euro((int)$quote['total_cents'])?></p></div><span class="pill"><?=h($quote['status']==='draft'?'Entwurf':'Freigegeben')?></span></div><?php if($quoteDecision):?><p class="notice">Kundenentscheidung: <?=h($quoteDecision==='accepted'?'Angenommen':'Abgelehnt')?></p><?php endif;?><p><a class="button" href="orders.php?quote=<?=h($qid)?>">Portalbedingungen / Annahmelink</a></p><p>Versandstatus: <?=h($quote['status']==='draft'?'Entwurf':(['sent'=>'SMTP angenommen','failed'=>'Versand fehlgeschlagen','pending'=>'Unklar / Versand läuft'][$quote['delivery_status']]??$quote['delivery_status']))?></p><?php if($quote['status']==='draft'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><label>Gültig bis<input type="date" name="valid_until" required value="<?=h($quote['valid_until'])?>"></label><button name="action" value="quote_details">Gültigkeit speichern</button></form><?php endif;?><?php if($quote['status']==='sent'&&$quote['delivery_status']==='pending'):?><p class="notice">Versandstatus unklar. Nicht erneut versenden, bevor der Versand geprüft wurde.</p><?php endif;?><div class="request-actions" id="review"><a class="button" href="quotes.php?quote=<?=h($qid)?>&amp;pdf=preview" target="_blank" rel="noopener">PDF-Vorschau öffnen</a><a class="button" href="quotes.php?quote=<?=h($qid)?>&amp;pdf=1">PDF herunterladen</a></div><?php if($quote['pdf_snapshot']||(!empty($settings['issuer_name'])&&!empty($settings['issuer_address'])&&!empty($settings['tax_note'])&&$items)):?><details class="pdf-panel"><summary>PDF direkt hier ansehen</summary><iframe title="Angebots-PDF" loading="lazy" src="quotes.php?quote=<?=h($qid)?>&amp;pdf=preview"></iframe><p><small>Falls dein Browser die Vorschau nicht anzeigt, nutze den Download oder öffne das PDF separat.</small></p></details><?php endif;?><?php if(($quote['status']==='draft'&&$items)||($quote['status']==='sent'&&$quote['delivery_status']==='failed')):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><details><summary>Angebot per E-Mail versenden …</summary><p>Empfänger: <?=h($quote['recipient_email'])?>. Das Angebot wird unveränderbar gespeichert.</p><?php if(($settings['portal_enabled']??'0')==='1'&&hp_portal_recipient_allowed($settings,$quote['recipient_email'])):?><p class="notice">Online-Annahme und Ablehnung werden in der E-Mail angeboten. Portalbedingungen müssen hinterlegt sein.</p><?php else:?><p class="notice">ACHTUNG: Kein Online-Link möglich. <?=($settings['portal_enabled']??'0')!=='1'?'Kundenportal deaktiviert.':'Empfänger ist nicht die freigegebene Testadresse; Echtbetrieb ist deaktiviert.'?> <a href="orders.php">Portaleinstellungen prüfen</a>.</p><label><input type="checkbox" name="pdf_only" value="1" required> Bewusst nur PDF ohne Annahme-/Ablehnungslink senden</label><?php endif;?><button class="primary" name="action" value="send_quote">Jetzt Angebot versenden</button></details></form><?php endif;?><?php if($quote['status']==='sent'&&$quote['delivery_status']!=='pending'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><button name="action" value="revise">Neue Version erstellen</button></form><?php endif;?></section>
<?php if($quote['status']==='draft'):?><section class="panel calculation-intro" id="calculation"><h2>Position hinzufügen</h2><p>Leistungsart wählen, kalkulieren und zum Angebot hinzufügen.</p></section><details class="panel work-section calc-type" open><summary>3D-Druck · Material und Druckzeit</summary><form method="post" data-calc="print"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="print"><label>Bauteil / Material / Farbe<input name="label" required maxlength="255"></label><div class="quote-grid"><label>Stückzahl<input name="quantity" type="number" min="1" value="1" required></label><label>Gramm je Stück<input name="grams" type="number" step=".001" min="0" required></label><label>Druckminuten je Stück<input name="minutes" type="number" min="0" required></label><label>Material aus Stammdaten<select name="material_id" data-material><option value="">Individuell</option><?php foreach($materials as $m):?><option value="<?=h($m['id'])?>" data-rate="<?=h((int)$m['cents_kg']/100)?>"><?=h($m['name'])?> · <?=euro((int)$m['cents_kg'])?>/kg</option><?php endforeach;?></select></label><label>Material €/kg<input name="material_rate" type="number" step=".01" min="0" value="<?=h((int)$settings['material_cents_kg']/100)?>" required></label><label>Druck €/h<input name="print_rate" type="number" step=".01" min="0" value="<?=h((int)$settings['print_cents_hour']/100)?>" required></label></div><label>Abweichender Verkaufspreis je Stück (€; optional)<input name="override_price" type="number" step=".01" min="0"></label><p class="notice" data-preview aria-live="polite">Kalkulation: Eingaben ergänzen.</p><button class="primary" name="action" value="add">Bauteil hinzufügen</button></form></details><details class="panel work-section calc-type"><summary>CAD-Konstruktion</summary><form method="post" data-calc="cad"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="cad"><input type="hidden" name="quantity" value="1"><label>Leistung<input name="label" value="CAD-Konstruktion" required></label><div class="quote-grid"><label>CAD-Minuten<input name="minutes" type="number" min="1" required></label><label>CAD €/h<input name="cad_rate" type="number" step=".01" min="0" value="<?=h((int)$settings['cad_cents_hour']/100)?>" required></label></div><p class="notice" data-preview aria-live="polite">Kalkulation: Eingaben ergänzen.</p><button name="action" value="add">CAD hinzufügen</button></form></details><details class="panel work-section calc-type"><summary>Rabatt</summary><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="discount"><input type="hidden" name="quantity" value="1"><label>Bezeichnung<input name="label" value="Rabatt" required></label><label>Rabattbetrag (€)<input name="unit_price" type="number" min=".01" step=".01" required></label><button name="action" value="add">Rabatt abziehen</button></form></details><details class="panel work-section calc-type"><summary>Zusatzleistung</summary><p>CAD-Richtwert: <?=euro((int)$settings['cad_cents_hour'])?>/h</p><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="fixed"><label>Leistung (CAD, Lizenz, Verpackung, Versand …)<input name="label" required></label><div class="quote-grid"><label>Menge<input name="quantity" type="number" min="1" value="1" required></label><label>Einzelpreis (€)<input name="unit_price" type="number" min="0" step=".01" required></label></div><button name="action" value="add">Position hinzufügen</button></form></details><?php endif;endif;?>
<section class="panel"><h2>Übersicht</h2><?php foreach($quotes as $v):?><a class="entity-row" href="quotes.php?quote=<?=h($v['id'])?>"><span><strong><?=h($v['quote_number'])?></strong><small><?=h($v['recipient_name'])?> · <?=h($v['status'])?></small></span><strong><?=euro((int)$v['total_cents'])?> ›</strong></a><?php endforeach;?></section><?php endif;?></main></body></html>
