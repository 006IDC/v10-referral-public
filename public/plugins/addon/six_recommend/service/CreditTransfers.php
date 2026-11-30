<?php
namespace addon\six_recommend\service;

use app\common\model\ClientModel;
use think\facade\Db;

final class CreditTransfers
{
    public static function transfer(int $clientId, string $amount, string $requestKey): array
    {
        if ($clientId <= 0 || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)
            || !preg_match('/^[a-f0-9]{32}$/D', $requestKey) || Money::cents($amount) <= 0) {
            throw new \InvalidArgumentException('佣金金额或转入请求无效');
        }
        $amountCents = Money::cents($amount);
        $amount = Money::fromCents($amountCents);

        return Db::transaction(function () use ($clientId, $amount, $amountCents, $requestKey) {
            $promoters = Db::name(Schema::name('promoter'));
            $promoter = $promoters->where('client_id', $clientId)->lock(true)->find();
            if (!$promoter) {
                throw new \InvalidArgumentException('请先开启推介计划');
            }
            $transfers = Db::name(Schema::name('credit_transfer'));
            $existing = $transfers->where('client_id', $clientId)->where('request_key', $requestKey)->find();
            if ($existing) {
                if (Money::cents($existing['amount']) !== $amountCents) {
                    throw new \InvalidArgumentException('这个转入请求已用于其他金额');
                }
                return ['transfer_id'=>(int)$existing['id'], 'amount'=>$amount];
            }

            RewardOwner::requirePromoter((int)$promoter['id']);
            if (!Refunds::refreshPromoter((int)$promoter['id'])) {
                throw new \InvalidArgumentException('订单退款正在核对，请稍后再转入余额');
            }
            $available = Money::cents((string)Db::name(Schema::name('promoter'))
                ->where('id', $promoter['id'])->lock(true)->value('withdrawable_amount'));
            if ($available < $amountCents) {
                throw new \InvalidArgumentException('已结算佣金不足，请刷新后重试');
            }
            $client = ClientModel::where('id',$clientId)->lock(true)->find();
            if (!$client || (int)$client['status']!==1) {
                throw new \InvalidArgumentException('用户不可用');
            }
            $creditBefore = Money::cents($client['credit']);
            $id = (int)Db::name(Schema::name('credit_transfer'))->insertGetId([
                'client_id'=>$clientId, 'request_key'=>$requestKey, 'amount'=>$amount, 'create_time'=>time(),
            ]);
            $notes = '推介佣金转入余额 #'.$id;
            if ($id <= 0 || Db::name(Schema::name('promoter'))->where('id', $promoter['id'])->update([
                'withdrawable_amount'=>Money::fromCents($available-$amountCents), 'update_time'=>time(),
            ]) !== 1 || !update_credit(['client_id'=>$clientId,'type'=>'Artificial','amount'=>$amount,'notes'=>$notes])) {
                throw new \RuntimeException('佣金余额转入未完成');
            }
            $creditAfter = ClientModel::where('id',$clientId)->value('credit');
            $entry = Db::name('client_credit')->where('client_id',$clientId)->where('type','Artificial')->where('notes',$notes)->find();
            if (!$entry || Money::cents($entry['amount'])!==$amountCents
                || Money::cents($creditAfter)!==$creditBefore+$amountCents) {
                throw new \RuntimeException('原生余额流水核对失败');
            }
            return ['transfer_id'=>$id, 'amount'=>$amount];
        });
    }
}
