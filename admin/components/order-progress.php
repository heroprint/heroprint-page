<?php
declare(strict_types=1);
function hp_order_progress(string $status): void {
    $steps=['accepted'=>'Angenommen','production'=>'Produktion','shipped'=>'Versendet','completed'=>'Abgeschlossen'];
    if($status==='cancelled'){echo '<p class="notice order-cancelled">Auftrag storniert</p>';return;}
    $index=array_search($status,array_keys($steps),true);
    echo '<ol class="order-progress" aria-label="Aktueller Auftragsstatus">';
    foreach($steps as $key=>$label){$i=array_search($key,array_keys($steps),true);$current=$key===$status;
        echo '<li class="'.($current?'current':($index!==false&&$i<$index?'past':'future')).'"'.($current?' aria-current="step"':'').'><span aria-hidden="true">'.($current?'●':'○').'</span><span>'.h($label).($current?' · Aktuell':'').'</span></li>';
    }echo '</ol><small>Statusübersicht, keine historischen Zeitstempel.</small>';
}
