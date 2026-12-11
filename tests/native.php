<?php
/**
 * Run with the independently obtained official V10 application in a dedicated,
 * disposable local MySQL/MariaDB database populated with its original install schema.
 */
use addon\six_recommend\service\{Accounting,CreditTransfers,Money,Personal,Schema};
use addon\six_recommend\controller\AdminController;
use addon\six_recommend\controller\clientarea\ReferralController;
use addon\six_recommend\SixRecommend;
use app\admin\model\PluginModel;
use think\facade\{Db,Event,Route};

if (PHP_SAPI!=='cli' || count($argv)!==4 || !extension_loaded('pdo_mysql')) {
    throw new RuntimeException('Usage: php tests/native.php OFFICIAL_V10_ROOT LOCAL_MYSQL_SOCKET REFERRAL_TEST_DATABASE');
}
$official = realpath($argv[1]);
$socket = realpath($argv[2]);
$database = $argv[3];
if (!$official || !is_file($official.'/vendor/autoload.php') || !$socket || filetype($socket)!=='socket'
    || !preg_match('/^(?:referral_test_[a-z0-9_]{4,40}|v10_public_referral_test)$/D',$database)) {
    throw new RuntimeException('A local socket and disposable referral_test_* schema are required');
}

$fixture = sys_get_temp_dir().'/referral-native-'.bin2hex(random_bytes(8)).'/';
mkdir($fixture,0700);
register_shutdown_function(static function () use ($fixture) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($fixture);
});
define('WEB_ROOT',$fixture.'public/');
define('IDCSMART_ROOT',$official.'/');
define('DIR_ADMIN','fixture-admin');
define('AUTHCODE',bin2hex(random_bytes(32)));
define('APP_DEBUG',false);
$_SERVER['REMOTE_ADDR'] = '192.0.2.40';
unset($_SERVER['SERVER_ADDR']);
mkdir(WEB_ROOT.'plugins/addon',0700,true);
symlink(dirname(__DIR__).'/public/plugins/addon/six_recommend',WEB_ROOT.'plugins/addon/six_recommend');
if (!is_file($official.'/public/plugins/addon/idcsmart_refund/IdcsmartRefund.php')) {
    throw new RuntimeException('Official IdcsmartRefund addon source is required for the disabled-Day fixture');
}
symlink($official.'/public/plugins/addon/idcsmart_refund',WEB_ROOT.'plugins/addon/idcsmart_refund');
foreach (['admin'=>DIR_ADMIN,'clientarea'=>'clientarea'] as $from=>$to) {
    $languageRoot = $official.'/public/'.$from.'/language';
    if (!is_file($languageRoot.'/zh-cn.php')) {
        throw new RuntimeException('Official public/'.$from.'/language is required');
    }
    mkdir(WEB_ROOT.$to,0700);
    symlink($languageRoot,WEB_ROOT.$to.'/language');
}
error_reporting(E_ALL & ~E_DEPRECATED);
require $official.'/app/common.php';
$loader = require $official.'/vendor/autoload.php';
$loader->setPsr4('app\\',$official.'/app');
$loader->setPsr4('addon\\six_recommend\\',WEB_ROOT.'plugins/addon/six_recommend/');
$loader->setPsr4('addon\\idcsmart_refund\\',WEB_ROOT.'plugins/addon/idcsmart_refund/');
$app = new think\App($fixture);
$initializers = new ReflectionProperty(think\App::class,'initializers');
$initializers->setAccessible(true);
$initializers->setValue($app,array_diff($initializers->getValue($app),[think\initializer\Error::class]));
$app->config->set([
    'default'=>'mysql','trigger_sql'=>false,'auto_timestamp'=>false,'datetime_format'=>false,
    'connections'=>['mysql'=>['type'=>'mysql','dsn'=>'mysql:unix_socket='.$socket.';dbname='.$database.';charset=utf8mb4',
        'database'=>$database,'username'=>getenv('REFERRAL_TEST_MYSQL_USER')?:'root',
        'password'=>getenv('REFERRAL_TEST_MYSQL_PASSWORD')?:'','prefix'=>'idcsmart_','fields_strict'=>true]],
],'database');
$app->config->set(['default'=>'file','stores'=>['file'=>['type'=>'File','path'=>$fixture]]],'cache');
$app->config->set(['default'=>'file','channels'=>['file'=>['type'=>'File','path'=>$fixture,'close'=>true]]],'log');
$app->initialize();
$app->config->set(require $official.'/config/idcsmart.php','idcsmart');

