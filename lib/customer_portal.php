<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
// Token hashes, immutable contract snapshots and transaction-protected decisions.
function hp_portal_token(): string { return bin2hex(random_bytes(32)); }
function hp_portal_hash(string $token): string {
 if(!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new InvalidArgumentException('Ungültiger Angebotslink.');
 return hash('sha256',$token);
}
function hp_portal_address(array $input): array {
 $result=[];
 foreach(['first_name'=>100,'last_name'=>100,'company'=>150,'street'=>150,'house_number'=>30,'extra'=>150,'postal_code'=>10,'city'=>150] as $key=>$max){
  $value=$input[$key]??'';
  if(!is_string($value)||!preg_match('//u',$value)||preg_match('/[\x00-\x1f\x7f]/',$value)||mb_strlen($value)>$max)throw new InvalidArgumentException('Adresse ungültig.');
  $result[$key]=trim($value);
 }
 foreach(['first_name','last_name','street','house_number','postal_code','city'] as $required)if($result[$required]==='')throw new InvalidArgumentException('Bitte alle Pflichtfelder der Anschrift ausfüllen.');
 if(!preg_match('/^[0-9]{5}$/D',$result['postal_code']))throw new InvalidArgumentException('Bitte deutsche Postleitzahl eingeben.');
 $result['country']='DE';return $result;
}
function hp_portal_order_number(PDO $db): string {
 if(!$db->inTransaction())throw new LogicException('Order number requires transaction.');
 $year=(int)(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y');
 $db->prepare('INSERT INTO hp_order_sequences(order_year,last_number) VALUES (?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1')->execute([$year]);
 $q=$db->prepare('SELECT last_number FROM hp_order_sequences WHERE order_year=? FOR UPDATE');$q->execute([$year]);
 return sprintf('AUF-%04d-%04d',$year,(int)$q->fetchColumn());
}

function hp_portal_settings(PDO $db,bool $lock=false): array {
 return $db->query('SELECT setting_key,setting_value FROM hp_settings ORDER BY setting_key'.($lock?' LOCK IN SHARE MODE':''))->fetchAll(PDO::FETCH_KEY_PAIR);
}
function hp_portal_contract(PDO $db,array $quote,array $settings): array {
 $q=$db->prepare('SELECT delivery,payment,withdrawal FROM hp_portal_terms WHERE quote_id=?');$q->execute([$quote['id']]);$terms=$q->fetch();
 if(($settings['portal_enabled']??'0')!=='1'||!$terms||!hp_portal_recipient_allowed($settings,$quote['recipient_email']))throw new InvalidArgumentException('Kundenportal deaktiviert oder Angebotsbedingungen fehlen.');
 foreach(['issuer_name','issuer_address','tax_note'] as $k)if(empty($settings[$k]))throw new InvalidArgumentException('Portal-Pflichtangaben fehlen.');
 foreach(['portal_privacy_url','portal_legal_url'] as $k)if((($settings['portal_live']??'0')==='1'||!empty($settings[$k]))&&(!filter_var($settings[$k]??'',FILTER_VALIDATE_URL)||parse_url($settings[$k],PHP_URL_SCHEME)!=='https'))throw new InvalidArgumentException('HTTPS-Rechtslinks erforderlich.');
 return $terms+['issuer_name'=>$settings['issuer_name'],'issuer_address'=>$settings['issuer_address'],'tax_note'=>$settings['tax_note'],'privacy_url'=>$settings['portal_privacy_url'],'legal_url'=>$settings['portal_legal_url'],'test_mode'=>($settings['portal_live']??'0')!=='1'];
}
function hp_portal_issue_locked(PDO $db,array $quote,array $settings): string {
 if(!$db->inTransaction())throw new LogicException('Transaction required');
 $until=new DateTimeImmutable($quote['valid_until'].' 23:59:59',new DateTimeZone('Europe/Berlin'));
 if($until<new DateTimeImmutable())throw new InvalidArgumentException('Angebot abgelaufen.');
 $q=$db->prepare('SELECT 1 FROM hp_orders WHERE request_id=?');$q->execute([$quote['request_id']]);if($q->fetchColumn())throw new InvalidArgumentException('Anfrage bereits beauftragt.');
 $q=$db->prepare('SELECT 1 FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$quote['id']]);if($q->fetchColumn())throw new InvalidArgumentException('Angebot bereits entschieden.');
 $contract=hp_portal_contract($db,$quote,$settings);
 $q=$db->prepare('SELECT contract_snapshot FROM hp_customer_tokens WHERE quote_id=? FOR UPDATE');$q->execute([$quote['id']]);$previous=$q->fetchColumn();
 if($previous){$previous=json_decode($previous,true,512,JSON_THROW_ON_ERROR);if((bool)($previous['test_mode']??false)!==(bool)$contract['test_mode'])throw new InvalidArgumentException('Für den Wechsel zwischen Test- und Echtbetrieb bitte eine neue Angebotsversion erstellen.');$contract=$previous;}
 $token=hp_portal_token();$expiry=$until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
 $db->prepare('UPDATE hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id SET t.revoked_at=UTC_TIMESTAMP() WHERE q.request_id=? AND t.revoked_at IS NULL')->execute([$quote['request_id']]);
 $db->prepare('INSERT INTO hp_customer_tokens(quote_id,token_hash,expires_at,contract_snapshot) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),contract_snapshot=VALUES(contract_snapshot),revoked_at=NULL')->execute([$quote['id'],hp_portal_hash($token),$expiry,json_encode($contract,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
 return $token;
}
function hp_portal_url(string $token):string{return 'https://www.heroprint.de/angebot/index.php?token='.rawurlencode($token);}
function hp_portal_load(PDO $db,string $token,bool $lock=false):array{
 $q=$db->prepare("SELECT q.id,q.request_id,q.quote_number,q.version,q.recipient_email,q.recipient_name,q.valid_until,q.total_cents,q.status,q.delivery_status,t.contract_snapshot,t.expires_at,t.revoked_at,r.archived,d.decision,o.order_number FROM hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id JOIN requests r ON r.request_id=q.request_id LEFT JOIN hp_quote_decisions d ON d.quote_id=q.id LEFT JOIN hp_orders o ON o.quote_id=q.id WHERE t.token_hash=?".($lock?' FOR UPDATE':''));
 $q->execute([hp_portal_hash($token)]);$row=$q->fetch();
 if(!$row||$row['revoked_at']!==null||$row['expires_at']<gmdate('Y-m-d H:i:s')||!$row['contract_snapshot'])throw new InvalidArgumentException('Angebotslink ungültig oder abgelaufen.');
 $row['contract']=json_decode($row['contract_snapshot'],true,512,JSON_THROW_ON_ERROR);$current=hp_portal_settings($db,$lock);if(!hp_portal_recipient_allowed($current,$row['recipient_email'])||(bool)$row['contract']['test_mode']!== (($current['portal_live']??'0')!=='1'))throw new InvalidArgumentException('Angebotslink nicht verfügbar.');return $row;
}
function hp_portal_decide(PDO $db,string $token,string $decision,array $shipping=[],array $billing=[],string $note=''):array{
 if(!in_array($decision,['accepted','declined'],true))throw new InvalidArgumentException('Ungültige Entscheidung.');
 $initial=hp_portal_load($db,$token);
 $db->beginTransaction();
 try{
  // Lock quote then request, same order as admin quote sending.
  $q=$db->prepare('SELECT id FROM hp_quotes WHERE id=? FOR UPDATE');$q->execute([$initial['id']]);
  $q=$db->prepare('SELECT archived FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$initial['request_id']]);$archived=$q->fetchColumn();
  $row=hp_portal_load($db,$token,true);
  if($row['decision']!==null){$db->commit();return ['decision'=>$row['decision'],'order_number'=>$row['order_number'],'created'=>false];}
  if((int)$archived!==0||$row['status']!=='sent'||$row['delivery_status']!=='sent'||!hp_portal_enabled_locked($db))throw new InvalidArgumentException('Angebot nicht verfügbar.');
  $q=$db->prepare('SELECT 1 FROM hp_orders WHERE request_id=?');$q->execute([$row['request_id']]);if($q->fetchColumn())throw new InvalidArgumentException('Anfrage bereits beauftragt.');
  $number=null;$orderId=null;
  if($decision==='accepted'){
   $shipping=hp_portal_address($shipping);$billing=hp_portal_address($billing);
   if(!preg_match('//u',$note)||mb_strlen($note)>2000)throw new InvalidArgumentException('Anmerkung zu lang.');
   $number=hp_portal_order_number($db);
   $q=$db->prepare('SELECT label,quantity,unit_cents,total_cents FROM hp_quote_items WHERE quote_id=? ORDER BY id');$q->execute([$row['id']]);
   $snapshot=$row['contract']+['quote_number'=>$row['quote_number'],'version'=>$row['version'],'valid_until'=>$row['valid_until'],'items'=>$q->fetchAll(),'total_cents'=>(int)$row['total_cents'],'button'=>!empty($row['contract']['test_mode'])?'Testbestellung auslösen':'Zahlungspflichtig bestellen'];
   $json=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
   $db->prepare('INSERT INTO hp_orders(order_number,quote_id,request_id,total_cents,customer_email,shipping_address,billing_address,customer_note,contract_snapshot,is_test) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$number,$row['id'],$row['request_id'],$row['total_cents'],$row['recipient_email'],$json($shipping),$json($billing),$note,$json($snapshot),!empty($snapshot['test_mode'])?1:0]);$orderId=(int)$db->lastInsertId();
   $db->prepare("UPDATE requests SET status='Angebot angenommen',amount=? WHERE request_id=?")->execute([number_format((int)$row['total_cents']/100,2,'.',''),$row['request_id']]);
  }else{
   $db->prepare("UPDATE requests SET status='Abgelehnt' WHERE request_id=? AND status IN ('Neu','In Prüfung','Angebot erstellt')")->execute([$row['request_id']]);
  }
  $db->prepare('INSERT INTO hp_quote_decisions(quote_id,decision) VALUES (?,?)')->execute([$row['id'],$decision]);
  $db->prepare('UPDATE hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id SET t.revoked_at=UTC_TIMESTAMP() WHERE q.request_id=? AND q.id<>? AND t.revoked_at IS NULL')->execute([$row['request_id'],$row['id']]);
  $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$row['request_id'],$row['quote_number'].' '.($decision==='accepted'?'angenommen: '.$number:'abgelehnt')]);
  $db->commit();if(empty($row['contract']['test_mode']))hp_push_enqueue($db,$decision,(string)$row['id'],$decision==='accepted'?'/admin/orders.php?order='.$orderId:'/admin/quotes.php?quote='.$row['id']);return ['decision'=>$decision,'order_number'=>$number,'order_id'=>$orderId,'created'=>true];
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function hp_portal_enabled_locked(PDO $db):bool{$q=$db->query("SELECT setting_value FROM hp_settings WHERE setting_key='portal_enabled' LOCK IN SHARE MODE");return $q->fetchColumn()==='1';}

function hp_portal_recipient_allowed(array $settings,string $email):bool{
 return ($settings['portal_live']??'0')==='1'||(!empty($settings['portal_test_email'])&&strcasecmp($settings['portal_test_email'],$email)===0);
}
