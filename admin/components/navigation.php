<?php
declare(strict_types=1);
// Shared navigation; no database or session mutations.
function hp_admin_nav(string $active): void {
    $items = [
        'dashboard'=>['dashboard.php','Home','dashboard'],
        'requests'=>['board.php','Vorgänge','inbox'],
        'new'=>['new.php','Neu','plus'],
        'board'=>['board.php','Board','dashboard'],
        'quotes'=>['quotes.php','Angebote','file'],
        'orders'=>['orders.php','Aufträge','package'],
        'processing'=>['processing.php','Abwicklung','wallet'],
        'customers'=>['clients.php','Kunden','users'],
        'messages'=>['quotes.php?view=messages','Ausgang','send'],
        'inbox'=>['inbox.php','Post','mail'],
        'settings'=>['settings.php','Einstellungen','settings'],
    ];
    $primary=['dashboard','requests','new','inbox'];
    $icons=[
        'plus'=>'M12 5v14 M5 12h14',
        'dashboard'=>'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
        'inbox'=>'M4 4h16l2 10v6H2v-6z M2 14h6l2 3h4l2-3h6',
        'file'=>'M6 3h8l4 4v14H6z M14 3v5h5 M9 13h6 M9 17h6',
        'package'=>'M3 7l9-4 9 4v10l-9 4-9-4z M3 7l9 5 9-5 M12 12v9',
        'wallet'=>'M3 5h17v14H3z M20 10h-6v5h6',
        'users'=>'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M2 21v-3a7 7 0 0 1 14 0v3 M17 4a4 4 0 0 1 0 7 M19 15a5 5 0 0 1 3 5',
        'send'=>'M3 3l18 9-18 9 4-9z M7 12h14',
        'mail'=>'M3 5h18v14H3z M3 5l9 8 9-8',
        'settings'=>'M4 6h16 M4 12h16 M4 18h16 M8 3v6 M16 9v6 M10 15v6',
        'more'=>'M4 12h1 M11 12h1 M18 12h1',
    ];
    $icon=static function(string $key) use($icons): string {
        return '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icons[$key].'"/></svg>';
    };
    $link=static function(string $key) use($items,$active,$icon): string {
        [$href,$label,$glyph]=$items[$key];
        return '<a href="'.h($href).'"'.($active===$key?' aria-current="page"':'').'>'.$icon($glyph).'<span>'.h($label).'</span></a>';
    };
    echo '<nav class="management-nav" aria-label="Hauptnavigation">';
    foreach(array_keys($items) as $key) echo $link($key);
    echo '</nav><nav class="mobile-nav" aria-label="Mobile Hauptnavigation">';
    foreach($primary as $key) echo $link($key);
    echo '<details class="mobile-more"><summary'.(!in_array($active,$primary,true)?' class="current"':'').'>'.$icon('more').'<span>Mehr</span></summary><div class="more-menu">';
    foreach(array_diff(array_keys($items),$primary) as $key) echo $link($key);
    echo '</div></details></nav>';
}
