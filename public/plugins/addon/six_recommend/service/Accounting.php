<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Atomic accounting for the existing recommendation policy. */
final class Accounting
{
    private const REWARD = 'addon_six_recommend_public_reward';
    private const ITEM = 'addon_six_recommend_public_item';
    private const PROMOTER = 'addon_six_recommend_public_promoter';

    private const INTENT = 'addon_six_recommend_public_paid_intent';
    private const RECHECKABLE_HOLDS = ['native_commit_confirmation_pending','payment_refund_pending','refund_dependency_unavailable'];
    private const PREPARATIONS = 'six_recommend_public_payment_preparations';

    private static function completePaymentPayload($payload,array $identity,$orderId,array $net)
    {
        if(!is_array($payload) || !isset($payload['rewards']) || !is_array($payload['rewards']))return false;
        $keys=[];$used=[];
        foreach($payload['rewards'] as $entry){
            if(!is_array($entry) || !isset($entry['reward'],$entry['parts'],$entry['schedule']) || !is_array($entry['reward'])
                || !is_array($entry['parts']) || !$entry['parts'] || !is_array($entry['schedule']))return false;
            $r=$entry['reward'];$key=(string)($r['event_key']??'');$sum=0;
            $required=['client_id','product_id','buy_amount','ratio','awards_amount','original_awards_amount','refund_amount','surplus_time','status','frozen','promoter_id','invalid_reason','create_time','update_time','frozen_time','unfrozen_time','due_time','type','host_id','order_id','order_item_id','event_key','installment_enabled','rule_snapshot'];
            if(array_diff($required,array_keys($r)) || $key==='' || isset($keys[$key]) || (int)($r['order_id']??0)!==$orderId || ($r['type']??'')!==$identity['type']
                || (int)($r['client_id']??0)!==$identity['client_id'] || (int)($r['promoter_id']??0)<=0
                || !is_array(json_decode((string)($r['rule_snapshot']??''),true)))return false;
            $keys[$key]=true;
            foreach($entry['parts'] as $part){if(!is_array($part))return false;$id=(int)($part['id']??0);
                if(isset($used[$id]) || !isset($net[$id]) || ($part['amount']??null)!==$net[$id] || (int)($part['host_id']??0)<=0)return false;
                $used[$id]=true;$sum+=$net[$id];}
            $rule=json_decode($r['rule_snapshot'],true);
            if($sum!==Money::cents($r['buy_amount']) || Money::cents($r['awards_amount'])<=0
                || (bool)$r['installment_enabled']!==(bool)$entry['schedule']
                || array_diff(['refund_basis','allocation','product','type','ratio','minimum','installments','freeze_days'],array_keys($rule))
                || ($rule['allocation']['net_by_item']??null)!==$net)return false;
            foreach($entry['schedule'] as $period)if(!is_array($period) || array_diff(['order_item_id','sequence','period_count','service_start','service_end','buy_cents','refund_cents','original_cents','net_cents','basis_cents','basis_refund_cents','due_time','surplus_time','status'],array_keys($period)))return false;
        }
        return true;
    }

    private static function dailyRefundDependencyMissing($payload): bool
    {
        if (!is_array($payload) || !isset($payload['rewards']) || !is_array($payload['rewards'])) { return false; }
        foreach ($payload['rewards'] as $entry) {
            $rule=json_decode((string)($entry['reward']['rule_snapshot']??''),true);
            if (($rule['settlement']??'')==='daily') { return !Refunds::addonEnabled(); }
        }
        return false;
    }

