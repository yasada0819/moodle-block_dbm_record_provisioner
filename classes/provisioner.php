<?php
// This file is part of Moodle - http://moodle.org/
defined('MOODLE_INTERNAL') || die();

/**
 * 空レコード生成クラス
 *
 * mdl_data_records + mdl_data_content に空レコードを一括INSERT する。
 * 上書きは絶対なし。重複時は「新規追加」か「スキップ」を選択できる。
 *
 * 生成したバッチの record_id 範囲は呼び出し元（provision.php）が
 * configdata に保存する。
 *
 * マッピング形式（v0.1.15〜）
 *   フィールドID ではなく「フィールド名」をキーにする。
 *   複数DBに同時生成するとき、DBごとにフィールドIDが異なるため。
 *   保存形式: {"version":2,"byname":{"氏名":{"source":"fullname",...}, ...}}
 *   旧形式（フィールドIDキー）は normalize_mapping() で読み込み時に変換する。
 */
class block_dbm_record_provisioner_provisioner {

    /** @var int マッピング保存形式のバージョン */
    const MAPPING_VERSION = 2;

    /** @var string[] source=profile で直接参照してよい mdl_user の列 */
    const USER_FIELDS = ['idnumber', 'username', 'email', 'department', 'institution', 'city', 'country', 'phone1', 'phone2'];

    /** @var string 「メールアドレスの@より前」を表す仮想フィールド名 */
    const EMAIL_LOCAL = 'email_local';

    /**
     * source=profile で選べる mdl_user フィールドの表示ラベル
     * （サイト管理の設定画面とマッピング画面で共通に使う）
     *
     * @return array フィールド名 => ラベル
     */
    public static function get_user_field_labels(): array {
        return [
            'idnumber'        => 'idnumber（' . get_string('idnumber') . '）',
            'username'        => 'username（' . get_string('username') . '）',
            'email'           => 'email（' . get_string('email') . '）',
            self::EMAIL_LOCAL => get_string('source_email_local', 'block_dbm_record_provisioner'),
            'department'      => 'department（' . get_string('department') . '）',
            'institution'     => 'institution（' . get_string('institution') . '）',
            'city'            => 'city（' . get_string('city') . '）',
            'country'         => 'country（' . get_string('country') . '）',
            'phone1'          => 'phone1（' . get_string('phone1') . '）',
            'phone2'          => 'phone2（' . get_string('phone2') . '）',
        ];
    }

    /** @var int[] 対象DBモジュールIDの配列 */
    private $dataids;

    /** @var array フィールド名キーのマッピング設定
     *  [ 'フィールド名' => ['source' => 'fullname'|'profile'|'group'|'csv_col'|'blank',
     *                      'param' => mixed, 'grouping' => int] ]
     */
    private $mapping;

    /** @var int コースID（参考値。グループ解決にはDBごとのコースIDを使う） */
    private $courseid;

    /** @var int 操作ユーザーID */
    private $operatorid;

    /** @var array dataid => courseid のキャッシュ */
    private $dbcourses = [];

    /** @var array CSV列の値 [userid => [列名 => 値]]（csv_parser::parse() の values） */
    private $csvvalues = [];

    public function __construct(array $dataids, array $mapping, int $courseid, int $operatorid) {
        $this->dataids    = $dataids;
        $this->mapping    = self::normalize_mapping($mapping);
        $this->courseid   = $courseid;
        $this->operatorid = $operatorid;
    }

    /**
     * ソース「CSV列」で使う値をセットする
     *
     * @param array $values [userid => [列名 => 値]]
     */
    public function set_csv_values(array $values): void {
        $this->csvvalues = $values;
    }

    /**
     * ソースが「CSV列」のフィールドについて、フィールド名 => 列名 を返す
     */
    public static function get_csv_columns_in_mapping(array $byname): array {
        $out = [];
        foreach ($byname as $fieldname => $map) {
            if (($map['source'] ?? '') === 'csv_col') {
                $out[$fieldname] = trim((string)($map['param'] ?? ''));
            }
        }
        return $out;
    }

    // ----------------------------------------------------------------
    // マッピング形式のユーティリティ
    // ----------------------------------------------------------------

