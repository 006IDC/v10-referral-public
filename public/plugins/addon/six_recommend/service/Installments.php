<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Item-specific commission ledger. Existing rewards always keep their original accounting path. */
final class Installments
{
    private const REWARD = 'addon_six_recommend_public_reward';
    private const TABLE = 'addon_six_recommend_public_installment';
    private const PROMOTER = 'addon_six_recommend_public_promoter';

    /** Called at the native order-created hook, while the new host still holds this purchase cycle. */
    public static function captureOrder($orderId)
    {
        try {
            $items=Db::name('order_item')->where('order_id',(int)$orderId)->select()->toArray();
            foreach ($items as $item) {
                if (($item['type'] ?? '')!=='host' || (int)$item['host_id']<=0) { continue; }
                if (Db::name('addon_six_recommend_public_cycle_snapshot')->where('order_item_id',$item['id'])->find()) { continue; }
                $host=Db::name('host')->where('id',(int)$item['host_id'])->where('order_id',(int)$orderId)->find();
                if (!$host || (int)$host['client_id']!==(int)$item['client_id'] || (int)$host['product_id']!==(int)$item['product_id']) { continue; }
                $row=['order_item_id'=>(int)$item['id'],'order_id'=>(int)$orderId,'host_id'=>(int)$item['host_id'],
                    'duration'=>(int)$host['billing_cycle_time'],'cycle_name'=>(string)$host['billing_cycle_name'],'create_time'=>time()];
                try { Db::name('addon_six_recommend_public_cycle_snapshot')->insert($row); }
                catch (\Throwable $e) {
                    $existing=Db::name('addon_six_recommend_public_cycle_snapshot')->where('order_item_id',$item['id'])->find();
                    if (!$existing) { throw $e; }
                }
            }
            return true;
        } catch (\Throwable $e) { error_log('Recommend cycle snapshot failed: '.get_class($e)); return false; }
    }

    /** Resolve a positive auxiliary line against its same-host service item; never a product-wide guess. */
    public static function sourceItem(array $item,array $items)
    {
        if (!in_array($item['type'] ?? '',['host','renew'],true)) {
            $sources=[];
            foreach ($items as $candidate) {
                if ((int)$item['host_id']>0 && (int)$candidate['host_id']===(int)$item['host_id']
                    && (int)$candidate['product_id']===(int)$item['product_id']
                    && in_array($candidate['type'] ?? '',['host','renew'],true)) { $sources[]=$candidate; }
            }
            if (count($sources)!==1) { throw new \DomainException('Auxiliary item has no unique frozen service source'); }
            $item=$sources[0];
        }
        if (($item['type'] ?? '')==='renew') {
            $native=Db::name('addon_idcsmart_renew')->where('id',(int)($item['rel_id'] ?? 0))->find();
            if (!$native || (int)$native['host_id']!==(int)$item['host_id'] || (int)$native['client_id']!==(int)$item['client_id']) {
                throw new \DomainException('Renewal cycle snapshot missing');
            }
            $item['native_duration']=(int)$native['new_billing_cycle_time'];
        } else {
            $snapshot=Db::name('addon_six_recommend_public_cycle_snapshot')->where('order_item_id',(int)$item['id'])->find();
            if ($snapshot && (int)$snapshot['order_id']===(int)$item['order_id'] && (int)$snapshot['host_id']===(int)$item['host_id']) {
                $item['native_duration']=(int)$snapshot['duration'];
            }
        }
        return $item;
    }

    public static function enabledReward(array $reward)
    {
        return (int)($reward['installment_enabled'] ?? 0) === 1;
    }

    /** Clamp from the ORIGINAL anchor, so Jan 31 -> Feb 28 -> Mar 31, including leap years. */
    public static function monthBoundary($timestamp,$months)
    {
        $anchor = (new \DateTimeImmutable('@'.(int)$timestamp))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $first = $anchor->modify('first day of this month')->modify('+'.(int)$months.' months');
        $day = min((int)$anchor->format('j'),(int)$first->format('t'));
        return $first->setDate((int)$first->format('Y'),(int)$first->format('n'),$day)->getTimestamp();
    }

