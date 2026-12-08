<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
require dirname(__DIR__) . '/config/production.php';

$id = isset($argv[1]) ? (int) $argv[1] : 0;
if ($id < 1) {
    exit(2);
}
$pdo = db();
$pdo->exec("CREATE TABLE IF NOT EXISTS task_dubs (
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

$lock = $pdo->query("SELECT GET_LOCK('h3studio-shot-dub', 1800)")->fetchColumn();
if ((int) $lock !== 1) {
    exit(3);
}

$job = $pdo->prepare('SELECT d.*, v.sample_path, v.language AS voice_language FROM task_dubs d LEFT JOIN voice_profiles v ON v.id=d.voice_profile_id WHERE d.id=?');
$job->execute([$id]);
$row = $job->fetch();
if (!$row || $row['status'] !== 'queued') {
    exit(0);
}

$tempRaw = null;
$fail = function (string $message) use ($pdo, $id): void {
    $pdo->prepare('UPDATE task_dubs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute([mb_substr($message, 0, 4000), $id]);
    error_log('[H3Studio shot dub ' . $id . '] ' . $message);
};

try {
    $cfg = app_config();
    if ($cfg['tts_api_url'] === '') {
        throw new RuntimeException('TTS_API_URL 尚未配置');
    }
    $queueContext = stream_context_create(['http' => ['timeout' => 5]]);
    $idle = false;
    for ($attempt = 0; $attempt < 480; $attempt++) {
        $queueBody = @file_get_contents($cfg['comfy_url'] . '/queue', false, $queueContext);
        if ($queueBody === false) {
            throw new RuntimeException('无法检查 ComfyUI 队列，后期已停止，避免和视频抢卡');
        }
        $queue = json_decode($queueBody, true) ?: [];
        if (empty($queue['queue_running']) && empty($queue['queue_pending'])) {
            $idle = true;
            break;
        }
        sleep(15);
    }
    if (!$idle) {
        throw new RuntimeException('等待视频任务结束超时，后期已停止');
    }
    $pdo->prepare('UPDATE task_dubs SET status="running" WHERE id=? AND status="queued"')->execute([$id]);
    $free = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => '{"unload_models":true,"free_memory":true}', 'timeout' => 10]]);
    @file_get_contents($cfg['comfy_url'] . '/free', false, $free);

    $video = production_task_mp4((int) $row['task_id']);
    if ($video === null) {
        throw new RuntimeException('成片文件不存在');
    }
    $voiceRoot = realpath(dirname(__DIR__) . '/storage/uploads/voices');
    $sample = $voiceRoot ? realpath($voiceRoot . '/' . basename((string) $row['sample_path'])) : false;
    if (!$sample || strpos($sample, $voiceRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($sample)) {
        throw new RuntimeException('音色样板不存在');
    }
    $outDir = dirname(__DIR__) . '/storage/dubs';
    if (!is_dir($outDir) && !mkdir($outDir, 0750, true)) {
        throw new RuntimeException('后期目录不可用');
    }
    $tempRaw = tempnam(sys_get_temp_dir(), 'h3-dub-');
    if (!$tempRaw) {
        throw new RuntimeException('无法创建临时音频');
    }
    unlink($tempRaw);
    $tempRaw .= '.wav';
    $out = fopen($tempRaw, 'wb');
    if (!$out) {
        throw new RuntimeException('无法创建临时音频');
    }
    $language = trim((string) ($row['voice_language'] ?? '')) !== '' ? $row['voice_language'] : '普通话';
    $instruction = 'You are a helpful assistant. 请用' . $language . '清楚朗读，语速标准，情绪自然。只读文本，不添加任何内容。';
    $ch = curl_init($cfg['tts_api_url'] . '/inference_instruct2');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FILE => $out,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 7200,
        CURLOPT_POSTFIELDS => [
            'tts_text' => $row['line_text'],
            'instruct_text' => $instruction,
            'prompt_wav' => new CURLFile($sample, mime_content_type($sample) ?: 'audio/wav', basename($sample)),
        ],
    ]);
    $ok = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    fclose($out);
    if ($ok === false || $http < 200 || $http >= 300 || !is_file($tempRaw) || filesize($tempRaw) < 1044 || file_get_contents($tempRaw, false, null, 0, 4) !== 'RIFF') {
        $detail = $curlError ?: (is_file($tempRaw) ? trim((string) file_get_contents($tempRaw, false, null, 0, 500)) : '');
        throw new RuntimeException('CosyVoice 没有生成可用音频：' . $detail);
    }

    $ffmpeg = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($ffmpeg === '') {
        throw new RuntimeException('服务器上没有 ffmpeg');
    }
    $finalName = 'dub-' . $id . '.mp4';
    $finalPath = $outDir . '/' . $finalName;
    if ((string) $row['mode'] === 'lipsync') {
        $python = app_config()['musetalk_python'];
        $root = app_config()['musetalk_root'];
        if (!is_executable($python) || !is_file($root . '/scripts/inference.py')) {
            throw new RuntimeException('MuseTalk 还不能从后台启动');
        }
        $work = $outDir . '/work-' . $id;
        if (!is_dir($work) && !mkdir($work, 0750, true)) {
            throw new RuntimeException('对口型工作目录不可用');
        }
        $wav = $work . '/line.wav';
        if (!copy($tempRaw, $wav)) {
            throw new RuntimeException('无法保存对口型用的音频');
        }
        $yaml = "dub:\n  video_path: \"" . str_replace('"', '', $video) . "\"\n  audio_path: \"" . str_replace('"', '', $wav) . "\"\n  result_name: \"" . $finalName . "\"\n";
        if (file_put_contents($work . '/job.yaml', $yaml) === false) {
            throw new RuntimeException('无法写入对口型配置');
        }
        @file_get_contents($cfg['comfy_url'] . '/free', false, $free);
        $cmd = 'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($python) . ' scripts/inference.py --ffmpeg_path /usr/bin --inference_config ' . escapeshellarg($work . '/job.yaml') . ' --result_dir ' . escapeshellarg($work) . ' --batch_size 2 --use_float16 --version v15 --fps 24 --extra_margin 10 --parsing_mode jaw';
        $ffout = [];
        $ffstatus = 0;
        exec($cmd . ' 2>&1', $ffout, $ffstatus);
        $produced = $work . '/v15/' . $finalName;
        if ($ffstatus !== 0 || !is_file($produced)) {
            throw new RuntimeException('对口型失败：' . mb_substr(implode("\n", $ffout), 0, 1200));
        }
        if (!rename($produced, $finalPath)) {
            throw new RuntimeException('对口型结果无法保存');
        }
    } else {
        $cmd = escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($video) . ' -i ' . escapeshellarg($tempRaw) . ' -map 0:v:0 -map 1:a:0 -c:v copy -c:a aac -shortest ' . escapeshellarg($finalPath) . ' 2>&1';
        $ffout = [];
        $ffstatus = 0;
        exec($cmd, $ffout, $ffstatus);
        if ($ffstatus !== 0 || !is_file($finalPath) || filesize($finalPath) < 1000) {
            throw new RuntimeException('旁白合成失败：' . mb_substr(implode("\n", $ffout), 0, 1000));
        }
    }
    $pdo->prepare('UPDATE task_dubs SET status="completed", output_path=?, error_text=NULL, finished_at=NOW() WHERE id=?')->execute([$finalName, $id]);
} catch (Throwable $e) {
    $fail($e->getMessage());
} finally {
    if ($tempRaw && is_file($tempRaw)) {
        unlink($tempRaw);
    }
}
