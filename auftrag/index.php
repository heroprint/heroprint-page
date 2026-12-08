<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store, private');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'");
if(empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit('HTTPS erforderlich.');}
session_name('HEROPRINTORDER');ini_set('session.use_strict_mode','1');session_set_cookie_params(['lifetime'=>0,'path'=>'/auftrag/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
function h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function money($v):string{return number_format((int)$v/100,2,',','.').' €';}
try{
 require dirname(__DIR__).'/lib/database.php';require dirname(__DIR__).'/lib/order_processing.php';
 $config=require dirname(__DIR__,2).'/heroprint-private/contact-config.php';$db=hp_db($config);
 if(isset($_GET['token'])){$token=is_string($_GET['token'])?$_GET['token']:'';hp_order_access_load($db,$token);session_regenerate_id(true);$_SESSION=['token'=>$token];header('Location: ./',true,303);exit;}
 $o=hp_order_access_load($db,$_SESSION['token']??'');$balance=hp_payment_balance($db,(int)$o['id']);
 $q=$db->prepare('SELECT carrier,tracking_number FROM hp_shipments WHERE order_id=?');$q->execute([$o['id']]);$shipment=$q->fetch();
 $q=$db->prepare('SELECT invoice_number,pdf_snapshot,mail_status FROM hp_invoices WHERE order_id=?');$q->execute([$o['id']]);$invoice=$q->fetch();
 if(isset($_GET['pdf'])&&$invoice&&$invoice['mail_status']==='sent'){header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$invoice['invoice_number'].'.pdf"');echo $invoice['pdf_snapshot'];exit;}
}catch(Throwable $e){http_response_code($e instanceof InvalidArgumentException?404:503);exit('Auftragslink nicht verfügbar. Bitte kontaktiere info@heroprint.de.');}
$labels=['accepted'=>'Angenommen','production'=>'In Produktion','shipped'=>'Versendet','completed'=>'Abgeschlossen','cancelled'=>'Storniert'];
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT Auftragsstatus</title><link rel="stylesheet" href="../angebot/portal.css"></head><body><main><header><strong>HEROPRINT</strong><small>DEIN AUFTRAGSSTATUS</small></header><section><h1><?=h($o['order_number'])?> <?=$o['is_test']?'· TEST':''?></h1><h2><?=h($labels[$o['status']]??$o['status'])?></h2><p>Auftragswert: <?=money($balance['total'])?></p><p>Zahlungseingang: <?=money($balance['paid'])?></p><p>Offener Betrag: <?=money(max(0,$balance['remaining']))?></p><?php if($balance['remaining']<0):?><p>Guthaben: <?=money(-$balance['remaining'])?></p><?php endif;?></section><?php if($shipment):?><section><h2>Sendungsverfolgung</h2><p><?=h($shipment['carrier'])?> · <?=h($shipment['tracking_number'])?></p><a href="<?=h(hp_tracking_url($shipment['carrier'],$shipment['tracking_number']))?>" rel="noopener noreferrer" target="_blank">Sendung verfolgen</a></section><?php endif;?><?php if($invoice&&$invoice['mail_status']==='sent'):?><section><h2>Rechnung</h2><a href="?pdf=1"><?=h($invoice['invoice_number'])?> herunterladen</a></section><?php endif;?><footer>Rückfragen: <a href="mailto:info@heroprint.de">info@heroprint.de</a></footer></main></body></html>
