<?php
// 8808 platform page: 夜间生产队列 (v2). Paste or upload the JSON an outside AI produced, check it (pre-render lint),
// then enqueue. Files are passed to the separately configured H3 scheduler.
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
header('Cache-Control: no-store');
session_name('h3studio');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
if (!current_admin()) { header('Location: index.php'); exit; }
if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
define('V2_BASE', app_config()['h3sched_v2_dir']);
define('V2_PY', app_config()['h3_python']);
$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

function v2_check(string $text): array {
    $p = proc_open([V2_PY, V2_BASE . '/lint_cli.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, V2_BASE);
    if (!is_resource($p)) return ['ok' => false, 'parse_error' => '无法启动检查程序', 'jobs' => []];
    fwrite($pipes[0], $text); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]); proc_close($p);
    $r = json_decode((string)$out, true);
    return is_array($r) ? $r : ['ok' => false, 'parse_error' => '检查程序出错：' . mb_substr((string)$err, -300), 'jobs' => []];
}
function v2_list(string $dir): array {
    $r = [];
    foreach (glob(V2_BASE . '/queue/' . $dir . '/*.json') ?: [] as $f) { $j = json_decode((string)file_get_contents($f), true); if (is_array($j)) { $j['_mtime'] = filemtime($f); $r[] = $j; } }
    usort($r, static fn($a, $b) => $b['_mtime'] <=> $a['_mtime']);
    return $r;
}


