<?php
declare(strict_types=1);

function scene_paste_redraw_retired(): string
{
    return '穿场景 #1 失败：四段人物和背景都没留住原图。画质变强是因为 Z-Image 以 0.66 整张重绘，光线、室内和完成度高于原照片，H3 只让这张新静帧动起来。人和场景对不上也来自这次重绘。下一套必须保住这次的画面完成度，并把人物和场景拉回原图。在此之前禁止再提交贴图重绘。';
}

function ensure_scene_tables(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS scene_runs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(80) NOT NULL DEFAULT '',
        person_image VARCHAR(255) NOT NULL,
        person_note VARCHAR(80) NOT NULL DEFAULT '',
        duration_seconds TINYINT UNSIGNED NOT NULL DEFAULT 6,
        status VARCHAR(20) NOT NULL DEFAULT 'queued',
        final_path VARCHAR(500) NULL,
        error_text TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        finished_at DATETIME NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS scene_run_shots (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        run_id BIGINT UNSIGNED NOT NULL,
        position TINYINT UNSIGNED NOT NULL,
        scene_image VARCHAR(255) NOT NULL,
        action_text VARCHAR(300) NOT NULL,
        duration_seconds TINYINT UNSIGNED NOT NULL DEFAULT 6,
        still_task_id BIGINT UNSIGNED NULL,
        video_task_id BIGINT UNSIGNED NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        error_text TEXT NULL,
        PRIMARY KEY (id),
        KEY ix_scene_shot_run (run_id, position)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $note = db()->query("SHOW COLUMNS FROM scene_runs LIKE 'person_note'")->fetch();
    if (!$note) {
        db()->exec("ALTER TABLE scene_runs ADD COLUMN person_note VARCHAR(80) NOT NULL DEFAULT '' AFTER person_image");
    }
    $shotDuration = db()->query("SHOW COLUMNS FROM scene_run_shots LIKE 'duration_seconds'")->fetch();
    if (!$shotDuration) {
        db()->exec("ALTER TABLE scene_run_shots ADD COLUMN duration_seconds TINYINT UNSIGNED NOT NULL DEFAULT 6 AFTER action_text");
    }
}

function scene_worker_command(int $id): string
{
    $php = PHP_BINDIR . '/php';
    if (!is_executable($php)) {
        $php = PHP_BINARY;
    }
    $script = dirname(__DIR__) . '/bin/process-scene-run.php';
    $log = dirname(__DIR__) . '/storage/scene-run.log';
    return 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . $id . ' >>' . escapeshellarg($log) . ' 2>&1 </dev/null &';
}

function scene_storage_dir(): string
{
    return dirname(__DIR__) . '/storage/scenes';
}

function scene_shot_still_file(int $runId, int $position): string
{
    return scene_storage_dir() . '/run-' . $runId . '-shot-' . $position . '-still.jpg';
}

function scene_shot_video_file(int $runId, int $position): string
{
    return scene_storage_dir() . '/run-' . $runId . '-shot-' . $position . '.mp4';
}

function scene_lock_held(): bool
{
    $value = db()->query("SELECT IS_USED_LOCK('h3studio-scene-run')")->fetchColumn();
    return $value !== null && (string) $value !== '';
}

function scene_run_status(int $runId): string
{
    $query = db()->prepare('SELECT status FROM scene_runs WHERE id=? LIMIT 1');
    $query->execute([$runId]);
    $status = $query->fetchColumn();
    return $status ? (string) $status : '';
}

function scene_public_rows(): array
{
    ensure_scene_tables();
    $locked = scene_lock_held();
    $runs = db()->query('SELECT * FROM scene_runs ORDER BY id DESC LIMIT 20')->fetchAll();
    $items = [];
    foreach ($runs as $run) {
        $runId = (int) $run['id'];
        $shots = db()->prepare('SELECT position, action_text, duration_seconds, status, error_text FROM scene_run_shots WHERE run_id=? ORDER BY position');
        $shots->execute([$runId]);
        $shotRows = [];
        foreach ($shots->fetchAll() as $shot) {
            $position = (int) $shot['position'];
            $shotRows[] = [
                'position' => $position,
                'action_text' => $shot['action_text'],
                'duration_seconds' => (int) ($shot['duration_seconds'] ?? 6),
                'status' => $shot['status'],
                'error_text' => (string) ($shot['error_text'] ?? ''),
                'still_ready' => is_file(scene_shot_still_file($runId, $position)),
                'video_ready' => is_file(scene_shot_video_file($runId, $position)),
            ];
        }
        $items[] = [
            'id' => $runId,
            'title' => $run['title'],
            'person_note' => (string) ($run['person_note'] ?? ''),
            'status' => $run['status'],
            'stalled' => $run['status'] === 'running' && !$locked,
            'duration_seconds' => (int) $run['duration_seconds'],
            'final_ready' => !empty($run['final_path']) && is_file((string) $run['final_path']),
            'error_text' => (string) ($run['error_text'] ?? ''),
            'shots' => $shotRows,
        ];
    }
    return $items;
}

function scene_template(string $name): array
{
    $query = db()->prepare('SELECT id, name, workflow_json FROM workflow_templates WHERE name=? AND enabled=1 LIMIT 1');
    $query->execute([$name]);
    $row = $query->fetch();
    if (!$row) {
        throw new RuntimeException('缺少工作流模板：' . $name);
    }
    $workflow = json_decode((string) $row['workflow_json'], true);
    if (!is_array($workflow)) {
        throw new RuntimeException('工作流模板损坏：' . $name);
    }
    return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'workflow' => $workflow];
}

