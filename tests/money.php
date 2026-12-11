<?php

use addon\six_recommend\service\{Money,OrderAllocation,Installments,Refunds};

$services = dirname(__DIR__).'/public/plugins/addon/six_recommend/service';
foreach (['Money','OrderAllocation','Installments','Refunds'] as $class) {
    require $services.'/'.$class.'.php';
}
function same($actual,$expected,string $label): void
{
    if ($actual!==$expected) {
        throw new RuntimeException($label.' expected '.var_export($expected,true).', got '.var_export($actual,true));
    }
    echo 'PASS '.$label.PHP_EOL;
}

same(Money::award(8803,12),1056,'commission truncates to cents');
same(Money::cents('-0.09'),-9,'negative carry');
same(Money::fromCents(5),'0.05','integer storage conversion');
same(OrderAllocation::split(2,[3=>2,4=>2,5=>2]),[3=>1,4=>1,5=>0],'stable one-cent split');

$items = [
    ['id'=>1,'product_id'=>5,'host_id'=>21,'type'=>'host','amount'=>'100.00'],
    ['id'=>2,'product_id'=>6,'host_id'=>22,'type'=>'host','amount'=>'50.00'],
    ['id'=>3,'product_id'=>5,'host_id'=>21,'type'=>'promo_code','amount'=>'-20.00'],
    ['id'=>4,'product_id'=>0,'host_id'=>0,'type'=>'promo_code','amount'=>'-13.00'],
];
same(OrderAllocation::net($items),[1=>7200,2=>4500],'product-scoped and order-level native adjustment');
$refund = ['id'=>1,'client_id'=>1,'host_id'=>21,'status'=>'Refunded','refund_type'=>'order',
    'amount'=>'20.00','refund_credit'=>'20.00','refund_gateway'=>'0.00'];
same(OrderAllocation::refunds($items,[$refund],1),[1=>2000,2=>0],'refund stays with the native service');
same(OrderAllocation::refunds($items,[array_replace($refund,['refund_credit'=>'0.00'])],1),null,
    'completed refund without native payout channels stays held');
$nativeAmount = new ReflectionMethod(Refunds::class,'nativeAmount');
if (PHP_VERSION_ID < 80100) $nativeAmount->setAccessible(true);
same($nativeAmount->invoke(null,$refund),2000,'product refund uses native completed channel amount');
same($nativeAmount->invoke(null,array_replace($refund,['refund_credit'=>'0.00'])),null,
    'product refund without native payout channels stays held');
same(OrderAllocation::refunds($items,[$refund,$refund],1),null,'duplicate refund facts are held');
same(OrderAllocation::refunds($items,[array_replace($refund,['status'=>'Refunding'])],1),null,'pending refund is held');
same(OrderAllocation::refunds($items,[array_replace($refund,['status'=>'Reject'])],1),[1=>0,2=>0],'rejected refund does not reverse commission');
[, $anchor] = Money::refundTarget(5,100,0,11);
same(Money::refundTarget(4,100,11,25,$anchor)[0],Money::refundTarget(5,100,0,25)[0],
    'partial refunds use the same rounding anchor as one cumulative reversal');
same(Money::refundTarget(4,100,11,100,$anchor)[0],0,'full refund reverses the remaining commission');
