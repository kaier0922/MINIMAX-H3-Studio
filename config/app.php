<?php
declare(strict_types=1);

function load_local_env(): void
{
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;
    $paths = ['/etc/h3studio/h3studio.env', dirname(__DIR__) . '/.env'];
    foreach ($paths as $path) {
        if (!is_file($path) || !is_readable($path)) continue;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key); $value = trim($value);
            if ($key === '' || getenv($key) !== false) continue;
            if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) $value = substr($value, 1, -1);
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}
load_local_env();

function env_value(string $key, string $fallback = ''): string
{
    $value = getenv($key);
    return $value === false ? $fallback : $value;
}

function app_config(): array
{
    return [
        'env' => env_value('APP_ENV', 'production'),
        'timezone' => env_value('APP_TIMEZONE', 'Asia/Shanghai'),
        'key' => env_value('APP_KEY'),
        'db_host' => env_value('DB_HOST', '127.0.0.1'),
        'db_port' => env_value('DB_PORT', '3306'),
        'db_name' => env_value('DB_NAME', 'h3studio_demo'),
        'db_user' => env_value('DB_USER', 'h3studio_app'),
        'db_password' => env_value('DB_PASSWORD'),
        'comfy_url' => rtrim(env_value('COMFYUI_URL', 'http://127.0.0.1:8188'), '/'),
        'comfy_python' => env_value('COMFYUI_PYTHON', 'python3'),
        'comfy_browser_url' => rtrim(env_value('COMFYUI_BROWSER_URL', 'http://127.0.0.1:8188'), '/'),
        'output_dir' => rtrim(env_value('COMFYUI_OUTPUT_DIR', dirname(__DIR__) . '/storage/output'), '/'),
        'comfy_output_dir' => rtrim(env_value('COMFYUI_NATIVE_OUTPUT_DIR', dirname(__DIR__) . '/storage/comfy-output'), '/'),
        'comfy_input_dir' => env_value('COMFYUI_INPUT_DIR', dirname(__DIR__) . '/storage/comfy-input'),
        'scene_run_output_dir' => env_value('SCENE_RUN_OUTPUT_DIR', dirname(__DIR__) . '/storage/scenes'),
        'musetalk_root' => env_value('MUSETALK_ROOT', dirname(__DIR__) . '/optional/MuseTalk'),
        'musetalk_python' => env_value('MUSETALK_PYTHON', 'python3'),
        'h3sched_v2_dir' => rtrim(env_value('H3SCHED_V2_DIR', dirname(__DIR__) . '/../h3sched/v2'), '/'),
        'h3_python' => env_value('H3_PYTHON', 'python3'),
        'h3sched_unc_root' => rtrim(env_value('H3SCHED_UNC_ROOT'), '\\'),
        'comfy_timeout' => max(2, (int) env_value('COMFYUI_TIMEOUT', '12')),
        'upload_max_mb' => max(1, (int) env_value('UPLOAD_MAX_MB', '100')),
        'media_upload_max_mb' => max(64, (int) env_value('MEDIA_UPLOAD_MAX_MB', '2048')),
        'tts_api_url' => rtrim(env_value('TTS_API_URL', 'http://127.0.0.1:50000') ?: 'http://127.0.0.1:50000', '/'),
        'external_api_token' => env_value('H3_EXTERNAL_API_TOKEN'),
    ];
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = app_config();
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'], $c['db_name']);
    $pdo = new PDO($dsn, $c['db_user'], $c['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function input_json(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) {
        json_response(['error' => '请求内容必须是 JSON 对象'], 400);
    }
    return $data;
}

function require_csrf(): void
{
    $expected = $_SESSION['csrf'] ?? '';
    $given = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$expected || !$given || !hash_equals($expected, $given)) {
        json_response(['error' => 'CSRF 校验失败，请刷新页面后重试'], 419);
    }
}

