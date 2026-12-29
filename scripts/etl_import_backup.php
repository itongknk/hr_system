<?php
declare(strict_types=1);

require_once '/var/www/html/includes/config.php';
require_once '/var/www/html/includes/auth.php';

$apply = in_array('--apply', $argv, true);
$sqlPath = '/var/www/html/backups/company_db_20261209_095250.sql';
$actorEmployeeId = null;

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--file=')) {
        $val = trim(substr($arg, 7));
        if ($val !== '') $sqlPath = $val;
    } elseif (str_starts_with($arg, '--actor-employee-id=')) {
        $val = trim(substr($arg, 20));
        if ($val !== '') $actorEmployeeId = $val;
    }
}

if (!is_file($sqlPath)) {
    fwrite(STDERR, "Backup file not found: {$sqlPath}\n");
    exit(1);
}

$orgStmt = $pdo->prepare("SELECT id, code FROM organizations WHERE code = 'DEFAULT' LIMIT 1");
$orgStmt->execute();
$org = $orgStmt->fetch(PDO::FETCH_ASSOC);
if (!$org) {
    fwrite(STDERR, "DEFAULT organization not found.\n");
    exit(1);
}
$orgId = (string)$org['id'];

$bytes = (string)file_get_contents($sqlPath);
if (str_starts_with($bytes, "\xFF\xFE")) {
    $raw = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
} elseif (str_starts_with($bytes, "\xFE\xFF")) {
    $raw = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
} elseif (str_starts_with($bytes, "\xEF\xBB\xBF")) {
    $raw = substr($bytes, 3);
} else {
    $raw = substr_count($bytes, "\0") > 100
        ? mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE')
        : $bytes;
}
$raw = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ""], $raw);

$tableCols = [];
if (preg_match_all('/CREATE TABLE\s+`?([a-z0-9_]+)`?\s*\(\s*(.*?)\n\)\s*ENGINE=/is', $raw, $cMatches, PREG_SET_ORDER)) {
    foreach ($cMatches as $cm) {
        $tbl = strtolower($cm[1]);
        $cols = [];
        foreach (explode("\n", $cm[2]) as $line) {
            $t = ltrim($line);
            if ($t === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|CONSTRAINT|FULLTEXT|SPATIAL)\b/i', $t)) {
                continue;
            }
            if (preg_match('/^`([^`]+)`/', $t, $colM)) {
                $cols[] = $colM[1];
            }
        }
        $tableCols[$tbl] = $cols;
    }
}

function splitSqlTuples(string $valuesPart): array
{
    $tuples = [];
    $len = strlen($valuesPart);
    $inQuote = false;
    $q = '';
    $depth = 0;
    $start = null;

    for ($i = 0; $i < $len; $i++) {
        $ch = $valuesPart[$i];
        if ($inQuote) {
            if ($ch === '\\') { $i++; continue; }
            if ($ch === $q) {
                if ($i + 1 < $len && $valuesPart[$i + 1] === $q) { $i++; continue; }
                $inQuote = false;
            }
            continue;
        }
        if ($ch === "'" || $ch === '"') { $inQuote = true; $q = $ch; continue; }
        if ($ch === '(') {
            if ($depth === 0) $start = $i + 1;
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
            if ($depth === 0 && $start !== null) {
                $tuples[] = substr($valuesPart, $start, $i - $start);
                $start = null;
            }
        }
    }
    return $tuples;
}

function parseSqlTuple(string $tuple): array
{
    $vals = [];
    $len = strlen($tuple);
    $inQuote = false;
    $q = '';
    $buf = '';
    $wasQuoted = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $tuple[$i];
        if ($inQuote) {
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $tuple[$i + 1];
                $buf .= match ($next) {
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '0' => "\0",
                    default => $next,
                };
                $i++;
                continue;
            }
            if ($ch === $q) {
                if ($i + 1 < $len && $tuple[$i + 1] === $q) {
                    $buf .= $q;
                    $i++;
                    continue;
                }
                $inQuote = false;
                continue;
            }
            $buf .= $ch;
            continue;
        }
        if ($ch === "'" || $ch === '"') { $inQuote = true; $q = $ch; $wasQuoted = true; continue; }
        if ($ch === ',') {
            $vals[] = (!$wasQuoted && strtoupper(trim($buf)) === 'NULL') ? null : $buf;
            $buf = '';
            $wasQuoted = false;
            continue;
        }
        $buf .= $ch;
    }
    $vals[] = (!$wasQuoted && strtoupper(trim($buf)) === 'NULL') ? null : $buf;
    return $vals;
}

