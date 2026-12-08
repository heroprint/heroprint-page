<?php
declare(strict_types=1);
// Minimal paginated PDF using standard PDF fonts and Windows-1252 encoding.
// Customer-facing prices only; internal rates never enter the document.
function hp_pdf(array $q,array $items,array $issuer):string{
 $objects=[];$pages=[];$stream='';$y=0;
 $esc=static function(string $v):string{
  $v=preg_replace('/[\x00-\x1f\x7f]/u',' ',$v)??'';
  $v=iconv('UTF-8','Windows-1252//TRANSLIT',$v);
  if($v===false)throw new RuntimeException('PDF encoding failed');
  return str_replace(["\\","(",")"],["\\\\","\\(","\\)"],$v);
 };
 $text=static function(float $x,float $y,string $v,int $size=11,bool $bold=false,string $color='0.08 0.13 0.20')use(&$stream,$esc):void{
  $stream.="$color rg BT /".($bold?'F2':'F1')." $size Tf 1 0 0 1 $x $y Tm (".$esc($v).") Tj ET\n";
 };
 $wrap=static function(string $s,int $max=65):array{
  $s=preg_replace('/\s+/u',' ',trim($s))??'';
  $out=[];while(mb_strlen($s)>$max){$part=mb_substr($s,0,$max);$cut=mb_strrpos($part,' ');if($cut===false||$cut<10)$cut=$max;$out[]=mb_substr($s,0,$cut);$s=ltrim(mb_substr($s,$cut));}if($s!=='')$out[]=$s;return $out?:[''];
 };
 $money=static fn($c)=>number_format((int)$c/100,2,',','.').' EUR';
 $finish=static function()use(&$stream,&$pages,$text):void{$text(42,32,'HEROPRINT | www.heroprint.de | Seite '.(count($pages)+1),9);$pages[]=$stream;$stream='';};
 $start=static function()use(&$stream,&$y,$text,$q,$issuer,$wrap):void{
  $stream="0.04 0.06 0.10 rg 0 750 595 92 re f\n0.08 0.74 0.91 rg 0 746 595 4 re f\n";
  $text(42,805,'HEROPRINT',27,true,'0.14 0.79 0.93');$text(42,780,'3D-DRUCK / CAD / KLEINSERIE',10,false,'0.75 0.82 0.88');
  $text(42,716,($q['status']==='draft' && empty($q['finalizing'])?'ENTWURF · ':'').($q['document_title']??'ANGEBOT').' '.$q['quote_number'].(isset($q['document_title'])?'':' / V'.$q['version']),15,true);
  $y=690;foreach($wrap($issuer['name'].' | '.$issuer['address'],78) as $line){$text(42,$y,$line,9);$y-=13;}
  $text(42,$y,'info@heroprint.de');$y-=22;
  foreach($wrap('Empfänger: '.$q['recipient_name'],75) as $line){$text(42,$y,$line);$y-=15;}
  foreach($wrap($q['document_reference']??('Anfrage: '.$q['request_id'].'   |   Gültig bis: '.$q['valid_until']),82) as $line){$text(42,$y,$line,10);$y-=14;}$y-=14;
  $text(42,$y,'Leistung',10,true);$text(355,$y,'Menge',10,true);$text(410,$y,'Einzel',10,true);$text(495,$y,'Gesamt',10,true);$y-=20;
 };
 $start();
 foreach($items as $item){
  $lines=$wrap($item['label'],38);$height=max(24,count($lines)*14+10);
  if($y-$height<80){$finish();$start();}
  foreach($lines as $i=>$line)$text(42,$y-14*$i,$line,10);
  $text(355,$y,(string)$item['quantity'],10);$text(410,$y,$money($item['unit_cents']),9);$text(495,$y,$money($item['total_cents']),9);
  $y-=$height;$stream.="0.85 0.89 0.93 RG 42 $y m 553 $y l S\n";$y-=12;
 }
 if($y<170){$finish();$start();}
 $text(42,$y-12,'Gesamtbetrag',15,true);$text(410,$y-12,$money($q['total_cents']),15,true,'0.03 0.45 0.75');$y-=40;
 foreach($wrap($issuer['tax_note'],82) as $line){if($y<65){$finish();$start();}$text(42,$y,$line,10);$y-=14;}
 if($y<70){$finish();$start();}$text(42,$y-12,$q['document_footer']??'Annahme gemäß Angebots-E-Mail; Rückfragen bitte mit Angebotsnummer.',9);
 $finish();
 $objects[1]='<< /Type /Catalog /Pages 2 0 R >>';$objects[3]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';$objects[4]='<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
 $kids=[];foreach($pages as $i=>$content){$p=5+2*$i;$c=$p+1;$kids[]="$p 0 R";$objects[$p]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $c 0 R >>";$objects[$c]="<< /Length ".strlen($content)." >>\nstream\n".$content."endstream";}
 $objects[2]='<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ',$kids).'] >>';ksort($objects);
 $result="%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];foreach($objects as $i=>$o){$offsets[$i]=strlen($result);$result.="$i 0 obj\n$o\nendobj\n";}$xref=strlen($result);$result.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";foreach(array_slice($offsets,1) as $offset)$result.=sprintf("%010d 00000 n \n",$offset);return $result."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
