<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
require dirname(__DIR__) . '/config/production.php';
require dirname(__DIR__) . '/config/scene_run.php';
require dirname(__DIR__) . '/config/postprocess.php';
session_name('h3studio');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();

$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function workflow_prefix_video_outputs_by_day(array $workflow): array
{
    $zone = new DateTimeZone((string) app_config()['timezone']);
    $day = (new DateTimeImmutable('now', $zone))->format('Y-m-d');
    foreach ($workflow as &$node) {
        if (!is_array($node) || !in_array((string)($node['class_type'] ?? ''), ['VHS_VideoCombine', 'SaveVideo'], true)) continue;
        if (!isset($node['inputs']) || !is_array($node['inputs']) || !array_key_exists('filename_prefix', $node['inputs'])) continue;
        $prefix = trim(str_replace('\\', '/', (string)$node['inputs']['filename_prefix']));
        $prefix = trim((string)preg_replace('#/+#', '/', $prefix), '/');
        if ($prefix === '') $prefix = 'H3Studio';
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}(?:\\/|$)/', $prefix)) {
            $prefix = preg_replace('/^\\d{4}-\\d{2}-\\d{2}/', $day, $prefix, 1);
        } else {
            $prefix = $day . '/' . $prefix;
        }
        $node['inputs']['filename_prefix'] = $prefix;
    }
    unset($node);
    return $workflow;
}

function ensure_builtin_workflow_templates(): void
{
    $builtins = [
        ['minimax_h3_t2v_api.json', 'MiniMax H3 本地文生视频', '无参考图，由本地 H3 生成画面与原生音频。适合纯提示词任务；自动适配工作台分辨率、Seed 和时长。'],
        ['minimax_h3_i2v_api.json', 'MiniMax H3 本地图生视频', '使用上传的首张图片作为首帧参考，由本地 H3 生成画面与原生音频。自动适配工作台分辨率、Seed 和时长。'],
        ['minimax_h3_i2v_guide_api.json', 'MiniMax H3 图生视频 · 中段关键帧锚定', '上传首帧和一张完整场景关键帧，在指定秒数锚定人物、环境与关键道具；要求 AISERVER 的 ComfyUI 支持 MiniMaxH3AddGuide。'],
        ['z_image_turbo_t2i_api.json', 'Z-Image Turbo 文生图', '使用本地 Z-Image Turbo INT8 根据提示词生成单张图片。支持画幅尺寸、采样步数和 Seed。', 'text_to_image'],
        ['z_image_turbo_i2i_api.json', 'Z-Image Turbo 图生图', '上传一张参考图并结合提示词进行重绘；可调整重绘幅度、输出像素和 Seed。', 'image_to_image'],
    ];
    $check = db()->prepare('SELECT id FROM workflow_templates WHERE name=? LIMIT 1');
    $insert = db()->prepare('INSERT INTO workflow_templates(name,category,description,workflow_json,defaults_json) VALUES(?,?,?,?,?)');
    foreach ($builtins as $builtin) {
        $check->execute([$builtin[1]]);
        if ($check->fetchColumn()) continue;
        $path = dirname(__DIR__) . '/database/workflows/' . $builtin[0];
        if (!is_file($path) || !is_readable($path)) continue;
        $workflow = json_decode((string) file_get_contents($path), true);
        if (!is_array($workflow) || !$workflow) continue;
        $json = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $category = $builtin[3] ?? 'video';
        if ($json !== false) $insert->execute([$builtin[1], $category, $builtin[2], $json, '{}']);
    }
}

function normalize_speaker_plan($raw): array
{
    if (!is_array($raw)) return ['speakers'=>[], 'lines'=>[]];
    $rawSpeakers = is_array($raw['speakers'] ?? null) ? array_slice($raw['speakers'], 0, 6) : [];
    $speakers = []; $seen = [];
    foreach ($rawSpeakers as $speaker) {
        if (!is_array($speaker)) continue;
        $id = strtoupper(trim((string)($speaker['id'] ?? '')));
        $name = trim(strip_tags((string)($speaker['name'] ?? '')));
        $age = (int)($speaker['age'] ?? 0);
        $gender = (string)($speaker['gender'] ?? '');
        $voice = trim(strip_tags((string)($speaker['voice'] ?? '')));
        if (!preg_match('/^S[1-6]$/', $id) || isset($seen[$id])) continue;
        if ($name === '' || mb_strlen($name) > 80 || $age < 1 || $age > 120 || !in_array($gender, ['女','男','未指定'], true) || $voice === '' || mb_strlen($voice) > 80) continue;
        $seen[$id] = true;
        $speakers[$id] = ['id'=>$id,'name'=>$name,'age'=>$age,'gender'=>$gender,'voice'=>$voice];
    }
    $rawLines = is_array($raw['lines'] ?? null) ? array_slice($raw['lines'], 0, 20) : [];
    $lines = [];
    foreach ($rawLines as $line) {
        if (!is_array($line)) continue;
        $id = strtoupper(trim((string)($line['speaker_id'] ?? '')));
        $text = trim(strip_tags((string)($line['text'] ?? '')));
        $shot = trim(strip_tags((string)($line['shot'] ?? '')));
        if ($text === '') continue;
        if (!isset($speakers[$id])) throw new InvalidArgumentException('每句对白都必须分配给一位已填写姓名、年龄、性别与声线的角色。');
        if (mb_strlen($text) > 500 || mb_strlen($shot) > 160) throw new InvalidArgumentException('单句台词最多 500 字，画面提示最多 160 字。');
        $lines[] = ['speaker_id'=>$id,'text'=>$text,'shot'=>$shot];
    }
    return ['speakers'=>array_values($speakers),'lines'=>$lines];
}

function speaker_plan_prompt(array $plan): string
{
    if (empty($plan['lines']) || empty($plan['speakers'])) return '';
    $map = [];
    foreach ($plan['speakers'] as $speaker) {
        $map[$speaker['id']] = $speaker;
    }
    $parts = ["\n对白角色与声线映射（制作指令，不可念出）："];
    foreach ($plan['speakers'] as $speaker) {
        $parts[] = $speaker['id'] . ' = ' . $speaker['name'] . '，' . $speaker['age'] . '岁，' . $speaker['gender'] . '，固定使用' . $speaker['voice'] . '。';
    }
    $parts[] = '对白逐句执行：严格按下列顺序。每一行单独切到指定说话人；画面中只允许该说话人开口，其他人物闭嘴聆听。只逐字说出引号内台词，不增词、不换人、不串声线；角色编号、姓名和制作说明都不能念出来。';
    foreach ($plan['lines'] as $i => $line) {
        $speaker = $map[$line['speaker_id']];
        $extra = $line['shot'] !== '' ? ' 画面：' . $line['shot'] . '。' : '';
        $parts[] = '对白镜头 ' . ($i + 1) . '：只显示 ' . $speaker['name'] . '（' . $speaker['gender'] . '，' . $speaker['voice'] . '）说话。' . $extra . ' 台词（普通话）：“' . $line['text'] . '”';
    }
    $parts[] = '未列入对白表的角色全程不发声；不得出现含糊人声、群众声、哼唱或额外台词。每句结束后说话人闭嘴，保留环境音。';
    return "\n" . implode("\n", $parts);
}

function normalize_external_task_timestamp($value): ?string
{
    if (!is_string($value) || trim($value) === '') return null;
    $raw = trim($value);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d H:i:s') !== $raw) return null;
    return $raw;
}

function ensure_voice_generation_table(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS voice_generations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        generation_code VARCHAR(48) NOT NULL,
        voice_profile_id BIGINT UNSIGNED NULL,
        voice_name VARCHAR(120) NOT NULL,
        text_content TEXT NOT NULL,
        language VARCHAR(40) NOT NULL DEFAULT '普通话',
        emotion VARCHAR(40) NOT NULL DEFAULT '自然',
        speed VARCHAR(20) NOT NULL DEFAULT '标准',
        status VARCHAR(20) NOT NULL DEFAULT 'queued',
        audio_path VARCHAR(500) NULL,
        error_text TEXT NULL,
        started_at DATETIME NULL,
        finished_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_voice_generation_code (generation_code),
        KEY ix_voice_generation_status_created (status, created_at),
        KEY ix_voice_generation_profile (voice_profile_id),
        CONSTRAINT fk_voice_generation_profile FOREIGN KEY (voice_profile_id) REFERENCES voice_profiles(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $column = db()->query("SHOW COLUMNS FROM voice_generations LIKE 'generation_code'")->fetch();
    if ($column && preg_match('/^char\\(/i', (string)$column['Type'])) {
        db()->exec('ALTER TABLE voice_generations MODIFY generation_code VARCHAR(48) NOT NULL');
    }
}

function ensure_task_code_column(): void
{
    static $done = false;
    if ($done) return;
    $pdo = db();
    $lock = (int)$pdo->query("SELECT GET_LOCK('h3studio_task_schema_v2', 15)")->fetchColumn();
    if ($lock !== 1) throw new RuntimeException('任务档案数据库结构迁移锁定失败');
    try {
        $column = $pdo->query("SHOW COLUMNS FROM tasks LIKE 'task_code'")->fetch();
        if ($column && preg_match('/^char\(/i', (string)$column['Type'])) {
            $pdo->exec('ALTER TABLE tasks MODIFY task_code VARCHAR(48) NOT NULL');
        }
        $columns = [
            'source' => "ALTER TABLE tasks ADD COLUMN source VARCHAR(24) NOT NULL DEFAULT 'studio' AFTER task_code",
            'task_type' => "ALTER TABLE tasks ADD COLUMN task_type VARCHAR(16) NOT NULL DEFAULT 'video' AFTER source",
            'external_request_id' => 'ALTER TABLE tasks ADD COLUMN external_request_id VARCHAR(128) DEFAULT NULL AFTER task_type',
            'external_product_id' => 'ALTER TABLE tasks ADD COLUMN external_product_id BIGINT UNSIGNED DEFAULT NULL AFTER external_request_id',
            'external_product_title' => "ALTER TABLE tasks ADD COLUMN external_product_title VARCHAR(255) NOT NULL DEFAULT '' AFTER external_product_id",
        ];
        foreach ($columns as $name => $ddl) {
            $column = $pdo->query('SHOW COLUMNS FROM tasks LIKE ' . $pdo->quote($name))->fetch();
            if (!$column) $pdo->exec($ddl);
        }
        $index = $pdo->query("SHOW INDEX FROM tasks WHERE Key_name='ix_task_type_source_created'")->fetch();
        if (!$index) $pdo->exec('ALTER TABLE tasks ADD KEY ix_task_type_source_created (task_type, source, created_at)');
        $index = $pdo->query("SHOW INDEX FROM tasks WHERE Key_name='uq_task_external_request'")->fetch();
        if (!$index) $pdo->exec('ALTER TABLE tasks ADD UNIQUE KEY uq_task_external_request (source, external_request_id)');
        $done = true;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('h3studio_task_schema_v2')");
    }
}

function ensure_task_dub_table(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS task_dubs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        task_id BIGINT UNSIGNED NOT NULL,
        line_text TEXT NOT NULL,
        voice_profile_id BIGINT UNSIGNED NULL,
        mode VARCHAR(16) NOT NULL DEFAULT 'voiceover',
        status VARCHAR(24) NOT NULL DEFAULT 'queued',
        output_path VARCHAR(500) NULL,
        error_text TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        finished_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY ix_task_dub_task (task_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function dub_worker_command(int $id): string
{
    $php = PHP_BINDIR . '/php';
    if (!is_executable($php)) $php = PHP_BINARY;
    $script = dirname(__DIR__) . '/bin/process-shot-dub.php';
    $log = dirname(__DIR__) . '/storage/shot-dub.log';
    return 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $id . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
}

function voice_worker_command(int $id): string
{
    $php = PHP_BINDIR . '/php';
    if (!is_executable($php)) $php = PHP_BINARY;
    $script = dirname(__DIR__) . '/bin/process-voice-generation.php';
    $log = dirname(__DIR__) . '/storage/voice-generation.log';
    return 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $id . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
}

function osd_worker_command(int $id): string
{
    $php = PHP_BINDIR . '/php';
    if (!is_executable($php)) $php = PHP_BINARY;
    $script = dirname(__DIR__) . '/bin/process-cctv-osd.php';
    $log = dirname(__DIR__) . '/storage/cctv-osd.log';
    return 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $id . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
}

function normalize_osd_clock(array $data): ?array
{
    $era=(string)($data['era']??'');
    if($era==='custom'){$label=trim((string)($data['custom_label']??''));$hour=filter_var($data['hour']??null,FILTER_VALIDATE_INT);$minute=filter_var($data['minute']??null,FILTER_VALIDATE_INT);if($label===''||mb_strlen($label)>40||preg_match('/[\r\n%]/u',$label)||strpos($label,'\\')!==false||$hour===false||$minute===false||$hour<0||$hour>23||$minute<0||$minute>59)return null;return ['era'=>'custom','custom_label'=>$label,'hour'=>$hour,'minute'=>$minute,'date_time'=>$label.' '.sprintf('%02d:%02d',$hour,$minute),'date_time_epoch'=>$hour*3600+$minute*60];}
    if(!in_array($era,['ce','bce','prehistoric'],true))return null;
    foreach(['year','month','day','hour','minute']as$key){$value=filter_var($data[$key]??null,FILTER_VALIDATE_INT);if($value===false||$value===null)return null;$$key=(int)$value;}
    if($year<1||$year>100000||$month<1||$month>12||$hour<0||$hour>23||$minute<0||$minute>59)return null;
    $astronomicalYear=$era==='ce'?$year:1-$year;
    $leap=$astronomicalYear%4===0&&($astronomicalYear%100!==0||$astronomicalYear%400===0);
    $monthDays=[31,$leap?29:28,31,30,31,30,31,31,30,31,30,31];
    if($day<1||$day>$monthDays[$month-1])return null;
    $adjustedYear=$astronomicalYear-($month<=2?1:0);$cycle=(int)floor($adjustedYear/400);$yearOfCycle=$adjustedYear-$cycle*400;
    $shiftedMonth=$month+($month>2?-3:9);$dayOfYear=(int)floor((153*$shiftedMonth+2)/5)+$day-1;
    $dayOfCycle=$yearOfCycle*365+(int)floor($yearOfCycle/4)-(int)floor($yearOfCycle/100)+$dayOfYear;
    $days=$cycle*146097+$dayOfCycle-719468;$epoch=$days*86400+$hour*3600+$minute*60;
    $eraLabel=$era==='bce'?'公元前':($era==='prehistoric'?'史前':'公元');
    return ['era'=>$era,'year'=>$year,'month'=>$month,'day'=>$day,'hour'=>$hour,'minute'=>$minute,'date_time'=>$eraLabel.$year.'年'.sprintf('%02d月%02d日 %02d:%02d',$month,$day,$hour,$minute),'date_time_epoch'=>$epoch];
}

function maybe_start_osd_postprocess(array $task): void
{
    $settings = json_decode((string)($task['settings_json'] ?? ''), true);
    $osd = is_array($settings) ? ($settings['osd'] ?? []) : [];
    if (empty($osd['enabled']) || in_array($osd['status'] ?? '', ['processing', 'completed', 'failed'], true)) return;
    $cmd = osd_worker_command((int)$task['id']);
    exec($cmd, $out, $status);
    if ($status !== 0) {
        $osd['status'] = 'failed';
        $osd['error'] = '无法启动 OSD 后期工作进程';
        $settings['osd'] = $osd;
        $q = db()->prepare('UPDATE tasks SET settings_json=? WHERE id=?');
        $q->execute([json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$task['id']]);
    }
}

function start_comfy_progress_collector(): void
{
    $cfg = app_config();
    $python = $cfg['comfy_python'];
    $script = dirname(__DIR__) . '/bin/comfy-progress-collector.py';
    if (!is_executable($python) || !is_file($script)) return;
    $url = $cfg['comfy_url'];
    $parts = parse_url($url);
    if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) return;
    $state = dirname(__DIR__) . '/storage/comfy-progress.json';
    $lock = dirname(__DIR__) . '/storage/comfy-progress.lock';
    $log = dirname(__DIR__) . '/storage/comfy-progress.log';
    $cmd = 'nohup flock -n ' . escapeshellarg($lock) . ' ' . escapeshellarg($python) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($url) . ' ' . escapeshellarg($state) . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
    exec($cmd, $out, $status);
}

function start_comfy_history_sync(): void
{
    $root = dirname(__DIR__);
    $state = $root . '/storage/comfy-history-sync-state';
    $launchLockPath = $root . '/storage/comfy-history-sync-launch.lock';
    $launchLock = @fopen($launchLockPath, 'c');
    if (!$launchLock || !flock($launchLock, LOCK_EX | LOCK_NB)) {
        if (is_resource($launchLock)) fclose($launchLock);
        return;
    }
    try {
        $lastAttempt = is_file($state) ? (int)@file_get_contents($state) : 0;
        if ($lastAttempt > 0 && time() - $lastAttempt < 30) return;
        $script = $root . '/bin/sync-comfy-history.php';
        if (!is_file($script) || !is_readable($script)) return;
        @file_put_contents($state, (string)time(), LOCK_EX);
        $php = PHP_BINDIR . '/php';
        if (!is_executable($php)) $php = PHP_BINARY;
        $lock = $root . '/storage/comfy-history-sync-worker.lock';
        $log = $root . '/storage/comfy-history-sync.log';
        $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($lock) . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
        exec($cmd, $out, $status);
    } finally {
        flock($launchLock, LOCK_UN);
        fclose($launchLock);
    }
}

function task_progress_stage(string $nodeType): array
{
    $stages = [
        'UNETLoader' => ['模型加载', 4], 'LoraLoaderModelOnly' => ['加载画风模型', 7],
        'CLIPLoader' => ['加载文本编码器', 10], 'VAELoader' => ['加载视频编解码器', 12],
        'MiniMaxH3ImageToVideo' => ['提示词与视频条件计算', 16],
        'SamplerCustomAdvanced' => ['视频与音频采样', 18], 'KSampler' => ['模型采样', 18],
        'VAEDecode' => ['视频解码', 88], 'VAEDecodeAudio' => ['音频解码', 92],
        'VHS_VideoCombine' => ['封装视频文件', 97], 'SaveVideo' => ['保存视频文件', 97],
    ];
    return $stages[$nodeType] ?? ['执行 ComfyUI 节点', 12];
}

function task_complexity_units(array $settings): float
{
    $sizes = ['320P' => 608 * 352, '540P' => 960 * 544, '720P' => 1280 * 720, '1080P' => 1344 * 768];
    $resolution = strtoupper(trim((string)($settings['resolution'] ?? '540P')));
    $area = $sizes[$resolution] ?? $sizes['540P'];
    $seconds = max(1, min(3600, (int)($settings['duration'] ?? 15)));
    return $seconds * $area / (608 * 352);
}

function task_history_estimate(array $task, array $rows): ?array
{
    $settings = json_decode((string)($task['settings_json'] ?? ''), true);
    if (!is_array($settings)) return null;
    $targetUnits = task_complexity_units($settings);
    $rates = []; $sameResolution = 0;
    foreach ($rows as $sample) {
        if (($sample['status'] ?? '') !== 'completed' || ($sample['template_name'] ?? '') !== ($task['template_name'] ?? '') || empty($sample['started_at']) || empty($sample['finished_at'])) continue;
        $seconds = strtotime($sample['finished_at']) - strtotime($sample['started_at']);
        if ($seconds <= 0) continue;
        $sampleSettings = json_decode((string)($sample['settings_json'] ?? ''), true);
        if (!is_array($sampleSettings)) continue;
        if (isset($settings['gpu_count'], $sampleSettings['gpu_count']) && (int)$settings['gpu_count'] !== (int)$sampleSettings['gpu_count']) continue;
        $sampleResolution = strtoupper(trim((string)($sampleSettings['resolution'] ?? '')));
        if ($sampleResolution === strtoupper(trim((string)($settings['resolution'] ?? '')))) $sameResolution++;
        $rates[] = $seconds / task_complexity_units($sampleSettings);
    }
    if (!$rates) return null;
    sort($rates, SORT_NUMERIC);
    $middle = count($rates) >> 1;
    $rate = count($rates) % 2 ? $rates[$middle] : ($rates[$middle - 1] + $rates[$middle]) / 2;
    return ['seconds' => max(30, (int)round($rate * $targetUnits)), 'samples' => count($rates), 'same_resolution' => $sameResolution > 0];
}

function tts_service_online(): bool
{
    $ch=curl_init(app_config()['tts_api_url'].'/health');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3]);
    $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $data=json_decode((string)$body,true);
    return $status===200 && !empty($data['ok']);
}

