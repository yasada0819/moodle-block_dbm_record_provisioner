<?php
// This file is part of Moodle - http://moodle.org/
require_once('../../config.php');
require_once($CFG->dirroot . '/blocks/dbm_record_provisioner/classes/provisioner.php');
require_once($CFG->dirroot . '/blocks/dbm_record_provisioner/classes/target_resolver.php');

$courseid   = required_param('courseid',   PARAM_INT);
$instanceid = required_param('instanceid', PARAM_INT);
$step       = optional_param('step', 'select_db', PARAM_ALPHANUMEXT);

$course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
require_login($course);
// sesskey はPOST送信時のみチェック（GETアクセスでエラーにならないよう）
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
}

$context = context_course::instance($courseid);
require_capability('block/dbm_record_provisioner:provision', $context);

// ブロックインスタンスとconfigを取得
$instance = $DB->get_record('block_instances', ['id' => $instanceid], '*', MUST_EXIST);
$raw = base64_decode($instance->configdata ?? '');
$config = ($raw !== false && $raw !== '') ? @unserialize($raw) : false;
if (!is_object($config)) {
    $config = new stdClass();
}

$PAGE->set_url('/blocks/dbm_record_provisioner/provision.php', [
    'courseid'   => $courseid,
    'instanceid' => $instanceid,
    'step'       => $step,
]);
$PAGE->set_context($context);
$PAGE->set_course($course);
$PAGE->set_title(get_string('pluginname', 'block_dbm_record_provisioner'));
$PAGE->set_heading($course->fullname);

$resolver = new block_dbm_record_provisioner_target_resolver($courseid);

// ================================================================
// STEP: cancel - ウィザードを中断（セッションの途中データを消して戻る）
// 生成は最終ステップまで行わないので、DBへの書き込みはない。
// ブロック設定に保存済みのDB選択・マッピングはそのまま残す（次回の初期値になる）。
// ================================================================
if ($step === 'cancel') {
    require_sesskey();
    unset($SESSION->dbm_provisioner);
    redirect(new moodle_url('/course/view.php', ['id' => $courseid]));
}

// ================================================================
// STEP: select_db - DBモジュール選択
// ================================================================
if ($step === 'select_db') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $dataids = optional_param_array('dataids', [], PARAM_INT);
        $dataids = array_values(array_filter($dataids));

        if (empty($dataids)) {
            redirect(new moodle_url($PAGE->url, ['step' => 'select_db']),
                get_string('error_no_db_selected', 'block_dbm_record_provisioner'),
                null, \core\output\notification::NOTIFY_ERROR);
        }

        // 選択したDBIDをconfigに一時保存して次のステップへ
        $config->selected_dataids = implode(',', $dataids);
        dbm_record_provisioner_save_config($instance, $config);

        redirect(new moodle_url($PAGE->url, ['step' => 'select_map']));
    }

    // --- 表示 ---
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('step_select_db_heading', 'block_dbm_record_provisioner'));

    $databases = $DB->get_records('data', ['course' => $courseid], 'name ASC', 'id, name');
    if (empty($databases)) {
        echo $OUTPUT->notification(get_string('nodatabases', 'block_dbm_record_provisioner'));
        echo $OUTPUT->footer();
        exit;
    }

    $actionurl = new moodle_url($PAGE->url, ['step' => 'select_db']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $actionurl]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

    echo html_writer::tag('p', get_string('select_db_desc', 'block_dbm_record_provisioner'),
        ['class' => 'text-muted']);

    foreach ($databases as $db) {
        $checked = (!empty($config->selected_dataids) &&
            in_array($db->id, explode(',', $config->selected_dataids)));
        echo html_writer::div(
            html_writer::checkbox('dataids[]', $db->id, $checked, format_string($db->name),
                ['class' => 'mr-2']),
            'form-check mb-2'
        );
    }

    echo html_writer::start_div('mt-3');
    echo html_writer::empty_tag('input', [
        'type'  => 'submit',
        'value' => get_string('next_button', 'block_dbm_record_provisioner'),
        'class' => 'btn btn-primary mr-2',
    ]);
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'cancel', 'sesskey' => sesskey()]),
        get_string('cancel'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::end_div();
    echo html_writer::end_tag('form');
    echo $OUTPUT->footer();
    exit;
}

