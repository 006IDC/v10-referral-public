<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Reconciles confirmed native refunds against awards without changing Core refund data. */
final class Refunds
{
    private const REWARD = 'addon_six_recommend_public_reward';
    private const ITEM = 'addon_six_recommend_public_item';
    private const PROMOTER = 'addon_six_recommend_public_promoter';

    public static function addonEnabled(): bool
    {
        return (bool) Db::name('plugin')->where('module','addon')->where('name','IdcsmartRefund')
            ->where('status',1)->count();
    }

    public static function sync($batch = 100)
    {
        $batch = max(1,min(500,(int)$batch));
        try {
            $cursor = (int)Db::name('addon_six_recommend_public_setting')
                ->where('k','refund_scan_cursor')->value('v');
            $ids = Db::name(self::REWARD)->where('order_id','>',0)->where('id','>',$cursor)
                ->order('id')->limit($batch)->column('id');
            if (!$ids) {
                $cursor = 0;
                $ids = Db::name(self::REWARD)->where('order_id','>',0)
                    ->order('id')->limit($batch)->column('id');
            }
            $complete = true;
            foreach ($ids as $id) {
                if (!self::refreshReward((int)$id)) { $complete = false; }
            }
            if ($ids) {
                $next = (int)end($ids);
                $setting = Db::name('addon_six_recommend_public_setting')->where('k','refund_scan_cursor')->find();
                if ($setting) {
                    Db::name('addon_six_recommend_public_setting')->where('k','refund_scan_cursor')->update(['v'=>(string)$next]);
                } else {
                    try { Db::name('addon_six_recommend_public_setting')->insert(['k'=>'refund_scan_cursor','v'=>(string)$next]); }
                    catch (\Throwable $e) { /* A concurrent scanner created the row. */ }
                }
            }
            return $complete;
        } catch (\Throwable $e) {
            error_log('Recommend refund scan failed: '.get_class($e));
            return false;
        }
    }

    public static function refreshPromoter($promoterId)
    {
        $ids = Db::name(self::REWARD)->where('promoter_id',(int)$promoterId)
            ->where('order_id','>',0)->order('id')->column('id');
        foreach ($ids as $id) {
            if (!self::refreshReward((int)$id)) { return false; }
        }
        return true;
    }

    public static function refreshHost($hostId)
    {
        $ids = Db::name(self::ITEM)->where('host_id',(int)$hostId)->column('recommend_id');
        foreach (array_unique($ids) as $id) {
            if (!self::refreshReward((int)$id)) { return false; }
        }
        return true;
    }

    public static function refreshOrder($orderId)
    {
        $ids = Db::name(self::REWARD)->where('order_id',(int)$orderId)->column('id');
        foreach ($ids as $id) {
            if (!self::refreshReward((int)$id)) { return false; }
        }
        return true;
    }

    public static function refreshReward($rewardId)
    {
        try {
            return Db::transaction(function()use($rewardId) {
                $candidate = Db::name(self::REWARD)->where('id',$rewardId)->find();
                if (!$candidate || (int)$candidate['order_id'] <= 0) { return true; }
                if (OrderAllocation::held((int)$candidate['order_id'])) { return false; }
                $promoter = Db::name(self::PROMOTER)->where('id',$candidate['promoter_id'])->lock(true)->find();
                $reward = Db::name(self::REWARD)->where('id',$rewardId)->lock(true)->find();
                if (!$promoter || !$reward) { return false; }
                $parts = Db::name(self::ITEM)->where('recommend_id',$rewardId)->select()->toArray();
                if (!$parts) { return false; }
                $itemRefunds=[];
                $targetRefund = self::refundedCents($reward,$parts,$itemRefunds);
                if ($targetRefund === null) { return false; }
                $base = Money::cents($reward['buy_amount']);
                if ($targetRefund > $base) { return false; }
                $oldRefund = Money::cents($reward['refund_amount']);
                if ($targetRefund === $oldRefund) { return true; }
                // Completed native refunds only grow. A reversal needs a separately verified Core event.
                if ($targetRefund < $oldRefund) { return false; }
                if (Installments::enabledReward($reward)) {
                    Installments::refund($reward,$promoter,$itemRefunds,$targetRefund);
                    return true;
                }
                $oldAward = Money::cents($reward['awards_amount']);
                $snapshot=json_decode((string)($reward['rule_snapshot'] ?? ''),true) ?: [];
                list($newAward,$basis)=Money::refundTarget($oldAward,$base,$oldRefund,$targetRefund,$snapshot['refund_basis'] ?? []);
                $snapshot['refund_basis']=$basis;
                $actualDelta = $oldAward-$newAward;
                $now = time();
                if (Db::name(self::REWARD)->where('id',$rewardId)->update([
                    'awards_amount'=>Money::fromCents($newAward),'rule_snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE),
                    'refund_amount'=>Money::fromCents($targetRefund),'update_time'=>$now,
                ]) !== 1) { throw new \RuntimeException('Refund reward update failed'); }
                if ($actualDelta === 0 || $reward['status'] === 'Invalid') { return true; }
                $updates = ['update_time'=>$now];
                if ($reward['status'] === 'Pending') {
                    $updates['pending_amount'] = Money::fromCents(Money::cents($promoter['pending_amount'])-$actualDelta);
                } elseif ($reward['status'] === 'Active') {
                    $updates['active_amount'] = Money::fromCents(Money::cents($promoter['active_amount'])-$actualDelta);
                    $updates['withdrawable_amount'] = Money::fromCents(Money::cents($promoter['withdrawable_amount'])-$actualDelta);
                } elseif ($reward['status'] === 'Frozen') {
                    $updates['active_amount'] = Money::fromCents(Money::cents($promoter['active_amount'])-$actualDelta);
                    $updates['frozen_amount'] = Money::fromCents(Money::cents($promoter['frozen_amount'])-$actualDelta);
                }
                if (count($updates) > 1 && Db::name(self::PROMOTER)->where('id',$promoter['id'])->update($updates) !== 1) {
                    throw new \RuntimeException('Refund balance update failed');
                }
                return true;
            });
        } catch (\Throwable $e) {
            error_log('Recommend refund reward '.$rewardId.' failed: '.get_class($e));
            return false;
        }
    }

