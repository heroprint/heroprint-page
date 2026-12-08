<?php
declare(strict_types=1);
require __DIR__.'/../lib/quote_pdf.php';
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "OK: $label\n";}
$q=['quote_number'=>'ANG-2026-0001','version'=>1,'request_id'=>'HP-2026-0001','recipient_name'=>'Jörg Müller (Test)','valid_until'=>'2026-12-22','total_cents'=>12000,'status'=>'draft'];
$i=['label'=>'Halterung für Gehäuse (PETG) \\ Test','quantity'=>3,'unit_cents'=>1000,'total_cents'=>3000];
$issuer=['name'=>'HEROPRINT Test','address'=>'Musterstraße 1, 12345 Musterstadt','tax_note'=>'Steuerbefreiung für Kleinunternehmer gemäß § 19 UStG.'];
$pdf=hp_pdf($q,[$i],$issuer);
check(str_starts_with($pdf,'%PDF-1.4'),'PDF header');
check(str_contains($pdf,'ENTWURF'),'Draft marker');
check(str_contains($pdf,'120,00 EUR'),'Customer total');
check(!str_contains($pdf,'material_cents_kg'),'No internal fields');
check(preg_match('/startxref\n(\d+)\n%%EOF/', $pdf,$m)===1 && substr($pdf,(int)$m[1],4)==='xref','Cross-reference offset');
$q['finalizing']=true;
$final=hp_pdf($q,array_fill(0,40,$i),$issuer);
check(!str_contains($final,'ENTWURF'),'Final document not marked draft');
check(preg_match('/\/Type \/Pages \/Count ([2-9]|[1-9][0-9]+)/',$final)===1,'Multiple pages');
