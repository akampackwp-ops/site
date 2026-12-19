<?php
/*
Plugin Name: Company AI Chatbot
Description: چت‌بات هوش مصنوعی شرکتی با پنل مدیریت، دیتای اختصاصی و تلگرام
Version: 1.3.0
Author: Company
*/

if (!defined('ABSPATH')) exit;

// Include Access Control
if (file_exists(plugin_dir_path(__FILE__) . 'access-control.php')) {
    require_once plugin_dir_path(__FILE__) . 'access-control.php';
}




register_activation_hook(__FILE__, function() {
    if (class_exists('CompanyAI_AccessControl')) {
        CompanyAI_AccessControl::create_kb_files_table();
    }
});




class CompanyAIChatbot {

    public function __construct() {
       
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('wp_enqueue_scripts', [$this, 'frontend_assets']);
        add_action('rest_api_init', [$this, 'register_api']);
        add_action('wp_ajax_ai_chatbot_fetch_logs', [$this, 'fetch_logs_ajax']);
        
        
        
    }

    /* ================= DATABASE ================= */
  public function create_tables() {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $charset = $wpdb->get_charset_collate();

    // جدول چت‌ها
    $table = $wpdb->prefix . 'ai_chats';
    $sql = "CREATE TABLE $table (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        session_id VARCHAR(100),
        name VARCHAR(100),
        phone VARCHAR(50),
        question TEXT,
        answer TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    dbDelta($sql);

    // جدول کش سوالات پرتکرار
    $cache = $wpdb->prefix . 'ai_chat_cache';
    $sql2 = "CREATE TABLE $cache (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        question_hash CHAR(32) UNIQUE,
        question TEXT,
        answer TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) $charset;";

    dbDelta($sql2);
}

    
    
    
    
    
    public function delete_all_chats() {
    global $wpdb;
    $wpdb->query("TRUNCATE TABLE {$wpdb->prefix}ai_chats");
    update_option('ai_chat_data_version', time());
}

    
    
    
    
    
    
    
    
    

    /* ================= ADMIN PANEL ================= */
    public function admin_menu() {
        add_menu_page(
            'AI Chatbot',
            'AI Chatbot',
            'manage_options',
            'ai-chatbot',
            [$this, 'admin_page'],
            'dashicons-format-chat'
        );

        add_menu_page(
            'AI Chats',
            'AI Chats',
            'manage_options',
            'ai-chat-viewer',
            function () {
                require plugin_dir_path(__FILE__) . 'admin-chat-viewer.php';
            },
            'dashicons-format-chat'
        );
    }

    public function admin_page() {
        ?>
        <div class="wrap">
            <h1>AI Chatbot Settings</h1>
            <form method="post" action="options.php" enctype="multipart/form-data">
                <?php
                settings_fields('ai_chatbot_settings');
                do_settings_sections('ai-chatbot-settings');
                submit_button('ذخیره تنظیمات');
                ?>
            </form>
        </div>
        <?php
    }
    
    
    
    


 

   

   
    
    