function comfy_input_path(string $name): string
{
    $root = realpath(app_config()['comfy_input_dir']);
    $path = $root ? realpath($root . '/' . ltrim($name, '/')) : false;
    if (!$root || !$path || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        throw new RuntimeException('上传的图片不在 ComfyUI 输入目录：' . $name);
    }
    return $path;
}

function scene_submit_workflow(array $template, string $taskType, string $prompt, array $images, array $vars, array $settings): int
{
    $rendered = replace_workflow_vars($template['workflow'], $vars);
    $code = task_code($template['name'] . ' ' . $prompt, $taskType === 'video' ? 'video' : 'image');
    $source = json_encode($template['workflow'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $insert = db()->prepare('INSERT INTO tasks(task_code,source,task_type,template_id,template_name,status,prompt_text,settings_json,source_workflow_json,workflow_json) VALUES(?,"studio",?,?,?,"submitting",?,?,?,?)');
    $insert->execute([
        $code,
        $taskType === 'video' ? 'video' : 'image',
        $template['id'],
        $template['name'],
        $prompt,
        json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $source,
        json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $taskId = (int) db()->lastInsertId();
    add_task_event($taskId, 'created', '穿场景任务已创建：' . $code);
    $result = comfy_request('/prompt', ['prompt' => $rendered, 'client_id' => 'h3studio']);
    if (empty($result['prompt_id'])) {
        $error = 'ComfyUI 未返回 prompt_id';
        db()->prepare('UPDATE tasks SET status="failed", finished_at=NOW(), error_text=? WHERE id=?')->execute([$error, $taskId]);
        throw new RuntimeException($error);
    }
    db()->prepare('UPDATE tasks SET prompt_id=?, status="queued", result_json=? WHERE id=?')->execute([
        (string) $result['prompt_id'],
        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $taskId,
    ]);
    add_task_event($taskId, 'submitted', '已提交至 ComfyUI 队列', ['prompt_id' => $result['prompt_id']]);
    return $taskId;
}

function scene_refresh_task(int $taskId): string
{
    $query = db()->prepare('SELECT id, status, prompt_id FROM tasks WHERE id=? LIMIT 1');
    $query->execute([$taskId]);
    $task = $query->fetch();
    if (!$task) {
        return 'failed';
    }
    if (in_array((string) $task['status'], ['completed', 'failed', 'cancelled'], true)) {
        return (string) $task['status'];
    }
    if (empty($task['prompt_id'])) {
        return (string) $task['status'];
    }
    $queue = comfy_request('/queue');
    $running = array_map(function ($item) {
        return (string) ($item[1] ?? '');
    }, $queue['queue_running'] ?? []);
    $pending = array_map(function ($item) {
        return (string) ($item[1] ?? '');
    }, $queue['queue_pending'] ?? []);
    $promptId = (string) $task['prompt_id'];
    if (in_array($promptId, $running, true)) {
        db()->prepare('UPDATE tasks SET status="running", started_at=COALESCE(started_at, NOW()) WHERE id=?')->execute([$taskId]);
        return 'running';
    }
    if (in_array($promptId, $pending, true)) {
        db()->prepare('UPDATE tasks SET status="queued" WHERE id=?')->execute([$taskId]);
        return 'queued';
    }
    $history = comfy_request('/history/' . rawurlencode($promptId));
    $entry = $history[$promptId] ?? null;
    if (!is_array($entry)) {
        return (string) $task['status'];
    }
    $status = (($entry['status']['status_str'] ?? '') === 'success') ? 'completed' : 'failed';
    $error = $status === 'failed' ? mb_substr(json_encode($entry['status'] ?? [], JSON_UNESCAPED_UNICODE), 0, 1000) : null;
    db()->prepare('UPDATE tasks SET status=?, result_json=?, error_text=?, finished_at=NOW() WHERE id=?')->execute([
        $status,
        json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $error,
        $taskId,
    ]);
    return $status;
}

function scene_task_image_path(int $taskId): ?string
{
    $query = db()->prepare('SELECT result_json FROM tasks WHERE id=? LIMIT 1');
    $query->execute([$taskId]);
    $result = json_decode((string) $query->fetchColumn(), true);
    if (!is_array($result)) {
        return null;
    }
    $roots = [];
    foreach ([app_config()['output_dir'], app_config()['comfy_output_dir'], app_config()['scene_run_output_dir']] as $configured) {
        $resolved = realpath((string) $configured);
        if ($resolved && is_dir($resolved)) {
            $roots[$resolved] = true;
        }
    }
    foreach (($result['outputs'] ?? []) as $output) {
        foreach (($output['images'] ?? []) as $file) {
            $filename = (string) ($file['filename'] ?? '');
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                continue;
            }
            $subfolder = trim((string) ($file['subfolder'] ?? ''), '/');
            foreach (array_keys($roots) as $root) {
                $candidate = $root . DIRECTORY_SEPARATOR . ($subfolder !== '' ? $subfolder . DIRECTORY_SEPARATOR : '') . $filename;
                $path = realpath($candidate);
                if ($path && strpos($path, $root . DIRECTORY_SEPARATOR) === 0 && is_file($path)) {
                    return $path;
                }
            }
        }
    }
    return null;
}

function scene_task_state(int $taskId): string
{
    if ($taskId < 1) {
        return '';
    }
    $query = db()->prepare('SELECT status FROM tasks WHERE id=? LIMIT 1');
    $query->execute([$taskId]);
    $status = $query->fetchColumn();
    return $status ? (string) $status : '';
}

function scene_interrupt_run(int $runId): void
{
    $shots = db()->prepare('SELECT still_task_id, video_task_id FROM scene_run_shots WHERE run_id=?');
    $shots->execute([$runId]);
    $ids = [];
    foreach ($shots->fetchAll() as $shot) {
        foreach (['still_task_id', 'video_task_id'] as $column) {
            $taskId = (int) ($shot[$column] ?? 0);
            if ($taskId > 0) {
                $ids[$taskId] = true;
            }
        }
    }
    if (!$ids) {
        return;
    }
    try {
        $queue = comfy_request('/queue');
    } catch (Throwable $e) {
        return;
    }
    $running = [];
    $pending = [];
    foreach (($queue['queue_running'] ?? []) as $item) {
        if (isset($item[1])) {
            $running[] = (string) $item[1];
        }
    }
    foreach (($queue['queue_pending'] ?? []) as $item) {
        if (isset($item[1])) {
            $pending[] = (string) $item[1];
        }
    }
    $query = db()->prepare('SELECT id, prompt_id, status FROM tasks WHERE id=? LIMIT 1');
    foreach (array_keys($ids) as $taskId) {
        $query->execute([$taskId]);
        $task = $query->fetch();
        if (!$task || empty($task['prompt_id']) || !in_array((string) $task['status'], ['submitting', 'queued', 'running'], true)) {
            continue;
        }
        $promptId = (string) $task['prompt_id'];
        try {
            if (in_array($promptId, $pending, true)) {
                comfy_request('/queue', ['delete' => [$promptId]]);
            } elseif (in_array($promptId, $running, true)) {
                comfy_request('/interrupt', []);
            }
        } catch (Throwable $e) {
            error_log('[H3Studio scene interrupt] ' . $e->getMessage());
        }
        db()->prepare('UPDATE tasks SET status="cancelled", finished_at=NOW() WHERE id=? AND status IN ("submitting","queued","running")')->execute([$taskId]);
        add_task_event($taskId, 'cancelled', '穿场景已停止');
    }
}

function scene_gpu_used_mib(): ?int
{
    $out = [];
    $code = 0;
    exec('nvidia-smi --query-gpu=memory.used --format=csv,noheader,nounits 2>/dev/null', $out, $code);
    if ($code !== 0 || !isset($out[0]) || !is_numeric(trim($out[0]))) {
        return null;
    }
    return (int) trim($out[0]);
}

function scene_release_models(): void
{
    $cfg = app_config();
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => '{"unload_models":true,"free_memory":true}',
        'timeout' => 20,
    ]]);
    @file_get_contents($cfg['comfy_url'] . '/free', false, $context);
    $deadline = time() + 90;
    do {
        $used = scene_gpu_used_mib();
        if ($used === null || $used < 3500) {
            if ($used === null) {
                sleep(8);
            }
            return;
        }
        sleep(5);
    } while (time() < $deadline);
    $used = scene_gpu_used_mib();
    if ($used !== null && $used >= 3500) {
        throw new RuntimeException('显存还占着 ' . $used . ' MiB，已停下来，避免两套模型叠在一张卡上');
    }
}

function scene_wait_task(int $taskId, int $timeoutSeconds, int $runId): string
{
    $deadline = time() + $timeoutSeconds;
    do {
        $runStatus = scene_run_status($runId);
        if ($runStatus === 'cancelling' || $runStatus === 'cancelled') {
            scene_interrupt_run($runId);
            return 'cancelled';
        }
        $status = scene_refresh_task($taskId);
        if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            return $status;
        }
        sleep(15);
    } while (time() < $deadline);
    return 'timeout';
}