    private static function refundedCents(array $reward, array $parts,array &$itemRefunds=[])
    {
        $ids = array_map(function($part){ return (int)$part['order_item_id']; },$parts);
        $orderId = (int)$reward['order_id'];
        $records = Db::name('refund_record')->where('order_id',$orderId)
            ->where('refund_type','<>','addon')->order('id')->select()->toArray();
        $rows=Db::name('order_item')->where('order_id',$orderId)->order('id')->select()->toArray();
        $net=OrderAllocation::net($rows);
        $order=Db::name('order')->where('id',$orderId)->find();
        $allocation=OrderAllocation::refunds($rows,$records,(int)$reward['client_id']);
        if (!$order || (int)$order['client_id']!==(int)$reward['client_id'] || $net===null
            || array_sum($net)!==Money::cents($order['amount']) || $allocation===null) { return null; }
        $total=0;
        foreach($parts as $part) {
            $id=(int)$part['order_item_id'];
            if (!isset($net[$id]) || $net[$id]!==Money::cents($part['buy_amount'])) { return null; }
            $itemRefunds[$id]=$allocation[$id];$total+=$allocation[$id];
        }
        $hostIds = array_unique(array_filter(array_map(function($part){ return (int)$part['host_id']; },$parts)));
        foreach ($hostIds as $hostId) {
            $records = Db::name('refund_record')->where('host_id',$hostId)->where('refund_type','addon')
                ->where('create_time','>=',(int)$reward['create_time'])->order('id')->select()->toArray();
            $relevant = array_values(array_filter($records,function($record) {
                return self::pending($record['status']) || $record['status'] === 'Refunded';
            }));
            if (count($relevant) > 1) { return null; }
            foreach ($records as $record) {
                if (self::pending($record['status'])) { return null; }
                if ($record['status'] !== 'Refunded') { continue; }
                $hostOrderIds = Db::name('order_item')->where('host_id',$hostId)->column('order_id');
                if (!$hostOrderIds || !in_array((int)$record['order_id'],array_map('intval',$hostOrderIds),true)) {
                    return null;
                }
                if (Db::name('refund_record')->whereIn('order_id',$hostOrderIds)
                    ->where('refund_type','<>','addon')
                    ->whereIn('status',['Pending','Refunding','Suspending','Suspend','Suspended','Refunded'])->count()) {
                    // Native host and direct refunds can overlap the same paid item.
                    return null;
                }
                $native = Db::name('addon_idcsmart_refund')->where('refund_record_id',$record['id'])->find();
                if (!$native || $native['status'] !== 'Refund' || (int)$native['host_id'] !== $hostId
                    || (int)$native['client_id'] !== (int)$reward['client_id']) { return null; }
                $amount = self::nativeAmount($record);
                $gross = Money::cents($native['base_amount']);
                $fee = Money::cents($native['service_fee']);
                if ($amount !== Money::cents($native['amount']) || $amount < 0
                    || $gross < 0 || $fee < 0 || $fee > $gross || $gross-$fee !== $amount) {
                    return null;
                }
                $scope = self::hostScope($hostId,(int)$reward['client_id'],(int)$record['create_time']);
                if ($scope === null) { return null; }
                $allocated = self::allocate($amount,$scope);
                if ($allocated === null) { return null; }
                foreach ($ids as $id) {
                    $partRefund=$allocated[$id] ?? 0; $total += $partRefund;
                    $itemRefunds[$id]=($itemRefunds[$id] ?? 0)+$partRefund;
                }
            }
        }
        return $total;
    }

    private static function orderScope($orderId,$hostId)
    {
        $items = Db::name('order_item')->where('order_id',$orderId)->select()->toArray();
        $net = Accounting::netItems($items);
        if ($net === null) { return null; }
        if ($hostId > 0) {
            $matching = [];
            foreach ($items as $item) {
                if ((int)$item['host_id'] === $hostId && isset($net[(int)$item['id']])) {
                    $matching[(int)$item['id']] = $net[(int)$item['id']];
                }
            }
            return $matching ?: null;
        }
        return $net;
    }

    private static function hostScope($hostId,$clientId,$before)
    {
        $orderIds = Db::name('order_item')->where('host_id',$hostId)->column('order_id');
        if (!$orderIds) { return null; }
        $scope = [];
        foreach (array_unique($orderIds) as $orderId) {
            $order = Db::name('order')->where('id',$orderId)->find();
            if (!$order || (int)$order['client_id'] !== $clientId
                || !in_array($order['status'],['Paid','Refunded'],true) || (int)$order['pay_time'] <= 0
                || (int)$order['pay_time'] > $before) { continue; }
            $part = self::orderScope((int)$orderId,$hostId);
            if ($part === null) { return null; }
            $scope += $part;
        }
        return $scope ?: null;
    }

    private static function allocate($amount,array $weights)
    {
        return OrderAllocation::split($amount,$weights);
    }

    private static function nativeAmount(array $record)
    {
        $split = Money::cents($record['refund_credit'])+Money::cents($record['refund_gateway']);
        return $split > 0 && $split === Money::cents($record['amount']) ? $split : null;
    }

    private static function pending($status)
    {
        return in_array($status,['Pending','Refunding','Suspending','Suspend','Suspended'],true);
    }
}
