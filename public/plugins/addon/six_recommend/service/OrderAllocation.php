<?php
namespace addon\six_recommend\service;
use think\facade\Db;

/** Order facts v1: scoped discounts first, order discounts second; integer cents only. */
final class OrderAllocation
{
    const TYPES = ['host','renew','upgrade','change_billing_cycle'];
    public static function split($amount,array $weights)
    {
        $amount=(int)$amount;$total=array_sum($weights);
        if ($amount<0 || $amount>$total || $total<0 || min($weights ?: [0])<0) return null;
        if ($total===0) return $amount===0?array_fill_keys(array_keys($weights),0):null;
        $out=[];$remainders=[];$assigned=0;
        foreach($weights as $id=>$weight) {
            $n=bcmul((string)$amount,(string)$weight,0);
            $out[$id]=(int)bcdiv($n,(string)$total,0);
            $remainders[$id]=(int)bcmod($n,(string)$total);$assigned+=$out[$id];
        }
        $ids=array_keys($weights);
        usort($ids,function($a,$b)use($remainders){return $remainders[$b]<=>$remainders[$a] ?: $a<=>$b;});
        foreach(array_slice($ids,0,$amount-$assigned) as $id)++$out[$id];
        return $out;
    }
    public static function net(array $rows)
    {
        $net=[];$meta=[];$discounts=[];
        foreach($rows as $r) {
            $id=(int)$r['id'];$value=Money::cents($r['amount']);
            if (isset($meta[$id])) return null;
            $meta[$id]=$r;
            if($value>=0 && in_array($r['type']??'host',self::TYPES,true) && (int)$r['product_id']>0 && (int)$r['host_id']>0) {
                $net[$id]=$value;
            } elseif($value<0) {
                if(isset($r['type']) && in_array($r['type'],self::TYPES,true))return null;
                $discounts[]=$r;
            }
            elseif($value!==0) return null; // Unmapped fees/positive lines cannot be silently omitted.
        }
        if(!$net)return null;
        // Identity-specific adjustments cannot move value to another host/product.
        usort($discounts,function($a,$b){
            $scope=function($v){return (int)$v['host_id']>0?0:((int)$v['product_id']>0?1:2);};
            return $scope($a)<=>$scope($b) ?: (int)$a['id']<=>(int)$b['id'];
        });
        foreach($discounts as $r) {
            $weights=[];
            foreach($net as $id=>$n) {
                if((int)$r['host_id']>0 && (int)$r['host_id']!==(int)$meta[$id]['host_id'])continue;
                if((int)$r['product_id']>0 && (int)$r['product_id']!==(int)$meta[$id]['product_id'])continue;
                $weights[$id]=$n;
            }
            $share=self::split(-Money::cents($r['amount']),$weights);
            if($share===null)return null;
            foreach($share as $id=>$n)$net[$id]-=$n;
        }
        ksort($net,SORT_NUMERIC);return $net;
    }
    /** Cumulative order refunds consume remaining net, so split refunds cannot exceed an item. */
    public static function refunds(array $rows,array $records,$clientId)
    {
        $net=self::net($rows);if($net===null)return null;
        $remaining=$net;$out=array_fill_keys(array_keys($net),0);$meta=[];$seen=[];
        foreach($rows as $row)$meta[(int)$row['id']]=$row;
        usort($records,function($a,$b){return (int)$a['id']<=>(int)$b['id'];});
        foreach($records as $r) {
            if(isset($seen[(int)$r['id']]))return null;$seen[(int)$r['id']]=true;
            if(($r['refund_type']??'')==='addon')continue;
            // Only native terminal rejections/cancellations prove no completed refund.
            if(in_array($r['status']??'', ['Reject','Cancelled'],true))continue;
            if(($r['status']??'')!=='Refunded')return null;
            if((int)$r['client_id']!==(int)$clientId)return null;
            $split=Money::cents($r['refund_credit']??'0')+Money::cents($r['refund_gateway']??'0');
            if($split<=0 || $split!==Money::cents($r['amount']))return null;
            $amount=$split;$weights=[];
            foreach($remaining as $id=>$n){if((int)$r['host_id']>0 && (int)$r['host_id']!==(int)$meta[$id]['host_id'])continue;$weights[$id]=$n;}
            $share=self::split($amount,$weights);if($share===null)return null;
            foreach($share as $id=>$n){$out[$id]+=$n;$remaining[$id]-=$n;}
        }
        return $out;
    }
    /** A corrupt or missing migration scope blocks accounting, never unlocks old money. */
    public static function holdList($value)
    {
        if(!is_string($value) || substr(ltrim($value),0,1)!=='[')return null;
        $ids=json_decode($value,true);
        if(!is_array($ids) || json_last_error()!==JSON_ERROR_NONE)return null;
        foreach($ids as $id)if(!is_int($id) || $id<1)return null;
        return array_values(array_unique($ids));
    }
    public static function held($orderId)
    {
        try {
            $ids=self::holdList(Db::name('addon_six_recommend_public_setting')->where('k','reconciliation_hold_orders')->value('v'));
            return $ids===null || in_array((int)$orderId,$ids,true);
        } catch(\Throwable $e) { return true; }
    }
}
