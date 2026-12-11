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
function hp_store(PDO $db, string $name, string $email, string $url, string $project, string $phone = ''): string {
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
        // Migration 010 is additive; deployment runner uses the previous installed database library.
        require_once __DIR__.'/client_accounts.php';
        if($db->query("SHOW TABLES LIKE 'hp_client_accounts'")->fetchColumn()){
        $cid=hp_client_website($db,$name,$email,$phone);
        $db->prepare('UPDATE requests SET client_id=? WHERE request_id=?')->execute([$cid,$id]);}
        if($phone!=='')$db->prepare('UPDATE requests SET phone=? WHERE request_id=?')->execute([$phone,$id]);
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

function hp_request_normalize(string $value): string {
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}
function hp_request_fingerprint(string $email, string $url, string $project): string {
    // Preserve URL case: paths and query parameters can be case-sensitive.
    return hash('sha256', json_encode([strtolower(trim($email)), trim($url), hp_request_normalize($project)], JSON_THROW_ON_ERROR));
}
function hp_store_unique(PDO $db, string $name, string $email, string $url, string $project, int $window = 600, string $phone = ''): array {
    $window = max(1, min(86400, $window));
    $fingerprint = hp_request_fingerprint($email, $url, $project);
    // MySQL named lock is connection-scoped and spans the hp_store transaction.
    $lock = hash('sha256', $db->query('SELECT DATABASE()')->fetchColumn() . ':hp-request:' . $fingerprint);
    $q = $db->prepare('SELECT GET_LOCK(?, 10)');
    $q->execute([$lock]);
    if ((int)$q->fetchColumn() !== 1) throw new RuntimeException('Request lock unavailable');
    try {
        $q = $db->prepare('SELECT request_id,email,model_url,project,customer_mail FROM requests WHERE created_at > TIMESTAMPADD(SECOND, ?, CURRENT_TIMESTAMP) AND LOWER(email)=? ORDER BY created_at ASC, request_id ASC');
        $q->execute([-$window, strtolower(trim($email))]);
        foreach ($q->fetchAll() as $row) {
            if (hash_equals($fingerprint, hp_request_fingerprint($row['email'], $row['model_url'], $row['project']))) {
                return ['request_id'=>$row['request_id'], 'duplicate'=>true, 'confirmation_sent'=>$row['customer_mail']==='sent'];
            }
        }
        return ['request_id'=>hp_store($db,$name,$email,$url,$project,$phone), 'duplicate'=>false, 'confirmation_sent'=>false];
    } finally {
        $q = $db->prepare('SELECT RELEASE_LOCK(?)');
        $q->execute([$lock]);
    }
}