function verified($condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS '.$message.PHP_EOL;
}

function fixtureRequest(array $cookies=[],array $params=[],int $client=0,int $admin=0): think\Cookie
{
    $request = new think\Request();
    $request->withRoute($params);
    $request->withCookie($cookies);
    $request->client_id = $client;
    $request->client_parent_id = 0;
    $request->admin_id = $admin;
    $request->admin_name = 'Synthetic';
    $request->setHost('example.invalid');
    $cookie = new think\Cookie($request);
    app()->instance(think\Request::class,$request);
    app()->instance(think\Cookie::class,$cookie);
    return $cookie;
}

function seed(string $table,array $row): void
{
    foreach (Db::query('SHOW COLUMNS FROM `'.Db::name($table)->getTable().'`') as $column) {
        $field = $column['Field'];
        if (!array_key_exists($field,$row) && $column['Default']===null && $column['Null']==='NO'
            && strpos($column['Extra'],'auto_increment')===false) {
            $row[$field] = preg_match('/int|decimal|float|double/',$column['Type']) ? 0 : '';
        }
    }
    Db::name($table)->insert($row);
}

function orderSample(int $id,int $client,string $type): void
{
    seed('order',['id'=>$id,'type'=>$type,'client_id'=>$client,'status'=>'Unpaid','credit'=>'0.00',
        'amount'=>'87.23','amount_unpaid'=>'87.23','gateway'=>'credit','create_time'=>time()]);
    seed('order_item',['id'=>$id,'order_id'=>$id,'type'=>$type==='renew'?'renew':'host','client_id'=>$client,
        'product_id'=>140,'host_id'=>70,'rel_id'=>$id,'amount'=>'87.23']);
}

function markPaid(int $id): void
{
    $client = Db::name('order')->where('id',$id)->value('client_id');
    Db::name('order')->where('id',$id)->update(['status'=>'Paid','pay_time'=>time(),'credit'=>'87.23','amount_unpaid'=>'0.00']);
    seed('client_credit',['order_id'=>$id,'client_id'=>$client,'type'=>'Applied','amount'=>'-87.23','credit'=>'12.77']);

}

function reward(int $id)
{
    return Db::name(Schema::name())->where('order_id',$id)->find();
}

fixtureRequest();
verified((string)Db::query('SELECT DATABASE() AS name')[0]['name']===$database
    && !Db::name('order')->whereIn('id',[201,202,203,204,205])->count()
    && !Db::name('client')->whereIn('id',[101,102,103,104])->count()
    && !Db::name('plugin')->whereIn('name',['SixRecommend','IdcsmartRecommend'])->count(),
    'isolated database without previous fixtures');
$app->http->name('admin');
fixtureRequest([],[],0,1);
$native = new PluginModel();
$pluginArgs = ['name'=>'SixRecommend','module'=>'addon'];
$result = $native->install($pluginArgs);
verified($result['status']===200,'native plugin install '.$result['msg']);
$hooks = Db::name('plugin_hook')->where('plugin','SixRecommend')->column('name');
sort($hooks);
verified($hooks===['after_client_register','after_host_refund','after_order_create','after_order_refund','before_order_apply_credit',
    'before_order_pay','five_minute_cron','order_paid','recommend_renew_order_paid'],'exact native hook roster');
verified((require WEB_ROOT.'plugins/addon/six_recommend/route.php')===1 && count(Route::getRuleList())===8,'official router registered every endpoint');