/* ================= SETTINGS ================= */
public function register_settings() {

    // ثبت تنظیمات
    register_setting('ai_chatbot_settings', 'ai_openai_key');
    register_setting('ai_chatbot_settings', 'ai_company_data');
    register_setting('ai_chatbot_settings', 'ai_kb_url');
    register_setting('ai_chatbot_settings', 'ai_telegram_token');
    register_setting('ai_chatbot_settings', 'ai_telegram_chatid');

    add_settings_section('ai_main_section', 'تنظیمات اصلی', null, 'ai-chatbot-settings');

    // OpenAI Key
    add_settings_field('ai_openai_key', 'OpenAI API Key', function () {
        echo '<input type="text" name="ai_openai_key" value="'.esc_attr(get_option('ai_openai_key')).'" size="70">';
    }, 'ai-chatbot-settings', 'ai_main_section');

   
   
   
   
   
   
   
   
   
   
   
   
   
   
   

    // ================= TELEGRAM =================
    add_settings_field('ai_telegram_token', 'Telegram Bot Token', function () {
        echo '<input type="text" name="ai_telegram_token" value="' . esc_attr(get_option('ai_telegram_token')) . '" size="50">';
    }, 'ai-chatbot-settings', 'ai_main_section');

    add_settings_field('ai_telegram_chatid', 'Telegram Chat ID', function () {
        echo '<input type="text" name="ai_telegram_chatid" value="' . esc_attr(get_option('ai_telegram_chatid')) . '" size="50">';
    }, 'ai-chatbot-settings', 'ai_main_section');

    // ================= AJAX JS =================
    add_action('admin_footer', function() {
        ?>
        <script type="text/javascript">
        jQuery(document).ready(function($) {

            function handleUpload(formSelector, level) {
                $(formSelector).on('submit', function(e) {
                    e.preventDefault();
                    var formData = new FormData(this);
                    formData.append('action', 'ai_kb_upload');
                    formData.append('level', level);

                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: formData,
                        contentType: false,
                        processData: false,
                        success: function(response) {
                            $(formSelector).siblings('ul').html(response);
                            $(formSelector)[0].reset();
                        }
                    });
                });
            }

            handleUpload('form[name="public_form"]', 'PUBLIC');
            handleUpload('form[name="ceo_form"]', 'CEO');
            handleUpload('form[name="restricted_form"]', 'RESTRICTED');

        });
        </script>
        <?php
    });
}





    /* ================= FRONTEND ================= */
    public function frontend_assets() {
        wp_enqueue_script('ai-chatbot-js', plugin_dir_url(__FILE__) . 'chat.js', ['jquery'], null, true);
        wp_enqueue_style('ai-chatbot-css', plugin_dir_url(__FILE__) . 'chat.css');
    }

    /* ================= API ================= */
    public function register_api() {
        register_rest_route('ai-chatbot/v1', '/ask', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_chat'],
            'permission_callback' => '__return_true'
        ]);
        
        register_rest_route('ai-chatbot/v1', '/version', [
    'methods' => 'GET',
    'callback' => [$this, 'get_chat_version'],
    'permission_callback' => '__return_true'
]);

        
        
        
    }

 public function handle_chat($req) {
    global $wpdb;



    $data = $req->get_json_params();

    $session_id = sanitize_text_field($data['session_id'] ?? '');
    $question   = sanitize_text_field($data['question'] ?? '');
    $name       = sanitize_text_field($data['name'] ?? '');
    $phone      = sanitize_text_field($data['phone'] ?? '');

    // اگر سوال خالی بود
    if (!$question) {
        return ['reply' => ''];
    }



 /* ========= ACCESS CODE CHECK ========= */
    $access = CompanyAI_AccessControl::detect_access_code($question);

if ($access) {
    $gender = $access['gender'] ?? '';
    if ($gender === 'M') {
        $salutation = 'آقای';
    } elseif ($gender === 'F') {
        $salutation = 'خانم';
    } else {
        $salutation = '';
    }

    $greeting = $salutation ? "$salutation {$access['name']}" : $access['name'];

    return [
        'reply' => "سلام $greeting \u{1F44B}\nدر خدمتم."

    ];
}





    /* ========= CACHE CHECK ========= */
    $hash = md5(mb_strtolower(trim($question)));
    $cache_table = $wpdb->prefix . 'ai_chat_cache';

    $cached = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT answer FROM $cache_table WHERE question_hash = %s",
            $hash
        )
    );

    if ($cached) {

        // (اختیاری ولی توصیه میشه) ذخیره در لاگ
        $wpdb->insert(
            $wpdb->prefix . 'ai_chats',
            [
                'session_id' => $session_id,
                'name'       => $name,
                'phone'      => $phone,
                'question'   => $question,
                'answer'     => $cached->answer
            ]
        );

        return ['reply' => $cached->answer];
    }








