<?php
declare(strict_types=1);
function hp_duplicate_signature(array $row): string {
    $project=trim(preg_replace('/\s+/u',' ',(string)$row['project'])??(string)$row['project']);
    $project=function_exists('mb_strtolower')?mb_strtolower($project,'UTF-8'):strtolower($project);
    return hash('sha256',json_encode([strtolower(trim((string)$row['email'])),trim((string)$row['model_url']),$project],JSON_THROW_ON_ERROR));
}
function hp_duplicate_candidates(PDO $db,array $row): array {
    $q=$db->prepare('SELECT request_id,created_at,email,model_url,project,archived FROM requests WHERE LOWER(email)=? AND request_id<>? AND created_at BETWEEN TIMESTAMPADD(SECOND,-600,?) AND TIMESTAMPADD(SECOND,600,?) ORDER BY created_at,request_id');
    $q->execute([strtolower(trim($row['email'])),$row['request_id'],$row['created_at'],$row['created_at']]);
    $sig=hp_duplicate_signature($row);
    return array_values(array_filter($q->fetchAll(),static fn($r)=>hash_equals($sig,hp_duplicate_signature($r))));
}
function hp_archive_duplicate(PDO $db,string $id,string $original): void {
    if($id===$original)throw new InvalidArgumentException('Ungültige Dublette.');
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT * FROM requests WHERE request_id IN (?,?) ORDER BY request_id FOR UPDATE');
        $q->execute([$id,$original]);$rows=array_column($q->fetchAll(),null,'request_id');
        $a=$rows[$id]??null;$b=$rows[$original]??null;
        if(!$a||!$b||$a['archived']||$b['archived']||!in_array($a['status'],['Neu','In Prüfung'],true)||!hash_equals(hp_duplicate_signature($a),hp_duplicate_signature($b))||abs(strtotime($a['created_at'])-strtotime($b['created_at']))>600)throw new InvalidArgumentException('Keine archivierungsfähige Dublette.');
        $q=$db->prepare('SELECT COUNT(*) FROM hp_quotes WHERE request_id=?');$q->execute([$id]);
        if((int)$q->fetchColumn()>0)throw new InvalidArgumentException('Anfrage besitzt Angebote.');
        $q=$db->prepare('SELECT COUNT(*) FROM hp_orders WHERE request_id=?');$q->execute([$id]);
        if((int)$q->fetchColumn()>0)throw new InvalidArgumentException('Anfrage besitzt Aufträge.');
        $db->prepare('UPDATE requests SET archived=1 WHERE request_id=?')->execute([$id]);
        $db->prepare('INSERT INTO request_history(request_id,event) VALUES (?,?)')->execute([$id,'Als Dublette archiviert: '.$original]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