$app->http->name('home');
$plugin = new SixRecommend();
$now = time();
foreach ([101,102,103,104] as $id) {
    seed('client',['id'=>$id,'username'=>'Synthetic '.$id,'status'=>1,'create_time'=>$now,'credit'=>'100.00']);
}
$first = Personal::join(101);
$second = Personal::join(104);
verified(Personal::join(101)['identify']===$first['identify'],'joining twice returns the same invitation');
$cookie = fixtureRequest();
Personal::remember($first['identify']);
$sent = $cookie->getCookie();
$cookieName = array_key_first($sent);
verified($sent[$cookieName][2]['httponly'] && $sent[$cookieName][2]['samesite']==='Lax','invitation browser protection');
$cookie = fixtureRequest([$cookieName=>$sent[$cookieName][0]]);
Personal::remember($second['identify']);
$latest = $cookie->getCookie()[$cookieName][0];
fixtureRequest([$cookieName=>$latest.'0']);
$plugin->afterClientRegister(['id'=>103]);
verified(!Db::name(Schema::name('invite'))->where('client_id',103)->count(),'invalid signature does not bind');
$cookie = fixtureRequest([$cookieName=>$latest]);
$plugin->afterClientRegister(['id'=>102]);
verified((int)Db::name(Schema::name('invite'))->where('client_id',102)->value('promoter_id')===(int)$second['id'],
    'last valid invitation binds the new client');
$finished = $cookie->getCookie();
$cutoffName = array_values(array_diff(array_keys($finished),[$cookieName]))[0];
fixtureRequest([$cookieName=>$latest,$cutoffName=>$finished[$cutoffName][0]]);
$plugin->afterClientRegister(['id'=>103]);
verified(!Db::name(Schema::name('invite'))->where('client_id',103)->count(),'consumed invitation does not bind another client in the same browser');

seed('product',['id'=>140,'name'=>'Synthetic service']);
seed(Schema::name('product'),['product_id'=>140,'ratio'=>10,'amount'=>'0.00','renew_ratio'=>4,'renew_amount'=>'0.00']);
orderSample(201,102,'new');
$plugin->beforeOrderApplyCredit(['id'=>201]);
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>20]);
markPaid(201);
$plugin->orderPaid(['id'=>201]);
$plugin->orderPaid(['id'=>201]);
verified(Money::cents(reward(201)['awards_amount']??'0.00')===872
    && Db::name(Schema::name())->where('order_id',201)->count()===1,'payment locks the 10% rate and duplicate notifications stay idempotent');

orderSample(202,102,'new');
markPaid(202);
$plugin->orderPaid(['id'=>202]);
Accounting::retryPaid();
verified(!reward(202) && Db::name(Schema::name('paid_intent'))->where('order_id',202)->value('status')==='Hold',
    'paid order without qualifying evidence remains on hold');
$originalCapture=new ReflectionMethod(Accounting::class,'capture');
$originalCapture->setAccessible(true);
$originalSnapshot=$originalCapture->invoke(null,202,'new');
verified(is_array($originalSnapshot) && !empty($originalSnapshot['rewards']),
    'an original payment-time reward snapshot is available in the isolated fixture');
$rejected=false;
try { Accounting::supplement(1,202,'{}','synthetic original payment record','original attribution and rule proof'); }
catch (DomainException $error) { $rejected=true; }
verified($rejected && !reward(202),'missing original reward evidence cannot be approved');
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>99]);
verified(Accounting::supplement(1,202,json_encode($originalSnapshot),
    'synthetic original payment record','original attribution and rule proof'),
    'finance can supplement an exact original receipt against native payment');
verified(Money::cents(reward(202)['awards_amount']??'0.00')===1744,
    'supplement uses frozen original 20% rather than current 99% rule');
verified(Accounting::supplement(1,202,json_encode($originalSnapshot),
    'synthetic original payment record','original attribution and rule proof'),
    'identical evidence resubmission is idempotent');
Db::name(Schema::name('product'))->where('product_id',140)->update(['ratio'=>20]);

