<?php
// This file is part of Moodle - http://moodle.org/
defined('MOODLE_INTERNAL') || die();

/**
 * 対象者解決クラス
 *
 * 指定方法から、空レコード生成対象のユーザーIDリストを返す。
 *
 * 解決パターン：
 *   - all      : コース登録者全員
 *   - role     : ロール指定
 *   - cohort   : コーホート指定
 *   - profile  : プロファイルフィールド値で絞り込み
 *   - csv      : CSVアップロード（idnumber / username リスト）
 *   - group    : グループ指定
 *
 * コース外ユーザー（v0.2.0〜）
 *   cohort / profile / csv は、コース未登録のユーザーも候補に含めうる。
 *   resolve_detailed() で「登録者」「未登録者」に分けて返し、
 *   params['include_external'] が true のときだけ未登録者も生成対象にする。
 *   （評価票として使う場合、学生をコースに登録しないほうが安全なケースがあるため）
 */
class block_dbm_record_provisioner_target_resolver {

    /** @var string[] コース外ユーザーを候補に含めうるモード */
    const EXTERNAL_MODES = ['cohort', 'profile', 'csv'];

    /** @var int コースID */
    private $courseid;

    /** @var int[]|null コース登録者IDのキャッシュ */
    private $enrolledids = null;

    public function __construct(int $courseid) {
        $this->courseid = $courseid;
    }

    /**
     * 生成対象のユーザーIDリストを返す
     *
     * @param string $mode   解決パターン
     * @param array  $params モードごとのパラメータ
     *   - role    : ['roleid' => int]
     *   - cohort  : ['cohortid' => int]
     *   - profile : ['fieldid' => int, 'value' => string]
     *   - csv     : ['userids' => int[]]  ※呼び出し元でCSVパース済みのIDリストを渡す
     *   - group   : ['groupid' => int]
     *   共通      : ['include_external' => bool]  コース未登録者も対象にするか
     * @return int[] ユーザーIDの配列（重複なし）
     */
    public function resolve(string $mode, array $params = []): array {
        $detail = $this->resolve_detailed($mode, $params);
        if (!empty($params['include_external'])) {
            return array_values(array_unique(array_merge($detail['enrolled'], $detail['external'])));
        }
        return $detail['enrolled'];
    }

    /**
     * 候補者を「コース登録者」と「コース未登録者」に分けて返す（プレビューの内訳表示用）
     *
     * @return array ['enrolled' => int[], 'external' => int[]]
     */
    public function resolve_detailed(string $mode, array $params = []): array {
        $candidates = $this->get_candidates($mode, $params);
        $enrolled   = $this->get_enrolled_ids();

        $in  = array_values(array_intersect($candidates, $enrolled));
        $out = array_values(array_diff($candidates, $enrolled));

        return ['enrolled' => $in, 'external' => $out];
    }

    /**
     * モードに応じた候補者（コース登録の有無を問わない）
     */
    private function get_candidates(string $mode, array $params): array {
        switch ($mode) {
            case 'all':
                return $this->get_enrolled_ids();
            case 'role':
                return $this->candidates_role((int)($params['roleid'] ?? 0));
            case 'cohort':
                return $this->candidates_cohort((int)($params['cohortid'] ?? 0));
            case 'profile':
                return $this->candidates_profile((int)($params['fieldid'] ?? 0), (string)($params['value'] ?? ''));
            case 'csv':
                return array_values(array_unique(array_map('intval', $params['userids'] ?? [])));
            case 'group':
                return $this->candidates_group((int)($params['groupid'] ?? 0));
            default:
                return [];
        }
    }

    /**
     * コース登録者のIDリスト
     */
    private function get_enrolled_ids(): array {
        if ($this->enrolledids === null) {
            $context = context_course::instance($this->courseid);
            $users   = get_enrolled_users($context, '', 0, 'u.id');
            $this->enrolledids = array_map('intval', array_keys($users));
        }
        return $this->enrolledids;
    }

