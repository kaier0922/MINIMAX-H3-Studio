<?php
declare(strict_types=1);

function production_sequence_block(array $shots, int $position): ?string
{
    $current = null;
    foreach ($shots as $shot) {
        $pos = (int) ($shot['position'] ?? 0);
        $status = (string) ($shot['status'] ?? '');
        if ($pos < $position && $status !== 'passed') {
            return '上一段还没验收通过，这一段不能提交。';
        }
        if ($pos === $position) {
            $current = $status;
        }
    }
    if ($current === null) {
        return '这一段不在这部片子里。';
    }
    if (!in_array($current, ['pending', 'rejected'], true)) {
        return '这一段还没到可以提交的状态。';
    }
    return null;
}

function ensure_production_tables(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec("CREATE TABLE IF NOT EXISTS productions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        production_code VARCHAR(48) NOT NULL,
        title VARCHAR(120) NOT NULL,
        template_id BIGINT UNSIGNED NOT NULL,
        template_name VARCHAR(120) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        final_path VARCHAR(500) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_production_code (production_code),
        KEY ix_production_status (status, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS production_shots (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        production_id BIGINT UNSIGNED NOT NULL,
        position INT NOT NULL,
        prompt_text TEXT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        task_id BIGINT UNSIGNED NULL,
        carry_image VARCHAR(240) NULL,
        last_frame_path VARCHAR(500) NULL,
        reject_note VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_production_shot (production_id, position),
        KEY ix_production_shot_task (task_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
}

function production_storage_dir(int $productionId): string
{
    $dir = dirname(__DIR__) . '/storage/productions/' . $productionId;
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

function production_make_payload(int $shotId): array
{
    ensure_production_tables();
    $shotQuery = db()->prepare('SELECT s.*, p.template_id, p.template_name, p.status AS production_status FROM production_shots s JOIN productions p ON p.id=s.production_id WHERE s.id=? LIMIT 1');
    $shotQuery->execute([$shotId]);
    $shot = $shotQuery->fetch();
    if (!$shot) {
        return ['error' => '镜头不存在', 'status' => 404];
    }
    if (($shot['production_status'] ?? '') === 'completed') {
        return ['error' => '这部片子已经拼接完成。', 'status' => 409];
    }
    $siblings = db()->prepare('SELECT position, status, carry_image FROM production_shots WHERE production_id=? ORDER BY position ASC');
    $siblings->execute([(int) $shot['production_id']]);
    $shots = $siblings->fetchAll();
    $block = production_sequence_block($shots, (int) $shot['position']);
    if ($block !== null) {
        return ['error' => $block, 'status' => 409];
    }
    $template = db()->prepare('SELECT id, name, category, workflow_json FROM workflow_templates WHERE id=? AND enabled=1');
    $template->execute([(int) $shot['template_id']]);
    $row = $template->fetch();
    if (!$row || (string) $row['category'] !== 'video') {
        return ['error' => '这部片子需要一个可用的视频工作流。', 'status' => 422];
    }
    $workflow = json_decode((string) $row['workflow_json'], true);
    if (!is_array($workflow)) {
        return ['error' => '工作流 JSON 已损坏。', 'status' => 422];
    }
    $images = [];
    if ((int) $shot['position'] > 1) {
        $carry = trim((string) ($shot['carry_image'] ?? ''));
        if ($carry === '') {
            return ['error' => '上一段的尾帧还没准备好，这一段不能提交。', 'status' => 409];
        }
        $encoded = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strpos($encoded, '{{IMAGE_1}}') === false) {
            return ['error' => '下一段要接上一段尾帧，请改用带 {{IMAGE_1}} 的图生视频工作流。', 'status' => 422];
        }
        $images[] = $carry;
    }
    return ['data' => [
        'task_type' => 'video',
        'prompt' => (string) $shot['prompt_text'],
        'template_id' => (int) $row['id'],
        'template_name' => (string) $row['name'],
        'workflow' => $workflow,
        'images' => $images,
        'language' => '无对白',
        'audio_policy' => '无对白，仅保留环境/背景声',
        'resolution' => '540P',
        'duration' => 15,
        'shot_mode' => '一镜到底（默认）',
        'camera' => '固定机位',
        'transition' => '无转场（默认）',
        'visual_style' => '自然写实电影感',
        'identity' => '严格锁定（默认）',
        'background_people' => '背景人物弱化并保持静止',
        'production_shot_id' => (int) $shot['id'],
    ]];
}

function production_bind_task(int $shotId, int $taskId, string $taskStatus): void
{
    ensure_production_tables();
    $status = in_array($taskStatus, ['failed', 'cancelled'], true) ? 'rejected' : 'generating';
    db()->prepare('UPDATE production_shots SET task_id=?, status=?, reject_note=IF(?="rejected", reject_note, "") WHERE id=?')->execute([$taskId, $status, $status, $shotId]);
}

function production_sync_task(int $taskId, string $taskStatus): void
{
    ensure_production_tables();
    $query = db()->prepare('SELECT id, status FROM production_shots WHERE task_id=? LIMIT 1');
    $query->execute([$taskId]);
    $shot = $query->fetch();
    if (!$shot || (string) $shot['status'] === 'passed') {
        return;
    }
    $next = (string) $shot['status'];
    if (in_array($taskStatus, ['submitting', 'queued', 'running'], true)) {
        $next = 'generating';
    } elseif ($taskStatus === 'completed') {
        $next = 'awaiting_review';
    } elseif (in_array($taskStatus, ['failed', 'cancelled'], true)) {
        $next = 'rejected';
    }
    if ($next !== (string) $shot['status']) {
        db()->prepare('UPDATE production_shots SET status=? WHERE id=?')->execute([$next, (int) $shot['id']]);
    }
}

function production_task_mp4(int $taskId): ?string
{
    $query = db()->prepare('SELECT result_json FROM tasks WHERE id=? LIMIT 1');
    $query->execute([$taskId]);
    $raw = $query->fetchColumn();
    $result = json_decode((string) $raw, true);
    if (!is_array($result)) {
        return null;
    }
    $roots = [];
    foreach ([app_config()['output_dir'], app_config()['comfy_output_dir']] as $configured) {
        $resolved = realpath((string) $configured);
        if ($resolved && is_dir($resolved)) {
            $roots[$resolved] = true;
        }
    }
    foreach (($result['outputs'] ?? []) as $output) {
        foreach (['videos', 'gifs', 'images'] as $bucket) {
            foreach (($output[$bucket] ?? []) as $file) {
                $filename = (string) ($file['filename'] ?? '');
                if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mp4') {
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
    }
    return null;
}

function production_upload_frame(string $path): ?string
{
    $mime = function_exists('mime_content_type') ? (mime_content_type($path) ?: 'image/jpeg') : 'image/jpeg';
    $ch = curl_init(app_config()['comfy_url'] . '/upload/image');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => app_config()['comfy_timeout'],
        CURLOPT_POSTFIELDS => ['image' => new CURLFile($path, $mime, basename($path))],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode((string) $body, true);
    if ($body === false || $status >= 400 || empty($decoded['name'])) {
        return null;
    }
    $name = (string) $decoded['name'];
    $subfolder = trim((string) ($decoded['subfolder'] ?? ''), '/');
    return $subfolder !== '' ? $subfolder . '/' . $name : $name;
}

function task_prepare_carry_image(int $taskId): array
{
    $query = db()->prepare('SELECT id, status, task_type FROM tasks WHERE id=? LIMIT 1');
    $query->execute([$taskId]);
    $task = $query->fetch();
    if (!$task || (string) $task['task_type'] !== 'video' || (string) $task['status'] !== 'completed') {
        return ['error' => '只能接上一条已经完成的视频。', 'status' => 422];
    }
    $mp4 = production_task_mp4($taskId);
    if ($mp4 === null) {
        return ['error' => '上一段成片还读不到，尾帧抽不出来。', 'status' => 409];
    }
    $dir = dirname(__DIR__) . '/storage/carry';
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        return ['error' => '尾帧目录不可用。', 'status' => 500];
    }
    $frame = $dir . '/task-' . $taskId . '-last.jpg';
    $ffmpeg = trim((string) @shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($ffmpeg === '') {
        return ['error' => '服务器上没有 ffmpeg，尾帧抽不出来。', 'status' => 500];
    }
    $command = escapeshellarg($ffmpeg) . ' -y -sseof -0.2 -i ' . escapeshellarg($mp4) . ' -frames:v 1 ' . escapeshellarg($frame) . ' 2>/dev/null';
    $output = [];
    $exit = 0;
    exec($command, $output, $exit);
    if ($exit !== 0 || !is_file($frame)) {
        return ['error' => '尾帧抽取失败，这一段先不要接。', 'status' => 502];
    }
    $uploaded = production_upload_frame($frame);
    if ($uploaded === null) {
        return ['error' => '尾帧已抽出，但没有送进 ComfyUI。', 'status' => 502];
    }
    return ['name' => $uploaded];
}

function production_hand_off_frame(int $shotId): ?string
{
    $query = db()->prepare('SELECT * FROM production_shots WHERE id=? LIMIT 1');
    $query->execute([$shotId]);
    $shot = $query->fetch();
    if (!$shot || empty($shot['task_id'])) {
        return '这一段还没有成片，不能交给下一段。';
    }
    $mp4 = production_task_mp4((int) $shot['task_id']);
    if ($mp4 === null) {
        return '成片文件还读不到，尾帧没有抽出。';
    }
    $dir = production_storage_dir((int) $shot['production_id']);
    $frame = $dir . '/shot-' . (int) $shot['position'] . '-last.jpg';
    $ffmpeg = trim((string) @shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($ffmpeg === '') {
        return '服务器上没有 ffmpeg，尾帧抽不出来。';
    }
    $command = escapeshellarg($ffmpeg) . ' -y -sseof -0.2 -i ' . escapeshellarg($mp4) . ' -frames:v 1 ' . escapeshellarg($frame) . ' 2>/dev/null';
    $output = [];
    $exit = 0;
    exec($command, $output, $exit);
    if ($exit !== 0 || !is_file($frame)) {
        return '尾帧抽取失败，这一段先不往下交。';
    }
    db()->prepare('UPDATE production_shots SET last_frame_path=? WHERE id=?')->execute([$frame, $shotId]);
    $next = db()->prepare('SELECT id FROM production_shots WHERE production_id=? AND position=? LIMIT 1');
    $next->execute([(int) $shot['production_id'], (int) $shot['position'] + 1]);
    $nextId = (int) $next->fetchColumn();
    if ($nextId > 0) {
        $uploaded = production_upload_frame($frame);
        if ($uploaded === null) {
            return '尾帧已抽出，但没有送进 ComfyUI，下一段还不能接。';
        }
        db()->prepare('UPDATE production_shots SET carry_image=? WHERE id=?')->execute([$uploaded, $nextId]);
    }
    return null;
}

function production_apply_review(int $taskId, array $review): ?string
{
    ensure_production_tables();
    $query = db()->prepare('SELECT id, status FROM production_shots WHERE task_id=? LIMIT 1');
    $query->execute([$taskId]);
    $shot = $query->fetch();
    if (!$shot || (string) $shot['status'] === 'passed') {
        return null;
    }
    if (empty($review['complete'])) {
        db()->prepare('UPDATE production_shots SET status="awaiting_review" WHERE id=?')->execute([(int) $shot['id']]);
        return null;
    }
    $error = production_hand_off_frame((int) $shot['id']);
    if ($error !== null) {
        return $error;
    }
    db()->prepare('UPDATE production_shots SET status="passed", reject_note="" WHERE id=?')->execute([(int) $shot['id']]);
    return null;
}

function production_public_row(array $production, array $shots): array
{
    $current = null;
    foreach ($shots as $shot) {
        if ((string) $shot['status'] !== 'passed') {
            $current = (int) $shot['position'];
            break;
        }
    }
    return [
        'id' => (int) $production['id'],
        'production_code' => (string) $production['production_code'],
        'title' => (string) $production['title'],
        'template_id' => (int) $production['template_id'],
        'template_name' => (string) $production['template_name'],
        'status' => (string) $production['status'],
        'final_ready' => !empty($production['final_path']) && is_file((string) $production['final_path']),
        'current_position' => $current,
        'shots' => array_map(static function (array $shot): array {
            return [
                'id' => (int) $shot['id'],
                'position' => (int) $shot['position'],
                'prompt_text' => (string) $shot['prompt_text'],
                'status' => (string) $shot['status'],
                'task_id' => $shot['task_id'] !== null ? (int) $shot['task_id'] : null,
                'has_carry_frame' => trim((string) ($shot['carry_image'] ?? '')) !== '',
                'has_last_frame' => trim((string) ($shot['last_frame_path'] ?? '')) !== '' && is_file((string) $shot['last_frame_path']),
                'reject_note' => (string) ($shot['reject_note'] ?? ''),
            ];
        }, $shots),
    ];
}

function production_list(): array
{
    ensure_production_tables();
    $productions = db()->query('SELECT * FROM productions ORDER BY id DESC LIMIT 50')->fetchAll();
    $items = [];
    $shotQuery = db()->prepare('SELECT * FROM production_shots WHERE production_id=? ORDER BY position ASC');
    foreach ($productions as $production) {
        $shotQuery->execute([(int) $production['id']]);
        $shots = $shotQuery->fetchAll();
        foreach ($shots as $shot) {
            if (!empty($shot['task_id']) && (string) $shot['status'] !== 'passed') {
                $task = db()->prepare('SELECT status FROM tasks WHERE id=?');
                $task->execute([(int) $shot['task_id']]);
                $taskStatus = $task->fetchColumn();
                if (is_string($taskStatus)) {
                    production_sync_task((int) $shot['task_id'], $taskStatus);
                }
            }
        }
        $shotQuery->execute([(int) $production['id']]);
        $items[] = production_public_row($production, $shotQuery->fetchAll());
    }
    return $items;
}

function production_create(string $title, int $templateId, array $prompts): array
{
    ensure_production_tables();
    $title = mb_substr(trim(strip_tags($title)), 0, 80);
    $lines = [];
    foreach ($prompts as $prompt) {
        $text = trim(strip_tags((string) $prompt));
        if ($text !== '') {
            $lines[] = mb_substr($text, 0, 4000);
        }
    }
    if ($title === '' || !$lines) {
        return ['error' => '请填写片名，并至少写一段画面。', 'status' => 422];
    }
    if (count($lines) > 8) {
        return ['error' => '一部片子最多 8 段。', 'status' => 422];
    }
    $template = db()->prepare('SELECT id, name, category FROM workflow_templates WHERE id=? AND enabled=1');
    $template->execute([$templateId]);
    $row = $template->fetch();
    if (!$row || (string) $row['category'] !== 'video') {
        return ['error' => '请选择视频工作流。接后段需要带 {{IMAGE_1}} 的图生视频工作流。', 'status' => 422];
    }
    $code = task_code($title, 'video');
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO productions(production_code,title,template_id,template_name,status) VALUES(?,?,?,?,?)')->execute([$code, $title, (int) $row['id'], (string) $row['name'], 'active']);
        $productionId = (int) db()->lastInsertId();
        $insert = db()->prepare('INSERT INTO production_shots(production_id,position,prompt_text,status) VALUES(?,?,?,?)');
        foreach ($lines as $index => $line) {
            $insert->execute([$productionId, $index + 1, $line, 'pending']);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        return ['error' => '片子没有建立：' . mb_substr($e->getMessage(), 0, 200), 'status' => 500];
    }
    return ['ok' => true, 'id' => $productionId, 'production_code' => $code];
}

function production_reject(int $shotId, string $note): array
{
    ensure_production_tables();
    $query = db()->prepare('SELECT * FROM production_shots WHERE id=? LIMIT 1');
    $query->execute([$shotId]);
    $shot = $query->fetch();
    if (!$shot) {
        return ['error' => '镜头不存在', 'status' => 404];
    }
    if ((string) $shot['status'] !== 'awaiting_review') {
        return ['error' => '只有待验收的一段可以判不通过。', 'status' => 409];
    }
    $note = mb_substr(trim(strip_tags($note)), 0, 300);
    db()->prepare('UPDATE production_shots SET status="rejected", reject_note=? WHERE id=?')->execute([$note !== '' ? $note : '验收不通过', $shotId]);
    return ['ok' => true];
}

function production_assemble(int $productionId): array
{
    ensure_production_tables();
    $query = db()->prepare('SELECT * FROM productions WHERE id=? LIMIT 1');
    $query->execute([$productionId]);
    $production = $query->fetch();
    if (!$production) {
        return ['error' => '片子不存在', 'status' => 404];
    }
    $shots = db()->prepare('SELECT * FROM production_shots WHERE production_id=? ORDER BY position ASC');
    $shots->execute([$productionId]);
    $rows = $shots->fetchAll();
    if (!$rows) {
        return ['error' => '这部片子还没有镜头。', 'status' => 422];
    }
    $paths = [];
    foreach ($rows as $shot) {
        if ((string) $shot['status'] !== 'passed' || empty($shot['task_id'])) {
            return ['error' => '还有镜头没有验收通过，不能拼接。', 'status' => 409];
        }
        $mp4 = production_task_mp4((int) $shot['task_id']);
        if ($mp4 === null) {
            return ['error' => '第 ' . (int) $shot['position'] . ' 段的成片文件读不到。', 'status' => 422];
        }
        $paths[] = $mp4;
    }
    $ffmpeg = trim((string) @shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($ffmpeg === '') {
        return ['error' => '服务器上没有 ffmpeg，暂时不能拼接。', 'status' => 500];
    }
    $dir = production_storage_dir($productionId);
    $list = $dir . '/concat.txt';
    $lines = [];
    foreach ($paths as $path) {
        $lines[] = "file '" . str_replace("'", "'\\''", $path) . "'";
    }
    file_put_contents($list, implode("\n", $lines) . "\n");
    $final = $dir . '/final.mp4';
    $command = escapeshellarg($ffmpeg) . ' -y -f concat -safe 0 -i ' . escapeshellarg($list) . ' -c copy ' . escapeshellarg($final) . ' 2>/dev/null';
    $output = [];
    $exit = 0;
    exec($command, $output, $exit);
    if ($exit !== 0 || !is_file($final)) {
        return ['error' => '拼接没有完成，各段原片都还在。', 'status' => 500];
    }
    db()->prepare('UPDATE productions SET status="completed", final_path=? WHERE id=?')->execute([$final, $productionId]);
    return ['ok' => true, 'production_code' => (string) $production['production_code']];
}

function production_safe_file(int $productionId, string $path): ?string
{
    $root = realpath(dirname(__DIR__) . '/storage/productions/' . $productionId);
    $file = realpath($path);
    if (!$root || !$file || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
        return null;
    }
    return $file;
}
