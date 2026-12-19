<?php
if (!defined('ABSPATH')) exit;
global $wpdb;
$table = $wpdb->prefix . 'ai_chats';

/* ---------- Delete Chat ---------- */
if (isset($_GET['delete']) && isset($_GET['phone'])) {
    if (!current_user_can('manage_options')) wp_die('دسترسی غیرمجاز');
    $phone = sanitize_text_field($_GET['phone']);
    $wpdb->delete($table, ['phone' => $phone]);
    update_option('ai_chat_data_version', time());
    wp_redirect(admin_url('admin.php?page=ai-chat-viewer'));
    exit;
}

/* ---------- Single Chat View ---------- */
if (isset($_GET['view']) && isset($_GET['phone'])) {
    $phone = sanitize_text_field($_GET['phone']);
    $messages = $wpdb->get_results($wpdb->prepare("SELECT name, question, answer, created_at FROM $table WHERE phone=%s ORDER BY created_at ASC", $phone));
    ?>
    <div class="wrap">
        <h1>مکالمات کاربر: <?php echo esc_html($messages[0]->name ?? ''); ?></h1>
        <a href="<?php echo admin_url('admin.php?page=ai-chat-viewer'); ?>">← بازگشت</a>
        <hr>
        <div style="background:#fff;padding:15px;border:1px solid #ddd">
            <?php foreach ($messages as $msg): ?>
                <p><strong>کاربر:</strong> <?php echo esc_html($msg->question); ?><br><small><?php echo esc_html($msg->created_at); ?></small></p>
                <p><strong>ربات:</strong> <?php echo esc_html($msg->answer); ?></p>
                <hr>
            <?php endforeach; ?>
        </div>
    </div>
<?php
} else { 
    /* ---------- Chat List ---------- */
    $users = $wpdb->get_results("SELECT name, phone, MAX(created_at) AS last_time FROM $table WHERE phone <> '' GROUP BY phone ORDER BY last_time DESC");
    ?>
    
    
    <a class="button button-primary" href="<?php echo admin_url('admin-post.php?action=ai_chat_export_csv'); ?>">خروجی اکسل</a>

    
    <div class="wrap">
        <h1>گفتگوهای کاربران</h1>
        <table class="widefat fixed striped" style="margin-top:15px">
            <thead>
                <tr>
                    <th>نام</th><th>موبایل</th><th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td><?php echo esc_html($u->name); ?></td>
                        <td><?php echo esc_html($u->phone); ?></td>
                        <td>
                            <a class="button" href="<?php echo admin_url('admin.php?page=ai-chat-viewer&view=1&phone=' . urlencode($u->phone)); ?>">مشاهده چت</a>
                            <a class="button" style="background:#d33;color:#fff;margin-left:5px" href="<?php echo admin_url('admin.php?page=ai-chat-viewer&delete=1&phone=' . urlencode($u->phone)); ?>" onclick="return confirm('آیا مطمئن هستید می‌خواهید این گفتگو حذف شود؟');">حذف گفتگو</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php } ?>