orderSample(206,102,'new');
Db::name('order')->where('id',206)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>206,'order_id'=>206,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'87.23','transaction_number'=>'']);
$plugin->orderPaid(['id'=>206]);
Accounting::retryPaid();
verified(Money::cents(reward(206)['awards_amount']??'0.00')===1744,
    'native admin marked payment with optional empty transaction number earns once');

orderSample(211,102,'new');
Db::name('order')->where('id',211)->update(['gateway'=>'','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>211,'order_id'=>211,'client_id'=>102,'gateway'=>'',
    'amount'=>'87.23','transaction_number'=>'']);
$plugin->orderPaid(['id'=>211]);
Accounting::retryPaid();
verified(Money::cents(reward(211)['awards_amount']??'0.00')===1744
    && Db::name(Schema::name())->where('order_id',211)->count()===1,
    'native manual mark Paid with empty gateway and empty transaction number earns once');

orderSample(207,102,'new');
Db::name('order')->where('id',207)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>207,'order_id'=>207,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'40.00','transaction_number'=>'first']);
seed('transaction',['id'=>208,'order_id'=>207,'client_id'=>102,'gateway'=>'manual_gateway_two',
    'amount'=>'47.23','transaction_number'=>'second']);
$plugin->orderPaid(['id'=>207]);
Accounting::retryPaid();
verified(Money::cents(reward(207)['awards_amount']??'0.00')===1744,
    'two native payment transactions with an exact total earn once');

orderSample(209,102,'new');
Db::name('order')->where('id',209)->update(['gateway'=>'manual_gateway','status'=>'Paid','pay_time'=>time(),
    'credit'=>'0.00','amount_unpaid'=>'0.00']);
seed('transaction',['id'=>209,'order_id'=>209,'client_id'=>102,'gateway'=>'manual_gateway',
    'amount'=>'87.24','transaction_number'=>'overpaid']);
$plugin->orderPaid(['id'=>209]);
Accounting::retryPaid();
verified(!reward(209) && Db::name(Schema::name('paid_intent'))->where('order_id',209)->value('status')==='Hold',
    'native transaction overpayment stays held');

$refund = ['id'=>1,'order_id'=>201,'client_id'=>102,'host_id'=>70,'refund_type'=>'order','status'=>'Refunded',
    'amount'=>'17.49','refund_credit'=>'17.49','refund_gateway'=>'0.00','create_time'=>time()];
seed('refund_record',$refund);
$plugin->afterOrderRefund(['id'=>201]);
$plugin->afterOrderRefund(['id'=>201]);
verified(Money::cents(reward(201)['refund_amount']??'0.00')===1749
    && Money::cents(reward(201)['awards_amount']??'0.00')===697,'partial refund reduces the commission only once');
Db::name('refund_record')->where('id',1)->update(['refund_credit'=>'0.00']);
verified(\addon\six_recommend\service\Refunds::refreshOrder(201)===false
    && Money::cents(reward(201)['refund_amount']??'0.00')===1749,
    'a terminal refund without native payout channels holds the existing commission balance');
Db::name('refund_record')->where('id',1)->update(['refund_credit'=>'17.49']);

Db::name(Schema::name())->where('order_id',201)->update(['due_time'=>time()-1]);
$plugin->fiveMinuteCron();
$key = str_repeat('a',32);
$transfer = CreditTransfers::transfer(104,'2.00',$key);
verified(CreditTransfers::transfer(104,'2.00',$key)===$transfer
    && Money::cents(Db::name('client')->where('id',104)->value('credit'))===10200
    && Db::name('client_credit')->where('client_id',104)->count()===1,'balance transfer writes one official balance entry');
seed('refund_record',array_replace($refund,['id'=>2,'amount'=>'69.74','refund_credit'=>'69.74']));
$plugin->afterOrderRefund(['id'=>201]);
verified(Money::cents(reward(201)['awards_amount'])===0
    && Money::cents(Db::name(Schema::name('promoter'))->where('id',$second['id'])->value('withdrawable_amount'))===-200
    && Money::cents(Db::name('client')->where('id',104)->value('credit'))===10200,
    'full refund records commission debt without taking unrelated account funds');