// ================================================================
// STEP: select_map - フィールドマッピング設定
// ================================================================
if ($step === 'select_map') {

    $dataids = array_map('intval', explode(',', $config->selected_dataids ?? ''));
    if (empty($dataids)) {
        redirect(new moodle_url($PAGE->url, ['step' => 'select_db']));
    }

    // フィールド構成の一致チェック（複数DB選択時）
    // ここで不一致なら select_db に戻してアラート
    if (!block_dbm_record_provisioner_provisioner::validate_field_consistency($dataids)) {
        // 選択をリセット
        $config->selected_dataids = '';
        dbm_record_provisioner_save_config($instance, $config);
        redirect(new moodle_url($PAGE->url, ['step' => 'select_db']),
            get_string('error_field_mismatch', 'block_dbm_record_provisioner'),
            null, \core\output\notification::NOTIFY_ERROR);
    }

    // 選択されたDBのフィールド一覧を最初のDBから取得（一致チェック済みなので代表でOK）
    // フォームは代表DBのフィールドIDで送信し、保存時にフィールド名キーへ変換する
    $first_dataid  = $dataids[0];
    $fields        = $DB->get_records('data_fields', ['dataid' => $first_dataid], 'name ASC');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $field_map      = optional_param_array('field_map',      [], PARAM_ALPHANUMEXT);
        $field_param    = optional_param_array('field_param',    [], PARAM_RAW);
        $field_grouping = optional_param_array('field_grouping', [], PARAM_INT);
        $field_csvcol   = optional_param_array('field_csvcol',   [], PARAM_TEXT);

        $mapping = [];
        foreach ($field_map as $fieldid => $source) {
            if (!isset($fields[(int)$fieldid])) {
                continue;
            }
            $mapping[$fields[(int)$fieldid]->name] = [
                'source'   => $source,
                'param'    => ($source === 'csv_col') ? trim($field_csvcol[$fieldid] ?? '')
                                                      : ($field_param[$fieldid] ?? null),
                'grouping' => $field_grouping[$fieldid] ?? 0,
            ];
        }
        $config->field_mapping = block_dbm_record_provisioner_provisioner::encode_mapping($mapping);
        dbm_record_provisioner_save_config($instance, $config);

        redirect(new moodle_url($PAGE->url, ['step' => 'target']));
    }

    // --- 表示 ---
    // 保存済みマッピングがあればそれを使う（フィールド名キー）。なければサイト管理のデフォルトを適用
    $saved_mapping = block_dbm_record_provisioner_provisioner::normalize_mapping(
        json_decode($config->field_mapping ?? '', true));
    if (empty($saved_mapping)) {
        // サイト管理のデフォルトマッピングをフィールド名で照合
        $default_name_to_source = [];
        for ($i = 1; $i <= 5; $i++) {
            $name   = get_config('block_dbm_record_provisioner', "mapping_name_{$i}");
            $source = get_config('block_dbm_record_provisioner', "mapping_source_{$i}");
            if (!empty($name) && !empty($source)) {
                $default_name_to_source[$name] = $source;
            }
        }

        $saved_mapping = [];
        foreach ($fields as $field) {
            $matched_source = $default_name_to_source[$field->name] ?? 'blank';
            $saved_mapping[$field->name] = [
                'source'   => $matched_source,
                'param'    => $matched_source === 'profile' ? 'idnumber' : null,
                'grouping' => 0,
            ];
        }
    }

    // 選択中のDB名一覧（確認表示用）
    $db_names = [];
    foreach ($dataids as $did) {
        $db = $DB->get_record('data', ['id' => $did], 'name');
        if ($db) $db_names[] = format_string($db->name);
    }

    // ソースの選択肢（idnumberはprofileに統合）
    $source_options = [
        'blank'    => get_string('source_blank',    'block_dbm_record_provisioner'),
        'fullname' => get_string('source_fullname',  'block_dbm_record_provisioner'),
        'profile'  => get_string('source_profile',   'block_dbm_record_provisioner'),
        'group'    => get_string('source_group',     'block_dbm_record_provisioner'),
        'csv_col'  => get_string('source_csv_col',   'block_dbm_record_provisioner'),
    ];

    $profile_fields = $resolver->get_profile_fields();
    $course_groupings = groups_get_all_groupings($courseid);

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('step_select_map_heading', 'block_dbm_record_provisioner'));

    // 選択中DBの確認バナー
    echo html_writer::tag('div',
        get_string('selected_databases', 'block_dbm_record_provisioner')
        . ' ' . html_writer::tag('strong', implode('、', $db_names)),
        ['class' => 'alert alert-info']
    );

    $actionurl = new moodle_url($PAGE->url, ['step' => 'select_map']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $actionurl]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

    echo html_writer::tag('p', get_string('field_mapping_desc', 'block_dbm_record_provisioner'),
        ['class' => 'text-muted']);

    $table       = new html_table();
    $table->head = [
        get_string('db_field_name',   'block_dbm_record_provisioner'),
        get_string('mapping_source',  'block_dbm_record_provisioner'),
        get_string('mapping_param',   'block_dbm_record_provisioner'),
    ];
    $table->data = [];

    foreach ($fields as $field) {
        $current_source = $saved_mapping[$field->name]['source'] ?? 'blank';
        $current_param  = $saved_mapping[$field->name]['param']  ?? 0;

        // ソース選択ドロップダウン（JS連動のためdata属性にfield_idを持たせる）
        $source_select = html_writer::select(
            $source_options,
            "field_map[{$field->id}]",
            $current_source,
            false,
            [
                'class'           => 'custom-select custom-select-sm dbm-source-select',
                'data-fieldid'    => $field->id,
                'onchange'        => 'dbmUpdateParam(this)',
            ]
        );

        // profile用ドロップダウン（source=profileのときだけ表示）
        // サイト管理で有効化されたmdl_userフィールドを先頭に追加
        $enabled_user_fields = get_config('block_dbm_record_provisioner', 'enabled_user_fields');
        $enabled_user_fields = $enabled_user_fields ? explode(',', $enabled_user_fields) : ['idnumber'];
        // mdl_user フィールドのラベル（Moodleコア言語パックから引く。provisioner に集約）
        $user_field_labels = block_dbm_record_provisioner_provisioner::get_user_field_labels();
        $profile_options = [];
        foreach ($enabled_user_fields as $uf) {
            $uf = trim($uf);
            if (isset($user_field_labels[$uf])) {
                $profile_options[$uf] = $user_field_labels[$uf];
            }
        }
        foreach ($profile_fields as $pf) {
            $profile_options[$pf->id] = format_string($pf->name);
        }
        $profile_select = html_writer::tag('div',
            html_writer::select(
                $profile_options,
                "field_param[{$field->id}]",
                ($current_source === 'profile') ? $current_param : 'idnumber',
                ['' => get_string('select_profile_field', 'block_dbm_record_provisioner')],
                ['class' => 'custom-select custom-select-sm']
            ),
            [
                'class' => 'dbm-param-profile' . ($current_source === 'profile' ? '' : ' d-none'),
                'id'    => "param_profile_{$field->id}",
            ]
        );

        // group用グルーピング選択ドロップダウン（source=groupのときだけ表示）
        $grouping_options = [0 => get_string('no_grouping', 'block_dbm_record_provisioner')];
        foreach ($course_groupings as $g) {
            $grouping_options[$g->id] = format_string($g->name);
        }
        $group_select = html_writer::tag('div',
            html_writer::select(
                $grouping_options,
                "field_grouping[{$field->id}]",
                ($current_source === 'group') ? ($saved_mapping[$field->name]['grouping'] ?? 0) : 0,
                false,
                ['class' => 'custom-select custom-select-sm']
            ),
            [
                'class' => 'dbm-param-group' . ($current_source === 'group' ? '' : ' d-none'),
                'id'    => "param_group_{$field->id}",
            ]
        );

        // csv_col用：列名の入力欄（source=csv_colのときだけ表示）
        $csv_input = html_writer::tag('div',
            html_writer::empty_tag('input', [
                'type'        => 'text',
                'name'        => "field_csvcol[{$field->id}]",
                'value'       => ($current_source === 'csv_col') ? (string)$current_param : '',
                'placeholder' => get_string('csv_col_placeholder', 'block_dbm_record_provisioner'),
                'class'       => 'form-control form-control-sm',
            ]),
            [
                'class' => 'dbm-param-csv' . ($current_source === 'csv_col' ? '' : ' d-none'),
                'id'    => "param_csv_{$field->id}",
            ]
        );

        // パラメータ不要のときのダッシュ
        $no_param = html_writer::tag('div', '—',
            [
                'class' => 'text-muted' . (!in_array($current_source, ['profile', 'group', 'csv_col']) ? '' : ' d-none'),
                'id'    => "param_none_{$field->id}",
            ]
        );

        $table->data[] = [
            format_string($field->name) . html_writer::tag('small', ' (' . $field->type . ')', ['class' => 'text-muted']),
            $source_select,
            $no_param . $profile_select . $group_select . $csv_input,
        ];
    }
    echo html_writer::table($table);

    // JS：ソース選択に連動してパラメータ欄を切り替える
    $js = <<<JS
