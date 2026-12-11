<?php
/** Read-only review candidates for native paid orders and the independent referral ledger. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "CLI and PDO MySQL are required.\n");
    exit(2);
}
$options = getopt('', ['from:', 'to::']);
$from = $options['from'] ?? '';
$to = $options['to'] ?? (string) time();
if (!ctype_digit((string) $from) || (int) $from < 1 || !ctype_digit((string) $to) || (int) $to < (int) $from) {
    fwrite(STDERR, "Usage: php tools/inspect-history.php --from=ENABLED_EPOCH [--to=END_EPOCH]\n");
    exit(2);
}
$socket = getenv('V10_AUDIT_MYSQL_SOCKET') ?: '';
$database = getenv('V10_AUDIT_MYSQL_DATABASE') ?: '';
$prefix = getenv('V10_AUDIT_MYSQL_PREFIX') ?: 'idcsmart_';
$user = getenv('V10_AUDIT_MYSQL_USER') ?: '';
$password = getenv('V10_AUDIT_MYSQL_PASSWORD') ?: '';
if (!preg_match('~^/[A-Za-z0-9_./-]+$~D', $socket)
    || !file_exists($socket) || filetype($socket) !== 'socket' || !preg_match('/^[A-Za-z0-9_]+$/D', $database)
    || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix) || $user === '') {
    fwrite(STDERR, "Set a local Unix socket, database, table prefix and read-only DB user in V10_AUDIT_MYSQL_* environment variables.\n");
    exit(2);
}
try {
    $pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4', $user, $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION READ ONLY');
} catch (Throwable $error) {
    fwrite(STDERR, 'Read-only database connection failed: ' . get_class($error) . "\n");
    exit(1);
}
try {
    $exists = static function (string $name) use ($pdo, $database, $prefix): bool {
        static $cache = [];
        if (array_key_exists($name, $cache)) { return $cache[$name]; }
        $query = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
        $query->execute([$database, $prefix . $name]);
        return $cache[$name] = (bool) $query->fetchColumn();
    };
    $table = static function (string $name) use ($prefix): string { return '`' . $prefix . $name . '`'; };
    $report = ['scope' => 'known_enabled_interval_only', 'from_epoch' => (int) $from, 'to_epoch' => (int) $to,
        'read_only' => true, 'skipped_missing_tables' => [], 'findings' => []];
    $record = static function (string $reason, int $id) use (&$report): void {
        if (!isset($report['findings'][$reason])) { $report['findings'][$reason] = ['count' => 0, 'order_ids' => []]; }
        ++$report['findings'][$reason]['count'];
        if (count($report['findings'][$reason]['order_ids']) < 100) {
            $report['findings'][$reason]['order_ids'][] = $id;
        }
    };
    foreach (['order', 'addon_six_recommend_public_paid_intent', 'addon_six_recommend_public_reward',
        'addon_six_recommend_public_setting', 'addon_six_recommend_public_item', 'refund_record'] as $name) {
        if (!$exists($name)) { $report['skipped_missing_tables'][] = $name; }
    }
    if ($exists('order') && $exists('addon_six_recommend_public_paid_intent')) {
        $orders = $table('order');
        $intents = $table('addon_six_recommend_public_paid_intent');
        $query = $pdo->prepare("SELECT i.order_id,i.status,i.reason,i.payload_json,o.pay_time
            FROM {$intents} i JOIN {$orders} o ON o.id=i.order_id
            WHERE o.pay_time BETWEEN ? AND ? AND i.status IN ('Hold','Retry','Ready') ORDER BY i.order_id");
        $query->execute([(int) $from, (int) $to]);
        while ($row = $query->fetch()) {
            $id = (int) $row['order_id'];
            $reason = preg_replace('/[^a-z0-9_]/', '_', (string) $row['reason']);
            if ($row['payload_json'] === null) { $record('missing_original_snapshot_' . $reason, $id); }
            elseif ($row['status'] === 'Retry' || $row['status'] === 'Ready') { $record('settlement_retry_or_ready_' . $reason, $id); }
            else { $record('held_with_snapshot_' . $reason, $id); }
        }
        $settings = $exists('addon_six_recommend_public_setting') ? $table('addon_six_recommend_public_setting') : null;
        $cursor = 0;
        do {
            $accounted = $settings ? "LEFT JOIN {$settings} a ON a.k=CONCAT('paid_order:',o.type,':',o.id)" : '';
            $accountedWhere = $settings ? 'AND a.k IS NULL' : '';
            $query = $pdo->prepare("SELECT o.id FROM {$orders} o LEFT JOIN {$intents} i ON i.order_id=o.id {$accounted}
                WHERE o.id>? AND o.pay_time BETWEEN ? AND ? AND o.status IN ('Paid','Refunded')
                AND o.type IN ('new','renew') AND o.amount>0 AND i.order_id IS NULL {$accountedWhere}
                ORDER BY o.id LIMIT 500");
            $query->execute([$cursor, (int) $from, (int) $to]);
            $ids = $query->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) { $cursor = (int) $id; $record('paid_without_receipt_candidate_not_proven_commissionable', $cursor); }
        } while (count($ids) === 500);
    }
    if ($exists('addon_six_recommend_public_reward') && $exists('order')) {
        $rewards = $table('addon_six_recommend_public_reward');
        $orders = $table('order');
        $query = $pdo->prepare("SELECT r.order_id FROM {$rewards} r JOIN {$orders} o ON o.id=r.order_id
            WHERE r.status='Pending' AND r.frozen=0 AND r.due_time<?
            AND o.pay_time BETWEEN ? AND ? ORDER BY r.order_id");
        $query->execute([time() - 86400, (int) $from, (int) $to]);
        while ($id = $query->fetchColumn()) { $record('pending_past_due_candidate', (int) $id); }
        if ($exists('refund_record')) {
            $refunds = $table('refund_record');
            $query = $pdo->prepare("SELECT DISTINCT r.order_id FROM {$rewards} r JOIN {$refunds} f ON f.order_id=r.order_id
                WHERE r.status='Active' AND f.refund_type<>'addon' AND f.status NOT IN ('Reject','Cancelled')
                AND r.order_id IN (SELECT id FROM {$orders} WHERE pay_time BETWEEN ? AND ?) ORDER BY r.order_id");
            $query->execute([(int) $from, (int) $to]);
            while ($id = $query->fetchColumn()) { $record('active_reward_with_refund_recheck_candidate', (int) $id); }
            if ($exists('addon_six_recommend_public_item')) {
                $parts = $table('addon_six_recommend_public_item');
                $query = $pdo->prepare("SELECT DISTINCT r.order_id FROM {$rewards} r JOIN {$parts} p ON p.recommend_id=r.id
                    JOIN {$refunds} f ON f.refund_type='addon' AND f.host_id=p.host_id AND f.create_time>=r.create_time
                    JOIN {$orders} o ON o.id=r.order_id
                    WHERE r.status='Active' AND f.status NOT IN ('Reject','Cancelled')
                    AND o.pay_time BETWEEN ? AND ? ORDER BY r.order_id");
                $query->execute([(int) $from, (int) $to]);
                while ($id = $query->fetchColumn()) { $record('active_reward_with_product_refund_recheck_candidate', (int) $id); }
            }
        }
    }
    $pdo->exec('ROLLBACK');
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    $pdo->exec('ROLLBACK');
    fwrite(STDERR, 'History inspection failed: ' . get_class($error) . "\n");
    exit(1);
}