$insertBlocks = 0;
$summary = [];
$rowsByTable = [];
$offset = 0;
$len = strlen($raw);

while ($offset < $len) {
    $pos = stripos($raw, 'INSERT ', $offset);
    if ($pos === false) break;
    if ($pos > 0 && preg_match('/[A-Za-z0-9_]/', $raw[$pos - 1])) {
        $offset = $pos + 7;
        continue;
    }

    $inQuote = false;
    $q = '';
    $endPos = null;
    for ($i = $pos; $i < $len; $i++) {
        $ch = $raw[$i];
        if ($inQuote) {
            if ($ch === '\\') { $i++; continue; }
            if ($ch === $q) {
                if ($i + 1 < $len && $raw[$i + 1] === $q) { $i++; continue; }
                $inQuote = false;
            }
            continue;
        }
        if ($ch === "'" || $ch === '"') { $inQuote = true; $q = $ch; continue; }
        if ($ch === ';') { $endPos = $i; break; }
    }
    if ($endPos === null) break;

    $stmt = substr($raw, $pos, $endPos - $pos);
    $offset = $endPos + 1;

    if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?([a-z0-9_]+)`?\s*(?:\(([^)]*)\))?\s*VALUES\s*(.+)$/is', trim($stmt), $m)) {
        $insertBlocks++;
        $tbl = strtolower($m[1]);
        $cols = $tableCols[$tbl] ?? [];
        if (trim((string)($m[2] ?? '')) !== '') {
            $cols = array_map(static fn($c) => trim(str_replace('`', '', $c)), explode(',', (string)$m[2]));
        }
        $tuples = splitSqlTuples((string)$m[3]);
        $summary[$tbl] = ($summary[$tbl] ?? 0) + count($tuples);
        foreach ($tuples as $t) {
            $rowsByTable[$tbl][] = [$cols, parseSqlTuple($t)];
        }
    }
}

echo "Mode: " . ($apply ? "APPLY" : "DRY-RUN") . "\n";
echo "DEFAULT organization_id: {$orgId}\n";
echo "Matched INSERT blocks: {$insertBlocks}\n";
foreach ($summary as $tbl => $cnt) {
    echo sprintf("  - %-30s : %d row(s) (cols=%d)\n", $tbl, $cnt, count($tableCols[$tbl] ?? []));
}

if (!$apply) {
    exit(0);
}

