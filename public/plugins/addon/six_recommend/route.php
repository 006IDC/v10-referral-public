<?php

use addon\six_recommend\controller\AdminController;
use addon\six_recommend\controller\clientarea\ReferralController;
use app\http\middleware\{Check,CheckAdmin,CheckHome,ParamFilter,RejectRepeatRequest};
use think\facade\Route;

$register = static function ($method,$path,$name,$class,$action) {
    return Route::{$method}($path,'\\'.$class.'@'.$action)->append([
        '_plugin'=>'six_recommend', '_controller'=>$name, '_action'=>$action,
    ]);
};

$register('get','referral-invite/:code','referral',ReferralController::class,'invite')->middleware(Check::class);

Route::group('console/v1',static function () use ($register) {
    $register('get','referral-program','referral',ReferralController::class,'overview');
    $register('post','referral-program/join','referral',ReferralController::class,'join');
    $register('post','referral-program/credit','referral',ReferralController::class,'transfer');
})->middleware([ParamFilter::class,CheckHome::class,RejectRepeatRequest::class]);

Route::group(DIR_ADMIN.'/v1',static function () use ($register) {
    $register('get','referral-program','admin',AdminController::class,'overview');
    $register('post','referral-program/rule','admin',AdminController::class,'saveRule');
    $register('post','referral-program/confirmation','admin',AdminController::class,'saveConfirmation');
    $register('post','referral-program/supplement','admin',AdminController::class,'supplement');
})->middleware([ParamFilter::class,CheckAdmin::class]);

return 1;
