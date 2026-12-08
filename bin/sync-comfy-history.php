<?php
declare(strict_types=1);

require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set(app_config()['timezone']);

$dryRun = in_array('--dry-run', $argv, true);
$lockPath = dirname(__DIR__) . '/storage/comfy-history-sync-worker.lock';
foreach (array_slice($argv, 1) as $argument) {
    if ($argument !== '--dry-run') { $lockPath = $argument; break; }
}
$lock = @fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

function history_request(string $path): array
{
    $cfg = app_config();
    $ch = curl_init($cfg['comfy_url'] . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $status < 200 || $status >= 300) {
        throw new RuntimeException('ComfyUI history request failed: HTTP ' . $status . ($error !== '' ? ' ' . $error : ''));
    }
    $data = json_decode($body, true);
    if (!is_array($data)) throw new RuntimeException('ComfyUI history response was not JSON');
    return $data;
}

function history_timestamp(array $entry, string $event): ?string
{
    foreach (($entry['status']['messages'] ?? []) as $message) {
        if (($message[0] ?? '') !== $event) continue;
        $milliseconds = (int)($message[1]['timestamp'] ?? 0);
        if ($milliseconds > 0) return gmdate('Y-m-d H:i:s', (int)floor($milliseconds / 1000));
    }
    return null;
}

function infer_image_product_title(string $prompt, string $filename): string
{
    $rules = [
        ['/\b(?:wireless|business|black-and-white|monochrome)?\s*(?:laser multifunction|multifunction laser) printer\b/i','激光多功能一体机'],
        ['/\b(?:single-function|monochrome|black-and-white)?\s*laser printer\b/i','黑白激光打印机'],
        ['/\bcolor ink-tank (?:business )?printer\b/i','彩色墨仓打印机'],
        ['/\bflatbed document scanner\b/i','A4 平板扫描仪'],
        ['/\b(?:Wi-Fi 6 )?wireless router\b/i','Wi-Fi 6 无线路由器'],
        ['/\b(?:network surveillance|indoor network surveillance) camera\b/i','网络监控摄像机'],
        ['/\bdual-bay (?:business )?NAS(?: enclosure)?\b/i','双盘位 NAS'],
        ['/\bUSB business webcam\b|\bwebcam\b/i','USB 摄像头'],
        ['/\bwireless office mouse\b/i','无线办公鼠标'],
        ['/\bUSB-C docking station\b/i','USB-C 多接口扩展坞'],
        ['/\bUSB-C to USB-C data and charging cable\b/i','USB-C 数据充电线'],
        ['/\bcomputer headset\b/i','头戴式电脑耳机'],
        ['/\bdesktop computer tower\b/i','台式电脑主机'],
        ['/\bdesktop processor\b/i','台式处理器'],
        ['/\bATX motherboard\b/i','ATX 主板'],
        ['/\bdesktop UDIMM memory module\b/i','台式内存条'],
        ['/\bmechanical hard drive\b/i','机械硬盘'],
        ['/\bdesktop graphics card\b/i','桌面显卡'],
        ['/\bdesktop tower air cooler\b/i','塔式 CPU 散热器'],
        ['/\bATX power supply\b/i','ATX 电源'],
        ['/\bATX mid-tower computer case\b/i','ATX 中塔机箱'],
        ['/\b(?:cotton )?crew-neck short-sleeve T-shirt\b/i','圆领短袖 T 恤'],
        ['/\b(?:fleece-lined )?pullover hoodie\b/i','抓绒连帽卫衣'],
    ];
    foreach ($rules as [$pattern,$title]) if (preg_match($pattern, $prompt)) return $title;

    if (preg_match('/product-(\d+)(?:-[a-z0-9-]+)?_\d+/i', $filename, $match)) return '商品 #' . $match[1];
    $firstLine = trim((string)preg_split('/[\r\n。！？.!?;]/u', $prompt, 2)[0]);
    $firstLine = preg_replace('/^(?:please\s+)?(?:generate|create|make|draw|render)\s+(?:one|a|an|the)?\s*(?:photorealistic\s+)?(?:premium\s+)?(?:studio\s+)?(?:product\s+)?(?:catalogue\s+)?(?:photograph|photo|image|picture|render)\s+(?:of\s+)?/i', '', $firstLine);
    $firstLine = preg_replace('/^(?:请)?(?:生成|制作|绘制|创建)(?:一张|一个|一幅)?/u', '', (string)$firstLine);
    $firstLine = trim((string)$firstLine, " \t\n\r\0\x0B,，:：-—");
    if ($firstLine === '') return '未识别商品（查看提示词）';
    return mb_substr($firstLine, 0, 42);
}