    /**
     * 保存されたマッピング（新旧どちらの形式でも）をフィールド名キーの配列に変換する。
     *
     * @param array|null $raw json_decode(..., true) した値
     * @return array フィールド名 => 設定
     */
    public static function normalize_mapping(?array $raw): array {
        global $DB;

        if (empty($raw)) {
            return [];
        }

        // 新形式
        if (isset($raw['version']) && (int)$raw['version'] === self::MAPPING_VERSION) {
            return is_array($raw['byname'] ?? null) ? $raw['byname'] : [];
        }

        // 旧形式：キーが mdl_data_fields.id → フィールド名に変換
        $ids = array_filter(array_map('intval', array_keys($raw)));
        if (empty($ids)) {
            return [];
        }
        $names = $DB->get_records_list('data_fields', 'id', $ids, '', 'id, name');

        $byname = [];
        foreach ($raw as $fieldid => $map) {
            $fieldid = (int)$fieldid;
            if (isset($names[$fieldid])) {
                $byname[$names[$fieldid]->name] = $map;
            }
        }
        return $byname;
    }

    /**
     * フィールド名キーのマッピングを保存用JSONにする。
     */
    public static function encode_mapping(array $byname): string {
        return json_encode(['version' => self::MAPPING_VERSION, 'byname' => $byname]);
    }

    /**
     * 指定DBのフィールドのうち、マッピングで値を入れる（blank以外の）フィールドIDを返す。
     *
     * @param stdClass[] $fields mdl_data_fields のレコード
     * @param array      $byname フィールド名キーのマッピング
     * @return int[]
     */
    public static function get_mapped_fieldids(array $fields, array $byname): array {
        $ids = [];
        foreach ($fields as $field) {
            $source = $byname[$field->name]['source'] ?? 'blank';
            if ($source !== 'blank' && $source !== '') {
                $ids[] = (int)$field->id;
            }
        }
        return $ids;
    }

    /**
     * レコードが「まだ誰も入力していない」状態かを判定する。
     * マッピングで値を入れたフィールドは最初から値があって当然なので判定から除外する。
     *
     * @param int   $recordid
     * @param int[] $ignore_fieldids マッピングで値を入れたフィールドID
     * @return bool
     */
    public static function is_untouched_record(int $recordid, array $ignore_fieldids): bool {
        global $DB;

        $contents = $DB->get_records('data_content', ['recordid' => $recordid], '', 'id, fieldid, content');
        foreach ($contents as $c) {
            if (in_array((int)$c->fieldid, $ignore_fieldids, true)) {
                continue;
            }
            if ($c->content !== null && $c->content !== '') {
                return false;
            }
        }
        return true;
    }

