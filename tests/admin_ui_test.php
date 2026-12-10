<?php
declare(strict_types=1);
function h(string|int|float|null $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
require __DIR__.'/../admin/components/navigation.php';
require __DIR__.'/../admin/components/duplicates.php';
function ui_check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
foreach(['dashboard','requests','quotes','orders','processing','customers','messages','inbox','settings'] as $active){
 ob_start();hp_admin_nav($active);$html=ob_get_clean();
 ui_check(substr_count($html,'class="management-nav"')===1,'Desktop navigation');
 ui_check(substr_count($html,'class="mobile-nav"')===1,'Mobile navigation');
 ui_check(str_contains($html,'aria-current="page"'),'Active route');
}
$a=['email'=>'A@example.com','project'=>' Hallo  Welt ','model_url'=>'https://example.com/A'];
$b=['email'=>'a@example.com','project'=>'hallo welt','model_url'=>'https://example.com/A'];
ui_check(hp_duplicate_signature($a)===hp_duplicate_signature($b),'Duplicate normalization');
$b['model_url']='https://example.com/B';
ui_check(hp_duplicate_signature($a)!==hp_duplicate_signature($b),'Different URL');
$m=json_decode(file_get_contents(__DIR__.'/../admin/manifest.webmanifest'),true,512,JSON_THROW_ON_ERROR);
ui_check($m['scope']==='/admin/'&&$m['display']==='standalone','Manifest');
echo "Admin UI checks passed\n";