    /** Core 10.7.2 freezes the actual service interval in order_item.description. */
    public static function servicePeriod(array $item, bool $daily = false)
    {
        if ($daily && ($item['type'] ?? '')==='host' && (int)($item['native_duration'] ?? 0)>0
            && (int)($item['payment_time'] ?? 0)>0) {
            $start=(int)$item['payment_time'];
            return ['start'=>$start,'end'=>$start+(int)$item['native_duration']];
        }
        preg_match_all('~(?<![0-9])([0-9]{4}/[0-9]{2}/[0-9]{2})\s*-\s*([0-9]{4}/[0-9]{2}/[0-9]{2})(?![0-9])~',
            (string)($item['description'] ?? ''),$matches,PREG_SET_ORDER);
        $intervals = [];
        foreach ($matches as $match) {
            $start = \DateTimeImmutable::createFromFormat('!Y/m/d',$match[1]);
            $end = \DateTimeImmutable::createFromFormat('!Y/m/d',$match[2]);
            if (!$start || !$end || $start->format('Y/m/d') !== $match[1] || $end->format('Y/m/d') !== $match[2]
                || $end <= $start) { throw new \DomainException('Invalid frozen service interval'); }
            $intervals[$match[1].':'.$match[2]] = [$start->getTimestamp(),$end->getTimestamp()];
        }
        if (!$intervals && ($item['type'] ?? '')==='host' && (int)($item['native_duration'] ?? 0)>0
            && (int)($item['payment_time'] ?? 0)>0) {
            $start=(int)$item['payment_time'];
            $intervals['native'] = [$start,$start+(int)$item['native_duration']];
        }
        if (count($intervals) !== 1) { throw new \DomainException('Missing or ambiguous frozen order item service interval'); }
        list($start,$end) = reset($intervals);
        if ($daily) {
            if (($item['type'] ?? '')==='renew' && isset($item['native_duration'])
                && abs(($end-$start)-(int)$item['native_duration'])>86400) {
                throw new \DomainException('Renewal interval differs from native frozen duration');
            }
            return ['start'=>$start,'end'=>$end];
        }
        $months = null;
        if (isset($item['native_duration'])) {
            $days=(int)$item['native_duration']/86400;
            foreach ([1=>[28,31],3=>[89,92],6=>[178,184],12=>[360,366]] as $candidate=>$range) {
                if ($days >= $range[0] && $days <= $range[1]) { $months=$candidate; break; }
            }
            if ($months === null) { throw new \DomainException('Unsupported native frozen service duration'); }
            // A delayed new payment can have a Core description beginning at order creation.
            // The immutable cycle still decides installment count; the description decides service anchor.
            if (($item['type'] ?? '')==='renew' && abs(($end-$start)-(int)$item['native_duration'])>86400) {
                throw new \DomainException('Renewal interval differs from native frozen duration');
            }
        } else {
            foreach ([1,3,6,12] as $candidate) {
                if (abs($end-self::monthBoundary($start,$candidate)) <= 3*86400) { $months=$candidate; break; }
            }
        }
        if ($months === null) { throw new \DomainException('Unsupported frozen service period'); }
        return ['start'=>$start,'end'=>$end,'months'=>$months];
    }

    /** Allocate cents proportionally, with deterministic cumulative rounding and no float money. */
    public static function allocate($amount,array $weights)
    {
        $amount = (int)$amount; $total = array_sum($weights);
        if ($amount < 0 || $total <= 0) { throw new \InvalidArgumentException('Invalid installment allocation'); }
        $result = []; $cumulative = 0; $assigned = 0;
        foreach ($weights as $key=>$weight) {
            if ($weight < 0) { throw new \InvalidArgumentException('Negative installment weight'); }
            $cumulative += $weight;
            $target = (int)bcdiv(bcmul((string)$amount,(string)$cumulative,0),(string)$total,0);
            $result[$key] = $target-$assigned; $assigned=$target;
        }
        return $result;
    }

