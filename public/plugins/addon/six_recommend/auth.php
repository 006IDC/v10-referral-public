<?php

return [[
    'title'=>'auth_six_recommend', 'url'=>'', 'description'=>'推介计划', 'parent'=>'',
    'child'=>[
        [
            'title'=>'auth_six_recommend_view', 'url'=>'index', 'description'=>'查看推介与佣金',
            'auth_rule'=>['addon\\six_recommend\\controller\\AdminController::overview'],
        ],
        [
            'title'=>'auth_six_recommend_edit', 'url'=>'', 'description'=>'编辑商品返佣规则',
            'auth_rule'=>[
                'addon\\six_recommend\\controller\\AdminController::saveRule',
                'addon\\six_recommend\\controller\\AdminController::saveConfirmation',
            ],
        ],
    ],
]];
