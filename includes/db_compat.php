<?php
declare(strict_types=1);

function hrDbDriver(PDO $pdo): string
{
    return strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
}

function hrSqlIdent(PDO $pdo, string $ident): string
{
    $clean = preg_replace('/[^A-Za-z0-9_]/', '', $ident) ?? '';
    if ($clean === '') {
        throw new InvalidArgumentException('Invalid SQL identifier');
    }
    $driver = hrDbDriver($pdo);
    return $driver === 'mysql' ? '`' . $clean . '`' : '"' . $clean . '"';
}

function hrSqlColumns(PDO $pdo, string $table): array
{
    $driver = hrDbDriver($pdo);
    $clean  = preg_replace('/[^A-Za-z0-9_]/', '', $table) ?? '';
    if ($clean === '') {
        return [];
    }

    if ($driver === 'pgsql') {
        $st = $pdo->prepare(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = :schema AND table_name = :tbl'
        );
        $st->execute([':schema' => 'public', ':tbl' => $clean]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    if ($driver === 'sqlite') {
        $st = $pdo->query('PRAGMA table_info(' . hrSqlIdent($pdo, $clean) . ')');
        $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        return array_values(array_filter(array_map(
            static fn(array $r): string => (string)($r['name'] ?? ''),
            $rows
        )));
    }

    $st = $pdo->prepare(
        'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :tbl'
    );
    $st->execute([':tbl' => $clean]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function hrIsUuid(string $val): bool
{
    return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($val));
}

function hrFindEmployeeByOrgAndLine(PDO $pdo, string $lineUserId, string $orgId = ''): ?array
{
    $tbl    = hrSqlIdent($pdo, 'employees');
    $cols   = hrSqlColumns($pdo, 'employees');
    $hasOrg = in_array('organization_id', $cols, true);
    $hasSt  = in_array('status', $cols, true);

    $sql = "SELECT * FROM {$tbl} WHERE TRIM(line_user_id) = :lid";
    $params = [':lid' => trim($lineUserId)];

    if ($hasOrg && $orgId !== '') {
        $sql .= ' AND organization_id = :oid';
        $params[':oid'] = trim($orgId);
    }

    if ($hasSt) {
        $sql .= " ORDER BY CASE WHEN LOWER(COALESCE(status, '')) = 'active' THEN 0 ELSE 1 END";
    }
    $sql .= ' LIMIT 1';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
