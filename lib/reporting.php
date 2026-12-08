<?php
declare(strict_types=1);
// Reporting is read-only. Monetary values remain integer cents.
function hp_report_range(string $from,string $to):array{
 $tz=new DateTimeZone('Europe/Berlin');$utc=new DateTimeZone('UTC');
 $a=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$tz);$b=DateTimeImmutable::createFromFormat('!Y-m-d',$to,$tz);
 if(!$a||!$b||$a->format('Y-m-d')!==$from||$b->format('Y-m-d')!==$to||$a>$b||$a->diff($b)->days>3660)throw new InvalidArgumentException('Ungültiger Zeitraum (maximal zehn Jahre).');
 return ['from'=>$from,'to'=>$to,'end_date'=>$b->modify('+1 day')->format('Y-m-d'),'start_utc'=>$a->setTimezone($utc)->format('Y-m-d H:i:s'),'end_utc'=>$b->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
}
function hp_report_query(PDO $db,string $sql,array $args=[]):array{$q=$db->prepare($sql);$q->execute($args);return $q->fetchAll();}
function hp_report_months(array $range):array{
 $a=new DateTimeImmutable($range['from']);$b=new DateTimeImmutable($range['to']);$out=[];
 for($d=$a->modify('first day of this month');$d<=$b;$d=$d->modify('+1 month'))$out[$d->format('Y-m')]=['month'=>$d->format('Y-m'),'received'=>0,'refunded'=>0,'net'=>0,'invoiced'=>0,'cancelled'=>0,'orders'=>0,'order_value'=>0];
 return $out;
}
function hp_report(PDO $db,array $range,bool $test=false):array{
 $mode=(int)$test;$dates=[$range['from'],$range['end_date'],$mode];$times=[$range['start_utc'],$range['end_utc'],$mode];$months=hp_report_months($range);
 // Quotes without a portal token cannot reliably be classified as live or test.
 // Unclassified requests and PDF-only offers are excluded from classified quote statistics.
 $payments=hp_report_query($db,"SELECT DATE_FORMAT(p.booked_on,'%Y-%m') month,SUM(CASE WHEN p.amount_cents>0 THEN p.amount_cents ELSE 0 END) received,SUM(CASE WHEN p.amount_cents<0 THEN -p.amount_cents ELSE 0 END) refunded FROM hp_payments p JOIN hp_orders o ON o.id=p.order_id WHERE p.booked_on>=? AND p.booked_on<? AND o.is_test=? GROUP BY month",$dates);
 foreach($payments as $r){$k=$r['month'];$months[$k]['received']=(int)$r['received'];$months[$k]['refunded']=(int)$r['refunded'];$months[$k]['net']=(int)$r['received']-(int)$r['refunded'];}
 $invoices=hp_report_query($db,"SELECT DATE_FORMAT(i.issued_on,'%Y-%m') month,SUM(i.total_cents) value FROM hp_invoices i JOIN hp_orders o ON o.id=i.order_id WHERE i.issued_on>=? AND i.issued_on<? AND o.is_test=? GROUP BY month",$dates);
 foreach($invoices as $r)$months[$r['month']]['invoiced']=(int)$r['value'];
 $cancellations=hp_report_query($db,"SELECT DATE_FORMAT(c.issued_on,'%Y-%m') month,SUM(i.total_cents) value FROM hp_invoice_cancellations c JOIN hp_invoices i ON i.id=c.invoice_id JOIN hp_orders o ON o.id=i.order_id WHERE c.issued_on>=? AND c.issued_on<? AND o.is_test=? GROUP BY month",$dates);
 foreach($cancellations as $r)$months[$r['month']]['cancelled']=(int)$r['value'];
 // Berlin month boundaries in PHP avoid requiring named timezone tables in MariaDB.
 foreach($months as $key=>&$m){
 $first=max($range['from'],$key.'-01');$last=min($range['to'],(new DateTimeImmutable($key.'-01'))->modify('last day of this month')->format('Y-m-d'));$r=hp_report_range($first,$last);
 $a=hp_report_query($db,"SELECT COUNT(*) n,COALESCE(SUM(total_cents),0) value FROM hp_orders WHERE accepted_at>=? AND accepted_at<? AND is_test=? AND status<>'cancelled'",[$r['start_utc'],$r['end_utc'],$mode])[0];
 $m['orders']=(int)$a['n'];$m['order_value']=(int)$a['value'];
 }unset($m);
 $totals=[];foreach(['received','refunded','net','invoiced','cancelled','orders','order_value'] as $k)$totals[$k]=array_sum(array_column($months,$k));
 $totals['invoice_net']=$totals['invoiced']-$totals['cancelled'];$totals['average_order']=$totals['orders']? (int)round($totals['order_value']/$totals['orders']):null;
 $portfolio=hp_report_query($db,"SELECT o.id,o.order_number,o.customer_email,o.status,o.total_cents,COALESCE(p.paid,0) paid FROM hp_orders o LEFT JOIN (SELECT order_id,SUM(amount_cents) paid FROM hp_payments GROUP BY order_id) p ON p.order_id=o.id WHERE o.is_test=? AND o.status<>'cancelled' ORDER BY o.id DESC",[$mode]);
 $outstanding=0;$overpaid=0;$openCount=0;$statuses=[];$receivables=[];foreach($portfolio as $o){$remaining=(int)$o['total_cents']-(int)$o['paid'];$statuses[$o['status']]=($statuses[$o['status']]??0)+1;if($remaining>0){$outstanding+=$remaining;$openCount++;$receivables[]=$o+['remaining'=>$remaining];}elseif($remaining<0)$overpaid+=-$remaining;}
 $decision=hp_report_query($db,"SELECT d.decision,COUNT(*) n FROM hp_quote_decisions d JOIN hp_customer_tokens t ON t.quote_id=d.quote_id WHERE d.decided_at>=? AND d.decided_at<? AND JSON_UNQUOTE(JSON_EXTRACT(t.contract_snapshot,'$.test_mode'))=? GROUP BY d.decision",[$times[0],$times[1],$test?'true':'false']);
 $accepted=0;$declined=0;foreach($decision as $r){if($r['decision']==='accepted')$accepted=(int)$r['n'];if($r['decision']==='declined')$declined=(int)$r['n'];}
 $open=hp_report_query($db,"SELECT COUNT(*) n,COALESCE(SUM(q.total_cents),0) value FROM hp_customer_tokens t JOIN hp_quotes q ON q.id=t.quote_id JOIN requests r ON r.request_id=q.request_id LEFT JOIN hp_quote_decisions d ON d.quote_id=q.id LEFT JOIN hp_orders o ON o.request_id=q.request_id WHERE t.revoked_at IS NULL AND t.expires_at>=UTC_TIMESTAMP() AND q.delivery_status='sent' AND r.archived=0 AND d.quote_id IS NULL AND o.id IS NULL AND JSON_UNQUOTE(JSON_EXTRACT(t.contract_snapshot,'$.test_mode'))=?",[$test?'true':'false'])[0];
 $customers=hp_report_query($db,"SELECT LOWER(customer_email) email,COUNT(*) n,SUM(total_cents) value FROM hp_orders WHERE accepted_at>=? AND accepted_at<? AND is_test=? AND status<>'cancelled' GROUP BY LOWER(customer_email) ORDER BY value DESC,email LIMIT 20",$times);
 $methods=hp_report_query($db,"SELECT p.method,SUM(CASE WHEN p.amount_cents>0 THEN p.amount_cents ELSE 0 END) received,SUM(CASE WHEN p.amount_cents<0 THEN -p.amount_cents ELSE 0 END) refunded FROM hp_payments p JOIN hp_orders o ON o.id=p.order_id WHERE p.booked_on>=? AND p.booked_on<? AND o.is_test=? GROUP BY p.method ORDER BY p.method",$dates);
 return ['months'=>array_values($months),'totals'=>$totals,'outstanding'=>$outstanding,'overpaid'=>$overpaid,'open_count'=>$openCount,'statuses'=>$statuses,'receivables'=>$receivables,'accepted'=>$accepted,'declined'=>$declined,'acceptance_rate'=>($accepted+$declined)?100*$accepted/($accepted+$declined):null,'open_offers'=>(int)$open['n'],'open_offer_value'=>(int)$open['value'],'customers'=>$customers,'methods'=>$methods];
}
function hp_report_csv_cell(mixed $v):string{
 $s=(string)$v;return preg_match('/^[\x00-\x20]*[=+@-]|^[\t\r\n]/',$s)?"'".$s:$s;
}
function hp_report_decimal(int $c):string{return number_format($c/100,2,',','');}