function dbmUpdateParam(select) {
    var fieldId = select.getAttribute('data-fieldid');
    var source  = select.value;

    var noneEl    = document.getElementById('param_none_'    + fieldId);
    var profileEl = document.getElementById('param_profile_' + fieldId);
    var groupEl   = document.getElementById('param_group_'   + fieldId);
    var csvEl     = document.getElementById('param_csv_'     + fieldId);

    if (noneEl)    noneEl.classList.toggle('d-none',    source === 'profile' || source === 'group' || source === 'csv_col');
    if (profileEl) profileEl.classList.toggle('d-none', source !== 'profile');
    if (groupEl)   groupEl.classList.toggle('d-none',   source !== 'group');
    if (csvEl)     csvEl.classList.toggle('d-none',     source !== 'csv_col');
}
JS;
    echo html_writer::tag('script', $js);

    echo html_writer::start_div('mt-3');
    echo html_writer::empty_tag('input', [
        'type'  => 'submit',
        'value' => get_string('next_button', 'block_dbm_record_provisioner'),
        'class' => 'btn btn-primary mr-2',
    ]);
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'select_db']),
        get_string('back_button', 'block_dbm_record_provisioner'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'cancel', 'sesskey' => sesskey()]),
        get_string('cancel'),
        ['class' => 'btn btn-outline-secondary ml-2']
    );
    echo html_writer::end_div();
    echo html_writer::end_tag('form');
    echo $OUTPUT->footer();
    exit;
}

