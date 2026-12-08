<?php
declare(strict_types=1);
if(($_GET['view']??'')==='order'){ini_set('display_errors','0');try{require dirname(__DIR__).'/lib/order_status_page.php';}catch(Throwable $e){error_log('HEROPRINT order dispatch: '.get_class($e));http_response_code(503);echo 'Auftragsstatus derzeit nicht verfügbar. Bitte kontaktiere info@heroprint.de.';}exit;}
ini_set('display_errors','0');
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit('HTTPS erforderlich.');}
session_name('HEROPRINTCUSTOMER');ini_set('session.use_strict_mode','1');session_set_cookie_params(['lifetime'=>0,'path'=>'/angebot/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
function h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function p(string $k):string{return is_string($_POST[$k]??null)?trim($_POST[$k]):'';}
function money($v):string{return number_format((int)$v/100,2,',','.').' €';}
function address_fields(string $prefix,bool $required):void{
 $labels=['first_name'=>'Vorname','last_name'=>'Nachname','company'=>'Firma (optional)','street'=>'Straße','house_number'=>'Hausnummer','extra'=>'Adresszusatz (optional)','postal_code'=>'PLZ','city'=>'Ort'];
 foreach($labels as $key=>$label){$v=is_array($_POST[$prefix]??null)?($_POST[$prefix][$key]??''):'';echo '<label>'.h($label).'<input name="'.h($prefix.'['.$key.']').'" maxlength="150" value="'.h(is_string($v)?$v:'').'" '.($required&&!in_array($key,['company','extra'],true)?'required':'').'></label>';}
 echo '<p>Land: Deutschland</p>';
}
try{
 require dirname(__DIR__).'/lib/database.php';require dirname(__DIR__).'/lib/customer_portal.php';require dirname(__DIR__).'/lib/order_mail.php';
 $config=require dirname(__DIR__,2).'/heroprint-private/contact-config.php';$db=hp_db($config);
 if((hp_portal_settings($db)['portal_enabled']??'0')!=='1')throw new InvalidArgumentException('Kundenportal derzeit nicht verfügbar.');
 if(isset($_GET['token'])){
  $candidate=is_string($_GET['token'])?$_GET['token']:'';
  hp_portal_load($db,$candidate);session_regenerate_id(true);$_SESSION=['token'=>$candidate,'csrf'=>bin2hex(random_bytes(32))];header('Location: /angebot/index.php'.(($_GET['intent']??'')==='decline'?'?intent=decline#decline':''),true,303);exit;
 }
 $token=$_SESSION['token']??'';$row=hp_portal_load($db,$token);$error='';
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!hash_equals($_SESSION['csrf']??'!',p('csrf'))){http_response_code(403);exit('Sitzung ungültig.');}
  try{
   $action=p('action');if($action==='accepted'&&p('confirm')!=='1')throw new InvalidArgumentException('Bitte bestätige die angezeigten Vertragsinformationen.');
   $shipping=is_array($_POST['shipping']??null)?$_POST['shipping']:[];$billing=p('different')==='1'?(is_array($_POST['billing']??null)?$_POST['billing']:[]):$shipping;
   $result=hp_portal_decide($db,$token,$action,$shipping,$billing,p('note'));
   if($result['created']&&$action==='accepted'){
    $statusUrl=null;
    try{
     require_once dirname(__DIR__).'/lib/order_processing.php';
     $statusUrl=hp_order_access_issue($db,(int)$result['order_id']);
     $_SESSION['order_status_url']=$statusUrl;
    }catch(Throwable $e){error_log('HEROPRINT initial status link: '.get_class($e));}
    session_write_close();
    foreach(['internal','customer'] as $kind){try{hp_order_notify($db,$config,$result['order_id'],$kind,false,$statusUrl);}catch(Throwable $e){error_log('HEROPRINT notification persistence failed');}}
   }
   header('Location: /angebot/index.php',true,303);exit;
  }catch(InvalidArgumentException $e){$error=$e->getMessage();}
 }
 if(gmdate('Y-m-d H:i:s')>$row['expires_at']||$row['archived']||$row['status']!=='sent'||$row['delivery_status']!=='sent')throw new InvalidArgumentException('Angebot derzeit nicht verfügbar.');
 $q=$db->prepare('SELECT label,quantity,unit_cents,total_cents FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$row['id']]);$items=$q->fetchAll();$c=$row['contract'];$statusUrl=null;
 if($row['decision']==='accepted'&&$row['order_number']&&isset($_SESSION['order_status_url'])){
  require_once dirname(__DIR__).'/lib/order_processing.php';
  $statusUrl=hp_order_confirmation_link($db,$_SESSION['order_status_url'],$row['order_number']);
 }
 if(isset($_GET['pdf'])){$q=$db->prepare('SELECT pdf_snapshot FROM hp_quotes WHERE id=?');$q->execute([$row['id']]);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="Angebot.pdf"');echo $q->fetchColumn();exit;}
}catch(Throwable $e){if(!($e instanceof InvalidArgumentException))error_log('HEROPRINT portal: '.get_class($e));http_response_code($e instanceof InvalidArgumentException?404:503);exit('Angebotslink nicht verfügbar. Bitte kontaktiere info@heroprint.de.');}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT – Dein Angebot</title><link rel="stylesheet" href="portal.css"></head><body><main><header><strong>HEROPRINT</strong><small>3D-DRUCK · CAD · KLEINSERIE</small></header>
<?php if($row['decision']):?><section><h1><?= $row['decision']==='accepted'?(!empty($c['test_mode'])?'Testbestellung gespeichert!':'Vielen Dank für deine Bestellung!'):'Angebot abgelehnt' ?></h1><?php if($row['order_number']):?><p>Deine Auftragsnummer: <b><?=h($row['order_number'])?></b></p><p>Deine Bestellung wurde gespeichert.</p><?php if($statusUrl!==null):?><p>Hier kannst du direkt den aktuellen Bearbeitungsstand, Zahlungen und verfügbare Dokumente einsehen.</p><a class="status-button" href="<?=h($statusUrl)?>">Auftragsstatus ansehen</a><p>Den persönlichen Link erhältst du auch mit der Auftragsbestätigung per E-Mail.</p><?php else:?><p>Deinen persönlichen Statuslink findest du in deiner Auftragsbestätigung per E-Mail.</p><?php endif;?><p>Bei Rückfragen kontaktiere info@heroprint.de.</p><?php endif;?></section>
<?php else:?><h1>Dein persönliches Angebot</h1><?php if(!empty($c['test_mode'])):?><p class="error">TESTMODUS – nur für interne Tests, keine echte Bestellung.</p><?php endif;?><section><p><?=h($row['quote_number'])?> · Version <?=h($row['version'])?> · gültig bis <?=h($row['valid_until'])?></p><div class="scroll"><table><thead><tr><th>Leistung</th><th>Menge</th><th>Einzelpreis</th><th>Gesamt</th></tr></thead><tbody><?php foreach($items as $i):?><tr><td><?=h($i['label'])?></td><td><?=h($i['quantity'])?></td><td><?=money($i['unit_cents'])?></td><td><?=money($i['total_cents'])?></td></tr><?php endforeach;?></tbody></table></div><h2>Gesamtbetrag: <?=money($row['total_cents'])?></h2><p><?=h($c['tax_note'])?></p><p><a href="?pdf=1">PDF-Angebot herunterladen</a></p></section>
<?php if($error):?><p class="error" role="alert"><?=h($error)?></p><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><section><h2>Lieferanschrift</h2><div class="grid"><?php address_fields('shipping',true);?></div></section><section><h2>Rechnungsanschrift</h2><label class="check"><input type="checkbox" name="different" value="1" <?=p('different')==='1'?'checked':''?>> Abweichende Rechnungsanschrift (falls gewählt, alle Pflichtfelder unten ausfüllen)</label><details <?=p('different')==='1'?'open':''?>><summary>Abweichende Anschrift eingeben</summary><div class="grid"><?php address_fields('billing',false);?></div></details><label>Anmerkungen (optional)<textarea name="note" maxlength="2000"><?=h(p('note'))?></textarea></label></section>
<section><h2>Vertragsinformationen</h2><p><?=h($c['issuer_name'])?> · <?=h($c['issuer_address'])?></p><h3>Lieferung und Versandkosten</h3><p class="pre"><?=h($c['delivery'])?></p><h3>Zahlungsbedingungen</h3><p class="pre"><?=h($c['payment'])?></p><h3>Widerrufsinformationen</h3><p class="pre"><?=h($c['withdrawal'])?></p><p><?php if(!empty($c['legal_url'])):?><a href="<?=h($c['legal_url'])?>" target="_blank" rel="noopener noreferrer">Weitere Vertragsinformationen</a><?php endif;?> <?php if(!empty($c['privacy_url'])):?><a href="<?=h($c['privacy_url'])?>" target="_blank" rel="noopener noreferrer">Datenschutz</a><?php endif;?></p><h3>Deine Bestellung im Überblick</h3><ul><?php foreach($items as $i):?><li><?=h($i['quantity'])?> × <?=h($i['label'])?> – <?=money($i['total_cents'])?></li><?php endforeach;?></ul><h2>Gesamtbetrag inklusive vereinbarter Versandkosten: <?=money($row['total_cents'])?></h2><label class="check"><input type="checkbox" name="confirm" value="1" required> Ich habe die Vertrags- und Widerrufsinformationen zur Kenntnis genommen.</label><button name="action" value="accepted"><?=!empty($c['test_mode'])?'Testbestellung auslösen':'Zahlungspflichtig bestellen'?></button></section></form>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><details id="decline" <?=($_GET['intent']??'')==='decline'?'open':''?>><summary>Angebot ablehnen</summary><button class="secondary" name="action" value="declined">Angebot endgültig ablehnen</button></details></form><?php endif;?>
<footer>Rückfragen: <a href="mailto:info@heroprint.de">info@heroprint.de</a></footer></main></body></html>