/* -------- User Access Context -------- */
    $user = CompanyAI_AccessControl::get_user_context();
    $name      = $user['name'] ?? 'کاربر گرامی';
    $gender    = $user['gender'] ?? '';
    $user_code = $user['code'] ?? null;
    $user_level = $user['level'] ?? 'PUBLIC';
    $salutation = $gender === 'M' ? 'آقای' : ($gender === 'F' ? 'خانم' : '');
    $greeting = $salutation ? "$salutation $name" : $name;

    $levelMap = [
        'PUBLIC'         => 0,
        'INTERNAL'       => 1,
        'MANAGER'        => 2,
        'SENIOR_MANAGER' => 3,
        'CEO'            => 4,
        'MEDIA'          => 5
    ];

    $userLevelRank = $levelMap[$user_level] ?? 0;

    /* -------- Knowledge Base from Folders -------- */
    $kb_paths = [
        'PUBLIC'     => plugin_dir_path(__FILE__) . 'files/public/',
        'CEO'        => plugin_dir_path(__FILE__) . 'files/ceo/',
        'RESTRICTED' => plugin_dir_path(__FILE__) . 'files/restricted/',
        'MEDIA'      => plugin_dir_path(__FILE__) . 'files/media/',
    ];

    $kb_text = '';

    foreach ($kb_paths as $level => $path) {
        if (!is_dir($path)) continue;

        $files = scandir($path);
        foreach ($files as $file) {
            if (in_array(pathinfo($file, PATHINFO_EXTENSION), ['txt', 'md'])) {
                $full_path = $path . $file;

                // بررسی دسترسی
                if ($level === 'PUBLIC' || $level === $user_level) {
                    $kb_text .= file_get_contents($full_path) . "\n";
                } elseif ($level === 'RESTRICTED') {
                    $allowed_users_file = $full_path . '.json';
                    $allowed_users = [];
                    if (file_exists($allowed_users_file)) {
                        $allowed_users = json_decode(file_get_contents($allowed_users_file), true) ?: [];
                    }
                    if (in_array($user_code, $allowed_users)) {
                        $kb_text .= file_get_contents($full_path) . "\n";
                    }
                }
            }
        }
    }









 
 
 
 
 
 
/* -------- Detect user language -------- */
$userLang = 'en';
if (preg_match('/\p{Arabic}/u', $question)) {
    $userLang = 'fa';
} elseif (preg_match('/[а-яА-ЯЁё]/u', $question)) {
    $userLang = 'ru';
}



/* -------- User Level -------- */
$levelMap = [
    'PUBLIC'         => 0,
    'INTERNAL'       => 1,
    'MANAGER'        => 2,
    'SENIOR_MANAGER' => 3,
    'CEO'            => 4,
    'MEDIA'          => 5
];

if (!isset($levelMap[$user_level])) {
    $user_level = 'PUBLIC';
}
$userLevelRank = $levelMap[$user_level];



/* -------- Filter COMPANY DATA by access level -------- */
$filteredKb = $kb_text;
foreach ($levelMap as $levelName => $rank) {
    if ($userLevelRank < $rank) {
        // حذف محتواهای بالاتر از سطح کاربر
        $filteredKb = preg_replace("/\[ACCESS:$levelName\](.*?)\[\/ACCESS\]/s", '', $filteredKb);
    }
}

/* -------- Prompt -------- */
$input = "
You are a professional company assistant.

User greeting: $greeting
User access level: $user_level ($userLevelRank)
User language: $userLang

RULES:
- Only answer information allowed for this access level.
- If access is insufficient, reply with NOT_FOUND.
- Keep answers short, friendly, and conversational.
- - Use emojis naturally \u{1F60A}
- Respond in the user's language.

COMPANY DATA:
$filteredKb

