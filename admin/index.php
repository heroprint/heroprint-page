<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; manifest-src 'self'; img-src 'self'; script-src 'self'; worker-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit('HTTPS erforderlich.'); }
session_name('HEROPRINTADMIN');
ini_set('session.use_strict_mode','1');
session_set_cookie_params(['lifetime'=>0,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
require_once __DIR__.'/components/return-path.php';
if (isset($_SESSION['last']) && time()-$_SESSION['last']>1800) { $_SESSION=[]; session_regenerate_id(true); }
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$next=hp_admin_return_path($_GET['next']??($_SERVER['REQUEST_URI']??''));
function h(string|int|float|null $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function post(string $k): string { return is_string($_POST[$k]??null)?trim($_POST[$k]):''; }
function go(): never { header('Location: ./',true,303); exit; }
function csrf(): void { if(!hash_equals($_SESSION['csrf'],post('csrf'))) { http_response_code(403); exit('Ungültige Sitzung.'); } }
$statuses=['Neu','In Prüfung','Angebot erstellt','Angebot angenommen','In Produktion','Versendet','Storniert','Abgeschlossen','Abgelehnt'];
try {
    $config=require dirname(__DIR__,2).'/heroprint-private/contact-config.php';
    require dirname(__DIR__).'/lib/database.php';
    require __DIR__.'/components/duplicates.php';
    $db=hp_db($config);
    if(empty($config['admin_password_hash']) || empty($config['admin_username'])) throw new RuntimeException('Admin config missing');
    $error='';
    if($_SERVER['REQUEST_METHOD']==='POST'){
        csrf(); $action=post('action');
        if($action==='login' && empty($_SESSION['auth'])){
            $bucket=hash_hmac('sha256',$_SERVER['REMOTE_ADDR']??'unknown',$config['rate_limit_key']);
            // Atomic counter; shared across sessions for this IP.
            $now=time();
            $q=$db->prepare('INSERT INTO login_attempts(bucket,attempts,expires_at) VALUES (?,1,?) ON DUPLICATE KEY UPDATE attempts=IF(expires_at<=?,1,attempts+1), expires_at=IF(expires_at<=?,VALUES(expires_at),expires_at)');
            $q->execute([$bucket,$now+900,$now,$now]);
            $q=$db->prepare('SELECT attempts FROM login_attempts WHERE bucket=?'); $q->execute([$bucket]); $attempts=(int)$q->fetchColumn();
            $password=post('password');
            if($attempts<=5 && strlen($password)<=1024 && password_verify($password,$config['admin_password_hash']) && hash_equals($config['admin_username'],post('username'))){
                session_regenerate_id(true); $_SESSION=['auth'=>true,'last'=>time(),'csrf'=>bin2hex(random_bytes(32))];
                $db->prepare('DELETE FROM login_attempts WHERE bucket=?')->execute([$bucket]); header('Location: '.hp_admin_return_path(post('next')),true,303);exit;
            }
            $error=$attempts>5?'Zu viele Anmeldeversuche. Bitte später erneut versuchen.':'Anmeldung fehlgeschlagen.';
        } elseif(!empty($_SESSION['auth'])){
            if($action==='logout'){ $_SESSION=[]; session_destroy(); setcookie(session_name(),'', ['expires'=>1,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']); go(); }
            $id=post('id');
            if($action==='duplicate_archive'){
                hp_archive_duplicate($db,$id,post('original'));
                header('Location: ?request='.rawurlencode(post('original')),true,303);exit;
            } elseif($action==='save'){
                $status=post('status'); $notes=post('notes'); $amount=post('amount');
                if(!in_array($status,$statuses,true)||strlen($notes)>20000||($amount!==''&&!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$amount))) throw new InvalidArgumentException('Invalid edit');
                $db->beginTransaction();
                try{
                    $q=$db->prepare('SELECT status FROM requests WHERE request_id=? FOR UPDATE');$q->execute([$id]);$old=$q->fetchColumn();
                    if($old!==false){
                        $db->prepare('UPDATE requests SET status=?,notes=?,amount=? WHERE request_id=?')->execute([$status,$notes,$amount===''?null:$amount,$id]);
                        $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$id,$old===$status?'Details aktualisiert':'Status: '.$old.' → '.$status]);
                    }
                    $db->commit();
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            } elseif(in_array($action,['archive','restore','delete'],true)){
                if($action==='delete') {
                    try { $db->prepare('DELETE FROM requests WHERE request_id=? AND archived=1')->execute([$id]); }
                    catch(PDOException $e){if($e->getCode()==='23000'){http_response_code(409);exit('Diese Anfrage hat verknüpfte Angebote oder Nachrichten und bleibt deshalb archiviert.');}throw $e;}
                }
                else $db->prepare('UPDATE requests SET archived=? WHERE request_id=?')->execute([$action==='archive'?1:0,$id]);
            }
            if($action==='save'){header('Location: ?request='.rawurlencode($id),true,303);exit;}
            go();
        }
    }
    $auth=!empty($_SESSION['auth']);
    if($auth){
        $_SESSION['last']=time();
        $q=is_string($_GET['q']??null)?substr($_GET['q'],0,200):'';
        $filter=is_string($_GET['status']??null)?$_GET['status']:'';
        $archive=($_GET['archive']??'')==='1';
        $where='WHERE archived=?'; $args=[$archive?1:0];
        if(in_array($filter,$statuses,true)){ $where.=' AND status=?'; $args[]=$filter; }
        if($q!==''){ $where.=' AND (request_id LIKE ? OR name LIKE ? OR email LIKE ? OR project LIKE ?)'; for($i=0;$i<4;$i++)$args[]='%'.$q.'%'; }
        if(($_GET['export']??'')==='csv'){
            $stmt=$db->prepare('SELECT request_id,created_at,name,email,model_url,project,status,notes,amount,internal_mail,customer_mail FROM requests '.$where.' ORDER BY created_at DESC,request_id DESC');$stmt->execute($args);
            header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="heroprint-anfragen.csv"');
            $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
            fputcsv($out,['ID','UTC','Name','E-Mail','Modell','Projekt','Status','Notizen','Betrag','Interne Mail','Kundenmail'],';','"','');
            while($row=$stmt->fetch(PDO::FETCH_NUM)){ $row=array_map(static fn($v)=>preg_match('/^[\x00-\x20]*[=+@-]|^[\t\r\n]/',(string)$v)?"'".$v:$v,$row);fputcsv($out,$row,';','"',''); } exit;
        }
        $page=max(1,min(100000,(int)($_GET['page']??1)));$offset=($page-1)*30;
        $stmt=$db->prepare('SELECT * FROM requests '.$where.' ORDER BY created_at DESC,request_id DESC LIMIT 31 OFFSET '.$offset);$stmt->execute($args);$rows=$stmt->fetchAll();$more=count($rows)>30;if($more)array_pop($rows);
        $stats=$db->query("SELECT COUNT(*) total, COALESCE(SUM(status='Neu'),0) fresh, COALESCE(SUM(status='In Produktion'),0) production, COALESCE(SUM(status='Abgeschlossen'),0) done FROM requests WHERE archived=0")->fetch();
        $selectedId=is_string($_GET['request']??null)?$_GET['request']:'';
        $selected=null;
        if($selectedId!==''){
            $selection=$db->prepare('SELECT * FROM requests WHERE request_id=?');
            $selection->execute([$selectedId]);$selected=$selection->fetch()?:null;
        }
        $duplicates=$selected?hp_duplicate_candidates($db,$selected):[];
        $history=$db->prepare('SELECT changed_at,event FROM request_history WHERE request_id=? ORDER BY id DESC LIMIT 20');
    }
} catch(Throwable $e){ error_log('HEROPRINT admin: '.get_class($e));http_response_code(503);exit('Management derzeit nicht verfügbar. Datenbank und Konfiguration prüfen.'); }
function token(): string {return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';}
function linkq(array $changes): string {return '?'.h(http_build_query(array_merge($_GET,$changes)));}
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>HEROPRINT Management</title><link rel="stylesheet" href="admin.css?v=2.2"><link rel="manifest" href="manifest.webmanifest"><meta name="theme-color" content="#090e17"><meta name="apple-mobile-web-app-capable" content="yes"><script defer src="admin-app.js?v=2.2"></script></head><body><main>
<header><div><strong class="brand">HEROPRINT</strong><small>PROJECT MANAGEMENT · 2.0</small></div><?php if($auth): ?><form method="post"><?=token()?><button name="action" value="logout">Abmelden</button></form><?php endif; ?></header>
<?php if(!$auth): ?>
<section class="login panel"><p><a class="button" href="workflow.php">+ Neuer Vorgang</a></p><h1>Administration</h1><p>Geschützter Zugang zur Anfrageverwaltung.</p><?php if($error): ?><p class="error"><?=h($error)?></p><?php endif; ?><form method="post"><?=token()?><input type="hidden" name="next" value="<?=h($next)?>"><label>Benutzername<input name="username" autocomplete="username" required></label><label>Passwort<input type="password" name="password" autocomplete="current-password" required></label><button class="primary" name="action" value="login">Anmelden</button></form></section>
<?php else: ?>
<?php require_once __DIR__.'/components/navigation.php'; hp_admin_nav('requests'); ?>
<h1>Projektanfragen</h1><div class="stats request-stats"><?php foreach(['total'=>'Anfragen gesamt','fresh'=>'Neu','production'=>'In Produktion','done'=>'Abgeschlossen'] as $k=>$label): ?><div class="panel"><b><?=h($stats[$k])?></b><small><?=h($label)?></small></div><?php endforeach; ?></div>
<section class="panel request-filter"><form method="get" class="filters"><input name="q" aria-label="Anfragen durchsuchen" value="<?=h($q)?>" placeholder="ID, Kunde, Projekt …"><select name="status" aria-label="Statusfilter"><option value="">Alle Status</option><?php foreach($statuses as $s): ?><option <?=($s===$filter?'selected':'')?>><?=h($s)?></option><?php endforeach; ?></select><select name="archive" aria-label="Archivfilter"><option value="0">Aktiv</option><option value="1" <?=$archive?'selected':''?>>Archiv</option></select><button class="primary">Filtern</button></form><div class="filter-actions"><a class="button" href="<?=linkq(['export'=>'csv'])?>">CSV exportieren</a></div></section><div class="request-workspace<?= $selected?' has-selection':'' ?>"><div class="request-list">
<?php if(!$rows): ?><p>Keine Anfragen gefunden.</p><?php endif; ?>
<?php foreach($rows as $r): ?><a class="panel request-card request-link" href="<?=linkq(['request'=>$r['request_id'],'export'=>null])?>" <?=($selectedId===$r['request_id'])?'aria-current="true"':''?>><div class="request-meta"><small><?=h($r['request_id'])?></small><span class="pill <?=h(match($r['status']){'Neu'=>'new','In Prüfung'=>'wait','In Produktion'=>'production','Abgeschlossen','Versendet'=>'done','Storniert','Abgelehnt'=>'cancelled',default=>''})?>"><?=h($r['status'])?></span></div><div class="request-title"><?=h(function_exists('mb_strimwidth')?mb_strimwidth(preg_replace('/\s+/u',' ',$r['project'])??$r['project'],0,110,'…','UTF-8'):$r['project'])?></div><div class="request-footer"><strong><?=h($r['name'])?></strong><small><?=h((new DateTimeImmutable($r['created_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i'))?> · Öffnen</small></div></a><?php endforeach; ?></div><?php if($selected): $r=$selected; ?><section class="panel request-detail" aria-label="Anfragedetails"><a class="button back-list" href="<?=linkq(['request'=>null])?>">← Zur Liste</a><h2><?=h($r['request_id'])?> · <?=h($r['name'])?></h2><p><a href="mailto:<?=h($r['email'])?>?subject=<?=h(rawurlencode('Re: ['.$r['request_id'].'] HEROPRINT'))?>"><?=h($r['email'])?></a></p><p class="project"><?=h($r['project'])?></p><?php if($duplicates):?><section class="duplicate-review"><h3>Mögliche Dubletten</h3><p>Identische Anfrage innerhalb von zehn Minuten. Bitte vor dem Archivieren prüfen.</p><?php foreach($duplicates as $candidate):?><p><a href="<?=linkq(['request'=>$candidate['request_id']])?>"><?=h($candidate['request_id'])?></a> · <?=h($candidate['created_at'])?> UTC <?=$candidate['archived']?'· Archiv':''?></p><?php if(!$r['archived']&&!$candidate['archived']&&in_array($r['status'],['Neu','In Prüfung'],true)):?><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($r['request_id'])?>"><input type="hidden" name="original" value="<?=h($candidate['request_id'])?>"><details><summary>Diese Anfrage als Dublette archivieren</summary><p>Die gewählte Originalanfrage bleibt erhalten.</p><button name="action" value="duplicate_archive">Archivierung bestätigen</button></details></form><?php endif;endforeach;?><small>Ohne Archivierung bleiben beide Anfragen eigenständig.</small></section><?php endif;?><?php if($r['model_url'] && in_array(strtolower((string)parse_url($r['model_url'],PHP_URL_SCHEME)),['http','https'],true)): ?><p><a href="<?=h($r['model_url'])?>" target="_blank" rel="noopener noreferrer">3D-Modell ansehen ↗</a></p><?php endif; ?><p><a class="button" href="quotes.php?request=<?=h($r['request_id'])?>">Angebot öffnen →</a> <a class="button" href="quotes.php?view=messages&amp;request=<?=h($r['request_id'])?>">Nachricht schreiben</a></p><p class="mail">Interne Mail: <?=h($r['internal_mail'])?> · Kundenmail: <?=h($r['customer_mail'])?></p><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($r['request_id'])?>"><label>Status<select name="status"><?php foreach($statuses as $s): ?><option <?=$s===$r['status']?'selected':''?>><?=h($s)?></option><?php endforeach; ?></select></label><label>Auftragswert (€)<input type="number" step="0.01" min="0" name="amount" value="<?=h($r['amount'])?>"></label><label>Interne Notizen<textarea name="notes" rows="4" maxlength="5000"><?=h($r['notes'])?></textarea></label><button class="primary" name="action" value="save">Speichern</button> <button name="action" value="<?=$r['archived']?'restore':'archive'?>"><?=$r['archived']?'Wiederherstellen':'Archivieren'?></button></form><?php if($r['archived']): ?><form method="post"><?=token()?><input type="hidden" name="id" value="<?=h($r['request_id'])?>"><details><summary>Endgültig löschen …</summary><p>Dieser Vorgang kann nicht rückgängig gemacht werden.</p><button class="danger" name="action" value="delete">Anfrage endgültig löschen</button></details></form><?php endif; ?><?php require_once __DIR__.'/components/conversation.php';hp_admin_conversation($db,$r['request_id']);?><p><a class="button" href="workflow.php?request=<?=h($r['request_id'])?>">Workflow öffnen</a></p><h3>Verlauf</h3><?php $history->execute([$r['request_id']]); foreach($history->fetchAll() as $event): ?><p><small><?=h($event['changed_at'])?> UTC · <?=h($event['event'])?></small></p><?php endforeach; ?></section><?php else: ?><section class="panel request-detail empty-detail"><h2>Projekt auswählen</h2><p>Öffne eine Anfrage, um Details und Aktionen anzuzeigen.</p></section><?php endif; ?></div>
<nav><?php if($page>1): ?><a href="<?=linkq(['page'=>$page-1])?>">← Zurück</a><?php endif; ?><?php if($more): ?><a href="<?=linkq(['page'=>$page+1])?>">Weiter →</a><?php endif; ?></nav>
<?php endif; ?></main></body></html>