    /** The receipt survives a rejected accounting savepoint inside Core's payment transaction. */
    public static function paid($orderId,$type)
    {
        $orderId=(int)$orderId;
        if ($orderId<=0 || !in_array($type,['new','renew'],true)) { return false; }
        try {
            $intent=Db::name(self::INTENT)->where('order_id',$orderId)->find();
            if (!$intent) {
                $order=Db::name('order')->where('id',$orderId)->where('type',$type)->find();
                if (!$order || !in_array($order['status'],['Paid','Refunded'],true) || (int)$order['pay_time']<=0) { return false; }
                if (self::orderAlreadyRecorded($orderId,$type)) { return true; }
                if (!RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time']) || Money::cents($order['amount'])<=0) { return true; }
                $started=(int)Db::name('addon_six_recommend_public_setting')->where('k','accounting_started_at')->value('v');
                if ($started<=0) { return false; }
                if ((int)$order['pay_time']<$started) { return true; }
                $identity=['client_id'=>(int)$order['client_id'],'type'=>$type,'pay_time'=>(int)$order['pay_time'],
                    'amount_text'=>(string)$order['amount']];
                try {
                    Db::name(self::INTENT)->insert(['order_id'=>$orderId,'type'=>$type,'status'=>'Hold',
                        'identity_json'=>json_encode($identity),'payload_json'=>null,'attempts'=>0,'next_at'=>0,
                        'reason'=>'official_payment_evidence_missing','create_time'=>time(),'update_time'=>time()]);
                } catch (\Throwable $e) {
                    if (!Db::name(self::INTENT)->where('order_id',$orderId)->find()) { throw $e; }
                    // A concurrent capture owns this receipt. Never consume in the native transaction.
                    $pdo=Db::name('order')->getConnection()->getPdo();
                    if($pdo instanceof \PDO && $pdo->inTransaction())return false;
                    return self::consumeIntent($orderId);
                }
                return false;
            }
            // Never consume commissions inside a native payment transaction.
            // Cron processes the persisted receipt after the native commit.
            $pdo=Db::name('order')->getConnection()->getPdo();
            if($pdo instanceof \PDO && $pdo->inTransaction())return false;
            $intent=Db::name(self::INTENT)->where('order_id',$orderId)->find();
            if($intent && $intent['status']==='Hold' && in_array($intent['reason'],self::RECHECKABLE_HOLDS,true))self::confirmNativePayment($orderId);
            return self::consumeIntent($orderId);
        } catch (\Throwable $e) {
            error_log('Recommend payment receipt '.$orderId.' failed: '.get_class($e));
            return false;
        }
    }

    /** Native synchronous payment only. Opening an external payment page leaves no ledger state. */
    public static function prepareOfficialPayment(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        $request = request();
        $preparations = $request->middleware(self::PREPARATIONS,[]);
        unset($preparations[$orderId]);
        $request->withMiddleware([self::PREPARATIONS=>$preparations]);
        $preparation = Db::transaction(function () use ($orderId) {
            $order = Db::name('order')->where('id',$orderId)->lock(true)->find();
            $at = time();
            $cutover = (int)Personal::setting('official_hook_capture_after');
            if (!$order || (int)$order['client_id'] <= 0 || $order['status'] !== 'Unpaid' || (int)$order['pay_time'] !== 0
                || !in_array($order['type'],['new','renew'],true)
                || $cutover <= 0 || $at < $cutover
                || self::orderAlreadyRecorded($orderId,$order['type'])
                || Db::name(self::INTENT)->where('order_id',$orderId)->find()) {
                return null;
            }
            $items = Db::name('order_item')->where('order_id',$orderId)->order('id')->select()->toArray();
            $net = self::netItems($items);
            $amount = Money::cents($order['amount']);
            if (!$items || $net === null || $amount < 0 || $amount !== array_sum($net)) {
                return null;
            }
            foreach ($items as $item) {
                if ((int)$item['client_id'] !== (int)$order['client_id']) {
                    return null;
                }
            }
            $identity = ['client_id'=>(int)$order['client_id'],'type'=>$order['type'],'pay_time'=>$at,
                'amount'=>$amount,'items_hash'=>self::itemsIdentity($items)];
            $payload = self::capture($orderId,$order['type'],$at);
            if (!self::completePaymentPayload($payload,$identity,$orderId,$net)) {
                return null;
            }
            return ['identity'=>$identity,'payload'=>$payload];
        });
        if ($preparation) {
            $preparations[$orderId] = $preparation;
            $request->withMiddleware([self::PREPARATIONS=>$preparations]);
        }
    }

    /** Accept a same-request preparation only after the native fulfilment hook and exact payment readback. */
    public static function captureOfficialPayment(int $orderId, string $type): bool
    {
        $request = request();
        $preparations = $request->middleware(self::PREPARATIONS,[]);
        $preparation = $preparations[$orderId] ?? null;
        // The native renew addon broadcasts its event even on orders with no renew items.
        if ($preparation && $preparation['identity']['type'] === $type) {
            unset($preparations[$orderId]);
            $request->withMiddleware([self::PREPARATIONS=>$preparations]);
        } else {
            $preparation = null;
        }
        return Db::transaction(function () use ($orderId, $type, $preparation) {
            $order = Db::name('order')->where('id',$orderId)->lock(true)->find();
            if (!$order || $order['type'] !== $type) {
                return false;
            }
            if (Db::name(self::INTENT)->where('order_id',$orderId)->find()) {
                return true;
            }
            if ($order['status']!=='Paid' || self::orderAlreadyRecorded($orderId,$type)
                || !RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time'])) {
                return false;
            }
            $items = Db::name('order_item')->where('order_id',$orderId)->order('id')->select()->toArray();
            $paidAt = (int)$order['pay_time'];
            if (!$preparation) {
                $started = (int)Personal::setting('official_hook_capture_after');
                $evidence = self::externalPayment($order);
                if ($started<=0 || $paidAt<$started || $paidAt>time() || !$evidence) { return false; }
                $identity = ['client_id'=>(int)$order['client_id'],'type'=>$order['type'],'pay_time'=>$paidAt,
                    'amount'=>Money::cents($order['amount']),'items_hash'=>self::itemsIdentity($items),'transaction'=>$evidence];
                $payload = self::capture($orderId,$type);
            } else {
                $identity = $preparation['identity'];
                $payload = $preparation['payload'];
                if ($paidAt < $identity['pay_time'] || $paidAt > time()
                    || !self::confirmedCreditPayment($order,$identity['amount'])) {
                    return false;
                }
                $identity['credit_payment'] = true;
                if ($paidAt !== $identity['pay_time']) {
                    // Native balance records its timestamp after acquiring the order lock.
                    $identity['pay_time'] = $paidAt;
                    $payload = self::applyNativePaidTime($payload,$paidAt);
                }
            }
            $net = self::netItems($items);
            if (!self::validPaymentIdentity($order,$identity,$items) || $net===null
                || array_sum($net)!==$identity['amount'] || !self::completePaymentPayload($payload,$identity,$orderId,$net)
                || self::paymentHasRefund($order,$items) || ($type==='renew' && !self::completedRenewals($items))) {
                return false;
            }
            $payloadJson = json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $now = time();
            if (Db::name(self::INTENT)->insert([
                'order_id'=>$orderId,'type'=>$type,'status'=>'Hold',
                'reason'=>self::dailyRefundDependencyMissing($payload)?'refund_dependency_unavailable':'native_commit_confirmation_pending',
                'identity_json'=>json_encode($identity,JSON_THROW_ON_ERROR),'payload_json'=>$payloadJson,
                'attempts'=>0,'next_at'=>0,'create_time'=>$now,'update_time'=>$now,
            ]) !== 1) {
                throw new \RuntimeException('官方付款事件收据保存失败');
            }
            return true;
        });
    }

    private static function confirmedCreditPayment(array $order,int $amount): bool
    {
        if ($order['gateway']!=='credit' || Money::cents($order['credit'])!==$amount
            || Money::cents($order['amount_unpaid'])!==0) {
            return false;
        }
        $applied = Db::name('client_credit')->master()->where('order_id',(int)$order['id'])
            ->where('client_id',(int)$order['client_id'])->where('type','Applied')->sum('amount');
        return Money::cents($applied)===-$amount;
    }

    /** Exact native settlement. The native admin payment action permits an empty external reference. */
    private static function externalPayment(array $order): ?array
    {
        $id = (int)$order['id'];
        $clientId = (int)$order['client_id'];
        $gateway = (string)$order['gateway'];
        $credit = Money::cents($order['credit']);
        $due = Money::cents($order['amount'])-$credit;
        if ($gateway==='credit' || $credit<0 || $due<=0 || Money::cents($order['amount_unpaid'])!==0) {
            return null;
        }
        $rows = Db::name('transaction')->master()->where('order_id',$id)->order('id')->select()->toArray();
        if (!$rows) { return null; }
        $payments=[];$total=0;
        foreach ($rows as $payment) {
            $cents=Money::cents($payment['amount']);
            if ((int)$payment['client_id']!==$clientId
                || ((string)$payment['gateway']==='' && $gateway!=='') || $cents<=0) {
                return null;
            }
            $total+=$cents;
            if ($total>$due) { return null; }
            $payments[]=['id'=>(int)$payment['id'],'gateway'=>(string)$payment['gateway'],
                'number'=>(string)$payment['transaction_number'],'cents'=>$cents];
        }
        if ($total!==$due) { return null; }
        if ($credit>0) {
            $applied = Db::name('client_credit')->master()->where('order_id',$id)->where('client_id',$clientId)
                ->where('type','Applied')->sum('amount');
            if (Money::cents($applied)!==-$credit) { return null; }
        }
        return $payments;
    }

    /** Finance imports an original payment-time snapshot, never today's attribution or rules. */
    public static function supplement(int $actor,int $orderId,string $snapshotJson,string $evidenceRef,string $note): bool
    {
        if ($actor<=0 || $orderId<=0 || strlen($snapshotJson)<10 || strlen($snapshotJson)>500000
            || strlen($evidenceRef)<10 || strlen($evidenceRef)>200 || strlen($note)<10 || strlen($note)>500) {
            throw new \DomainException('请填写订单、原时快照、凭据编号和核对说明');
        }
        $payload=json_decode($snapshotJson,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($payload) || empty($payload['rewards'])) {
            throw new \DomainException('原时快照没有可核对的返佣条目');
        }
        Db::transaction(function()use($actor,$orderId,$payload,$evidenceRef,$note){
            if (!Db::name('admin')->where('id',$actor)->where('status',1)->value('id')) {
                throw new \DomainException('核对管理员已停用');
            }
            $order=Db::name('order')->where('id',$orderId)->lock(true)->find();
            $intent=Db::name(self::INTENT)->where('order_id',$orderId)->lock(true)->find();
            $review=Db::name(Schema::name('evidence_review'))->where('order_id',$orderId)->find();
            $hash=hash('sha256',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            if ($intent && $review && $review['payload_hash']===$hash
                && $review['evidence_ref']===$evidenceRef && $review['note']===$note) {
                if ($intent['status']==='Done' || in_array($intent['status'],['Ready','Retry'],true)) { return; }
                if ($intent['status']==='Hold' && $intent['reason']==='accounting_write_failed') {
                    Db::name(self::INTENT)->where('order_id',$orderId)->update([
                        'status'=>'Ready','reason'=>'','attempts'=>0,'next_at'=>0,'update_time'=>time()]);
                    return;
                }
            }
            if (!$intent || $intent['status']!=='Hold' || $intent['payload_json']!==null
                || !in_array($intent['reason'],['official_payment_evidence_missing','historical_snapshot_missing'],true)
                || !$order || !in_array($order['type'],['new','renew'],true)
                || $order['type']!==$intent['type'] || $order['status']!=='Paid'
                || (int)$order['pay_time']<=0 || Money::cents($order['amount'])<=0
                || (int)$order['pay_time']<(int)Personal::setting('accounting_started_at')
                || !RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time'])
                || self::orderAlreadyRecorded($orderId,$order['type'])) {
                throw new \DomainException('原生付款或待核收据不符合补证条件');
            }
            $items=Db::name('order_item')->where('order_id',$orderId)->order('id')->select()->toArray();
            $net=self::netItems($items);
            $amount=Money::cents($order['amount']);
            $transaction=self::externalPayment($order);
            $creditPayment=$order['gateway']==='credit' && self::confirmedCreditPayment($order,$amount);
            if ($net===null || array_sum($net)!==$amount || (!$transaction && !$creditPayment)
                || self::paymentHasRefund($order,$items)
                || ($order['type']==='renew' && !self::completedRenewals($items))) {
                throw new \DomainException('原生付款、履约或退款事实尚不能确认');
            }
            $identity=['client_id'=>(int)$order['client_id'],'type'=>$order['type'],
                'pay_time'=>(int)$order['pay_time'],'amount'=>$amount,'items_hash'=>self::itemsIdentity($items)];
            if ($transaction) { $identity['transaction']=$transaction; }
            else { $identity['credit_payment']=true; }
            if (!self::completePaymentPayload($payload,$identity,$orderId,$net)
                || !self::originalSnapshotMatches($payload,$order,$items,$net)) {
                throw new \DomainException('原时快照与原生订单、推广归属或返佣金额不符');
            }
            $now=time();
            Db::name(self::INTENT)->where('order_id',$orderId)->where('status','Hold')->update([
                'identity_json'=>json_encode($identity,JSON_THROW_ON_ERROR),
                'payload_json'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                'status'=>'Ready','reason'=>'','attempts'=>0,'next_at'=>0,'update_time'=>$now]);
            Db::name(Schema::name('evidence_review'))->insert([
                'order_id'=>$orderId,'actor_id'=>$actor,'evidence_ref'=>$evidenceRef,
                'note'=>$note,'payload_hash'=>$hash,'reviewed_at'=>$now]);
        });
        return self::consumeIntent($orderId);
    }

    private static function originalSnapshotMatches(array $payload,array $order,array $items,array $net): bool
    {
        $byId=array_column($items,null,'id');
        foreach ($payload['rewards'] as $entry) {
            $reward=$entry['reward'];$rule=json_decode($reward['rule_snapshot'],true);
            $productId=(int)$reward['product_id'];$promoterId=(int)$reward['promoter_id'];
            $ratio=(int)$reward['ratio'];$base=Money::cents($reward['buy_amount']);
            $award=Money::cents($reward['awards_amount']);
            $daily=(bool)$reward['installment_enabled'];
            $freezeDays=(int)($rule['freeze_days']??-1);
            $ruleRatio=$order['type']==='new' ? 'ratio' : 'renew_ratio';
            $ruleMinimum=$order['type']==='new' ? 'amount' : 'renew_amount';
            $promoter=Db::name(self::PROMOTER)->where('id',$promoterId)->find();
            $invite=Db::name(Schema::name('invite'))->where('client_id',(int)$order['client_id'])->find();
            if (!$promoter || (int)$promoter['client_id']===(int)$order['client_id'] || !$invite
                || (int)$invite['promoter_id']!==$promoterId
                || (int)$invite['registered_at']>(int)$order['pay_time']
                || $ratio<1 || $ratio>100
                || ($rule['type']??'')!==$order['type'] || (int)($rule['product']['product_id']??0)!==$productId
                || (int)($rule['ratio']??-1)!==$ratio
                || (int)($rule['product'][$ruleRatio]??-1)!==$ratio
                || !isset($rule['product'][$ruleMinimum])
                || Money::cents($rule['product'][$ruleMinimum])<0
                || Money::cents($rule['product'][$ruleMinimum])>$base
                || Money::cents($rule['minimum'])!==Money::cents($rule['product'][$ruleMinimum])
                || (int)($rule['refund_basis']['amount']??-1)!==$award
                || (int)($rule['refund_basis']['refund']??-1)!==0
                || $award!==Money::award($base,$ratio)
                || Money::cents($reward['original_awards_amount'])!==$award
                || ($daily ? $freezeDays!==0 : ($freezeDays<30 || $freezeDays>365))
                || $reward['event_key']!==$order['type'].':'.$order['id'].':'.$productId.':'.$promoterId
                || $reward['status']!=='Pending'
                || (int)$reward['frozen']!==0 || Money::cents($reward['refund_amount'])!==0) { return false; }
            if (!$daily && ((int)$reward['due_time']<(int)$order['pay_time']+$freezeDays*86400
                || $entry['schedule'])) { return false; }
            foreach ($entry['parts'] as $part) {
                $source=$byId[(int)$part['id']]??null;
                if (!$source || (int)$source['product_id']!==$productId
                    || (int)$source['host_id']!==(int)$part['host_id']
                    || ((int)$source['client_id']!==0 && (int)$source['client_id']!==(int)$order['client_id'])
                    || ($net[(int)$part['id']]??null)!==$part['amount']) { return false; }
                if ($daily) {
                    try { $originalSource=Installments::sourceItem($source,$items); }
                    catch (\Throwable $error) { return false; }
                    if (!is_array($part['source']??null) || (int)($part['source']['id']??0)!==(int)$source['id']
                        || (int)($part['source']['native_duration']??0)!==(int)($originalSource['native_duration']??0)) {
                        return false;
                    }
                }
            }
            if ($daily) {
                try { $schedule=Installments::plan($award,$entry['parts'],(int)$order['pay_time'],0,true); }
                catch (\Throwable $error) { return false; }
                if ($schedule!==$entry['schedule'] || (int)$reward['due_time']!==min(array_column($schedule,'due_time'))) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function applyNativePaidTime(array $payload, int $paidAt): array
    {
        foreach ($payload['rewards'] as &$entry) {
            $reward = &$entry['reward'];
            $policy = json_decode($reward['rule_snapshot'],true,512,JSON_THROW_ON_ERROR);
            if ($entry['schedule']) {
                $entry['schedule'] = Installments::plan(Money::cents($reward['awards_amount']),$entry['parts'],$paidAt,$policy['freeze_days'],
                    ($policy['settlement'] ?? '')==='daily');
                $reward['due_time'] = min(array_column($entry['schedule'],'due_time'));
            } else {
                $reward['due_time'] = max($reward['due_time'],$paidAt+(int)$policy['freeze_days']*86400);
            }
            unset($reward);
        }
        unset($entry);
        return $payload;
    }

    private static function completedRenewals(array $items): bool
    {
        $renewals = array_filter($items, static function ($item) {
            return $item['type'] === 'renew';
        });
        if (!$renewals) {
            return false;
        }
        foreach ($renewals as $item) {
            if (!Db::name('addon_idcsmart_renew')->where('id',(int)$item['rel_id'])
                ->where('client_id',(int)$item['client_id'])->where('host_id',(int)$item['host_id'])
                ->where('status','Completed')->find()) {
                return false;
            }
        }
        return true;
    }

    /** Called under the native order lock; use primary DB refund facts before promotion. */
    private static function paymentHasRefund($order,array $items)
    {
        if(!$order)return true;
        $closedWithoutRefund = ['Reject','Cancelled'];
        $orderRefund=Db::name('refund_record')->master()->where('order_id',(int)$order['id'])
            ->whereNotIn('status',$closedWithoutRefund)->lock(true)->find();
        $hostIds=array_values(array_unique(array_filter(array_map(function($item){return (int)$item['host_id'];},$items))));
        $addonRefund=$hostIds?Db::name('refund_record')->master()->whereIn('host_id',$hostIds)->where('refund_type','addon')
            ->where('create_time','>=',(int)$order['pay_time'])->whereNotIn('status',$closedWithoutRefund)->lock(true)->find():null;
        return Money::cents($order['refund_amount'])!==0||Money::cents($order['refund_gateway_to_credit'])!==0||$orderRefund||$addonRefund;
    }
    /** Promote only a committed native paid-hook receipt; never invoke fulfilment here. */
    private static function confirmNativePayment($orderId)
    {
        $pdo=Db::name('order')->getConnection()->getPdo();
        if(!($pdo instanceof \PDO)||$pdo->inTransaction())return false;
        return Db::transaction(function()use($orderId){
            $order=Db::name('order')->where('id',(int)$orderId)->lock(true)->find();
            $receipt=Db::name(self::INTENT)->where('order_id',(int)$orderId)->lock(true)->find();
            if(!$receipt||$receipt['status']!=='Hold'||!in_array($receipt['reason'],self::RECHECKABLE_HOLDS,true))return false;
            $items=Db::name('order_item')->where('order_id',(int)$orderId)->order('id')->select()->toArray();
            $identity=json_decode((string)$receipt['identity_json'],true);$net=self::netItems($items);
            if(!$order||$order['status']!=='Paid'||self::paymentHasRefund($order,$items)||$net===null||!self::validPaymentIdentity($order,$identity,$items)
                || (isset($identity['transaction']) && self::externalPayment($order)!==$identity['transaction'])
                || (!empty($identity['credit_payment']) && !self::confirmedCreditPayment($order,$identity['amount']))
                ||!self::completePaymentPayload(json_decode((string)$receipt['payload_json'],true),$identity,(int)$orderId,$net)
                ||self::dailyRefundDependencyMissing(json_decode((string)$receipt['payload_json'],true)))return false;
            if(Db::name(self::INTENT)->where('order_id',(int)$orderId)->where('status','Hold')->where('reason',$receipt['reason'])->update(['status'=>'Ready','reason'=>'','update_time'=>time()])!==1)throw new \RuntimeException('原生付款提交确认状态变化');
            return true;
        });
    }

    private static function consumeIntent($orderId)
    {
        try {
            return Db::transaction(function()use($orderId) {
                // Match the payment-hook lock order: native order, receipt, then promoter/reward.
                $order=Db::name('order')->where('id',$orderId)->lock(true)->find();
                $intent=Db::name(self::INTENT)->where('order_id',$orderId)->lock(true)->find();
                if (!$intent) { return false; }
                if ($intent['status']==='Done') { return true; }
                if (!in_array($intent['status'],['Ready','Retry'],true)) { return false; }
                $identity=json_decode($intent['identity_json'],true);
                $items=Db::name('order_item')->where('order_id',$orderId)->order('id')->select()->toArray();
                if (!self::validPaymentIdentity($order,$identity,$items)) {
                    Db::name(self::INTENT)->where('order_id',$orderId)->update(['status'=>'Hold','reason'=>'payment_identity_changed','update_time'=>time()]);
                    return false;
                }
                // Confirmation and consumption are separate short transactions.
                // Recheck under the order lock before issuing a commission.
                if (self::paymentHasRefund($order, $items)) {
                    Db::name(self::INTENT)->where('order_id',$orderId)->update(['status'=>'Hold','reason'=>'payment_refund_pending','update_time'=>time()]);
                    return false;
                }
                $payload=json_decode($intent['payload_json'],true);
                if (!is_array($payload) || !isset($payload['rewards'])) { throw new \RuntimeException('Invalid paid snapshot'); }
                if (self::dailyRefundDependencyMissing($payload)) {
                    Db::name(self::INTENT)->where('order_id',$orderId)->update([
                        'status'=>'Hold','reason'=>'refund_dependency_unavailable','update_time'=>time()]);
                    return false;
                }
                if(!empty($payload['rewards'])&&!RewardOwner::allows($orderId)){
                    Db::name(self::INTENT)->where('order_id',$orderId)->update(['reason'=>'exclusive_reward_owner_unproven','update_time'=>time()]);
                    return false;
                }
                $paidKey='paid_order:'.$intent['type'].':'.$orderId;
                if (!Db::name('addon_six_recommend_public_setting')->where('k',$paidKey)->find()) {
                    // A full refund before retry never creates a fresh commission.
                    foreach ($order['status']==='Refunded' ? [] : $payload['rewards'] as $entry) {
                        $row=$entry['reward']; $key=$row['event_key'];
                        if (Db::name(self::REWARD)->where('event_key',$key)->find()) { continue; }
                        $promoter=Db::name(self::PROMOTER)->where('id',$row['promoter_id'])->lock(true)->find();
                        if (!$promoter) { throw new \RuntimeException('Frozen promoter missing'); }
                        $rewardId=Db::name(self::REWARD)->insertGetId($row);
                        if ($entry['schedule']) { Installments::create($rewardId,$entry['schedule'],time()); }
                        foreach ($entry['parts'] as $part) {
                            Db::name(self::ITEM)->insert(['recommend_id'=>$rewardId,'order_item_id'=>$part['id'],
                                'host_id'=>$part['host_id'],'product_id'=>$row['product_id'],'client_id'=>$row['client_id'],
                                'buy_amount'=>Money::fromCents($part['amount'])]);
                        }
                        $award=Money::cents($row['awards_amount']);
                        $field=$row['status']==='Active' ? 'active_amount' : 'pending_amount';
                        $updates=[$field=>Money::fromCents(Money::cents($promoter[$field])+$award),
                            'update_time'=>time()];
                        if ($row['status']==='Active') { $updates['withdrawable_amount']=Money::fromCents(Money::cents($promoter['withdrawable_amount'])+$award); }
                        if (Db::name(self::PROMOTER)->where('id',$row['promoter_id'])->update($updates)!==1) { throw new \RuntimeException('Promoter balance update failed'); }
                        if (!Refunds::refreshReward($rewardId)) { throw new \RuntimeException('Refund facts unverified'); }
                    }
                    Db::name('addon_six_recommend_public_setting')->insert(['k'=>$paidKey,'v'=>(string)time()]);
                }
                Db::name(self::INTENT)->where('order_id',$orderId)->update(['status'=>'Done','reason'=>'','update_time'=>time()]);
                return true;
            });
        } catch (\Throwable $e) {
            $intent=Db::name(self::INTENT)->where('order_id',$orderId)->find();
            if ($intent && in_array($intent['status'],['Ready','Retry'],true)) {
                $attempts=(int)$intent['attempts']+1;
                Db::name(self::INTENT)->where('order_id',$orderId)->whereIn('status',['Ready','Retry'])->update([
                    'attempts'=>$attempts,'status'=>$attempts>=12 ? 'Hold' : 'Retry',
                    'next_at'=>time()+min(86400,60*(2**min($attempts,10))),
                    'reason'=>'accounting_write_failed','update_time'=>time()]);
            }
            error_log('Recommend frozen payment '.$orderId.' deferred: '.get_class($e));
            return false;
        }
    }

    /** Only immutable receipts are replayed. No native payment/fulfilment hook is replayed. */
    public static function retryPaid($batch=100)
    {
        $ok=true;
        $cursor=(int)Db::name('addon_six_recommend_public_setting')->where('k','native_pending_scan_cursor')->value('v');
        $pendingQuery=function($after)use($batch){return Db::name(self::INTENT)->where('status','Hold')->whereIn('reason',self::RECHECKABLE_HOLDS)->where('order_id','>',$after)->order('order_id')->limit(max(1,min(100,(int)$batch)))->column('order_id');};
        $pending=$pendingQuery($cursor);if(!$pending)$pending=$pendingQuery(0);
        foreach($pending as $id)if(!self::paid((int)$id,(string)Db::name(self::INTENT)->where('order_id',$id)->value('type')))$ok=false;
        if($pending)Personal::setting('native_pending_scan_cursor',(string)end($pending));
        $ids=Db::name(self::INTENT)->whereIn('status',['Ready','Retry'])->where('next_at','<=',time())
            ->order('next_at')->order('order_id')->limit(max(1,min(100,(int)$batch)))->column('order_id');
        foreach ($ids as $id) { if (!self::consumeIntent((int)$id)) { $ok=false; } }
        self::findMissingReceipts($batch);
        return $ok;
    }

    private static function findMissingReceipts($batch)
    {
        $settings='addon_six_recommend_public_setting'; $key='paid_gap_cursor';
        $cursor=(int)Db::name($settings)->where('k',$key)->value('v');
        $cutover=(int)Personal::setting('official_hook_capture_after');
        $started=max($cutover,(int)Db::name($settings)->where('k','accounting_started_at')->value('v'));
        if ($started<=0) { return; }
        $query=function($after)use($batch,$started) {
            return Db::name('order')->whereIn('type',['new','renew'])->whereIn('status',['Paid','Refunded'])
                ->where('pay_time','>=',$started)->where('id','>',$after)->order('id')->limit(max(1,min(100,(int)$batch)))->select()->toArray();
        };
        $orders=$query($cursor); if (!$orders) { $orders=$query(0); }
        foreach ($orders as $order) {
            if (!RewardOwner::matches((int)$order['client_id'],(int)$order['pay_time']) || Money::cents($order['amount'])<=0) { continue; }
            if (self::orderAlreadyRecorded($order['id'],$order['type']) || Db::name(self::INTENT)->where('order_id',$order['id'])->find()) { continue; }
            // Record only the missing-evidence status. No commission or policy is reconstructed.
            try { Db::name(self::INTENT)->insert(['order_id'=>$order['id'],'type'=>$order['type'],'status'=>'Hold',
                'identity_json'=>json_encode(['client_id'=>(int)$order['client_id'],'pay_time'=>(int)$order['pay_time']]),
                'payload_json'=>null,'attempts'=>0,'next_at'=>0,'reason'=>$cutover>0?'official_payment_evidence_missing':'historical_snapshot_missing','create_time'=>time(),'update_time'=>time()]); }
            catch (\Throwable $e) { if (!Db::name(self::INTENT)->where('order_id',$order['id'])->find()) { throw $e; } }
        }
        if ($orders) {
            $last=end($orders); $next=(string)$last['id'];
            if (Db::name($settings)->where('k',$key)->find()) { Db::name($settings)->where('k',$key)->update(['v'=>$next]); }
            else { try { Db::name($settings)->insert(['k'=>$key,'v'=>$next]); } catch (\Throwable $e) { /* Concurrent cursor insert. */ } }
        }
    }

    public static function validPaymentIdentity($order,$identity,array $items)
    {
        return $order && is_array($identity) && isset($identity['client_id'],$identity['type'],$identity['pay_time'],$identity['amount'],$identity['items_hash'])
            && in_array($order['status'],['Paid','Refunded'],true)
            && (int)$order['client_id']===$identity['client_id'] && $order['type']===$identity['type']
            && (int)$order['pay_time']===$identity['pay_time'] && Money::cents($order['amount'])===$identity['amount']
            && self::itemsIdentity($items)===$identity['items_hash'];
    }

    private static function itemsIdentity(array $items)
    {
        $facts=[];
        foreach ($items as $item) {
            $row=[];
            foreach (['id','order_id','client_id','product_id','host_id','rel_id','type'] as $field) { $row[$field]=(string)($item[$field] ?? ''); }
            $row['cents']=Money::cents($item['amount']); $facts[]=$row;
        }
        return hash('sha256',json_encode($facts));
    }

    private static function capture($orderId, $type, $prospectivePaidAt=0)
    {
        $orderId = (int) $orderId;
        if (OrderAllocation::held($orderId)) { return false; }
        if ($orderId <= 0 || !in_array($type, ['new', 'renew'], true)) { return false; }
        try {
            return Db::transaction(function () use ($orderId, $type, $prospectivePaidAt) {
                $order = Db::name('order')->where('id', $orderId)->where('type', $type)->lock(true)->find();
                if($prospectivePaidAt){
                    if(!$order || $order['status']!=='Unpaid' || (int)$order['pay_time']!==0)return false;
                    $order['status']='Paid';$order['pay_time']=(int)$prospectivePaidAt;
                }
                if (!$order || !in_array($order['status'], ['Paid', 'Refunded'], true) || empty($order['pay_time'])) { return false; }
                $startedAt = (int)Db::name('addon_six_recommend_public_setting')
                    ->where('k','accounting_started_at')->value('v');
                if ($startedAt <= 0) { return false; }
                // The initial installation timestamp bounds the accounting ledger.
                if ((int)$order['pay_time'] < $startedAt) { return ['rewards'=>[]]; }
                $paidKey = 'paid_order:'.$type.':'.$orderId;
                if (Db::name('addon_six_recommend_public_setting')->where('k',$paidKey)->find()) { return ['rewards'=>[]]; }
                // A late payment callback for an already refunded order must not create a fresh award.
                if ($order['status'] === 'Refunded') {
                    return ['rewards'=>[]];
                }
                $items = Db::name('order_item')->where('order_id', $orderId)->order('id')->select()->toArray();
                $policy = Personal::paymentPolicy();
                $promoterId = Personal::ownerForPayment($order, $policy);
                if (!$promoterId) { return ['rewards'=>[]]; }
                $net = self::netItems($items);
                if ($net === null || array_sum($net)!==Money::cents($order['amount'])) { return false; }
                $day = $policy['freeze_days'];
                $hasRefundRules = Db::name('plugin')->where('module','addon')
                    ->where('name','IdcsmartRefund')->count();
                $now = time();
                $groups = [];
                foreach ($items as $item) {
                    $itemId = (int) $item['id'];
                    $amount = $net[$itemId] ?? 0;
                    if ($amount <= 0 || (int) $item['product_id'] <= 0) { continue; }
                    $productId = (int) $item['product_id'];
                    $clientId = (int) ($item['client_id'] ?: $order['client_id']);
                    if ($clientId !== (int) $order['client_id']) { return false; }
                    $key = $productId . ':' . $promoterId;
                    if (!isset($groups[$key])) {
                        $groups[$key] = ['product_id'=>$productId,'promoter_id'=>$promoterId,'client_id'=>$clientId,
                            'amount'=>0,'items'=>[]];
                    }
                    $groups[$key]['amount'] += $amount;
                    $groups[$key]['items'][] = ['id'=>$itemId,'host_id'=>(int)$item['host_id'], 'amount'=>$amount,'source'=>$item];
                }
                $prepared=[];
                foreach ($groups as $group) {
                    $product = Db::name('addon_six_recommend_public_product')->where('product_id', $group['product_id'])->lock(true)->find();
                    if (!$product) { continue; }
                    $minimum = $type === 'new' ? $product['amount'] : $product['renew_amount'];
                    $ratio = $type === 'new' ? $product['ratio'] : $product['renew_ratio'];
                    if ($group['amount'] < Money::cents($minimum) || $ratio <= 0) { continue; }
                    $eventKey = $type . ':' . $orderId . ':' . $group['product_id'] . ':' . $group['promoter_id'];
                    if (Db::name(self::REWARD)->where('event_key', $eventKey)->find()) { continue; }
                    $promoter = Db::name(self::PROMOTER)->where('id', $group['promoter_id'])->lock(true)->find();
                    if (!$promoter || (int)$promoter['client_id'] === $group['client_id']) { continue; }
                    $amount = Money::fromCents($group['amount']);
                    $award = Money::award($group['amount'], $ratio);
                    if ($award <= 0) { continue; }
                    $awardText = Money::fromCents($award);
                    $daily = $hasRefundRules && Db::name('addon_idcsmart_refund_product')
                        ->where('product_id',$group['product_id'])->value('rule')==='Day';
                    $useInstallments = $daily;
                    $freezeDays = $daily ? 0 : $day;
                    if ($useInstallments) {
                        foreach ($group['items'] as &$part) { $part['source']=Installments::sourceItem($part['source'],$items); }
                        unset($part);
                    }
                    $schedule = $useInstallments ? Installments::plan($award,$group['items'],(int)$order['pay_time'],$freezeDays,$daily) : [];
                    $status = $useInstallments ? 'Pending' : ($day === 0 ? 'Active' : 'Pending');
                    $dueTime = $useInstallments ? min(array_column($schedule,'due_time')) : $now+$day*86400;
                    $snapshot = ['refund_basis'=>['amount'=>$award,'refund'=>0],'allocation'=>['version'=>1,'method'=>'scoped_then_order_largest_remainder','net_by_item'=>$net],'product'=>$product,'type'=>$type,'ratio'=>$ratio,'minimum'=>$minimum,
                        'installments'=>$useInstallments,'freeze_days'=>$freezeDays,
                        'settlement'=>$daily ? 'daily' : ($useInstallments ? 'monthly' : 'once')];
                    $prepared[]=['reward'=>[
                        'client_id'=>$group['client_id'],'product_id'=>$group['product_id'],'buy_amount'=>$amount,
                        'ratio'=>$ratio,'awards_amount'=>$awardText,'original_awards_amount'=>$awardText,
                        'refund_amount'=>'0.00','surplus_time'=>0,'status'=>$status,'frozen'=>0,
                        'promoter_id'=>$group['promoter_id'],'invalid_reason'=>'','create_time'=>$now,'update_time'=>0,
                        'frozen_time'=>0,'unfrozen_time'=>0,'due_time'=>$dueTime,'type'=>$type,
                        'host_id'=>count($group['items']) === 1 ? $group['items'][0]['host_id'] : 0,
                        'order_id'=>$orderId,'order_item_id'=>$group['items'][0]['id'],'event_key'=>$eventKey,
                        'installment_enabled'=>$useInstallments ? 1 : 0,
                        'rule_snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE),
                    ],'schedule'=>$schedule,'parts'=>$group['items']];
                }
                return ['rewards'=>$prepared];
            });
        } catch (\Throwable $e) {
            error_log('Recommend paid order '.$orderId.' failed: '.get_class($e));
            return false;
        }
    }

    public static function dailyCron()
    {
        self::retryPaid();
        Installments::dailyCron();
        $setting = 'addon_six_recommend_public_setting';
        $cursor = (int)Db::name($setting)->where('k','confirm_scan_cursor')->value('v');
        $query = function($after) {
            return Db::name(self::REWARD)->where('installment_enabled',0)->where('status','Pending')->where('frozen',0)
                ->where('due_time','<=',time())->where('id','>',$after)->order('id')->limit(100)->column('id');
        };
        $ids = $query($cursor);
        if (!$ids) { $ids = $query(0); }
        foreach ($ids as $id) {
            try {
                Db::transaction(function () use ($id) {
                    $candidate = Db::name(self::REWARD)->where('id',$id)->find();
                    if (!$candidate) { return; }
                    RewardOwner::requireOrder((int)$candidate['order_id']);
                    if (!Refunds::refreshReward((int)$id)) { return; }
                    $promoter = Db::name(self::PROMOTER)->where('id',$candidate['promoter_id'])->lock(true)->find();
                    $reward = Db::name(self::REWARD)->where('id',$id)->lock(true)->find();
                    if (!$reward || Installments::enabledReward($reward) || $reward['status'] !== 'Pending' || (int)$reward['frozen'] !== 0
                        || (int)$reward['due_time'] > time()) { return; }
                    if (!$promoter) { throw new \RuntimeException('Promoter missing'); }
                    $amount = Money::cents($reward['awards_amount']);
                    if ($amount<=0 || Money::cents($reward['refund_amount'])>=Money::cents($reward['buy_amount'])) { return; }
                    $now = time();
                    if (Db::name(self::REWARD)->where('id',$id)->update(['status'=>'Active','update_time'=>$now]) !== 1) {
                        throw new \RuntimeException('Reward activation failed');
                    }
                    $updates = ['pending_amount'=>Money::fromCents(Money::cents($promoter['pending_amount'])-$amount),
                        'active_amount'=>Money::fromCents(Money::cents($promoter['active_amount'])+$amount),
                        'withdrawable_amount'=>Money::fromCents(Money::cents($promoter['withdrawable_amount'])+$amount),
                        'update_time'=>$now];
                    if (Db::name(self::PROMOTER)->where('id',$promoter['id'])->update($updates) !== 1) {
                        throw new \RuntimeException('Promoter activation failed');
                    }
                });
            } catch (\Throwable $e) {
                error_log('Recommend confirmation '.$id.' failed: '.get_class($e));
            }
        }
        if ($ids) {
            $next = (string)end($ids);
            if (Db::name($setting)->where('k','confirm_scan_cursor')->find()) {
                Db::name($setting)->where('k','confirm_scan_cursor')->update(['v'=>$next]);
            } else {
                try { Db::name($setting)->insert(['k'=>'confirm_scan_cursor','v'=>$next]); }
                catch (\Throwable $e) { /* Concurrent scanner created the cursor. */ }
            }
        }
    }

    private static function orderAlreadyRecorded($orderId, $type)
    {
        return (bool)Db::name('addon_six_recommend_public_setting')->where('k','paid_order:'.$type.':'.$orderId)->find();
    }

    /** Allocate order-level negative lines over positive product lines in integer cents. */
    public static function netItems(array $items)
    {
        return OrderAllocation::net($items);
    }
}