function client_ip_for_rate_limit(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function login_rate_limit_state(): array
{
    $dir = dirname(__DIR__) . '/storage/login-rate';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $path = $dir . '/' . hash('sha256', client_ip_for_rate_limit()) . '.json';
    $state = ['fails' => 0, 'first' => 0, 'until' => 0];
    if (is_file($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (is_array($decoded)) {
            $state = array_merge($state, $decoded);
        }
    }
    return [$path, $state];
}

function login_rate_limit_guard(): void
{
    $window = 900;
    [, $state] = login_rate_limit_state();
    $now = time();
    if ((int) ($state['until'] ?? 0) > $now) {
        $mins = max(1, (int) ceil(((int) $state['until'] - $now) / 60));
        json_response(['error' => '登录尝试过多，请 ' . $mins . ' 分钟后再试'], 429);
    }
    $first = (int) ($state['first'] ?? 0);
    $fails = (int) ($state['fails'] ?? 0);
    if ($fails >= 8 && $first > 0 && ($first + $window) > $now) {
        login_rate_limit_lock($window);
        json_response(['error' => '登录尝试过多，请 15 分钟后再试'], 429);
    }
}

function login_rate_limit_lock(int $seconds): void
{
    [$path, $state] = login_rate_limit_state();
    $state['until'] = time() + $seconds;
    @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function login_rate_limit_failure(): void
{
    [$path, $state] = login_rate_limit_state();
    $now = time();
    if ((int) ($state['first'] ?? 0) === 0 || ($now - (int) $state['first']) > 900) {
        $state = ['fails' => 1, 'first' => $now, 'until' => 0];
    } else {
        $state['fails'] = (int) ($state['fails'] ?? 0) + 1;
    }
    if ($state['fails'] >= 8) {
        $state['until'] = $now + 900;
    }
    @file_put_contents($path, json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function login_rate_limit_success(): void
{
    [$path] = login_rate_limit_state();
    if (is_file($path)) {
        @unlink($path);
    }
}

function comfy_request(string $path, ?array $payload = null): array
{
    $c = app_config();
    $ch = curl_init($c['comfy_url'] . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => $c['comfy_timeout']];
    if ($payload !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException('ComfyUI 连接失败：' . $error);
    }
    $data = json_decode((string) $body, true);
    if ($status >= 400) {
        throw new RuntimeException('ComfyUI HTTP ' . $status . '：' . mb_substr((string) $body, 0, 1200));
    }
    return is_array($data) ? $data : ['raw' => (string) $body];
}

function replace_workflow_vars($value, array $vars)
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = replace_workflow_vars($item, $vars);
        }
    } elseif (is_string($value)) {
        // Preserve native JSON values for placeholders used as whole scalar inputs.
        // ComfyUI expects INT/ FLOAT fields as numbers, not numeric strings.
        if (array_key_exists($value, $vars) && (is_int($vars[$value]) || is_float($vars[$value]) || is_bool($vars[$value]))) {
            return $vars[$value];
        }
        $value = strtr($value, $vars);
    }
    return $value;
}

function task_topic_slug(string $topic): string
{
    $topic = strtolower($topic);
    $patterns = [
        ['/\bcctv\b|surveillance|security camera|监控|固定机位|安防/', 'cctv'],
        ['/\breunion\b|reunite|同学会|重逢/', 'reunion'],
        ['/\bcinema\b|cinematic|\bfilm\b|\bmovie\b|电影|色戒/', 'cinema'],
        ['/\bportrait\b|facial|\bface\b|人像|肖像|面部/', 'portrait'],
        ['/\bproduct\b|ecommerce|\bshop\b|商品|电商/', 'product'],
        ['/\blandscape\b|\bnature\b|风景|山水/', 'landscape'],
        ['/\bromance\b|romantic|暧昧|浪漫|恋爱/', 'romance'],
        ['/\bfashion\b|editorial|时尚|服装/', 'fashion'],
        ['/\binterview\b|采访/', 'interview'],
        ['/\bhistorical\b|\bhistory\b|历史|古代|年代/', 'historical'],
        ['/\bmilitary\b|\btraining\b|军事|训练|夜训/', 'training'],
        ['/\bcampus\b|\bschool\b|校园|学校/', 'campus'],
        ['/\bcouple\b|情侣|男女|伴侣/', 'couple'],
        ['/\bfood\b|美食|料理/', 'food'],
        ['/\bcity\b|城市|街景/', 'city'],
        ['/\bwarm\b|温柔|温暖/', 'warm'],
        ['/\bhappy\b|cheerful|开心|快乐/', 'happy'],
        ['/\bsad\b|伤心|悲伤/', 'sad'],
        ['/\bcalm\b|平静|冷静/', 'calm'],
        ['/\bangry\b|愤怒|生气/', 'angry'],
    ];
    foreach ($patterns as $entry) {
        if (preg_match($entry[0], $topic)) return $entry[1];
    }
    $ascii = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $topic));
    $words = array_values(array_filter(explode('-', trim($ascii, '-')), function ($word) {
        return $word !== '' && !in_array($word, ['a','an','the','and','or','with','for','from','video','task','create','make','generate','minimax','h3'], true);
    }));
    $slug = implode('-', array_slice($words, 0, 2));
    return substr($slug !== '' ? $slug : 'custom', 0, 18);
}

