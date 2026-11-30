<?php
namespace addon\six_recommend;

use addon\six_recommend\service\{Accounting,Installments,Personal,Refunds,Schema};
use think\facade\Db;

class SixRecommend extends \app\common\lib\Plugin
{
    public $info = [
        'name'=>'SixRecommend', 'title'=>'V10 推介计划插件', 'description'=>'邀请、商品返佣与原生退款核对',
        'author'=>'006IDC', 'version'=>'4.0.0',
    ];

    public function install()
    {
        $this->assertCompatible();
        Schema::install();
        return true;
    }

    public function upgrade()
    {
        $installed = (string)Db::name('plugin')->where('module','addon')->where('name','SixRecommend')->value('version');
        if (version_compare($installed,'4.0.0','<')) {
            throw new \RuntimeException('请先备份并卸载旧插件，再通过原生应用管理安装基础版。');
        }
        return $this->install();
    }

    public function uninstall()
    {
        // Retain the financial ledger and invitation identity for safe reinstallation.
        return true;
    }

    private function assertCompatible(): void
    {
        if (Db::name('plugin')->where('module','addon')->where('name','IdcsmartRecommend')->find()) {
            throw new \RuntimeException('检测到另一套推介计划，请先处理原生应用管理中的冲突。');
        }
    }

    public function afterClientRegister($event)
    {
        $this->observe(static function () use ($event) { Personal::registered((array)$event); });
    }

    public function afterOrderCreate($event)
    {
        $this->observe(static function () use ($event) { Installments::captureOrder((int)($event['id']??0)); });
    }

    public function beforeOrderPay($event)
    {
        if (($event['gateway']??null)==='credit') {
            $this->prepare((int)($event['order_id']??0));
        }
        return ['status'=>200];
    }

    public function beforeOrderApplyCredit($event)
    {
        $this->prepare((int)($event['id']??0));
        return ['status'=>200];
    }

    private function prepare(int $id): void
    {
        $this->observe(static function () use ($id) { Accounting::prepareOfficialPayment($id); });
    }

    public function orderPaid($event)
    {
        $this->paid((int)($event['id']??0),'new');
    }

    public function recommendRenewOrderPaid($event)
    {
        $this->paid((int)($event['id']??0),'renew');
    }

    private function paid(int $id,string $type): void
    {
        $this->observe(static function () use ($id,$type) {
            if ($id>0 && Db::name('order')->where('id',$id)->value('type')===$type) {
                Accounting::captureOfficialPayment($id,$type);
                Accounting::paid($id,$type);
            }
        });
    }

    public function afterHostRefund($event)
    {
        $this->observe(static function () use ($event) { Refunds::refreshHost((int)($event['host_id']??0)); });
    }

    public function afterOrderRefund($event)
    {
        $this->observe(static function () use ($event) { Refunds::refreshOrder((int)($event['id']??0)); });
    }

    public function fiveMinuteCron()
    {
        $this->observe(static function () {
            Refunds::sync();
            Accounting::dailyCron();
        });
    }

    private function observe(callable $operation): void
    {
        try {
            if (Personal::enabled()) {
                $operation();
            }
        } catch (\Throwable $error) {
            error_log('[SixRecommend] Hook deferred: '.get_class($error));
        }
    }
}
