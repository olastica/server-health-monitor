<?php
// Run by cron every 15 minutes. Emails when the heartbeat goes stale or
// reports a problem, repeats daily while it persists, and emails on recovery.
// Also sends a weekly "still alive" summary, so silence from the monitor
// itself is noticeable.
//
//   php check.php                 normal run
//   php check.php --test-email    send a test email and exit
//   php check.php --test-summary  send the weekly summary now and exit
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require __DIR__ . '/config.php';
$dir = $config['data_dir'];
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}

function oneline(string $s): string
{
    return trim(preg_replace('/[\r\n]+/', ' ', $s) ?? '');
}

function send_mail(array $config, string $subject, string $body): bool
{
    $headers = implode("\r\n", [
        'From: ' . oneline($config['alert_from']),
        'Content-Type: text/plain; charset=UTF-8',
    ]);
    return mail($config['alert_to'], oneline($subject), $body, $headers);
}

function human(int $seconds): string
{
    if ($seconds < 3600) {
        return intdiv($seconds, 60) . ' min';
    }
    if ($seconds < 86400) {
        return round($seconds / 3600, 1) . ' h';
    }
    return round($seconds / 86400, 1) . ' days';
}

if (in_array('--test-email', $argv, true)) {
    $ok = send_mail($config, '[server-health] Test email',
        "If you can read this, alert emails are working.\nSent " . gmdate('Y-m-d H:i') . " UTC\n");
    echo $ok ? "test email handed to mail system\n" : "mail() failed\n";
    exit($ok ? 0 : 1);
}

$now = time();
$hbFile = $dir . '/heartbeat.json';
$alertFile = $dir . '/alert-state.json';
$logFile = $dir . '/alert-log.jsonl';
$summaryFile = $dir . '/summary-state.json';

// Weekly summary settings (defaults apply if missing from config.php)
$summaryDay = (int) ($config['weekly_summary_day'] ?? 1);   // ISO day: 1 = Monday ... 7 = Sunday
$summaryHour = (int) ($config['weekly_summary_hour'] ?? 8); // hour of day, UTC

$hb = is_file($hbFile) ? json_decode((string) file_get_contents($hbFile), true) : null;
$host = is_array($hb) ? (string) ($hb['host'] ?? 'unknown') : 'unknown';
$lines = [];

if (!is_array($hb)) {
    $condition = 'stale';
    $summary = 'No heartbeat has ever been received.';
} else {
    $age = $now - (int) $hb['received_at'];
    $when = gmdate('Y-m-d H:i', (int) $hb['received_at']) . ' UTC';
    if ($age > $config['stale_after_seconds']) {
        $condition = 'stale';
        $summary = "No heartbeat from {$host} for " . human($age) . " (last at {$when}).";
    } else {
        $condition = $hb['status'];
        $summary = $condition === 'ok'
            ? "All checks passing on {$host} (last heartbeat {$when})."
            : "{$host} reported " . strtoupper($condition) . " at {$when}.";
    }
    foreach ((array) ($hb['checks'] ?? []) as $c) {
        $lines[] = sprintf('[%-4s] %s: %s', strtoupper((string) $c['status']), $c['name'], $c['detail']);
    }
}

$prev = is_file($alertFile) ? json_decode((string) file_get_contents($alertFile), true) : null;
if (!is_array($prev)) {
    $prev = ['condition' => 'ok', 'alerted_at' => 0];
}

$send = false;
$subject = '';
if ($condition !== 'ok') {
    if ($condition !== $prev['condition'] || $now - (int) $prev['alerted_at'] >= $config['repeat_alert_seconds']) {
        $send = true;
        $subject = '[server-health] ' . strtoupper($condition) . ": {$host}";
    }
} elseif ($prev['condition'] !== 'ok') {
    $send = true;
    $subject = "[server-health] RECOVERED: {$host}";
}

echo $summary . "\n";

$checksText = $lines ? "Last reported checks:\n" . implode("\n", $lines) . "\n" : '';

if ($send) {
    if (send_mail($config, $subject, $summary . "\n\n" . $checksText)) {
        file_put_contents($alertFile, json_encode(['condition' => $condition, 'alerted_at' => $now]), LOCK_EX);
        file_put_contents($logFile, json_encode(['at' => $now, 'subject' => $subject]) . "\n", FILE_APPEND | LOCK_EX);
        echo "alert sent: {$subject}\n";
    } else {
        echo "mail() failed; will retry next run\n";
        exit(1);
    }
}

// ---- Weekly "still alive" summary -------------------------------------------
$forceSummary = in_array('--test-summary', $argv, true);
$lastSummary = 0;
if (is_file($summaryFile)) {
    $lastSummary = (int) ((json_decode((string) file_get_contents($summaryFile), true) ?? [])['sent_at'] ?? 0);
}
$dueNow = (int) gmdate('N', $now) === $summaryDay
    && (int) gmdate('G', $now) >= $summaryHour
    && $now - $lastSummary > 6 * 86400;

if ($forceSummary || $dueNow) {
    $weekAgo = $now - 7 * 86400;
    $recent = [];
    if (is_file($logFile)) {
        foreach (file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $row) {
            $entry = json_decode($row, true);
            if (is_array($entry) && (int) ($entry['at'] ?? 0) >= $weekAgo) {
                $recent[] = gmdate('D d M H:i', (int) $entry['at']) . ' UTC  ' . $entry['subject'];
            }
        }
    }
    $alertsText = $recent
        ? count($recent) . " alert(s) in the last 7 days:\n" . implode("\n", $recent) . "\n"
        : "No alerts in the last 7 days.\n";

    $body = "Weekly summary from the server-health monitor.\n\n"
        . "Current state: {$summary}\n\n"
        . $alertsText . "\n"
        . $checksText . "\n"
        . "If this email stops arriving on schedule, check the monitor itself\n"
        . "(Hostinger cron job and mail delivery).\n";

    if (send_mail($config, '[server-health] Weekly summary: ' . strtoupper($condition) . " ({$host})", $body)) {
        if (!$forceSummary) {
            file_put_contents($summaryFile, json_encode(['sent_at' => $now]), LOCK_EX);
        }
        echo "weekly summary sent\n";
    } else {
        echo "weekly summary mail() failed; will retry next run\n";
    }
}