$pdo->beginTransaction();
try {
    $branchMap = [];
    $branchesMissingCoords = 0;
    foreach ($rowsByTable['branch_locations'] ?? [] as [$cols, $vals]) {
        if ($cols === [] || count($cols) !== count($vals)) continue;
        $row = array_combine($cols, $vals);
        if (!is_array($row) || empty($row['branch_name'])) continue;

        $name = (string)$row['branch_name'];
        $srcId = trim((string)($row['id'] ?? ''));
        $code = $srcId !== ''
            ? 'BR_' . substr(preg_replace('/[^A-Za-z0-9]+/', '', $srcId), 0, 28)
            : 'BR_' . strtoupper(substr(md5($name), 0, 8));

        $lat = ($row['latitude'] ?? '') !== '' ? (string)$row['latitude'] : null;
        $lng = ($row['longitude'] ?? '') !== '' ? (string)$row['longitude'] : null;
        if ($lat === null || $lng === null || $lat === $lng) {
            $branchesMissingCoords++;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO branches (organization_id, code, name, latitude, longitude, radius_meters, is_active)
             VALUES (:org_id, :code, :name, :lat, :lng, :radius, :active)
             ON CONFLICT (organization_id, code) DO UPDATE SET name = EXCLUDED.name
             RETURNING id'
        );
        $stmt->execute([
            ':org_id' => $orgId,
            ':code'   => $code,
            ':name'   => $name,
            ':lat'    => $lat,
            ':lng'    => $lng,
            ':radius' => (int)($row['radius_meters'] ?? 100),
            ':active' => ((string)($row['is_active'] ?? '1') === '1') ? 't' : 'f',
        ]);
        $bid = $stmt->fetchColumn();
        if ($bid && $srcId !== '') {
            $branchMap[$srcId] = (string)$bid;
        }
    }

    $empByLine = [];
    $seenLine = [];
    $skippedEmployeesNoLine = 0;
    foreach ($rowsByTable['employees'] ?? [] as [$cols, $vals]) {
        if ($cols === [] || count($cols) !== count($vals)) continue;
        $row = array_combine($cols, $vals);
        if (!is_array($row)) continue;

        $code = trim((string)($row['employee_code'] ?? $row['id'] ?? ''));
        $name = trim((string)($row['full_name'] ?? ''));
        if ($code === '' || $name === '') continue;

        $lineUid = trim((string)($row['line_user_id'] ?? ''));
        if ($lineUid === '') {
            $skippedEmployeesNoLine++;
        } elseif (isset($seenLine[$lineUid])) {
            $lineUid = '';
        } else {
            $seenLine[$lineUid] = true;
        }
        $role = hrNormalizeRole((string)($row['role_code'] ?? $row['role'] ?? 'employee'));

        $stmt = $pdo->prepare(
            'INSERT INTO employees (organization_id, employee_code, line_user_id, full_name, role_code, status)
             VALUES (:org_id, :code, :line_uid, :name, :role_code, :status)
             ON CONFLICT (organization_id, employee_code) DO UPDATE SET
                full_name = EXCLUDED.full_name,
                role_code = EXCLUDED.role_code
             RETURNING id'
        );
        $stmt->execute([
            ':org_id'    => $orgId,
            ':code'      => substr($code, 0, 64),
            ':line_uid'  => $lineUid !== '' ? $lineUid : null,
            ':name'      => $name,
            ':role_code' => $role,
            ':status'    => 'active',
        ]);
        $eid = $stmt->fetchColumn();
        if ($eid && $lineUid !== '') {
            $empByLine[$lineUid] = (string)$eid;
        }
    }

    $insertedTimeLogs = 0;
    $skippedDuplicate = 0;
    $skippedUnmatched = 0;

    $tlStmt = $pdo->prepare(
        'INSERT INTO time_logs (organization_id, employee_id, log_type, logged_at, latitude, longitude, source, status)
         VALUES (:org_id, :emp_id, :log_type, :logged_at, :lat, :lng, :source, :status)
         ON CONFLICT (organization_id, employee_id, log_type, logged_at, source)
         WHERE source = \'etl_backup\' DO NOTHING'
    );

    foreach ($rowsByTable['time_logs'] ?? [] as [$cols, $vals]) {
        if ($cols === [] || count($cols) !== count($vals)) continue;
        $row = array_combine($cols, $vals);
        if (!is_array($row)) continue;

        $lineUid = trim((string)($row['line_user_id'] ?? ''));
        $eid = $empByLine[$lineUid] ?? null;
        if (!$eid) {
            $skippedUnmatched++;
            continue;
        }

        $rawType = strtoupper(trim((string)($row['log_type'] ?? $row['type'] ?? 'IN')));
        $logType = match ($rawType) {
            'IN', 'CHECK_IN' => 'check_in',
            'OUT', 'CHECK_OUT' => 'check_out',
            'BREAK_START' => 'break_start',
            'BREAK_END' => 'break_end',
            default => 'check_in',
        };
        $loggedAt = (string)($row['logged_at'] ?? $row['timestamp'] ?? $row['created_at'] ?? '');
        if ($loggedAt === '') {
            $skippedUnmatched++;
            continue;
        }

        $tlStmt->execute([
            ':org_id'    => $orgId,
            ':emp_id'    => $eid,
            ':log_type'  => $logType,
            ':logged_at' => $loggedAt,
            ':lat'       => ($row['latitude'] ?? '') !== '' ? $row['latitude'] : null,
            ':lng'       => ($row['longitude'] ?? '') !== '' ? $row['longitude'] : null,
            ':source'    => 'etl_backup',
            ':status'    => 'valid',
        ]);
        if ($tlStmt->rowCount() > 0) {
            $insertedTimeLogs++;
        } else {
            $skippedDuplicate++;
        }
    }

    $auditPayload = [
        'source_file'              => basename($sqlPath),
        'branches'                 => count($branchMap),
        'branches_missing_coords'  => $branchesMissingCoords,
        'employees'                => count($empByLine),
        'skipped_employees_no_line'=> $skippedEmployeesNoLine,
        'time_logs_inserted'       => $insertedTimeLogs,
        'time_logs_duplicates'     => $skippedDuplicate,
        'time_logs_unmatched'      => $skippedUnmatched,
    ];

    hrLogAudit(
        $pdo,
        $orgId,
        $actorEmployeeId,
        'etl_backup_applied',
        'organizations',
        $orgId,
        null,
        $auditPayload
    );

    $pdo->commit();
    echo "Applied: branches=" . count($branchMap)
        . ", employees=" . count($empByLine)
        . ", time_logs_inserted={$insertedTimeLogs}"
        . ", time_logs_duplicates={$skippedDuplicate}"
        . ", time_logs_unmatched={$skippedUnmatched}\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "ETL failed: " . $e->getMessage() . "\n");
    exit(1);
}