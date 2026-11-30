<?php
namespace addon\six_recommend\service;

final class Money
{
    public static function cents($value)
    {
        $value = trim((string)$value);
        if (!preg_match('/^([+-]?)(\d+)(?:\.(\d{1,2}))?$/D',$value,$m)) {
            throw new \InvalidArgumentException('Invalid money');
        }
        return ($m[1] === '-' ? -1 : 1) * ((int)$m[2]*100+(int)str_pad($m[3] ?? '',2,'0'));
    }

    public static function fromCents($value)
    {
        $value = (int)$value;
        return ($value < 0 ? '-' : '') . intdiv(abs($value),100) . '.' . str_pad((string)(abs($value)%100),2,'0',STR_PAD_LEFT);
    }

    public static function award($baseCents, $percent)
    {
        // Keep the official plugin's truncation to two decimal places.
        $ratio = bcmul((string)$percent,'0.01',6);
        return self::cents(bcmul(self::fromCents($baseCents),$ratio,2));
    }

    /** A fixed, explicit forward anchor avoids rounding after every observed refund. */
    public static function refundTarget($current,$base,$oldRefund,$targetRefund,array $basis=[])
    {
        $anchorAmount = isset($basis['amount']) ? (int)$basis['amount'] : (int)$current;
        $anchorRefund = isset($basis['refund']) ? (int)$basis['refund'] : (int)$oldRefund;
        if ($oldRefund < $anchorRefund || $targetRefund < $oldRefund || $targetRefund > $base
            || $anchorAmount < 0 || $anchorRefund < 0 || $anchorRefund >= $base) {
            throw new \DomainException('Invalid refund basis');
        }
        return [self::prorate($anchorAmount,$base-$targetRefund,$base-$anchorRefund),
            ['amount'=>$anchorAmount,'refund'=>$anchorRefund]];
    }

    public static function prorate($amount,$numerator,$denominator)
    {
        if ($amount < 0 || $numerator < 0 || $denominator <= 0 || $numerator > $denominator) {
            throw new \InvalidArgumentException('Invalid proration');
        }
        return (int)bcdiv(bcadd(bcmul((string)$amount,(string)$numerator,0),
            (string)intdiv($denominator,2),0),(string)$denominator,0);
    }
}