    // ----------------------------------------------------------------
    // メイン：空レコード生成
    //
    // @param int[]  $userids    対象ユーザーIDリスト（target_resolverが返したもの）
    // @param string $duplicate  重複時の動作: 'add'=新規追加, 'skip'=スキップ
    // @return array ['inserted' => int, 'skipped' => int,
    //               'min_record_id' => int, 'max_record_id' => int]
    // ----------------------------------------------------------------
    public function provision(array $userids, string $duplicate = 'skip', array $per_db_userids = []): array {
        global $DB;

        if ((empty($userids) && empty($per_db_userids)) || empty($this->dataids)) {
            return ['inserted' => 0, 'skipped' => 0, 'min_record_id' => 0, 'max_record_id' => 0, 'per_db' => []];
        }

        $inserted       = 0;
        $skipped        = 0;
        $all_record_ids = [];
        $per_db         = [];

        foreach ($this->dataids as $dataid) {
            // DB別ユーザーリストがあればそちらを優先
            $targets = !empty($per_db_userids[$dataid]) ? $per_db_userids[$dataid] : $userids;

            // このDBのフィールド定義・所属コース
            $fields          = $DB->get_records('data_fields', ['dataid' => $dataid], 'id ASC');
            $mapped_fieldids = self::get_mapped_fieldids($fields, $this->mapping);
            $courseid        = $this->get_db_courseid($dataid);

            $db_inserted = 0;
            $db_skipped  = 0;

            foreach ($targets as $userid) {

                // 重複チェック（スキップモードのみ）
                if ($duplicate === 'skip' && $this->find_empty_record($dataid, $userid, $mapped_fieldids)) {
                    $db_skipped++;
                    continue;
                }

                // mdl_data_records に1行INSERT
                $record               = new stdClass();
                $record->userid       = $userid;
                $record->dataid       = $dataid;
                $record->groupid      = 0;
                $record->timecreated  = time();
                $record->timemodified = time();
                $record->approved     = 1; // 承認済み状態で生成

                $record_id = $DB->insert_record('data_records', $record);
                $all_record_ids[] = $record_id;

                // mdl_data_content に各フィールドの値をINSERT
                foreach ($fields as $field) {
                    $content           = new stdClass();
                    $content->fieldid  = $field->id;
                    $content->recordid = $record_id;
                    $content->content  = $this->resolve_field_value($field, $userid, $courseid);
                    $content->content1 = null;
                    $content->content2 = null;
                    $content->content3 = null;
                    $content->content4 = null;
                    $DB->insert_record('data_content', $content);
                }

                $db_inserted++;
            }

            $inserted       += $db_inserted;
            $skipped        += $db_skipped;
            $per_db[$dataid] = ['inserted' => $db_inserted, 'skipped' => $db_skipped];
        }

        return [
            'inserted'      => $inserted,
            'skipped'       => $skipped,
            'min_record_id' => !empty($all_record_ids) ? min($all_record_ids) : 0,
            'max_record_id' => !empty($all_record_ids) ? max($all_record_ids) : 0,
            'per_db'        => $per_db,
        ];
    }

    // ----------------------------------------------------------------
    // DBが属するコースID（グループ名の解決に使う）
    // 管理者一括ツールでは複数コースのDBを扱うため、DBごとに引く。
    // ----------------------------------------------------------------
    private function get_db_courseid(int $dataid): int {
        global $DB;
        if (!isset($this->dbcourses[$dataid])) {
            $this->dbcourses[$dataid] = (int)$DB->get_field('data', 'course', ['id' => $dataid]);
        }
        return $this->dbcourses[$dataid];
    }

    // ----------------------------------------------------------------
    // フィールド値の解決
    // マッピング設定に従って、各フィールドに入れる値を返す。
    // ----------------------------------------------------------------
    private function resolve_field_value(stdClass $field, int $userid, int $courseid): string {
        global $DB;

        // このフィールドのマッピング設定を取得（フィールド名で引く）
        $map = $this->mapping[$field->name] ?? null;

        if (!$map || ($map['source'] ?? 'blank') === 'blank') {
            return '';
        }

        switch ($map['source']) {

            case 'fullname':
                // 氏名（姓＋名）
                $user = $DB->get_record('user', ['id' => $userid], 'firstname, lastname');
                return $user ? $user->lastname . $user->firstname : '';

            case 'profile':
                // param が mdl_user の列名（idnumber, email など）なら mdl_user から
                // param が数値ならカスタムプロファイルフィールド（mdl_user_info_data）から
                $param = (string)($map['param'] ?? '');
                if ($param === self::EMAIL_LOCAL) {
                    // メールアドレスの@より前
                    $email = (string)$DB->get_field('user', 'email', ['id' => $userid]);
                    $at    = strpos($email, '@');
                    return $at === false ? $email : substr($email, 0, $at);
                }
                if (in_array($param, self::USER_FIELDS, true)) {
                    $value = $DB->get_field('user', $param, ['id' => $userid]);
                    return $value === false || $value === null ? '' : (string)$value;
                }
                $fieldid = (int)$param;
                if (!$fieldid) {
                    return '';
                }
                $data = $DB->get_field('user_info_data', 'data', ['userid' => $userid, 'fieldid' => $fieldid]);
                return $data === false || $data === null ? '' : (string)$data;

            case 'group':
                // グループ名（グルーピングIDで絞り込む。0=絞り込みなし）
                if ($courseid <= 0) {
                    return '';
                }
                $groupingid = (int)($map['grouping'] ?? 0);
                $groups     = groups_get_user_groups($courseid, $userid);
                if ($groupingid > 0) {
                    $groupids = isset($groups[$groupingid]) ? array_values($groups[$groupingid]) : [];
                } else {
                    // グルーピング指定なし → 全グループのうち最初の1件
                    $groupids = isset($groups[0]) ? array_values($groups[0]) : [];
                }
                if (empty($groupids)) {
                    return '';
                }
                $group = groups_get_group($groupids[0]);
                return $group ? $group->name : '';

            case 'csv_col':
                // 対象者CSVの指定列の値（param に列名が入っている）
                $column = trim((string)($map['param'] ?? ''));
                if ($column === '') {
                    return '';
                }
                return (string)($this->csvvalues[$userid][$column] ?? '');

            default:
                return '';
        }
    }

