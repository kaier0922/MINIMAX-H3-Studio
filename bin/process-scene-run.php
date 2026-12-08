<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
require dirname(__DIR__) . '/config/production.php';
require dirname(__DIR__) . '/config/scene_run.php';

$id = isset($argv[1]) ? (int) $argv[1] : 0;
if ($id < 1) {
    exit(2);
}
ensure_scene_tables();
$pdo = db();
$lock = $pdo->query("SELECT GET_LOCK('h3studio-scene-run', 5)")->fetchColumn();
if ((int) $lock !== 1) {
    exit(3);
}

$runQuery = $pdo->prepare('SELECT * FROM scene_runs WHERE id=? LIMIT 1');
$runQuery->execute([$id]);
$run = $runQuery->fetch();
if (!$run || !in_array((string) $run['status'], ['queued', 'running'], true)) {
    exit(0);
}

$failRun = function (string $message) use ($pdo, $id): void {
    $pdo->prepare('UPDATE scene_runs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute([mb_substr($message, 0, 4000), $id]);
    error_log('[H3Studio scene run ' . $id . '] ' . $message);
};
$failRun(scene_paste_redraw_retired());
exit(0);

$finishCancelled = function () use ($pdo, $id): void {
    $pdo->prepare('UPDATE scene_runs SET status="cancelled", error_text=NULL, finished_at=NOW() WHERE id=?')->execute([$id]);
};

$failRun = function (string $message) use ($pdo, $id, $finishCancelled): void {
    $status = scene_run_status($id);
    if ($status === 'cancelling' || $status === 'cancelled') {
        $finishCancelled();
        return;
    }
    $pdo->prepare('UPDATE scene_runs SET status="failed", error_text=?, finished_at=NOW() WHERE id=?')->execute([mb_substr($message, 0, 4000), $id]);
    error_log('[H3Studio scene run ' . $id . '] ' . $message);
};

$failShot = function (int $shotId, string $message) use ($pdo): void {
    $pdo->prepare('UPDATE scene_run_shots SET status="failed", error_text=? WHERE id=?')->execute([mb_substr($message, 0, 1000), $shotId]);
};

try {
    $pdo->prepare('UPDATE scene_runs SET status="running", error_text=NULL WHERE id=? AND status IN ("queued","running")')->execute([$id]);
    if (scene_run_status($id) !== 'running') {
        $finishCancelled();
        exit(0);
    }
    $imageTemplate = scene_template('Z-Image Turbo 图生图');
    $videoTemplate = scene_template('MiniMax H3 本地图生视频');
    $shots = $pdo->prepare('SELECT * FROM scene_run_shots WHERE run_id=? ORDER BY position');
    $shots->execute([$id]);
    $rows = $shots->fetchAll();
    $dir = scene_storage_dir();
    if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
        throw new RuntimeException('穿场景目录不可用');
    }
    $person = comfy_input_path((string) $run['person_image']);
    $ffmpeg = trim((string) shell_exec('command -v ffmpeg 2>/dev/null'));
    if ($ffmpeg === '') {
        throw new RuntimeException('服务器上没有 ffmpeg');
    }
    $note = trim((string) ($run['person_note'] ?? ''));
    $identity = $note !== '' ? '人物外观：' . $note . '。' : '';
    $stopped = function () use ($id, $finishCancelled): bool {
        $status = scene_run_status($id);
        if ($status !== 'cancelling' && $status !== 'cancelled') {
            return false;
        }
        scene_interrupt_run($id);
        $finishCancelled();
        return true;
    };
    $ensureSlot = function () use ($stopped): void {
        if ($stopped()) {
            throw new RuntimeException('已停止');
        }
        scene_release_models();
        $blocked = '显卡还没空';
        for ($attempt = 0; $attempt < 40; $attempt++) {
            if ($stopped()) {
                throw new RuntimeException('已停止');
            }
            $gate = production_gate();
            if (!empty($gate['open'])) {
                return;
            }
            $blocked = implode(' ', $gate['reasons']);
            sleep(15);
        }
        throw new RuntimeException($blocked);
    };
    foreach ($rows as $shot) {
        if ($stopped()) {
            exit(0);
        }
        $shotId = (int) $shot['id'];
        $position = (int) $shot['position'];
        $stillFile = scene_shot_still_file($id, $position);
        $videoFile = scene_shot_video_file($id, $position);
        try {
            if (is_file($videoFile) && filesize($videoFile) > 10000) {
                $pdo->prepare('UPDATE scene_run_shots SET status="done", error_text=NULL WHERE id=?')->execute([$shotId]);
                continue;
            }
            if (!is_file($stillFile)) {
                $pdo->prepare('UPDATE scene_run_shots SET status="still", error_text=NULL WHERE id=?')->execute([$shotId]);
                $stillTaskId = (int) ($shot['still_task_id'] ?? 0);
                $stillState = scene_task_state($stillTaskId);
                if ($stillTaskId > 0 && in_array($stillState, ['submitting', 'queued', 'running'], true)) {
                    $stillState = scene_wait_task($stillTaskId, 1200, $id);
                }
                if ($stillState === 'cancelled' || $stopped()) {
                    $finishCancelled();
                    exit(0);
                }
                if ($stillState !== 'completed') {
                    $scene = comfy_input_path((string) $shot['scene_image']);
                    $plate = $dir . '/run-' . $id . '-shot-' . $position . '-plate.jpg';
                    $plateCmd = escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($scene) . ' -i ' . escapeshellarg($person)
                        . ' -filter_complex ' . escapeshellarg('[0:v]scale=960:544:force_original_aspect_ratio=increase,crop=960:544,setsar=1[bg];[1:v]scale=280:460:force_original_aspect_ratio=increase,crop=280:460,setsar=1[p];[bg][p]overlay=24:60')
                        . ' -frames:v 1 ' . escapeshellarg($plate) . ' 2>&1';
                    $plateOut = [];
                    $plateCode = 0;
                    exec($plateCmd, $plateOut, $plateCode);
                    if ($plateCode !== 0 || !is_file($plate)) {
                        throw new RuntimeException('第 ' . $position . ' 场底图没有生成');
                    }
                    $uploaded = production_upload_frame($plate);
                    if ($uploaded === null) {
                        throw new RuntimeException('第 ' . $position . ' 场底图没有送进 ComfyUI');
                    }
                    $ensureSlot();
                    // 禁止恢复 denoise 0.66：它提升了画质，也换掉了人物和场景。见 scene_paste_redraw_retired()。
                    $stillPrompt = '画面左下角的小图是要锁定的人物。' . $identity . '生成一张完整画面：这个人已经站在场景中，脸、发型、衣服与小图一致，场景、机位和光线与背景一致。去掉小图和硬边。闭嘴，不说话。只有这一个人。不要分屏，不要字幕、招牌、屏幕或任何可读文字。';
                    $seed = random_int(1, 2147483646);
                    $stillTaskId = scene_submit_workflow($imageTemplate, 'image_to_image', $stillPrompt, [$uploaded], [
                        '{{PROMPT}}' => $stillPrompt,
                        '{{NEGATIVE_PROMPT}}' => 'split screen, collage, inset, subtitles, readable text, logo, extra people, open mouth',
                        '{{SEED}}' => $seed,
                        '{{WIDTH}}' => 960,
                        '{{HEIGHT}}' => 544,
                        '{{STEPS}}' => 8,
                        '{{MEGAPIXELS}}' => 0.52,
                        '{{DENOISE}}' => 0.66,
                        '{{IMAGE_1}}' => $uploaded,
                    ], [
                        'task_type' => 'image_to_image',
                        'base_prompt' => $stillPrompt,
                        'scene_run_id' => $id,
                        'images' => [$uploaded],
                        'width' => 960,
                        'height' => 544,
                        'steps' => 8,
                        'denoise' => 0.66,
                        'seed' => $seed,
                    ]);
                    $pdo->prepare('UPDATE scene_run_shots SET still_task_id=? WHERE id=?')->execute([$stillTaskId, $shotId]);
                    $stillState = scene_wait_task($stillTaskId, 1200, $id);
                }
                if ($stillState === 'cancelled' || $stopped()) {
                    $finishCancelled();
                    exit(0);
                }
                if ($stillState !== 'completed') {
                    throw new RuntimeException('第 ' . $position . ' 场静帧失败：' . $stillState);
                }
                $stillPath = scene_task_image_path($stillTaskId);
                if ($stillPath === null) {
                    throw new RuntimeException('第 ' . $position . ' 场静帧没有图片文件');
                }
                $stillOut = [];
                $stillCode = 0;
                exec(escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($stillPath) . ' -vf ' . escapeshellarg('scale=960:544:force_original_aspect_ratio=increase,crop=960:544,setsar=1') . ' -frames:v 1 ' . escapeshellarg($stillFile) . ' 2>&1', $stillOut, $stillCode);
                if ($stillCode !== 0 || !is_file($stillFile)) {
                    throw new RuntimeException('第 ' . $position . ' 场静帧没有收成 960×544');
                }
            }
            $seconds = (int) ($shot['duration_seconds'] ?? 6);
            if (!in_array($seconds, [6, 8, 15], true)) {
                $seconds = 6;
            }
            $frames = (int) round($seconds * 24);
            $frames += (5 - ($frames % 17)) % 17;
            $pdo->prepare('UPDATE scene_run_shots SET status="video", error_text=NULL WHERE id=?')->execute([$shotId]);
            $videoTaskId = (int) ($shot['video_task_id'] ?? 0);
            $videoState = scene_task_state($videoTaskId);
            if ($videoTaskId > 0 && in_array($videoState, ['submitting', 'queued', 'running'], true)) {
                $videoState = scene_wait_task($videoTaskId, $seconds >= 15 ? 4200 : 2400, $id);
            }
            if ($videoState === 'cancelled' || $stopped()) {
                $finishCancelled();
                exit(0);
            }
            if ($videoState !== 'completed') {
                $stillName = production_upload_frame($stillFile);
                if ($stillName === null) {
                    throw new RuntimeException('第 ' . $position . ' 场静帧没有送进视频队列');
                }
                $ensureSlot();
                $action = trim((string) $shot['action_text']);
                $videoPrompt = $identity . '这个人已经在当前场景中。动作：' . $action . '。闭嘴，不说话，不露牙齿。固定机位，一镜到底。无字幕、无招牌、无屏幕、无任何可读文字。只保留轻微环境声。';
                $videoSeed = random_int(1, 2147483646);
                $videoTaskId = scene_submit_workflow($videoTemplate, 'video', $videoPrompt, [$stillName], [
                    '{{PROMPT}}' => $videoPrompt,
                    '{{NEGATIVE_PROMPT}}' => 'subtitles, readable text, logo, open mouth, talking, extra people',
                    '{{SEED}}' => $videoSeed,
                    '{{WIDTH}}' => 960,
                    '{{HEIGHT}}' => 544,
                    '{{LENGTH}}' => $frames,
                    '{{MEGAPIXELS}}' => 0.52,
                    '{{IMAGE_1}}' => $stillName,
                ], [
                    'task_type' => 'video',
                    'base_prompt' => $videoPrompt,
                    'language' => '无对白',
                    'audio_policy' => '无对白，仅保留环境/背景声',
                    'resolution' => '540P',
                    'duration' => $seconds,
                    'scene_run_id' => $id,
                    'images' => [$stillName],
                    'seed' => $videoSeed,
                ]);
                $pdo->prepare('UPDATE scene_run_shots SET video_task_id=? WHERE id=?')->execute([$videoTaskId, $shotId]);
                $videoState = scene_wait_task($videoTaskId, $seconds >= 15 ? 4200 : 2400, $id);
            }
            if ($videoState === 'cancelled' || $stopped()) {
                $finishCancelled();
                exit(0);
            }
            if ($videoState !== 'completed') {
                throw new RuntimeException('第 ' . $position . ' 场视频失败：' . $videoState);
            }
            $mp4 = production_task_mp4($videoTaskId);
            if ($mp4 === null) {
                throw new RuntimeException('第 ' . $position . ' 场成片读不到');
            }
            $muteOut = [];
            $muteCode = 0;
            exec(escapeshellarg($ffmpeg) . ' -y -i ' . escapeshellarg($mp4) . ' -map 0:v:0 -c:v copy -an ' . escapeshellarg($videoFile) . ' 2>&1', $muteOut, $muteCode);
            if ($muteCode !== 0 || !is_file($videoFile)) {
                throw new RuntimeException('第 ' . $position . ' 场去掉模型原声失败');
            }
            $pdo->prepare('UPDATE scene_run_shots SET status="done", error_text=NULL WHERE id=?')->execute([$shotId]);
        } catch (Throwable $e) {
            if (scene_run_status($id) === 'cancelling' || scene_run_status($id) === 'cancelled') {
                $finishCancelled();
                exit(0);
            }
            $failShot($shotId, $e->getMessage());
            throw $e;
        }
    }
    if ($stopped()) {
        exit(0);
    }
    $list = $dir . '/run-' . $id . '-list.txt';
    $lines = [];
    foreach ($rows as $shot) {
        $path = scene_shot_video_file($id, (int) $shot['position']);
        if (!is_file($path)) {
            throw new RuntimeException('第 ' . (int) $shot['position'] . ' 场视频不在拼接列表里');
        }
        $lines[] = "file '" . str_replace("'", "'\\''", $path) . "'";
    }
    file_put_contents($list, implode("\n", $lines) . "\n");
    $final = $dir . '/run-' . $id . '-final.mp4';
    $concat = [];
    $concatCode = 0;
    exec(escapeshellarg($ffmpeg) . ' -y -f concat -safe 0 -i ' . escapeshellarg($list) . ' -c copy ' . escapeshellarg($final) . ' 2>&1', $concat, $concatCode);
    if ($concatCode !== 0 || !is_file($final)) {
        $concat = [];
        $concatCode = 0;
        exec(escapeshellarg($ffmpeg) . ' -y -f concat -safe 0 -i ' . escapeshellarg($list) . ' -c:v libx264 -pix_fmt yuv420p -an ' . escapeshellarg($final) . ' 2>&1', $concat, $concatCode);
    }
    if ($concatCode !== 0 || !is_file($final)) {
        throw new RuntimeException('各场视频已完成，拼接失败');
    }
    $pdo->prepare('UPDATE scene_runs SET status="completed", final_path=?, error_text=NULL, finished_at=NOW() WHERE id=?')->execute([$final, $id]);
} catch (Throwable $e) {
    $failRun($e->getMessage());
}
