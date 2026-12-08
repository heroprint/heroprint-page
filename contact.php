<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}
function field(string $key): string {
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) reply(400, 'Ungültige Eingabe.');
    return trim($value);
}
function limitRequests(string $dir, string $key, int $max, int $window): void {
    $file = fopen($dir . '/' . $key . '.json', 'c+');
    if (!$file) throw new RuntimeException('Rate limit storage unavailable');
    try {
        if (!flock($file, LOCK_EX)) throw new RuntimeException('Rate limit lock unavailable');
        $now = time();
        $raw = stream_get_contents($file);
        $old = json_decode($raw ?: '[]', true);
        $hits = array_values(array_filter(is_array($old) ? $old : [], static fn($v) => is_int($v) && $v > $now - $window));
        if (count($hits) >= $max) {
            flock($file, LOCK_UN);
            fclose($file);
            header('Retry-After: ' . max(1, $window - ($now - min($hits))));
            reply(429, 'Zu viele Anfragen. Bitte versuche es später erneut.');
        }
        $hits[] = $now;
        rewind($file);
        if (!ftruncate($file, 0) || fwrite($file, json_encode($hits)) === false || !fflush($file)) throw new RuntimeException('Rate limit write failed');
    } finally { if (is_resource($file)) fclose($file); }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); reply(405, 'Nur POST ist erlaubt.');
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) reply(413, 'Anfrage zu groß.');
if (field('website') !== '') reply(400, 'Anfrage abgelehnt.');
$name = field('name'); $email = field('email'); $project = field('project'); $url = field('model_url'); $token = field('cf-turnstile-response');
if ($name === '' || strlen($name) > 480 || preg_match('/[\r\n\x00]/', $name) ||
    strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    $project === '' || strlen($project) > 20000 ||
    ($url !== '' && (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true))) ||
    !preg_match('//u', $name . $project . $url)) reply(400, 'Bitte prüfe deine Eingaben.');
if ($token === '' || strlen($token) > 2048) reply(400, 'Bitte bestätige die Sicherheitsprüfung.');

try {
    $stage = 'config';
    // STRATO SFTP: /home and /heroprint-private are siblings.
    $private = dirname(__DIR__) . '/heroprint-private';
    if (!is_readable($private . '/contact-config.php')) throw new RuntimeException('Configuration unavailable');
    $config = require $private . '/contact-config.php';
    if (!is_array($config) || empty($config['smtp_password']) || empty($config['turnstile_secret']) || empty($config['rate_limit_key'])) throw new RuntimeException('Configuration missing');
    $stage = 'rate-limit';
    $rateDir = $private . '/rate-limit';
    if (!is_dir($rateDir) && !mkdir($rateDir, 0700, true) && !is_dir($rateDir)) throw new RuntimeException('Rate limit unavailable');
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    limitRequests($rateDir, hash_hmac('sha256', $ip, $config['rate_limit_key']), 10, 900);
    // Global attempt limit also constrains distributed traffic.
    limitRequests($rateDir, 'global-attempts', 120, 900);
    // Opportunistic cleanup of expired per-IP records; avoid deleting active files.
    if (random_int(1, 100) === 1) {
        foreach (glob($rateDir . '/*.json') ?: [] as $path) {
            if (preg_match('/\/[a-f0-9]{64}\.json$/', $path) && filemtime($path) < time() - 86400) @unlink($path);
        }
    }
    $stage = 'turnstile';
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['secret'=>$config['turnstile_secret'], 'response'=>$token]), CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>10]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if (!is_string($body) || $code !== 200) throw new RuntimeException('Turnstile unavailable');
    $verify = json_decode($body, true);
    if (($verify['success'] ?? false) !== true || ($verify['action'] ?? '') !== 'contact' ||
        !in_array($verify['hostname'] ?? '', ['heroprint.de','www.heroprint.de'], true)) reply(400, 'Sicherheitsprüfung fehlgeschlagen. Bitte versuche es erneut.');
    $stage = 'send-limit';
    limitRequests($rateDir, 'sent-' . hash_hmac('sha256', $ip, $config['rate_limit_key']), 5, 900);
    limitRequests($rateDir, 'global-sent', 50, 900);
    $stage = 'mailer-library';
    require __DIR__ . '/vendor/phpmailer/src/Exception.php';
    require __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
    require __DIR__ . '/vendor/phpmailer/src/SMTP.php';
    $stage = 'smtp';
    $mail = new PHPMailer(true);
    $mail->isSMTP(); $mail->Host = 'smtp.strato.de'; $mail->Port = 465;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; $mail->SMTPAuth = true;
    $mail->Username = 'anfrage@heroprint.de'; $mail->Password = $config['smtp_password'];
    $mail->Timeout = 12; $mail->CharSet = 'UTF-8';
    $mail->setFrom('anfrage@heroprint.de', 'HEROPRINT Website');
    $mail->addAddress('info@heroprint.de'); $mail->addReplyTo($email, $name);
    $mail->Subject = 'Neue Projektanfrage | HEROPRINT';
    $mail->isHTML(false);
    $mail->Body = "Neue Projektanfrage\n\nName: $name\nE-Mail: $email\nModell-Link: " . ($url ?: 'Nicht angegeben') . "\n\nProjektbeschreibung:\n$project";
    $mail->send();
    reply(200, 'Anfrage versendet.');
} catch (Throwable $e) {
    // Do not log request content, credentials, or SMTP debug output.
    error_log('HEROPRINT contact: ' . ($stage ?? 'unknown') . ' / ' . get_class($e));
    $reference = ['config'=>'C01','rate-limit'=>'C02','turnstile'=>'C03','send-limit'=>'C04','mailer-library'=>'C05','smtp'=>'C06'][$stage ?? ''] ?? 'C00';
    reply(503, 'Versand derzeit nicht möglich (' . $reference . '). Bitte versuche es später erneut oder schreibe an info@heroprint.de.');
}
