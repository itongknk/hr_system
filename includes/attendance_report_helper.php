<?php
declare(strict_types=1);

require_once __DIR__ . '/attendance_calculator.php';

/**
 * ดึงการตั้งค่าเกณฑ์สาย/ออกก่อนขององค์กร
 */
function hrLoadOrgAttendanceSettings(PDO $pdo, string $orgId): array
{
    $defaults = [
        'late_grace_mode' => 'grace_only',
        'early_leave_grace_minutes' => 0,
        'count_leave_as_worked_for_ot' => false,
        'timezone' => 'Asia/Bangkok',
    ];

    try {
        $st = $pdo->prepare(
            'SELECT late_grace_mode, early_leave_grace_minutes, count_leave_as_worked_for_ot
             FROM organization_settings
             WHERE organization_id = :oid
             LIMIT 1'
        );
        $st->execute([':oid' => $orgId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $defaults['late_grace_mode'] = (string)($row['late_grace_mode'] ?? $defaults['late_grace_mode']);
            $defaults['early_leave_grace_minutes'] = (int)($row['early_leave_grace_minutes'] ?? 0);
            $defaults['count_leave_as_worked_for_ot'] = (bool)($row['count_leave_as_worked_for_ot'] ?? false);
        }
    } catch (Throwable $e) {
        // คงค่า default หากยังไม่มีแถวใน organization_settings
    }

    return $defaults;
}

/**
 * สรุปรายวันของพนักงานในช่วงวันที่ [startDate, endDate] (YYYY-MM-DD)
 *
 * @return array<int, array<string, mixed>>
 */
function hrBuildAttendanceSummaryRange(PDO $pdo, string $orgId, string $startDate, string $endDate, ?string $employeeId = null): array
{
    $settings = hrLoadOrgAttendanceSettings($pdo, $orgId);
    $tzName = (string)$settings['timezone'];

    $empSql = 'SELECT e.id, e.employee_code, e.full_name, e.department_id, e.default_branch_id, e.default_shift_id,
                      ds.start_time AS def_start, ds.end_time AS def_end, ds.grace_late_minutes AS def_grace, ds.is_overnight AS def_overnight
               FROM employees e
               LEFT JOIN shifts ds ON ds.id = e.default_shift_id AND ds.organization_id = e.organization_id
               WHERE e.organization_id = :oid';
    $empParams = [':oid' => $orgId];
    if ($employeeId !== null && $employeeId !== '') {
        $empSql .= ' AND e.id = :eid';
        $empParams[':eid'] = $employeeId;
    }
    $empSql .= ' ORDER BY e.employee_code ASC';
    $stEmp = $pdo->prepare($empSql);
    $stEmp->execute($empParams);
    $employees = $stEmp->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (!$employees) {
        return [];
    }

    // โหลดตารางเวร
    $stSch = $pdo->prepare(
        'SELECT es.employee_id, es.work_date, es.is_day_off, es.branch_id,
                s.start_time, s.end_time, s.grace_late_minutes, s.is_overnight
         FROM employee_schedules es
         LEFT JOIN shifts s ON s.id = es.shift_id AND s.organization_id = es.organization_id
         WHERE es.organization_id = :oid AND es.work_date BETWEEN :sd AND :ed'
    );
    $stSch->execute([':oid' => $orgId, ':sd' => $startDate, ':ed' => $endDate]);
    $schedules = [];
    foreach ($stSch->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $schedules[(string)$r['employee_id']][(string)$r['work_date']] = $r;
    }

    // โหลดใบลาที่อนุมัติแล้ว (เผื่อคาบเกี่ยววันก่อนหน้าสำหรับกะข้ามคืน)
    $lookbackStart = (new DateTimeImmutable($startDate . ' 00:00:00', new DateTimeZone($tzName)))
        ->modify('-1 day')->format('Y-m-d');
    $lookaheadEnd = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone($tzName)))
        ->modify('+1 day')->format('Y-m-d');

    $stLeave = $pdo->prepare(
        'SELECT id, employee_id, leave_type, leave_scope, start_date, end_date, start_at, end_at, manager_status, hr_status
         FROM leave_requests
         WHERE organization_id = :oid
           AND start_date <= :ed AND end_date >= :sd
           AND (hr_status = \'approved\' OR (hr_status = \'pending\' AND manager_status = \'approved\'))'
    );
    $stLeave->execute([':oid' => $orgId, ':sd' => $lookbackStart, ':ed' => $endDate]);
    $leavesByEmp = [];
    foreach ($stLeave->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lv) {
        $leavesByEmp[(string)$lv['employee_id']][] = $lv;
    }

    // โหลด time_logs เฉพาะ valid check_in / check_out
    $stLogs = $pdo->prepare(
        'SELECT employee_id, log_type, logged_at
         FROM time_logs
         WHERE organization_id = :oid
           AND status = \'valid\'
           AND log_type IN (\'check_in\', \'check_out\')
           AND logged_at >= (:sd::date - INTERVAL \'1 day\')
           AND logged_at <  (:ed::date + INTERVAL \'2 days\')
         ORDER BY logged_at ASC'
    );
    $stLogs->execute([':oid' => $orgId, ':sd' => $startDate, ':ed' => $endDate]);
    $logsByEmp = [];
    foreach ($stLogs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lg) {
        $logsByEmp[(string)$lg['employee_id']][] = $lg;
    }

    $rows = [];
    $periodStart = new DateTimeImmutable($startDate, new DateTimeZone($tzName));
    $periodEnd   = new DateTimeImmutable($endDate, new DateTimeZone($tzName));

    for ($d = $periodStart; $d <= $periodEnd; $d = $d->modify('+1 day')) {
        $workDate = $d->format('Y-m-d');
        foreach ($employees as $emp) {
            $eid = (string)$emp['id'];
            $sch = $schedules[$eid][$workDate] ?? null;
            $isDayOff = is_array($sch) ? (bool)$sch['is_day_off'] : false;

            $shift = [
                'start_time'         => $sch['start_time'] ?? $emp['def_start'] ?? '09:00:00',
                'end_time'           => $sch['end_time'] ?? $emp['def_end'] ?? '18:00:00',
                'grace_late_minutes' => (int)($sch['grace_late_minutes'] ?? $emp['def_grace'] ?? 0),
                'is_overnight'       => (bool)($sch['is_overnight'] ?? $emp['def_overnight'] ?? false),
                'is_day_off'         => $isDayOff,
            ];

            // กรองใบลาที่ตรงกับวันทำงาน
            $dayLeaves = [];
            foreach ($leavesByEmp[$eid] ?? [] as $lv) {
                if ($workDate >= (string)$lv['start_date'] && $workDate <= (string)$lv['end_date']) {
                    $dayLeaves[] = $lv;
                }
            }

            // จับคู่ check_in แรกและ check_out สุดท้ายของหน้าต่างวันทำงาน (เผื่อกะข้ามคืน)
            $winStart = (new DateTimeImmutable($workDate . ' 00:00:00', new DateTimeZone($tzName)))->modify('-4 hours');
            $winEnd   = $shift['is_overnight']
                ? (new DateTimeImmutable($workDate . ' 18:00:00', new DateTimeZone($tzName)))->modify('+1 day')
                : (new DateTimeImmutable($workDate . ' 23:59:59', new DateTimeZone($tzName)))->modify('+4 hours');

            $checkIn = null;
            $checkOut = null;
            foreach ($logsByEmp[$eid] ?? [] as $lg) {
                $dt = (new DateTimeImmutable((string)$lg['logged_at']))->setTimezone(new DateTimeZone($tzName));
                if ($dt < $winStart || $dt > $winEnd) {
                    continue;
                }
                if ($lg['log_type'] === 'check_in' && $checkIn === null) {
                    $checkIn = $dt->format(DateTimeInterface::ATOM);
                } elseif ($lg['log_type'] === 'check_out') {
                    $checkOut = $dt->format(DateTimeInterface::ATOM);
                }
            }

            $calc = hrComputeAttendanceDay([
                'work_date'                 => $workDate,
                'timezone'                  => $tzName,
                'shift_start_time'          => (string)$shift['start_time'],
                'shift_end_time'            => (string)$shift['end_time'],
                'grace_late_minutes'        => (int)$shift['grace_late_minutes'],
                'is_overnight'        => (bool)$shift['is_overnight'],
                'is_day_off'                => (bool)$shift['is_day_off'],
                'late_grace_mode'           => (string)$settings['late_grace_mode'],
                'early_leave_grace_minutes' => (int)$settings['early_leave_grace_minutes'],
                'first_check_in'               => $checkIn,
                'last_check_out'              => $checkOut,
                'approved_leaves'                    => $dayLeaves,
            ]);

            $rows[] = [
                'employee_id'   => $eid,
                'employee_code' => (string)$emp['employee_code'],
                'full_name'     => (string)$emp['full_name'],
                'work_date'     => $workDate,
                'check_in'      => $checkIn,
                'check_out'     => $checkOut,
                'calc'          => $calc,
            ];
        }
    }

    return $rows;
}