USER QUESTION:
$question
";


















        /* -------- OpenAI API Call -------- */
       $response = wp_remote_post(
    'https://api.openai.com/v1/responses',
    [
        'headers' => [
            'Authorization' => 'Bearer ' . trim(get_option('ai_openai_key')),
            'Content-Type'  => 'application/json'
        ],
        'timeout' => 15,
        'body' => json_encode([
            'model' => 'gpt-4.1-mini',
            'input' => $input
        ])
    ]
);





$body = json_decode(wp_remote_retrieve_body($response), true);

$answer = '';

if (!empty($body['output_text'])) {
    $answer = trim($body['output_text']);
} elseif (!empty($body['output'][0]['content'])) {
    foreach ($body['output'][0]['content'] as $c) {
        if (($c['type'] ?? '') === 'output_text') {
            $answer .= $c['text'];
        }
    }
    $answer = trim($answer);
}


   if ($answer === 'NOT_FOUND' || $answer === '') {

    // تشخیص زبان ساده با بررسی کاراکترها
    if ($userLang === 'fa') {
    $answer = 'این سؤال نیاز به بررسی دارد، اپراتور با شما در تماس خواهد بود.';
} elseif ($userLang === 'ru') {
    $answer = 'Этот вопрос требует проверки, оператор свяжется с вами.';
} else {
    $answer = 'This question needs review. An operator will contact you.';
}


    // ارسال پیام به تلگرام
    $this->send_to_telegram($question, $name, $phone);
}



        $wpdb->insert(
            $wpdb->prefix . 'ai_chats',
            [
                'session_id' => $session_id,
                'name'       => $name,
                'phone'      => $phone,
                'question'   => $question,
                'answer'     => $answer
            ]
        );


// ذخیره در کش (فقط اگر جواب معتبره)
if ($answer && $answer !== 'NOT_FOUND' && mb_strlen($answer) < 500) {
    $wpdb->insert(
        $cache_table,
        [
            'question_hash' => $hash,
            'question'      => $question,
            'answer'        => $answer
        ],
        ['%s', '%s', '%s']
    );
}




        return ['reply' => $answer];
    }
    
    
    
    
    
    
    
    
    
    
    
    
    
    
    

    /* ================= TELEGRAM ================= */
    private function send_to_telegram($question, $name, $phone) {
        $token   = get_option('ai_telegram_token');
        $chat_id = get_option('ai_telegram_chatid');

        if (!$token || !$chat_id) return;

        $text = "❗ سؤال بی‌جواب\nنام: $name\nموبایل: $phone\nسؤال: $question";
        wp_remote_get("https://api.telegram.org/bot{$token}/sendMessage?chat_id={$chat_id}&text=" . urlencode($text));
    }
    
    
    
    public function get_chat_version() {
    return [
        'version' => get_option('ai_chat_data_version', '0')
    ];
}

}

new CompanyAIChatbot();



/* ================= EXEL ================= */



add_action('admin_post_ai_chat_export_csv', function() {
    if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز');

    global $wpdb;
    $table = $wpdb->prefix . 'ai_chats';

    // تمیز کردن بافر خروجی
    if (ob_get_level()) ob_end_clean();

    // هدرهای CSV
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=ai-chats-' . date('Y-m-d_H-i-s') . '.csv');

    header('Pragma: no-cache');
    header('Expires: 0');

    // باز کردن فایل خروجی
    $output = fopen('php://output', 'w');

    // سطر اول: نام ستون‌ها
    fputcsv($output, ['Name','Phone','Question','Answer','Date']);

    // گرفتن داده‌ها از دیتابیس
    $rows = $wpdb->get_results("SELECT name, phone, question, answer, created_at FROM $table ORDER BY created_at ASC", ARRAY_A);

    foreach ($rows as $row) {
        fputcsv($output, $row);
    }

    fclose($output);
    exit;
});
