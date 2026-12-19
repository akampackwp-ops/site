<?php
if (!defined('ABSPATH')) exit;

class CompanyAI_AccessControl {

    private static $users = [
        'xv123e' => ['name' => 'علی رضایی', 'level' => 'MANAGER', 'gender' => 'M'],
        'ab987c' => ['name' => 'مریم احمدی', 'level' => 'SENIOR_MANAGER', 'gender' => 'F'],
        'ce456f' => ['name' => 'سینا کریمی', 'level' => 'CEO', 'gender' => 'M'],
        
        'kave65' => ['name' => 'علیرضا کاوه', 'level' => 'MEDIA', 'gender' => 'M'],
        
    ];

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'ai_access_codes';
    }

    public static function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(20) UNIQUE NOT NULL,
            full_name VARCHAR(100) NOT NULL,
            access_level ENUM('PUBLIC','INTERNAL','MANAGER','SENIOR_MANAGER','CEO','MEDIA') DEFAULT 'PUBLIC',
            gender ENUM('M','F') DEFAULT NULL,
            active TINYINT(1) DEFAULT 1
        ) $charset;";

        dbDelta($sql);
    }

    public static function detect_access_code($question) {
        global $wpdb;
        if (!session_id()) session_start();
        $question = trim($question);

        if (!preg_match('/\b[a-zA-Z0-9]{4,20}\b/', $question, $m)) return null;
        $code = strtolower($m[0]);

        // بررسی آرایه ثابت
        if (isset(self::$users[$code])) {
            $_SESSION['ai_user_name']  = self::$users[$code]['name'];
            $_SESSION['ai_user_level'] = self::$users[$code]['level'];
            $_SESSION['ai_user_gender'] = self::$users[$code]['gender'] ?? '';

            return [
                'name'   => self::$users[$code]['name'],
                'level'  => self::$users[$code]['level'],
                'gender' => self::$users[$code]['gender'] ?? ''
            ];
        }

        // بررسی دیتابیس
        $table = self::table_name();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT full_name, access_level, gender FROM $table WHERE code = %s AND active = 1", $code)
        );

        if (!$row) return null;

        $_SESSION['ai_user_name']  = $row->full_name;
        $_SESSION['ai_user_level'] = $row->access_level;
        $_SESSION['ai_user_gender'] = $row->gender ?? '';

        return [
            'name'   => $row->full_name,
            'level'  => $row->access_level,
            'gender' => $row->gender ?? ''
        ];
    }

    public static function get_user_context() {
    if (!session_id()) session_start();

    return [
        'name'   => $_SESSION['ai_user_name']  ?? null,
        'level'  => $_SESSION['ai_user_level'] ?? 'PUBLIC',
        'gender' => $_SESSION['ai_user_gender'] ?? ''   // ← اضافه شد
    ];
}


    public static function add_code($code, $full_name, $level = 'PUBLIC', $gender = null) {
        global $wpdb;
        $table = self::table_name();
        $wpdb->insert($table, [
            'code' => strtolower($code),
            'full_name' => $full_name,
            'access_level' => strtoupper($level),
            'gender' => $gender,
            'active' => 1
        ], ['%s','%s','%s','%s','%d']);
    }

    public static function deactivate_code($code) {
        global $wpdb;
        $table = self::table_name();
        $wpdb->update($table, ['active' => 0], ['code' => strtolower($code)], ['%d'], ['%s']);
    }

    public static function list_codes($only_active = true) {
        global $wpdb;
        $table = self::table_name();
        $where = $only_active ? 'WHERE active = 1' : '';
        return $wpdb->get_results("SELECT * FROM $table $where ORDER BY access_level DESC, full_name ASC", ARRAY_A);
    }
    
    public static function create_kb_files_table() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = $wpdb->prefix . 'ai_kb_files';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        path VARCHAR(255) NOT NULL,
        title VARCHAR(255) NOT NULL,
        level ENUM('PUBLIC','MANAGER','SENIOR_MANAGER','CEO','RESTRICTED','MEDIA') DEFAULT 'PUBLIC',
        allowed_users TEXT DEFAULT NULL,
        uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    dbDelta($sql);
}





}
