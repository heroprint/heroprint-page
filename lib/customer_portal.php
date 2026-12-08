<?php
declare(strict_types=1);
// No public endpoint in this foundation commit. All writes require a transaction.
function hp_portal_token(): string { return bin2hex(random_bytes(32)); }
function hp_portal_hash(string $token): string {
 if(!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new InvalidArgumentException('Ungültiger Angebotslink.');
 return hash('sha256',$token);
}
function hp_portal_issue(PDO $db,int $quoteId): string {
 $db->beginTransaction();
 try {
  $q=$db->prepare('SELECT request_id FROM hp_quotes WHERE id=?');$q->execute([$quoteId]);$request=$q->fetchColumn();
  if(!$request)throw new InvalidArgumentException('Angebot nicht gefunden.');
  $q=$db->prepare('SELECT archived FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$request]);if((int)$q->fetchColumn()!==0)throw new InvalidArgumentException('Anfrage archiviert.');
  $q=$db->prepare("SELECT * FROM hp_quotes WHERE id=? AND status='sent' AND delivery_status='sent' FOR UPDATE");$q->execute([$quoteId]);$quote=$q->fetch();
  if(!$quote||!$quote['pdf_snapshot'])throw new InvalidArgumentException('Nur versendete Angebote freigeben.');
  $until=new DateTimeImmutable($quote['valid_until'].' 23:59:59',new DateTimeZone('Europe/Berlin'));
  if($until<new DateTimeImmutable())throw new InvalidArgumentException('Angebot abgelaufen.');
  $q=$db->prepare('SELECT 1 FROM hp_orders WHERE request_id=?');$q->execute([$request]);if($q->fetchColumn())throw new InvalidArgumentException('Anfrage bereits beauftragt.');
  $q=$db->prepare('SELECT 1 FROM hp_quote_decisions WHERE quote_id=?');$q->execute([$quoteId]);if($q->fetchColumn())throw new InvalidArgumentException('Angebot bereits entschieden.');
  $token=hp_portal_token();$expiry=$until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  $db->prepare('UPDATE hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id SET t.revoked_at=UTC_TIMESTAMP() WHERE q.request_id=? AND t.revoked_at IS NULL')->execute([$request]);
  $db->prepare('INSERT INTO hp_customer_tokens(quote_id,token_hash,expires_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),revoked_at=NULL')->execute([$quoteId,hp_portal_hash($token),$expiry]);
  $db->commit();return $token;
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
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