$app->http->name('admin');
fixtureRequest([],[],0,1);
verified($native->status($pluginArgs+['status'=>0])['status']===200 && !Personal::enabled(),'native disable stops plugin service');
verified(Db::name('plugin_hook')->where('plugin','SixRecommend')->where('status',1)->count()===0,'native disable stops all hooks');
verified((new PluginModel())->uninstall($pluginArgs)['status']===200
    && !Db::name('plugin_hook')->where('plugin','SixRecommend')->count() && reward(201),'native uninstall removes hooks and preserves ledger');
seed('plugin',['name'=>'IdcsmartRecommend','module'=>'addon','status'=>1]);
verified((new PluginModel())->install($pluginArgs)['status']===400,'native installation refuses an existing official referral provider');
Db::name('plugin')->where('name','IdcsmartRecommend')->delete();
verified((new PluginModel())->install($pluginArgs)['status']===200
    && (int)Personal::join(104)['id']===(int)$second['id'] && reward(201),'native reinstall resumes the same ledger');


$plugin = new SixRecommend();
Event::listen('before_order_pay',[$plugin,'beforeOrderPay']);
Event::listen('order_paid',[$plugin,'orderPaid']);
Event::listen('recommend_renew_order_paid',[$plugin,'recommendRenewOrderPaid']);
$app->http->name('home');
fixtureRequest([],[],102);
Db::name('product')->where('id',140)->update(['auto_setup'=>0]);
Db::name('client')->where('id',102)->update(['credit'=>'250.00','receive_email'=>0,'receive_sms'=>0]);
seed('host',['id'=>203,'order_id'=>203,'client_id'=>102,'product_id'=>140,'name'=>'Synthetic service 203',
    'status'=>'Unpaid','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'Synthetic month',
    'billing_cycle_time'=>2592000,'active_time'=>time(),'due_time'=>time()+2592000]);
orderSample(203,102,'new');
Db::name('order_item')->where('id',203)->update(['host_id'=>203]);
$result = (new app\common\model\OrderTmpModel())->pay(['id'=>203,'gateway'=>'credit']);
verified($result['status']===200 && Db::name('host')->where('id',203)->value('status')==='Pending'
    && Money::cents(reward(203)['awards_amount']??'0.00')===1744,
    'official balance payment and successful service handling generate one 20% commission');

orderSample(204,102,'renew');
$plugin->beforeOrderApplyCredit(['id'=>204]);
markPaid(204);
$plugin->orderPaid(['id'=>204]);
verified(!reward(204),'the generic paid hook cannot award a renewal');
seed('addon_idcsmart_renew',['id'=>204,'client_id'=>102,'host_id'=>70,'status'=>'Completed']);
hook('recommend_renew_order_paid',['id'=>204]);
verified(Money::cents(reward(204)['awards_amount']??'0.00')===348,'official renewal completion pays the 4% renewal rate');

fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'referral','_action'=>'overview'],104);
$customer = new ReferralController($app);
$own = $customer->overview()->getData()['data'];
$ownOrders = array_map('intval', array_column($own['rewards'], 'order_id'));
sort($ownOrders);
verified($own['total']===7 && $ownOrders===[201,202,203,204,206,207,211]
    && Money::cents(reward(202)['awards_amount']??'0.00')===1744
    && Money::cents(reward(206)['awards_amount']??'0.00')===1744
    && Money::cents(reward(207)['awards_amount']??'0.00')===1744,
    'the inviter sees exactly the original, supplemented, and native transaction commissions');
fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'referral','_action'=>'overview'],101);
$customer = new ReferralController($app);
verified($customer->overview()->getData()['data']['total']===0,'another inviter cannot read those commission records');

$app->http->name('admin');
fixtureRequest([],['_plugin'=>'six_recommend','_controller'=>'admin','_action'=>'saveRule',
    'product_id'=>'140','ratio'=>'17','amount'=>'5.00','renew_ratio'=>'8','renew_amount'=>'2.00'],0,1);
