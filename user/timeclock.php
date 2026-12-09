<?php
// user/timeclock.php
// ระบบลงเวลาทำงานที่บังคับใช้กฎจากตาราง settings และสิทธิ์รายบุคคลอย่างครบถ้วน
declare(strict_types=1);

date_default_timezone_set('Asia/Bangkok');
ini_set('display_errors', '0');
error_reporting(E_ALL);

$configPath = file_exists(__DIR__ . '/../config/config.php') ? __DIR__ . '/../config/config.php' : __DIR__ . '/config.php';
$commonPath = file_exists(__DIR__ . '/../includes/user_common.php') ? __DIR__ . '/../includes/user_common.php' : __DIR__ . '/user_common.php';

require_once $configPath;
if (file_exists($commonPath)) {
    require_once $commonPath;
}

if (function_exists('hrUserEnsureSession')) {
    hrUserEnsureSession();
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

if (!isset($pdo) && isset($conn)) {
    $pdo = $conn;
}
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    exit('Database connection not initialized');
}

function hrTcGetColumns(PDO $pdo, string $table): array
{
    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!empty($row['Field'])) {
                $cols[] = (string)$row['Field'];
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function hrTcNormRole(string $role): string
{
    $r = strtolower(trim($role));
    return match ($r) {
        'admin', 'superadmin', 'super_admin' => 'admin',
        'hr', 'hr_admin' => 'hr',
        'manager', 'branch_manager', 'supervisor', 'staff' => 'manager',
        default => 'employee',
    };
}

function hrTcIsApproved(string $status): bool
{
    $s = strtolower(trim($status));
    return $s === '' || in_array($s, ['approved', 'approve', 'active', '1', 'true'], true);
}

function hrTcBoolSetting(array $settings, array $keys, bool $default = false): bool
{
    foreach ($keys as $k) {
        if (array_key_exists($k, $settings)) {
            $v = strtolower(trim((string)$settings[$k]));
            if (in_array($v, ['1', 'true', 'yes', 'on', 'enabled', 'enable'], true)) {
                return true;
            }
            if (in_array($v, ['0', 'false', 'no', 'off', 'disabled', 'disable', ''], true)) {
                return false;
            }
        }
    }
    return $default;
}

function hrTcFloatSetting(array $settings, array $keys, float $default): float
{
    foreach ($keys as $k) {
        if (isset($settings[$k]) && is_numeric($settings[$k])) {
            return (float)$settings[$k];
        }
    }
    return $default;
}

function hrTcIntSetting(array $settings, array $keys, int $default): int
{
    foreach ($keys as $k) {
        if (isset($settings[$k]) && is_numeric($settings[$k])) {
            return (int)$settings[$k];
        }
    }
    return $default;
}

function hrLoadSystemSettings(PDO $pdo): array
{
    $map = [];
    $cols = hrTcGetColumns($pdo, 'settings');
    if (empty($cols)) {
        return $map;
    }
    try {
        $rows = $pdo->query('SELECT * FROM `settings`')->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1 && !in_array('setting_key', $cols, true) && !in_array('key', $cols, true) && !in_array('name', $cols, true)) {
            foreach ($rows[0] as $k => $v) {
                $map[strtolower(trim((string)$k))] = $v;
            }
            return $map;
        }
        $kCol = in_array('setting_key', $cols, true) ? 'setting_key' : (in_array('key', $cols, true) ? 'key' : (in_array('name', $cols, true) ? 'name' : ''));
        $vCol = in_array('setting_value', $cols, true) ? 'setting_value' : (in_array('value', $cols, true) ? 'value' : (in_array('val', $cols, true) ? 'val' : ''));
        if ($kCol !== '' && $vCol !== '') {
            foreach ($rows as $r) {
                $k = strtolower(trim((string)($r[$kCol] ?? '')));
                if ($k !== '') {
                    $map[$k] = $r[$vCol] ?? '';
                }
            }
        }
    } catch (Throwable $e) {
        error_log('load settings error: ' . $e->getMessage());
    }
    return $map;
}

function hrDistanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    return $earthRadius * $c;
}