function v2_snapshot(): array {
    $p = proc_open([V2_PY, V2_BASE . '/progress_cli.py'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, V2_BASE);
    if (!is_resource($p)) return [];
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[2]); proc_close($p);
    $r = json_decode((string)$out, true);
    return is_array($r) ? $r : [];
}
function v2_unc(string $p): string { $root = app_config()['h3sched_unc_root']; if ($root === '' || $p === '') return ''; $base = rtrim(V2_BASE, '/'); return rtrim($root, '\\') . '\\' . str_replace('/', '\\', ltrim(substr($p, strlen($base)), '/')); }
function v2_fmt(?float $s): string { if ($s === null) return ''; $s = (int)$s; return $s >= 60 ? intdiv($s, 60) . '分' . sprintf('%02d', $s % 60) . '秒' : $s . '秒'; }
function v2_bar(string $label, array $st, string $cls, string $e_): string {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $state = $st['state'] ?? 'waiting'; $pct = (float)($st['pct'] ?? 0);
    $txt = ['done' => '✓ 完成', 'rendering' => '渲染中', 'queued' => '排队中', 'joining' => '拼接/调音量中', 'waiting' => '等待', 'retrying' => '重试中'][$state] ?? $state;
    $extra = '';
    if ($state === 'done' && isset($st['elapsed_s'])) $extra = '用时 ' . v2_fmt((float)$st['elapsed_s']);
    elseif (in_array($state, ['rendering', 'joining'], true)) $extra = '已 ' . v2_fmt((float)($st['elapsed_s'] ?? 0)) . (isset($st['exp_s']) ? ' / 约 ' . v2_fmt((float)$st['exp_s']) : '');
    $over = !empty($st['overtime']) ? ' over' : '';
    $active = in_array($state, ['rendering', 'joining'], true) ? ' active' : '';
    return '<div class="pb-row"><span class="pb-label">' . $e($label) . '</span><div class="pb-track"><div class="pb-fill ' . $cls . $active . $over . ($state === 'done' ? ' fin' : '') . '" style="width:' . ($state === 'done' ? 100 : round($pct, 1)) . '%"></div></div>'
         . '<span class="pb-pct">' . ($state === 'done' ? '100' : (int)round($pct)) . '%</span><span class="pb-txt">' . $e($txt) . ($extra ? ' · ' . $e($extra) : '') . '</span></div>';
}
function v2_qc_badge(array $q): string {
    $s = $q['state'] ?? 'waiting'; $v = $q['verdict'] ?? null;
    if ($s === 'done' && $v === 'OK') return '<span class="pill pass">QC 通过 → OK 目录</span>';
    if ($s === 'done' && $v === 'BUG') return '<span class="pill fail">QC 不合格 → BUG 目录</span>';
    if ($s === 'done') return '<span class="pill warnp">QC 已检查（待分拣）</span>';
    if ($s === 'running') return '<span class="pill qcrun">QC 本地模型检查中（CPU）</span>';
    if ($s === 'pending') return '<span class="pill qcwait">QC 排队等待检查</span>';
    return '<span class="pill qcwait">QC 未开始</span>';
}
function v2_live_html(): string {
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $s = v2_snapshot(); $h = '';
    if (!$s) return '<div class="notice bad">读取进度失败（progress_cli.py）。</div>';
    $c = $s['counts'] ?? [];
    $qn = count(glob(V2_BASE . '/queue/qc/*.json') ?: []); $inboxN = count(glob(V2_BASE . '/queue/inbox/*.json') ?: []);
    $h .= '<p class="v2-sum">收件箱待校验 ' . $inboxN . ' · 待跑 ' . (int)($c['pending'] ?? 0) . ' · 正在跑 ' . (int)($c['running'] ?? 0) . ' · 等待 QC ' . $qn
        . ' · 今晚 OK ' . (int)($c['ok'] ?? 0) . ' / BUG ' . (int)($c['bug'] ?? 0)
        . ' · 夜间程序：' . (!empty($s['runner_alive']) ? '<b class="okc">运行中</b>' : '<span class="muted">未运行（23:00 洛杉矶时间自动开跑）</span>')
        . ' <span class="muted">· 刷新于 ' . gmdate('H:i:s', (int)$s['now']) . ' UTC，每 10 秒自动更新</span></p>';
    $h .= '<h3>正在跑</h3>';
    if (empty($s['running'])) $h .= '<p class="muted">（现在没有任务在跑）</p>';
    foreach (($s['running'] ?? []) as $r) {
        $g = $r['stages'] ?? [];
        $h .= '<div class="job run"><div class="run-hd"><b>' . $e($r['id']) . '</b> ' . $e($r['title'] ?? '')
            . ($r['status'] === 'stalled' ? ' <span class="pill fail">已停滞（夜间程序没在运行）</span>' : '')
            . (!empty($r['elapsed_total_s']) ? ' <span class="muted">已用时 ' . $e(v2_fmt((float)$r['elapsed_total_s'])) . '</span>' : '') . '</div>'
            . v2_bar('上半节', $g['seg1'] ?? [], 'c1', '') . v2_bar('下半节', $g['seg2'] ?? [], 'c2', '') . v2_bar('成片', $g['final'] ?? [], 'c3', '')
            . '<div class="pb-qc">' . v2_qc_badge($g['qc'] ?? []) . '</div></div>';
    }
    $h .= '<h3>待跑（数字小先跑）</h3><table><tr><th>任务</th><th>优先级</th><th>预检提示</th></tr>';
    foreach (($s['pending'] ?? []) as $j) {
        $h .= '<tr><td>' . $e($j['id']) . ' ' . $e($j['title']) . '</td><td>' . $e($j['priority']) . '</td><td>';
        foreach (($j['lint'] ?? []) as $m) $h .= '<div class="warn">' . $e($m) . '</div>';
        $h .= '</td></tr>';
    }
    if (empty($s['pending'])) $h .= '<tr><td colspan="3">（空）</td></tr>';
    $h .= '</table><h3>最近完成（本地模型自动检查后分拣）</h3><table><tr><th>任务</th><th>结果</th><th>说明</th><th>成片位置</th></tr>';
    foreach (array_slice($s['recent'] ?? [], 0, 20) as $r) {
        $v = $r['verdict'] ?? null; $f = (string)($r['final'] ?? '');
        $pill = $v === 'OK' ? '<span class="pill pass">OK ' . $e($r['score'] ?? '') . '</span>' : ($v === 'BUG' ? '<span class="pill fail">BUG ' . $e($r['score'] ?? '') . '</span>' : '<span class="pill warnp">待分拣</span>');
        $why = $r['reason_zh'] ?? implode('、', (array)($r['reasons'] ?? []));
        $h .= '<tr><td>' . $e($r['id']) . ' ' . $e($r['title'] ?? '') . '</td><td>' . $pill . '</td><td><small>' . $e($why) . '</small></td><td><code>' . $e(v2_unc($f)) . '</code></td></tr>';
    }
    if (empty($s['recent'])) $h .= '<tr><td colspan="4">（空）</td></tr>';
    return $h . '</table>';
}

if (($_GET['partial'] ?? '') === 'live') { header('Content-Type: text/html; charset=utf-8'); echo v2_live_html(); exit; }

