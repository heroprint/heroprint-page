<?php
declare(strict_types=1);
try{
require __DIR__.'/bootstrap.php';
require dirname(__DIR__).'/lib/quote_pdf.php';
$settings=$db->query('SELECT setting_key,setting_value FROM hp_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
$materials=$db->query('SELECT * FROM hp_materials ORDER BY name')->fetchAll();
$view=g('view');$request=g('request');$qid=(int)g('quote');$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf();$action=p('action');$request=p('request');$qid=(int)p('quote');
 if($action==='settings'){
  foreach(['material_cents_kg','print_cents_hour','cad_cents_hour'] as $k){$value=cents(p($k));$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$value,$k]);}
  foreach(['issuer_name','issuer_address','tax_note'] as $k){$v=p($k);if(strlen($v)>255)throw new InvalidArgumentException('Text zu lang.');$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);}
  $days=filter_var(p('valid_days'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);if(!$days)throw new InvalidArgumentException('Gültigkeit ungültig.');
  $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='valid_days'")->execute([$days]);redirect('quotes.php?view=settings');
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
  $db->prepare('UPDATE hp_messages SET status=? WHERE id=?')->execute([$status,$mid]);
  redirect('quotes.php?view=messages&request='.rawurlencode($request));
 }
 if(in_array($action,['send_quote','revise'],true)){
  $db->beginTransaction();$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=? FOR UPDATE');$q->execute([$qid]);$old=$q->fetch();if(!$old)throw new InvalidArgumentException('Angebot fehlt.');
  if($action==='revise'){
   if($old['status']!=='sent')throw new InvalidArgumentException('Nur freigegebene Angebote versionieren.');
   $until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+'.max(1,min(365,(int)$settings['valid_days'])).' days')->format('Y-m-d');
   $db->prepare('INSERT INTO hp_quotes(request_id,version,parent_id,recipient_name,recipient_email,valid_until,total_cents) VALUES (?,?,?,?,?,?,?)')->execute([$old['request_id'],$old['version']+1,$qid,$old['recipient_name'],$old['recipient_email'],$until,$old['total_cents']]);$new=(int)$db->lastInsertId();
   $db->prepare('UPDATE hp_quotes SET quote_number=? WHERE id=?')->execute([sprintf('ANG-%s-%04d',date('Y'),$new),$new]);
   $db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) SELECT ?,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents FROM hp_quote_items WHERE quote_id=?')->execute([$new,$qid]);$db->commit();redirect('quotes.php?quote='.$new);
  }
  if(!filter_var($old['recipient_email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Empfänger ungültig.');
  if($old['valid_until']<(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d'))throw new InvalidArgumentException('Angebot abgelaufen. Neue Version erstellen.');
  if($old['status']==='draft'){
   if(empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note']))throw new InvalidArgumentException('Bitte Absender und Steuerhinweis in Einstellungen hinterlegen.');
   $q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$lines=$q->fetchAll();if(!$lines)throw new InvalidArgumentException('Angebot ohne Positionen.');
   $pdf=hp_pdf($old,$lines,['name'=>$settings['issuer_name'],'address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note']]);
   $db->prepare("UPDATE hp_quotes SET status='sent',pdf_snapshot=?,delivery_status='pending' WHERE id=?")->execute([$pdf,$qid]);
  }elseif($old['status']==='sent'&&$old['delivery_status']==='failed'&&$old['pdf_snapshot']){
   $pdf=$old['pdf_snapshot'];$db->prepare("UPDATE hp_quotes SET delivery_status='pending' WHERE id=?")->execute([$qid]);
  }else throw new InvalidArgumentException('Angebot bereits freigegeben oder Versandstatus unklar.');
  $db->prepare('INSERT INTO hp_quote_mail_attempts(quote_id) VALUES (?)')->execute([$qid]);$attempt=(int)$db->lastInsertId();$db->commit();
  $status='failed';
  $subject='['.$old['request_id'].'] Angebot '.$old['quote_number'].' / V'.$old['version'];
  $body="Hallo ".$old['recipient_name'].",\n\nvielen Dank für deine Anfrage. Im Anhang findest du dein individuelles Angebot. Bitte antworte bei Rückfragen oder zur Annahme auf diese E-Mail und nenne die Angebotsnummer.\n\nViele Grüße\nHEROPRINT";
  try{
   require_once dirname(__DIR__).'/vendor/phpmailer/src/Exception.php';require_once dirname(__DIR__).'/vendor/phpmailer/src/PHPMailer.php';require_once dirname(__DIR__).'/vendor/phpmailer/src/SMTP.php';
   $mail=new \PHPMailer\PHPMailer\PHPMailer(true);$mail->isSMTP();$mail->Host='smtp.strato.de';$mail->Port=465;$mail->SMTPSecure='ssl';$mail->SMTPAuth=true;$mail->Username='anfrage@heroprint.de';$mail->Password=$config['smtp_password'];$mail->Timeout=12;$mail->CharSet='UTF-8';
   $mail->setFrom('anfrage@heroprint.de','HEROPRINT');$mail->addAddress($old['recipient_email']);$mail->addReplyTo('anfrage@heroprint.de');$mail->Subject=$subject;$mail->isHTML(true);$mail->AltBody=$body;$mail->Body='<div style="font-family:Arial,sans-serif;max-width:640px;margin:auto"><h1 style="background:#0b1019;color:#24c9ed;padding:24px">HEROPRINT</h1><h2>Dein individuelles Angebot</h2><p>'.nl2br(h($body)).'</p></div>';$mail->addStringAttachment($pdf,$old['quote_number'].'-V'.$old['version'].'.pdf','base64','application/pdf');$mail->send();$status='sent';
  }catch(Throwable $e){error_log('HEROPRINT quote mail failed: '.get_class($e));}
  $db->beginTransaction();$db->prepare('UPDATE hp_quote_mail_attempts SET status=? WHERE id=?')->execute([$status,$attempt]);$db->prepare("UPDATE hp_quotes SET delivery_status=?,sent_at=IF(?='sent',CURRENT_TIMESTAMP,sent_at) WHERE id=?")->execute([$status,$status,$qid]);
  $db->prepare('INSERT INTO hp_messages(request_id,recipient,subject,body,status) VALUES (?,?,?,?,?)')->execute([$old['request_id'],$old['recipient_email'],$subject,$body,$status]);
  if($status==='sent')$db->prepare("UPDATE requests SET status='Angebot erstellt' WHERE request_id=? AND status IN ('Neu','In Prüfung')")->execute([$old['request_id']]);$db->commit();redirect('quotes.php?quote='.$qid);
 }
 if($action==='new'){
  $q=$db->prepare('SELECT * FROM requests WHERE request_id=? AND archived=0');$q->execute([$request]);$r=$q->fetch();if(!$r)throw new InvalidArgumentException('Anfrage fehlt.');
  $until=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->modify('+'.max(1,min(365,(int)$settings['valid_days'])).' days')->format('Y-m-d');
  $db->beginTransaction();$db->prepare('INSERT INTO hp_quotes(request_id,recipient_name,recipient_email,valid_until) VALUES (?,?,?,?)')->execute([$request,$r['name'],$r['email'],$until]);$qid=(int)$db->lastInsertId();
  $number=sprintf('ANG-%s-%04d',date('Y'),$qid);$db->prepare('UPDATE hp_quotes SET quote_number=? WHERE id=?')->execute([$number,$qid]);$db->commit();redirect('quotes.php?quote='.$qid);
 }
 if(in_array($action,['add','remove'],true)){
  $db->beginTransaction();$q=$db->prepare("SELECT * FROM hp_quotes WHERE id=? AND status='draft' FOR UPDATE");$q->execute([$qid]);$quote=$q->fetch();if(!$quote)throw new InvalidArgumentException('Nur Entwürfe sind bearbeitbar.');
  if($action==='remove')$db->prepare('DELETE FROM hp_quote_items WHERE id=? AND quote_id=?')->execute([(int)p('item'),$qid]);
  else{
   $label=p('label');$qty=filter_var(p('quantity'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);if(!$qty||$label===''||strlen($label)>255)throw new InvalidArgumentException('Position ungültig.');
   $grams=0;$minutes=0;$mat=0;$print=0;
   if(p('kind')==='print'){
    if(!preg_match('/^\d{1,7}(?:[.,]\d{1,3})?$/D',p('grams')))throw new InvalidArgumentException('Materialmenge ungültig.');
    $grams=(float)str_replace(',','.',p('grams'));$minutes=filter_var(p('minutes'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);if($minutes===false)throw new InvalidArgumentException('Druckzeit ungültig.');
    $mat=cents(p('material_rate'));$print=cents(p('print_rate'));$unit=(int)round($grams*$mat/1000+$minutes*$print/60);
   }else{$unit=cents(p('unit_price'));}
   $db->prepare('INSERT INTO hp_quote_items(quote_id,label,quantity,grams,print_minutes,material_cents_kg,print_cents_hour,unit_cents,total_cents) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$qid,$label,$qty,$grams,$minutes,$mat,$print,$unit,$unit*$qty]);
  }
  $db->prepare('UPDATE hp_quotes SET total_cents=(SELECT COALESCE(SUM(total_cents),0) FROM hp_quote_items WHERE quote_id=?) WHERE id=?')->execute([$qid,$qid]);$db->commit();redirect('quotes.php?quote='.$qid);
 }
 throw new InvalidArgumentException('Unbekannte Aktion.');
}
$quote=null;$items=[];if($qid){$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=?');$q->execute([$qid]);$quote=$q->fetch();if(!$quote){http_response_code(404);exit('Angebot nicht gefunden.');}$request=$quote['request_id'];$q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$items=$q->fetchAll();}
if($quote&&g('pdf')==='1'){
 if($quote['pdf_snapshot'])$pdf=$quote['pdf_snapshot'];else{
 if(empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note']))throw new InvalidArgumentException('Bitte Absender und Steuerhinweis hinterlegen.');
 $pdf=hp_pdf($quote,$items,['name'=>$settings['issuer_name'],'address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note']]);}
 header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="'.($quote['status']==='draft'?'Entwurf-':'').$quote['quote_number'].'.pdf"');echo $pdf;exit;
}
$r=null;if($request!==''){$q=$db->prepare('SELECT * FROM requests WHERE request_id=?');$q->execute([$request]);$r=$q->fetch();}
$messages=[];$messageRequests=[];
if($view==='messages'){
 $messageRequests=$db->query('SELECT request_id,name,email FROM requests WHERE archived=0 ORDER BY created_at DESC LIMIT 200')->fetchAll();
 $q=$db->prepare('SELECT * FROM hp_messages '.($request!==''?'WHERE request_id=? ':'').'ORDER BY id DESC LIMIT 100');$q->execute($request!==''?[$request]:[]);$messages=$q->fetchAll();
}
$q=$db->prepare('SELECT * FROM hp_quotes '.($request!==''?'WHERE request_id=? ':'').'ORDER BY id DESC LIMIT 100');$q->execute($request!==''?[$request]:[]);$quotes=$q->fetchAll();
}catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();error_log('HEROPRINT quotes: '.get_class($e));http_response_code($e instanceof InvalidArgumentException?400:503);exit($e instanceof InvalidArgumentException?h($e->getMessage()):'Angebotsmodul nicht verfügbar. Migration und Konfiguration prüfen.');}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT Angebote</title><link rel="stylesheet" href="admin.css"></head><body><main><header><div><strong class="brand">HEROPRINT</strong><small>PROJECT MANAGEMENT · 1.1</small></div><a href="./">Zur Anfrageverwaltung</a></header><nav class="management-nav"><a href="./">Anfragen</a><a href="quotes.php">Angebote</a><a href="quotes.php?view=messages">Kommunikation</a><a href="quotes.php?view=settings">Einstellungen</a></nav>
<?php if($view==='settings'):?><h1>Einstellungen</h1><section class="panel"><form method="post"><?=token()?><div class="quote-grid"><?php foreach(['material_cents_kg'=>'Material €/kg','print_cents_hour'=>'Druck €/h','cad_cents_hour'=>'CAD €/h'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" type="number" step=".01" min="0" required value="<?=h((int)$settings[$k]/100)?>"></label><?php endforeach;?><label>Angebotsgültigkeit (Tage)<input name="valid_days" type="number" min="1" max="365" value="<?=h($settings['valid_days'])?>"></label></div><?php foreach(['issuer_name'=>'Vollständiger Firmenname / Inhaber','issuer_address'=>'Geschäftsanschrift','tax_note'=>'Steuerhinweis (vor Versand prüfen)'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" maxlength="255" value="<?=h($settings[$k]??'')?>"></label><?php endforeach;?><button name="action" value="settings">Speichern</button></form></section><section class="panel"><h2>Materialstammdaten</h2><?php foreach($materials as $m):?><p><?=h($m['name'])?> · <?=euro((int)$m['cents_kg'])?>/kg</p><?php endforeach;?><form method="post"><?=token()?><label>Material<input name="name" required></label><label>Preis €/kg<input name="price" type="number" step=".01" min="0" required></label><button name="action" value="material">Anlegen / aktualisieren</button></form></section>
<?php elseif($view==='messages'):?><h1>Kommunikation</h1><section class="panel"><form method="get"><input type="hidden" name="view" value="messages"><label>Anfrage auswählen<select name="request"><option value="">Alle Nachrichten</option><?php foreach($messageRequests as $mr):?><option value="<?=h($mr['request_id'])?>" <?=$request===$mr['request_id']?'selected':''?>><?=h($mr['request_id'].' · '.$mr['name'])?></option><?php endforeach;?></select></label><button>Öffnen</button></form></section><?php if($r&&!$r['archived']):?><section class="panel"><h2>Nachricht an <?=h($r['name'])?></h2><p><?=h($r['email'])?></p><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($request)?>"><label>Betreff<input name="subject" required maxlength="150"></label><label>Nachricht<textarea name="body" required rows="6" maxlength="5000"></textarea></label><button class="primary" name="action" value="message">E-Mail senden</button></form></section><?php endif;?><section class="panel"><h2>Ausgehende Nachrichten</h2><?php foreach($messages as $m):?><article class="panel"><small><?=h($m['created_at'])?> UTC · <?=h($m['status'])?> · <?=h($m['request_id'])?></small><strong><?=h($m['subject'])?></strong><p><?=h($m['recipient'])?></p><p class="project"><?=h($m['body'])?></p></article><?php endforeach;?><?php if(!$messages):?><p>Noch keine Nachrichten.</p><?php endif;?></section><p>Antworten gehen an anfrage@heroprint.de. Automatischer IMAP-Import folgt später.</p>
<?php else:?><h1>Angebote</h1><?php if($r):?><section class="panel"><b><?=h($r['request_id'])?> · <?=h($r['name'])?></b><p><a href="quotes.php?view=messages&amp;request=<?=h($request)?>">Kundennachricht schreiben →</a></p><p class="project"><?=h($r['project'])?></p><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($request)?>"><button class="primary" name="action" value="new">Neues Angebot</button></form></section><?php else:?><p>Neue Angebote aus einer Anfrage heraus anlegen.</p><?php endif;?>
<?php if($quote):?><section class="panel"><h2><?=h($quote['quote_number'])?> · Version <?=h($quote['version'])?></h2><p><?=h($quote['recipient_name'])?> · gültig bis <?=h($quote['valid_until'])?></p><div class="wrap-table"><table class="quote-items"><tr><th>Leistung</th><th>Menge</th><th>Einzelpreis</th><th>Gesamt</th></tr><?php foreach($items as $item):?><tr><td><?=h($item['label'])?><?php if($quote['status']==='draft'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="item" value="<?=h($item['id'])?>"><button name="action" value="remove">Entfernen</button></form><?php endif;?></td><td><?=h($item['quantity'])?></td><td><?=euro((int)$item['unit_cents'])?></td><td><?=euro((int)$item['total_cents'])?></td></tr><?php endforeach;?></table></div><p class="quote-total"><?=euro((int)$quote['total_cents'])?></p><p>Versandstatus: <?=h($quote['delivery_status'])?></p><p><a class="button" href="quotes.php?quote=<?=h($qid)?>&amp;pdf=1" target="_blank" rel="noopener">PDF ansehen / herunterladen</a></p><?php if(($quote['status']==='draft'&&$items)||($quote['status']==='sent'&&$quote['delivery_status']==='failed')):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><details><summary>Angebot per E-Mail versenden …</summary><p>Empfänger: <?=h($quote['recipient_email'])?>. Das Angebot wird unveränderbar gespeichert.</p><button class="primary" name="action" value="send_quote">Jetzt Angebot versenden</button></details></form><?php endif;?><?php if($quote['status']==='sent'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><button name="action" value="revise">Neue Version erstellen</button></form><?php endif;?></section>
<?php if($quote['status']==='draft'):?><section class="panel"><h2>Bauteil kalkulieren</h2><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="print"><label>Bauteil / Material / Farbe<input name="label" required maxlength="255"></label><div class="quote-grid"><label>Stückzahl<input name="quantity" type="number" min="1" value="1" required></label><label>Gramm je Stück<input name="grams" type="number" step=".001" min="0" required></label><label>Druckminuten je Stück<input name="minutes" type="number" min="0" required></label><label>Material €/kg<input name="material_rate" type="number" step=".01" min="0" value="<?=h((int)$settings['material_cents_kg']/100)?>" required></label><label>Druck €/h<input name="print_rate" type="number" step=".01" min="0" value="<?=h((int)$settings['print_cents_hour']/100)?>" required></label></div><button class="primary" name="action" value="add">Bauteil hinzufügen</button></form></section><section class="panel"><h2>Zusatzleistung</h2><p>CAD-Richtwert: <?=euro((int)$settings['cad_cents_hour'])?>/h</p><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><input type="hidden" name="kind" value="fixed"><label>Leistung (CAD, Lizenz, Verpackung, Versand …)<input name="label" required></label><div class="quote-grid"><label>Menge<input name="quantity" type="number" min="1" value="1" required></label><label>Einzelpreis (€)<input name="unit_price" type="number" min="0" step=".01" required></label></div><button name="action" value="add">Position hinzufügen</button></form></section><?php endif;endif;?>
<section class="panel"><h2>Übersicht</h2><?php foreach($quotes as $v):?><p><a href="quotes.php?quote=<?=h($v['id'])?>"><?=h($v['quote_number'])?></a> · <?=h($v['recipient_name'])?> · <?=h($v['status'])?> · <?=euro((int)$v['total_cents'])?></p><?php endforeach;?></section><?php endif;?></main></body></html>