// ================================================================
// STEP: target - 対象者指定
// ================================================================
if ($step === 'target') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $mode = required_param('target_mode', PARAM_ALPHA);

        $params = [];
        switch ($mode) {
            case 'role':
                $params['roleid'] = required_param('roleid', PARAM_INT);
                break;
            case 'cohort':
                $params['cohortid'] = required_param('cohortid', PARAM_INT);
                break;
            case 'profile':
                $params['fieldid'] = required_param('profile_fieldid', PARAM_INT);
                $params['value']   = required_param('profile_value',   PARAM_TEXT);
                break;
            case 'csv':
                // CSVアップロード処理
                $csv_field   = optional_param('csv_field', 'idnumber', PARAM_ALPHA);
                $csv_content = dbm_record_provisioner_parse_csv_upload($csv_field);
                $params['userids']    = $csv_content['userids'];
                $params['not_found']  = $csv_content['not_found'];
                $params['duplicates'] = $csv_content['duplicates'];
                break;
            case 'group':
                $params['groupid'] = required_param('groupid', PARAM_INT);
                break;
            // 'all' はparams不要
        }

        // コース外ユーザーを含めるか（権限がある場合のみ有効）
        $params['include_external'] = in_array($mode, block_dbm_record_provisioner_target_resolver::EXTERNAL_MODES, true)
            && optional_param('include_external', 0, PARAM_BOOL)
            && has_capability('block/dbm_record_provisioner:provisionexternal', $context);

        // セッションに対象者情報を保存して次へ
        $SESSION->dbm_provisioner = [
            'target_mode'    => $mode,
            'target_params'  => $params,
            'duplicate'      => optional_param('duplicate', 'skip', PARAM_ALPHA) === 'add' ? 'add' : 'skip',
            'csv_not_found'  => $params['not_found'] ?? [],
            'csv_duplicates' => $params['duplicates'] ?? [],
            'csv_columns'    => $csv_content['columns'] ?? [],
            'csv_values'     => $csv_content['values']  ?? [],
        ];

        redirect(new moodle_url($PAGE->url, ['step' => 'preview']));
    }

    // --- 表示 ---
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('step_target_heading', 'block_dbm_record_provisioner'));

    $actionurl = new moodle_url($PAGE->url, ['step' => 'target']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $actionurl,
        'enctype' => 'multipart/form-data']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

    // 対象者モード選択（ラジオボタン）
    $modes = ['all', 'role', 'cohort', 'profile', 'csv', 'group'];
    foreach ($modes as $mode) {
        echo html_writer::start_div('card mb-2');
        echo html_writer::start_div('card-body py-2');
        echo html_writer::tag('div',
            html_writer::empty_tag('input', [
                'type'  => 'radio',
                'name'  => 'target_mode',
                'value' => $mode,
                'id'    => 'mode_' . $mode,
                'class' => 'mr-2',
            ]) .
            html_writer::tag('label',
                get_string('target_mode_' . $mode, 'block_dbm_record_provisioner',
                    ($mode === 'csv') ? get_string('idnumber') : null),
                ['for' => 'mode_' . $mode, 'class' => 'mb-0 font-weight-bold']
            ),
            ['class' => 'form-check']
        );

        // モードごとの追加入力
        echo html_writer::start_div('mt-2 ml-4 mode-options', ['id' => 'options_' . $mode]);
        switch ($mode) {
            case 'role':
                $roles   = $resolver->get_course_roles();
                $roptions = [0 => get_string('select_role', 'block_dbm_record_provisioner')];
                foreach ($roles as $r) {
                    $roptions[$r->id] = format_string($r->localname);
                }
                echo html_writer::select($roptions, 'roleid', 0, false,
                    ['class' => 'custom-select custom-select-sm w-auto']);
                break;

            case 'cohort':
                $cohorts = $resolver->get_course_cohorts();
                $options = [0 => get_string('select_cohort', 'block_dbm_record_provisioner')];
                foreach ($cohorts as $c) {
                    $options[$c->id] = get_string('cohort_option_label', 'block_dbm_record_provisioner', [
                        'name'     => format_string($c->name),
                        'enrolled' => (int)($c->enrolledcnt ?? 0),
                        'members'  => (int)($c->memberscnt ?? 0),
                    ]);
                }
                echo html_writer::select($options, 'cohortid', 0, false,
                    ['class' => 'custom-select custom-select-sm w-auto']);
                break;

            case 'profile':
                $pfields  = $resolver->get_profile_fields();
                $poptions = [0 => get_string('select_profile_field', 'block_dbm_record_provisioner')];
                foreach ($pfields as $pf) {
                    $poptions[$pf->id] = format_string($pf->name);
                }
                echo html_writer::select($poptions, 'profile_fieldid', 0, false,
                    ['class' => 'custom-select custom-select-sm w-auto mr-2']);
                echo html_writer::empty_tag('input', [
                    'type'        => 'text',
                    'name'        => 'profile_value',
                    'placeholder' => get_string('profile_value_placeholder', 'block_dbm_record_provisioner'),
                    'class'       => 'form-control form-control-sm w-auto d-inline-block',
                ]);
                break;

            case 'csv':
                // idnumber / username 選択
                echo html_writer::tag('div',
                    html_writer::tag('div',
                        html_writer::empty_tag('input', [
                            'type'    => 'radio',
                            'name'    => 'csv_field',
                            'value'   => 'idnumber',
                            'id'      => 'csv_field_idnumber',
                            'class'   => 'mr-1',
                            'checked' => 'checked',
                        ]) .
                        html_writer::tag('label',
                            get_string('idnumber'),
                            ['for' => 'csv_field_idnumber', 'class' => 'mr-3 mb-0']
                        ) .
                        html_writer::empty_tag('input', [
                            'type'  => 'radio',
                            'name'  => 'csv_field',
                            'value' => 'username',
                            'id'    => 'csv_field_username',
                            'class' => 'mr-1',
                        ]) .
                        html_writer::tag('label',
                            get_string('username'),
                            ['for' => 'csv_field_username', 'class' => 'mb-0']
                        ),
                        ['class' => 'form-check form-check-inline mb-1']
                    ),
                    ['class' => 'mb-1']
                );
                echo html_writer::tag('p',
                    get_string('csv_upload_desc', 'block_dbm_record_provisioner',
                        get_string('idnumber') . ' / ' . get_string('username')),
                    ['class' => 'small text-muted mb-1']);
                echo html_writer::empty_tag('input', [
                    'type'   => 'file',
                    'name'   => 'csvfile',
                    'class'  => 'form-control-file',
                    'accept' => '.csv',
                ]);
                break;

            case 'group':
                $groups  = $resolver->get_course_groups();
                $goptions = [0 => get_string('select_group', 'block_dbm_record_provisioner')];
                foreach ($groups as $g) {
                    $goptions[$g->id] = format_string($g->name);
                }
                echo html_writer::select($goptions, 'groupid', 0, false,
                    ['class' => 'custom-select custom-select-sm w-auto']);
                break;
        }
        echo html_writer::end_div(); // mode-options
        echo html_writer::end_div(); // card-body
        echo html_writer::end_div(); // card
    }

    // コース外ユーザーを含めるオプション（権限がある場合のみ表示）
    if (has_capability('block/dbm_record_provisioner:provisionexternal', $context)) {
        echo $OUTPUT->heading(get_string('include_external_heading', 'block_dbm_record_provisioner'), 4);
        echo html_writer::tag('div',
            html_writer::empty_tag('input', [
                'type'  => 'checkbox',
                'name'  => 'include_external',
                'value' => 1,
                'id'    => 'include_external',
                'class' => 'mr-2',
            ]) .
            html_writer::tag('label', get_string('include_external', 'block_dbm_record_provisioner'),
                ['for' => 'include_external']),
            ['class' => 'form-check mb-1']
        );
        echo html_writer::tag('p', get_string('include_external_desc', 'block_dbm_record_provisioner'),
            ['class' => 'small text-muted ml-4 mb-3']);
    }

    // 重複時の動作選択
    echo $OUTPUT->heading(get_string('duplicate_handling', 'block_dbm_record_provisioner'), 4);
    $dup_options = [
        'skip' => get_string('duplicate_skip', 'block_dbm_record_provisioner'),
        'add'  => get_string('duplicate_add',  'block_dbm_record_provisioner'),
    ];
    foreach ($dup_options as $val => $label) {
        echo html_writer::tag('div',
            html_writer::empty_tag('input', [
                'type'    => 'radio',
                'name'    => 'duplicate',
                'value'   => $val,
                'id'      => 'dup_' . $val,
                'class'   => 'mr-2',
                'checked' => ($val === 'skip') ? 'checked' : null,
            ]) .
            html_writer::tag('label', $label, ['for' => 'dup_' . $val]),
            ['class' => 'form-check mb-1']
        );
    }

    // ボタン
    echo html_writer::start_div('mt-3');
    echo html_writer::empty_tag('input', [
        'type'  => 'submit',
        'value' => get_string('preview_button', 'block_dbm_record_provisioner'),
        'class' => 'btn btn-primary mr-2',
    ]);
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'select_map']),
        get_string('back_button', 'block_dbm_record_provisioner'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'cancel', 'sesskey' => sesskey()]),
        get_string('cancel'),
        ['class' => 'btn btn-outline-secondary ml-2']
    );
    echo html_writer::end_div();
    echo html_writer::end_tag('form');
    echo $OUTPUT->footer();
    exit;
}

