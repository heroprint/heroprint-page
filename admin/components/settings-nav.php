<?php
declare(strict_types=1);
function hp_settings_nav(string $active):void{
 $tabs=['company'=>'Unternehmen & Preise','portal'=>'Kundenportal','billing'=>'Rechnung & Zahlung','push'=>'Push & Scheduler','files'=>'Dateien & Sicherheit'];
 echo '<nav class="section-tabs settings-tabs" aria-label="Einstellungsbereiche">';
 foreach($tabs as $k=>$label){$url=$k==='push'?'notifications.php':'settings.php?section='.$k;echo '<a href="'.h($url).'"'.($active===$k?' aria-current="page"':'').'>'.h($label).'</a>';}
 echo '</nav>';
}