    public static function plan($award,array $parts,$paidAt,$freezeDays,bool $daily = false)
    {
        $weights = [];
        foreach ($parts as $part) { $weights[$part['id']] = (int)$part['amount']; }
        $allocated = self::allocate($award,$weights); $rows=[];
        $minimum = (int)$paidAt+max(30,(int)$freezeDays)*86400;
        foreach ($parts as $part) {
            $period = self::servicePeriod($part['source']+['payment_time'=>(int)$paidAt],$daily);
            // Core writes the original order creation date as a new host's interval start.
            // Service cannot begin before its payment: a delayed payment must not mature
            // several months on the first30-day release.
            if (($part['source']['type'] ?? '')==='host' && $period['start']<(int)$paidAt) {
                $period['start']=(int)$paidAt;
                if ($period['end']<=$period['start']) { throw new \DomainException('Frozen service interval ended before payment'); }
            }
            $count = $daily ? (int)ceil(($period['end']-$period['start'])/86400) : $period['months'];
            $amount = $allocated[$part['id']];
            $each = intdiv($amount,$count);
            for ($i=1;$i<=$count;++$i) {
                // Spread cents over the service period rather than concentrating a remainder on the last day.
                $cents = $daily ? intdiv($amount*$i,$count)-intdiv($amount*($i-1),$count)
                    : ($i === $count ? $amount-$each*($count-1) : $each);
                $due = $daily ? min($period['end'],$period['start']+$i*86400)
                    : max($minimum,self::monthBoundary($period['start'],$i));
                $rows[] = ['order_item_id'=>(int)$part['id'],'sequence'=>$i,'period_count'=>$count,
                    'service_start'=>$period['start'],'service_end'=>$period['end'],
                    'buy_cents'=>(int)$part['amount'],'refund_cents'=>0,'original_cents'=>$cents,'net_cents'=>$cents,'basis_cents'=>$cents,'basis_refund_cents'=>0,
                    'due_time'=>$due,
                    'surplus_time'=>0,'status'=>'Pending'];
            }
        }
        return $rows;
    }

    public static function create($rewardId,array $rows,$now)
    {
        foreach ($rows as $row) {
            Db::name(self::TABLE)->insert($row+['recommend_id'=>(int)$rewardId,'create_time'=>(int)$now,'update_time'=>0]);
        }
    }

    public static function totals(array $rows)
    {
        $totals=['pending_amount'=>0,'active_amount'=>0,'frozen_amount'=>0,'withdrawable_amount'=>0];
        foreach ($rows as $row) {
            $amount=(int)$row['net_cents'];
            if ($row['status']==='Pending') { $totals['pending_amount'] += $amount; }
            elseif ($row['status']==='Active' || $row['status']==='Frozen') {
                $totals['active_amount'] += $amount;
                $totals[$row['status']==='Frozen' ? 'frozen_amount' : 'withdrawable_amount'] += $amount;
            }
        }
        return $totals;
    }

