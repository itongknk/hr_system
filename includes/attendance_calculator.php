<?php
declare(strict_types=1);

function hrComputeAttendanceDay(array $ctx): array
{
    $tzName = (string)($ctx['timezone'] ?? 'Asia/Bangkok');
    $tz = new DateTimeZone($tzName);

    $workDate = (string)$ctx['work_date']; // YYYY-MM-DD
    $isDayOff = (bool)($ctx['is_day_off'] ?? false);
    $isHoliday = (bool)($ctx['is_holiday'] ?? false);

    $shiftStart = (string)($ctx['shift_start_time'] ?? '09:00:00');
    $shiftEnd   = (string)($ctx['shift_end_time'] ?? '18:00:00');
    $isOvernight = (bool)($ctx['is_overnight'] ?? false);
    $graceLateMin = max(0, (int)($ctx['grace_late_minutes'] ?? 0));

    $graceMode = (string)($ctx['late_grace_mode'] ?? 'grace_only'); // grace_only | strict_after_grace
    $earlyGraceMin = max(0, (int)($ctx['early_leave_grace_minutes'] ?? 0));

    $leaves = is_array($ctx['approved_leaves'] ?? null) ? $ctx['approved_leaves'] : [];

    // 1) สร้างช่วงเวลาทำงานคาดหวังของกะ (DateTimeImmutable ตาม timezone องค์กร)
    $shiftStartDt = new DateTimeImmutable("{$workDate} {$shiftStart}", $tz);
    $endDate = $isOvernight
        ? $shiftStartDt->modify('+1 day')->format('Y-m-d')
        : $workDate;
    $shiftEndDt = new DateTimeImmutable("{$endDate} {$shiftEnd}", $tz);
    if ($shiftEndDt <= $shiftStartDt) {
        $shiftEndDt = $shiftEndDt->modify('+1 day');
    }

    // 2) ตรวจใบลาเต็มวัน
    foreach ($leaves as $lv) {
        $scope = strtolower((string)($lv['leave_scope'] ?? 'full_day'));
        if ($scope === 'full_day') {
            return [
                'status' => 'leave_full_day',
                'expected_in' => $shiftStartDt->format(DATE_ATOM),
                'expected_out' => $shiftEndDt->format(DATE_ATOM),
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'missing_checkout' => false,
            ];
        }
    }

    if ($isDayOff || $isHoliday) {
        return [
            'status' => $isHoliday ? 'holiday' : 'day_off',
            'expected_in' => null,
            'expected_out' => null,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'missing_checkout' => false,
        ];
    }

    // 3) ปรับช่วง expected_in / expected_out ตามใบลาบางส่วน (morning / afternoon / custom_window)
    $expectedIn = $shiftStartDt;
    $expectedOut = $shiftEndDt;
    $leaveDeductionMinutes = 0;

    foreach ($leaves as $lv) {
        $scope = strtolower((string)($lv['leave_scope'] ?? ''));
        $lvStart = !empty($lv['start_at']) ? (new DateTimeImmutable((string)$lv['start_at']))->setTimezone($tz) : null;
        $lvEnd   = !empty($lv['end_at'])   ? (new DateTimeImmutable((string)$lv['end_at']))->setTimezone($tz)   : null;

        if ($scope === 'morning') {
            $cutoff = $lvEnd ?? $shiftStartDt->modify('+4 hours');
            if ($cutoff > $expectedIn && $cutoff < $expectedOut) {
                $leaveDeductionMinutes += (int)floor(($cutoff->getTimestamp() - $expectedIn->getTimestamp()) / 60);
                $expectedIn = $cutoff;
            }
        } elseif ($scope === 'afternoon') {
            $cutoff = $lvStart ?? $shiftEndDt->modify('-4 hours');
            if ($cutoff > $expectedIn && $cutoff < $expectedOut) {
                $leaveDeductionMinutes += (int)floor(($expectedOut->getTimestamp() - $cutoff->getTimestamp()) / 60);
                $expectedOut = $cutoff;
            }
        } elseif ($scope === 'custom_window' && $lvStart && $lvEnd && $lvEnd > $lvStart) {
            $ovStart = $lvStart > $shiftStartDt ? $lvStart : $shiftStartDt;
            $ovEnd   = $lvEnd < $shiftEndDt ? $lvEnd : $shiftEndDt;
            if ($ovEnd > $ovStart) {
                $leaveDeductionMinutes += (int)floor(($ovEnd->getTimestamp() - $ovStart->getTimestamp()) / 60);
                if ($ovStart <= $expectedIn && $ovEnd > $expectedIn) {
                    $expectedIn = $ovEnd;
                }
                if ($ovEnd >= $expectedOut && $ovStart < $expectedOut) {
                    $expectedOut = $ovStart;
                }
            }
        }
    }

    $firstInRaw  = !empty($ctx['first_check_in'])  ? (new DateTimeImmutable((string)$ctx['first_check_in']))->setTimezone($tz)  : null;
    $lastOutRaw  = !empty($ctx['last_check_out'])  ? (new DateTimeImmutable((string)$ctx['last_check_out']))->setTimezone($tz)  : null;

    if ($firstInRaw === null) {
        return [
            'status' => 'absent',
            'expected_in' => $expectedIn->format(DATE_ATOM),
            'expected_out' => $expectedOut->format(DATE_ATOM),
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'missing_checkout' => false,
            'leave_deduction_minutes' => $leaveDeductionMinutes,
        ];
    }

    // 4) คำนวณสาย (ห้ามปัดเศษก่อนเทียบ grace)
    $rawLateMin = (int)floor(($firstInRaw->getTimestamp() - $expectedIn->getTimestamp()) / 60);
    $lateMinutes = 0;
    if ($rawLateMin > $graceLateMin) {
        $lateMinutes = ($graceMode === 'strict_after_grace')
            ? $rawLateMin
            : ($rawLateMin - $graceLateMin);
    }

    // 5) คำนวณออกก่อน / ขาด check-out
    $missingCheckout = ($lastOutRaw === null || $lastOutRaw <= $firstInRaw);
    $earlyLeaveMinutes = 0;
    if (!$missingCheckout) {
        $rawEarlyMin = (int)floor(($expectedOut->getTimestamp() - $lastOutRaw->getTimestamp()) / 60);
        if ($rawEarlyMin > $earlyGraceMin) {
            $earlyLeaveMinutes = $rawEarlyMin - $earlyGraceMin;
        }
    }

    $status = 'on_time';
    if ($missingCheckout) {
        $status = 'missing_checkout';
    } elseif ($lateMinutes > 0 && $earlyLeaveMinutes > 0) {
        $status = 'late_and_early_leave';
    } elseif ($lateMinutes > 0) {
        $status = 'late';
    } elseif ($earlyLeaveMinutes > 0) {
        $status = 'early_leave';
    }

    return [
        'status' => $status,
        'expected_in' => $expectedIn->format(DATE_ATOM),
        'expected_out' => $expectedOut->format(DATE_ATOM),
        'late_minutes' => $lateMinutes,
        'early_leave_minutes' => $earlyLeaveMinutes,
        'missing_checkout' => $missingCheckout,
        'leave_deduction_minutes' => $leaveDeductionMinutes,
    ];
}