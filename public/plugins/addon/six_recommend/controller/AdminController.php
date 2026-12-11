<?php
namespace addon\six_recommend\controller;

use addon\six_recommend\service\{Accounting,Money,Personal,Schema};
use app\admin\model\AuthRuleModel;
use think\facade\Db;

class AdminController extends \app\event\controller\PluginAdminBaseController
{
    public function overview()
    {
        return $this->withAdmin('overview',static function () {
            $page = max(1,min(10000,(int)request()->param('page',1)));
            $rewards = Db::name(Schema::name())->field('id,order_id,client_id,promoter_id,product_id,buy_amount,awards_amount,refund_amount,status,type')
                ->order('id','desc')->page($page,25)->select()->toArray();
            $holds = Db::name(Schema::name('paid_intent'))->whereIn('status',['Hold','Retry'])
                ->field('order_id,type,status,reason,update_time')->order('order_id','desc')->limit(25)->select()->toArray();
            return ['freeze_days'=>(int)Personal::setting('freeze_days'),'page'=>$page,'total'=>Db::name(Schema::name())->count(),
                'rules'=>Db::name(Schema::name('product'))->order('product_id')->select()->toArray(),'rewards'=>$rewards,'holds'=>$holds,
                'can_edit'=>self::allowed('saveRule') && self::allowed('saveConfirmation')];
        });
    }

    public function saveRule()
    {
        return $this->withAdmin('saveRule',static function () {
            $productId = self::integer(request()->param('product_id'),1,2147483647);
            $row = ['product_id'=>$productId];
            foreach (['ratio','renew_ratio'] as $field) {
                $row[$field] = self::integer(request()->param($field),0,100);
            }
            foreach (['amount','renew_amount'] as $field) {
                $amount = request()->param($field);
                if (!is_string($amount) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$amount)) {
                    throw new \InvalidArgumentException('最低付款金额最多保留两位小数');
                }
                $row[$field] = Money::fromCents(Money::cents($amount));
            }
            Db::transaction(static function () use ($productId,$row) {
                if (!Personal::paymentPolicy()['enabled'] || !Db::name('product')->where('id',$productId)->find()) {
                    throw new \InvalidArgumentException('商品不存在或推介计划已停用');
                }
                Db::execute('INSERT INTO '.Schema::table('product').' (product_id,ratio,amount,renew_ratio,renew_amount)
                    VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE ratio=VALUES(ratio), amount=VALUES(amount),
                    renew_ratio=VALUES(renew_ratio), renew_amount=VALUES(renew_amount)',
                    [$productId,$row['ratio'],$row['amount'],$row['renew_ratio'],$row['renew_amount']]);
            });
            return $row;
        });
    }

    public function saveConfirmation()
    {
        return $this->withAdmin('saveConfirmation',static function () {
            $days = self::integer(request()->param('freeze_days'),30,365);
            return Db::transaction(static function () use ($days) {
                if (!Personal::paymentPolicy()['enabled']) {
                    throw new \InvalidArgumentException('推介计划已停用');
                }
                return ['freeze_days'=>(int)Personal::setting('freeze_days',$days)];
            });
        });
    }

    public function supplement()
    {
        return $this->withAdmin('saveRule',static function () {
            $orderId=self::integer(request()->param('order_id'),1,2147483647);
            $snapshot=request()->param('snapshot');
            $reference=request()->param('evidence_ref');
            $note=request()->param('note');
            if (!is_string($snapshot) || !is_string($reference) || !is_string($note)) {
                throw new \InvalidArgumentException('补证内容格式无效');
            }
            return ['order_id'=>$orderId,'recorded'=>Accounting::supplement((int)get_admin_id(),$orderId,
                $snapshot,trim($reference),trim($note))];
        });
    }

    private static function integer($value,int $min,int $max): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,10}$/D',(string)$value)
            || (int)$value<$min || (int)$value>$max) {
            throw new \InvalidArgumentException('输入超出有效整数范围');
        }
        return (int)$value;
    }

    private static function allowed(string $action): bool
    {
        $id = (int)get_admin_id();
        return $id===1 || ($id>1 && in_array(self::class.'::'.$action,(new AuthRuleModel())->getAdminAuthRule($id),true));
    }

    private function withAdmin(string $action,callable $callback)
    {
        if (!self::allowed('overview') || !self::allowed($action)) {
            return json(['status'=>403,'msg'=>'当前账号没有此操作权限']);
        }
        if (!Personal::enabled()) {
            return json(['status'=>404,'msg'=>'推介计划当前不可用']);
        }
        try {
            return json(['status'=>200,'data'=>$callback()]);
        } catch (\InvalidArgumentException | \DomainException $error) {
            return json(['status'=>400,'msg'=>$error->getMessage()]);
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Admin action failed: '.get_class($error));
            return json(['status'=>503,'msg'=>'服务暂不可用，请重试']);
        }
    }
}