    // ----------------------------------------------------------------
    // ロール指定（コースコンテキストのロール割り当て＝登録者が前提）
    // ----------------------------------------------------------------
    private function candidates_role(int $roleid): array {
        global $DB;

        if ($roleid <= 0) {
            return [];
        }

        $context = context_course::instance($this->courseid);

        $sql = "SELECT DISTINCT u.id
                  FROM {user} u
                  JOIN {role_assignments} ra ON ra.userid = u.id
                  JOIN {user_enrolments} ue ON ue.userid = u.id
                  JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :courseid
                 WHERE ra.roleid  = :roleid
                   AND ra.contextid = :contextid
                   AND u.deleted = 0";

        $records = $DB->get_records_sql($sql, [
            'courseid'  => $this->courseid,
            'roleid'    => $roleid,
            'contextid' => $context->id,
        ]);

        return array_map('intval', array_keys($records));
    }

    // ----------------------------------------------------------------
    // コーホート指定（コース登録の有無を問わずメンバー全員）
    // ----------------------------------------------------------------
    private function candidates_cohort(int $cohortid): array {
        global $DB;

        if ($cohortid <= 0) {
            return [];
        }

        $sql = "SELECT DISTINCT cm.userid
                  FROM {cohort_members} cm
                  JOIN {user} u ON u.id = cm.userid AND u.deleted = 0
                 WHERE cm.cohortid = :cohortid";

        $records = $DB->get_records_sql($sql, ['cohortid' => $cohortid]);
        return array_map('intval', array_keys($records));
    }

    // ----------------------------------------------------------------
    // プロファイルフィールド値（コース登録の有無を問わない）
    // ----------------------------------------------------------------
    private function candidates_profile(int $fieldid, string $value): array {
        global $DB;

        if ($fieldid <= 0 || $value === '') {
            return [];
        }

        $sql = "SELECT DISTINCT d.userid
                  FROM {user_info_data} d
                  JOIN {user} u ON u.id = d.userid AND u.deleted = 0
                 WHERE d.fieldid = :fieldid
                   AND " . $DB->sql_compare_text('d.data', 255) . " = " . $DB->sql_compare_text(':value', 255);

        $records = $DB->get_records_sql($sql, ['fieldid' => $fieldid, 'value' => $value]);
        return array_map('intval', array_keys($records));
    }

    // ----------------------------------------------------------------
    // グループ指定
    // ----------------------------------------------------------------
    private function candidates_group(int $groupid): array {
        if ($groupid <= 0) {
            return [];
        }
        $members = groups_get_members($groupid, 'u.id');
        return array_map('intval', array_keys($members));
    }

    // ----------------------------------------------------------------
    // ユーティリティ：コースから選べるコーホート一覧（UI用）
    //
    // コースが属するカテゴリとその上位（システムを含む）にあるコーホートを返す。
    // Moodleコアの cohort_get_available_cohorts() を使うため、可視性の扱い
    // （非表示コーホートは moodle/cohort:view がある場合のみ）もコアと同じになる。
    // 各コーホートには memberscnt（全メンバー数）と enrolledcnt（コース登録者数）が付く。
    // ----------------------------------------------------------------
    public function get_course_cohorts(): array {
        global $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');

        $context = context_course::instance($this->courseid);

        // 第4引数 $limit のデフォルトは25件なので、0（無制限）を明示する
        return cohort_get_available_cohorts($context, COHORT_COUNT_ENROLLED_MEMBERS, 0, 0);
    }

    // ----------------------------------------------------------------
    // ユーティリティ：カスタムプロファイルフィールド一覧（UI用）
    // ----------------------------------------------------------------
    public function get_profile_fields(): array {
        global $DB;
        return $DB->get_records('user_info_field', null, 'name ASC', 'id, name, shortname');
    }

    // ----------------------------------------------------------------
    // ユーティリティ：コース内のグループ一覧（UI用）
    // ----------------------------------------------------------------
    public function get_course_groups(): array {
        return groups_get_all_groups($this->courseid);
    }

    // ----------------------------------------------------------------
    // ユーティリティ：コースで使われているロール一覧（UI用）
    // ----------------------------------------------------------------
    public function get_course_roles(): array {
        global $DB;

        $context = context_course::instance($this->courseid);

        $sql = "SELECT DISTINCT r.id, r.name, r.shortname, r.sortorder
                  FROM {role} r
                  JOIN {role_assignments} ra ON ra.roleid = r.id
                 WHERE ra.contextid = :contextid
                 ORDER BY r.sortorder ASC";

        $roles = $DB->get_records_sql($sql, ['contextid' => $context->id]);

        // ロール名はコンテキストで上書きされてる可能性があるのでrole_get_name()で取得
        foreach ($roles as $role) {
            $role->localname = role_get_name($role, $context);
        }

        return $roles;
    }
}
