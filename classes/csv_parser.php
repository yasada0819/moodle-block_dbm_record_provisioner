<?php
// This file is part of Moodle - http://moodle.org/
defined('MOODLE_INTERNAL') || die();

/**
 * 対象者CSVの読み込み（v0.2.0〜）
 *
 * CSVの形式
 *   - 1列目：ユーザーを特定するID（idnumber または username）
 *   - 2列目以降：任意。マッピングのソース「CSV列」でフィールドに流し込める
 *   - 1行目の1列目が "idnumber" / "username" のときはヘッダー行とみなし、
 *     2列目以降のヘッダーを列名として使う
 *   - ヘッダーがない場合、列名は「列2」「列3」…（言語文字列 csv_col_default）
 *
 * 文字コード
 *   Excel で保存した CSV は Shift_JIS のことが多いため、UTF-8 / Shift_JIS / EUC-JP を
 *   判定して UTF-8 に変換する。先頭の BOM も取り除く。
 */
class block_dbm_record_provisioner_csv_parser {

    /** @var string[] ヘッダー行とみなす1列目の値 */
    const HEADER_KEYS = ['idnumber', 'username'];

    /**
     * CSVの中身を UTF-8 の行（セルの配列）の配列にする
     *
     * @param string $content ファイルの中身（文字コード不問）
     * @return array[] 行の配列。空行は除く
     */
    public static function read_rows(string $content): array {
        // 文字コードを UTF-8 に揃える
        $encoding = mb_detect_encoding($content, ['UTF-8', 'SJIS-win', 'EUC-JP'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $content = mb_convert_encoding($content, 'UTF-8', $encoding);
        }
        // BOM を除去
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        }

        // fgetcsv で読む（セル内の改行・カンマ・引用符に対応）
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $content);
        rewind($fp);

        $rows = [];
        while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) {
            $row = array_map(fn($v) => trim((string)$v), $row);
            if (count(array_filter($row, fn($v) => $v !== '')) === 0) {
                continue; // 空行
            }
            $rows[] = $row;
        }
        fclose($fp);

        return $rows;
    }

    /**
     * CSVを読み込んで、ユーザーと列の値を解決する
     *
     * @param string $content ファイルの中身
     * @param string $idfield 'idnumber' または 'username'
     * @return array [
     *   'userids'    => int[],     見つかったユーザー
     *   'not_found'  => string[],  MoodleにユーザーがいないID
     *   'duplicates' => string[],  複数ユーザーに一致したID
     *   'columns'    => string[],  2列目以降の列名
     *   'values'     => [userid => [列名 => 値]],
     * ]
     */
    public static function parse(string $content, string $idfield = 'idnumber'): array {
        global $DB;

        $idfield = ($idfield === 'username') ? 'username' : 'idnumber';
        $rows    = self::read_rows($content);

        $result = ['userids' => [], 'not_found' => [], 'duplicates' => [], 'columns' => [], 'values' => []];
        if (empty($rows)) {
            return $result;
        }

        // ヘッダー判定と列名の決定
        $header = null;
        if (in_array(strtolower($rows[0][0] ?? ''), self::HEADER_KEYS, true)) {
            $header = array_shift($rows);
        }
        $width = $header ? count($header) : max(array_map('count', $rows ?: [[]]));
        $columns = [];
        for ($i = 1; $i < $width; $i++) {
            $name = $header[$i] ?? '';
            if ($name === '' || in_array($name, $columns, true)) {
                $name = get_string('csv_col_default', 'block_dbm_record_provisioner', $i + 1);
            }
            $columns[$i] = $name;
        }
        $result['columns'] = array_values($columns);

        foreach ($rows as $row) {
            $value = $row[0] ?? '';
            if ($value === '') {
                continue;
            }
            // 削除済みユーザーは除外。idnumber はユニーク制約がないため複数一致もありうる
            $users = $DB->get_records('user', [$idfield => $value, 'deleted' => 0], '', 'id');
            if (count($users) > 1) {
                $result['duplicates'][] = $value;
                continue;
            }
            if (count($users) === 0) {
                $result['not_found'][] = $value;
                continue;
            }
            $userid = (int)reset($users)->id;
            $result['userids'][] = $userid;

            $vals = [];
            foreach ($columns as $i => $name) {
                $vals[$name] = $row[$i] ?? '';
            }
            $result['values'][$userid] = $vals; // 同じユーザーが複数行あれば後の行が優先
        }

        $result['userids']    = array_values(array_unique($result['userids']));
        $result['not_found']  = array_values(array_unique($result['not_found']));
        $result['duplicates'] = array_values(array_unique($result['duplicates']));
        return $result;
    }
}
