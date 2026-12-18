<?php
declare(strict_types=1);

/** OFX preview is read-only and scoped to the authenticated user. */
function finance_ofx_preview(PDO $db, int $uid, string $content, ?string $accountId = null): array {
    $accountId = $accountId === '' ? null : $accountId;
    if ($accountId !== null && !in_array($accountId, array_column(finance_load_set($db, $uid, 'accounts'), 'id'), true)) {
        return ['status' => 404, 'body' => ['error' => 'account_not_found']];
    }
    $parsed = parse_ofx($content);
    if (!$parsed['ok']) {
        return ['status' => 400, 'body' => ['error' => $parsed['error']]];
    }

    // Include variable incomes: OFX credits are persisted as income_var, not income.
    // Kind is part of the key so a deposit never hides a different withdrawal.
    $existing = [];
    foreach (['expense' => 'expense', 'income' => 'income', 'income_var' => 'income'] as $set => $kind) {
        foreach (finance_load_set($db, $uid, $set) as $record) {
            $date = $record['date'] ?? null;
            $value = $record['valor'] ?? $record['value'] ?? null;
            if (!is_string($date) || $date === '' || !is_numeric($value)) continue;
            // Lancamento de outra conta nao e duplicata desta; sem conta (legado) continua contando.
            $recordAccount = $record['accountId'] ?? null;
            if ($accountId !== null && $recordAccount !== null && $recordAccount !== '' && $recordAccount !== $accountId) continue;
            $key = $kind . '|' . $date . '|' . number_format(abs((float)$value), 2, '.', '');
            $existing[$key] = true;
        }
    }

    $importedFitids = [];
    if ($accountId !== null) {
        $stmt = $db->prepare('SELECT fitid FROM transactions WHERE user_id = ? AND account_id = ? AND fitid IS NOT NULL');
        $stmt->execute([$uid, $accountId]);
        $importedFitids = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    $rows = [];
    $seenFitid = [];
    foreach ($parsed['rows'] as $row) {
        $key = $row['kind'] . '|' . ($row['date'] ?? '') . '|' . number_format($row['value'], 2, '.', '');
        $fitid = $row['fitid'] ?? null;
        $repeatedFitid = is_string($fitid) && $fitid !== '' && isset($seenFitid[$fitid]);
        if (is_string($fitid) && $fitid !== '') $seenFitid[$fitid] = true;
        $alreadyImported = is_string($fitid) && $fitid !== '' && isset($importedFitids[$fitid]);
        $row['already_imported'] = $alreadyImported;
        $row['fitid_duplicate'] = $alreadyImported || $repeatedFitid;
        $row['dup'] = isset($existing[$key]) || $row['fitid_duplicate'];
        $rows[] = $row;
    }
    return ['status' => 200, 'body' => ['ok' => true, 'rows' => $rows, 'skipped' => $parsed['skipped']]];
}