    // ----------------------------------------------------------------
    // 「未入力レコード」の存在確認
    // 同一ユーザーのレコードのうち、マッピングで値を入れたフィールド以外が
    // すべて空のもの（＝このブロックが生成して、まだ誰も入力していないもの）
    // があるか調べる。
    // ----------------------------------------------------------------
    private function find_empty_record(int $dataid, int $userid, array $mapped_fieldids): bool {
        global $DB;

        $records = $DB->get_records('data_records',
            ['dataid' => $dataid, 'userid' => $userid], 'id ASC', 'id');

        foreach ($records as $rec) {
            if (self::is_untouched_record((int)$rec->id, $mapped_fieldids)) {
                return true; // 未入力レコードが1件でもあればスキップ
            }
        }
        return false;
    }

    // ----------------------------------------------------------------
    // プレビュー：生成件数の見積もり（実際にはINSERTしない）
    //
    // @param int[]  $userids    単一コースの場合のユーザーIDリスト
    // @param string $duplicate
    // @param array  $per_db_userids  DB別ユーザーIDリスト ['dataid' => [userid, ...]]
    //                                複数コース一括処理時に使用
    // @return array [
    //   'will_insert' => int,
    //   'will_skip'   => int,
    //   'per_db'      => ['dataid' => ['will_insert' => int, 'will_skip' => int]]
    // ]
    // ----------------------------------------------------------------
    public function preview(array $userids, string $duplicate = 'skip', array $per_db_userids = []): array {
        global $DB;

        $will_insert = 0;
        $will_skip   = 0;
        $per_db      = [];

        foreach ($this->dataids as $dataid) {
            // DB別ユーザーリストがあればそちらを優先
            $targets = !empty($per_db_userids[$dataid]) ? $per_db_userids[$dataid] : $userids;

            $fields          = $DB->get_records('data_fields', ['dataid' => $dataid], 'id ASC');
            $mapped_fieldids = self::get_mapped_fieldids($fields, $this->mapping);

            $db_insert = 0;
            $db_skip   = 0;

            foreach ($targets as $userid) {
                if ($duplicate === 'skip' && $this->find_empty_record($dataid, $userid, $mapped_fieldids)) {
                    $db_skip++;
                    continue;
                }
                $db_insert++;
            }

            $will_insert    += $db_insert;
            $will_skip      += $db_skip;
            $per_db[$dataid] = ['will_insert' => $db_insert, 'will_skip' => $db_skip];
        }

        return [
            'will_insert' => $will_insert,
            'will_skip'   => $will_skip,
            'per_db'      => $per_db,
        ];
    }

    // ----------------------------------------------------------------
    // フィールド構成の一致チェック（複数DB選択時のバリデーション）
    //
    // @param int[] $dataids
    // @return bool 全DBのフィールド構成（名前＋型）が一致すればtrue
    // ----------------------------------------------------------------
    public static function validate_field_consistency(array $dataids): bool {
        global $DB;

        if (count($dataids) <= 1) {
            return true;
        }

        $signatures = [];
        foreach ($dataids as $dataid) {
            $fields = $DB->get_records('data_fields', ['dataid' => $dataid], 'name ASC', 'id, name, type');
            // フィールド名+型を文字列化してシグネチャとする
            $sig = implode(',', array_map(
                fn($f) => $f->name . ':' . $f->type,
                $fields
            ));
            $signatures[] = $sig;
        }

        return count(array_unique($signatures)) === 1;
    }
}