function history_image_task(string $promptId, array $entry): ?array
{
    $workflow = $entry['prompt'][2] ?? null;
    if (!is_array($workflow) || !$workflow) return null;
    $images = [];
    $hasVideo = false;
    foreach (($entry['outputs'] ?? []) as $output) {
        foreach (($output['images'] ?? []) as $image) {
            $filename = basename((string)($image['filename'] ?? ''));
            $subfolder = trim((string)($image['subfolder'] ?? ''), '/');
            $type = (string)($image['type'] ?? 'output');
            if ($type !== 'output' || $filename === '' || preg_match('/[\r\n]/', $filename) || strpos($subfolder, '..') !== false || strpos($subfolder, '\\') !== false) continue;
            $available = false;
            foreach ([app_config()['output_dir'],app_config()['comfy_output_dir']] as $root) {
                $resolvedRoot = realpath($root);
                if (!$resolvedRoot || !is_dir($resolvedRoot)) continue;
                $candidate = realpath($resolvedRoot . DIRECTORY_SEPARATOR . ($subfolder !== '' ? $subfolder . DIRECTORY_SEPARATOR : '') . $filename);
                if ($candidate && strpos($candidate, $resolvedRoot . DIRECTORY_SEPARATOR) === 0 && is_file($candidate) && is_readable($candidate)) { $available = true; break; }
            }
            if ($available) $images[] = ['filename'=>$filename,'subfolder'=>$subfolder,'type'=>$type];
        }
        foreach (['videos','gifs'] as $bucket) if (!empty($output[$bucket])) $hasVideo = true;
    }
    if ($hasVideo || !$images) return null;

    $positive = '';
    $negative = '';
    $model = '';
    $width = 0;
    $height = 0;
    $seed = null;
    $steps = null;
    $cfg = null;
    $sampler = '';
    $scheduler = '';
    $hasImageInput = false;
    foreach ($workflow as $node) {
        if (!is_array($node)) continue;
        $type = (string)($node['class_type'] ?? '');
        $inputs = is_array($node['inputs'] ?? null) ? $node['inputs'] : [];
        if (in_array($type, ['UNETLoader','CheckpointLoaderSimple'], true)) {
            $model = (string)($inputs['unet_name'] ?? $inputs['ckpt_name'] ?? '');
        }
        if ($type === 'CLIPTextEncode') {
            $text = (string)($inputs['text'] ?? '');
            if ($positive === '') $positive = $text;
            elseif ($negative === '') $negative = $text;
        }
        if (in_array($type, ['EmptySD3LatentImage','EmptyLatentImage'], true)) {
            $width = (int)($inputs['width'] ?? 0);
            $height = (int)($inputs['height'] ?? 0);
        }
        if ($type === 'KSampler') {
            $seed = $inputs['seed'] ?? null;
            $steps = isset($inputs['steps']) ? (int)$inputs['steps'] : null;
            $cfg = isset($inputs['cfg']) ? (float)$inputs['cfg'] : null;
            $sampler = (string)($inputs['sampler_name'] ?? '');
            $scheduler = (string)($inputs['scheduler'] ?? '');
        }
        if (in_array($type, ['LoadImage','LoadImageFromPath','LoadImageBase64'], true)) $hasImageInput = true;
    }
    $positive = trim($positive);
    if ($positive === '') $positive = 'ComfyUI image task ' . $promptId;
    $started = history_timestamp($entry, 'execution_start');
    $finished = history_timestamp($entry, 'execution_success');
    if (!$started || !$finished) return null;

    $first = $images[0];
    $source = 'comfyui';
    $externalId = 'comfyui-' . $promptId;
    $sourceInterface = 'ComfyUI 直连 API';
    if (preg_match('/(?:^|\/)shop-ai-staging(?:\/|$)/', $first['subfolder']) && preg_match('/^job-(\d+)_/i', $first['filename'], $match)) {
        $source = 'shop';
        $externalId = 'shop-ai-' . $match[1];
        $sourceInterface = 'SHOP 图片队列 → ComfyUI';
    } elseif (preg_match('/(?:^|\/)shop-pending(?:\/|$)/', $first['subfolder'])) {
        $sourceInterface = 'Codex → ComfyUI API';
    }
    $title = infer_image_product_title($positive, $first['filename']);
    $clientId = (string)($entry['prompt'][3]['client_id'] ?? '');
    $taskType = $hasImageInput ? 'image_to_image' : 'text_to_image';
    $settings = [
        'task_type'=>$taskType, 'source'=>$source === 'shop' ? 'SHOP' : 'ComfyUI', 'source_interface'=>$sourceInterface, 'interface_endpoint'=>'/prompt',
        'source_client_id'=>$clientId,
        'model'=>$model, 'width'=>$width, 'height'=>$height, 'seed'=>$seed,
        'steps'=>$steps, 'cfg'=>$cfg, 'sampler'=>$sampler, 'scheduler'=>$scheduler,
        'negative_prompt'=>$negative, 'outputs'=>$images,
    ];
    return [
        'source'=>$source, 'external_request_id'=>$externalId, 'product_title'=>$title,
        'template_name'=>($source === 'shop' ? 'SHOP 商品图' : ($sourceInterface === 'Codex → ComfyUI API' ? 'Codex 文生图' : 'ComfyUI 文生图')) . ' · ' . $title,
        'prompt_id'=>$promptId, 'prompt_text'=>$positive, 'status'=>'completed',
        'created_at'=>$started, 'started_at'=>$started, 'finished_at'=>$finished,
        'settings'=>$settings, 'workflow'=>$workflow, 'result'=>$entry,
    ];
}