function hrResolveAllowedBranches(PDO $pdo, array $employee, float $defaultRadius): array
{
    $branches   = [];
    $empId      = (int)($employee['id'] ?? 0);
    $empLineId  = trim((string)($employee['line_user_id'] ?? ''));
    $defBrId    = (int)($employee['default_branch_id'] ?? 0);
    $defBrName  = trim((string)($employee['branch'] ?? ''));
    $allowMulti = ((int)($employee['allow_multi_branch'] ?? 0) === 1);

    foreach (['branch_locations', 'branches'] as $tbl) {
        $cols = hrTcGetColumns($pdo, $tbl);
        if (empty($cols)) {
            continue;
        }
        $latCol  = in_array('latitude', $cols, true) ? 'latitude' : (in_array('lat', $cols, true) ? 'lat' : '');
        $lngCol  = in_array('longitude', $cols, true) ? 'longitude' : (in_array('lng', $cols, true) ? 'lng' : (in_array('lon', $cols, true) ? 'lon' : ''));
        $radCol  = in_array('radius_meters', $cols, true) ? 'radius_meters' : (in_array('radius', $cols, true) ? 'radius' : '');
        $nameCol = in_array('branch_name', $cols, true) ? 'branch_name' : (in_array('name', $cols, true) ? 'name' : '');

        if ($latCol === '' || $lngCol === '' || $nameCol === '') {
            continue;
        }

        $radSel = $radCol !== '' ? "COALESCE(NULLIF(`{$radCol}`, 0), :def_rad)" : ':def_rad';
        $stAll = $pdo->prepare(
            "SELECT `id`, TRIM(`{$nameCol}`) AS `bname`, `{$latCol}` AS `lat`, `{$lngCol}` AS `lng`, {$radSel} AS `radius`
             FROM `{$tbl}` ORDER BY `id` ASC"
        );
        $stAll->execute([':def_rad' => $defaultRadius]);
        $allRows = $stAll->fetchAll(PDO::FETCH_ASSOC);

        if (empty($allRows)) {
            continue;
        }

        $allowedIds = [];
        if ($defBrId > 0) {
            $allowedIds[] = $defBrId;
        }
        if ($allowMulti) {
            $eabCols = hrTcGetColumns($pdo, 'employee_allowed_branches');
            if (!empty($eabCols)) {
                $bFkCol = in_array('branch_id', $eabCols, true) ? 'branch_id' : (in_array('branch_location_id', $eabCols, true) ? 'branch_location_id' : '');
                if ($bFkCol !== '') {
                    if ($empId > 0 && in_array('employee_id', $eabCols, true)) {
                        $st = $pdo->prepare("SELECT `{$bFkCol}` FROM `employee_allowed_branches` WHERE `employee_id` = :eid");
                        $st->execute([':eid' => $empId]);
                        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                            $allowedIds[] = (int)$bid;
                        }
                    } elseif ($empLineId !== '' && in_array('line_user_id', $eabCols, true)) {
                        $st = $pdo->prepare("SELECT `{$bFkCol}` FROM `employee_allowed_branches` WHERE TRIM(`line_user_id`) = :lid");
                        $st->execute([':lid' => $empLineId]);
                        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                            $allowedIds[] = (int)$bid;
                        }
                    }
                }
            }
        }
        $allowedIds = array_unique(array_filter($allowedIds));

        foreach ($allRows as $r) {
            $rId   = (int)($r['id'] ?? 0);
            $rName = trim((string)($r['bname'] ?? ''));
            $matchDefault = ($defBrId > 0 && $rId === $defBrId) || ($defBrName !== '' && $rName === $defBrName);
            $matchAllowed = in_array($rId, $allowedIds, true);

            if ($matchDefault || $matchAllowed) {
                $branches[$rId ?: $rName] = [
                    'id'         => $rId,
                    'name'       => $rName,
                    'lat'        => $r['lat'] !== null ? (float)$r['lat'] : null,
                    'lng'        => $r['lng'] !== null ? (float)$r['lng'] : null,
                    'radius'     => max(10.0, (float)($r['radius'] ?? $defaultRadius)),
                    'is_default' => $matchDefault,
                ];
            }
        }

        if (!empty($branches)) {
            break;
        }
    }

    if (empty($branches) && $defBrName !== '') {
        $branches[$defBrName] = [
            'id'         => $defBrId,
            'name'       => $defBrName,
            'lat'        => null,
            'lng'        => null,
            'radius'     => $defaultRadius,
            'is_default' => true,
        ];
    }

    return array_values($branches);
}

function hrResolveShiftName(PDO $pdo, array $employee): string
{
    $shiftId = (int)($employee['shift_id'] ?? 0);
    if ($shiftId <= 0) {
        return 'กะมาตรฐาน';
    }
    foreach (['work_shifts', 'shifts'] as $sTbl) {
        $cols = hrTcGetColumns($pdo, $sTbl);
        if (empty($cols)) {
            continue;
        }
        $nameCol = in_array('shift_name', $cols, true) ? 'shift_name' : (in_array('name', $cols, true) ? 'name' : '');
        if ($nameCol !== '') {
            $st = $pdo->prepare("SELECT TRIM(`{$nameCol}`) FROM `{$sTbl}` WHERE `id` = :id LIMIT 1");
            $st->execute([':id' => $shiftId]);
            $sName = (string)$st->fetchColumn();
            if ($sName !== '') {
                return $sName;
            }
        }
    }
    return 'กะมาตรฐาน';
}

