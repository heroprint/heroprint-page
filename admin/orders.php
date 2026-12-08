<?php
declare(strict_types=1);
try{
 require __DIR__.'/bootstrap.php';require dirname(__DIR__).'/lib/customer_portal.php';require dirname(__DIR__).'/lib/order_mail.php';
 $settings=hp_portal_settings($db);$qid=(int)g('quote');$oid=(int)g('order');$error='';
 if($_SERVER['REQUEST_METHOD']==='POST'){
  csrf();$action=p('action');$qid=(int)p('quote');$oid=(int)p('order');
  if($action==='portal_settings'){
   $enabled=p('enabled')==='1'?'1':'0';$privacy=p('privacy');$legal=p('legal');
   foreach([$privacy,$legal] as $url)if($url!==''&&(!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https'||strlen($url)>255))throw new InvalidArgumentException('Bitte gültige HTTPS-Links eingeben.');
   if($enabled==='1'&&($privacy===''||$legal===''||p('reviewed')!=='1'||empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note'])))throw new InvalidArgumentException('Bitte Rechtsinformationen und Unternehmensdaten vervollständigen und prüfen.');
   $db->beginTransaction();$q=$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?');foreach(['portal_enabled'=>$enabled,'portal_privacy_url'=>$privacy,'portal_legal_url'=>$legal] as $k=>$v)$q->execute([$v,$k]);$db->commit();redirect('orders.php');
  }
  if(in_array($action,['terms','link'],true)){
   $db->beginTransaction();$q=$db->prepare('SELECT * FROM hp_quotes WHERE id=? FOR UPDATE');$q->execute([$qid]);$quote=$q->fetch();if(!$quote)throw new InvalidArgumentException('Angebot nicht gefunden.');
   $q=$db->prepare('SELECT archived FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$quote['request_id']]);if((int)$q->fetchColumn()!==0)throw new InvalidArgumentException('Anfrage archiviert.');
   $q=$db->prepare('SELECT 1 FROM hp_orders WHERE request_id=?');$q->execute([$quote['request_id']]);if($q->fetchColumn())throw new InvalidArgumentException('Anfrage bereits beauftragt.');
   if($action==='terms'){
    if($quote['status']!=='draft')throw new InvalidArgumentException('Bedingungen können nur im Entwurf geändert werden. Neue Version erstellen.');
    $terms=[];foreach(['delivery','payment','withdrawal'] as $k){$v=p($k);if($v===''||!preg_match('//u',$v)||mb_strlen($v)>10000)throw new InvalidArgumentException('Bitte alle Vertragsbedingungen ausfüllen.');$terms[]=$v;}
    if(p('reviewed')!=='1')throw new InvalidArgumentException('Bitte Preis und Bedingungen prüfen.');
    $db->prepare('INSERT INTO hp_portal_terms(quote_id,delivery,payment,withdrawal) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE delivery=VALUES(delivery),payment=VALUES(payment),withdrawal=VALUES(withdrawal)')->execute([$qid,...$terms]);$db->commit();redirect('orders.php?quote='.$qid);
   }
   if($quote['status']!=='sent'||$quote['delivery_status']!=='sent'||!$quote['pdf_snapshot'])throw new InvalidArgumentException('Nur erfolgreich versendete Angebote freigeben.');
   if(!hp_portal_enabled_locked($db))throw new InvalidArgumentException('Portal deaktiviert.');
   $link=hp_portal_url(hp_portal_issue_locked($db,$quote,$settings));$db->commit();
   $subject='['.$quote['request_id'].'] Persönlicher Angebotslink '.$quote['quote_number'];$body="Dein persönliches Angebot:\n".$link."\n\nViele Grüße\nHEROPRINT";$status='failed';
   try{hp_portal_mail($config,$quote['recipient_email'],$subject,$body);$status='sent';}catch(Throwable $e){error_log('HEROPRINT portal link mail failed');}
   $db->prepare('INSERT INTO hp_messages(request_id,recipient,subject,body,status) VALUES (?,?,?,?,?)')->execute([$quote['request_id'],$quote['recipient_email'],$subject,'Persönlicher Angebotslink (aus Sicherheitsgründen nicht gespeichert).',$status]);
   $_SESSION['order_flash']=$status==='sent'?'Angebotslink versendet.':'Versand fehlgeschlagen. Link erneut versenden.';redirect('orders.php?quote='.$qid);
  }
  if($action==='retry'){
   $kind=p('kind');if(!in_array($kind,['internal','customer'],true))throw new InvalidArgumentException('Ungültiger Mailtyp.');
   $q=$db->prepare('SELECT internal_mail,customer_mail FROM hp_orders WHERE id=?');$q->execute([$oid]);$o=$q->fetch();if(!$o)throw new InvalidArgumentException('Auftrag fehlt.');hp_order_notify($db,$config,$oid,$kind,$o[$kind.'_mail']==='failed');redirect('orders.php?order='.$oid);
  }
  if($action==='order_status'){
   $status=p('status');$map=['accepted'=>'Angebot angenommen','production'=>'In Produktion','shipped'=>'Versendet','completed'=>'Abgeschlossen','cancelled'=>'Storniert'];if(!isset($map[$status]))throw new InvalidArgumentException('Status ungültig.');
   $db->beginTransaction();$q=$db->prepare('SELECT request_id FROM hp_orders WHERE id=? FOR UPDATE');$q->execute([$oid]);$request=$q->fetchColumn();if(!$request)throw new InvalidArgumentException('Auftrag fehlt.');
   $db->prepare('UPDATE hp_orders SET status=? WHERE id=?')->execute([$status,$oid]);$db->prepare('UPDATE requests SET status=? WHERE request_id=?')->execute([$map[$status],$request]);$db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$request,'Auftragsstatus: '.$map[$status]]);$db->commit();redirect('orders.php?order='.$oid);
  }
  throw new InvalidArgumentException('Unbekannte Aktion.');
 }
 $flash=$_SESSION['order_flash']??'';unset($_SESSION['order_flash']);
 $quote=null;$terms=null;$order=null;
 if($qid){$q=$db->prepare('SELECT id,quote_number,status,delivery_status,total_cents FROM hp_quotes WHERE id=?');$q->execute([$qid]);$quote=$q->fetch();$q=$db->prepare('SELECT delivery,payment,withdrawal FROM hp_portal_terms WHERE quote_id=?');$q->execute([$qid]);$terms=$q->fetch();}
 if($oid){$q=$db->prepare('SELECT * FROM hp_orders WHERE id=?');$q->execute([$oid]);$order=$q->fetch();}
 $list=$db->query('SELECT id,order_number,request_id,total_cents,status,accepted_at,internal_mail,customer_mail FROM hp_orders ORDER BY id DESC LIMIT 200')->fetchAll();
 $stats=$db->query("SELECT COUNT(*) n,COALESCE(SUM(CASE WHEN status<>'cancelled' THEN total_cents ELSE 0 END),0) total FROM hp_orders")->fetch();
 $open=$db->query("SELECT COUNT(*) n,COALESCE(SUM(q.total_cents),0) total FROM hp_quotes q JOIN hp_customer_tokens t ON t.quote_id=q.id JOIN requests r ON r.request_id=q.request_id LEFT JOIN hp_quote_decisions d ON d.quote_id=q.id WHERE q.delivery_status='sent' AND t.revoked_at IS NULL AND t.expires_at>=UTC_TIMESTAMP() AND r.archived=0 AND d.quote_id IS NULL")->fetch();
}catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();error_log('HEROPRINT orders: '.get_class($e));http_response_code($e instanceof InvalidArgumentException?400:503);exit($e instanceof InvalidArgumentException?h($e->getMessage()):'Auftragsmodul nicht verfügbar. Migration prüfen.');}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT Aufträge</title><link rel="stylesheet" href="admin.css"></head><body><main><header><div><strong class="brand">HEROPRINT</strong><small>PROJECT MANAGEMENT · 1.2</small></div><a href="./">Zur Anfrageverwaltung</a></header><nav class="management-nav"><a href="./">Anfragen</a><a href="quotes.php">Angebote</a><a href="orders.php" aria-current="page">Aufträge</a><a href="quotes.php?view=customers">Kunden</a><a href="quotes.php?view=messages">Kommunikation</a><a href="quotes.php?view=settings">Einstellungen</a></nav>
<h1>Aufträge</h1><?php if($flash):?><p class="notice"><?=h($flash)?></p><?php endif;?>
<div class="stats"><?php foreach([['Aufträge',$stats['n']],['Auftragswert (ohne Storno)',euro((int)$stats['total'])],['Offene Portalangebote',$open['n']],['Offener Angebotswert',euro((int)$open['total'])]] as $v):?><div class="panel"><b><?=h($v[1])?></b><small><?=h($v[0])?></small></div><?php endforeach;?></div>
<?php if($quote):?><section class="panel"><h2>Portalbedingungen · <?=h($quote['quote_number'])?></h2><p><?=euro((int)$quote['total_cents'])?> · <a href="quotes.php?quote=<?=h($qid)?>">Angebot öffnen</a></p>
<?php if($quote['status']==='draft'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><?php foreach(['delivery'=>'Lieferzeit, Lieferart und Versandkosten (im Gesamtpreis enthalten)','payment'=>'Zahlungsbedingungen','withdrawal'=>'Für dieses Angebot geltende Widerrufsinformationen'] as $k=>$label):?><label><?=h($label)?><textarea name="<?=h($k)?>" required rows="5" maxlength="10000"><?=h($terms[$k]??'')?></textarea></label><?php endforeach;?><label><input type="checkbox" name="reviewed" value="1" required> Preis, Leistungsumfang und rechtliche Informationen für dieses Angebot geprüft.</label><button class="primary" name="action" value="terms">Bedingungen speichern</button></form>
<?php else:?><p>Versendete Angebote bleiben unverändert. Für neue Bedingungen bitte eine neue Angebotsversion erstellen.</p><?php if($terms&&$quote['delivery_status']==='sent'):?><form method="post"><?=token()?><input type="hidden" name="quote" value="<?=h($qid)?>"><button name="action" value="link">Neuen persönlichen Link per E-Mail senden (alter Link erlischt)</button></form><?php endif;?><?php endif;?></section><?php endif;?>
<?php if($order):?><section class="panel"><h2><?=h($order['order_number'])?></h2><p><?=euro((int)$order['total_cents'])?> · <?=h($order['customer_email'])?> · <a href="quotes.php?quote=<?=h($order['quote_id'])?>">Angebot ansehen</a></p><div class="quote-grid"><?php foreach(['shipping_address'=>'Lieferanschrift','billing_address'=>'Rechnungsanschrift'] as $k=>$label):?><div><h3><?=h($label)?></h3><p class="project"><?=h(hp_address_text(json_decode($order[$k],true,512,JSON_THROW_ON_ERROR)))?></p></div><?php endforeach;?></div><h3>Anmerkungen</h3><p class="project"><?=h($order['customer_note'])?></p><form method="post"><?=token()?><input type="hidden" name="order" value="<?=h($oid)?>"><label>Auftragsstatus<select name="status"><?php foreach(['accepted'=>'Angenommen','production'=>'In Produktion','shipped'=>'Versendet','completed'=>'Abgeschlossen','cancelled'=>'Storniert'] as $k=>$label):?><option value="<?=h($k)?>" <?=$order['status']===$k?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></label><button name="action" value="order_status">Status speichern</button></form><h3>Benachrichtigungen</h3><?php foreach(['internal'=>'HEROPRINT','customer'=>'Kunde'] as $k=>$label):?><p><?=h($label)?>: <?=h($order[$k.'_mail'])?></p><?php if(in_array($order[$k.'_mail'],['failed','pending'],true)):?><form method="post"><?=token()?><input type="hidden" name="order" value="<?=h($oid)?>"><input type="hidden" name="kind" value="<?=h($k)?>"><button name="action" value="retry">Erneut senden</button></form><?php endif;endforeach;?></section><?php endif;?>
<section class="panel"><h2>Auftragsliste</h2><?php foreach($list as $o):?><p><a href="orders.php?order=<?=h($o['id'])?>"><?=h($o['order_number'])?></a> · <?=h($o['request_id'])?> · <?=euro((int)$o['total_cents'])?> · <?=h($o['status'])?> · <?=h($o['accepted_at'])?> UTC</p><?php endforeach;?><?php if(!$list):?><p>Noch keine Aufträge.</p><?php endif;?></section>
<section class="panel"><h2>Kundenportal konfigurieren</h2><p>Standardmäßig deaktiviert. Vor dem echten Kundenbetrieb müssen die rechtlichen Informationen und die Angebotsbedingungen geprüft sein.</p><form method="post"><?=token()?><label>Datenschutzerklärung (HTTPS)<input type="url" name="privacy" value="<?=h($settings['portal_privacy_url']??'')?>"></label><label>Vertragsinformationen / Anbieterinformationen (HTTPS)<input type="url" name="legal" value="<?=h($settings['portal_legal_url']??'')?>"></label><label><input type="checkbox" name="reviewed" value="1"> Rechtsinformationen und Unternehmensdaten geprüft.</label><label><input type="checkbox" name="enabled" value="1" <?=($settings['portal_enabled']??'0')==='1'?'checked':''?>> Kundenportal aktivieren</label><button class="primary" name="action" value="portal_settings">Speichern</button></form></section></main></body></html>
