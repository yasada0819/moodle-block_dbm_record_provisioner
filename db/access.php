<?php
// This file is part of Moodle - http://moodle.org/
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // 空レコード生成・削除を実行する権限
    'block/dbm_record_provisioner:provision' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes'   => [
            'editingteacher' => CAP_ALLOW,
            'manager'        => CAP_ALLOW,
        ],
    ],
    // コース未登録のユーザーも生成対象にする権限（v0.2.0〜）
    // コースと関係のないユーザーの氏名・学籍番号をコース内に書き込めるため、
    // デフォルトは manager のみ。教員に開放するかはサイトごとに判断する。
    'block/dbm_record_provisioner:provisionexternal' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // ブロックをコースに追加する権限
    'block/dbm_record_provisioner:addinstance' => [
        'captype'      => 'write',
        'contextlevel' => CONTEXT_BLOCK,
        'archetypes'   => [
            'editingteacher' => CAP_ALLOW,
            'manager'        => CAP_ALLOW,
        ],
    ],
];