function start_tts_service_if_needed(): void
{
    if (tts_service_online()) return;
    $url=parse_url(app_config()['tts_api_url']);
    if (($url['host']??'')!=='127.0.0.1' || (int)($url['port']??0)!==50000) return;
    $launcher=dirname(__DIR__).'/ops/start-cosyvoice.sh';
    if (!is_file($launcher)) return;
    $log=dirname(__DIR__).'/storage/cosyvoice.log';
    $lock=dirname(__DIR__).'/storage/cosyvoice.lock';
    $cmd='nohup flock -n '.escapeshellarg($lock).' '.escapeshellarg('/bin/sh').' '.escapeshellarg($launcher).' >>'.escapeshellarg($log).' 2>&1 </dev/null &';
    exec($cmd,$out,$status);
}

function media_asset_extensions(): array
{
    return ['mp3'=>'audio','wav'=>'audio','m4a'=>'audio','aac'=>'audio','ogg'=>'audio','opus'=>'audio','flac'=>'audio','amr'=>'audio','3gp'=>'audio','caf'=>'audio',
        'mp4'=>'video','mov'=>'video','m4v'=>'video','webm'=>'video','mkv'=>'video','avi'=>'video','pdf'=>'document','txt'=>'document','md'=>'document',
        'zip'=>'archive','7z'=>'archive','rar'=>'archive','tar'=>'archive','gz'=>'archive','tgz'=>'archive','bz2'=>'archive','xz'=>'archive','zst'=>'archive',
        'jpg'=>'image','jpeg'=>'image','png'=>'image','webp'=>'image','gif'=>'image','bmp'=>'image','tif'=>'image','tiff'=>'image','heic'=>'image','heif'=>'image','avif'=>'image'];
}

function ensure_media_assets_table(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS media_assets (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, original_name VARCHAR(255) NOT NULL, stored_name VARCHAR(80) NOT NULL,
        extension VARCHAR(16) NOT NULL, category VARCHAR(20) NOT NULL, mime_type VARCHAR(120) NOT NULL,
        size_bytes BIGINT UNSIGNED NOT NULL, sha256 CHAR(64) NOT NULL, created_by BIGINT UNSIGNED NOT NULL,
        scope VARCHAR(20) NOT NULL DEFAULT 'current', batch_code VARCHAR(40) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, archived_at DATETIME NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_media_asset_stored_scope (stored_name, scope),
        KEY ix_media_asset_scope_created (scope, created_at), KEY ix_media_asset_batch (batch_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (['scope'=>"ALTER TABLE media_assets ADD COLUMN scope VARCHAR(20) NOT NULL DEFAULT 'current'",'batch_code'=>'ALTER TABLE media_assets ADD COLUMN batch_code VARCHAR(40) NULL','archived_at'=>'ALTER TABLE media_assets ADD COLUMN archived_at DATETIME NULL'] as $column=>$sql) {
        $check=db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'); $check->execute(['media_assets',$column]);
        if (!(int)$check->fetchColumn()) db()->exec($sql);
    }
}

function media_asset_dirs(): array
{
    $current = dirname(__DIR__) . '/storage/uploads/assets';
    $backup = dirname(__DIR__) . '/storage/uploads/assets-backup';
    $parts = $current . '/.parts';
    foreach ([$current, $backup, $parts] as $dir) if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) throw new RuntimeException('素材存储目录不可用');
    return [$current, $backup, $parts];
}

function media_asset_original_name(string $name): string
{
    $name = str_replace("\0", '', $name);
    $name = basename(str_replace('\\', '/', $name));
    $name = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $name));
    if ($name === '' || $name === '.' || $name === '..') $name = 'unnamed-file';
    return mb_substr($name, 0, 255);
}


function media_asset_path(array $row): ?string
{
    [$current, $backup] = media_asset_dirs();
    if (!preg_match('/^[a-f0-9]{40}\.[a-z0-9]{1,16}$/', (string)($row['stored_name'] ?? ''))) return null;
    $root = (($row['scope'] ?? 'current') === 'backup') ? $backup : $current;
    $path = realpath($root . '/' . $row['stored_name']);
    return $path && strpos($path, realpath($root) . DIRECTORY_SEPARATOR) === 0 && is_file($path) ? $path : null;
}

function media_asset_check_file(string $path, string $ext): string
{
    $head = (string)@file_get_contents($path, false, null, 0, 8192);
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream');
    $ftyp = strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp';
    $valid = false;
    if (in_array($ext, ['jpg','jpeg'], true)) $valid = substr($head, 0, 3) === "\xFF\xD8\xFF";
    elseif ($ext === 'png') $valid = substr($head, 0, 8) === "\x89PNG\r\n\x1A\n";
    elseif ($ext === 'gif') $valid = strpos($head, 'GIF87a') === 0 || strpos($head, 'GIF89a') === 0;
    elseif ($ext === 'webp') $valid = substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP';
    elseif ($ext === 'bmp') $valid = substr($head, 0, 2) === 'BM';
    elseif (in_array($ext, ['tif','tiff'], true)) $valid = substr($head, 0, 4) === "II*\0" || substr($head, 0, 4) === "MM\0*";
    elseif (in_array($ext, ['heic','heif','avif'], true)) $valid = $ftyp && (strpos(substr($head, 8, 40), 'hei') !== false || strpos(substr($head, 8, 40), 'mif1') !== false || strpos(substr($head, 8, 40), 'avif') !== false);
    elseif ($ext === 'pdf') $valid = strpos(substr($head, 0, 1024), '%PDF-') !== false;
    elseif (in_array($ext, ['txt','md'], true)) $valid = strpos($head, "\0") === false && in_array($mime, ['text/plain','text/markdown','application/octet-stream'], true);
    elseif ($ext === 'mp3') $valid = strpos($head, 'ID3') === 0 || preg_match('/\xFF[\xE0-\xFF]/s', substr($head, 0, 4096)) === 1;
    elseif ($ext === 'wav') $valid = substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WAVE';
    elseif (in_array($ext, ['m4a','mp4','mov','m4v','3gp'], true)) $valid = $ftyp;
    elseif (in_array($ext, ['webm','mkv'], true)) $valid = substr($head, 0, 4) === "\x1A\x45\xDF\xA3";
    elseif ($ext === 'avi') $valid = substr($head, 0, 4) === 'RIFF' && strpos(substr($head, 8, 8), 'AVI ') !== false;
    elseif ($ext === 'aac') $valid = preg_match('/\xFF[\xF1\xF9]/s', substr($head, 0, 8)) === 1;
    elseif (in_array($ext, ['ogg','opus'], true)) $valid = substr($head, 0, 4) === 'OggS';
    elseif ($ext === 'flac') $valid = substr($head, 0, 4) === 'fLaC';
    elseif ($ext === 'amr') $valid = strpos($head, '#!AMR') === 0;
    elseif ($ext === 'caf') $valid = substr($head, 0, 4) === 'caff';
    elseif ($ext === 'zip') $valid = in_array(substr($head, 0, 4), ["PK\x03\x04","PK\x05\x06","PK\x07\x08"], true);
    elseif ($ext === '7z') $valid = substr($head, 0, 6) === "7z\xBC\xAF'\x1C";
    elseif ($ext === 'rar') $valid = substr($head, 0, 6) === "Rar!\x1A\x07";
    elseif ($ext === 'tar') $valid = strlen($head) >= 262 && substr($head, 257, 5) === 'ustar';
    elseif (in_array($ext, ['gz','tgz'], true)) $valid = substr($head, 0, 2) === "\x1F\x8B";
    elseif ($ext === 'bz2') $valid = substr($head, 0, 3) === 'BZh';
    elseif ($ext === 'xz') $valid = substr($head, 0, 6) === "\xFD7zXZ\0";
    elseif ($ext === 'zst') $valid = substr($head, 0, 4) === "\x28\xB5\x2F\xFD";
    if (!$valid) throw new InvalidArgumentException('文件内容与扩展名不匹配或格式不受支持');
    if ($mime === 'application/octet-stream') {
        $mime = ['mp3'=>'audio/mpeg','wav'=>'audio/wav','m4a'=>'audio/mp4','aac'=>'audio/aac','ogg'=>'audio/ogg','opus'=>'audio/ogg','flac'=>'audio/flac','amr'=>'audio/amr','3gp'=>'video/3gpp','caf'=>'audio/x-caf','mp4'=>'video/mp4','mov'=>'video/quicktime','m4v'=>'video/x-m4v','webm'=>'video/webm','mkv'=>'video/x-matroska','avi'=>'video/x-msvideo','pdf'=>'application/pdf','txt'=>'text/plain','md'=>'text/markdown','zip'=>'application/zip','7z'=>'application/x-7z-compressed','rar'=>'application/vnd.rar','tar'=>'application/x-tar','gz'=>'application/gzip','tgz'=>'application/gzip','bz2'=>'application/x-bzip2','xz'=>'application/x-xz','zst'=>'application/zstd','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif','bmp'=>'image/bmp','tif'=>'image/tiff','tiff'=>'image/tiff','heic'=>'image/heic','heif'=>'image/heif','avif'=>'image/avif'][$ext] ?? 'application/octet-stream';
    }
    return $mime;
}

function media_asset_clean_stale_parts(string $parts): void
{
    foreach (glob($parts . '/*.json') ?: [] as $file) {
        $state = json_decode((string)@file_get_contents($file), true);
        if (!is_array($state) || (int)($state['created_unix'] ?? 0) < time() - 86400) {
            $id = basename($file, '.json');
            if (preg_match('/^[a-f0-9]{32}$/', $id)) @unlink($parts . '/' . $id . '.part');
            @unlink($file);
        }
    }
}