$admin = new AdminController($app);
verified($admin->saveRule()->getData()['status']===200
    && (int)Db::name(Schema::name('product'))->where('product_id',140)->value('ratio')===17,
    'authorized native admin controller saves the selected product rule');
fixtureRequest([],[],0,9991);
$limited = (new ReflectionClass(AdminController::class))->newInstanceWithoutConstructor();
verified($limited->saveRule()->getData()['status']===403,'administrator without plugin permissions cannot edit commission rules');

// A retained native Day rule remains material when the refund addon is disabled.
$app->http->name('admin');
fixtureRequest([],[],0,1);
$refundArgs=['name'=>'IdcsmartRefund','module'=>'addon'];
$refundClass=get_plugin_class('IdcsmartRefund','addon');
verified(class_exists($refundClass)
    && realpath((new ReflectionClass($refundClass))->getFileName())===realpath($official.'/public/plugins/addon/idcsmart_refund/IdcsmartRefund.php'),
    'native refund addon resolves to the exact official source');
if (Db::name('plugin')->where('module','addon')->where('name','IdcsmartRefund')->find()) {
    $refundResult=(new PluginModel())->uninstall($refundArgs);
    verified($refundResult['status']===200,'native refund addon fixture reset: '.($refundResult['msg']??''));
}
$refundResult=(new PluginModel())->install($refundArgs);
verified($refundResult['status']===200,'native refund addon installs its rule table: '.($refundResult['msg']??''));
$refundRow=Db::name('plugin')->where('module','addon')->where('name','IdcsmartRefund')->find();
verified($refundRow && (int)$refundRow['id']>0 && (int)$refundRow['status']===1
    && Db::name('plugin')->where('module','addon')->where('name','SixRecommend')->count()===1,
    'native refund addon has its own installed plugin row beside referral');
$refundResult=(new PluginModel())->status($refundArgs+['status'=>0]);
verified($refundResult['status']===200,'native refund addon can be disabled with its rules retained: '.($refundResult['msg']??''));
seed('addon_idcsmart_refund_product',['product_id'=>140,'rule'=>'Day']);
$app->http->name('home');
fixtureRequest([],[],102);
orderSample(214,102,'new');
seed('host',['id'=>214,'order_id'=>214,'client_id'=>102,'product_id'=>140,'name'=>'Synthetic daily service 214',
    'status'=>'Unpaid','billing_cycle'=>'recurring_prepayment','billing_cycle_name'=>'Synthetic month',
    'billing_cycle_time'=>2592000,'active_time'=>time(),'due_time'=>time()+2592000]);
Db::name('order_item')->where('id',214)->update(['host_id'=>214]);
$plugin->afterOrderCreate(['id'=>214]);
$plugin->beforeOrderApplyCredit(['id'=>214]);
markPaid(214);
$plugin->orderPaid(['id'=>214]);
Accounting::retryPaid();
$dailyIntent=Db::name(Schema::name('paid_intent'))->where('order_id',214)->find();
$dailyPayload=json_decode((string)($dailyIntent['payload_json']??''),true);
$dailyRule=json_decode((string)($dailyPayload['rewards'][0]['reward']['rule_snapshot']??''),true);
verified(!reward(214) && ($dailyIntent['status']??'')==='Hold'
    && ($dailyPayload['rewards'][0]['reward']['installment_enabled']??0)===1
    && ($dailyRule['settlement']??'')==='daily',
    'disabled refund addon keeps a paid Day product on hold with its original installment snapshot');
Db::name('addon_idcsmart_refund_product')->where('product_id',140)->delete();
orderSample(215,102,'new');
$plugin->beforeOrderApplyCredit(['id'=>215]);
markPaid(215);
$plugin->orderPaid(['id'=>215]);
Accounting::retryPaid();
verified(Money::cents(reward(215)['awards_amount']??'0.00')===1482,
    'disabled refund addon still permits a product without a Day rule');

$app->http->name('admin');
fixtureRequest([],[],0,1);
verified((new PluginModel())->status($refundArgs+['status'=>1])['status']===200,
    'native refund addon can resume after a disabled interval');