$actor = function_exists('hrUserResolveActor') ? hrUserResolveActor($pdo, null) : null;
if (!is_array($actor) || empty($actor)) {
    $sessLine = trim((string)($_SESSION['line_user_id'] ?? ''));
    if ($sessLine !== '') {
        $st = $pdo->prepare('SELECT * FROM `employees` WHERE TRIM(`line_user_id`) = :lid LIMIT 1');
        $st->execute([':lid' => $sessLine]);
        $actor = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
if (!is_array($actor) || empty($actor)) {
    $fallback = file_exists(__DIR__ . '/../register_2.php') ? '../register_2.php' : '../index.php';
    header('Location: ' . $fallback);
    exit;
}
if (isset($actor['status']) && trim((string)$actor['status']) !== '' && !hrTcIsApproved((string)$actor['status'])) {
    http_response_code(403);
    exit('บัญชีผู้ใช้งานยังไม่ได้รับการอนุมัติ (Approved)');
}

$empLineId       = trim((string)($actor['line_user_id'] ?? $_SESSION['line_user_id'] ?? ''));
$empRowId        = (int)($actor['id'] ?? 0);
$currentUserRole = hrTcNormRole((string)($actor['role'] ?? $_SESSION['role'] ?? 'employee'));
if ($empLineId !== '') {
    $_SESSION['line_user_id'] = $empLineId;
}

if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['csrf_token'];

// โหลดนโยบายจากตาราง settings มาใช้จริง
$sysSettings = hrLoadSystemSettings($pdo);

// 1) นโยบายช่องทางลงเวลา (LINE/LIFF vs เบราว์เซอร์ทั่วไป)
$lineOnlyPolicy = hrTcBoolSetting($sysSettings, [
    'require_line_liff', 'line_liff_only', 'enforce_line_liff', 'only_line_liff', 'timeclock_line_only', 'block_web_browser'
], false);
$allowWebBrowser = hrTcBoolSetting($sysSettings, [
    'allow_web_browser', 'allow_browser_checkin', 'allow_online_checkin', 'enable_web_checkin'
], !$lineOnlyPolicy);
if (isset($actor['allow_online_checkin']) && (int)$actor['allow_online_checkin'] === 1) {
    $allowWebBrowser = true;
}
$maxDailyCheckins = max(1, hrTcIntSetting($sysSettings, [
    'max_daily_checkins', 'daily_checkin_limit', 'max_checkins_per_day', 'browser_daily_limit'
], 8));

// 2) นโยบาย GPS, รัศมี Geofence และ Anti Fake GPS
$globalEnforceGps = hrTcBoolSetting($sysSettings, [
    'enforce_gps', 'require_gps', 'gps_required', 'force_gps'
], true);
$enforceGps = $globalEnforceGps || ((int)($actor['enforce_gps'] ?? 0) === 1);

$antiFakeGps = hrTcBoolSetting($sysSettings, [
    'anti_fake_gps', 'enable_anti_fake_gps', 'detect_fake_gps'
], true);
$defaultRadiusMeters = max(10.0, hrTcFloatSetting($sysSettings, [
    'gps_radius_meters', 'default_gps_radius', 'geofence_radius', 'standard_radius'
], 100.0));
$maxGpsAccuracyMeters = max(10.0, hrTcFloatSetting($sysSettings, [
    'max_gps_accuracy', 'gps_max_accuracy_meters', 'gps_accuracy_limit'
], 100.0));
$maxTravelSpeedKmh = max(10.0, hrTcFloatSetting($sysSettings, [
    'max_travel_speed_kmh', 'anti_fake_max_speed_kmh', 'max_speed_kmh'
], 140.0));

$fallbackLat = hrTcFloatSetting($sysSettings, ['fallback_latitude', 'center_latitude', 'default_latitude'], 0.0);
$fallbackLng = hrTcFloatSetting($sysSettings, ['fallback_longitude', 'center_longitude', 'default_longitude'], 0.0);

// ตรวจจับว่าเป็นเบราว์เซอร์ทั่วไปหรือ LINE In-App Browser (LIFF)
$userAgent = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
$isLineClient = (stripos($userAgent, 'Line/') !== false)
    || (stripos($userAgent, 'LIFF') !== false)
    || ((string)($_POST['client_channel'] ?? '') === 'line_liff' && stripos($userAgent, 'Line') !== false);
$channelBlocked = ($lineOnlyPolicy && !$allowWebBrowser && !$isLineClient);

// ตรวจตารางและคอลัมน์บันทึกเวลาโดยตรง
$logTable = '';
$logCols  = [];
foreach (['time_logs', 'attendance_logs', 'checkins'] as $candTbl) {
    $cols = hrTcGetColumns($pdo, $candTbl);
    if (!empty($cols)) {
        $logTable = $candTbl;
        $logCols  = $cols;
        break;
    }
}

$allowedBranches = hrResolveAllowedBranches($pdo, $actor, $defaultRadiusMeters);
if (empty($allowedBranches) && $fallbackLat !== 0.0 && $fallbackLng !== 0.0) {
    $allowedBranches[] = [
        'id'         => 0,
        'name'       => trim((string)($actor['branch'] ?? 'พิกัดกลางระบบ')),
        'lat'        => $fallbackLat,
        'lng'        => $fallbackLng,
        'radius'     => $defaultRadiusMeters,
        'is_default' => true,
    ];
}
$primaryBranch = $allowedBranches[0] ?? ['id' => 0, 'name' => trim((string)($actor['branch'] ?? '-')), 'lat' => null, 'lng' => null, 'radius' => $defaultRadiusMeters];
$shiftName     = hrResolveShiftName($pdo, $actor);

$successMsg = '';
$errorMsg   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clock_action'])) {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if ($postedCsrf === '' || !hash_equals($csrf, $postedCsrf)) {
        $errorMsg = 'โทเคนความปลอดภัยไม่ถูกต้อง กรุณารีเฟรชหน้าแล้วลองใหม่';
    } elseif ($channelBlocked) {
        $errorMsg = 'นโยบายระบบ: บังคับลงเวลาเฉพาะผ่านแอป LINE / LIFF เท่านั้น (ไม่อนุญาตให้ลงเวลาผ่านเบราว์เซอร์ทั่วไป)';
    } elseif ($logTable === '') {
        $errorMsg = 'ไม่พบตารางบันทึกเวลาในฐานข้อมูล';
    } else {
        $checkType = strtoupper(trim((string)($_POST['check_type'] ?? '')));
        $rawLat    = trim((string)($_POST['latitude'] ?? ''));
        $rawLng    = trim((string)($_POST['longitude'] ?? ''));
        $rawAcc    = trim((string)($_POST['gps_accuracy'] ?? ''));
        $lat       = ($rawLat !== '' && is_numeric($rawLat)) ? (float)$rawLat : null;
        $lng       = ($rawLng !== '' && is_numeric($rawLng)) ? (float)$rawLng : null;
        $accuracy  = ($rawAcc !== '' && is_numeric($rawAcc)) ? (float)$rawAcc : null;
        $hasCoords = ($lat !== null && $lng !== null && !($lat === 0.0 && $lng === 0.0) && abs($lat) <= 90.0 && abs($lng) <= 180.0);

        if (!in_array($checkType, ['IN', 'OUT'], true)) {
            $errorMsg = 'ประเภทการลงเวลาไม่ถูกต้อง (ต้องระบุ IN หรือ OUT)';
        } elseif ($enforceGps && !$hasCoords) {
            $errorMsg = 'โหมดบังคับ GPS เข้มงวด: กรุณาเปิดตำแหน่ง (GPS) และอนุญาตการเข้าถึงพิกัดก่อนลงเวลา';
        } elseif ($enforceGps && $antiFakeGps && $accuracy !== null && $accuracy > $maxGpsAccuracyMeters) {
            $errorMsg = sprintf(
                'Anti Fake GPS: สัญญาณพิกัดไม่แม่นยำพอ (คลาดเคลื่อน %.0f ม. เกินค่าสูงสุดที่กำหนด %.0f ม.)',
                $accuracy,
                $maxGpsAccuracyMeters
            );
        } else {
            // คำนวณระยะห่างเทียบกับสาขาที่อนุญาตทั้งหมด (Geofence Validation)
            $matchedBranch = null;
            $nearestBranch = $primaryBranch;
            $nearestDist   = null;

            foreach ($allowedBranches as $br) {
                if ($hasCoords && $br['lat'] !== null && $br['lng'] !== null) {
                    $dist = hrDistanceMeters($lat, $lng, (float)$br['lat'], (float)$br['lng']);
                    if ($nearestDist === null || $dist < $nearestDist) {
                        $nearestDist   = $dist;
                        $nearestBranch = $br;
                    }
                    if ($dist <= (float)$br['radius']) {
                        if ($matchedBranch === null || $dist < $matchedBranch['dist']) {
                            $matchedBranch = $br + ['dist' => $dist];
                        }
                    }
                }
            }

            if ($enforceGps && $matchedBranch === null) {
                if ($nearestDist !== null) {
                    $errorMsg = sprintf(
                        'อยู่นอกพื้นที่สาขา%s (ระยะห่าง %.0f ม. เกินรัศมี %.0f ม.)',
                        $nearestBranch['name'] !== '' ? ' ' . $nearestBranch['name'] : '',
                        $nearestDist,
                        (float)$nearestBranch['radius']
                    );
                } else {
                    $errorMsg = 'โหมดบังคับ GPS เข้มงวด: ไม่พบพิกัดอ้างอิงของสาขาในระบบ';
                }
            } else {
                // ตรวจประวัติล่าสุด: จำกัดจำนวนครั้ง/วัน, Cooldown 60 วินาที และ Anti Fake GPS (ความเร็วเดินทางผิดปกติ)
                $blocked = false;
                if ($empLineId !== '' && in_array('line_user_id', $logCols, true)) {
                    $timeCol = in_array('check_time', $logCols, true) ? 'check_time' : (in_array('created_at', $logCols, true) ? 'created_at' : '');
                    if ($timeCol !== '') {
                        $todayDate = date('Y-m-d');
                        $stToday = $pdo->prepare(
                            "SELECT COUNT(*) FROM `{$logTable}`
                             WHERE TRIM(`line_user_id`) = :lid AND DATE(`{$timeCol}`) = :td"
                        );
                        $stToday->execute([':lid' => $empLineId, ':td' => $todayDate]);
                        $todayCount = (int)$stToday->fetchColumn();
                        if ($todayCount >= $maxDailyCheckins) {
                            $errorMsg = "เกินจำนวนครั้งบันทึกเวลาสูงสุดต่อวัน ({$maxDailyCheckins} ครั้ง/วัน)";
                            $blocked = true;
                        }

                        if (!$blocked) {
                            $stLast = $pdo->prepare(
                                "SELECT * FROM `{$logTable}`
                                 WHERE TRIM(`line_user_id`) = :lid AND `{$timeCol}` IS NOT NULL AND `{$timeCol}` > '2000-01-01 00:00:00'
                                 ORDER BY `id` DESC LIMIT 1"
                            );
                            $stLast->execute([':lid' => $empLineId]);
                            $lastRow = $stLast->fetch(PDO::FETCH_ASSOC);

                            if (is_array($lastRow) && !empty($lastRow[$timeCol])) {
                                $lastTs = strtotime((string)$lastRow[$timeCol]);
                                $diffSec = $lastTs !== false ? (time() - $lastTs) : 9999;

                                if ($diffSec >= 0 && $diffSec < 60) {
                                    $remain = 60 - $diffSec;
                                    $errorMsg = "เพิ่งบันทึกรายการไปเมื่อครู่ กรุณารออีก {$remain} วินาทีก่อนทำรายการถัดไป";
                                    $blocked = true;
                                } elseif ($antiFakeGps && $hasCoords && $diffSec > 0 && $diffSec < 86400) {
                                    $prevLat = isset($lastRow['latitude']) && is_numeric($lastRow['latitude']) ? (float)$lastRow['latitude'] : null;
                                    $prevLng = isset($lastRow['longitude']) && is_numeric($lastRow['longitude']) ? (float)$lastRow['longitude'] : null;
                                    if ($prevLat !== null && $prevLng !== null && !($prevLat === 0.0 && $prevLng === 0.0)) {
                                        $jumpMeters = hrDistanceMeters($prevLat, $prevLng, $lat, $lng);
                                        $speedKmh   = ($jumpMeters / 1000.0) / ($diffSec / 3600.0);
                                        if ($jumpMeters > 500.0 && $speedKmh > $maxTravelSpeedKmh) {
                                            $errorMsg = sprintf(
                                                'Anti Fake GPS: ตรวจพบการเคลื่อนที่ผิดปกติ (%.0f กม./ชม. เกิน %.0f กม./ชม.)',
                                                $speedKmh,
                                                $maxTravelSpeedKmh
                                            );
                                            $blocked = true;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }

                if (!$blocked) {
                    try {
                        $nowStr     = date('Y-m-d H:i:s');
                        $usedBranch = $matchedBranch ?? $nearestBranch;
                        $finalDist  = $matchedBranch['dist'] ?? $nearestDist;

                        $insCols   = [];
                        $insVals   = [];
                        $insParams = [];

                        $candidateData = [
                            'line_user_id'    => $empLineId,
                            'employee_id'     => $empRowId > 0 ? $empRowId : null,
                            'check_type'      => $checkType,
                            'check_time'      => $nowStr,
                            'latitude'        => $hasCoords ? $lat : null,
                            'longitude'       => $hasCoords ? $lng : null,
                            'gps_accuracy'    => $accuracy !== null ? round($accuracy, 2) : null,
                            'branch'          => $usedBranch['name'] !== '' ? $usedBranch['name'] : null,
                            'branch_id'       => ($usedBranch['id'] ?? 0) > 0 ? (int)$usedBranch['id'] : null,
                            'distance_meters' => $finalDist !== null ? round($finalDist, 2) : null,
                            'channel'         => $isLineClient ? 'LINE_LIFF' : 'WEB_BROWSER',
                            'status'          => 'Normal',
                            'created_at'      => $nowStr,
                        ];

                        foreach ($candidateData as $col => $val) {
                            if (in_array($col, $logCols, true)) {
                                $insCols[] = "`{$col}`";
                                $insVals[] = ":{$col}";
                                $insParams[":{$col}"] = $val;
                            }
                        }

                        if (!empty($insCols)) {
                            $sqlIns = "INSERT INTO `{$logTable}` (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")";
                            $pdo->prepare($sqlIns)->execute($insParams);
                            $label = $checkType === 'IN' ? 'เข้างาน' : 'ออกงาน';
                            $distNote = $finalDist !== null ? ' (ระยะห่าง ' . number_format($finalDist, 0) . ' ม.)' : '';
                            $successMsg = "บันทึกเวลา{$label}เรียบร้อยแล้ว เมื่อ {$nowStr}{$distNote}";
                        }
                    } catch (Throwable $e) {
                        error_log('timeclock insert error: ' . $e->getMessage());
                        $errorMsg = 'เกิดข้อผิดพลาดในการบันทึกเวลา';
                    }
                }
            }
        }
    }
}

// ดึงประวัติการลงเวลาล่าสุด 20 รายการ (กรองเวลา 0000-00-00 ให้อ่านง่าย)
$recentLogs = [];
if ($logTable !== '' && !empty($logCols)) {
    try {
        $where = [];
        $params = [];
        if ($empLineId !== '' && in_array('line_user_id', $logCols, true)) {
            $where[] = 'TRIM(`line_user_id`) = :lid';
            $params[':lid'] = $empLineId;
        }
        if ($empRowId > 0 && in_array('employee_id', $logCols, true)) {
            $where[] = '`employee_id` = :eid';
            $params[':eid'] = $empRowId;
        }

        if (!empty($where)) {
            $stmtLogs = $pdo->prepare(
                "SELECT * FROM `{$logTable}` WHERE (" . implode(' OR ', $where) . ") ORDER BY `id` DESC LIMIT 20"
            );
            $stmtLogs->execute($params);
            foreach ($stmtLogs->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rLat = isset($row['latitude']) && $row['latitude'] !== null && $row['latitude'] !== '' ? (float)$row['latitude'] : null;
                $rLng = isset($row['longitude']) && $row['longitude'] !== null && $row['longitude'] !== '' ? (float)$row['longitude'] : null;

                $calcDist = null;
                $matchedBrName = trim((string)($row['branch'] ?? $primaryBranch['name'] ?? '-'));

                if (isset($row['distance_meters']) && $row['distance_meters'] !== null && $row['distance_meters'] !== '') {
                    $calcDist = (float)$row['distance_meters'];
                } elseif ($rLat !== null && $rLng !== null && !($rLat === 0.0 && $rLng === 0.0)) {
                    foreach ($allowedBranches as $br) {
                        if ($br['lat'] !== null && $br['lng'] !== null) {
                            $d = hrDistanceMeters($rLat, $rLng, (float)$br['lat'], (float)$br['lng']);
                            if ($calcDist === null || $d < $calcDist) {
                                $calcDist = $d;
                                if (empty($row['branch']) && $br['name'] !== '') {
                                    $matchedBrName = $br['name'];
                                }
                            }
                        }
                    }
                }

                $rawTime = trim((string)($row['check_time'] ?? ''));
                if ($rawTime === '' || str_starts_with($rawTime, '0000-00-00')) {
                    $rawTime = trim((string)($row['created_at'] ?? ''));
                }
                $row['_time_display']     = ($rawTime !== '' && !str_starts_with($rawTime, '0000-00-00')) ? $rawTime : '-';
                $row['_branch_display']   = $matchedBrName !== '' ? $matchedBrName : '-';
                $row['_distance_display'] = $calcDist !== null ? number_format($calcDist, 0) : '-';
                $recentLogs[] = $row;
            }
        }
    } catch (Throwable $e) {
        error_log('timeclock history error: ' . $e->getMessage());
    }
}

$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$thaiNow = date('j/n/') . ((int)date('Y') + 543) . date(' H:i:s');
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ลงเวลาทำงาน</title>
    <style>
        body { font-family: 'Sarabun', sans-serif; background: #f4f6f9; margin: 0; padding: 14px; color: #212529; }
        .card { max-width: 760px; margin: 0 auto; background: #fff; padding: 20px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .header { text-align: center; margin-bottom: 14px; }
        .header h2 { margin: 0 0 4px 0; }
        .nav-bar { text-align: center; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid #eee; }
        .btn-nav { display: inline-block; padding: 9px 16px; background: #007bff; color: #fff; text-decoration: none; border-radius: 6px; font-size: 13px; margin: 4px; font-weight: bold; }
        .alert { padding: 11px; border-radius: 8px; margin-bottom: 15px; font-size: 14px; text-align: center; font-weight: bold; }
        .alert-success { background: #d4edda; color: #155724; }
        .alert-danger { background: #f8d7da; color: #721c24; }
        .alert-warning { background: #fff3cd; color: #856404; border: 1px solid #ffeeba; }
        .status-box { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px; background: #f8f9fa; padding: 14px; border-radius: 8px; font-size: 14px; margin-bottom: 16px; }
        .gps-status { text-align: center; font-size: 13px; color: #555; margin-bottom: 14px; }
        .btn-group { display: flex; justify-content: center; gap: 12px; flex-wrap: wrap; margin-bottom: 22px; }
        .btn-clock { border: none; padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: bold; color: #fff; cursor: pointer; min-width: 165px; }
        .btn-in { background: #198754; }
        .btn-out { background: #0d6efd; }
        .btn-clock:disabled { opacity: 0.45; cursor: not-allowed; }
        .table-logs { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        .table-logs th, .table-logs td { border: 1px solid #dee2e6; padding: 8px 6px; text-align: center; }
        .table-logs th { background: #f8f9fa; }
    </style>
</head>
<body>
<div class="card">
    <div class="header">
        <h2>⏰ ลงเวลาทำงาน</h2>
        <div style="color:#666;font-size:14px;"><?= $h($actor['full_name'] ?? 'พนักงาน') ?> (<?= $h($actor['role'] ?? 'employee') ?>)</div>
    </div>

    <div class="nav-bar">
        <a href="profile.php" class="btn-nav">👤 โปรไฟล์</a>
        <a href="timeclock.php" class="btn-nav" style="background: #0d6efd;">⏰ ลงเวลาทำงาน</a>
        <a href="leave_request.php" class="btn-nav" style="background: #17a2b8;">📝 ยื่นใบลา</a>
        <?php if (in_array($currentUserRole, ['admin', 'hr', 'manager'], true)): ?>
            <a href="../admin/index.php" class="btn-nav" style="background: #343a40;">🛡️ แผงควบคุมแอดมิน</a>
        <?php endif; ?>
    </div>

    <?php if ($successMsg !== ''): ?><div class="alert alert-success"><?= $h($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg !== ''): ?><div class="alert alert-danger"><?= $h($errorMsg) ?></div><?php endif; ?>

    <?php if ($channelBlocked): ?>
        <div class="alert alert-warning">
            🔒 นโยบายระบบ: บังคับลงเวลาเฉพาะในแอป LINE / LIFF เท่านั้น — กรุณาเปิดหน้านี้ผ่านแอป LINE บนมือถือเพื่อลงเวลา
        </div>
    <?php endif; ?>

    <div class="status-box">
        <div>📍 สาขาหลัก: <b><?= $h($primaryBranch['name'] !== '' ? $primaryBranch['name'] : '-') ?></b> (รัศมี <?= number_format((float)$primaryBranch['radius'], 0) ?> ม.)</div>
        <div>🕒 กะทำงาน: <b><?= $h($shiftName) ?></b></div>
        <div>🛡️ โหมด GPS: <b><span style="color:<?= $enforceGps ? '#dc3545' : '#198754' ?>;"><?= $enforceGps ? 'บังคับเข้มงวด' : 'บังคับปกติ' ?></span></b></div>
        <div>📱 ช่องทาง: <b><?= $isLineClient ? 'LINE / LIFF' : 'เว็บเบราว์เซอร์' ?></b></div>
        <div>📅 เวลาปัจจุบัน: <b id="liveClock"><?= $h($thaiNow) ?></b></div>
    </div>

    <div class="gps-status" id="gpsText">กำลังตรวจสอบพิกัด GPS...</div>

    <form method="POST" id="clockForm">
        <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
        <input type="hidden" name="clock_action" value="1">
        <input type="hidden" name="check_type" id="checkTypeInput" value="">
        <input type="hidden" name="latitude" id="latInput" value="">
        <input type="hidden" name="longitude" id="lngInput" value="">
        <input type="hidden" name="gps_accuracy" id="accInput" value="">
        <input type="hidden" name="client_channel" id="channelInput" value="<?= $isLineClient ? 'line_liff' : 'web_browser' ?>">

        <div class="btn-group">
            <button type="button" class="btn-clock btn-in" <?= $channelBlocked ? 'disabled' : '' ?> onclick="submitClock('IN')">✅ ลงเวลาเข้างาน</button>
            <button type="button" class="btn-clock btn-out" <?= $channelBlocked ? 'disabled' : '' ?> onclick="submitClock('OUT')">🚪 ลงเวลาออกงาน</button>
        </div>
    </form>

    <h3>🕒 ประวัติการลงเวลาล่าสุด</h3>
    <?php if (!empty($recentLogs)): ?>
        <table class="table-logs">
            <thead>
                <tr>
                    <th>รายการ</th>
                    <th>เวลาที่บันทึก</th>
                    <th>สาขา</th>
                    <th>ระยะห่าง (ม.)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentLogs as $lg): ?>
                    <?php
                        $cType = strtoupper(trim((string)($lg['check_type'] ?? '')));
                        $typeLabel = $cType === 'IN' ? '<span style="color:#198754;font-weight:bold;">เข้างาน</span>'
                            : ($cType === 'OUT' ? '<span style="color:#0d6efd;font-weight:bold;">ออกงาน</span>' : '<span style="color:#6c757d;">ไม่ระบุประเภท</span>');
                    ?>
                    <tr>
                        <td><?= $typeLabel ?></td>
                        <td><?= $h($lg['_time_display']) ?></td>
                        <td><?= $h($lg['_branch_display']) ?></td>
                        <td><?= $h($lg['_distance_display']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p style="text-align:center;color:#888;font-size:13px;">ยังไม่มีประวัติการลงเวลา</p>
    <?php endif; ?>
</div>

<script>
const enforceGps = <?= $enforceGps ? 'true' : 'false' ?>;
const channelBlocked = <?= $channelBlocked ? 'true' : 'false' ?>;
const gpsText = document.getElementById('gpsText');
const latInput = document.getElementById('latInput');
const lngInput = document.getElementById('lngInput');
const accInput = document.getElementById('accInput');

function refreshLocation(callback) {
    if (!navigator.geolocation) {
        gpsText.innerText = 'เบราว์เซอร์ไม่รองรับการดึงพิกัด GPS';
        if (callback) callback(false);
        return;
    }
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            const lat = pos.coords.latitude.toFixed(7);
            const lng = pos.coords.longitude.toFixed(7);
            const acc = pos.coords.accuracy ? pos.coords.accuracy.toFixed(0) : '';
            latInput.value = lat;
            lngInput.value = lng;
            accInput.value = acc;
            gpsText.innerText = `พิกัดพร้อมใช้งาน: ${lat}, ${lng}` + (acc ? ` (ความแม่นยำ ±${acc} ม.)` : '');
            if (callback) callback(true);
        },
        function() {
            gpsText.innerText = 'ไม่สามารถดึงพิกัด GPS ได้ กรุณาเปิดสิทธิ์ตำแหน่ง (Location)';
            if (callback) callback(false);
        },
        { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
    );
}

refreshLocation();

function submitClock(type) {
    if (channelBlocked) {
        alert('นโยบายระบบ: บังคับลงเวลาเฉพาะในแอป LINE / LIFF เท่านั้น');
        return;
    }
    document.getElementById('checkTypeInput').value = type;
    if (enforceGps && (!latInput.value || !lngInput.value)) {
        gpsText.innerText = 'กำลังดึงพิกัด GPS ก่อนบันทึกเวลา...';
        refreshLocation(function(ok) {
            if (ok) {
                document.getElementById('clockForm').submit();
            } else {
                alert('โหมดบังคับ GPS เข้มงวด: กรุณาอนุญาตการเข้าถึงตำแหน่งก่อนลงเวลา');
            }
        });
        return;
    }
    document.getElementById('clockForm').submit();
}

setInterval(function() {
    const now = new Date();
    const d = now.getDate();
    const m = now.getMonth() + 1;
    const y = now.getFullYear() + 543;
    const hh = String(now.getHours()).padStart(2, '0');
    const mm = String(now.getMinutes()).padStart(2, '0');
    const ss = String(now.getSeconds()).padStart(2, '0');
    const el = document.getElementById('liveClock');
    if (el) el.innerText = `${d}/${m}/${y} ${hh}:${mm}:${ss}`;
}, 1000);
</script>
</body>
</html>
