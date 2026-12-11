<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once dirname(__DIR__).'/lib/customer_portal.php';
$sections=['company'=>'Unternehmen & Preise','portal'=>'Kundenportal','billing'=>'Rechnung & Zahlung','push'=>'Push & Scheduler','files'=>'Dateien & Sicherheit'];
$section=g('section');if(!isset($sections[$section]))$section='company';
if($section==='push')redirect('notifications.php');
$error='';
try{
 $settings=$db->query('SELECT setting_key,setting_value FROM hp_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
 $materials=$db->query('SELECT * FROM hp_materials ORDER BY name')->fetchAll();
 if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf();$action=p('action');
 if($action==='settings'){
  $db->beginTransaction();
  foreach(['material_cents_kg','print_cents_hour','cad_cents_hour'] as $k){$value=cents(p($k));$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$value,$k]);}
  foreach(['issuer_name','issuer_address','tax_note'] as $k){$v=p($k);if(strlen($v)>255)throw new InvalidArgumentException('Text zu lang.');$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);}
  $days=filter_var(p('valid_days'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);if(!$days)throw new InvalidArgumentException('Gültigkeit ungültig.');
  $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='valid_days'")->execute([$days]);$db->commit();redirect('settings.php?section=company&saved=1');
 }
 if($action==='material'){
  $name=p('name');if($name===''||strlen($name)>100)throw new InvalidArgumentException('Materialname ungültig.');
  $db->prepare('INSERT INTO hp_materials(name,cents_kg) VALUES (?,?) ON DUPLICATE KEY UPDATE cents_kg=VALUES(cents_kg)')->execute([$name,cents(p('price'))]);redirect('settings.php?section=company&saved=1');
 }

  if($action==='portal_settings'){
   $enabled=p('enabled')==='1'?'1':'0';$privacy=p('privacy');$legal=p('legal');$testEmail=p('test_email');$live=p('live')==='1'?'1':'0';if($testEmail!==''&&(!filter_var($testEmail,FILTER_VALIDATE_EMAIL)||strlen($testEmail)>254))throw new InvalidArgumentException('Test-E-Mail ungültig.');if($enabled==='1'&&$live==='0'&&$testEmail==='')throw new InvalidArgumentException('Bitte eigene Test-E-Mail hinterlegen.');
   foreach([$privacy,$legal] as $url)if($url!==''&&(!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https'||strlen($url)>255))throw new InvalidArgumentException('Bitte gültige HTTPS-Links eingeben.');
   if($enabled==='1'&&(($live==='1'&&($privacy===''||$legal===''||p('reviewed')!=='1'))||empty($settings['issuer_name'])||empty($settings['issuer_address'])||empty($settings['tax_note'])))throw new InvalidArgumentException('Bitte Rechtsinformationen und Unternehmensdaten vervollständigen und prüfen.');
   $db->beginTransaction();$q=$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?');foreach(['portal_enabled'=>$enabled,'portal_privacy_url'=>$privacy,'portal_legal_url'=>$legal,'portal_test_email'=>$testEmail,'portal_live'=>$live] as $k=>$v)$q->execute([$v,$k]);$db->commit();redirect('settings.php?section=portal&saved=1');
  }

 if($action==='invoice_settings'){
 $keys=['invoice_tax_id','bank_holder','bank_iban','bank_bic','paypal_email'];$db->beginTransaction();
 foreach($keys as $k){$v=p($k);if(strlen($v)>255||preg_match('/[\r\n]/',$v))throw new InvalidArgumentException('Eingabe ungültig.');$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);}
 $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='invoice_live_enabled'")->execute([p('live')==='1'&&p('reviewed')==='1'&&p('invoice_tax_id')!==''?'1':'0']);$db->commit();redirect('settings.php?section=billing&saved=1');
 }

 if($action==='file_settings'){
 $db->beginTransaction();foreach(['upload_max_mb'=>100,'upload_max_files'=>10,'upload_total_mb'=>250] as $k=>$max){$v=filter_var(p($k),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]]);if(!$v)throw new InvalidArgumentException('Upload-Grenze ungültig.');$db->prepare('UPDATE hp_settings SET setting_value=? WHERE setting_key=?')->execute([$v,$k]);}require_once dirname(__DIR__).'/lib/file_scan.php';
 $public=p('public_upload_enabled')==='1';
 if($public&&(!hp_scan_ready($config)||($config['vt_private_verified']??false)!==true))throw new InvalidArgumentException('VirusTotal muss zuerst lizenziert, konfiguriert und erfolgreich geprüft sein.');
 $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='public_upload_enabled'")->execute([$public?'1':'0']);
 $emailAttachments=p('email_attachment_enabled')==='1';if($emailAttachments&&(!hp_scan_ready($config)||($config['vt_email_processing_authorized']??false)!==true))throw new InvalidArgumentException('E-Mail-Anhang-Verarbeitung und private Scanner-Konfiguration zuerst freigeben.');
 $db->prepare("UPDATE hp_settings SET setting_value=? WHERE setting_key='email_attachment_enabled'")->execute([$emailAttachments?'1':'0']);$db->commit();redirect('settings.php?section=files&saved=1');
 }
 throw new InvalidArgumentException('Unbekannte Einstellung.');
 }
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof InvalidArgumentException?$e->getMessage():'Einstellungen konnten nicht geladen oder gespeichert werden.';http_response_code($e instanceof InvalidArgumentException?400:503);}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>HEROPRINT Einstellungen</title><link rel="stylesheet" href="admin.css?v=2.3"><link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#090e17"><script defer src="admin-app.js?v=2.2"></script></head><body><main><header><strong class="brand">HEROPRINT</strong><a href="dashboard.php">Dashboard</a></header><?php require_once __DIR__.'/components/navigation.php';hp_admin_nav('settings');?><h1>Einstellungen</h1><p>Systemweite Konfiguration und Stammdaten.</p><?php require __DIR__.'/components/settings-nav.php';hp_settings_nav($section);?><?php if($error):?><p class="error" role="alert"><?=h($error)?></p><?php elseif(g('saved')==='1'):?><p class="notice" role="status">Einstellungen gespeichert.</p><?php endif;?>
<?php if(isset($settings,$materials)):if($section==='company'):?>
<h2>Unternehmen &amp; Kalkulation</h2><section class="panel"><form method="post"><?=token()?><div class="quote-grid"><?php foreach(['material_cents_kg'=>'Material €/kg','print_cents_hour'=>'Druck €/h','cad_cents_hour'=>'CAD €/h'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" type="number" step=".01" min="0" required value="<?=h((int)$settings[$k]/100)?>"></label><?php endforeach;?><label>Angebotsgültigkeit (Tage)<input name="valid_days" type="number" min="1" max="365" value="<?=h($settings['valid_days'])?>"></label></div><?php foreach(['issuer_name'=>'Vollständiger Firmenname / Inhaber','issuer_address'=>'Geschäftsanschrift','tax_note'=>'Steuerhinweis (vor Versand prüfen)'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" maxlength="255" value="<?=h($settings[$k]??'')?>"></label><?php endforeach;?><button name="action" value="settings">Speichern</button></form></section><section class="panel"><h2>Materialstammdaten</h2><?php foreach($materials as $m):?><p><?=h($m['name'])?> · <?=euro((int)$m['cents_kg'])?>/kg</p><?php endforeach;?><form method="post"><?=token()?><label>Material<input name="name" required></label><label>Preis €/kg<input name="price" type="number" step=".01" min="0" required></label><button name="action" value="material">Anlegen / aktualisieren</button></form></section>

<?php elseif($section==='portal'):?><section class="panel"><h2>Kundenportal</h2><p>Standardmäßig deaktiviert. Im Testmodus genügen Unternehmensdaten und die eigene Testadresse. Vor dem echten Kundenbetrieb müssen die rechtlichen Informationen und die Angebotsbedingungen geprüft sein.</p><form method="post"><?=token()?><label>Datenschutzerklärung (HTTPS)<input type="url" name="privacy" value="<?=h($settings['portal_privacy_url']??'')?>"></label><label>Vertragsinformationen / Anbieterinformationen (HTTPS)<input type="url" name="legal" value="<?=h($settings['portal_legal_url']??'')?>"></label><label>Eigene Test-E-Mail (im Testmodus einziger erlaubter Empfänger)<input type="email" name="test_email" value="<?=h($settings['portal_test_email']??'')?>"></label><label><input type="checkbox" name="live" value="1" <?=($settings['portal_live']??'0')==='1'?'checked':''?>> Echtbetrieb für alle Kunden freigeben</label><label><input type="checkbox" name="reviewed" value="1"> Rechtsinformationen und Unternehmensdaten für Echtbetrieb geprüft.</label><label><input type="checkbox" name="enabled" value="1" <?=($settings['portal_enabled']??'0')==='1'?'checked':''?>> Kundenportal aktivieren</label><button class="primary" name="action" value="portal_settings">Speichern</button></form></section>
<?php elseif($section==='billing'):?><section class="panel"><h2>Rechnung und Zahlungsdaten</h2><form method="post"><?=token()?><?php foreach(['invoice_tax_id'=>'Steuernummer oder USt-IdNr.','bank_holder'=>'Kontoinhaber','bank_iban'=>'IBAN','bank_bic'=>'BIC','paypal_email'=>'PayPal-E-Mail'] as $k=>$label):?><label><?=h($label)?><input name="<?=h($k)?>" value="<?=h($settings[$k]??'')?>" maxlength="255"></label><?php endforeach;?><p>Bankdaten derzeit nur interne Stammdaten. Echtrechnungen erst nach Prüfung der Pflichtangaben und Korrekturprozesse freigeben.</p><label><input type="checkbox" name="live" value="1" <?=($settings['invoice_live_enabled']??'0')==='1'?'checked':''?>> Echtrechnungen freigeben</label><label><input type="checkbox" name="reviewed" value="1"> Rechnungsanforderungen geprüft</label><button name="action" value="invoice_settings">Speichern</button></form></section>
<?php elseif($section==='files'):?><section class="panel"><h2>Dateien &amp; Sicherheit</h2><form method="post"><?=token()?><?php foreach(['upload_max_mb'=>['MB je Datei',100,50],'upload_max_files'=>['Dateien pro Vorgang',10,5],'upload_total_mb'=>['MB pro Vorgang',250,100]] as $k=>[$label,$max,$default]):?><label><?=h($label)?><input type="number" name="<?=h($k)?>" min="1" max="<?=h($max)?>" value="<?=h($settings[$k]??$default)?>" required></label><?php endforeach;?><label><input type="checkbox" name="public_upload_enabled" value="1" <?=($settings['public_upload_enabled']??'0')==='1'?'checked':''?>> Öffentliche Kunden-Uploads erlauben</label><label><input type="checkbox" name="email_attachment_enabled" value="1" <?=($settings['email_attachment_enabled']??'0')==='1'?'checked':''?>> E-Mail-Anhänge importieren (max. 8 MB, nur eindeutig zugeordnete Nachrichten)</label><button name="action" value="file_settings">Speichern</button></form><p>PHP upload_max_filesize: <?=h(ini_get('upload_max_filesize'))?> · post_max_size: <?=h(ini_get('post_max_size'))?></p><p>VirusTotal Private Scanning: <?=($config['vt_private_enabled']??false)===true?'Konfiguration aktiviert (Funktionsprüfung erforderlich)':'Deaktiviert'?>. Kommerzielle Lizenz und zulässige Datenverarbeitung erforderlich. Direkte Scan-Uploads derzeit maximal 32 MB. Öffentliche Uploads benötigen zusätzlich die geprüfte private Scanner-Konfiguration.</p></section><?php endif;endif;?></main></body></html>
