<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class RewardOwner
{
    public static function matches(int $clientId, int $paidAt): bool
    {
        $origin = (int)Db::name(Schema::name('invite'))->where('client_id',$clientId)->value('registered_at');
        $cutover = (int)Personal::setting('independent_registration_started_at');
        return $cutover>0 && $origin>=$cutover && $origin<=$paidAt;
    }

    public static function allows(int $orderId): bool
    {
        $order = Db::name('order')->master()->where('id',$orderId)->find();
        if (!$order || !in_array($order['status'],['Paid','Refunded'],true) || (int)$order['pay_time']<=0) {
            return false;
        }
        return self::matches((int)$order['client_id'], (int)$order['pay_time']);
    }

    public static function requireOrder(int $orderId): void
    {
        if ($orderId<=0 || !self::allows($orderId)) {
            throw new \DomainException('订单缺少本插件的佣金归属证据，请先核对');
        }
    }
    public static function requirePromoter($promoterId)
    {
        $ids=[];
        foreach(Db::name('addon_six_recommend_public_reward')->where('promoter_id',(int)$promoterId)->whereIn('status',['Active','Frozen','Pending'])->where('awards_amount','>',0)->select()->toArray() as $reward){
            if($reward['status']==='Active'||(!empty($reward['installment_enabled'])&&Db::name('addon_six_recommend_public_installment')->where('recommend_id',(int)$reward['id'])->where('status','Active')->where('net_cents','>',0)->find()))$ids[]=(int)$reward['order_id'];
        }
        $ids=array_values(array_unique(array_map('intval',$ids)));sort($ids,SORT_NUMERIC);
        foreach($ids as $id)self::requireOrder($id);
    }

}
