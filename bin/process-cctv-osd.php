<?php
declare(strict_types=1);

require dirname(__DIR__) . '/config/app.php';

$taskId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($taskId < 1) {
    fwrite(STDERR, "Usage: php process-cctv-osd.php TASK_ID\n");
    exit(2);
}

$storage = dirname(__DIR__) . '/storage';
$lockDir = $storage . '/osd-locks';
if (!is_dir($lockDir) && !mkdir($lockDir, 0770, true) && !is_dir($lockDir)) {
    fwrite(STDERR, "Cannot create OSD lock directory\n");
    exit(1);
}
$lock = fopen($lockDir . '/' . $taskId . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$pdo = db();
$q = $pdo->prepare('SELECT id,task_code,prompt_id,status,error_text,settings_json,result_json FROM tasks WHERE id=? LIMIT 1');
$q->execute([$taskId]);
$task = $q->fetch();
if (!$task) exit(0);
$settings = json_decode((string)$task['settings_json'], true);
$osd = is_array($settings) ? ($settings['osd'] ?? []) : [];
if (empty($osd['enabled']) || in_array($osd['status'] ?? '', ['completed','failed'], true)) exit(0);

$writeState = static function (string $status, ?string $error = null) use (&$settings, $pdo, $taskId): void {
    $settings['osd']['status'] = $status;
    $settings['osd']['error'] = $error;
    $pdo->prepare('UPDATE tasks SET settings_json=? WHERE id=?')->execute([
        json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $taskId,
    ]);
};
$writeState('processing');
$waitUntil = time() + 43200;
while (true) {
    $q->execute([$taskId]);
    $task = $q->fetch();
    if (!$task || in_array($task['status'], ['failed','cancelled'], true)) {
        $writeState('failed', $task && $task['status'] === 'cancelled' ? '生成任务已取消' : '生成任务失败');
        exit(1);
    }
    $result = json_decode((string)$task['result_json'], true);
    if ($task['status'] === 'completed' && is_array($result) && !empty($result['outputs'])) break;
    if (time() >= $waitUntil) {
        $writeState('failed', '等待视频生成超过 12 小时，OSD 后期处理已停止');
        exit(1);
    }
    // The existing authenticated task-list poll updates completion and result_json.
    // Waiting on the shared task row keeps this worker independent of ComfyUI's bind address.
    sleep(5);
}
$tempDir = sys_get_temp_dir() . '/h3-osd-' . $taskId;
if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
    $writeState('failed', '无法创建临时目录');
    exit(1);
}