function task_code(string $topic = '', string $kind = 'video'): string
{
    $slug = task_topic_slug($topic);
    if ($kind === 'voice' && $slug !== 'voice') $slug = 'voice-' . $slug;
    $time = new DateTimeImmutable('now', new DateTimeZone(app_config()['timezone']));
    return $time->format('Ymd-His') . '-' . $slug . '-' . strtoupper(bin2hex(random_bytes(2)));
}

function add_task_event(int $taskId, string $type, string $message, ?array $details = null): void
{
    try {
        $q = db()->prepare('INSERT INTO task_events(task_id,event_type,message,details_json) VALUES(?,?,?,?)');
        $q->execute([$taskId, substr($type, 0, 32), mb_substr($message, 0, 1000), $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
    } catch (Throwable $e) {
        error_log('[H3Studio task event] ' . $e->getMessage());
    }
}

function current_admin(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    $q = db()->prepare('SELECT id, username FROM admins WHERE id = ?');
    $q->execute([(int) $_SESSION['admin_id']]);
    return $q->fetch() ?: null;
}

function gpu_telemetry(): array
{
    $nvidia = trim((string) @shell_exec('command -v nvidia-smi 2>/dev/null'));
    if ($nvidia !== '') {
        $out = @shell_exec('nvidia-smi --query-gpu=index,name,temperature.gpu,fan.speed,power.draw,power.limit,utilization.gpu,memory.used,memory.total --format=csv,noheader,nounits 2>/dev/null');
        $items = [];
        foreach (preg_split('/\r?\n/', trim((string) $out)) as $line) {
            if ($line === '') continue;
            $p = str_getcsv($line);
            if (count($p) < 9) continue;
            $items[] = ['index'=>(int)$p[0], 'name'=>trim($p[1]), 'temperature'=>trim($p[2]), 'fan'=>trim($p[3]), 'power'=>trim($p[4]), 'power_limit'=>trim($p[5]), 'utilization'=>trim($p[6]), 'memory_used'=>trim($p[7]), 'memory_total'=>trim($p[8]), 'vendor'=>'NVIDIA'];
        }
        return $items;
    }
    $amd = trim((string) @shell_exec('command -v amd-smi 2>/dev/null'));
    if ($amd !== '') {
        $out = @shell_exec('amd-smi metric --json 2>/dev/null');
        $data = json_decode((string)$out, true);
        if (is_array($data)) {
            $items=[];
            foreach ($data as $i=>$g) {
                if (!is_array($g)) continue;
                $items[]=['index'=>(int)$i,'name'=>(string)($g['gpu_process_name']??$g['product_name']??'AMD Radeon'),'temperature'=>$g['temperature']['hotspot']??$g['temperature']['edge']??null,'fan'=>$g['fan']['speed']??null,'power'=>$g['power']['socket_power']??null,'power_limit'=>$g['power']['power_limit']??null,'utilization'=>$g['utilization']['gfx']??null,'memory_used'=>$g['vram_usage']['used']??null,'memory_total'=>$g['vram_usage']['total']??null,'vendor'=>'AMD'];
            }
            if ($items) return $items;
        }
    }
    return [];
}

function video_resolution_block(array $gpus, string $resolution): ?string
{
    $resolution = strtoupper(trim($resolution));
    if (!in_array($resolution, ['720P', '1080P'], true)) {
        return null;
    }
    $largest = 0;
    foreach ($gpus as $gpu) {
        $total = (int) preg_replace('/[^0-9]/', '', (string) ($gpu['memory_total'] ?? '0'));
        if ($total > $largest) {
            $largest = $total;
        }
    }
    if ($largest > 0 && $largest <= 13000) {
        return '这张显卡约 ' . $largest . ' MiB，视频只提交 320P 或 540P。';
    }
    return null;
}

function video_requests_spoken_audio(array $data): bool
{
    $language = trim((string) ($data['language'] ?? ''));
    $policy = trim((string) ($data['audio_policy'] ?? ''));
    if ($language === '无对白' || $policy === '无对白，仅保留环境/背景声') {
        return false;
    }
    return true;
}

function gpu_compute_occupants(): array
{
    $nvidia = trim((string) @shell_exec('command -v nvidia-smi 2>/dev/null'));
    if ($nvidia === '') {
        return [];
    }
    $out = @shell_exec('nvidia-smi --query-compute-apps=pid,process_name,used_gpu_memory --format=csv,noheader,nounits 2>/dev/null');
    $items = [];
    foreach (preg_split('/\r?\n/', trim((string) $out)) as $line) {
        if ($line === '') {
            continue;
        }
        $cols = str_getcsv($line);
        if (count($cols) < 3) {
            continue;
        }
        $pid = (int) trim($cols[0]);
        $memory = (int) trim($cols[2]);
        if ($pid <= 0) {
            continue;
        }
        $cmd = trim((string) @shell_exec('ps -p ' . $pid . ' -o args= 2>/dev/null'));
        $allowed = $cmd !== '' && (strpos($cmd, 'ComfyUI') !== false || strpos($cmd, 'CosyVoice') !== false || strpos($cmd, 'h3studio_server.py') !== false);
        if ($allowed || ($cmd === '' && $memory < 800)) {
            continue;
        }
        $label = '其他 GPU 程序';
        if (preg_match('/([A-Za-z0-9_.-]+\.(?:py|sh))/', $cmd, $match)) {
            $label = $match[1];
        }
        $items[] = ['pid' => $pid, 'memory_mib' => $memory, 'label' => $label];
    }
    return $items;
}

function production_gate(): array
{
    $reasons = [];
    $queueRunning = 0;
    $queuePending = 0;
    $comfyOnline = true;
    try {
        $queue = comfy_request('/queue');
        $queueRunning = count($queue['queue_running'] ?? []);
        $queuePending = count($queue['queue_pending'] ?? []);
    } catch (Throwable $e) {
        $comfyOnline = false;
        $reasons[] = 'ComfyUI 队列读不到，先不要提交。';
    }
    if ($queueRunning + $queuePending > 0) {
        $reasons[] = 'ComfyUI 里还有 ' . ($queueRunning + $queuePending) . ' 个任务。这张卡一次只生成一条。';
    }
    $occupants = gpu_compute_occupants();
    if ($occupants) {
        $labels = [];
        foreach ($occupants as $item) {
            $labels[$item['label']] = true;
        }
        $reasons[] = '显卡正被 ' . implode('、', array_keys($labels)) . ' 占用。等它结束后再提交。';
    }
    $gpus = gpu_telemetry();
    $blocked = [];
    foreach (['720P', '1080P'] as $resolution) {
        if (video_resolution_block($gpus, $resolution) !== null) {
            $blocked[] = $resolution;
        }
    }
    return [
        'open' => count($reasons) === 0,
        'reasons' => $reasons,
        'comfy_online' => $comfyOnline,
        'queue_running' => $queueRunning,
        'queue_pending' => $queuePending,
        'blocked_resolutions' => $blocked,
        'occupants' => $occupants,
    ];
}
