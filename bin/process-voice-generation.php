<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';

$id = isset($argv[1]) ? (int)$argv[1] : 0;
if ($id < 1) exit(2);
$pdo = db();
$pdo->exec("CREATE TABLE IF NOT EXISTS voice_generations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, generation_code VARCHAR(48) NOT NULL,
  voice_profile_id BIGINT UNSIGNED NULL, voice_name VARCHAR(120) NOT NULL, text_content TEXT NOT NULL,
  language VARCHAR(40) NOT NULL DEFAULT '普通话', emotion VARCHAR(40) NOT NULL DEFAULT '自然',
  speed VARCHAR(20) NOT NULL DEFAULT '标准', status VARCHAR(20) NOT NULL DEFAULT 'queued',
  audio_path VARCHAR(500) NULL, error_text TEXT NULL, started_at DATETIME NULL, finished_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),
  UNIQUE KEY uq_voice_generation_code (generation_code), KEY ix_voice_generation_status_created (status,created_at),
  KEY ix_voice_generation_profile (voice_profile_id),
  CONSTRAINT fk_voice_generation_profile FOREIGN KEY (voice_profile_id) REFERENCES voice_profiles(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$lock = $pdo->query("SELECT GET_LOCK('h3studio-cosyvoice-generation', 1800)")->fetchColumn();
if ((int)$lock !== 1) exit(3);
$job = $pdo->prepare('SELECT g.*,v.sample_path FROM voice_generations g LEFT JOIN voice_profiles v ON v.id=g.voice_profile_id WHERE g.id=?');
$job->execute([$id]);
$row = $job->fetch();
if (!$row || $row['status'] !== 'queued') exit(0);
$tempRaw = null;
$tempWav = null;
try {
    $cfg = app_config();
    if ($cfg['tts_api_url'] === '') throw new RuntimeException('TTS_API_URL 尚未配置');
    // Drain behind ComfyUI work and release its idle model weights only after the queue is empty.
    $queueUrl = $cfg['comfy_url'] . '/queue';
    $queueContext = stream_context_create(['http'=>['timeout'=>5]]);
    $idle = false;
    for ($attempt=0; $attempt<480; $attempt++) {
        $queueBody = @file_get_contents($queueUrl, false, $queueContext);
        if ($queueBody === false) throw new RuntimeException('无法检查 ComfyUI 队列；为避免抢占视频任务，本次语音生成已停止');
        $queue = json_decode($queueBody, true) ?: [];
        if (empty($queue['queue_running']) && empty($queue['queue_pending'])) { $idle=true; break; }
        sleep(15);
    }
    if (!$idle) throw new RuntimeException('等待 ComfyUI 视频任务结束超时；本次语音生成已停止');
    $pdo->prepare('UPDATE voice_generations SET status="running",started_at=NOW() WHERE id=? AND status="queued"')->execute([$id]);
    $free = stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>'{"unload_models":true,"free_memory":true}','timeout'=>10]]);
    @file_get_contents($cfg['comfy_url'] . '/free', false, $free);
    if (!$row['sample_path']) throw new RuntimeException('音色档案或样板录音已删除');
    $voiceRoot = realpath(dirname(__DIR__) . '/storage/uploads/voices');
    $sample = $voiceRoot ? realpath($voiceRoot . '/' . basename($row['sample_path'])) : false;
    if (!$sample || strpos($sample, $voiceRoot . DIRECTORY_SEPARATOR) !== 0 || !is_file($sample)) throw new RuntimeException('样板录音文件不存在');
    $instruction = '请用' . $row['language'] . '朗读以下文本，情绪为' . $row['emotion'] . '，语速' . $row['speed'] . '。保持自然清晰，完整读出文本，不添加任何内容。';
    $outDir = dirname(__DIR__) . '/storage/uploads/voice-generations';
    if (!is_dir($outDir) && !mkdir($outDir, 0750, true)) throw new RuntimeException('生成音频目录不可用');
    $rawBase = tempnam(sys_get_temp_dir(), 'h3-voice-');
    if (!$rawBase) throw new RuntimeException('无法创建临时音频文件');
    unlink($rawBase); $tempRaw = $rawBase . '.wav';
    $tempBase = tempnam($outDir, '.voice-tmp-');
    if (!$tempBase) throw new RuntimeException('无法创建临时音频文件');
    unlink($tempBase); $tempWav = $tempBase . '.wav';
    $out = fopen($tempRaw, 'wb');
    if (!$out) throw new RuntimeException('无法创建临时音频文件');
    // Start the private local API on demand; it lazily loads and releases the model per request.
    $health = curl_init($cfg['tts_api_url'] . '/health');
    curl_setopt_array($health, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3]);
    $healthBody = curl_exec($health); $healthCode = (int)curl_getinfo($health,CURLINFO_HTTP_CODE); curl_close($health);
    if ($healthCode !== 200 || empty(json_decode((string)$healthBody,true)['ok'])) {
        $ttsUrl=parse_url($cfg['tts_api_url']);
        if (($ttsUrl['host']??'')!=='127.0.0.1' || (int)($ttsUrl['port']??0)!==50000) throw new RuntimeException('配置的 TTS 接口不可用：'.$cfg['tts_api_url']);
        $launcher=dirname(__DIR__).'/ops/start-cosyvoice.sh';$log=dirname(__DIR__).'/storage/cosyvoice.log';$lock=dirname(__DIR__).'/storage/cosyvoice.lock';
        $start='nohup flock -n '.escapeshellarg($lock).' '.escapeshellarg('/bin/sh').' '.escapeshellarg($launcher).' >>'.escapeshellarg($log).' 2>&1 </dev/null &';exec($start,$startOutput,$startStatus);
        $ready=false;
        for($i=0;$i<120;$i++){
            sleep(2);$probe=curl_init($cfg['tts_api_url'].'/health');curl_setopt_array($probe,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3]);$pb=curl_exec($probe);$pc=(int)curl_getinfo($probe,CURLINFO_HTTP_CODE);curl_close($probe);
            if($pc===200&&!empty(json_decode((string)$pb,true)['ok'])){$ready=true;break;}
        }
        if(!$ready)throw new RuntimeException('CosyVoice 本地服务启动超时；请查看 storage/cosyvoice.log');
    }
    $ch = curl_init($cfg['tts_api_url'] . '/inference_instruct2');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => false, CURLOPT_FILE => $out,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 7200,
        CURLOPT_POSTFIELDS => [
            'tts_text' => $row['text_content'],
            'instruct_text' => $instruction,
            'prompt_wav' => new CURLFile($sample, mime_content_type($sample) ?: 'audio/wav', basename($sample)),
        ],
    ]);
    $ok = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $curlError = curl_error($ch); curl_close($ch); fclose($out);
    if ($ok === false || $http < 200 || $http >= 300) {
        $detail = $curlError ?: (is_file($tempRaw) ? trim((string)file_get_contents($tempRaw, false, null, 0, 2000)) : '');
        throw new RuntimeException('CosyVoice 生成请求失败（HTTP ' . $http . '）：' . ($detail ?: '请确认模型服务和显存状态'));
    }
    if (!is_file($tempRaw) || filesize($tempRaw) < 1044 || file_get_contents($tempRaw, false, null, 0, 4) !== 'RIFF') throw new RuntimeException('模型返回的音频为空或不是有效 WAV');
    $ffmpeg = '/usr/bin/ffmpeg';
    $cmd = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -y -i ' . escapeshellarg($tempRaw) . ' -ac 1 -c:a pcm_s16le ' . escapeshellarg($tempWav) . ' 2>&1';
    exec($cmd, $ffout, $ffstatus);
    if ($ffstatus !== 0 || !is_file($tempWav) || filesize($tempWav) < 1000) throw new RuntimeException('音频封装 WAV 失败：' . substr(implode("\n", $ffout), 0, 1000));
    $filename = $row['generation_code'] . '.wav';
    if (!rename($tempWav, $outDir . '/' . $filename)) throw new RuntimeException('无法保存生成音频');
    $pdo->prepare('UPDATE voice_generations SET status="completed",audio_path=?,finished_at=NOW(),error_text=NULL WHERE id=?')->execute([$filename, $id]);
} catch (Throwable $e) {
    $message = mb_substr($e->getMessage(), 0, 4000);
    $pdo->prepare('UPDATE voice_generations SET status="failed",error_text=?,finished_at=NOW() WHERE id=?')->execute([$message, $id]);
    error_log('[H3Studio voice generation ' . $id . '] ' . $message);
} finally {
    if ($tempRaw && is_file($tempRaw)) unlink($tempRaw);
    if ($tempWav && is_file($tempWav)) unlink($tempWav);
}