$app->http->name('home');
fixtureRequest([],[],102);
Accounting::retryPaid();
$dailyReward=reward(214);
verified($dailyReward && (int)$dailyReward['installment_enabled']===1
    && Db::name(Schema::name('paid_intent'))->where('order_id',214)->value('status')==='Done',
    'restored refund addon settles the original daily snapshot once');
$firstPeriod=Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->order('id')->find();
Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->update(['due_time'=>time()-1]);
Db::name(Schema::name())->where('id',$dailyReward['id'])->update(['due_time'=>time()-1]);
$app->http->name('admin');
fixtureRequest([],[],0,1);
verified((new PluginModel())->status($refundArgs+['status'=>0])['status']===200,
    'native refund addon can be disabled again after a daily reward exists');
$app->http->name('home');
fixtureRequest([],[],102);
Db::name(Schema::name())->where('order_id',215)->update(['due_time'=>time()-1]);
Accounting::dailyCron();
verified(Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->value('status')==='Pending'
    && Db::name(Schema::name())->where('order_id',215)->value('status')==='Active',
    'disabled refund addon pauses only the daily installment while a normal commission matures');
$creditBefore=Money::cents(Db::name('client')->where('id',104)->value('credit'));
CreditTransfers::transfer(104,'0.01',str_repeat('b',32));
verified(Money::cents(Db::name('client')->where('id',104)->value('credit'))===$creditBefore+1
    && Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->value('status')==='Pending',
    'confirmed normal commission can transfer while the unrelated daily installment stays pending');
$app->http->name('admin');
fixtureRequest([],[],0,1);
verified((new PluginModel())->status($refundArgs+['status'=>1])['status']===200,
    'native refund addon re-enables for daily settlement');
$app->http->name('home');
fixtureRequest([],[],102);
Accounting::dailyCron();
$released=Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->find();
Accounting::dailyCron();
verified($released['status']==='Active'
    && Db::name(Schema::name('installment'))->where('id',$firstPeriod['id'])->value('status')==='Active'
    && Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->where('status','Active')->count()===1,
    'restored daily installment releases once and duplicate cron does not release another period');

// Official uninstall drops the refund rule table, but must not rewrite an already paid daily snapshot.
$secondPeriod=Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])
    ->where('status','Pending')->order('id')->find();
$originalDailySnapshot=Db::name(Schema::name())->where('id',$dailyReward['id'])->value('rule_snapshot');
Db::name(Schema::name('installment'))->where('id',$secondPeriod['id'])->update(['due_time'=>time()-1]);
Db::name(Schema::name())->where('id',$dailyReward['id'])->update(['due_time'=>time()-1]);
$app->http->name('admin');
fixtureRequest([],[],0,1);
verified((new PluginModel())->uninstall($refundArgs)['status']===200,
    'official refund addon uninstall removes its future product rules');
$app->http->name('home');
fixtureRequest([],[],102);
Accounting::dailyCron();
verified(Db::name(Schema::name('installment'))->where('id',$secondPeriod['id'])->value('status')==='Pending'
    && Db::name(Schema::name())->where('id',$dailyReward['id'])->value('rule_snapshot')===$originalDailySnapshot
    && (int)Db::name(Schema::name())->where('id',$dailyReward['id'])->value('installment_enabled')===1,
    'uninstalled refund addon pauses existing daily rows without changing their original settlement');
$app->http->name('admin');
fixtureRequest([],[],0,1);
verified((new PluginModel())->install($refundArgs)['status']===200,
    'official refund addon reinstall restores the verified release dependency');
$app->http->name('home');
fixtureRequest([],[],102);
Accounting::dailyCron();
Accounting::dailyCron();
verified(Db::name(Schema::name('installment'))->where('id',$secondPeriod['id'])->value('status')==='Active'
    && Db::name(Schema::name('installment'))->where('recommend_id',$dailyReward['id'])->where('status','Active')->count()===2
    && Db::name(Schema::name())->where('id',$dailyReward['id'])->value('rule_snapshot')===$originalDailySnapshot,
    'reinstalled refund addon resumes the original daily schedule once without a replacement rule');
