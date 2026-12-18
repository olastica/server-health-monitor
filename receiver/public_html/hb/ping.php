<?php
// Heartbeat receiver. Accepts a JSON health report from the monitored server
// and stores it privately for check.php. Requires the shared token.
declare(strict_types=1);

$config = require dirname(__DIR__, 2) . '/heartbeat-private/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $code, string $message): never
{
    http_response_code($code);
    echo json_encode(['result' => $message]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'method not allowed');
}

$token = $_SERVER['HTTP_X_HEARTBEAT_TOKEN'] ?? '';
if (!is_string($token) || $token === ''
    || !hash_equals($config['token_sha256'], hash('sha256', $token))) {
    respond(403, 'forbidden');
}

$raw = file_get_contents('php://input', false, null, 0, 16384);
$data = json_decode($raw === false ? '' : $raw, true);
$allowed = ['ok', 'warn', 'fail'];

if (!is_array($data) || !in_array($data['status'] ?? null, $allowed, true)) {
    respond(400, 'invalid payload');
}

$clean = static fn ($value, int $max): string =>
    mb_substr(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '', 0, $max);

$checks = [];
foreach (array_slice((array) ($data['checks'] ?? []), 0, 20) as $check) {
    if (!is_array($check)) {
        continue;
    }
    $status = $check['status'] ?? '';
    $checks[] = [
        'name'   => $clean($check['name'] ?? '', 64),
        'status' => in_array($status, $allowed, true) ? $status : 'fail',
        'detail' => $clean($check['detail'] ?? '', 300),
    ];
}

$state = [
    'received_at' => time(),
    'host'        => $clean($data['host'] ?? 'unknown', 64),
    'status'      => $data['status'],
    'checks'      => $checks,
];

$dir = $config['data_dir'];
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    respond(500, 'storage unavailable');
}
$tmp = $dir . '/heartbeat.json.tmp';
if (file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX) === false
    || !rename($tmp, $dir . '/heartbeat.json')) {
    respond(500, 'storage unavailable');
}

respond(200, 'ok');