try {
    if ($action === 'csrf' && $method === 'GET') {
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['csrf' => $_SESSION['csrf']]);
    }
    if ($action === 'login' && $method === 'POST') {
        login_rate_limit_guard();
        require_csrf();
        $data = input_json();
        $q = db()->prepare('SELECT id, password_hash FROM admins WHERE username = ? LIMIT 1');
        $q->execute([trim((string) ($data['username'] ?? ''))]);
        $admin = $q->fetch();
        if (!$admin || !password_verify((string) ($data['password'] ?? ''), $admin['password_hash'])) {
            login_rate_limit_failure();
            usleep(300000);
            json_response(['error' => '用户名或密码不正确'], 401);
        }
        login_rate_limit_success();
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int) $admin['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        json_response(['ok' => true, 'username' => trim((string) $data['username']), 'csrf' => $_SESSION['csrf']]);
    }
    if ($action === 'me' && $method === 'GET') {
        $admin = current_admin();
        json_response(['authenticated' => (bool) $admin, 'username' => $admin['username'] ?? null]);
    }
    if ($action === 'logout' && $method === 'POST') {
        require_csrf();
        $_SESSION = [];
        session_destroy();
        json_response(['ok' => true]);
    }

    if ($action === 'external-task' && $method === 'POST') {
        $expected = app_config()['external_api_token'];
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($headers['Authorization'] ?? $headers['authorization'] ?? ''));
        $provided = preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) ? trim($match[1]) : '';
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) json_response(['error'=>'外部任务 API 凭证无效'], 401);
        ensure_task_code_column();
        $data = input_json();
        $externalId = trim((string)($data['external_request_id'] ?? ''));
        $taskType = (string)($data['task_type'] ?? 'image');
        $status = (string)($data['status'] ?? 'queued');
        $source = (string)($data['source'] ?? 'shop');
        $promptId = trim((string)($data['prompt_id'] ?? ''));
        $prompt = (string)($data['prompt_text'] ?? '');
        $productTitle = trim((string)($data['product_title'] ?? ''));
        $productId = filter_var($data['product_id'] ?? null, FILTER_VALIDATE_INT);
        $productId = $productId === false ? null : ($productId !== null ? (int)$productId : null);
        $templateName = trim((string)($data['template_name'] ?? 'SHOP 商品图片'));
        $createdAt = normalize_external_task_timestamp($data['created_at'] ?? null);
        $startedAt = normalize_external_task_timestamp($data['started_at'] ?? null);
        $finishedAt = normalize_external_task_timestamp($data['finished_at'] ?? null);
        if ((!empty($data['created_at']) && $createdAt === null) || (!empty($data['started_at']) && $startedAt === null) || (!empty($data['finished_at']) && $finishedAt === null)) {
            json_response(['error'=>'外部任务时间格式无效，必须为 UTC 的 YYYY-MM-DD HH:MM:SS'], 422);
        }
        $validStatuses = ['submitting','queued','running','completed','failed','cancelled'];
        if (!in_array($source, ['shop','comfyui'], true) || !in_array($taskType, ['image','video'], true) || $externalId === '' || strlen($externalId) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $externalId)
            || !in_array($status, $validStatuses, true) || strlen($promptId) > 80 || $prompt === '' || mb_strlen($prompt) > 20000
            || mb_strlen($templateName) > 120 || mb_strlen($productTitle) > 255 || ($productId !== null && $productId < 1)) {
            json_response(['error'=>'外部任务字段无效'], 422);
        }
        $settings = $data['settings'] ?? [];
        $workflow = $data['workflow'] ?? [];
        $result = $data['result'] ?? null;
        if (!is_array($settings) || !is_array($workflow) || ($result !== null && !is_array($result))) json_response(['error'=>'任务快照格式无效'], 422);
        $settingsJson = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $workflowJson = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resultJson = $result === null ? null : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $error = trim((string)($data['error_text'] ?? ''));
        if ($settingsJson === false || $workflowJson === false || strlen($settingsJson) > 65536 || strlen($workflowJson) > 2097152 || ($resultJson !== null && strlen($resultJson) > 4194304) || strlen($error) > 12000) json_response(['error'=>'任务快照超过限制'], 413);
        $pdo = db();
        $q = $pdo->prepare('SELECT id,task_code,status FROM tasks WHERE source=? AND external_request_id=? LIMIT 1');
        $q->execute([$source,$externalId]); $existing = $q->fetch();
        if ($existing) {
            $id = (int)$existing['id'];
            $update = $pdo->prepare("UPDATE tasks SET task_type=?,template_name=?,prompt_id=IF(?='',prompt_id,?),status=?,prompt_text=?,settings_json=?,source_workflow_json=?,workflow_json=?,result_json=COALESCE(?,result_json),error_text=COALESCE(?,error_text),external_product_id=?,external_product_title=?,created_at=COALESCE(?,created_at),started_at=COALESCE(?,IF(? IN ('running','completed') AND started_at IS NULL,NOW(),started_at)),finished_at=COALESCE(?,IF(? IN ('completed','failed','cancelled'),COALESCE(finished_at,NOW()),finished_at)) WHERE id=?");
            $update->execute([$taskType,$templateName,$promptId,$promptId,$status,$prompt,$settingsJson,$workflowJson,$workflowJson,$resultJson,$error!==''?$error:null,$productId,$productTitle,$createdAt,$startedAt,$status,$finishedAt,$status,$id]);
            if ($existing['status'] !== $status) add_task_event($id,$status,($source==='shop'?'SHOP':'ComfyUI').' '.($taskType==='video'?'视频':'图片').'任务状态更新为：'.$status,['external_request_id'=>$externalId,'prompt_id'=>$promptId]);
            $taskCode = (string)$existing['task_code']; $httpStatus = 200;
        } else {
            $taskCode = task_code(($source==='shop'?'SHOP ':'COMFYUI ').$externalId.' '.$productTitle,$taskType);
            $insert = $pdo->prepare("INSERT INTO tasks(task_code,source,task_type,external_request_id,external_product_id,external_product_title,template_id,template_name,prompt_id,status,prompt_text,settings_json,source_workflow_json,workflow_json,result_json,error_text,created_at,started_at,finished_at) VALUES(?,?,?, ?,?,?,NULL,?,?,?,?,?,?,?,?,?,COALESCE(?,NOW()),COALESCE(?,IF(? IN ('running','completed'),NOW(),NULL)),COALESCE(?,IF(? IN ('completed','failed','cancelled'),NOW(),NULL)))");
            $insert->execute([$taskCode,$source,$taskType,$externalId,$productId,$productTitle,$templateName,$promptId!==''?$promptId:null,$status,$prompt,$settingsJson,$workflowJson,$workflowJson,$resultJson,$error!==''?$error:null,$createdAt,$startedAt,$status,$finishedAt,$status]);
            $id = (int)$pdo->lastInsertId();
            add_task_event($id,'created',($source==='shop'?'SHOP':'ComfyUI').' '.($taskType==='video'?'视频':'图片').'任务已登记到 H3 任务档案',['external_request_id'=>$externalId,'product_id'=>$productId,'product_title'=>$productTitle,'prompt_id'=>$promptId]);
            $httpStatus = 201;
        }
        json_response(['ok'=>true,'id'=>$id,'task_code'=>$taskCode,'status'=>$status],$httpStatus);
    }

    if ($action === 'external-postprocess-task' && $method === 'POST') {
        $expected = app_config()['external_api_token'];
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($headers['Authorization'] ?? $headers['authorization'] ?? ''));
        $provided = preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) ? trim($match[1]) : '';
        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) json_response(['error'=>'外部任务 API 凭证无效'], 401);
        ensure_postprocess_tables();
        $data = input_json();
        $externalId = trim((string)($data['external_request_id'] ?? ''));
        $title = trim(strip_tags((string)($data['title'] ?? '')));
        $operation = (string)($data['operation'] ?? 'assemble');
        $status = (string)($data['status'] ?? 'queued');
        $stage = trim(strip_tags((string)($data['stage'] ?? '')));
        $validStatuses = ['queued','running','completed','failed','cancelled'];
        $validOperations = ['assemble','loudness_balance','assemble_and_balance','postprocess'];
        if ($externalId === '' || strlen($externalId) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $externalId)
            || $title === '' || mb_strlen($title) > 160 || !in_array($operation, $validOperations, true)
            || !in_array($status, $validStatuses, true) || mb_strlen($stage) > 120) {
            json_response(['error'=>'后期任务字段无效'], 422);
        }
        $inputTasks = $data['input_tasks'] ?? [];
        $inputFiles = $data['input_files'] ?? [];
        $metadata = $data['metadata'] ?? [];
        if (!is_array($inputTasks) || !is_array($inputFiles) || !is_array($metadata)) json_response(['error'=>'后期任务快照格式无效'], 422);
        $inputTasksJson = json_encode($inputTasks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $inputFilesJson = json_encode($inputFiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $metadataJson = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $outputFilename = trim((string)($data['output_filename'] ?? ''));
        $outputSubfolder = trim((string)($data['output_subfolder'] ?? ''), '/');
        $error = trim(strip_tags((string)($data['error_text'] ?? '')));
        $createdAt = normalize_external_task_timestamp($data['created_at'] ?? null);
        $startedAt = normalize_external_task_timestamp($data['started_at'] ?? null);
        $finishedAt = normalize_external_task_timestamp($data['finished_at'] ?? null);
        if ((!empty($data['created_at']) && $createdAt === null) || (!empty($data['started_at']) && $startedAt === null) || (!empty($data['finished_at']) && $finishedAt === null)) {
            json_response(['error'=>'后期任务时间格式无效，必须为 UTC 的 YYYY-MM-DD HH:MM:SS'], 422);
        }
        if ($inputTasksJson === false || $inputFilesJson === false || $metadataJson === false || strlen($inputTasksJson) > 65536 || strlen($inputFilesJson) > 65536 || strlen($metadataJson) > 65536 || strlen($error) > 12000
            || strlen($outputFilename) > 255 || strlen($outputSubfolder) > 240) json_response(['error'=>'后期任务快照超过限制'], 413);
        if ($status === 'completed' && postprocess_output_path($outputFilename, $outputSubfolder) === null) {
            json_response(['error'=>'完成状态必须指向 outputs 目录内已经存在的文件'], 422);
        }

        $pdo = db();
        $q = $pdo->prepare('SELECT id,job_code,status,stage FROM postprocess_jobs WHERE external_request_id=? LIMIT 1');
        $q->execute([$externalId]);
        $existing = $q->fetch();
        $message = trim(strip_tags((string)($data['message'] ?? '')));
        if (mb_strlen($message) > 500) $message = mb_substr($message, 0, 500);
        if ($existing) {
            $id = (int)$existing['id'];
            $update = $pdo->prepare("UPDATE postprocess_jobs SET title=?,operation=?,status=?,stage=?,input_tasks_json=?,input_files_json=?,output_filename=IF(?='',output_filename,?),output_subfolder=?,metadata_json=?,error_text=?,started_at=COALESCE(?,IF(? IN ('running','completed'),COALESCE(started_at,NOW()),started_at)),finished_at=COALESCE(?,IF(? IN ('completed','failed','cancelled'),NOW(),NULL)) WHERE id=?");
            $update->execute([$title,$operation,$status,$stage,$inputTasksJson,$inputFilesJson,$outputFilename,$outputFilename,$outputSubfolder,$metadataJson,$error!==''?$error:null,$startedAt,$status,$finishedAt,$status,$id]);
            $jobCode = (string)$existing['job_code'];
            $httpStatus = 200;
        } else {
            $jobCode = task_code('POST '.$title, 'video');
            $insert = $pdo->prepare("INSERT INTO postprocess_jobs(job_code,external_request_id,title,operation,status,stage,input_tasks_json,input_files_json,output_filename,output_subfolder,metadata_json,error_text,created_at,started_at,finished_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,COALESCE(?,NOW()),COALESCE(?,IF(? IN ('running','completed'),NOW(),NULL)),COALESCE(?,IF(? IN ('completed','failed','cancelled'),NOW(),NULL)))");
            $insert->execute([$jobCode,$externalId,$title,$operation,$status,$stage,$inputTasksJson,$inputFilesJson,$outputFilename,$outputSubfolder,$metadataJson,$error!==''?$error:null,$createdAt,$startedAt,$status,$finishedAt,$status]);
            $id = (int)$pdo->lastInsertId();
            $httpStatus = 201;
        }
        if (!$existing || $existing['status'] !== $status || $existing['stage'] !== $stage || $message !== '') postprocess_add_event($id,$status,$stage,$message!==''?$message:('后期任务状态：'.$status.' · '.$stage),['operation'=>$operation,'output_filename'=>$outputFilename]);
        json_response(['ok'=>true,'id'=>$id,'job_code'=>$jobCode,'status'=>$status],$httpStatus);
    }
    if (!current_admin()) json_response(['error' => '请先登录管理员账户'], 401);
    if ($method !== 'GET') require_csrf();
    session_write_close();

    if (in_array($action, ['media-assets','media-upload-start','media-upload-chunk','media-upload-complete','media-upload-abort','media-asset-download','media-asset-delete','media-archive-current'], true)) {
        ensure_media_assets_table();
        [$mediaCurrentDir, $mediaBackupDir, $mediaPartsDir] = media_asset_dirs();
        media_asset_clean_stale_parts($mediaPartsDir);
    }
    if ($action === 'media-assets' && $method === 'GET') {
        $scope = (string)($_GET['scope'] ?? 'current');
        if (!in_array($scope, ['current','backup'], true)) json_response(['error'=>'素材范围无效'], 422);
        $q = db()->prepare('SELECT id,original_name,stored_name,extension,category,mime_type,size_bytes,sha256,scope,batch_code,created_at,archived_at FROM media_assets WHERE scope=? ORDER BY id DESC LIMIT 500');
        $q->execute([$scope]);
        json_response(['items'=>$q->fetchAll(),'scope'=>$scope,'max_upload_mb'=>app_config()['media_upload_max_mb'],'auto_read'=>false]);
    }
    if ($action === 'media-upload-start' && $method === 'POST') {
        $data = input_json();
        $name = media_asset_original_name((string)($data['name'] ?? ''));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = media_asset_extensions();
        $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
        $maxBytes = (int)app_config()['media_upload_max_mb'] * 1024 * 1024;
        if (!isset($types[$ext])) json_response(['error'=>'这个文件扩展名不在允许列表中'], 415);
        if ($size === false || $size < 1 || $size > $maxBytes) json_response(['error'=>'文件大小超出限制，单个文件最多 '.app_config()['media_upload_max_mb'].' MB'], 413);
        $id = bin2hex(random_bytes(16));
        $state = ['id'=>$id,'name'=>$name,'extension'=>$ext,'category'=>$types[$ext],'size'=>(int)$size,'client_mime'=>substr((string)($data['mime'] ?? ''),0,120),'owner'=>(int)$_SESSION['admin_id'],'created_unix'=>time()];
        if (file_put_contents($mediaPartsDir.'/'.$id.'.json', json_encode($state, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), LOCK_EX) === false) json_response(['error'=>'无法创建上传记录'], 500);
        $part = @fopen($mediaPartsDir.'/'.$id.'.part','xb');
        if (!$part) { @unlink($mediaPartsDir.'/'.$id.'.json'); json_response(['error'=>'无法创建临时文件'], 500); }
        fclose($part);
        json_response(['ok'=>true,'upload_id'=>$id,'chunk_bytes'=>8*1024*1024,'size'=>$size],201);
    }
    if ($action === 'media-upload-chunk' && $method === 'POST') {
        $id = (string)($_POST['upload_id'] ?? '');
        $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/^[a-f0-9]{32}$/',$id) || $offset === false || $offset < 0 || empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) json_response(['error'=>'上传分块参数无效'],422);
        $statePath = $mediaPartsDir.'/'.$id.'.json'; $partPath = $mediaPartsDir.'/'.$id.'.part';
        $state = json_decode((string)@file_get_contents($statePath),true);
        if (!is_array($state) || (int)($state['owner'] ?? 0) !== (int)$_SESSION['admin_id'] || !is_file($partPath)) json_response(['error'=>'上传记录不存在或已过期'],404);
        $chunk = $_FILES['chunk'];
        if ((int)$chunk['size'] < 1 || (int)$chunk['size'] > 8*1024*1024) json_response(['error'=>'每个上传分块必须小于或等于 8 MB'],413);
        $fh = fopen($partPath,'c+b'); if (!$fh || !flock($fh,LOCK_EX)) json_response(['error'=>'无法锁定上传文件'],500);
        $actual = (int)fstat($fh)['size'];
        if ((int)$offset < $actual && (int)$offset + (int)$chunk['size'] <= $actual) {
            fseek($fh,(int)$offset); $old = fread($fh,(int)$chunk['size']);
            $same = strlen((string)$old)===(int)$chunk['size'] && hash_equals(hash('sha256',(string)$old),hash_file('sha256',$chunk['tmp_name']));
            flock($fh,LOCK_UN); fclose($fh);
            if ($same) json_response(['ok'=>true,'received'=>$actual,'retry'=>true]);
            json_response(['error'=>'该分块与已保存内容不同','expected_offset'=>$actual],409);
        }
        if ((int)$offset !== $actual || $actual + (int)$chunk['size'] > (int)$state['size']) { flock($fh,LOCK_UN); fclose($fh); json_response(['error'=>'分块位置不连续','expected_offset'=>$actual],409); }
        fseek($fh,0,SEEK_END); $written = stream_copy_to_stream(fopen($chunk['tmp_name'],'rb'),$fh);
        if ($written !== (int)$chunk['size']) { ftruncate($fh,$actual); flock($fh,LOCK_UN); fclose($fh); json_response(['error'=>'分块写入不完整'],500); }
        $received = (int)fstat($fh)['size']; flock($fh,LOCK_UN); fclose($fh);
        json_response(['ok'=>true,'received'=>$received]);
    }
    if ($action === 'media-upload-complete' && $method === 'POST') {
        $data = input_json(); $id = (string)($data['upload_id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/',$id)) json_response(['error'=>'上传编号无效'],422);
        $statePath=$mediaPartsDir.'/'.$id.'.json'; $partPath=$mediaPartsDir.'/'.$id.'.part';
        $state=json_decode((string)@file_get_contents($statePath),true);
        if (!is_array($state) || (int)($state['owner'] ?? 0)!==(int)$_SESSION['admin_id'] || !is_file($partPath)) json_response(['error'=>'上传记录不存在或已过期'],404);
        if ((int)filesize($partPath)!==(int)$state['size']) json_response(['error'=>'文件尚未完整上传'],409);
        try { $mime=media_asset_check_file($partPath,(string)$state['extension']); }
        catch (InvalidArgumentException $e) { @unlink($partPath); @unlink($statePath); json_response(['error'=>$e->getMessage()],415); }
        $stored=bin2hex(random_bytes(20)).'.'.$state['extension']; $target=$mediaCurrentDir.'/'.$stored;
        $sha=hash_file('sha256',$partPath);
        if (!$sha || !rename($partPath,$target)) json_response(['error'=>'无法保存上传文件'],500);
        try {
            $q=db()->prepare('INSERT INTO media_assets(original_name,stored_name,extension,category,mime_type,size_bytes,sha256,created_by,scope) VALUES(?,?,?,?,?,?,?,?,?)');
            $q->execute([$state['name'],$stored,$state['extension'],$state['category'],$mime,(int)$state['size'],$sha,(int)$state['owner'],'current']);
            $asset=['id'=>(int)db()->lastInsertId(),'original_name'=>$state['name'],'stored_name'=>$stored,'extension'=>$state['extension'],'category'=>$state['category'],'mime_type'=>$mime,'size_bytes'=>(int)$state['size'],'sha256'=>$sha,'scope'=>'current','batch_code'=>null,'created_at'=>date('Y-m-d H:i:s')];
        } catch (Throwable $e) { @unlink($target); throw $e; }
        @unlink($statePath);
        json_response(['ok'=>true,'item'=>$asset],201);
    }
    if ($action === 'media-upload-abort' && $method === 'POST') {
        $id=(string)(input_json()['upload_id'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/',$id)) {
            $statePath=$mediaPartsDir.'/'.$id.'.json'; $state=json_decode((string)@file_get_contents($statePath),true);
            if (is_array($state) && (int)($state['owner']??0)===(int)$_SESSION['admin_id']) { @unlink($mediaPartsDir.'/'.$id.'.part'); @unlink($statePath); }
        }
        json_response(['ok'=>true]);
    }
    if ($action === 'media-archive-current' && $method === 'POST') {
        $rows=db()->query("SELECT * FROM media_assets WHERE scope='current' ORDER BY id")->fetchAll();
        if (!$rows) json_response(['ok'=>true,'archived'=>0,'batch_code'=>null]);
        $batch=date('YmdHis').'-'.bin2hex(random_bytes(3)); $copied=[]; $pdo=db();
        try {
            foreach ($rows as $row) {
                $source=media_asset_path($row); if (!$source) throw new RuntimeException('当前项目中有素材文件缺失，未执行归档');
                $newName=bin2hex(random_bytes(20)).'.'.$row['extension']; $dest=$mediaBackupDir.'/'.$newName;
                if (!copy($source,$dest)) throw new RuntimeException('复制备份文件失败，未执行归档');
                $copied[]=['source'=>$source,'dest'=>$dest,'row'=>$row,'stored_name'=>$newName];
            }
            $pdo->beginTransaction();
            $insert=$pdo->prepare('INSERT INTO media_assets(original_name,stored_name,extension,category,mime_type,size_bytes,sha256,created_by,scope,batch_code,created_at,archived_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW())');
            foreach ($copied as $entry) { $r=$entry['row']; $insert->execute([$r['original_name'],$entry['stored_name'],$r['extension'],$r['category'],$r['mime_type'],$r['size_bytes'],$r['sha256'],$r['created_by'],'backup',$batch,$r['created_at']]); }
            $ids=array_map(function($r){return (int)$r['id'];},$rows); $marks=implode(',',array_fill(0,count($ids),'?'));
            $del=$pdo->prepare("DELETE FROM media_assets WHERE scope='current' AND id IN ($marks)"); $del->execute($ids); $pdo->commit();
            foreach ($copied as $entry) @unlink($entry['source']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($copied as $entry) @unlink($entry['dest']);
            throw $e;
        }
        json_response(['ok'=>true,'archived'=>count($copied),'batch_code'=>$batch]);
    }
    if ($action === 'media-asset-delete' && $method === 'POST') {
        $id=(int)(input_json()['id']??0); $q=db()->prepare('SELECT * FROM media_assets WHERE id=? LIMIT 1'); $q->execute([$id]); $row=$q->fetch();
        if ($row) { $path=media_asset_path($row); db()->prepare('DELETE FROM media_assets WHERE id=?')->execute([$id]); if ($path) @unlink($path); }
        json_response(['ok'=>true]);
    }
    if ($action === 'media-asset-download' && $method === 'GET') {
        $q=db()->prepare('SELECT * FROM media_assets WHERE id=? LIMIT 1'); $q->execute([(int)($_GET['id']??0)]); $row=$q->fetch();
        $path=$row?media_asset_path($row):null; if (!$row || !$path) json_response(['error'=>'素材不存在或文件已丢失'],404);
        $size=(int)filesize($path); $start=0; $end=$size-1; $status=200; $range=(string)($_SERVER['HTTP_RANGE']??'');
        if ($range!=='') {
            if (!preg_match('/^bytes=(\d*)-(\d*)$/',$range,$m) || ($m[1]==='' && $m[2]==='')) { header('Content-Range: bytes */'.$size); json_response(['error'=>'请求范围无效'],416); }
            if ($m[1]==='') { $suffix=(int)$m[2]; if ($suffix<1) { header('Content-Range: bytes */'.$size); json_response(['error'=>'请求范围无效'],416); } $start=max(0,$size-$suffix); }
            else { $start=(int)$m[1]; if ($m[2]!=='') $end=(int)$m[2]; }
            if ($start>$end || $start>=$size) { header('Content-Range: bytes */'.$size); json_response(['error'=>'请求范围超出文件大小'],416); }
            $end=min($end,$size-1); $status=206;
        }
        $inline=(($_GET['inline']??'')==='1') && (strpos($row['mime_type'],'audio/')===0 || strpos($row['mime_type'],'video/')===0 || strpos($row['mime_type'],'image/')===0 || in_array($row['mime_type'],['application/pdf','text/plain','text/markdown'],true));
        $fallback=preg_replace('/[^A-Za-z0-9._-]/','_',media_asset_original_name((string)$row['original_name']));
        http_response_code($status); header('Content-Type: '.$row['mime_type']); header('X-Content-Type-Options: nosniff'); header('Accept-Ranges: bytes');
        header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode((string)$row['original_name']));
        header('Cache-Control: private, no-store'); header('Content-Length: '.($end-$start+1)); if ($status===206) header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
        if (($_SERVER['REQUEST_METHOD']??'GET')==='HEAD') exit;
        $fh=fopen($path,'rb'); fseek($fh,$start); $remaining=$end-$start+1; while ($remaining>0 && !feof($fh)) { $chunk=fread($fh,min(1048576,$remaining)); if ($chunk===false || $chunk==='') break; echo $chunk; $remaining-=strlen($chunk); } fclose($fh); exit;
    }


    if ($action === 'dashboard') {
        ensure_task_code_column();
        $stats = db()->query("SELECT status, COUNT(*) n FROM tasks GROUP BY status")->fetchAll();
        $typeStats = db()->query("SELECT task_type,source,COUNT(*) n FROM tasks GROUP BY task_type,source")->fetchAll();
        $recent = db()->query('SELECT id, task_code, task_type, source, external_product_title, template_name, status, prompt_text, created_at FROM tasks ORDER BY id DESC LIMIT 8')->fetchAll();
        $gpu = null; $comfy = true; $comfyError = null;
        try { $gpu = comfy_request('/system_stats'); } catch (Throwable $e) { $comfy = false; $comfyError = $e->getMessage(); }
        $gpus = gpu_telemetry();
        $vram = 0;
        foreach ($gpus as $g) $vram += (int)preg_replace('/[^0-9]/', '', (string)($g['memory_total'] ?? '0'));
        $recommendation = $vram >= 24000 ? '显存充足：可尝试 720P，并保留足够系统内存用于长片段。' : ($vram >= 16000 ? '适合 H3 常规工作流：建议先从 540P 测起，观察显存峰值后再提高规格。' : ($vram >= 10000 ? '检测到约 12GB 级显存：建议使用 INT8 / offload 工作流，从 320P–540P 起步。' : '当前未获得足够显存信息：建议先确认 ROCm/CUDA 驱动和模型量化方案。'));
        json_response(['stats' => $stats, 'type_stats' => $typeStats, 'recent' => $recent, 'comfy_online' => $comfy, 'comfy_error' => $comfyError, 'system' => $gpu, 'gpus' => $gpus, 'gpu_recommendation' => $recommendation, 'production_gate' => production_gate(), 'comfy_url' => app_config()['comfy_browser_url'], 'output_dir' => app_config()['output_dir'], 'tts_configured' => tts_service_online()]);
    }
    if ($action === 'postprocess-jobs' && $method === 'GET') {
        json_response(['items'=>postprocess_job_list()]);
    }
    if ($action === 'video-asset-delete' && $method === 'POST') {
        $data=input_json(); $kind=(string)($data['kind']??''); $id=(int)($data['id']??0);
        $inspectTaskFile=static function(array $file):array {
            $filename=(string)($file['filename']??'');$subfolder=trim((string)($file['subfolder']??''),'/');
            if(($file['type']??'output')!=='output'||$filename===''||$filename!==basename($filename)||preg_match('/[\r\n]/',$filename)||strpos($subfolder,'..')!==false||strpos($subfolder,'\\')!==false||strpos($subfolder,':')!==false)return ['valid'=>false,'path'=>null];
            foreach([app_config()['output_dir'],app_config()['comfy_output_dir']]as$rootValue){$root=realpath($rootValue);if(!$root||!is_dir($root))continue;$entry=$root.DIRECTORY_SEPARATOR.($subfolder!==''?$subfolder.DIRECTORY_SEPARATOR:'').$filename;if(is_link($entry))return ['valid'=>false,'path'=>null];$candidate=realpath($entry);if($candidate&&strpos($candidate,$root.DIRECTORY_SEPARATOR)===0&&is_file($candidate)&&is_readable($candidate))return ['valid'=>true,'path'=>$candidate];if(!$candidate&&in_array(basename($subfolder),['OK','BUG','REVIEW'],true)){$dateDir=realpath(dirname(dirname($entry)));if($dateDir&&strpos($dateDir,$root.DIRECTORY_SEPARATOR)===0&&is_dir($dateDir)){$matches=[];foreach(['OK','BUG','REVIEW']as$sibling){$moved=$dateDir.DIRECTORY_SEPARATOR.$sibling.DIRECTORY_SEPARATOR.$filename;if(is_link($moved))continue;$resolved=realpath($moved);if($resolved&&strpos($resolved,$root.DIRECTORY_SEPARATOR)===0&&is_file($resolved)&&is_readable($resolved))$matches[]=$resolved;}if(count($matches)===1)return ['valid'=>true,'path'=>$matches[0]];if(count($matches)>1)return ['valid'=>false,'path'=>null];}}}
            return ['valid'=>true,'path'=>null];
        };
        $resolveTaskFile=static function(array $file)use($inspectTaskFile):?string{$checked=$inspectTaskFile($file);return $checked['valid']?$checked['path']:null;};
        $sameTaskFile=static function(array $file,string $target)use($resolveTaskFile):bool{$path=$resolveTaskFile($file);return $path!==null&&$path===$target;};
        $deleteOutput=static function(string $path):bool {
            $resolved=realpath($path);if(!$resolved||!is_file($resolved))return false;
            $allowed=false;foreach([app_config()['output_dir'],app_config()['comfy_output_dir']]as$rootValue){$root=realpath($rootValue);if($root&&strpos($resolved,$root.DIRECTORY_SEPARATOR)===0){$allowed=true;break;}}
            if(!$allowed)return false;
            $command='/usr/bin/sudo -n /usr/local/sbin/h3studio-delete-output '.escapeshellarg($resolved).' 2>&1';$output=[];$status=1;exec($command,$output,$status);
            if($status!==0)error_log('[H3Studio video delete] restricted helper failed: '.implode(' ',array_slice($output,0,2)));
            return $status===0;
        };
        if($kind==='task'){
            $q=db()->prepare('SELECT status,result_json FROM tasks WHERE id=? LIMIT 1');$q->execute([$id]);$task=$q->fetch();
            if(!$task||$task['status']!=='completed')json_response(['error'=>'已完成的视频任务不存在'],404);
            $result=json_decode((string)$task['result_json'],true);if(!is_array($result))json_response(['error'=>'任务输出记录无法解析'],409);
            $wanted=(int)($data['artifact']??-1);$flat=[];
            foreach(($result['outputs']??[])as$nodeId=>$output)foreach(['videos','gifs','images']as$bucket)foreach(($output[$bucket]??[])as$offset=>$file)$flat[]=[$nodeId,$bucket,$offset,$file];
            if(!isset($flat[$wanted]))json_response(['error'=>'视频成果不存在'],404);
            [$nodeId,$bucket,$offset,$file]=$flat[$wanted];$checked=$inspectTaskFile($file);if(!$checked['valid'])json_response(['error'=>'输出记录路径无效，未执行删除'],409);$path=$checked['path'];
            $shared=false;
            if($path){
                foreach(db()->query('SELECT id,result_json FROM tasks WHERE id<>'.(int)$id)->fetchAll()as$row){$r=json_decode((string)$row['result_json'],true);foreach(($r['outputs']??[])as$out)foreach(['videos','gifs','images']as$key)foreach(($out[$key]??[])as$other)if($sameTaskFile($other,$path)){$shared=true;break 4;}}
                foreach(db()->query('SELECT output_filename,output_subfolder FROM postprocess_jobs')->fetchAll()as$row){$other=postprocess_output_path((string)$row['output_filename'],(string)$row['output_subfolder']);if($other===$path){$shared=true;break;}}
            }
            if($path&&!$shared){
                $pdo=db();$pdo->beginTransaction();
                try{
                    array_splice($result['outputs'][$nodeId][$bucket],$offset,1);
                    if(empty($result['outputs'][$nodeId][$bucket]))unset($result['outputs'][$nodeId][$bucket]);if(empty($result['outputs'][$nodeId]))unset($result['outputs'][$nodeId]);
                    $result['deleted_outputs'][]=['node_id'=>(string)$nodeId,'bucket'=>$bucket,'file'=>$file,'removed_at'=>gmdate('Y-m-d H:i:s'),'file_state'=>'deleted'];
                    $pdo->prepare('UPDATE tasks SET result_json=? WHERE id=?')->execute([json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$id]);
                    if(!$deleteOutput($path)){$pdo->rollBack();json_response(['error'=>'视频文件删除失败，任务记录和学习资料已保留，请重试'],500);}
                    $pdo->commit();
                }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
                json_response(['ok'=>true,'file_deleted'=>true,'message'=>'视频文件已删除；提示词、工作流和任务记录均已保留。']);
            }
            array_splice($result['outputs'][$nodeId][$bucket],$offset,1);
            if(empty($result['outputs'][$nodeId][$bucket]))unset($result['outputs'][$nodeId][$bucket]);if(empty($result['outputs'][$nodeId]))unset($result['outputs'][$nodeId]);
            $result['deleted_outputs'][]=['node_id'=>(string)$nodeId,'bucket'=>$bucket,'file'=>$file,'removed_at'=>gmdate('Y-m-d H:i:s'),'file_state'=>$shared?'preserved_shared':'already_missing'];
            db()->prepare('UPDATE tasks SET result_json=? WHERE id=?')->execute([json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$id]);
            json_response(['ok'=>true,'file_deleted'=>false,'shared_file_preserved'=>$shared,'message'=>$shared?'该文件仍被其他成果引用；仅移除此列表项，任务与学习记录保留。':'文件已经不存在；已清理失效成果项，提示词、工作流和任务记录均已保留。']);
        }
        if($kind==='job'){
            ensure_postprocess_tables();$q=db()->prepare('SELECT status,output_filename,output_subfolder,metadata_json FROM postprocess_jobs WHERE id=? LIMIT 1');$q->execute([$id]);$job=$q->fetch();
            if(!$job||in_array((string)$job['status'],['queued','running'],true))json_response(['error'=>'后期任务不存在，或仍在运行'],409);
            $jobRoot=realpath(app_config()['output_dir']);$jobName=(string)$job['output_filename'];$jobSub=trim(str_replace('\\','/',(string)$job['output_subfolder']),'/');
            if($jobName!==''&&($jobName!==basename($jobName)||preg_match('/[\r\n]/',$jobName)||strpos($jobSub,'..')!==false||strpos($jobSub,':')!==false))json_response(['error'=>'成片记录路径无效，未执行删除'],409);
            $jobEntry=$jobRoot&&$jobName!==''?($jobRoot.DIRECTORY_SEPARATOR.($jobSub!==''?str_replace('/',DIRECTORY_SEPARATOR,$jobSub).DIRECTORY_SEPARATOR:'').$jobName):'';
            if($jobEntry!==''&&is_link($jobEntry))json_response(['error'=>'不允许删除符号链接输出'],409);
            $path=$jobName!==''?postprocess_output_path($jobName,$jobSub):null;
            if(!$path&&$jobEntry!==''&&file_exists($jobEntry))json_response(['error'=>'成片文件无法安全访问，未执行删除'],409);
            $shared=false;
            if($path){
                $q=db()->prepare('SELECT id FROM postprocess_jobs WHERE id<>? AND output_filename=? AND output_subfolder=? LIMIT 1');$q->execute([$id,$job['output_filename'],$job['output_subfolder']]);$shared=(bool)$q->fetchColumn();
                if(!$shared)foreach(db()->query('SELECT result_json FROM tasks')->fetchAll()as$row){$r=json_decode((string)$row['result_json'],true);foreach(($r['outputs']??[])as$out)foreach(['videos','gifs','images']as$key)foreach(($out[$key]??[])as$file)if($sameTaskFile($file,$path)){$shared=true;break 4;}}
            }
            $meta=json_decode((string)$job['metadata_json'],true);if(!is_array($meta))$meta=[];
            $meta['deleted_output']=['filename'=>$jobName,'subfolder'=>$jobSub,'removed_at'=>gmdate('Y-m-d H:i:s'),'file_state'=>$path?($shared?'preserved_shared':'deleted'):'already_missing'];
            $pdo=db();$pdo->beginTransaction();
            try{
                $pdo->prepare('UPDATE postprocess_jobs SET output_filename=?,output_subfolder=?,metadata_json=? WHERE id=?')->execute(['','',json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$id]);
                if($path&&!$shared&&!$deleteOutput($path)){$pdo->rollBack();json_response(['error'=>'成片文件删除失败，后期任务和学习记录已保留，请重试'],500);}
                $pdo->commit();
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
            json_response(['ok'=>true,'file_deleted'=>(bool)($path&&!$shared),'shared_file_preserved'=>$shared,'message'=>$shared?'成片仍被其他成果引用；仅移除此列表项，后期任务和质检记录均已保留。':($path?'成片文件已删除；后期任务、处理日志和质检记录均已保留。':'文件已经不存在；已清理失效成果项，后期任务和处理日志均已保留。')]);
        }
        json_response(['error'=>'不支持的成果类型'],422);
    }
    if ($action === 'postprocess-job-download' && $method === 'GET') {
        ensure_postprocess_tables();
        $q = db()->prepare('SELECT status,output_filename,output_subfolder FROM postprocess_jobs WHERE id=? LIMIT 1');
        $q->execute([(int)($_GET['id'] ?? 0)]);
        $job = $q->fetch();
        $path = $job ? postprocess_output_path((string)$job['output_filename'], (string)$job['output_subfolder']) : null;
        if (!$path || !$job || in_array((string)$job['status'], ['failed', 'cancelled'], true)) {
            json_response(['error'=>'后期成片不存在或尚不可下载'], 404);
        }
        $filename = basename((string)$job['output_filename']);
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'final-video.mp4';
        $size = filesize($path); $start = 0; $end = $size - 1; $partial = false;
        if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $matches)) {
            if ($matches[1] === '' && $matches[2] !== '') $start = max(0, $size - (int)$matches[2]);
            else { $start = (int)$matches[1]; if ($matches[2] !== '') $end = min($end, (int)$matches[2]); }
            if ($start > $end || $start >= $size) { header('Content-Range: bytes */' . $size); http_response_code(416); exit; }
            $partial = true;
        }
        $length = $end - $start + 1;
        http_response_code($partial ? 206 : 200);
        header('Content-Type: video/mp4'); header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes'); header('Content-Length: ' . $length);
        if ($partial) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        $disposition = !empty($_GET['inline']) ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Cache-Control: private, no-store');
        while (ob_get_level() > 0) ob_end_clean();
        $stream = fopen($path, 'rb'); fseek($stream, $start);
        while ($length > 0 && !feof($stream)) { $chunk = fread($stream, min(1048576, $length)); if ($chunk === false || $chunk === '') break; echo $chunk; $length -= strlen($chunk); }
        fclose($stream); exit;
    }
    if ($action === 'production-gate' && $method === 'GET') {
        json_response(production_gate());
    }
    if ($action === 'templates' && $method === 'GET') {
        ensure_builtin_workflow_templates();
        json_response(['items' => db()->query('SELECT id,name,category,description,defaults_json,updated_at FROM workflow_templates WHERE enabled=1 ORDER BY id DESC')->fetchAll()]);
    }
    if ($action === 'template' && $method === 'GET') {
        $q = db()->prepare('SELECT * FROM workflow_templates WHERE id=?'); $q->execute([(int) ($_GET['id'] ?? 0)]);
        $item = $q->fetch(); if (!$item) json_response(['error' => '模板不存在'], 404);
        json_response(['item' => $item]);
    }
    if ($action === 'template' && $method === 'POST') {
        $data = input_json();
        $name = trim((string) ($data['name'] ?? ''));
        $workflow = $data['workflow'] ?? null;
        if ($name === '' || !is_array($workflow) || !$workflow) json_response(['error' => '请填写名称并提供有效的 ComfyUI API 工作流 JSON'], 422);
        $workflowJson = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($workflowJson === false) json_response(['error' => '工作流 JSON 无法编码'], 422);
        $defaults = json_encode($data['defaults'] ?? new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!empty($data['id'])) {
            $q = db()->prepare('UPDATE workflow_templates SET name=?,category=?,description=?,workflow_json=?,defaults_json=?,enabled=1 WHERE id=?');
            $q->execute([$name, substr((string) ($data['category'] ?? 'video'), 0, 40), substr(trim((string) ($data['description'] ?? '')), 0, 500), $workflowJson, $defaults, (int)$data['id']]);
            json_response(['ok' => true, 'id' => (int)$data['id']]);
        }
        $q = db()->prepare('INSERT INTO workflow_templates(name,category,description,workflow_json,defaults_json) VALUES(?,?,?,?,?)');
        $q->execute([$name, substr((string) ($data['category'] ?? 'video'), 0, 40), substr(trim((string) ($data['description'] ?? '')), 0, 500), $workflowJson, $defaults]);
        json_response(['ok' => true, 'id' => (int) db()->lastInsertId()], 201);
    }
    if ($action === 'template' && $method === 'DELETE') {
        $data = input_json(); $q = db()->prepare('UPDATE workflow_templates SET enabled=0 WHERE id=?'); $q->execute([(int) ($data['id'] ?? 0)]);
        json_response(['ok' => true]);
    }
    if ($action === 'task-detail' && $method === 'GET') {
        $q = db()->prepare('SELECT * FROM tasks WHERE id=? LIMIT 1');
        $q->execute([(int) ($_GET['id'] ?? 0)]);
        $item = $q->fetch();
        if (!$item) json_response(['error' => '任务不存在'], 404);
        json_response(['item' => $item]);
    }
    if ($action === 'tasks' && $method === 'GET') {
        ensure_task_code_column();
        start_comfy_history_sync();
        $typeFilter=(string)($_GET['type']??'video'); $sourceFilter=(string)($_GET['source']??'all');
        if(!in_array($typeFilter,['all','video','image'],true))$typeFilter='video';
        if(!in_array($sourceFilter,['all','studio','shop','comfyui'],true))$sourceFilter='all';
        $where=[];$params=[];
        if($typeFilter!=='all'){$where[]='task_type=?';$params[]=$typeFilter;}
        if($sourceFilter!=='all'){$where[]='source=?';$params[]=$sourceFilter;}
        $tasksSql='SELECT * FROM tasks'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY id DESC LIMIT 200';
        $taskQuery=db()->prepare($tasksSql);$taskQuery->execute($params);$rows=$taskQuery->fetchAll();
        $typeCounts=db()->query('SELECT task_type,COUNT(*) n FROM tasks GROUP BY task_type')->fetchAll();
        $sourceCounts=db()->query('SELECT source,COUNT(*) n FROM tasks GROUP BY source')->fetchAll();
        $scopeCounts=db()->query('SELECT source,task_type,COUNT(*) n FROM tasks GROUP BY source,task_type')->fetchAll();
        $active = array_filter($rows, function ($r) { return in_array($r['status'], ['queued','running'], true) && !empty($r['prompt_id']); });
        if ($active) {
            start_comfy_progress_collector();
            try {
                $queue = comfy_request('/queue');
                $running = []; $pending = [];
                foreach (($queue['queue_running'] ?? []) as $entry) if (isset($entry[1])) $running[] = (string) $entry[1];
                foreach (($queue['queue_pending'] ?? []) as $entry) if (isset($entry[1])) $pending[] = (string) $entry[1];
                foreach ($active as $r) {
                    $status = in_array($r['prompt_id'], $running, true) ? 'running' : (in_array($r['prompt_id'], $pending, true) ? 'queued' : $r['status']);
                    $history = null;
                    if ($status === $r['status'] && !in_array($r['prompt_id'], $running, true) && !in_array($r['prompt_id'], $pending, true)) {
                        $hist = comfy_request('/history/' . rawurlencode($r['prompt_id']));
                        $history = $hist[$r['prompt_id']] ?? null;
                        if ($history && !empty($history['outputs'])) $status = 'completed';
                        elseif ($history && (($history['status']['status_str'] ?? '') === 'error' || !empty($history['status']['messages']))) $status = 'failed';
                    }
                    if ($status !== $r['status'] || $history) {
                        $historyError = $history && $status === 'failed' ? json_encode($history['status']['messages'] ?? $history['status'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
                        $up = db()->prepare('UPDATE tasks SET status=?,started_at=IF(?="running" AND started_at IS NULL,NOW(),started_at),finished_at=IF(? IN ("completed","failed"),NOW(),finished_at),result_json=COALESCE(?,result_json),error_text=COALESCE(?,error_text) WHERE id=?');
                        $up->execute([$status, $status, $status, $history ? json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $historyError, $r['id']]);
                        if ($status !== $r['status']) { $labels=['queued'=>'排队中','running'=>'正在运行','completed'=>'生成完成','failed'=>'执行失败','cancelled'=>'已停止']; add_task_event((int)$r['id'], $status, '任务状态更新为：' . ($labels[$status] ?? $status), $historyError ? ['error'=>$historyError] : null); production_sync_task((int)$r['id'], $status); }
                        $r['status'] = $status; if ($history) $r['result_json'] = json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
            } catch (Throwable $e) { /* Preserve local state when ComfyUI is temporarily unavailable. */ }
            $taskQuery=db()->prepare($tasksSql);$taskQuery->execute($params);$rows=$taskQuery->fetchAll();
        }
        $progressPath = dirname(__DIR__) . '/storage/comfy-progress.json';
        $progressStates = is_file($progressPath) ? json_decode((string)@file_get_contents($progressPath), true) : [];
        if (!is_array($progressStates)) $progressStates = [];
        foreach ($rows as &$row) {
            $row['progress_percent'] = null;
            $row['progress_stage'] = '';
            $row['progress_detail'] = '';
            $row['progress_mode'] = 'indeterminate';
            $row['eta_seconds'] = null;
            maybe_start_osd_postprocess($row);
            if ($row['status'] === 'completed') {
                $row['progress_percent'] = 100; $row['progress_stage'] = '已完成'; $row['progress_mode'] = 'complete'; $row['eta_seconds'] = 0;
                continue;
            }
            if (in_array($row['status'], ['failed','cancelled'], true)) {
                $row['progress_stage'] = $row['status'] === 'failed' ? '任务失败' : '任务已停止';
                continue;
            }
            $estimate = task_history_estimate($row, $rows);
            $state = !empty($row['prompt_id']) ? ($progressStates[(string)$row['prompt_id']] ?? []) : [];
            $fresh = !empty($state['updated_at']) && time() - (int)$state['updated_at'] < 1800;
            if ($row['status'] === 'queued' || $row['status'] === 'submitting') {
                $row['progress_percent'] = 0; $row['progress_stage'] = '等待 GPU 调度'; $row['progress_mode'] = 'queued';
                $row['progress_detail'] = $estimate ? '历史参考约 ' . ceil($estimate['seconds'] / 60) . ' 分钟' : '等待前序任务结束';
                $row['eta_seconds'] = $estimate ? $estimate['seconds'] : null;
                continue;
            }
            $nodeId = $fresh ? (string)($state['node'] ?? '') : '';
            $workflow = json_decode((string)($row['workflow_json'] ?? ''), true);
            $nodeType = $nodeId !== '' && is_array($workflow) ? (string)($workflow[$nodeId]['class_type'] ?? '') : '';
            list($stage, $stagePercent) = task_progress_stage($nodeType);
            if ($fresh && ($state['mode'] ?? '') === 'progress' && (int)($state['max'] ?? 0) > 0) {
                $value = max(0, min((int)$state['max'], (int)($state['value'] ?? 0)));
                $max = (int)$state['max']; $ratio = $value / $max;
                $row['progress_percent'] = (int)round(15 + 72 * $ratio);
                $row['progress_stage'] = $stage;
                $row['progress_detail'] = '实时采样 ' . $value . '/' . $max . ' 步 · 总体进度为阶段估算';
                $row['progress_mode'] = 'live';
                if (!empty($state['node_started_at']) && $ratio > 0.05) {
                    $sampleRemaining = max(0, (int)round((time() - (int)$state['node_started_at']) * (1 - $ratio) / $ratio));
                    $row['eta_seconds'] = $sampleRemaining + 90;
                }
            } elseif ($fresh && ($state['mode'] ?? '') === 'executing') {
                $row['progress_percent'] = $stagePercent; $row['progress_stage'] = $stage;
                $row['progress_detail'] = '阶段位置估算'; $row['progress_mode'] = 'stage';
            } else {
                $row['progress_stage'] = $nodeType ? $stage : 'ComfyUI 正在生成';
                if ($estimate && !empty($row['started_at'])) {
                    $elapsedSeconds = max(0, time() - strtotime($row['started_at']));
                    $row['progress_percent'] = min(92, (int)round(100 * $elapsedSeconds / max(1, $estimate['seconds'])));
                    $row['progress_mode'] = 'estimate';
                    $row['progress_detail'] = $elapsedSeconds >= $estimate['seconds'] ? '超过历史参考时长，仍在运行' : '按 ' . $estimate['samples'] . ' 条同工作流记录估算';
                    $row['eta_seconds'] = max(0, $estimate['seconds'] - $elapsedSeconds);
                } else {
                    $row['progress_detail'] = '等待 ComfyUI 当前节点上报进度';
                }
            }
        }
        unset($row);
        foreach ($rows as &$row) {
            unset($row['workflow_json'], $row['source_workflow_json']);
            if (isset($row['prompt_text']) && mb_strlen((string) $row['prompt_text']) > 160) {
                $row['prompt_text'] = mb_substr((string) $row['prompt_text'], 0, 160) . '…';
            }
            $decoded = json_decode((string) ($row['result_json'] ?? ''), true);
            if (!is_array($decoded)) continue;
            $outputs = [];
            foreach (($decoded['outputs'] ?? []) as $nodeId => $output) {
                if (!is_array($output)) continue;
                $slim = [];
                foreach (['videos', 'gifs', 'images'] as $bucket) {
                    foreach (($output[$bucket] ?? []) as $file) {
                        if (!is_array($file) || empty($file['filename'])) continue;
                        $slim[$bucket][] = ['filename' => (string) $file['filename'], 'subfolder' => (string) ($file['subfolder'] ?? ''), 'type' => (string) ($file['type'] ?? 'output')];
                    }
                }
                if ($slim) $outputs[(string) $nodeId] = $slim;
            }
            $row['result_json'] = json_encode(['outputs' => $outputs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        unset($row);
        json_response(['items' => $rows, 'type_counts'=>$typeCounts, 'source_counts'=>$sourceCounts, 'scope_counts'=>$scopeCounts, 'type_filter'=>$typeFilter, 'source_filter'=>$sourceFilter]);
    }
    if ($action === 'task-events' && $method === 'GET') {
        $q=db()->prepare('SELECT event_type,message,details_json,created_at FROM task_events WHERE task_id=? ORDER BY id ASC');$q->execute([(int)($_GET['id']??0)]);
        json_response(['items'=>$q->fetchAll()]);
    }
    if ($action === 'task-review' && $method === 'POST') {
        $data=input_json();$id=(int)($data['id']??0);
        $q=db()->prepare('SELECT id,task_code,task_type,status,settings_json FROM tasks WHERE id=? LIMIT 1');$q->execute([$id]);$task=$q->fetch();
        if(!$task||$task['task_type']!=='video'||$task['status']!=='completed')json_response(['error'=>'仅已完成的视频任务可以做质量验收'],409);
        $allowed=['speaker_assignment','extra_voice','visual_text','prop_color','identity_scene'];$checks=[];$rawChecks=is_array($data['checks']??null)?$data['checks']:[];
        foreach($allowed as$key)$checks[$key]=!empty($rawChecks[$key]);
        $settings=json_decode((string)$task['settings_json'],true);if(!is_array($settings))$settings=[];
        $review=['checks'=>$checks,'reviewed_at'=>gmdate('Y-m-d H:i:s'),'complete'=>!in_array(false,$checks,true)];
        $settings['qa_review']=$review;$json=json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        db()->prepare('UPDATE tasks SET settings_json=? WHERE id=?')->execute([$json,$id]);
        add_task_event($id,'quality_review',$review['complete']?'管理员完成视频质量验收':'管理员保存了视频质量验收进度',$review);
        $handoffError = production_apply_review($id, $review);
        if ($handoffError !== null) json_response(['error'=>$handoffError,'review'=>$review], 422);
        json_response(['ok'=>true,'review'=>$review]);
    }
    if ($action === 'productions' && $method === 'GET') {
        json_response(['items' => production_list()]);
    }
    if ($action === 'production' && $method === 'POST') {
        $data = input_json();
        $created = production_create((string)($data['title'] ?? ''), (int)($data['template_id'] ?? 0), is_array($data['shots'] ?? null) ? $data['shots'] : []);
        if (!empty($created['error'])) json_response(['error' => $created['error']], (int)($created['status'] ?? 422));
        json_response($created, 201);
    }
    if ($action === 'production-reject' && $method === 'POST') {
        $data = input_json();
        $rejected = production_reject((int)($data['shot_id'] ?? 0), (string)($data['note'] ?? ''));
        if (!empty($rejected['error'])) json_response(['error' => $rejected['error']], (int)($rejected['status'] ?? 422));
        json_response($rejected);
    }
    if ($action === 'production-assemble' && $method === 'POST') {
        $data = input_json();
        $assembled = production_assemble((int)($data['id'] ?? 0));
        if (!empty($assembled['error'])) json_response(['error' => $assembled['error']], (int)($assembled['status'] ?? 422));
        json_response($assembled);
    }
    if ($action === 'production-download' && $method === 'GET') {
        ensure_production_tables();
        $query = db()->prepare('SELECT final_path FROM productions WHERE id=? LIMIT 1');
        $query->execute([(int)($_GET['id'] ?? 0)]);
        $path = production_safe_file((int)($_GET['id'] ?? 0), (string)$query->fetchColumn());
        if (!$path) json_response(['error' => '成片还没有拼接好'], 404);
        header('Content-Type: video/mp4');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="production-' . (int)$_GET['id'] . '.mp4"');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
    if ($action === 'production-frame' && $method === 'GET') {
        ensure_production_tables();
        $query = db()->prepare('SELECT production_id, last_frame_path FROM production_shots WHERE id=? LIMIT 1');
        $query->execute([(int)($_GET['shot_id'] ?? 0)]);
        $shot = $query->fetch();
        $path = $shot ? production_safe_file((int)$shot['production_id'], (string)$shot['last_frame_path']) : null;
        if (!$path) json_response(['error' => '尾帧还没有'], 404);
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
    if ($action === 'task-osd' && $method === 'POST') {
        $data=input_json();$id=(int)($data['id']??0);
        $q=db()->prepare('SELECT id,task_code,status,settings_json,result_json FROM tasks WHERE id=? LIMIT 1');$q->execute([$id]);$task=$q->fetch();
        if(!$task||$task['status']!=='completed')json_response(['error'=>'只能为已完成的任务补加 OSD'],409);
        $settings=json_decode((string)$task['settings_json'],true);if(!is_array($settings))$settings=[];
        $current=$settings['osd']??[];if(in_array($current['status']??'', ['queued','processing'], true))json_response(['error'=>'该任务的 OSD 正在处理中'],409);
        $result=json_decode((string)$task['result_json'],true);$hasMp4=false;
        foreach(($result['outputs']??[])as$output)foreach(['videos','gifs','images']as$bucket)foreach(($output[$bucket]??[])as$file){$ext=strtolower(pathinfo((string)($file['filename']??''),PATHINFO_EXTENSION));if($ext==='mp4'){$hasMp4=true;break 3;}}
        if(!$hasMp4)json_response(['error'=>'该任务没有可处理的视频文件'],422);
        $clean=static function($value,int $limit,string $fallback):string{$text=preg_replace('/\s+/u',' ',trim(strip_tags((string)$value)));$text=mb_substr((string)$text,0,$limit);return $text!==''?$text:$fallback;};
        $clock=normalize_osd_clock($data);
        if(!$clock)json_response(['error'=>'OSD 日期时间无效，请精确到分钟'],422);
        $dateTime=$clock['date_time'];
        $camera=$clean($data['camera']??'',30,'码头右侧机位');
        $advertisement=$clean($data['advertisement']??'',30,'凯尔电脑');
        $settings['osd']=array_merge(['enabled'=>true],$clock,['camera'=>$camera,'advertisement'=>$advertisement,'status'=>'queued','error'=>null]);
        $settingsJson=json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        db()->prepare('UPDATE tasks SET settings_json=? WHERE id=?')->execute([$settingsJson,$id]);
        add_task_event($id,'postprocess_queued','管理员提交 OSD 后期合成',['date_time'=>$dateTime,'camera'=>$camera,'advertisement'=>$advertisement]);
        maybe_start_osd_postprocess(['id'=>$id,'settings_json'=>$settingsJson]);
        json_response(['ok'=>true,'task_code'=>$task['task_code'],'status'=>'queued','message'=>'OSD 后期合成已加入后台；原视频保留，不会重跑 H3'],202);
    }
    if ($action === 'task-download' && $method === 'GET') {
        $q = db()->prepare('SELECT status,source,result_json,settings_json FROM tasks WHERE id=? LIMIT 1');
        $q->execute([(int)($_GET['id'] ?? 0)]); $task = $q->fetch();
        if (!$task) json_response(['error'=>'任务尚未完成或记录不存在'], 404);
        $status = (string)$task['status'];
        $settings = json_decode((string)$task['settings_json'], true);
        $settings = is_array($settings) ? $settings : [];
        $stagedExternal = (string)$task['source'] === 'comfyui' && !empty($settings['staged_gate']);
        $allowRunningArtifacts = $stagedExternal && in_array($status, ['running', 'queued'], true);
        if ($status !== 'completed' && !$allowRunningArtifacts) json_response(['error'=>'任务尚未完成或记录不存在'], 404);
        $result = json_decode((string)$task['result_json'], true);
        $artifacts = [];
        foreach (($result['outputs'] ?? []) as $output) {
            foreach (['videos','gifs','images'] as $key) foreach (($output[$key] ?? []) as $file) if (!empty($file['filename'])) $artifacts[] = $file;
        }
        $index = (int)($_GET['artifact'] ?? -1);
        if (!isset($artifacts[$index])) json_response(['error'=>'生成文件记录不存在'], 404);
        $file = $artifacts[$index];
        $filename = (string)$file['filename']; $subfolder = trim((string)($file['subfolder'] ?? ''), '/');
        $type = (string)($file['type'] ?? 'output');
        if ($type !== 'output' || $filename !== basename($filename) || preg_match('/[\r\n]/', $filename) || strpos($subfolder, '..') !== false || strpos($subfolder, '\\') !== false || strpos($subfolder, ':') !== false) {
            json_response(['error'=>'生成文件路径不安全或类型不受支持'], 400);
        }
        $roots = [];
        foreach ([app_config()['output_dir'], app_config()['comfy_output_dir']] as $configuredRoot) {
            $resolvedRoot = realpath($configuredRoot);
            if ($resolvedRoot && is_dir($resolvedRoot)) $roots[$resolvedRoot] = true;
        }
        $path = false;
        foreach (array_keys($roots) as $root) {
            $candidate = $root . DIRECTORY_SEPARATOR . ($subfolder !== '' ? $subfolder . DIRECTORY_SEPARATOR : '') . $filename;
            $resolvedPath = realpath($candidate);
            if ($resolvedPath && strpos($resolvedPath, $root . DIRECTORY_SEPARATOR) === 0 && is_file($resolvedPath) && is_readable($resolvedPath)) { $path = $resolvedPath; break; }
        }
        if (!$path) json_response(['error'=>'输出文件暂不可访问'], 404);
        $size = filesize($path); $start = 0; $end = $size - 1; $partial = false;
        if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $matches)) {
            if ($matches[1] === '' && $matches[2] !== '') $start = max(0, $size - (int)$matches[2]);
            else { $start = (int)$matches[1]; if ($matches[2] !== '') $end = min($end, (int)$matches[2]); }
            if ($start > $end || $start >= $size) { header('Content-Range: bytes */' . $size); http_response_code(416); exit; }
            $partial = true;
        }
        $length = $end - $start + 1;
        $mime = function_exists('mime_content_type') ? (mime_content_type($path) ?: 'application/octet-stream') : 'application/octet-stream';
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'generated-file';
        http_response_code($partial ? 206 : 200);
        header('Content-Type: ' . $mime); header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes'); header('Content-Length: ' . $length);
        if ($partial) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        $disposition = !empty($_GET['download']) ? 'attachment' : 'inline';
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Cache-Control: private, no-store');
        while (ob_get_level() > 0) ob_end_clean();
        $stream = fopen($path, 'rb'); fseek($stream, $start);
        while ($length > 0 && !feof($stream)) { $chunk = fread($stream, min(1048576, $length)); if ($chunk === false || $chunk === '') break; echo $chunk; $length -= strlen($chunk); }
        fclose($stream); exit;
    }
    if ($action === 'production-submit' && $method === 'POST') {
        $input = input_json();
        $built = production_make_payload((int)($input['shot_id'] ?? 0));
        if (!empty($built['error'])) json_response(['error' => $built['error']], (int)($built['status'] ?? 422));
        $data = $built['data'];
        $action = 'submit';
    }
    if ($action === 'submit' && $method === 'POST') {
        if (!isset($data) || !is_array($data)) $data = input_json();
        $prompt = trim((string) ($data['prompt'] ?? ''));
        $workflow = $data['workflow'] ?? null;
        if ($prompt === '' || !is_array($workflow) || !$workflow) json_response(['error' => '提示词和 API 格式工作流不能为空'], 422);
        $taskType = (string)($data['task_type'] ?? 'video');
        if (!in_array($taskType, ['video','text_to_image','image_to_image'], true)) json_response(['error'=>'不支持的任务类型'], 422);
        $gate = production_gate();
        if (!$gate['open']) json_response(['error' => implode(' ', $gate['reasons'])], 409);
        if ($taskType === 'video') {
            $resolutionChoice = strtoupper(trim((string) ($data['resolution'] ?? '540P')));
            $resolutionBlock = video_resolution_block(gpu_telemetry(), $resolutionChoice);
            if ($resolutionBlock !== null) json_response(['error' => $resolutionBlock], 422);
            if (video_requests_spoken_audio($data) && empty($data['accept_native_speech'])) {
                json_response(['error' => '这段会让 H3 自己念台词，以往常把字幕烧进画面。请改成「无对白」，或在页面上明确确认仍使用原生口播。'], 422);
            }
        }
        $images = is_array($data['images'] ?? null) ? array_values($data['images']) : [];
        $carryTaskId = (int) ($data['carry_task_id'] ?? 0);
        if ($taskType === 'video' && $carryTaskId > 0) {
            $workflowMarkers = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($workflowMarkers) || strpos($workflowMarkers, '{{IMAGE_1}}') === false) {
                json_response(['error' => '接上一段要选用带 {{IMAGE_1}} 的图生视频工作流。'], 422);
            }
            $prepared = task_prepare_carry_image($carryTaskId);
            if (!empty($prepared['error'])) json_response(['error' => $prepared['error']], (int) ($prepared['status'] ?? 422));
            array_unshift($images, $prepared['name']);
        }
        if ($taskType === 'image_to_image' && count($images) !== 1) json_response(['error'=>'图生图必须且只能选择一张参考图'], 422);
        if ($taskType === 'text_to_image' && count($images) > 0) json_response(['error'=>'文生图不接收参考图，请改选图生图'], 422);
        $workflowMarkers = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $usesFrameGuide = $taskType === 'video' && is_string($workflowMarkers) && strpos($workflowMarkers, '{{GUIDE_FRAME_INDEX}}') !== false && strpos($workflowMarkers, '{{IMAGE_2}}') !== false;
        if ($usesFrameGuide && count($images) !== 2) json_response(['error'=>'中段关键帧锚定工作流必须上传两张完整画面：第一张是视频首帧，第二张是指定秒数的画面锚点'], 422);
        try { $speakerPlan = normalize_speaker_plan($data['speaker_plan'] ?? []); }
        catch (InvalidArgumentException $e) { json_response(['error'=>$e->getMessage()], 422); }
        $propContinuity = mb_substr(trim(strip_tags((string)($data['prop_continuity'] ?? ''))), 0, 1000);
        $guideFrameSeconds = max(0.1, min(14.9, (float)($data['guide_frame_seconds'] ?? 7.5)));
        $templateId = (int)($data['template_id'] ?? 0);
        if ($templateId > 0) {
            $templateCheck = db()->prepare('SELECT category FROM workflow_templates WHERE id=? AND enabled=1');
            $templateCheck->execute([$templateId]);
            $templateCategory = (string)$templateCheck->fetchColumn();
            $expectedCategory = $taskType === 'video' ? 'video' : $taskType;
            if ($templateCategory !== '' && $templateCategory !== $expectedCategory) json_response(['error'=>'所选工作流类型与当前任务类型不匹配，请重新选择工作流'], 422);
        }
        $negative = (string) ($data['negative_prompt'] ?? '');
        $creativePreset = $taskType === 'video' ? substr(trim((string)($data['creative_preset'] ?? '')), 0, 40) : '';
        $rawOsd = is_array($data['osd'] ?? null) ? $data['osd'] : [];
        $osdCamera = preg_replace('/\s+/u', ' ', trim(strip_tags((string)($rawOsd['camera'] ?? '码头右侧机位'))));
        $osdAd = preg_replace('/\s+/u', ' ', trim(strip_tags((string)($rawOsd['advertisement'] ?? '凯尔电脑'))));
        $osdEnabled = $creativePreset === 'ancient_cctv' && !empty($rawOsd['enabled']);
        $osdEpoch = $osdEnabled ? normalize_osd_clock($rawOsd) : null;
        if ($osdEnabled && !$osdEpoch) json_response(['error'=>'请设置有效的 OSD 日期和时间，精确到分钟'], 422);
        $settings = ['task_type'=>'video','base_prompt'=>$prompt,'negative_prompt'=>$negative,'creative_preset'=>$creativePreset,'osd'=>array_merge(['enabled'=>$osdEnabled],$osdEpoch??[],['camera'=>mb_substr($osdCamera ?: '码头右侧机位',0,30),'advertisement'=>mb_substr($osdAd ?: '凯尔电脑',0,30),'status'=>$osdEnabled?'queued':'disabled']),'language'=>$data['language'] ?? '无对白','emotion'=>$data['emotion'] ?? '自然','speed'=>$data['speed'] ?? '标准','resolution'=>$data['resolution'] ?? '540P','duration'=>$data['duration'] ?? 15,'shot_mode'=>$data['shot_mode'] ?? '一镜到底（默认）','camera'=>$data['camera'] ?? '固定机位','transition'=>$data['transition'] ?? '无转场（默认）','visual_style'=>$data['visual_style'] ?? '自然写实电影感','identity'=>$data['identity'] ?? '严格锁定（默认）','background_people'=>$data['background_people'] ?? '背景人物弱化并保持静止','audio_policy'=>$data['audio_policy'] ?? '停止人声，保留环境/背景声','gpu_count'=>count(gpu_telemetry()),'seed'=>null,'images'=>$images];
        $seed = (string) max(0, (int) ($data['seed'] ?? random_int(1, 2147483646)));
        $settings['seed'] = $seed;
        if ($carryTaskId > 0) $settings['carry_task_id'] = $carryTaskId;
        $settings['speaker_plan'] = $speakerPlan;
        $settings['prop_continuity'] = $propContinuity;
        $settings['guide_frame_seconds'] = $guideFrameSeconds;
        $settings['accept_native_speech'] = $taskType === 'video' && video_requests_spoken_audio($data) && !empty($data['accept_native_speech']);
        $settings['production_gate'] = ['open' => true, 'checked_at' => gmdate('c')];
        $speakerLock = $settings['language'] === '无对白' || $settings['audio_policy'] === '无对白，仅保留环境/背景声' ? '' : ("\n" . '说话人身份与声线锁定：提示词明确的角色姓名、身份、年龄、性别与声线为固定绑定；每句对白只由标注的角色说出，不得串角或互换。男角色使用男声，女角色使用女声；未成年角色使用符合其年龄的童声。S1/S2等说话人标签仅为制作指令，不得念出。只说明确写出的台词，不补台词。');
        $dialogue = $settings['language'] === '无对白' || $settings['audio_policy'] === '无对白，仅保留环境/背景声' ? '无任何人物对白或人声；保留自然环境声与背景声。' : ('对白语言：' . $settings['language'] . '；情绪：' . $settings['emotion'] . '；语速：' . $settings['speed'] . '。仅演绎提示词明确写出的台词；最后一句结束后闭口，不再说话或发出人声，继续保留环境声与背景声。' . $speakerLock);
        $shotInstruction = $settings['shot_mode'] === '一镜到底（默认）' ? '一镜到底，连续自然，不自行添加转场或镜头切换。' : '严格按提示词中的逐镜头时间轴执行；不得额外增加镜头或转场。';
        $transitionInstruction = $settings['transition'] === '无转场（默认）' ? '不添加转场。' : ('只允许指定的“' . $settings['transition'] . '”，不得自行增加其他转场。');
        $director = "\n\n导演控制：\n" . $dialogue . "\n镜头结构：" . $shotInstruction . "\n机位与运镜：" . $settings['camera'] . "。\n转场：" . $transitionInstruction . "\n影像风格：" . $settings['visual_style'] . "。\n人物一致性：" . $settings['identity'] . "；面部五官清晰稳定、眼睛自然，不变脸、不畸变。\n背景人物：" . $settings['background_people'] . "；避免人物融合、复制或突然运动。\n画面规格：" . $settings['resolution'] . "；目标时长：" . (int)$settings['duration'] . " 秒。\n禁止字幕、标题、招牌、海报、屏幕及背景中任何可读文字；动作克制自然。";
        $fullPrompt = trim((string)($data['full_prompt'] ?? '')) !== '' ? trim((string)$data['full_prompt']) : $prompt . $director;
        if (strpos($fullPrompt, '禁止字幕') === false) $fullPrompt .= "\n禁止字幕、标题、招牌、海报、屏幕及背景中任何可读文字。";
        if ($speakerLock !== '' && strpos($fullPrompt, '说话人身份与声线锁定：') === false) $fullPrompt .= $speakerLock;
        $speakerPlanText = speaker_plan_prompt($speakerPlan);
        if ($speakerPlanText !== '' && video_requests_spoken_audio($data) && strpos($fullPrompt, '对白角色与声线映射（制作指令，不可念出）：') === false) $fullPrompt .= $speakerPlanText;
        if ($propContinuity !== '' && strpos($fullPrompt, '关键道具颜色连续性：') === false) $fullPrompt .= "\n关键道具颜色连续性：" . $propContinuity . '。跨镜头保持同一物品的外形、材质和颜色，不重绘、不变色；关键帧参考优先。';
        $sizeMap = ['320P' => [608, 352, 0.2], '540P' => [960, 544, 0.5], '720P' => [1280, 720, 0.9], '1080P' => [1344, 768, 0.98]];
        $resolutionKey = strtoupper(trim((string) $settings['resolution']));
        list($workflowWidth, $workflowHeight, $workflowMegapixels) = $sizeMap[$resolutionKey] ?? $sizeMap['540P'];
        $workflowSeconds = max(1, min(15, (int) $settings['duration']));
        $workflowFrames = max(5, (int) round($workflowSeconds * 24));
        $workflowFrames += (5 - ($workflowFrames % 17)) % 17;
        $guideFrameIndex = (int)max(0, min($workflowFrames - 1, round($guideFrameSeconds * 24)));
        $vars = ['{{PROMPT}}' => $fullPrompt, '{{NEGATIVE_PROMPT}}' => $negative, '{{SEED}}' => (int) $seed, '{{WIDTH}}' => $workflowWidth, '{{HEIGHT}}' => $workflowHeight, '{{LENGTH}}' => $workflowFrames, '{{MEGAPIXELS}}' => $workflowMegapixels, '{{GUIDE_FRAME_INDEX}}' => $guideFrameIndex, '{{LANGUAGE}}' => (string)$settings['language'], '{{EMOTION}}' => (string)$settings['emotion'], '{{SPEED}}' => (string)$settings['speed'], '{{RESOLUTION}}' => (string)$settings['resolution'], '{{DURATION}}' => (string)$settings['duration'], '{{SHOT_MODE}}' => (string)$settings['shot_mode'], '{{CAMERA}}' => (string)$settings['camera'], '{{TRANSITION}}' => (string)$settings['transition'], '{{VISUAL_STYLE}}' => (string)$settings['visual_style'], '{{IDENTITY}}' => (string)$settings['identity'], '{{BACKGROUND_PEOPLE}}' => (string)$settings['background_people'], '{{AUDIO_POLICY}}' => (string)$settings['audio_policy']];
        foreach (($settings['images'] ?? []) as $i=>$imageName) $vars['{{IMAGE_' . ($i+1) . '}}'] = (string)$imageName;
        if ($taskType !== 'video') {
            $imageWidth = max(512, min(1536, (int)round(max(512, min(1536, (int)($data['width'] ?? 1024))) / 64) * 64));
            $imageHeight = max(512, min(1536, (int)round(max(512, min(1536, (int)($data['height'] ?? 1024))) / 64) * 64));
            $imageSteps = max(4, min(30, (int)($data['steps'] ?? 8)));
            $imageDenoise = max(0.1, min(1.0, (float)($data['denoise'] ?? 0.65)));
            $imageMegapixels = round(($imageWidth * $imageHeight) / 1000000, 2);
            $settings = ['task_type'=>$taskType,'base_prompt'=>$prompt,'negative_prompt'=>$negative,'width'=>$imageWidth,'height'=>$imageHeight,'steps'=>$imageSteps,'denoise'=>$imageDenoise,'seed'=>(int)$seed,'images'=>$images,'gpu_count'=>count(gpu_telemetry())];
            $fullPrompt = $prompt;
            $vars = ['{{PROMPT}}'=>$prompt,'{{NEGATIVE_PROMPT}}'=>$negative,'{{SEED}}'=>(int)$seed,'{{WIDTH}}'=>$imageWidth,'{{HEIGHT}}'=>$imageHeight,'{{STEPS}}'=>$imageSteps,'{{MEGAPIXELS}}'=>$imageMegapixels,'{{DENOISE}}'=>$imageDenoise];
            foreach ($images as $i=>$imageName) $vars['{{IMAGE_' . ($i+1) . '}}'] = (string)$imageName;
        }
        $rendered = replace_workflow_vars($workflow, $vars);
        if ($taskType === 'video') $rendered = workflow_prefix_video_outputs_by_day($rendered);
        $templateName = substr((string) ($data['template_name'] ?? '自定义工作流'), 0, 120);
        ensure_task_code_column();
        $code = task_code($templateName . ' ' . $prompt, $taskType === 'video' ? 'video' : 'image');
        $status = 'submitting'; $error = null; $result = null;
        $sourceWorkflow = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ensure_task_code_column();
        $q = db()->prepare('INSERT INTO tasks(task_code,source,task_type,template_id,template_name,status,prompt_text,settings_json,source_workflow_json,workflow_json) VALUES(?,"studio",?,?,?,"submitting",?,?,?,?)');
        $q->execute([$code,$taskType==='video'?'video':'image',!empty($data['template_id']) ? (int) $data['template_id'] : null, $templateName, $fullPrompt, json_encode($settings, JSON_UNESCAPED_UNICODE), $sourceWorkflow, json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $taskId=(int)db()->lastInsertId();add_task_event($taskId,'created','任务已创建：'.$code);add_task_event($taskId,'submitting','正在提交 ComfyUI');
        try {
            $result = comfy_request('/prompt', ['prompt'=>$rendered, 'client_id'=>'h3studio']);
            if (empty($result['prompt_id'])) throw new RuntimeException('ComfyUI 未返回 prompt_id：' . json_encode($result, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            $error=mb_substr($e->getMessage(),0,4000);
            db()->prepare('UPDATE tasks SET status="failed",finished_at=NOW(),error_text=? WHERE id=?')->execute([$error,$taskId]);
            add_task_event($taskId,'failed','提交失败：'.$error,['error'=>$error]);
            if (!empty($data['production_shot_id'])) production_bind_task((int)$data['production_shot_id'], $taskId, 'failed');
            json_response(['ok'=>false,'task_code'=>$code,'status'=>'failed','error'=>$error],502);
        }
        $promptId=(string)$result['prompt_id'];
        try {
            db()->prepare('UPDATE tasks SET prompt_id=?,status="queued",result_json=? WHERE id=?')->execute([$promptId,json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$taskId]);
        } catch (Throwable $e) {
            error_log('[H3Studio accepted but tracking update failed] '.$e->getMessage());
            if (!empty($data['production_shot_id'])) production_bind_task((int)$data['production_shot_id'], $taskId, 'queued');
            json_response(['ok'=>true,'task_code'=>$code,'status'=>'submitting','prompt_id'=>$promptId,'tracking_warning'=>'ComfyUI 已接收任务，但任务状态保存暂时失败；请勿重复提交。刷新任务列表或检查数据库连接。'],202);
        }
        add_task_event($taskId,'submitted','已提交至 ComfyUI 队列',['prompt_id'=>$promptId]);
        if (!empty($data['production_shot_id'])) production_bind_task((int)$data['production_shot_id'], $taskId, 'queued');
        if (!empty($settings['osd']['enabled'])) maybe_start_osd_postprocess(['id'=>$taskId,'settings_json'=>json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        json_response(['ok'=>true,'task_code'=>$code,'status'=>'queued'],202);
    }
    if ($action === 'task' && $method === 'POST') {
        $data = input_json(); $id = (int) ($data['id'] ?? 0); $op = (string) ($data['op'] ?? '');
        $q = db()->prepare('SELECT * FROM tasks WHERE id=?'); $q->execute([$id]); $task = $q->fetch();
        if (!$task) json_response(['error'=>'任务不存在'], 404);
        if ($op === 'delete') { if (in_array($task['status'], ['submitting','queued','running'], true)) json_response(['error'=>'提交中或运行中的任务请先确认状态/停止，再删除记录'], 409); $d=db()->prepare('DELETE FROM tasks WHERE id=?'); $d->execute([$id]); json_response(['ok'=>true,'note'=>'仅删除任务记录，输出文件保留']); }
        if ($op === 'stop') {
            if (($task['source'] ?? 'studio') === 'shop') json_response(['error'=>'SHOP 生图任务请在 SHOP 后台停止，保持与 SHOP 串行队列状态一致'], 409);
            if (!$task['prompt_id'] || !in_array($task['status'], ['queued','running'], true)) json_response(['error'=>'任务当前不可停止'], 409);
            $queue = comfy_request('/queue'); $running=[]; $pending=[];
            foreach (($queue['queue_running'] ?? []) as $e) if(isset($e[1])) $running[]=(string)$e[1];
            foreach (($queue['queue_pending'] ?? []) as $e) if(isset($e[1])) $pending[]=(string)$e[1];
            if (in_array($task['prompt_id'], $pending, true)) comfy_request('/queue', ['delete'=>[$task['prompt_id']]]);
            elseif (in_array($task['prompt_id'], $running, true)) comfy_request('/interrupt', []);
            else json_response(['error'=>'ComfyUI 队列中已找不到该任务，请刷新状态'], 409);
            db()->prepare('UPDATE tasks SET status="cancelled",finished_at=NOW() WHERE id=?')->execute([$id]);add_task_event($id,'cancelled','管理员停止了此任务');
            json_response(['ok'=>true]);
        }
        if ($op === 'retry') {
            if (($task['source'] ?? 'studio') === 'shop') json_response(['error'=>'SHOP 生图任务请在 SHOP 后台重新排队，避免绕过 SHOP 的串行队列'], 409);
            $retryGate = production_gate();
            if (!$retryGate['open']) json_response(['error' => implode(' ', $retryGate['reasons'])], 409);
            $workflow=json_decode($task['workflow_json'],true); if(!is_array($workflow)) json_response(['error'=>'保存的工作流 JSON 已损坏'],422);
            $retrySettings=json_decode((string)$task['settings_json'],true);if(!is_array($retrySettings))$retrySettings=[];
            if (($task['task_type'] ?? 'video') === 'video') {
                $workflow = workflow_prefix_video_outputs_by_day($workflow);
                $retryResolutionBlock = video_resolution_block(gpu_telemetry(), (string)($retrySettings['resolution'] ?? ''));
                if ($retryResolutionBlock !== null) json_response(['error' => $retryResolutionBlock], 422);
            }
            if(!empty($retrySettings['osd']['enabled'])){$retrySettings['osd']['status']='queued';$retrySettings['osd']['error']=null;}
            $retrySettingsJson=json_encode($retrySettings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            ensure_task_code_column();
            $retryType=($retrySettings['task_type']??'video')==='video'?'video':'image';
            $newCode=task_code($task['template_name'].' '.$task['prompt_text'],$retryType);$ins=db()->prepare('INSERT INTO tasks(task_code,source,task_type,template_id,template_name,status,prompt_text,settings_json,source_workflow_json,workflow_json) VALUES(?,"studio",?,?,?,"submitting",?,?,?,?)');
            $ins->execute([$newCode,$retryType,$task['template_id'],$task['template_name'],$task['prompt_text'],$retrySettingsJson,$task['source_workflow_json'],$task['workflow_json']]);$newId=(int)db()->lastInsertId();
            add_task_event($newId,'created','从失败/历史任务重新创建：'.$newCode,['source_task_id'=>$id]);
            try{$res=comfy_request('/prompt',['prompt'=>$workflow,'client_id'=>'h3studio']);if(empty($res['prompt_id']))throw new RuntimeException('ComfyUI 未返回 prompt_id：'.json_encode($res,JSON_UNESCAPED_UNICODE));}
            catch(Throwable $e){$err=mb_substr($e->getMessage(),0,4000);db()->prepare('UPDATE tasks SET status="failed",error_text=?,finished_at=NOW() WHERE id=?')->execute([$err,$newId]);add_task_event($newId,'failed','重试提交失败：'.$err,['error'=>$err]);json_response(['error'=>$err,'task_code'=>$newCode],502);}
            try{db()->prepare('UPDATE tasks SET prompt_id=?,status="queued",result_json=? WHERE id=?')->execute([$res['prompt_id'],json_encode($res,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$newId]);}
            catch(Throwable $e){error_log('[H3Studio retry accepted but tracking update failed] '.$e->getMessage());json_response(['ok'=>true,'task_code'=>$newCode,'status'=>'submitting','tracking_warning'=>'ComfyUI 已接收任务，但状态保存失败；请勿重复提交。'],202);}
            add_task_event($newId,'submitted','重试已提交至 ComfyUI 队列',['prompt_id'=>$res['prompt_id']]);if(!empty($retrySettings['osd']['enabled']))maybe_start_osd_postprocess(['id'=>$newId,'settings_json'=>$retrySettingsJson]);json_response(['ok'=>true,'task_code'=>$newCode],202);
        }
        json_response(['error'=>'未知任务操作'], 400);
    }
    if ($action === 'upload-image' && $method === 'POST') {
        if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) json_response(['error'=>'图片上传失败'],422);
        $f=$_FILES['image']; if($f['size']>app_config()['upload_max_mb']*1024*1024) json_response(['error'=>'图片超过上传限制'],413);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)) json_response(['error'=>'仅支持 JPG、PNG、WebP'],415);
        $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg');
        $stored = 'h3-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
        $c=app_config(); $ch=curl_init($c['comfy_url'].'/upload/image');
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>60,CURLOPT_POSTFIELDS=>['image'=>new CURLFile($f['tmp_name'],$mime,$stored)]]);
        $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
        $res=json_decode((string)$body,true); if($body===false||$status>=400||empty($res['name'])) json_response(['error'=>'ComfyUI 图片上传失败：'.($err?:mb_substr((string)$body,0,700))],502);
        json_response(['ok'=>true,'file'=>$res]);
    }
    if ($action === 'carry-tasks' && $method === 'GET') {
        $rows = db()->query("SELECT id, task_code, template_name, finished_at FROM tasks WHERE source='studio' AND task_type='video' AND status='completed' ORDER BY id DESC LIMIT 20")->fetchAll();
        $items = [];
        foreach ($rows as $row) {
            if (production_task_mp4((int) $row['id']) === null) continue;
            $items[] = ['id' => (int) $row['id'], 'task_code' => $row['task_code'], 'template_name' => $row['template_name']];
        }
        json_response(['items' => $items]);
    }
    if ($action === 'task-dub' && $method === 'GET') {
        ensure_task_dub_table();
        $taskId = (int) ($_GET['task_id'] ?? 0);
        $q = db()->prepare('SELECT id, task_id, line_text, mode, status, error_text, created_at, finished_at FROM task_dubs WHERE task_id=? ORDER BY id DESC LIMIT 1');
        $q->execute([$taskId]);
        $row = $q->fetch();
        json_response(['item' => $row ?: null]);
    }
    if ($action === 'task-dub-file' && $method === 'GET') {
        ensure_task_dub_table();
        $q = db()->prepare('SELECT output_path, mode, status FROM task_dubs WHERE id=? LIMIT 1');
        $q->execute([(int) ($_GET['id'] ?? 0)]);
        $row = $q->fetch();
        if (!$row || (string) $row['status'] !== 'completed' || !$row['output_path']) json_response(['error' => '后期成片还不存在'], 404);
        $root = realpath(dirname(__DIR__) . '/storage/dubs');
        $path = realpath(dirname(__DIR__) . '/storage/dubs/' . basename((string) $row['output_path']));
        if (!$root || !$path || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) json_response(['error' => '后期文件丢失'], 404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($ext === 'wav' ? 'audio/wav' : 'video/mp4'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="dub-' . (int) ($_GET['id'] ?? 0) . '.' . $ext . '"');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
    if ($action === 'task-dub' && $method === 'POST') {
        ensure_task_dub_table();
        $data = input_json();
        $taskId = (int) ($data['id'] ?? 0);
        $text = trim((string) ($data['text'] ?? ''));
        $voiceId = (int) ($data['voice_id'] ?? 0);
        $mode = (string) ($data['mode'] ?? 'voiceover');
        if ($text === '' || mb_strlen($text) > 200) json_response(['error' => '台词请写在 200 字以内'], 422);
        if (!in_array($mode, ['voiceover', 'lipsync'], true)) json_response(['error' => '后期只接受旁白或对口型'], 422);
        $task = db()->prepare('SELECT id, status, task_type, source FROM tasks WHERE id=? LIMIT 1');
        $task->execute([$taskId]);
        $row = $task->fetch();
        if (!$row || $row['status'] !== 'completed' || $row['task_type'] !== 'video' || $row['source'] !== 'studio') json_response(['error' => '只能给已完成的工作台视频补后期'], 409);
        if (production_task_mp4($taskId) === null) json_response(['error' => '成片文件还读不到'], 409);
        $voice = db()->prepare('SELECT id, name, sample_path FROM voice_profiles WHERE id=?');
        $voice->execute([$voiceId]);
        if (!$voice->fetch()) json_response(['error' => '请选择一条音色档案'], 422);
        $busy = db()->prepare('SELECT id FROM task_dubs WHERE task_id=? AND status IN ("queued","running") LIMIT 1');
        $busy->execute([$taskId]);
        if ($busy->fetch()) json_response(['error' => '这条片子的后期还在做，等它结束再交'], 409);
        $gate = production_gate();
        if (!$gate['open']) json_response(['error' => implode(' ', $gate['reasons'])], 409);
        db()->prepare('INSERT INTO task_dubs(task_id, line_text, voice_profile_id, mode, status) VALUES(?,?,?,?,?)')->execute([$taskId, $text, $voiceId, $mode, 'queued']);
        $dubId = (int) db()->lastInsertId();
        $out = [];
        $exit = 0;
        exec(dub_worker_command($dubId), $out, $exit);
        if ($exit !== 0) {
            db()->prepare('UPDATE task_dubs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute(['无法启动后期进程', $dubId]);
            json_response(['error' => '无法启动后期进程'], 500);
        }
        add_task_event($taskId, 'dub_queued', $mode === 'lipsync' ? '已排队：先念台词，再对口型' : '已排队：旁白替换音轨', ['dub_id' => $dubId, 'mode' => $mode]);
        json_response(['ok' => true, 'id' => $dubId, 'status' => 'queued'], 202);
    }
    if ($action === 'scene-runs' && $method === 'GET') {
        json_response(['items' => scene_public_rows()]);
    }
    if ($action === 'scene-run-file' && $method === 'GET') {
        ensure_scene_tables();
        $id = (int) ($_GET['id'] ?? 0);
        $query = db()->prepare('SELECT final_path FROM scene_runs WHERE id=? AND status="completed" LIMIT 1');
        $query->execute([$id]);
        $row = $query->fetch();
        $root = realpath(scene_storage_dir());
        $path = $row ? realpath((string) $row['final_path']) : false;
        if (!$root || !$path || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) json_response(['error' => '成片还不存在'], 404);
        header('Content-Type: video/mp4');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="scene-run-' . $id . '.mp4"');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }
    if ($action === 'scene-shot-file' && $method === 'GET') {
        ensure_scene_tables();
        $runId = (int) ($_GET['run_id'] ?? 0);
        $position = (int) ($_GET['position'] ?? 0);
        $kind = (string) ($_GET['kind'] ?? '');
        if ($runId < 1 || $position < 1 || $position > 4 || !in_array($kind, ['still', 'video'], true)) json_response(['error' => '文件不存在'], 404);
        $path = $kind === 'still' ? scene_shot_still_file($runId, $position) : scene_shot_video_file($runId, $position);
        $root = realpath(scene_storage_dir());
        $file = realpath($path);
        if (!$root || !$file || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) json_response(['error' => '这一场的文件还不存在'], 404);
        header('Content-Type: ' . ($kind === 'still' ? 'image/jpeg' : 'video/mp4'));
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, no-store');
        readfile($file);
        exit;
    }
    if ($action === 'scene-run' && $method === 'POST') {
        ensure_scene_tables();
        $data = input_json();
        $op = (string) ($data['op'] ?? 'create');
        if ($op !== 'stop') {
            json_response(['error' => scene_paste_redraw_retired()], 409);
        }
        if ($op === 'stop' || $op === 'resume' || $op === 'redo') {
            $runId = (int) ($data['id'] ?? 0);
            $query = db()->prepare('SELECT * FROM scene_runs WHERE id=? LIMIT 1');
            $query->execute([$runId]);
            $run = $query->fetch();
            if (!$run) json_response(['error' => '这组穿场景不存在'], 404);
            $locked = scene_lock_held();
            if ($op === 'stop') {
                if (!in_array((string) $run['status'], ['queued', 'running', 'cancelling'], true)) json_response(['error' => '这组已经结束'], 409);
                if ($locked) {
                    db()->prepare('UPDATE scene_runs SET status="cancelling" WHERE id=? AND status IN ("queued","running")')->execute([$runId]);
                } else {
                    db()->prepare('UPDATE scene_runs SET status="cancelled", error_text=NULL, finished_at=NOW() WHERE id=?')->execute([$runId]);
                }
                scene_interrupt_run($runId);
                json_response(['ok' => true, 'status' => $locked ? 'cancelling' : 'cancelled']);
            }
            $stalled = (string) $run['status'] === 'running' && !$locked;
            if ($locked) json_response(['error' => '这组还在跑，先停止再改'], 409);
            if ($op === 'redo') {
                $position = (int) ($data['position'] ?? 0);
                $shot = db()->prepare('SELECT id FROM scene_run_shots WHERE run_id=? AND position=? LIMIT 1');
                $shot->execute([$runId, $position]);
                if (!$shot->fetch()) json_response(['error' => '没有这一场'], 404);
                foreach ([scene_shot_still_file($runId, $position), scene_shot_video_file($runId, $position), scene_storage_dir() . '/run-' . $runId . '-shot-' . $position . '-plate.jpg'] as $path) {
                    if (is_file($path)) unlink($path);
                }
                $final = scene_storage_dir() . '/run-' . $runId . '-final.mp4';
                if (is_file($final)) unlink($final);
                db()->prepare('UPDATE scene_run_shots SET status="pending", still_task_id=NULL, video_task_id=NULL, error_text=NULL WHERE run_id=? AND position=?')->execute([$runId, $position]);
                db()->prepare('UPDATE scene_runs SET status="queued", final_path=NULL, error_text=NULL, finished_at=NULL WHERE id=?')->execute([$runId]);
            } else {
                if (!in_array((string) $run['status'], ['failed', 'cancelled'], true) && !$stalled) json_response(['error' => '这组还不能继续'], 409);
                db()->prepare('UPDATE scene_runs SET status="queued", final_path=NULL, error_text=NULL, finished_at=NULL WHERE id=?')->execute([$runId]);
            }
            $out = [];
            $exit = 0;
            exec(scene_worker_command($runId), $out, $exit);
            if ($exit !== 0) {
                db()->prepare('UPDATE scene_runs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute(['无法启动穿场景进程', $runId]);
                json_response(['error' => '无法启动穿场景进程'], 500);
            }
            json_response(['ok' => true, 'id' => $runId, 'status' => 'queued'], 202);
        }
        $person = str_replace('\\', '/', trim((string) ($data['person_image'] ?? '')));
        $personNote = trim((string) ($data['person_note'] ?? ''));
        $scenes = $data['scenes'] ?? [];
        if ($person === '' || strpos($person, '..') !== false) json_response(['error' => '请先上传人物照片'], 422);
        if (mb_strlen($personNote) > 80) json_response(['error' => '人物外观请写在 80 字以内'], 422);
        if (!is_array($scenes) || count($scenes) < 2 || count($scenes) > 4) json_response(['error' => '请上传 2 到 4 个场景'], 422);
        $busy = db()->query('SELECT id FROM scene_runs WHERE status IN ("queued","running","cancelling") LIMIT 1')->fetch();
        if ($busy) json_response(['error' => '已有一组穿场景在做，等它结束再交'], 409);
        $gate = production_gate();
        if (!$gate['open']) json_response(['error' => implode(' ', $gate['reasons'])], 409);
        $clean = [];
        try {
            comfy_input_path($person);
            foreach (array_values($scenes) as $index => $scene) {
                $image = str_replace('\\', '/', trim((string) ($scene['image'] ?? '')));
                $actionText = trim((string) ($scene['action'] ?? ''));
                $seconds = (int) ($scene['duration'] ?? 6);
                if ($image === '' || strpos($image, '..') !== false || $actionText === '' || mb_strlen($actionText) > 80) {
                    json_response(['error' => '第 ' . ($index + 1) . ' 场需要一张场景图，动作写在 80 字以内'], 422);
                }
                if (!in_array($seconds, [6, 8, 15], true)) {
                    json_response(['error' => '第 ' . ($index + 1) . ' 场时长只接受 6、8 或 15 秒'], 422);
                }
                comfy_input_path($image);
                $clean[] = ['image' => $image, 'action' => $actionText, 'duration' => $seconds];
            }
        } catch (Throwable $e) {
            json_response(['error' => $e->getMessage()], 422);
        }
        db()->prepare('INSERT INTO scene_runs(title, person_image, person_note, duration_seconds, status) VALUES(?,?,?,?,?)')->execute(['人物穿场景', $person, $personNote, (int) $clean[0]['duration'], 'queued']);
        $runId = (int) db()->lastInsertId();
        $insertShot = db()->prepare('INSERT INTO scene_run_shots(run_id, position, scene_image, action_text, duration_seconds, status) VALUES(?,?,?,?,?,?)');
        foreach ($clean as $index => $scene) {
            $insertShot->execute([$runId, $index + 1, $scene['image'], $scene['action'], $scene['duration'], 'pending']);
        }
        $out = [];
        $exit = 0;
        exec(scene_worker_command($runId), $out, $exit);
        if ($exit !== 0) {
            db()->prepare('UPDATE scene_runs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute(['无法启动穿场景进程', $runId]);
            json_response(['error' => '无法启动穿场景进程'], 500);
        }
        json_response(['ok' => true, 'id' => $runId, 'status' => 'queued'], 202);
    }
    if ($action === 'voices' && $method === 'GET') {
        ensure_voice_generation_table();
        start_tts_service_if_needed();
        $items=db()->query('SELECT id,name,language,notes,status,created_at FROM voice_profiles ORDER BY id DESC')->fetchAll();
        json_response(['items'=>$items,'tts_configured'=>tts_service_online()]);
    }
    if ($action === 'voice-generations' && $method === 'GET') {
        ensure_voice_generation_table();
        json_response(['items'=>db()->query('SELECT id,generation_code,voice_profile_id,voice_name,text_content,language,emotion,speed,status,error_text,created_at,started_at,finished_at FROM voice_generations ORDER BY id DESC LIMIT 100')->fetchAll(),'tts_configured'=>tts_service_online()]);
    }
    if ($action === 'voice-generate' && $method === 'POST') {
        ensure_voice_generation_table();
        $data=input_json();$voiceId=(int)($data['voice_id']??0);$text=trim((string)($data['text']??''));
        if($text===''||mb_strlen($text)>2000) json_response(['error'=>'请输入文本（最多 2000 字）'],422);
        $q=db()->prepare('SELECT id,name,sample_path,status FROM voice_profiles WHERE id=?');$q->execute([$voiceId]);$voice=$q->fetch();
        if(!$voice) json_response(['error'=>'请选择有效的音色档案'],422);
        if(!app_config()['tts_api_url']) json_response(['error'=>'TTS 服务尚未配置。需要先部署 CosyVoice 并设置 TTS_API_URL'],503);
        $lang=substr(trim((string)($data['language']??'普通话')),0,40);$emotion=substr(trim((string)($data['emotion']??'自然')),0,40);$speed=substr(trim((string)($data['speed']??'标准')),0,20);
        $code=task_code($emotion.' '.$text,'voice');
        db()->prepare('INSERT INTO voice_generations(generation_code,voice_profile_id,voice_name,text_content,language,emotion,speed,status) VALUES(?,?,?,?,?,?,?,?)')->execute([$code,$voiceId,$voice['name'],$text,$lang,$emotion,$speed,'queued']);
        $id=(int)db()->lastInsertId();$cmd=voice_worker_command($id);
        $out=[];$exit=0;exec($cmd,$out,$exit);
        if($exit!==0){db()->prepare('UPDATE voice_generations SET status="failed",error_text=?,finished_at=NOW() WHERE id=?')->execute(['无法启动语音生成工作进程',$id]);json_response(['error'=>'无法启动生成进程，请检查 PHP-FPM 执行权限'],500);}
        json_response(['ok'=>true,'id'=>$id,'generation_code'=>$code,'status'=>'queued'],202);
    }
    if ($action === 'voice-generation-audio' && $method === 'GET') {
        ensure_voice_generation_table();$q=db()->prepare('SELECT audio_path FROM voice_generations WHERE id=? AND status="completed"');$q->execute([(int)($_GET['id']??0)]);$v=$q->fetch();
        if(!$v||!$v['audio_path']) json_response(['error'=>'生成音频不存在'],404);
        $root=realpath(dirname(__DIR__).'/storage/uploads/voice-generations');$path=realpath(dirname(__DIR__).'/storage/uploads/voice-generations/'.$v['audio_path']);
        if(!$root||!$path||strpos($path,$root.DIRECTORY_SEPARATOR)!==0||!is_file($path)) json_response(['error'=>'生成音频文件丢失'],404);
        header('Content-Type: audio/wav');header('Content-Length: '.filesize($path));header('Content-Disposition: inline; filename="voice-'.(int)($_GET['id']??0).'.wav"');header('Cache-Control: private, no-store');readfile($path);exit;
    }
    if ($action === 'voice-generation' && $method === 'DELETE') {
        ensure_voice_generation_table();$data=input_json();$id=(int)($data['id']??0);$q=db()->prepare('SELECT audio_path FROM voice_generations WHERE id=?');$q->execute([$id]);$item=$q->fetch();
        if($item){$st=db()->prepare('SELECT status FROM voice_generations WHERE id=?');$st->execute([$id]);if(in_array($st->fetchColumn(),['queued','running'],true))json_response(['error'=>'排队中或正在生成的记录不能删除'],409);$root=dirname(__DIR__).'/storage/uploads/voice-generations/';$path=$item['audio_path']?$root.basename($item['audio_path']):'';if($path&&is_file($path))unlink($path);db()->prepare('DELETE FROM voice_generations WHERE id=?')->execute([$id]);}
        json_response(['ok'=>true]);
    }
    if ($action === 'voice-generation' && $method === 'POST') {
        ensure_voice_generation_table();$data=input_json();$id=(int)($data['id']??0);$q=db()->prepare('SELECT * FROM voice_generations WHERE id=?');$q->execute([$id]);$old=$q->fetch();
        if(!$old) json_response(['error'=>'生成记录不存在'],404);
        if(!in_array($old['status'],['failed','completed'],true)) json_response(['error'=>'只有已结束的记录可以重新生成'],409);
        if(empty($old['voice_profile_id'])) json_response(['error'=>'原音色档案已删除，请选择一个仍存在的音色重新提交'],409);
        $code=task_code($old['emotion'].' '.$old['text_content'],'voice');db()->prepare('INSERT INTO voice_generations(generation_code,voice_profile_id,voice_name,text_content,language,emotion,speed,status) VALUES(?,?,?,?,?,?,?,?)')->execute([$code,$old['voice_profile_id'],$old['voice_name'],$old['text_content'],$old['language'],$old['emotion'],$old['speed'],'queued']);
        $newId=(int)db()->lastInsertId();$cmd=voice_worker_command($newId);$out=[];$exit=0;exec($cmd,$out,$exit);
        if($exit!==0){db()->prepare('UPDATE voice_generations SET status="failed",error_text=?,finished_at=NOW() WHERE id=?')->execute(['无法启动语音生成工作进程',$newId]);json_response(['error'=>'无法启动生成进程，请检查 PHP-FPM 执行权限'],500);}
        json_response(['ok'=>true,'id'=>$newId,'generation_code'=>$code,'status'=>'queued'],202);
    }
    if ($action === 'voice' && $method === 'POST') {
        if (($_POST['op'] ?? '') === 'create') {
            if(empty($_FILES['sample'])||$_FILES['sample']['error']!==UPLOAD_ERR_OK) json_response(['error'=>'请上传样板录音'],422);
            if(trim((string)($_POST['name']??''))==='') json_response(['error'=>'请填写音色档案名称'],422);
            $f=$_FILES['sample']; if($f['size']>app_config()['upload_max_mb']*1024*1024) json_response(['error'=>'录音超过上传限制'],413);
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); $ext=['audio/mpeg'=>'mp3','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/mp4'=>'m4a','audio/ogg'=>'ogg','audio/flac'=>'flac'][$mime]??null;
            if(!$ext) json_response(['error'=>'仅支持 MP3、WAV、M4A、OGG、FLAC 音频'],415);
            $dir=dirname(__DIR__).'/storage/uploads/voices'; if(!is_dir($dir)&&!mkdir($dir,0750,true)) json_response(['error'=>'音色存储目录不可用'],500);
            $file=bin2hex(random_bytes(20)).'.'.$ext; if(!move_uploaded_file($f['tmp_name'],$dir.'/'.$file)) json_response(['error'=>'无法保存音频样板'],500);
            $q=db()->prepare('INSERT INTO voice_profiles(name,language,sample_path,notes,status) VALUES(?,?,?,?,?)');
            $q->execute([substr(trim((string)($_POST['name']??'')),0,120),substr(trim((string)($_POST['language']??'普通话')),0,40),$file,substr(trim((string)($_POST['notes']??'')),0,1000),'uploaded']);
            json_response(['ok'=>true,'id'=>(int)db()->lastInsertId()],201);
        }
        if (($_POST['op'] ?? '') === 'delete') {
            $id=(int)($_POST['id']??0);$q=db()->prepare('SELECT sample_path FROM voice_profiles WHERE id=?');$q->execute([$id]);$v=$q->fetch();
            if($v){$file=dirname(__DIR__).'/storage/uploads/voices/'.$v['sample_path'];if(is_file($file))unlink($file);db()->prepare('DELETE FROM voice_profiles WHERE id=?')->execute([$id]);}
            json_response(['ok'=>true]);
        }
    }
    if ($action === 'voice-audio' && $method === 'GET') {
        $q=db()->prepare('SELECT sample_path FROM voice_profiles WHERE id=?');$q->execute([(int)($_GET['id']??0)]);$v=$q->fetch();
        if(!$v) json_response(['error'=>'音色档案不存在'],404);
        $path=dirname(__DIR__).'/storage/uploads/voices/'.$v['sample_path']; if(!is_file($path)) json_response(['error'=>'样板录音文件丢失'],404);
        header('Content-Type: '.(mime_content_type($path)?:'application/octet-stream'));header('Content-Length: '.filesize($path));header('Cache-Control: private, no-store');readfile($path);exit;
    }
    json_response(['error'=>'未知接口'], 404);
} catch (Throwable $e) {
    error_log('[H3Studio] ' . $e->getMessage());
    json_response(['error' => app_config()['env'] === 'development' ? $e->getMessage() : '服务暂时不可用，请检查数据库或 ComfyUI 连接'], 500);
}