$text = ''; $check = null; $msg = ''; $msgClass = 'notice';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(419); exit('CSRF 校验失败，请刷新页面'); }
    $text = (string)($_POST['payload'] ?? '');
    if (!empty($_FILES['upload']['tmp_name']) && is_uploaded_file($_FILES['upload']['tmp_name'])) {
        if ($_FILES['upload']['size'] > 1024 * 1024) { $msg = '文件太大（上限 1 MB）'; }
        else { $text = (string)file_get_contents($_FILES['upload']['tmp_name']); }
    }
    if (strlen($text) > 1024 * 1024) { $text = ''; $msg = '内容太长（上限 1 MB）'; }
    if ($text !== '') {
        $check = v2_check($text);
        if (($_POST['do'] ?? '') === 'enqueue') {
            if (!empty($check['ok'])) {
                $jobs = array_map(static fn($j) => $j['job'], $check['jobs']);
                foreach ($jobs as &$j) { $j['submitted_by'] = (string)(current_admin()['username'] ?? 'admin'); $j['source_format'] = $j['source_format'] ?? 'v2queue_page'; }
                unset($j);
                $name = gmdate('Ymd\THis\Z') . '_' . bin2hex(random_bytes(3)) . '.json';
                $tmp = V2_BASE . '/queue/inbox/.' . $name . '.tmp';
                if (file_put_contents($tmp, json_encode(['jobs' => $jobs], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) !== false && rename($tmp, V2_BASE . '/queue/inbox/' . $name)) {
                    $msg = '已加入队列 ' . count($jobs) . ' 条：' . implode('、', array_map(static fn($j) => $j['id'] . ' ' . $j['title'], $jobs)) . '。今晚 23:00（洛杉矶时间）自动开跑。';
                    $msgClass = 'notice ok'; $text = ''; $check = null;
                } else { $msg = '写入队列失败（inbox 权限？）'; $msgClass = 'notice bad'; }
            } else { $msg = '还有错误，未加入队列。请先修改。'; $msgClass = 'notice bad'; }
        }
    } elseif ($msg === '') { $msg = '请粘贴 JSON 或上传文件'; }
}
$failed = array_slice(v2_list('failed'), 0, 10);
$rejected = array_slice(array_reverse(glob(V2_BASE . '/queue/rejected/*.why.txt') ?: []), 0, 8);
?><!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>夜间生产队列 · 8808</title><link rel="stylesheet" href="assets/app.css?v=17">
<style>body{padding:24px;background:#101719;color:#edf4ef}main{max-width:1100px;margin:0 auto}textarea{width:100%;min-height:260px;font:12px/1.5 monospace}
.notice{padding:10px 14px;border:1px solid #354a42;border-radius:8px;margin:10px 0}.ok{border-color:#2e7d32}.bad{border-color:#c62828}
.job{border:1px solid #30413d;border-radius:10px;padding:10px 14px;margin:8px 0;background:#151f20}.err{color:#ff8a80}.warn{color:#ffcc80}
details pre{white-space:pre-wrap;font-size:12px;color:#b5c7bf}table{border-collapse:collapse;width:100%;font-size:13px}td,th{border-bottom:1px solid #30413d;padding:5px;text-align:left;vertical-align:top}
.v2-head{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:12px}.v2-head h1{margin:4px 0}.v2-nav{display:flex;gap:8px;flex-wrap:wrap}
.pill{padding:1px 8px;border-radius:6px;font-size:12px}.pass{background:#2e7d32}.warnp{background:#ef6c00}.fail{background:#c62828}.pb-row{display:grid;grid-template-columns:64px 1fr 44px minmax(190px,auto);gap:10px;align-items:center;margin:7px 0}.pb-label{font-weight:600}
.pb-track{height:16px;border-radius:8px;background:#0c1314;border:1px solid #30413d;overflow:hidden}.pb-fill{height:100%;border-radius:8px;transition:width .8s ease}
.pb-fill.c1{background:#2979ff}.pb-fill.c2{background:#8e5cf7}.pb-fill.c3{background:#2e9e5b}.pb-fill.fin{filter:brightness(1.1)}.pb-fill.over{background:#ef6c00}
.pb-fill.active{background-image:linear-gradient(45deg,rgba(255,255,255,.18) 25%,transparent 25%,transparent 50%,rgba(255,255,255,.18) 50%,rgba(255,255,255,.18) 75%,transparent 75%);background-size:24px 24px;animation:pbs 1s linear infinite}
@keyframes pbs{from{background-position:0 0}to{background-position:24px 0}}.pb-pct{text-align:right;font-variant-numeric:tabular-nums}.pb-txt{font-size:12px;color:#b5c7bf}
.job.run{padding:12px 16px}.run-hd{margin-bottom:4px}.pb-qc{margin-top:8px}.muted{color:#8aa097;font-size:12px}.okc{color:#66d19e}.v2-sum{line-height:1.8}
.pill.qcrun{background:#1565c0}.pill.qcwait{background:#4e5d58}@media(max-width:700px){.pb-row{grid-template-columns:56px 1fr 40px}.pb-txt{grid-column:1/-1}}
</style></head>
<body><main>
<header class="v2-head">
  <div><p class="eyebrow">H3 STUDIO / 自动生产 v2</p><h1>夜间生产队列（v2）</h1></div>
  <nav class="v2-nav"><a class="button subtle" href="index.php">◈ 返回工作台</a><a class="button subtle" href="downloads.php">⇩ 成片下载</a><a class="button primary" href="v2queue.php">⟳ 自动生产 v2</a></nav>
</header>
<p>生产规则与格式说明由调度器配置维护。请先配置可用的 H3 scheduler 目录及检查程序。</p>
<?php if ($msg): ?><div class="<?= $e($msgClass) ?>"><?= $e($msg) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= $e($_SESSION['csrf']) ?>">
<p>粘贴外部 AI 给出的 JSON（可以带 ```json 代码块、可以是单条或多条）：</p>
<textarea name="payload" placeholder='{"title": "...", "characters": [...], "segments": [{...}, {...}]}'><?= $e($text) ?></textarea>
<p>或上传文件（.json / .txt）：<input type="file" name="upload" accept=".json,.txt,application/json,text/plain"></p>
<button class="button" name="do" value="check">① 检查</button>
<?php if ($check && !empty($check['ok'])): ?><button class="button primary" name="do" value="enqueue">② 确认加入今晚队列</button><?php endif; ?>
</form>
<?php if ($check): ?>
  <h2>检查结果</h2>
  <?php if (!empty($check['parse_error'])): ?><div class="notice bad">无法读取 JSON：<?= $e($check['parse_error']) ?></div><?php endif; ?>
  <?php foreach (($check['jobs'] ?? []) as $j): ?>
    <div class="job"><b><?= $e($j['id']) ?></b> <?= $e($j['title']) ?>
      <?= empty($j['errors']) ? '<span class="pill pass">可以入队</span>' : '<span class="pill fail">有错误</span>' ?>
      <?php foreach ($j['errors'] as $m): ?><div class="err">✗ <?= $e($m) ?></div><?php endforeach; ?>
      <?php foreach ($j['warnings'] as $m): ?><div class="warn">⚠ <?= $e($m) ?></div><?php endforeach; ?>
      <?php foreach (($j['prompts'] ?? []) as $i => $p): ?><details><summary>第 <?= $i + 1 ?> 段最终提示词（<?= count(preg_split('/\s+/', $p)) ?> 词）</summary><pre><?= $e($p) ?></pre></details><?php endforeach; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<h2>队列状态</h2>
<div id="v2live"><?= v2_live_html() ?></div>
<script>
(function(){var box=document.getElementById('v2live');function tick(){if(document.hidden)return;fetch('v2queue.php?partial=live',{credentials:'same-origin',cache:'no-store'}).then(function(r){if(r.redirected||!r.ok)return null;return r.text();}).then(function(t){if(t)box.innerHTML=t;}).catch(function(){});}setInterval(tick,10000);document.addEventListener('visibilitychange',tick);})();
</script>
<?php if ($failed): ?><h3>渲染失败</h3><ul><?php foreach ($failed as $j): ?><li><?= $e($j['id']) ?> <?= $e($j['title']) ?>：<?= $e($j['error'] ?? '') ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php if ($rejected): ?><h3>被拒收的文件</h3><ul><?php foreach ($rejected as $f): ?><li><?= $e(basename($f, '.why.txt')) ?>：<?= $e((string)file_get_contents($f)) ?></li><?php endforeach; ?></ul><?php endif; ?>
</main></body></html>
