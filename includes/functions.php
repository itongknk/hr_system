<?php
declare(strict_types=1);

/**
 * คำนวณระยะทางระหว่างพิกัด 2 จุดด้วย Haversine Formula (หน่วยเป็นเมตร)
 */
function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371000.0;

    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);

    $a = sin($dLat / 2.0) * sin($dLat / 2.0)
       + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2.0) * sin($dLon / 2.0);
    $c = 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

    return $earthRadius * $c;
}

/**
 * คำนวณจำนวนวันลาระหว่างวันที่เริ่มและวันที่สิ้นสุด (ข้ามวันเสาร์-อาทิตย์)
 */
function calculateLeaveDays(string $startDate, string $endDate, array $holidays = []): int
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        return 0;
    }
    if ($startDate > $endDate) {
        return 0;
    }

    $holidaySet = array_flip($holidays);
    $start = new DateTimeImmutable($startDate);
    $end   = new DateTimeImmutable($endDate)->modify('+1 day');

    $days = 0;
    for ($cur = $start; $cur < $end; $cur = $cur->modify('+1 day')) {
        $dayOfWeek = (int)$cur->format('N'); // 1 = จันทร์ ... 7 = อาทิตย์
        $ymd = $cur->format('Y-m-d');
        if ($dayOfWeek < 6 && !isset($holidaySet[$ymd])) {
            $days++;
        }
    }

    return $days;
}

/**
 * แปลงวันที่ ค.ศ. เป็น พ.ศ. ภาษาไทย
 */
function formatDateThai(?string $dateString, bool $showTime = false): string
{
    if ($dateString === null || trim($dateString) === '' || $dateString === '0000-00-00' || $dateString === '0000-00-00 00:00:00') {
        return '-';
    }

    $timestamp = strtotime($dateString);
    if ($timestamp === false) {
        return '-';
    }

    $thaiMonths = [
        1  => 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
        7  => 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.',
    ];

    $day       = date('j', $timestamp);
    $month     = $thaiMonths[(int)date('n', $timestamp)] ?? '';
    $buddhistY = (int)date('Y', $timestamp) + 543;

    $formatted = "{$day} {$month} {$buddhistY}";
    if ($showTime) {
        $formatted .= ' เวลา ' . date('H:i น.', $timestamp);
    }

    return $formatted;
}

/**
 * คืนค่า CSS Class สำหรับ Badge สถานะการลา
 */
function getStatusBadgeClass(?string $status): string
{
    switch (strtolower(trim((string)$status))) {
        case 'approved':
            return 'bg-success';
        case 'rejected':
            return 'bg-danger';
        case 'pending':
            return 'bg-warning text-dark';
        default:
            return 'bg-secondary';
    }
}
