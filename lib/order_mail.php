<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
function hp_portal_mail(array $config,string $to,string $subject,string $body,?string $pdf=null,string $filename='angebot.pdf',array $actions=[]):void{
 require_once __DIR__.'/../vendor/phpmailer/src/Exception.php';require_once __DIR__.'/../vendor/phpmailer/src/PHPMailer.php';require_once __DIR__.'/../vendor/phpmailer/src/SMTP.php';
 $m=new \PHPMailer\PHPMailer\PHPMailer(true);$m->isSMTP();$m->Host='smtp.strato.de';$m->Port=465;$m->SMTPSecure='ssl';$m->SMTPAuth=true;$m->Username='anfrage@heroprint.de';$m->Password=$config['smtp_password'];$m->Timeout=10;$m->CharSet='UTF-8';
 $m->setFrom('anfrage@heroprint.de','HEROPRINT');$m->addAddress($to);$m->addReplyTo('info@heroprint.de');$m->Subject=$subject;$m->isHTML(true);$m->AltBody=$body.hp_mail_action_text($actions);$m->Body='<div style="font-family:Arial,sans-serif;max-width:640px;margin:auto"><h1 style="background:#0b1019;color:#24c9ed;padding:24px">HEROPRINT</h1><p>'.nl2br(htmlspecialchars($body,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>'.hp_mail_action_html($actions).'</div>';if($pdf!==null)$m->addStringAttachment($pdf,$filename,'base64','application/pdf');$m->send();
}
function hp_address_text(array $a):string{return implode("\n",array_filter([$a['company']??'',trim(($a['first_name']??'').' '.($a['last_name']??'')),trim(($a['street']??'').' '.($a['house_number']??'')),$a['extra']??'',trim(($a['postal_code']??'').' '.($a['city']??'')),'Deutschland'],static fn($x)=>$x!==''));}
function hp_order_notify(PDO $db,array $config,int $id,string $kind,bool $retry=false,?string $statusUrl=null):void{
 $col=$kind==='internal'?'internal_mail':'customer_mail';
 $expected=$retry?'failed':'pending';
 $q=$db->prepare("UPDATE hp_orders SET $col='sending' WHERE id=? AND $col=?");$q->execute([$id,$expected]);if(!$q->rowCount())return;
 $q=$db->prepare('SELECT o.*,q.pdf_snapshot FROM hp_orders o JOIN hp_quotes q ON q.id=o.quote_id WHERE o.id=?');$q->execute([$id]);$o=$q->fetch();
 $status='failed';
 try{
  $c=json_decode($o['contract_snapshot'],true,512,JSON_THROW_ON_ERROR);
  $number=$o['order_number'];$quote=$c['quote_number'];$testPrefix=$o['is_test']?'[TEST – unverbindlich] ':'';$total=number_format($o['total_cents']/100,2,',','.').' EUR';
  if($kind==='internal')hp_portal_mail($config,'info@heroprint.de',$testPrefix."Neuer Auftrag $number | $quote",$testPrefix."Ein Angebot wurde angenommen.\nAuftrag: $number\nAngebot: $quote\nGesamt: $total\nAdressen und Details: https://www.heroprint.de/admin/orders.php?order=".$id);
  else{
   $body=$testPrefix."Vielen Dank für deine Bestellung.\nAuftrag: $number\nAngebot: $quote / V".$c['version']."\nGesamt: $total\n";
   foreach($c['items'] as $i)$body.="\n".$i['quantity'].' × '.$i['label'].' | '.number_format($i['total_cents']/100,2,',','.').' EUR';
   $body.="\n\nLieferanschrift:\n".hp_address_text(json_decode($o['shipping_address'],true,512,JSON_THROW_ON_ERROR))."\n\nRechnungsanschrift:\n".hp_address_text(json_decode($o['billing_address'],true,512,JSON_THROW_ON_ERROR))."\n\nLieferung: ".$c['delivery']."\nZahlung: ".$c['payment']."\nWiderruf: ".$c['withdrawal']."\nAnbieter: ".$c['issuer_name']." | ".$c['issuer_address']."\n".$c['tax_note']."\nWeitere Vertragsinformationen: ".($c['legal_url']?:'Im Testmodus nicht hinterlegt')."\nDatenschutz: ".($c['privacy_url']?:'Im Testmodus nicht hinterlegt')."\n\nViele Grüße\nHEROPRINT";
   require_once __DIR__.'/order_processing.php';
   $url=$statusUrl??hp_order_access_issue($db,$id);
   $body.="\n\nÜber deinen persönlichen Auftragsstatus kannst du jederzeit den aktuellen Bearbeitungsstand, Zahlungen und verfügbare Dokumente einsehen. Der Link ist 90 Tage gültig.";
   hp_portal_mail($config,$o['customer_email'],$testPrefix."Auftragsbestätigung $number",$body,$o['pdf_snapshot'],$quote.'.pdf',[['label'=>'Auftragsstatus ansehen','url'=>$url]]);
  }
  $status='sent';
 }catch(Throwable $e){error_log('HEROPRINT order notification: '.get_class($e));}
 $db->prepare("UPDATE hp_orders SET $col=? WHERE id=?")->execute([$status,$id]);
 if($status==='failed')hp_push_enqueue($db,'mail_failed','order:'.$id.':'.$kind.':'.bin2hex(random_bytes(8)),'/admin/orders.php?order='.$id);
}

function hp_mail_action_text(array $actions):string{
 $out='';foreach($actions as $action){$out.="\n\n".$action['label'].": ".$action['url'];}return $out;
}
function hp_mail_action_html(array $actions):string{
 $out='';foreach($actions as $action){
  $label=htmlspecialchars($action['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$url=htmlspecialchars($action['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
  $style=!empty($action['secondary'])?'color:#526071;font-size:13px;text-decoration:underline;':'display:inline-block;background:#0878d1;color:#ffffff;padding:15px 26px;border-radius:6px;font-weight:bold;text-decoration:none;';
  $out.='<p style="margin:18px 0"><a style="'.$style.'" href="'.$url.'">'.$label.'</a></p>';
 }return $out;
}
function hp_quote_mail_actions(string $link):array{
 return [['label'=>'Angebot annehmen','url'=>$link],['label'=>'Angebot ablehnen','url'=>$link.'&intent=decline','secondary'=>true]];
}
