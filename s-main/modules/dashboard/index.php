<?php
declare(strict_types=1);

require_once APP_ROOT . '/modules/dashboard/services/AIProviderFactory.php';
require_once APP_ROOT . '/modules/dashboard/services/AIProviderSettings.php';
require_once APP_ROOT . '/app/secret_store.php';

$message = '';
$error = '';
$hasApiKey = false;
$storedKey = '';
$hasTelegramGatewayKey = false;
$storedTelegramGatewayKey = '';
$hasBaleBotToken = false;
$storedBaleBotToken = '';
$hasRubikaBotToken = false;
$storedRubikaBotToken = '';
$storedGscClientId = '';
$storedGscClientSecret = '';
$storedGscRedirectUri = '';

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
        setting_value MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    app_secrets_migrate_legacy($pdo);

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['action'] ?? '') === 'save_ai_routing') {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!csrf_is_valid($token)) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
    } else {
        $allowedTaskModels = ['gpt-4.1', 'gpt-5.4', 'gpt-5.6-terra', 'gpt-5.6-luna'];
        $allowedTitleModels = ['gpt-5-mini', 'gpt-4.1-mini', 'gpt-5.6-luna', 'gpt-4o-mini', 'gpt-6-luna'];
        $allowedDescriptionModels = ['gpt-6-luna', 'gpt-4o-mini', 'gpt-5.6-luna'];
        $allowedImagePromptModels = ['gpt-6-luna', 'gpt-4o-mini', 'gpt-5.6-luna'];
        $descriptionModels = array_values(array_unique(array_filter($_POST['description_models'] ?? [], static fn($model) => is_string($model) && in_array($model, $allowedDescriptionModels, true))));
        $imagePromptModels = array_values(array_unique(array_filter($_POST['image_prompt_models'] ?? [], static fn($model) => is_string($model) && in_array($model, $allowedImagePromptModels, true))));
        // Production title generation is restricted to these five approved models.
        $titleModels = $allowedTitleModels;
        $distribution = (string)($_POST['title_model_distribution'] ?? 'round_robin');
        $articleModel = (string)($_POST['article_writer_model'] ?? 'default');
        $keywordModel = (string)($_POST['keyword_model'] ?? 'default');
        if (!$titleModels || !$descriptionModels) {
            $error = 'حداقل یک مدل برای تولید تیتر و توضیح کوتاه فعال کن.';
        } elseif (!in_array($distribution, ['round_robin', 'random'], true)) {
            $error = 'روش تخصیص مدل‌ها معتبر نیست.';
        } elseif (!in_array($articleModel, array_merge(['default'], $allowedTaskModels), true) || !in_array($keywordModel, array_merge(['default'], $allowedTaskModels), true)) {
            $error = 'مدل انتخاب‌شده برای یکی از وظایف معتبر نیست.';
        } else {
            $routing = [
                'title_models' => $titleModels,
                'description_models' => $descriptionModels,
                'image_prompt_models' => $imagePromptModels,
                'title_distribution' => $distribution,
                'article_writer_model' => $articleModel,
                'keyword_model' => $keywordModel,
            ];
            $saveRouting = $pdo->prepare("INSERT INTO app_settings(setting_key,setting_value,updated_at) VALUES('ai_task_routing',:value,NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_at=NOW()");
            $saveRouting->execute(['value' => json_encode($routing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            $message = 'تنظیمات تخصیص مدل‌ها ذخیره شد.';
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['action'] ?? '') === 'reset_ai_model_scores') {
        $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        if (!csrf_is_valid($token)) {
            $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
        } else {
            foreach (['content_operation_model_feedback','content_operation_output_feedback','content_operation_description_feedback','content_operation_image_selector_feedback'] as $feedbackTable) {
                $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=:table_name');
                $exists->execute(['table_name' => $feedbackTable]);
                if ($exists->fetchColumn()) $pdo->exec('DELETE FROM ' . $feedbackTable);
            }
            $message = 'امتیاز تمام مدل‌های هوش مصنوعی به مقدار پیش‌فرض ۵۰ بازگشت.';
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (!in_array(($_POST['action'] ?? ''), ['save_global_rules', 'save_ai_routing', 'reset_ai_model_scores'], true))) {
        $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
        if (!csrf_is_valid($token)) {
            $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
        } else {
            $submittedKey = trim((string)($_POST['openai_api_key'] ?? ''));
            $allowedOpenAIModels = ['gpt-6-luna','gpt-5.4-mini','gpt-4o-mini'];
            $submittedPriorities = [
                trim((string)($_POST['openai_model_priority_1'] ?? 'gpt-6-luna')),
                trim((string)($_POST['openai_model_priority_2'] ?? 'gpt-5.4-mini')),
                trim((string)($_POST['openai_model_priority_3'] ?? 'gpt-4o-mini')),
            ];
            if (count(array_unique($submittedPriorities)) !== 3 || count(array_diff($submittedPriorities, $allowedOpenAIModels)) > 0) {
                $error = 'سه مدل اولویت باید معتبر و متفاوت باشند.';
            } else {
                foreach ($submittedPriorities as $index => $model) {
                    app_secret_set('openai_model_priority_' . ($index + 1), $model);
                }
                app_secret_set('openai_model', $submittedPriorities[0]);
                $message = 'اولویت سه مدل هوش مصنوعی ذخیره شد.';
            }
            $submittedTelegramGatewayKey = trim((string)($_POST['telegram_gateway_key'] ?? ''));
            $submittedBaleBotToken = trim((string)($_POST['bale_bot_token'] ?? ''));
            $submittedRubikaBotToken = trim((string)($_POST['rubika_bot_token'] ?? ''));
            $submittedGscClientId = trim((string)($_POST['gsc_client_id'] ?? ''));
            $submittedGscClientSecret = trim((string)($_POST['gsc_client_secret'] ?? ''));
            $submittedGscRedirectUri = trim((string)($_POST['gsc_redirect_uri'] ?? ''));

            if ($error === '' && $submittedKey !== '') {
                if (strlen($submittedKey) > 500) {
                    $error = 'طول کلید API معتبر نیست.';
                } else {
                    app_secret_set('openai_api_key', $submittedKey);
                    $message = 'کلید OpenAI به‌صورت رمزنگاری‌شده در فایل خصوصی ذخیره شد.';
                }
            }

            if ($error === '' && $submittedTelegramGatewayKey !== '') {
                if (strlen($submittedTelegramGatewayKey) > 500) {
                    $error = 'طول کلید Gateway معتبر نیست.';
                } else {
                    app_secret_set('telegram_gateway_key', $submittedTelegramGatewayKey);
                    $message = $message !== '' ? $message . ' کلید Gateway تلگرام هم ذخیره شد.' : 'کلید Gateway تلگرام به‌صورت رمزنگاری‌شده ذخیره شد.';
                }
            }

            if ($error === '' && $submittedBaleBotToken !== '') {
                if (strlen($submittedBaleBotToken) > 2000) {
                    $error = 'طول توکن بله معتبر نیست.';
                } else {
                    app_secret_set('bale_bot_token', $submittedBaleBotToken);
                    $message = $message !== '' ? $message . ' توکن بازوی بله هم رمزنگاری و ذخیره شد.' : 'توکن بازوی بله به‌صورت رمزنگاری‌شده ذخیره شد.';
                }
            }

            if ($error === '' && $submittedRubikaBotToken !== '') {
                if (strlen($submittedRubikaBotToken) > 2000) {
                    $error = 'طول توکن روبیکا معتبر نیست.';
                } else {
                    app_secret_set('rubika_bot_token', $submittedRubikaBotToken);
                    $message = $message !== '' ? $message . ' توکن روبیکا هم رمزنگاری و ذخیره شد.' : 'توکن روبیکا به‌صورت رمزنگاری‌شده ذخیره شد.';
                }
            }

            if ($error === '' && $submittedGscClientId !== '') {
                if (strlen($submittedGscClientId) > 500) {
                    $error = 'Client ID گوگل معتبر نیست.';
                } else {
                    app_secret_set('gsc_client_id', $submittedGscClientId);
                    $message = $message !== '' ? $message . ' Client ID گوگل ذخیره شد.' : 'Client ID گوگل ذخیره شد.';
                }
            }

            if ($error === '' && $submittedGscClientSecret !== '') {
                if (strlen($submittedGscClientSecret) > 1000) {
                    $error = 'Client Secret گوگل معتبر نیست.';
                } else {
                    app_secret_set('gsc_client_secret', $submittedGscClientSecret);
                    $message = $message !== '' ? $message . ' Client Secret گوگل ذخیره شد.' : 'Client Secret گوگل ذخیره شد.';
                }
            }

            if ($error === '' && $submittedGscRedirectUri !== '') {
                if (strlen($submittedGscRedirectUri) > 1000 || !filter_var($submittedGscRedirectUri, FILTER_VALIDATE_URL)) {
                    $error = 'Redirect URI معتبر نیست.';
                } else {
                    app_secret_set('gsc_redirect_uri', $submittedGscRedirectUri);
                    $message = $message !== '' ? $message . ' آدرس بازگشت گوگل ذخیره شد.' : 'آدرس بازگشت گوگل ذخیره شد.';
                }
            }

            if ($error === '' && $submittedKey === '' && $submittedTelegramGatewayKey === '' && $submittedBaleBotToken === '' && $submittedRubikaBotToken === '' && $submittedGscClientId === '' && $submittedGscClientSecret === '' && $submittedGscRedirectUri === '') {
                $message = 'تنظیمات اولویت مدل‌ها ذخیره شد؛ کلیدهای قبلی حفظ شدند.';
            }
        }
    }

    $storedKey = app_secret_get('openai_api_key');
    $hasApiKey = trim($storedKey) !== '';
    $storedTelegramGatewayKey = app_secret_get('telegram_gateway_key');
    $hasTelegramGatewayKey = trim($storedTelegramGatewayKey) !== '';
    $storedBaleBotToken = app_secret_get('bale_bot_token');
    $hasBaleBotToken = trim($storedBaleBotToken) !== '';
    $storedRubikaBotToken = app_secret_get('rubika_bot_token');
    $hasRubikaBotToken = trim($storedRubikaBotToken) !== '';
    $storedGscClientId = app_secret_get('gsc_client_id');
    $storedGscClientSecret = app_secret_get('gsc_client_secret');
    $storedGscRedirectUri = app_secret_get('gsc_redirect_uri', 'http://localhost/s/gsc-oauth.php');
} catch (Throwable $e) {
    error_log('[Dashboard settings] ' . $e->getMessage());
    $error = $error !== '' ? $error : 'ذخیره یا دریافت تنظیمات انجام نشد؛ اتصال دیتابیس را بررسی کنید.';
}


$defaultModel = app_secret_get('openai_model', 'gpt-6-luna');
$providers = [];
$providerError = null;
try {
    $settings = new AIProviderSettings();
    $defaultModel = (string)$settings->get('default_model', 'gpt-6-luna');
    $providers = AIProviderFactory::createRouter()->getStatus();
} catch (Throwable $e) {
    $providerError = $e->getMessage();
}
?>

<section class="panel dashboard-admin-panel">
    <h2>تنظیمات سیستم</h2>

    <?php if ($message !== ''): ?>
        <p class="success"><?= e($message) ?></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <p class="notice"><?= e($error) ?></p>
    <?php endif; ?>

    <div class="dashboard-settings-tabs" role="tablist" aria-label="دسته‌بندی تنظیمات">
        <button type="button" class="dashboard-settings-tab is-active" role="tab" aria-selected="true" data-dashboard-tab="ai">هوش مصنوعی</button>
        <button type="button" class="dashboard-settings-tab" role="tab" aria-selected="false" data-dashboard-tab="general">تنظیمات عمومی و اتصالات</button>
    </div>
    <div class="dashboard-settings-tab-panel" data-dashboard-panel="ai">
    <form method="post" class="dashboard-settings-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <h3>اولویت‌بندی مدل‌های هوش مصنوعی</h3>
        <p class="dashboard-openai-model-note">اگر مدل اول به‌دلیل قطعی، محدودیت یا در دسترس نبودن پاسخ ندهد، سیستم خودکار مدل بعدی را امتحان می‌کند. فقط مدل‌های اقتصادی در این فهرست هستند.</p>
        <?php
        $modelPriorityDefaults = ['gpt-6-luna', 'gpt-5.4-mini', 'gpt-4o-mini'];
        $modelPriorityLabels = [
            'gpt-6-luna' => 'GPT-6 Luna — اقتصادی و باکیفیت',
            'gpt-5.4-mini' => 'GPT-5.4 mini — سریع و اقتصادی',
            'gpt-4o-mini' => 'GPT-4o mini — بسیار کم‌هزینه',
        ];
        $modelPriorities = [
            (string) app_secret_get('openai_model_priority_1', $modelPriorityDefaults[0]),
            (string) app_secret_get('openai_model_priority_2', $modelPriorityDefaults[1]),
            (string) app_secret_get('openai_model_priority_3', $modelPriorityDefaults[2]),
        ];
        if (count(array_unique($modelPriorities)) !== 3 || count(array_diff($modelPriorities, array_keys($modelPriorityLabels))) > 0) {
            $modelPriorities = $modelPriorityDefaults;
        }
        ?>
        <?php for ($priorityIndex = 0; $priorityIndex < 3; $priorityIndex++): ?>
            <label for="openai-model-priority-<?= $priorityIndex + 1 ?>">اولویت <?= $priorityIndex + 1 ?></label>
            <select id="openai-model-priority-<?= $priorityIndex + 1 ?>" name="openai_model_priority_<?= $priorityIndex + 1 ?>" class="dashboard-openai-model" dir="ltr">
                <?php foreach ($modelPriorityLabels as $modelId => $modelLabel): ?>
                    <option value="<?= e($modelId) ?>" <?= $modelPriorities[$priorityIndex] === $modelId ? 'selected' : '' ?>><?= e($modelLabel) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endfor; ?>
        <?php
        $taskRoutingDefaults = [
            'title_models' => ['gpt-5-mini', 'gpt-4.1-mini', 'gpt-5.6-luna', 'gpt-4o-mini', 'gpt-6-luna'],
            'description_models' => ['gpt-6-luna', 'gpt-4o-mini', 'gpt-5.6-luna'],
            'title_distribution' => 'round_robin',
            'article_writer_model' => 'default',
            'keyword_model' => 'default',
            'image_prompt_models' => ['gpt-6-luna', 'gpt-4o-mini', 'gpt-5.6-luna'],
        ];
        $taskRouting = $taskRoutingDefaults;
        try {
            $routingStmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key='ai_task_routing' LIMIT 1");
            $routingStmt->execute();
            $savedRouting = json_decode((string)$routingStmt->fetchColumn(), true);
            if (is_array($savedRouting)) $taskRouting = array_merge($taskRoutingDefaults, $savedRouting);
        } catch (Throwable $routingError) { error_log('[AI task routing settings] ' . $routingError->getMessage()); }
        $availableTitleModels = [
            'gpt-5-mini' => 'GPT-5 mini',
            'gpt-4.1-mini' => 'GPT-4.1 mini',
            'gpt-5.6-luna' => 'GPT-5.6 Luna',
            'gpt-4o-mini' => 'GPT-4o mini',
            'gpt-6-luna' => 'GPT-6 Luna',
        ];
        $availableTaskModels = [
            'gpt-4.1' => 'GPT-4.1',
            'gpt-5.4' => 'GPT-5.4',
            'gpt-5.6-terra' => 'GPT-5.6-terra',
            'gpt-5.6-luna' => 'GPT-5.6-luna',
        ];
        $titleModelScores = array_fill_keys(array_keys($availableTitleModels), 50);
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_model_feedback (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,
                topic_id BIGINT UNSIGNED NOT NULL,model_name VARCHAR(120) NOT NULL,slot VARCHAR(16) NOT NULL,
                feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),
                UNIQUE KEY uq_model_title_feedback(user_id,topic_id,slot,feedback_type),
                KEY idx_model_title_feedback(user_id,model_name,slot,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $scoreStmt = $pdo->query("SELECT model_name, SUM(score) AS earned_score FROM content_operation_model_feedback GROUP BY model_name");
            foreach ($scoreStmt->fetchAll(PDO::FETCH_ASSOC) as $scoreRow) {
                $modelName = (string)($scoreRow['model_name'] ?? '');
                if (array_key_exists($modelName, $titleModelScores)) $titleModelScores[$modelName] = max(0, 50 + (int)($scoreRow['earned_score'] ?? 0));
            }
        } catch (Throwable $scoreError) { error_log('[Title model scores] ' . $scoreError->getMessage()); }
        $selectedTitleModels = array_values(array_filter(array_keys($availableTitleModels), static fn(string $modelId): bool => ($titleModelScores[$modelId] ?? 50) > 0));
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_output_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(24) NOT NULL,model_name VARCHAR(120) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,output_hash CHAR(64) NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_output_feedback(user_id,topic_id,slot,model_name,feedback_type,output_hash),KEY idx_output_model_score(model_name,slot,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $outputTitleScores=$pdo->query("SELECT model_name,SUM(score) AS earned_score FROM content_operation_output_feedback WHERE slot IN ('article','social') GROUP BY model_name");
            foreach($outputTitleScores->fetchAll(PDO::FETCH_ASSOC) as $scoreRow){$modelName=(string)($scoreRow['model_name']??'');if(array_key_exists($modelName,$titleModelScores))$titleModelScores[$modelName]=max(0,$titleModelScores[$modelName]+(int)($scoreRow['earned_score']??0));}
            $selectedTitleModels=array_values(array_filter(array_keys($availableTitleModels),static fn(string $modelId):bool=>($titleModelScores[$modelId]??40)>0));
        } catch(Throwable $outputScoreError){error_log('[Output title model scores] '.$outputScoreError->getMessage());}
        $availableDescriptionModels = [
            'gpt-6-luna' => 'GPT-6 Luna',
            'gpt-4o-mini' => 'GPT-4o mini',
            'gpt-5.6-luna' => 'GPT-5.6 Luna',
        ];
        $descriptionScores = array_fill_keys(array_keys($availableDescriptionModels), 50);
        $selectedDescriptionModels = array_values(array_filter($taskRouting['description_models'] ?? array_keys($availableDescriptionModels), static fn($model) => is_string($model) && array_key_exists($model, $availableDescriptionModels)));
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_description_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,model_name VARCHAR(120) NOT NULL,feedback_type VARCHAR(16) NOT NULL,score SMALLINT NOT NULL DEFAULT 0,original_text TEXT NULL,edited_text TEXT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id),KEY idx_description_model_score(model_name,created_at),KEY idx_description_examples(feedback_type,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $descriptionScoreStmt = $pdo->query("SELECT model_name,SUM(score) AS earned_score FROM content_operation_description_feedback GROUP BY model_name");
            foreach ($descriptionScoreStmt->fetchAll(PDO::FETCH_ASSOC) as $scoreRow) { $modelName=(string)($scoreRow['model_name']??''); if(array_key_exists($modelName,$descriptionScores)) $descriptionScores[$modelName]=max(0,50+(int)($scoreRow['earned_score']??0)); }
        } catch (Throwable $scoreError) { error_log('[Social description model scores] '.$scoreError->getMessage()); }
        $selectedDescriptionModels = array_values(array_filter($selectedDescriptionModels, static fn(string $modelId): bool => ($descriptionScores[$modelId] ?? 50) > 0));
        $availableImagePromptModels=['gpt-6-luna'=>'GPT-6 Luna','gpt-4o-mini'=>'GPT-4o mini','gpt-5.6-luna'=>'GPT-5.6 Luna'];
        $imagePromptScores=array_fill_keys(array_keys($availableImagePromptModels),50);
        $selectedImagePromptModels=array_values(array_filter($taskRouting['image_prompt_models']??array_keys($availableImagePromptModels),static fn($model)=>is_string($model)&&array_key_exists($model,$availableImagePromptModels)));
        try{$promptScoreStmt=$pdo->query("SELECT model_name,SUM(score) AS earned_score FROM content_operation_output_feedback WHERE slot IN ('prompt_article','prompt_social') GROUP BY model_name");foreach($promptScoreStmt->fetchAll(PDO::FETCH_ASSOC) as $scoreRow){$modelName=(string)($scoreRow['model_name']??'');if(array_key_exists($modelName,$imagePromptScores))$imagePromptScores[$modelName]=max(0,50+(int)($scoreRow['earned_score']??0));}}catch(Throwable $promptScoreError){error_log('[Image prompt model scores] '.$promptScoreError->getMessage());}
        $selectedImagePromptModels=array_values(array_filter($selectedImagePromptModels,static fn(string $modelId):bool=>($imagePromptScores[$modelId]??40)>0));
        $availableImageSelectorModels=['gpt-6-luna'=>'GPT-6 Luna','gpt-4o-mini'=>'GPT-4o mini','gpt-5.6-luna'=>'GPT-5.6 Luna'];
        $imageSelectorScores=array_fill_keys(array_keys($availableImageSelectorModels),50);
        try{$pdo->exec("CREATE TABLE IF NOT EXISTS content_operation_image_selector_feedback (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,operation_id BIGINT UNSIGNED NOT NULL,topic_id BIGINT UNSIGNED NOT NULL,slot VARCHAR(16) NOT NULL,model_name VARCHAR(120) NOT NULL,replacement_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,score SMALLINT NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_image_selector_topic(user_id,topic_id),KEY idx_image_selector_model(model_name,created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");$selectorScoreStmt=$pdo->query("SELECT model_name,SUM(score) AS earned_score FROM content_operation_image_selector_feedback GROUP BY model_name");foreach($selectorScoreStmt->fetchAll(PDO::FETCH_ASSOC) as $scoreRow){$modelName=(string)($scoreRow['model_name']??'');if(array_key_exists($modelName,$imageSelectorScores))$imageSelectorScores[$modelName]=max(0,50+(int)($scoreRow['earned_score']??0));}}catch(Throwable $selectorScoreError){error_log('[Image selector model scores] '.$selectorScoreError->getMessage());}

        ?>
        <div class="ai-task-routing-settings">
            <h3>تخصیص مدل به وظایف محتوا</h3>
            <p class="dashboard-openai-model-note">امتیاز پایه هر مدل ۵۰ است؛ رفرش تیتر یک امتیاز منفی، پذیرش بدون ویرایش یک امتیاز مثبت و ویرایش دستی خنثی است. مدل‌های امتیازبالاتر سهم بیشتری از تولید می‌گیرند و مدل با امتیاز صفر از چرخه حذف می‌شود. مدل‌های آزمایشی gpt-4.1 و o3 در تولید واقعی استفاده نمی‌شوند.</p>
            <strong>امتیاز مدل‌های تولید تیتر مقاله و سوشال</strong>
            <div class="ai-task-model-options">
                <?php foreach ($availableTitleModels as $modelId => $modelLabel): ?>
                    <label class="ai-task-model-option" style="display:flex;justify-content:space-between;gap:12px;opacity:<?= ($titleModelScores[$modelId] ?? 50) > 0 ? '1' : '.55' ?>">
                        <span dir="ltr"><?= e($modelLabel) ?></span>
                        <strong><?= (int)($titleModelScores[$modelId] ?? 50) ?> امتیاز<?= ($titleModelScores[$modelId] ?? 50) <= 0 ? ' · حذف‌شده' : '' ?></strong>
                    </label>
                <?php endforeach; ?>
            </div>
            <h3>توضیح کوتاه سوشال</h3>
            <p class="dashboard-openai-model-note">مدل‌های زیر به‌صورت تصادفی و متناسب با امتیازشان توضیح کوتاه تولید می‌کنند. امتیاز پایه هر مدل ۵۰ است؛ رفرش یک امتیاز منفی، پذیرش متن بدون ویرایش یک امتیاز مثبت و ویرایش دستی بدون تغییر امتیاز است. امتیاز این بخش مستقل از تیترهاست و مدل با امتیاز صفر از چرخه خارج می‌شود.</p>
            <div class="ai-task-model-options">
                <?php foreach ($availableDescriptionModels as $modelId => $modelLabel): ?>
                    <label class="ai-task-model-option" style="display:flex;justify-content:space-between;gap:12px;opacity:<?= ($descriptionScores[$modelId] ?? 50) > 0 ? '1' : '.55' ?>">
                        <span><input type="checkbox" name="description_models[]" value="<?= e($modelId) ?>" <?= in_array($modelId, $selectedDescriptionModels, true) ? 'checked' : '' ?> <?= ($descriptionScores[$modelId] ?? 50) <= 0 ? 'disabled' : '' ?>> <b dir="ltr"><?= e($modelLabel) ?></b></span>
                        <strong><?= (int)($descriptionScores[$modelId] ?? 50) ?> امتیاز<?= ($descriptionScores[$modelId] ?? 50) <= 0 ? ' · حذف‌شده' : '' ?></strong>
                    </label>
                <?php endforeach; ?>
            </div>
            <h3>انتخاب تصاویر مرجع</h3>
            <p class="dashboard-openai-model-note">در اولین جایگزینی، سه مدل به‌صورت هم‌زمان تصاویر بانک اختصاصی کاربر را بررسی می‌کنند و مدل برنده برای همان موضوع ثابت می‌ماند. یک بار جایگزینی دستی امتیاز ندارد؛ از دومین جایگزینی در همان موضوع، فقط یک امتیاز منفی ثبت می‌شود. پس از آن همان مدل ادامه می‌دهد و مدل جایگزین نمی‌شود. امتیاز این بخش مستقل از تیتر و پرامپت است.</p>
            <div class="ai-task-model-options">
                <?php foreach ($availableImageSelectorModels as $modelId => $modelLabel): ?>
                    <label class="ai-task-model-option" style="display:flex;justify-content:space-between;gap:12px">
                        <span dir="ltr"><?= e($modelLabel) ?></span>
                        <strong><?= (int)($imageSelectorScores[$modelId] ?? 50) ?> امتیاز</strong>
                    </label>
                <?php endforeach; ?>
            </div>
            <h3>پرامپت تصویر وردپرس و سوشال</h3>
            <p class="dashboard-openai-model-note">مدل‌های این بخش فقط برای بازتولید پرامپت تصویر استفاده می‌شوند و امتیازشان از تیتر و توضیح کوتاه مستقل است. رفرش خروجی یک امتیاز منفی و پذیرش بدون ویرایش یک امتیاز مثبت ثبت می‌کند؛ ویرایش دستی امتیاز ندارد.</p>
            <div class="ai-task-model-options">
                <?php foreach ($availableImagePromptModels as $modelId => $modelLabel): ?>
                    <label class="ai-task-model-option" style="display:flex;justify-content:space-between;gap:12px;opacity:<?= ($imagePromptScores[$modelId] ?? 50) > 0 ? '1' : '.55' ?>">
                        <span><input type="checkbox" name="image_prompt_models[]" value="<?= e($modelId) ?>" <?= in_array($modelId, $selectedImagePromptModels, true) ? 'checked' : '' ?> <?= ($imagePromptScores[$modelId] ?? 50) <= 0 ? 'disabled' : '' ?>> <b dir="ltr"><?= e($modelLabel) ?></b></span>
                        <strong><?= (int)($imagePromptScores[$modelId] ?? 50) ?> امتیاز<?= ($imagePromptScores[$modelId] ?? 50) <= 0 ? ' · حذف‌شده' : '' ?></strong>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="dashboard-ai-score-reset">
                <p>اگر در دوره آزمایشی امتیازها اشتباه تغییر کردند، همه مدل‌ها را به امتیاز پایه ۵۰ برگردان.</p>
                <button type="submit" formaction="index.php?module=dashboard" formmethod="post" name="action" value="reset_ai_model_scores" class="button-secondary" onclick="return confirm('امتیاز تمام مدل‌های هوش مصنوعی به ۵۰ برگردد؟ تاریخچه امتیازدهی فعلی پاک می‌شود.');">بازنشانی موقت امتیاز همه مدل‌ها به ۵۰</button>
            </div>
            <label for="article-writer-model">مدل نوشتن مقاله کامل</label>
            <select id="article-writer-model" name="article_writer_model" class="dashboard-openai-model" dir="ltr">
                <option value="default" <?= ($taskRouting['article_writer_model'] ?? 'default') === 'default' ? 'selected' : '' ?>>استفاده از مدل پیش‌فرض فعلی سیستم</option>
                <?php foreach ($availableTaskModels as $modelId => $modelLabel): ?>
                    <option value="<?= e($modelId) ?>" <?= ($taskRouting['article_writer_model'] ?? 'default') === $modelId ? 'selected' : '' ?>><?= e($modelLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="keyword-model">مدل تولید کلمات کلیدی</label>
            <select id="keyword-model" name="keyword_model" class="dashboard-openai-model" dir="ltr">
                <option value="default" <?= ($taskRouting['keyword_model'] ?? 'default') === 'default' ? 'selected' : '' ?>>استفاده از مدل پیش‌فرض فعلی سیستم</option>
                <?php foreach ($availableTaskModels as $modelId => $modelLabel): ?>
                    <option value="<?= e($modelId) ?>" <?= ($taskRouting['keyword_model'] ?? 'default') === $modelId ? 'selected' : '' ?>><?= e($modelLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" formaction="index.php?module=dashboard" formmethod="post" name="action" value="save_ai_routing">ذخیره تنظیمات تخصیص مدل‌ها</button>
        </div>

        <h3>کلید OpenAI</h3>
        <div class="api-key-field">
            <input id="openai-api-key" name="openai_api_key" type="password"
                   value="<?= e($storedKey) ?>" autocomplete="off"
                   spellcheck="false" placeholder="کلید API را وارد کنید">
            <button type="button" id="toggle-api-key" class="api-key-toggle" aria-label="نمایش کلید API" title="نمایش یا مخفی کردن کلید">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                </svg>
            </button>
        </div>
        <div class="dashboard-openai-actions">
            <button type="submit">ذخیره کلید API</button>
            <button type="button" id="test-api-button">تست اتصال API</button>
        </div>
        <p id="api-test-result" role="status" aria-live="polite"></p>
    </form>
    </div>
    <div class="dashboard-settings-tab-panel" data-dashboard-panel="general" hidden>
    <form method="post" class="dashboard-settings-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <h3>اتصال تلگرام</h3>
        <div class="api-key-field">
    <input id="telegram-gateway-key" name="telegram_gateway_key" type="password"
           value="<?= e($storedTelegramGatewayKey) ?>" autocomplete="new-password" spellcheck="false"
           placeholder="<?= $hasTelegramGatewayKey ? 'کلید ثبت شده؛ برای تغییر، کلید جدید وارد کن' : 'مقدار Secret با نام GATEWAY_KEY در Cloudflare' ?>">
    <button type="button" id="toggle-telegram-gateway-key"
            class="api-key-toggle" aria-label="نمایش کلید" title="نمایش یا مخفی کردن کلید">
        <svg viewBox="0 0 24 24" width="20" height="20" fill="none"
             stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
    </button>
</div>
        <button type="submit">ذخیره تنظیمات تلگرام</button>
    </form>

    <form method="post" class="dashboard-settings-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <h3>اتصال بله</h3>
        <div class="api-key-field">
            <input id="bale-bot-token" name="bale_bot_token" type="password"
                   value="<?= e($storedBaleBotToken) ?>" autocomplete="new-password" spellcheck="false"
                   placeholder="<?= $hasBaleBotToken ? 'توکن ثبت شده؛ برای تغییر، توکن جدید وارد کن' : 'توکن دریافتی از بله' ?>">
            <button type="button" id="toggle-bale-bot-token" class="api-key-toggle"
                    aria-label="نمایش یا مخفی کردن توکن بله" title="نمایش یا مخفی کردن توکن">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                </svg>
            </button>
        </div>
        <button type="submit">ذخیره توکن بله</button>
    </form>

    <form method="post" class="dashboard-settings-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
<h3>اتصال روبیکا</h3>
        <div class="api-key-field">
            <input id="rubika-bot-token" name="rubika_bot_token" type="password"
                   value="<?= e($storedRubikaBotToken) ?>" autocomplete="new-password" spellcheck="false"
                   placeholder="<?= $hasRubikaBotToken ? 'توکن ثبت شده؛ برای تغییر توکن جدید وارد کن' : 'توکن دریافتی از BotFather روبیکا' ?>">
            <button type="button" id="toggle-rubika-bot-token" class="api-key-toggle"
                    aria-label="نمایش یا مخفی کردن توکن روبیکا" title="نمایش یا مخفی کردن توکن">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                </svg>
            </button>
        </div>
        <button type="submit">ذخیره توکن روبیکا</button>
    </form>

    <form method="post" class="dashboard-settings-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <h3>اتصال Google Search Console — Kaveh AI</h3>
        <label for="gsc-client-id">Client ID</label>
        <input id="gsc-client-id" name="gsc_client_id" type="text" dir="ltr" value="<?= e($storedGscClientId) ?>" autocomplete="off" spellcheck="false" placeholder="شناسه OAuth Client">
        <label for="gsc-client-secret">Client Secret</label>
        <div class="api-key-field">
            <input id="gsc-client-secret" name="gsc_client_secret" type="password" dir="ltr" value="<?= e($storedGscClientSecret) ?>" autocomplete="new-password" spellcheck="false" placeholder="Secret جدید OAuth">
            <button type="button" id="toggle-gsc-client-secret" class="api-key-toggle" aria-label="نمایش یا مخفی کردن Client Secret" title="نمایش یا مخفی کردن Secret">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            </button>
        </div>
        <label for="gsc-redirect-uri">Authorized Redirect URI</label>
        <input id="gsc-redirect-uri" name="gsc_redirect_uri" type="url" dir="ltr" value="<?= e($storedGscRedirectUri) ?>" placeholder="http://localhost/s/gsc-oauth.php">
        <button type="submit">ذخیره تنظیمات Google Search Console</button>
        <p>اطلاعات به‌صورت رمزنگاری‌شده در فضای خصوصی سرور ذخیره می‌شوند.</p>
    </form>
    <section class="dashboard-backup-settings">
        <h3>پشتیبان‌گیری کامل</h3>
        <p>دریافت فایل ZIP شامل تمام فایل‌های پروژه و خروجی کامل دیتابیس.</p>
        <form method="post" action="backup.php" class="dashboard-backup-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button type="submit">دریافت بکاپ کامل ZIP</button>
        </form>
    </section>
    </div>


</section>



<script>
(function () {
    var tabButtons = document.querySelectorAll('[data-dashboard-tab]');
    var tabPanels = document.querySelectorAll('[data-dashboard-panel]');
    tabButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            var selected = button.getAttribute('data-dashboard-tab');
            tabButtons.forEach(function (item) {
                var active = item === button;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            tabPanels.forEach(function (panel) {
                panel.hidden = panel.getAttribute('data-dashboard-panel') !== selected;
            });
        });
    });
    var keyInput = document.getElementById('openai-api-key');
    var toggle = document.getElementById('toggle-api-key');
    if (keyInput && toggle) {
        toggle.addEventListener('click', function () {
            var show = keyInput.type === 'password';
            keyInput.type = show ? 'text' : 'password';
            toggle.setAttribute('aria-label', show ? 'مخفی کردن کلید API' : 'نمایش کلید API');
            var icon = toggle.querySelector('svg');
            if (icon) icon.innerHTML = show
                ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a16 16 0 0 1-3.1 3.9"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10 10 0 0 0 4-.8"/>'
                : '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
        });
    }

    var gatewayInput = document.getElementById('telegram-gateway-key');
var gatewayToggle = document.getElementById('toggle-telegram-gateway-key');

if (gatewayInput && gatewayToggle) {
    gatewayToggle.addEventListener('click', function () {
        var show = gatewayInput.type === 'password';
        gatewayInput.type = show ? 'text' : 'password';

        gatewayToggle.setAttribute(
            'aria-label',
            show ? 'مخفی کردن کلید' : 'نمایش کلید'
        );

        var gatewayIcon = gatewayToggle.querySelector('svg');
        if (gatewayIcon) gatewayIcon.innerHTML = show
            ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a16 16 0 0 1-3.1 3.9"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10 10 0 0 0 4-.8"/>'
            : '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
    });
}


    var baleInput = document.getElementById('bale-bot-token');
    var baleToggle = document.getElementById('toggle-bale-bot-token');
    if (baleInput && baleToggle) {
        baleToggle.addEventListener('click', function () {
            var show = baleInput.type === 'password';
            baleInput.type = show ? 'text' : 'password';
            baleToggle.setAttribute('aria-label', show ? 'مخفی کردن توکن بله' : 'نمایش توکن بله');
            var icon = baleToggle.querySelector('svg');
            if (icon) icon.innerHTML = show
                ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a16 16 0 0 1-3.1 3.9"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10 10 0 0 0 4-.8"/>'
                : '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
        });
    }

    var rubikaInput = document.getElementById('rubika-bot-token');
    var rubikaToggle = document.getElementById('toggle-rubika-bot-token');
    if (rubikaInput && rubikaToggle) {
        rubikaToggle.addEventListener('click', function () {
            var show = rubikaInput.type === 'password';
            rubikaInput.type = show ? 'text' : 'password';
            rubikaToggle.setAttribute('aria-label', show ? 'مخفی کردن توکن روبیکا' : 'نمایش توکن روبیکا');
            var icon = rubikaToggle.querySelector('svg');
            if (icon) icon.innerHTML = show
                ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>'
                : '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>';
        });
    }

    var gscSecretInput = document.getElementById('gsc-client-secret');
    var gscSecretToggle = document.getElementById('toggle-gsc-client-secret');
    if (gscSecretInput && gscSecretToggle) {
        gscSecretToggle.addEventListener('click', function () {
            var show = gscSecretInput.type === 'password';
            gscSecretInput.type = show ? 'text' : 'password';
            gscSecretToggle.setAttribute('aria-label', show ? 'مخفی کردن Client Secret' : 'نمایش Client Secret');
        });
    }

    var button = document.getElementById('test-api-button');
    var result = document.getElementById('api-test-result');
    if (!button || !result) return;
    button.addEventListener('click', function () {
        button.disabled = true;
        result.textContent = 'در حال بررسی اتصال...';
        fetch('modules/dashboard/test_connection_web.php', {
            method: 'POST',
            cache: 'no-store',
            credentials: 'same-origin',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json'},
            body: JSON.stringify({csrf_token: <?= json_encode(csrf_token()) ?>})
        })
        .then(function (response) {
            return response.json().then(function (data) {
                return {ok: response.ok, data: data};
            });
        })
        .then(function (response) {
            result.textContent = (response.ok && response.data.success ? 'موفق: ' : 'خطا: ')
                + (response.data.message || 'اتصال برقرار نشد.');
            var oldList = document.getElementById('api-model-test-list');
            if (oldList) oldList.remove();
            if (Array.isArray(response.data.models) && response.data.models.length) {
                var list = document.createElement('div');
                list.id = 'api-model-test-list';
                list.className = 'api-model-test-list';
                response.data.models.forEach(function (model) {
                    var row = document.createElement('div');
                    row.className = 'api-model-test-item ' + (model.available ? 'is-available' : 'is-unavailable');
                    var name = document.createElement('span');
                    name.className = 'api-model-test-name';
                    name.textContent = model.id;
                    var status = document.createElement('strong');
                    status.className = 'api-model-test-status';
                    status.textContent = model.available ? 'متصل و در دسترس' : 'در دسترس نیست';
                    row.appendChild(name);
                    row.appendChild(status);
                    list.appendChild(row);
                });
                result.insertAdjacentElement('afterend', list);
            }
        })
        .catch(function () {
            result.textContent = 'خطا در دریافت پاسخ؛ مسیر فایل و تنظیمات سرور را بررسی کن.';
        })
        .finally(function () { button.disabled = false; });
    });
})();
</script>