// ================================================================
// STEP: preview - 生成件数確認
// ================================================================
if ($step === 'preview') {

    $session_data = $SESSION->dbm_provisioner ?? null;
    if (!$session_data) {
        redirect(new moodle_url($PAGE->url, ['step' => 'target']));
    }

    $target_mode   = $session_data['target_mode'];
    $target_params = $session_data['target_params'];
    // 権限が外れていた場合に備えて再確認
    if (!has_capability('block/dbm_record_provisioner:provisionexternal', $context)) {
        $target_params['include_external'] = false;
    }
    $duplicate     = $session_data['duplicate'] ?? 'skip';

    // 対象ユーザー解決
    $userids = $resolver->resolve($target_mode, $target_params);

    $dataids = array_map('intval', explode(',', $config->selected_dataids ?? ''));
    $mapping = json_decode($config->field_mapping ?? '', true) ?: [];

    $provisioner = new block_dbm_record_provisioner_provisioner(
        $dataids, $mapping, $courseid, $USER->id
    );
    $preview = $provisioner->preview($userids, $duplicate);

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('step_preview_heading', 'block_dbm_record_provisioner'));

    // 件数サマリー
    echo html_writer::start_div('alert alert-info');
    echo html_writer::tag('p', get_string('preview_will_insert', 'block_dbm_record_provisioner',
        $preview['will_insert']));
    if ($preview['will_skip'] > 0) {
        echo html_writer::tag('p', get_string('preview_will_skip', 'block_dbm_record_provisioner',
            $preview['will_skip']));
    }
    // DB別明細
    if (count($dataids) > 1 && !empty($preview['per_db'])) {
        $table = new html_table();
        $table->head = [
            get_string('database', 'data'),
            get_string('preview_will_insert', 'block_dbm_record_provisioner', ''),
            get_string('preview_will_skip',   'block_dbm_record_provisioner', ''),
        ];
        $table->data = [];
        foreach ($preview['per_db'] as $did => $counts) {
            $db = $DB->get_record('data', ['id' => $did], 'name');
            $table->data[] = [
                $db ? format_string($db->name) : "ID:{$did}",
                $counts['will_insert'],
                $counts['will_skip'],
            ];
        }
        echo html_writer::table($table);
    }
    echo html_writer::end_div();

    // 対象者の内訳（登録者／未登録者／CSVで特定できなかったID）
    $detail           = $resolver->resolve_detailed($target_mode, $target_params);
    $include_external = !empty($target_params['include_external']);
    $csv_not_found    = $session_data['csv_not_found']  ?? [];
    $csv_duplicates   = $session_data['csv_duplicates'] ?? [];
    echo dbm_record_provisioner_render_breakdown($detail, $include_external, $csv_not_found, $csv_duplicates);

    // ソース「CSV列」のフィールドの確認
    $csv_map = block_dbm_record_provisioner_provisioner::get_csv_columns_in_mapping(
        block_dbm_record_provisioner_provisioner::normalize_mapping($mapping));
    if (!empty($csv_map)) {
        if ($target_mode !== 'csv') {
            // 対象者指定がCSVでなければ値の出どころがない
            echo $OUTPUT->notification(get_string('csv_col_no_csv', 'block_dbm_record_provisioner',
                implode('、', array_map('s', array_keys($csv_map)))), \core\output\notification::NOTIFY_WARNING);
        } else {
            $csv_columns = $session_data['csv_columns'] ?? [];
            $missing = [];
            foreach ($csv_map as $fieldname => $column) {
                if ($column === '' || !in_array($column, $csv_columns, true)) {
                    $missing[] = s($fieldname) . ' ← ' . ($column === '' ? '—' : s($column));
                }
            }
            if (!empty($missing)) {
                echo $OUTPUT->notification(get_string('csv_col_missing', 'block_dbm_record_provisioner', (object)[
                    'fields'  => implode('、', $missing),
                    'columns' => empty($csv_columns) ? '—' : implode('、', array_map('s', $csv_columns)),
                ]), \core\output\notification::NOTIFY_WARNING);
            }
        }
    }

    // 実行フォーム
    $actionurl = new moodle_url($PAGE->url, ['step' => 'execute']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $actionurl]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey',   'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'duplicate', 'value' => $duplicate]);

    echo html_writer::start_div('mt-3');
    echo html_writer::empty_tag('input', [
        'type'  => 'submit',
        'value' => get_string('execute_button', 'block_dbm_record_provisioner'),
        'class' => 'btn btn-primary mr-2',
    ]);
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'target']),
        get_string('back_button', 'block_dbm_record_provisioner'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::link(
        new moodle_url($PAGE->url, ['step' => 'cancel', 'sesskey' => sesskey()]),
        get_string('cancel'),
        ['class' => 'btn btn-outline-secondary ml-2']
    );
    echo html_writer::end_div();
    echo html_writer::end_tag('form');
    echo $OUTPUT->footer();
    exit;
}