    /** Reconcile each source item separately; an already withdrawn release may become a negative available balance. */
    public static function refundRows(array $rows,array $refunded,bool $daily = false)
    {
        $groups=[];
        foreach ($rows as $key=>$row) { $groups[(int)$row['order_item_id']][$key]=$row; }
        foreach ($groups as $itemId=>$group) {
            $first=reset($group); $old=(int)$first['refund_cents']; $base=(int)$first['buy_cents'];
            $target=(int)($refunded[$itemId] ?? 0);
            if ($target < $old || $target > $base || $base <= 0) { throw new \DomainException('Unverified installment refund'); }
            if ($target===$old) { continue; }
            if ($base-$old<=0) { throw new \DomainException('Refund exceeds remaining item'); }
            $basisAmount=0; $basisRefund=null;
            foreach ($group as $key=>$row) {
                if ((int)$row['refund_cents']!==$old || (int)$row['buy_cents']!==$base) { throw new \RuntimeException('Inconsistent item refund snapshot'); }
                // Existing schedules adopt their CURRENT net and refund, never guess past original commissions.
                $anchorRefund=isset($row['basis_refund_cents']) ? (int)$row['basis_refund_cents'] : $old;
                $anchorAmount=isset($row['basis_cents']) ? (int)$row['basis_cents'] : (int)$row['net_cents'];
                if ($basisRefund!==null && $basisRefund!==$anchorRefund) { throw new \RuntimeException('Inconsistent item refund basis'); }
                $basisRefund=$anchorRefund; $basisAmount+=$anchorAmount;
                $rows[$key]['basis_cents']=$anchorAmount; $rows[$key]['basis_refund_cents']=$anchorRefund;
            }
            list($newAmount)=Money::refundTarget(array_sum(array_column($group,'net_cents')),$base,$old,$target,
                ['amount'=>$basisAmount,'refund'=>$basisRefund]);
            if ($daily) {
                uasort($group,static function($a,$b){ return (int)$b['sequence'] <=> (int)$a['sequence']; });
                $reduction=array_sum(array_column($group,'net_cents'))-$newAmount;
                foreach ($group as $key=>$row) {
                    $cut=min($reduction,(int)$row['net_cents']);
                    $rows[$key]['net_cents']=(int)$row['net_cents']-$cut;
                    $rows[$key]['refund_cents']=$target;
                    if ($cut>0 && !$rows[$key]['net_cents']) { $rows[$key]['status']='Invalid'; }
                    $reduction-=$cut;
                }
                continue;
            }
            // Rebuild an equal monthly schedule from the current, possibly manually
            // adjusted item total. Its old last-cent remainder is not a period weight.
            uasort($group,function($a,$b){ return (int)$a['sequence'] <=> (int)$b['sequence']; });
            $count=count($group); $each=intdiv($newAmount,$count); $newAmounts=[]; $index=0;
            foreach ($group as $key=>$row) {
                if ((int)$row['period_count']!==$count) { throw new \RuntimeException('Incomplete item installment schedule'); }
                ++$index; $newAmounts[$key]=$index===$count ? $newAmount-$each*($count-1) : $each;
            }
            foreach ($group as $key=>$row) { $rows[$key]['net_cents']=$newAmounts[$key]; $rows[$key]['refund_cents']=$target; }
        }
        return $rows;
    }

    private static function rows($rewardId)
    {
        $rows=Db::name(self::TABLE)->where('recommend_id',$rewardId)->order('id')->lock(true)->select()->toArray();
        if (!$rows) { throw new \RuntimeException('Installment ledger missing'); }
        return $rows;
    }

    /** Caller holds promoter THEN reward locks; all paths use that same lock order. */
    private static function persist(array $reward,array $promoter,array $before,array $after,array $update=[])
    {
        $old=self::totals($before); $new=self::totals($after); $balances=[]; $now=time();
        foreach ($new as $field=>$cents) {
            if ($cents!==$old[$field]) { $balances[$field]=Money::fromCents(Money::cents($promoter[$field])+$cents-$old[$field]); }
        }
        if ($balances && Db::name(self::PROMOTER)->where('id',$promoter['id'])->update($balances+['update_time'=>$now]) !== 1) {
            throw new \RuntimeException('Installment balance update failed');
        }
        $pending=[]; $amount=0; $hasActive=false; $hasFrozen=false;
        foreach ($after as $key=>$row) {
            $amount += (int)$row['net_cents'];
            if ($row['status']==='Pending') { $pending[]=(int)$row['due_time']; }
            if ($row['status']==='Active') { $hasActive=true; }
            if ($row['status']==='Frozen') { $hasFrozen=true; }
            if ($row!==$before[$key]) {
                if (Db::name(self::TABLE)->where('id',$row['id'])->update([
                    'net_cents'=>$row['net_cents'],'refund_cents'=>$row['refund_cents'],'status'=>$row['status'],
                    'basis_cents'=>$row['basis_cents'] ?? null,'basis_refund_cents'=>$row['basis_refund_cents'] ?? null,
                    'due_time'=>$row['due_time'],'surplus_time'=>$row['surplus_time'],'update_time'=>$now,
                ]) === false) { throw new \RuntimeException('Installment row update failed'); }
            }
        }
        $status=$pending ? 'Pending' : ($hasFrozen ? 'Frozen' : ($hasActive ? 'Active' : 'Invalid'));
        $update += ['status'=>$status,'awards_amount'=>Money::fromCents($amount),
            'due_time'=>$pending ? min($pending) : 0,'update_time'=>$now];
        if (Db::name(self::REWARD)->where('id',$reward['id'])->update($update) === false) { throw new \RuntimeException('Installment parent update failed'); }
    }