try {
    $root = realpath(app_config()['output_dir']);
    if (!$root) throw new RuntimeException('ComfyUI 输出目录不可访问');
    $result = json_decode((string)$task['result_json'], true);
    if (!is_array($result) || empty($result['outputs'])) throw new RuntimeException('任务没有可处理的生成结果');

    $source = null;
    $artifactRef = null;
    foreach ($result['outputs'] as $outputKey => &$output) {
        foreach (['videos','gifs','images'] as $bucket) {
            foreach (($output[$bucket] ?? []) as $index => $file) {
                if (empty($file['filename'])) continue;
                $filename = (string)($file['source_filename'] ?? $file['filename']);
                $sourceSubfolder = array_key_exists('source_filename', $file) ? (string)($file['source_subfolder'] ?? '') : (string)($file['subfolder'] ?? '');
                $subfolder = trim($sourceSubfolder, '/');
                if ($filename !== basename($filename) || strpos($subfolder, '..') !== false || strpos($subfolder, '\\') !== false || strpos($subfolder, ':') !== false || ($file['type'] ?? 'output') !== 'output') continue;
                $candidate = $root . DIRECTORY_SEPARATOR . ($subfolder !== '' ? $subfolder . DIRECTORY_SEPARATOR : '') . $filename;
                $real = realpath($candidate);
                if (!$real || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real) || !is_readable($real)) continue;
                if (strtolower(pathinfo($real, PATHINFO_EXTENSION)) !== 'mp4') continue;
                $source = $real;
                $artifactRef = [$outputKey, $bucket, $index, $filename, $subfolder];
                break 3;
            }
        }
    }
    unset($output);
    if (!$source || !$artifactRef) throw new RuntimeException('没有找到可叠加 OSD 的 MP4 文件');

    $directory = $root . DIRECTORY_SEPARATOR . 'h3studio-osd';
    if (!is_dir($directory) || !is_writable($directory)) throw new RuntimeException('OSD 输出目录不可写：请创建 outputs/h3studio-osd 并授权 PHP 服务写入');
    $realDirectory = realpath($directory);
    if (!$realDirectory || strpos($realDirectory, $root . DIRECTORY_SEPARATOR) !== 0) throw new RuntimeException('OSD 输出目录路径不安全');
    $directory = $realDirectory;
    $stem = pathinfo($source, PATHINFO_FILENAME);
    $suffix = gmdate('Ymd_His') . '_' . bin2hex(random_bytes(2));
    $destination = $directory . DIRECTORY_SEPARATOR . $stem . '_osd_' . $suffix . '.mp4';

    $cfgFont = trim((string)env_value('OSD_FONT_FILE', ''));
    $fontCandidates = array_filter([$cfgFont,
        '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        '/usr/share/fonts/truetype/noto/NotoSansCJK-Regular.ttc',
        '/usr/share/fonts/truetype/arphic/uming.ttc',
    ]);
    $font = '';
    foreach ($fontCandidates as $candidate) if (is_file($candidate) && is_readable($candidate)) { $font = $candidate; break; }
    if ($font === '') throw new RuntimeException('系统缺少可用的中文字体；请安装 fonts-noto-cjk 或配置 OSD_FONT_FILE');

    $clockEpoch = filter_var($osd['date_time_epoch'] ?? null, FILTER_VALIDATE_INT);
    if ($clockEpoch === false || $clockEpoch === null) {
        $legacy = preg_match('/(?:公元)?(\d{1,4})年(\d{1,2})月(\d{1,2})日\s*(子|丑|寅|卯|辰|巳|午|未|申|酉|戌|亥)时?/', (string)($osd['date_time'] ?? ''), $m);
        if ($legacy) {
            $hour = ['子'=>23,'丑'=>1,'寅'=>3,'卯'=>5,'辰'=>7,'巳'=>9,'午'=>11,'未'=>13,'申'=>15,'酉'=>17,'戌'=>19,'亥'=>21][$m[4]];
            $date = sprintf('%04d-%02d-%02d %02d:00:00', (int)$m[1], (int)$m[2], (int)$m[3], $hour);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new DateTimeZone('UTC'));
            if ($parsed) $clockEpoch = $parsed->getTimestamp();
        }
    }
    if ($clockEpoch === false || $clockEpoch === null) throw new RuntimeException('OSD 日期时间缺少有效的分钟起始值');
    $era = (string)($osd['era'] ?? 'ce');
    $year = max(1, (int)($osd['year'] ?? 0));
    $clockFormat = '%{pts:gmtime:' . $clockEpoch . ':%m月%d日 %H\\:%M\\:%S}';
    if ($era === 'custom') $clockText = (string)($osd['custom_label'] ?? '') . ' %{pts:gmtime:' . $clockEpoch . ':%H\\:%M\\:%S}';
    elseif ($era === 'bce') $clockText = '公元前' . $year . '年' . $clockFormat;
    elseif ($era === 'prehistoric') $clockText = '史前' . $year . '年' . $clockFormat;
    else $clockText = '%{pts:gmtime:' . $clockEpoch . ':公元%-Y年%m月%d日 %H\\:%M\\:%S}';
    if (file_put_contents($tempDir . '/top.txt', $clockText) === false) throw new RuntimeException('无法写入动态 OSD 日期时间');
    $labels = ['camera' => 'bottom-left.txt', 'advertisement' => 'bottom-right.txt'];
    foreach ($labels as $key => $file) {
        $value = preg_replace('/[\r\n\t]+/u', ' ', trim((string)($osd[$key] ?? '')));
        if ($value === '') throw new RuntimeException('OSD 字段不能为空：' . $key);
        if (file_put_contents($tempDir . '/' . $file, $value) === false) throw new RuntimeException('无法写入 OSD 字幕文件');
    }

    $fontArg = str_replace("'", "'\\\\\\''", $font);
    $fileArg = static function (string $path): string { return str_replace("'", "'\\\\\\''", $path); };
    $filters = [];
    $draw = static function (string $file, string $x, string $y) use ($fontArg, $fileArg): string {
        return "drawtext=fontfile='" . $fontArg . "':textfile='" . $fileArg($file) . "':fontcolor=white:fontsize=min(h*0.034\\,22):borderw=1:bordercolor=black@0.85:box=1:boxcolor=black@0.48:boxborderw=10:x=" . $x . ":y=" . $y;
    };
    $filters[] = $draw($tempDir . '/top.txt', '20', '18');
    $filters[] = $draw($tempDir . '/bottom-left.txt', '20', 'h-th-20');
    $filters[] = $draw($tempDir . '/bottom-right.txt', 'w-tw-20', 'h-th-20');
    $filterArg = implode(',', $filters);
    $ffmpeg = '/usr/bin/ffmpeg';
    $cmd = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -y -i ' . escapeshellarg($source)
        . ' -map 0:v:0 -map "0:a?" -vf ' . escapeshellarg($filterArg)
        . ' -c:v libx264 -preset veryfast -crf 18 -pix_fmt yuv420p -c:a copy -movflags +faststart '
        . escapeshellarg($destination) . ' 2>&1';
    exec($cmd, $outputLines, $exitCode);
    if ($exitCode !== 0 || !is_file($destination) || filesize($destination) < 1024) {
        @unlink($destination);
        throw new RuntimeException('FFmpeg OSD 合成失败：' . mb_substr(implode("\n", $outputLines), 0, 1800));
    }

    [$outputKey, $bucket, $index, $sourceFilename, $sourceSubfolder] = $artifactRef;
    $result['outputs'][$outputKey][$bucket][$index]['source_filename'] = $sourceFilename;
    $result['outputs'][$outputKey][$bucket][$index]['source_subfolder'] = $sourceSubfolder;
    $result['outputs'][$outputKey][$bucket][$index]['filename'] = basename($destination);
    $result['outputs'][$outputKey][$bucket][$index]['subfolder'] = 'h3studio-osd';
    $settings['osd']['status'] = 'completed';
    $settings['osd']['error'] = null;
    $pdo->prepare('UPDATE tasks SET result_json=?,settings_json=? WHERE id=?')->execute([
        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $taskId,
    ]);
    $pdo->prepare('INSERT INTO task_events(task_id,event_type,message,details_json) VALUES(?,?,?,?)')->execute([
        $taskId, 'postprocess', 'CCTV OSD 后期叠加完成', json_encode(['file'=>basename($destination)], JSON_UNESCAPED_UNICODE),
    ]);
    fwrite(STDOUT, "OSD complete: " . basename($destination) . "\n");
} catch (Throwable $e) {
    $writeState('failed', mb_substr($e->getMessage(), 0, 1800));
    $pdo->prepare('INSERT INTO task_events(task_id,event_type,message,details_json) VALUES(?,?,?,?)')->execute([
        $taskId, 'postprocess_failed', 'CCTV OSD 后期处理失败', json_encode(['error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} finally {
    foreach (glob($tempDir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($tempDir);
}