// ================================================================
// STEP: execute - 実行
// ================================================================
if ($step === 'execute') {

    $session_data = $SESSION->dbm_provisioner ?? null;
    if (!$session_data) {
        redirect(new moodle_url($PAGE->url, ['step' => 'target']));
    }

    $duplicate     = optional_param('duplicate', 'skip', PARAM_ALPHA);
    $target_mode   = $session_data['target_mode'];
    $target_params = $session_data['target_params'];
    // 権限が外れていた場合に備えて再確認
    if (!has_capability('block/dbm_record_provisioner:provisionexternal', $context)) {
        $target_params['include_external'] = false;
    }

    $userids = $resolver->resolve($target_mode, $target_params);
    $dataids = array_map('intval', explode(',', $config->selected_dataids ?? ''));
    $mapping = json_decode($config->field_mapping ?? '', true) ?: [];

    $provisioner = new block_dbm_record_provisioner_provisioner(
        $dataids, $mapping, $courseid, $USER->id
    );

    $provisioner->set_csv_values($session_data['csv_values'] ?? []);
    $result = $provisioner->provision($userids, $duplicate);

    // configdataに直近バッチのrecord_id範囲を保存
    $config->last_provisioned_from = $result['min_record_id'];
    $config->last_provisioned_to   = $result['max_record_id'];
    dbm_record_provisioner_save_config($instance, $config);

    // セッションクリア
    unset($SESSION->dbm_provisioner);

    // --- 完了画面 ---
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('step_complete_heading', 'block_dbm_record_provisioner'));

    echo html_writer::start_div('alert alert-success');
    echo html_writer::tag('p', get_string('result_inserted', 'block_dbm_record_provisioner',
        $result['inserted']));
    if ($result['skipped'] > 0) {
        echo html_writer::tag('p', get_string('result_skipped', 'block_dbm_record_provisioner',
            $result['skipped']));
    }
    // DB別明細
    if (count($dataids) > 1 && !empty($result['per_db'])) {
        $table = new html_table();
        $table->head = [
            get_string('database', 'data'),
            get_string('result_inserted', 'block_dbm_record_provisioner', ''),
            get_string('result_skipped',  'block_dbm_record_provisioner', ''),
        ];
        $table->data = [];
        foreach ($result['per_db'] as $did => $counts) {
            $db = $DB->get_record('data', ['id' => $did], 'name');
            $table->data[] = [
                $db ? format_string($db->name) : "ID:{$did}",
                $counts['inserted'],
                $counts['skipped'],
            ];
        }
        echo html_writer::table($table);
    }
    echo html_writer::end_div();

    // グループ割り当てへのボタン（block_data_groupassign が存在する場合のみ表示）
    $groupassign_exists = $DB->record_exists('block_instances', ['blockname' => 'data_groupassign',
        'parentcontextid' => $context->id]);

    echo html_writer::start_div('mt-3');
    if ($groupassign_exists && !empty($dataids)) {
        $groupassign_url = new moodle_url('/blocks/data_groupassign/assign_groups.php', [
            'courseid' => $courseid,
            'dataid'   => $dataids[0],
        ]);
        echo html_writer::link(
            $groupassign_url,
            get_string('goto_groupassign', 'block_dbm_record_provisioner'),
            ['class' => 'btn btn-success mr-2']
        );
    }
    echo html_writer::link(
        new moodle_url('/course/view.php', ['id' => $courseid]),
        get_string('backtocourse', 'block_dbm_record_provisioner'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::end_div();

    echo $OUTPUT->footer();
    exit;
}

// ================================================================
// ユーティリティ関数
// ================================================================

/**
 * configdataをブロックインスタンスに保存する
 */
function dbm_record_provisioner_save_config(stdClass $instance, stdClass $config): void {
    global $DB;
    $instance->configdata = base64_encode(serialize($config));
    $DB->update_record('block_instances', $instance);
}

/**
 * アップロードされた対象者CSVを読み込む
 * 形式・文字コードの扱いは block_dbm_record_provisioner_csv_parser を参照
 *
 * @param string $csv_field 'idnumber' または 'username'
 * @return array csv_parser::parse() の戻り値
 */
function dbm_record_provisioner_parse_csv_upload(string $csv_field = 'idnumber'): array {
    $file = $_FILES['csvfile'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return ['userids' => [], 'not_found' => [], 'duplicates' => [], 'columns' => [], 'values' => []];
    }
    return block_dbm_record_provisioner_csv_parser::parse(file_get_contents($file['tmp_name']), $csv_field);
}

/**
 * プレビュー用：対象者の内訳を表示するHTMLを返す
 *
 * @param array    $detail           target_resolver::resolve_detailed() の戻り値
 * @param bool     $include_external コース未登録者も生成対象にするか
 * @param string[] $not_found        CSVでMoodleユーザーが見つからなかったID
 * @param string[] $duplicates       CSVで複数ユーザーに一致したID
 */
function dbm_record_provisioner_render_breakdown(array $detail, bool $include_external,
        array $not_found, array $duplicates): string {
    $c = 'block_dbm_record_provisioner';
    $excluded = html_writer::tag('span', get_string('breakdown_exclude', $c), ['class' => 'text-danger']);
    $rows = [];

    $rows[] = [
        get_string('breakdown_enrolled', $c),
        count($detail['enrolled']),
        get_string('breakdown_generate', $c),
        dbm_record_provisioner_render_userlist($detail['enrolled']),
    ];
    if (!empty($detail['external'])) {
        $rows[] = [
            get_string('breakdown_external', $c),
            count($detail['external']),
            $include_external ? get_string('breakdown_generate', $c) : $excluded,
            dbm_record_provisioner_render_userlist($detail['external']),
        ];
    }
    if (!empty($not_found)) {
        $rows[] = [
            get_string('breakdown_not_found', $c),
            count($not_found),
            $excluded,
            dbm_record_provisioner_render_valuelist($not_found),
        ];
    }
    if (!empty($duplicates)) {
        $rows[] = [
            get_string('breakdown_duplicate', $c),
            count($duplicates),
            $excluded,
            dbm_record_provisioner_render_valuelist($duplicates),
        ];
    }

    $table = new html_table();
    $table->head = [
        get_string('breakdown_category', $c),
        get_string('breakdown_count', $c),
        get_string('breakdown_action', $c),
        get_string('breakdown_list', $c),
    ];
    $table->data = $rows;
    $table->attributes['class'] = 'generaltable table-sm';

    $html  = html_writer::tag('h4', get_string('breakdown_heading', $c));
    $html .= html_writer::table($table);

    if (!empty($detail['external']) && !$include_external) {
        $html .= html_writer::div(get_string('breakdown_external_hint', $c), 'alert alert-warning small');
    }
    return $html;
}

/**
 * ユーザーIDの一覧を <details> で折りたたんで表示（学籍番号・氏名）
 */
function dbm_record_provisioner_render_userlist(array $userids, int $max = 300): string {
    global $DB;

    if (empty($userids)) {
        return '—';
    }
    $ids    = array_slice($userids, 0, $max);
    $fields = 'id, idnumber, ' . implode(', ', \core_user\fields::get_name_fields());
    $users  = $DB->get_records_list('user', 'id', $ids, 'idnumber ASC', $fields);

    $items = '';
    foreach ($users as $u) {
        $items .= html_writer::tag('li', s($u->idnumber) . ' ' . fullname($u), ['class' => 'small']);
    }
    if (count($userids) > $max) {
        $items .= html_writer::tag('li', get_string('breakdown_more', 'block_dbm_record_provisioner',
            count($userids) - $max), ['class' => 'small text-muted']);
    }
    return html_writer::tag('details',
        html_writer::tag('summary', get_string('breakdown_show', 'block_dbm_record_provisioner')) .
        html_writer::tag('ul', $items, ['class' => 'mb-0']));
}

/**
 * 文字列（CSVのID）の一覧を <details> で折りたたんで表示
 */
function dbm_record_provisioner_render_valuelist(array $values): string {
    $items = implode('', array_map(fn($v) => html_writer::tag('li', s($v), ['class' => 'small']), $values));
    return html_writer::tag('details',
        html_writer::tag('summary', get_string('breakdown_show', 'block_dbm_record_provisioner')) .
        html_writer::tag('ul', $items, ['class' => 'mb-0']));
}
