<?php
namespace addon\six_recommend\controller\clientarea;

use addon\six_recommend\service\{CreditTransfers,Personal,Schema};
use think\facade\Db;

class ReferralController extends \app\event\controller\PluginBaseController
{
    public function invite()
    {
        if (Personal::enabled()) {
            Personal::remember((string)$this->request->route('code'));
        }
        return redirect('/regist.htm',302);
    }

    public function overview()
    {
        return $this->withClient(static function (int $clientId) {
            $promoter = Db::name(Schema::name('promoter'))->where('client_id',$clientId)
                ->field('id,identify,withdrawable_amount,pending_amount')->find();
            if (!$promoter) {
                return ['joined'=>false];
            }
            $page = max(1,min(10000,(int)request()->param('page',1)));
            $invites = Db::name(Schema::name('invite'))->where('promoter_id',$promoter['id'])->count();
            $size = 25;
            $rewards = static function () use ($promoter) {
                return Db::name(Schema::name())->where('promoter_id',$promoter['id']);
            };
            $items = $rewards()->field('id,order_id,product_id,buy_amount,awards_amount,refund_amount,status,type')
                ->order('id','desc')->page($page,$size)->select()->toArray();
            return ['joined'=>true,'link'=>'/referral-invite/'.$promoter['identify'],'invites'=>$invites,
                'available'=>$promoter['withdrawable_amount'],'pending'=>$promoter['pending_amount'],
                'rewards'=>$items,'page'=>$page,'page_size'=>$size,'total'=>$rewards()->count()];
        });
    }

    public function join()
    {
        return $this->withClient(static function (int $clientId) {
            Personal::join($clientId);
            return [];
        });
    }

    public function transfer()
    {
        return $this->withClient(static function (int $clientId) {
            $amount = request()->param('amount');
            $key = request()->param('request_key');
            if (!is_string($amount) || !is_string($key)) {
                throw new \InvalidArgumentException('请提供有效的金额和请求编号');
            }
            return CreditTransfers::transfer($clientId,$amount,$key);
        });
    }

    private function withClient(callable $action)
    {
        $id = (int)get_client_id();
        if ($id<=0) {
            return json(['status'=>401,'msg'=>'请先登录']);
        }
        if ((int)get_client_id(false)!==$id) {
            return json(['status'=>403,'msg'=>'请使用主客户账户管理推介佣金']);
        }
        if (!Personal::enabled()) {
            return json(['status'=>404,'msg'=>'推介计划当前不可用']);
        }
        try {
            return json(['status'=>200,'data'=>$action($id)]);
        } catch (\DomainException | \InvalidArgumentException $error) {
            return json(['status'=>422,'msg'=>$error->getMessage()]);
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Customer action failed: '.get_class($error));
            return json(['status'=>503,'msg'=>'服务暂不可用，请重试']);
        }
    }
}