    public static function refund(array $reward,array $promoter,array $refunded,$total)
    {
        $rows=self::rows($reward['id']);
        $policy=json_decode((string)($reward['rule_snapshot'] ?? ''),true) ?: [];
        self::persist($reward,$promoter,$rows,self::refundRows($rows,$refunded,($policy['settlement'] ?? '')==='daily'),
            ['refund_amount'=>Money::fromCents($total)]);
    }

    public static function releaseRows(array $rows,$now,$frozen=false)
    {
        if ($frozen) { return $rows; }
        foreach ($rows as &$row) {
            if ($row['status']==='Pending' && (int)$row['due_time']<=(int)$now) { $row['status']='Active'; }
        }
        unset($row); return $rows;
    }

    public static function dailyCron()
    {
        $setting='addon_six_recommend_public_setting';
        $cursor=(int)Db::name($setting)->where('k','installment_scan_cursor')->value('v');
        $query=function($after) {
            return Db::name(self::REWARD)->where('installment_enabled',1)->where('status','Pending')
                ->where('frozen',0)->where('due_time','<=',time())->where('id','>',$after)->order('id')->limit(100)->column('id');
        };
        $ids=$query($cursor); if (!$ids) { $ids=$query(0); }
        foreach ($ids as $id) {
            try {
                Db::transaction(function()use($id) {
                    $candidate=Db::name(self::REWARD)->where('id',$id)->find();
                    if (!$candidate) { return; }
                    RewardOwner::requireOrder((int)$candidate['order_id']);
                    $promoter=Db::name(self::PROMOTER)->where('id',$candidate['promoter_id'])->lock(true)->find();
                    $reward=Db::name(self::REWARD)->where('id',$id)->lock(true)->find();
                    if (!$reward || !$promoter || !self::enabledReward($reward) || $reward['status']!=='Pending' || (int)$reward['frozen']!==0) { return; }
                    $policy=json_decode((string)$reward['rule_snapshot'],true);
                    if (($policy['settlement']??'')==='daily' && !Refunds::addonEnabled()) { return; }
                    // Native refunds must reconcile successfully before ANY new release.
                    if (!Refunds::refreshReward($id)) { return; }
                    $promoter=Db::name(self::PROMOTER)->where('id',$candidate['promoter_id'])->lock(true)->find();
                    $reward=Db::name(self::REWARD)->where('id',$id)->lock(true)->find();
                    $rows=self::rows($id); $released=self::releaseRows($rows,time());
                    if ($released!==$rows) { self::persist($reward,$promoter,$rows,$released); }
                });
            } catch (\Throwable $e) { error_log('Recommend installment '.$id.' failed: '.get_class($e)); }
        }
        if ($ids) {
            $next=(string)end($ids);
            if (Db::name($setting)->where('k','installment_scan_cursor')->find()) { Db::name($setting)->where('k','installment_scan_cursor')->update(['v'=>$next]); }
            else { try { Db::name($setting)->insert(['k'=>'installment_scan_cursor','v'=>$next]); } catch (\Throwable $e) { /* Concurrent cursor insert. */ } }
        }
    }

}
