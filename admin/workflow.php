<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require dirname(__DIR__).'/lib/workflow.php';require dirname(__DIR__).'/lib/workflow_order.php';
require dirname(__DIR__).'/lib/project_files.php';require_once dirname(__DIR__).'/lib/order_mail.php';
$id=g('request');$error='';
try{
 if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf();$action=p('action');$id=p('request');
 if($action==='new'){redirect('workflow.php?request='.rawurlencode(hp_workflow_manual($db,p('name'),p('email'),p('phone'),p('project'),p('channel'),p('development'))));}
 $q=$db->prepare('SELECT * FROM requests WHERE request_id=? AND archived=0');$q->execute([$id]);if(!$q->fetch())throw new InvalidArgumentException('Aktiver Vorgang fehlt.');
 if($action==='workflow'){
 $v=hp_workflow_values($_POST);$db->beginTransaction();$lockOrder=$db->prepare('SELECT id FROM hp_orders WHERE request_id=? FOR UPDATE');$lockOrder->execute([$id]);$lockOrder->fetchColumn();$q=$db->prepare('SELECT handover FROM hp_workflow WHERE request_id=? FOR UPDATE');$q->execute([$id]);$v['handover']=$q->fetchColumn()?:'open';
 $db->prepare('INSERT INTO hp_workflow(request_id,development,production,handover,delivery_method,payment_terms) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE development=VALUES(development),production=VALUES(production),handover=VALUES(handover),delivery_method=VALUES(delivery_method),payment_terms=VALUES(payment_terms)')->execute([$id,...array_values($v)]);
 $q=$db->prepare('SELECT id,status FROM hp_orders WHERE request_id=?');$q->execute([$id]);$linked=$q->fetch();
 if($linked&&in_array($linked['status'],['accepted','production'],true)&&in_array($v['production'],['printing','finishing','ready'],true)){
 $db->prepare("UPDATE hp_orders SET status='production' WHERE id=?")->execute([$linked['id']]);$db->prepare("UPDATE requests SET status='In Produktion' WHERE request_id=?")->execute([$id]);
 }
 $email=p('email');if($email!==''&&(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254))throw new InvalidArgumentException('E-Mail ungültig.');
 $db->prepare('UPDATE requests SET phone=?,email=? WHERE request_id=?')->execute([hp_workflow_phone(p('phone')),$email,$id]);
 $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$id,'Workflow: '.implode(' / ',$v)]);$db->commit();
 }elseif($action==='manual_order'){
 if(p('confirmed')!=='1')throw new InvalidArgumentException('Tatsächliche Kundenbeauftragung bestätigen.');
 hp_workflow_manual_order($db,$id,(int)p('quote'),is_array($_POST['address']??null)?$_POST['address']:[],p('accept_channel'),p('evidence'),p('delivery'),p('payment'),p('mode')!=='live');
 }elseif($action==='pickup'){
 hp_workflow_pickup($db,$id,p('handover_action'),p('cash_received')==='1',p('booking_key'));
 }elseif($action==='complete'){
 hp_workflow_complete($db,$id);
 }elseif($action==='prototype'){
 $label=p('label');$notes=p('notes');$status=p('prototype_status');$pid=(int)p('prototype_id');
 if($label===''||strlen($label)>100||strlen($notes)>20000||!in_array($status,['planned','printed','review','change','approved'],true))throw new InvalidArgumentException('Prototyp ungültig.');
 $numbers=[];foreach(['grams','print_minutes','cad_minutes'] as $k){$v=filter_var(p($k),FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);if($v===false)throw new InvalidArgumentException('Aufwand ungültig.');$numbers[]=$v;}
 if($pid)$db->prepare('UPDATE hp_prototypes SET label=?,status=?,notes=?,grams=?,print_minutes=?,cad_minutes=? WHERE id=? AND request_id=?')->execute([$label,$status,$notes,...$numbers,$pid,$id]);
 else $db->prepare('INSERT INTO hp_prototypes(label,status,notes,grams,print_minutes,cad_minutes,request_id) VALUES (?,?,?,?,?,?,?)')->execute([$label,$status,$notes,...$numbers,$id]);
 }elseif($action==='upload'){hp_project_upload($db,$id,$_FILES['files']??[],p('scan_notice')==='1');}
 else throw new InvalidArgumentException('Aktion ungültig.');
 redirect('workflow.php?request='.rawurlencode($id));
 }
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof InvalidArgumentException?$e->getMessage():'Aktion fehlgeschlagen.';}
$r=null;$w=[];$quotes=[];$order=null;$files=[];$prototypes=[];$remaining=0;$invoice=false;
if($id!==''){
 $q=$db->prepare('SELECT * FROM requests WHERE request_id=?');$q->execute([$id]);$r=$q->fetch();
 if($r){
 foreach(['hp_workflow'=>'w','hp_quotes'=>'quotes','hp_orders'=>'order','hp_prototypes'=>'prototypes','hp_project_files'=>'files'] as $table=>$var){$q=$db->prepare("SELECT * FROM $table WHERE request_id=?".(in_array($var,['quotes','prototypes','files'],true)?' ORDER BY id DESC':''));$q->execute([$id]);$$var=in_array($var,['quotes','prototypes','files'],true)?$q->fetchAll():($q->fetch()?:null);}
 if($order){$q=$db->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM hp_payments WHERE order_id=?');$q->execute([$order['id']]);$remaining=(int)$order['total_cents']-(int)$q->fetchColumn();$q=$db->prepare('SELECT 1 FROM hp_invoices i WHERE i.order_id=? AND NOT EXISTS (SELECT 1 FROM hp_invoice_cancellations c WHERE c.invoice_id=i.id)');$q->execute([$order['id']]);$invoice=(bool)$q->fetchColumn();}
 }
}
if($id!==''&&!$r&&$error===''){http_response_code(404);exit('Vorgang nicht gefunden.');}
$limits=hp_project_limits($db);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT Vorgang</title><link rel="stylesheet" href="admin.css?v=2.3"><link rel="manifest" href="manifest.webmanifest"><script defer src="admin-app.js?v=2.2"></script><script defer src="quote-editor.js"></script></head><body><main><header><strong class="brand">HEROPRINT · 2.1</strong><a href="./">Vorgangsliste</a></header><?php require __DIR__.'/components/navigation.php';hp_admin_nav('requests');?>
<?php if($error):?><p class="error" role="alert"><?=h($error)?></p><?php endif;?>
<?php if(!$r):?><h1>Neuer Vorgang</h1><section class="panel"><form method="post"><?=token()?><label>Name<input name="name" required maxlength="480"></label><label>Telefon<input name="phone" type="tel" maxlength="80"></label><label>E-Mail (optional)<input name="email" type="email"></label><label>Kontaktkanal<select name="channel"><option value="visit">Persönlich</option><option value="phone">Telefon</option><option value="email">E-Mail</option><option value="other">Sonstiges</option></select></label><label>Projekt<textarea name="project" required></textarea></label><label>Einstieg<select name="development"><option value="none">Anfrage</option><option value="cad">CAD</option><option value="prototype">Prototyp</option></select></label><button name="action" value="new">Vorgang anlegen</button></form></section>
<?php else:?><h1><?=h($id)?> · <?=h($r['name'])?></h1><p class="project"><?=h($r['project'])?></p><section class="panel"><h2>Nächster Schritt</h2><p><?=h(hp_workflow_next($r,$w,$quotes[0]??null,$order,$remaining,$invoice))?></p><p><?=h($r['email'])?> <?php if($r['phone']):?> · <a href="tel:<?=h(preg_replace('/[^0-9+]/','',$r['phone']))?>"><?=h($r['phone'])?></a><?php endif;?></p><nav class="section-tabs"><a href="#workflow">Workflow</a><a href="#prototypes">Prototypen</a><a href="#files">Dateien</a><a href="#commercial">Kaufmännisch</a><a href="#communication">E-Mails</a></nav></section>
<section class="panel" id="workflow"><h2>Workflow</h2><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><label>Telefon<input type="tel" name="phone" value="<?=h($r['phone'])?>"></label><label>E-Mail<input type="email" name="email" value="<?=h($r['email'])?>" maxlength="254"></label><?php foreach(hp_workflow_options() as $key=>$options):?><?php if($key==='handover'):?><input type="hidden" name="handover" value="<?=h($w['handover']??'open')?>"><?php endif;?><label><?=h(['development'=>'Entwicklung','production'=>'Produktion','handover'=>'Übergabe','delivery_method'=>'Lieferart','payment_terms'=>'Zahlungszeitpunkt'][$key])?><select name="<?=h($key)?>" <?=$key==='handover'?'disabled':''?>><?php foreach($options as $v=>$label):?><option value="<?=h($v)?>" <?=($w[$key]??array_key_first($options))===$v?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></label><?php endforeach;?><button name="action" value="workflow" <?= $r['archived']?'disabled':''?>>Speichern</button></form></section>
<section class="panel" id="prototypes"><h2>Prototypen</h2><?php foreach(array_merge($prototypes,[['id'=>0,'label'=>'','status'=>'planned','notes'=>'','grams'=>0,'print_minutes'=>0,'cad_minutes'=>0]]) as $p):?><details <?=!$p['id']?'':'open'?>><summary><?=h($p['label']?:'Neuen Prototyp anlegen')?></summary><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><input type="hidden" name="prototype_id" value="<?=h($p['id'])?>"><label>Bezeichnung<input name="label" required maxlength="100" value="<?=h($p['label'])?>"></label><label>Status<select name="prototype_status"><?php foreach(['planned'=>'Geplant','printed'=>'Gedruckt','review'=>'Kundenprüfung','change'=>'Änderung','approved'=>'Freigegeben'] as $v=>$label):?><option value="<?=h($v)?>" <?=$v===$p['status']?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></label><label>Notizen<textarea name="notes"><?=h($p['notes'])?></textarea></label><?php foreach(['grams'=>'Material (g)','print_minutes'=>'Druckzeit (min)','cad_minutes'=>'CAD (min)'] as $k=>$label):?><label><?=h($label)?><input type="number" min="0" max="1000000" name="<?=h($k)?>" value="<?=h((int)$p[$k])?>" required></label><?php endforeach;?><button name="action" value="prototype" <?=$r['archived']?'disabled':''?>>Speichern</button></form></details><?php endforeach;?></section>
<section class="panel" id="files"><h2>Dateien</h2><?php foreach($files as $file):?><p><?=h($file['original_name'])?> · <?=h($file['bytes'])?> Bytes · <?=$file['inbound_mail_id']?'E-Mail-Anhang · ':''?> <?=h(['quarantine'=>'Quarantäne','scanning'=>'Wird geprüft','approved'=>'Freigegeben','blocked'=>'Gesperrt','error'=>'Prüffehler'][$file['status']]??$file['status'])?> <?php if($file['status']==='approved'&&$file['scanned_at']):?><a href="file-download.php?id=<?=h($file['id'])?>&amp;request=<?=h($id)?>">Download</a><?php endif;?></p><?php endforeach;?><p>Max. <?=h($limits['count'])?> Dateien, <?=h($limits['mb'])?> MB je Datei, <?=h($limits['total'])?> MB gesamt. Dateien bleiben bis zur Sicherheitsfreigabe gesperrt.</p><form method="post" enctype="multipart/form-data"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><label>Dateien<input name="files[]" type="file" multiple required accept=".stl,.obj,.step,.stp,.iges,.igs,.jpg,.jpeg,.png,.webp,.pdf"></label><label><input type="checkbox" name="scan_notice" value="1" required> Ich bin zur Verarbeitung berechtigt. Dateien können nach Freigabe der VirusTotal-Konfiguration zur Sicherheitsprüfung an VirusTotal übertragen werden. Vertrauliche Dateien nur nach entsprechender Berechtigung einreichen.</label><button name="action" value="upload" <?=$r['archived']?'disabled':''?>>In Quarantäne hochladen</button></form></section>
<section class="panel" id="commercial"><h2>Angebote, Auftrag und Finanzen</h2><?php foreach($quotes as $quote):?><p><a href="quotes.php?quote=<?=h($quote['id'])?>"><?=h($quote['quote_number'])?></a> · <?=euro((int)$quote['total_cents'])?> · <?=h($quote['status'])?></p><?php endforeach;?><?php if(!$order&&!$r['archived']):?><form method="post" action="quotes.php"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><input type="hidden" name="workspace" value="1"><button name="action" value="new">Angebot erstellen</button></form><?php endif;?><?php if($order):?><p><?=h($order['order_number'])?> · <?=euro((int)$order['total_cents'])?> · Offen <?=euro($remaining)?></p><p><a href="orders.php?order=<?=h($order['id'])?>">Auftrag bearbeiten</a> · <a href="processing.php?order=<?=h($order['id'])?>">Zahlung, Rechnung, Versand</a></p><?php endif;?></section>
<?php if(!$r['archived']&&!$order&&$quotes):?><section class="panel"><h2>Manuelle Beauftragung</h2><details><summary>Persönlichen oder telefonischen Auftrag dokumentieren</summary><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><label>Angebot<select name="quote"><?php foreach($quotes as $v):?><option value="<?=h($v['id'])?>"><?=h($v['quote_number'])?> · <?=euro((int)$v['total_cents'])?></option><?php endforeach;?></select></label><label>Beauftragung über<select name="accept_channel"><option value="visit">Persönlich</option><option value="phone">Telefon</option><option value="email">E-Mail</option></select></label><label>Nachweis / vereinbarter Umfang<textarea name="evidence" required maxlength="2000"></textarea></label><h3>Rechnungsanschrift (bei Versand zugleich Lieferanschrift)</h3><?php foreach(['first_name'=>'Vorname','last_name'=>'Nachname','company'=>'Firma (optional)','street'=>'Straße','house_number'=>'Hausnummer','postal_code'=>'PLZ','city'=>'Ort'] as $k=>$label):?><label><?=h($label)?><input name="address[<?=h($k)?>]" <?=$k==='company'?'':'required'?>></label><?php endforeach;?><label>Lieferart<select name="delivery"><option value="pickup">Abholung</option><option value="shipping">Versand</option></select></label><label>Zahlungszeitpunkt<select name="payment"><option value="pickup">Bei Abholung</option><option value="later">Nachträglich</option><option value="prepaid">Vorkasse</option><option value="partial">Teilzahlung</option></select></label><label>Modus<select name="mode"><option value="test">Testauftrag</option><option value="live">Echter Auftrag</option></select></label><label><input type="checkbox" name="confirmed" value="1" required> Tatsächliche verbindliche Beauftragung und vereinbarte Konditionen bestätigt.</label><button name="action" value="manual_order">Auftrag dokumentieren</button></form></details></section><?php endif;?>
<?php if($order&&!$r['archived']&&!in_array($order['status'],['cancelled','completed'],true)):?><section class="panel"><h2>Übergabe & Abschluss</h2><?php if(($w['delivery_method']??'')==='pickup'):?><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><input type="hidden" name="booking_key" value="<?=h(bin2hex(random_bytes(32)))?>"><?php if(($w['handover']??'')==='ready'):?><input type="hidden" name="handover_action" value="collected"><?php if($remaining>0):?><label><input type="checkbox" name="cash_received" value="1"> Tatsächlich erhaltene offene Summe <?=euro($remaining)?> bar buchen</label><?php endif;?><button name="action" value="pickup">Abholung bestätigen</button><?php elseif(($w['handover']??'')==='collected'):?><p>Abgeholt.</p><?php else:?><input type="hidden" name="handover_action" value="ready"><button name="action" value="pickup">Abholbereit markieren</button><?php endif;?></form><?php endif;?><form method="post"><?=token()?><input type="hidden" name="request" value="<?=h($id)?>"><button name="action" value="complete">Vorgang abschließen</button></form><small>Abschluss nach Übergabe, gültiger Rechnung und ausgeglichenem Zahlungssaldo.</small></section><?php endif;?>
<?php if(!$r['archived']):?>
<section class="panel" id="compose"><h2>Nachricht schreiben</h2><?php if(filter_var($r['email'],FILTER_VALIDATE_EMAIL)):?><form method="post" action="quotes.php"><?=token()?><input type="hidden" name="workspace" value="1"><input type="hidden" name="request" value="<?=h($id)?>"><label>Betreff<input name="subject" required maxlength="150"></label><label>Nachricht<textarea name="body" required maxlength="5000"></textarea></label><button name="action" value="message">E-Mail senden</button></form><?php else:?><p>Keine E-Mail-Adresse hinterlegt.</p><?php endif;?></section>
<?php endif;?>
<?php
// Isolate presentation variables from workflow request ID and other objects.
(function(PDO $db,array $config,array $quotes,?array $order,bool $archived):void{
 require_once dirname(__DIR__).'/lib/customer_portal.php';
 require_once dirname(__DIR__).'/lib/order_processing.php';
 require_once dirname(__DIR__).'/lib/billing_extra.php';
 $settings=$db->query('SELECT setting_key,setting_value FROM hp_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
 $materials=$db->query('SELECT * FROM hp_materials ORDER BY name')->fetchAll();
 $quote=$quotes[0]??null;
 if($order){$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=?');$q->execute([$order['quote_id']]);$quote=$q->fetch()?:null;}
 if($quote&&!$archived){
 $qid=(int)$quote['id'];$q=$db->prepare('SELECT * FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$qid]);$items=$q->fetchAll();
 $q=$db->prepare('SELECT decision FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$qid]);$quoteDecision=$q->fetchColumn();
 $q=$db->prepare('SELECT * FROM hp_portal_terms WHERE quote_id=?');$q->execute([$qid]);$terms=$q->fetch();
 require __DIR__.'/components/workspace-quote.php';
 if(!$order)require __DIR__.'/components/workspace-order.php';
 }
 if($order&&!$archived){
 $quote=null;$oid=(int)$order['id'];require __DIR__.'/components/workspace-order.php';
 $id=$oid;$o=$order;$balance=hp_payment_balance($db,$id);
 foreach(['hp_invoices'=>'invoice','hp_shipments'=>'shipment','hp_payments'=>'payments','hp_payment_requests'=>'advance'] as $table=>$var){$q=$db->prepare("SELECT * FROM $table WHERE order_id=?");$q->execute([$id]);$$var=$var==='payments'?$q->fetchAll():$q->fetch();}
 $q=$db->prepare('SELECT c.* FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id WHERE i.order_id=?');$q->execute([$id]);$cancel=$q->fetch();
 $today=(new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
 require __DIR__.'/components/workspace-processing.php';
 }
})($db,$config,$quotes,$order,(bool)$r['archived']);
?>
<?php require __DIR__.'/components/conversation.php';hp_admin_conversation($db,$id);?><p><a href="index.php?request=<?=h($id)?>">Anfragedetails und Verlauf</a></p><?php endif;?></main></body></html>
