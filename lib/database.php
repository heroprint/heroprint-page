<?php
declare(strict_types=1);
require_once __DIR__.'/web_push.php';
function hp_db(array $c): PDO {
    $db = new PDO('mysql:host=' . $c['db_host'] . ';port=' . (int)($c['db_port'] ?? 3306) . ';dbname=' . $c['db_name'] . ';charset=utf8mb4', $c['db_user'], $c['db_password'], [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}
function hp_store(PDO $db, string $name, string $email, string $url, string $project): string {
    $year = (int)(new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('Y');
    $db->beginTransaction();
    try {
        $q=$db->prepare('INSERT INTO request_sequences (request_year, last_number) VALUES (?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1');
        $q->execute([$year]);
        $q=$db->prepare('SELECT last_number FROM request_sequences WHERE request_year=? FOR UPDATE');
        $q->execute([$year]);
        $id=sprintf('HP-%04d-%04d',$year,(int)$q->fetchColumn());
        $q=$db->prepare('INSERT INTO requests (request_id,name,email,model_url,project) VALUES (?,?,?,?,?)');
        $q->execute([$id,$name,$email,$url,$project]);
        $db->commit(); hp_push_enqueue($db,'request',$id,'/admin/index.php?request='.rawurlencode($id)); return $id;
    } catch (Throwable $e) { if($db->inTransaction()) $db->rollBack(); throw $e; }
}
function hp_mail_status(PDO $db,string $id,string $type,string $status): void {
    try {
        $col = $type === 'internal' ? 'internal_mail' : 'customer_mail';
        $db->prepare("UPDATE requests SET $col=? WHERE request_id=?")->execute([$status,$id]);
        if($status==='failed')hp_push_enqueue($db,'mail_failed',$id.':'.$type,'/admin/index.php?request='.rawurlencode($id));
    } catch(Throwable $e) { error_log('HEROPRINT mail status update failed'); }
}