try {
    $history = history_request('/history?max_items=100');
    if ($dryRun) {
        $count = 0;
        foreach ($history as $promptId => $entry) {
            if (!is_string($promptId) || !is_array($entry) || ($entry['status']['status_str'] ?? '') !== 'success') continue;
            $task = history_image_task($promptId, $entry);
            if (!$task) continue;
            echo $task['settings']['source_interface'] . ' | ' . $task['product_title'] . ' | ' . $task['external_request_id'] . ' | ' . $promptId . PHP_EOL;
            $count++;
        }
        echo 'eligible=' . $count . PHP_EOL;
        exit(0);
    }
    $pdo = db();
    $selectExternal = $pdo->prepare('SELECT id,status,prompt_id,result_json,external_product_title,settings_json FROM tasks WHERE source=? AND external_request_id=? LIMIT 1');
    $selectPrompt = $pdo->prepare('SELECT id,source FROM tasks WHERE prompt_id=? AND task_type="image" LIMIT 1');
    $update = $pdo->prepare("UPDATE tasks SET task_type='image',template_name=?,prompt_id=?,status='completed',prompt_text=?,settings_json=?,source_workflow_json=?,workflow_json=?,result_json=?,error_text=NULL,external_product_title=IF(external_product_title='' OR external_product_title LIKE 'ComfyUI 图片任务%' OR external_product_title LIKE 'SHOP 图片任务 #%',?,external_product_title),created_at=COALESCE(?,created_at),started_at=COALESCE(?,started_at),finished_at=COALESCE(?,finished_at) WHERE id=?");
    $insert = $pdo->prepare("INSERT INTO tasks(task_code,source,task_type,external_request_id,external_product_id,external_product_title,template_id,template_name,prompt_id,status,prompt_text,settings_json,source_workflow_json,workflow_json,result_json,created_at,started_at,finished_at) VALUES(?,?, 'image', ?, NULL, ?, NULL, ?, ?, 'completed', ?, ?, ?, ?, ?, ?, ?, ?)");
    $imported = 0;
    foreach ($history as $promptId => $entry) {
        if (!is_string($promptId) || !preg_match('/^[a-f0-9-]{36}$/i', $promptId) || !is_array($entry)) continue;
        if (($entry['status']['status_str'] ?? '') !== 'success') continue;
        $task = history_image_task($promptId, $entry);
        if (!$task) continue;
        $settingsJson = json_encode($task['settings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $workflowJson = json_encode($task['workflow'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resultJson = json_encode($task['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($settingsJson) || !is_string($workflowJson) || !is_string($resultJson)) continue;

        $selectExternal->execute([$task['source'],$task['external_request_id']]);
        $existing = $selectExternal->fetch();
        if ($existing) {
            $existingSettings = json_decode((string)$existing['settings_json'], true);
            $titleNeedsRefresh = in_array((string)$existing['external_product_title'], ['', 'ComfyUI 图片任务'], true)
                || preg_match('/^SHOP 图片任务 #\d+$/u', (string)$existing['external_product_title']);
            $sourceNeedsRefresh = !is_array($existingSettings) || empty($existingSettings['source_interface']);
            if ($existing['status'] === 'completed' && (string)$existing['prompt_id'] === $promptId && !empty($existing['result_json']) && !$titleNeedsRefresh && !$sourceNeedsRefresh) continue;
            $update->execute([$task['template_name'],$promptId,$task['prompt_text'],$settingsJson,$workflowJson,$workflowJson,$resultJson,$task['product_title'],$task['created_at'],$task['started_at'],$task['finished_at'],(int)$existing['id']]);
            if ($existing['status'] !== 'completed') add_task_event((int)$existing['id'],'completed','ComfyUI 历史对账：图片生成完成',['prompt_id'=>$promptId]);
            $imported++;
            continue;
        }
        $selectPrompt->execute([$promptId]);
        if ($selectPrompt->fetch()) continue;
        try {
            $code = task_code($task['template_name'] . ' ' . $task['product_title'], 'image');
            $insert->execute([$code,$task['source'],$task['external_request_id'],$task['product_title'],$task['template_name'],$promptId,$task['prompt_text'],$settingsJson,$workflowJson,$workflowJson,$resultJson,$task['created_at'],$task['started_at'],$task['finished_at']]);
            add_task_event((int)$pdo->lastInsertId(),'created','自动从 ComfyUI 历史发现已完成图片任务',['source'=>$task['source'],'prompt_id'=>$promptId]);
            $imported++;
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '23000') throw $e;
        }
    }
    error_log('[H3Studio ComfyUI history sync] checked=' . count($history) . ' imported_or_updated=' . $imported);
} catch (Throwable $e) {
    error_log('[H3Studio ComfyUI history sync] ' . mb_substr($e->getMessage(), 0, 1000));
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
