<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Schema
{
    public static function name($suffix = '')
    {
        return 'addon_six_recommend_public_'.($suffix === '' ? 'reward' : $suffix);
    }

    public static function table($suffix): string
    {
        $name = Db::name(self::name($suffix))->getTable();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
            throw new \RuntimeException('数据库表名前缀无效');
        }
        return '`'.$name.'`';
    }

    public static function install(): void
    {
        $tables = [
            'setting' => 'k varchar(80) PRIMARY KEY, v text NOT NULL',
            'promoter' => 'id int unsigned AUTO_INCREMENT PRIMARY KEY, client_id int unsigned NOT NULL,
                identify char(32) NOT NULL, withdrawable_amount decimal(18,2) NOT NULL DEFAULT 0,
                pending_amount decimal(18,2) NOT NULL DEFAULT 0, active_amount decimal(18,2) NOT NULL DEFAULT 0,
                frozen_amount decimal(18,2) NOT NULL DEFAULT 0, update_time int unsigned NOT NULL DEFAULT 0,
                UNIQUE KEY client_unique(client_id), UNIQUE KEY code_unique(identify)',
            'invite' => 'client_id int unsigned PRIMARY KEY, promoter_id int unsigned NOT NULL,
                registered_at int unsigned NOT NULL, KEY promoter(promoter_id)',
            'product' => 'product_id int unsigned PRIMARY KEY, ratio tinyint unsigned NOT NULL,
                amount decimal(18,2) NOT NULL, renew_ratio tinyint unsigned NOT NULL, renew_amount decimal(18,2) NOT NULL',
            'reward' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, client_id int unsigned NOT NULL,
                product_id int unsigned NOT NULL, buy_amount decimal(18,2) NOT NULL, ratio tinyint unsigned NOT NULL,
                awards_amount decimal(18,2) NOT NULL, original_awards_amount decimal(18,2) NOT NULL,
                refund_amount decimal(18,2) NOT NULL, surplus_time int unsigned NOT NULL, status varchar(16) NOT NULL,
                frozen tinyint unsigned NOT NULL, promoter_id int unsigned NOT NULL, invalid_reason text NOT NULL,
                create_time int unsigned NOT NULL, update_time int unsigned NOT NULL, frozen_time int unsigned NOT NULL,
                unfrozen_time int unsigned NOT NULL, due_time int unsigned NOT NULL, type varchar(16) NOT NULL,
                host_id int unsigned NOT NULL, order_id int unsigned NOT NULL, order_item_id int unsigned NOT NULL,
                event_key varchar(80) NOT NULL, installment_enabled tinyint unsigned NOT NULL, rule_snapshot text NOT NULL,
                UNIQUE KEY event_unique(event_key), KEY order_source(order_id), KEY owner(promoter_id,id),
                KEY release_scan(installment_enabled,status,due_time,id)',
            'item' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, recommend_id bigint unsigned NOT NULL,
                order_item_id int unsigned NOT NULL, host_id int unsigned NOT NULL, product_id int unsigned NOT NULL,
                client_id int unsigned NOT NULL, buy_amount decimal(18,2) NOT NULL,
                UNIQUE KEY item_unique(recommend_id,order_item_id), KEY service_source(host_id)',
            'paid_intent' => 'order_id int unsigned PRIMARY KEY, type varchar(16) NOT NULL, status varchar(20) NOT NULL,
                identity_json text NOT NULL, payload_json longtext NULL, attempts int unsigned NOT NULL DEFAULT 0,
                next_at int unsigned NOT NULL DEFAULT 0, reason varchar(80) NOT NULL DEFAULT \'\',
                create_time int unsigned NOT NULL, update_time int unsigned NOT NULL,
                KEY retry_scan(status,next_at,order_id)',
            'evidence_review' => 'order_id int unsigned PRIMARY KEY, actor_id int unsigned NOT NULL,
                evidence_ref varchar(200) NOT NULL, note varchar(500) NOT NULL,
                payload_hash char(64) NOT NULL, reviewed_at int unsigned NOT NULL',
            'cycle_snapshot' => 'order_item_id int unsigned PRIMARY KEY, order_id int unsigned NOT NULL,
                host_id int unsigned NOT NULL, duration int unsigned NOT NULL, cycle_name varchar(255) NOT NULL,
                create_time int unsigned NOT NULL',
            'installment' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, recommend_id bigint unsigned NOT NULL,
                order_item_id int unsigned NOT NULL, `sequence` int unsigned NOT NULL, period_count int unsigned NOT NULL,
                service_start int unsigned NOT NULL, service_end int unsigned NOT NULL, buy_cents bigint NOT NULL,
                refund_cents bigint NOT NULL, original_cents bigint NOT NULL, net_cents bigint NOT NULL,
                basis_cents bigint NULL, basis_refund_cents bigint NULL, due_time int unsigned NOT NULL,
                surplus_time int unsigned NOT NULL, status varchar(16) NOT NULL, create_time int unsigned NOT NULL,
                update_time int unsigned NOT NULL DEFAULT 0, UNIQUE KEY period_unique(recommend_id,order_item_id,`sequence`),
                KEY release_scan(status,due_time,recommend_id)',
            'credit_transfer' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, client_id int unsigned NOT NULL,
                request_key char(32) NOT NULL, amount decimal(18,2) NOT NULL, create_time int unsigned NOT NULL,
                UNIQUE KEY transfer_unique(client_id,request_key)',
        ];
        foreach ($tables as $suffix => $columns) {
            Db::execute('CREATE TABLE IF NOT EXISTS '.self::table($suffix).' ('.$columns.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        $settings = [
            'accounting_started_at' => time(),
            'independent_registration_started_at' => time(),
            'official_hook_capture_after' => time(),
            'freeze_days' => 30,
            'reconciliation_hold_orders' => '[]',
        ];
        foreach ($settings as $key => $value) {
            Db::execute('INSERT IGNORE INTO '.self::table('setting').' (k,v) VALUES (?,?)', [$key, (string)$value]);
        }
    }
}
