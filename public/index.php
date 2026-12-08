<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
header('Cache-Control: no-store');
?><!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#101719"><title>H3 Studio · AI 影像工作台</title>
  <link rel="stylesheet" href="assets/app.css?v=22">
  <link rel="stylesheet" href="assets/copy-controls.css?v=1">
</head>
<body>
  <div id="toast" class="toast" role="status"></div>
  <noscript><p style="margin:2rem;color:#e2ebe6;text-align:center">请启用 JavaScript 后再登录 H3 Studio。</p></noscript>
  <section id="login" class="login-screen">
    <div class="login-art"><div class="login-mark">H3<span>STUDIO</span></div><div class="login-copy"><p class="eyebrow">LOCAL AI FILMMAKING</p><h1>把灵感，<br>变成镜头。</h1><p>一个安静、清晰、可控的本地 AI 视频工作台。</p><div class="login-reel"><span>01</span><i></i><span>CREATE · REFINE · EXPORT</span></div></div></div>
    <form id="loginForm" class="login-card"><p class="eyebrow">管理员入口</p><h2>欢迎回来</h2><p class="muted">登录后管理本地工作流与生成任务。</p><label>用户名<input name="username" autocomplete="username" required placeholder="输入管理员用户名"></label><label>密码<input name="password" type="password" autocomplete="current-password" required placeholder="输入密码"></label><button class="button primary wide" type="submit">进入工作台 <span>↗</span></button><p class="login-foot">仅限管理员使用 · 不开放注册</p></form>
  </section>

  <div id="app" class="shell hidden">
    <aside class="sidebar">
      <a class="brand" href="#workspace"><span class="brand-symbol">H3</span><span><b>STUDIO</b><small>LOCAL AI WORKFLOW</small></span></a>
      <div class="side-label">制作空间</div>
      <nav id="nav">
        <button class="nav-item active" data-page="workspace"><span class="nav-glyph">◈</span> 工作台 <kbd>01</kbd></button>
        <button class="nav-item" data-page="prompt-workshop"><span class="nav-glyph">✎</span> 提示词工坊 <kbd>01b</kbd></button>
        <button class="nav-item" data-page="scenes"><span class="nav-glyph">▣</span> 穿场景 <kbd>02</kbd></button>
        <button class="nav-item" data-page="workflows"><span class="nav-glyph">▤</span> 工作流模板 <kbd>02</kbd></button>
        <button class="nav-item" data-page="tasks"><span class="nav-glyph">◷</span> 任务档案 <kbd>03</kbd></button>
        <a class="nav-item" href="downloads.php"><span class="nav-glyph">⇩</span> 视频成果</a>
        <a class="nav-item" href="v2queue.php"><span class="nav-glyph">⟳</span> 自动生产 v2</a>
        <button class="nav-item" data-page="voices"><span class="nav-glyph">♫</span> 音色档案 <kbd>04</kbd></button>
        <button class="nav-item" data-page="media"><span class="nav-glyph">▧</span> 素材库</button>
        <button class="nav-item" data-page="settings"><span class="nav-glyph">⚙</span> 系统与硬件 <kbd>05</kbd></button>
      </nav>
      <div class="sidebar-spacer"></div>
      <div class="local-note"><span class="pulse"></span><div><b>本地推理环境</b><small>由 ComfyUI 提供算力</small></div></div>
      <button id="logout" class="logout"><span>↗</span> 退出管理员</button>
      <div class="side-version">H3 STUDIO <span>0.1.0</span></div>
    </aside>

    <main class="main">
      <header class="topbar"><div class="breadcrumbs"><span>H3 STUDIO</span><i>/</i><b id="crumb">工作台</b></div><div class="top-actions"><span id="comfyBadge" class="service-badge"><i></i>ComfyUI 检查中</span><button id="refresh" class="icon-button" aria-label="刷新状态" title="刷新">↻</button><div class="avatar">H</div></div></header>
      <div class="page-content">
        <section id="page-workspace" class="page active">
          <div class="page-heading"><div><p class="eyebrow">CREATE / CONTROL / REVIEW</p><h1>创作工作台<span class="heading-dot">.</span></h1><p class="subheading">从提示词到成片，所有关键步骤都在这里掌控。</p></div><div class="date-stamp"><span class="date-dot"></span>本地制作环境</div></div>
          <div class="status-strip">
            <div class="status-main"><span class="status-icon">◉</span><div><small>COMFYUI 服务</small><b id="serviceText">检测中</b></div></div>
            <div class="status-divider"></div><div class="stat-mini"><small>排队 / 运行</small><b id="runningCount">—</b></div><div class="stat-mini"><small>累计任务</small><b id="totalCount">—</b></div>
          </div>
          <div class="workspace-grid">
            <section class="panel composer">
              <div class="panel-heading"><div><span class="step-number">01</span><div><h2>新建生成任务</h2><p>先选生成类型和工作流，再设置提示词</p></div></div><span id="panelTaskLabel" class="panel-kicker">VIDEO STUDIO</span></div>
              <label class="field task-type-field">生成类型<select id="taskType"><option value="video">视频 · MiniMax H3</option><option value="text_to_image">文生图 · Z-Image Turbo</option><option value="image_to_image">图生图 · Z-Image Turbo</option></select></label>
              <div class="field-row creative-preset-row video-only-control"><label class="field grow">创作模板（提示词预设）<select id="creativePreset"><option value="">选择场景与导演预设</option><option value="visual_story">纯画面叙事</option><option value="image_to_video">图片转视频</option><option value="mandarin_dialogue">普通话对白</option><option value="mc_siblings">MC 兄妹连续剧情</option><option value="two_character">双人情节短片</option><option value="face_refine">远景人物增强 · 需 FaceRefine 工作流</option><option value="cinematic_drama">电影叙事 · 原创年代剧情</option><option value="ancient_cctv">古代 CCTV · 固定机位</option></select></label><button id="applyCreativePreset" class="button subtle small">套用预设</button></div>
              <p id="creativePresetNote" class="preset-note video-only-control">创作预设只填入提示词与导演参数；下方仍需选择已导入的 ComfyUI API 工作流才能提交任务。</p>
              <section id="cctvOsdFields" class="cctv-osd-fields hidden video-only-control" aria-label="古代 CCTV 后期 OSD 设置">
                <div class="cctv-osd-heading"><b>成片后叠加 OSD</b><small>这些中文由后期合成，不会交给 H3 绘制</small></div>
                <div class="settings-grid">
                  <label class="field osd-label-field">左上角 · 年代显示文字<input id="osdCustomLabel" type="text" maxlength="40" placeholder="史前250万年·恐龙时代" required></label>
                  <label class="field osd-time-field">时<input id="osdHour" type="number" min="0" max="23" value="12" required></label>
                  <label class="field osd-time-field">分<input id="osdMinute" type="number" min="0" max="59" value="0" required></label>
                  <label class="field">左下角 · 机位<input id="osdCameraLabel" maxlength="60" value="码头右侧机位" placeholder="例如：码头右侧机位"></label>
                  <label class="field">右下角 · 广告<input id="osdAdLabel" maxlength="60" value="凯尔电脑" placeholder="例如：凯尔电脑"></label>
                </div>
              </section>
              <div class="field-row"><label class="field grow">ComfyUI 工作流<select id="templateSelect"><option value="">选择已导入工作流</option></select></label><button id="openWorkflow" class="button subtle small">查看 / 编辑工作流</button></div>
              <label class="field"><span id="promptLabel">整体提示词</span><textarea id="prompt" rows="5" placeholder="描述人物、场景、动作、镜头和声音……&#10;&#10;例如：一镜到底，固定机位，人物自然交谈，柔和的窗边光。画面不要字幕，不出现中文或其他可读文字。"></textarea><small id="promptHelp">任务提交后会保存提示词和完整工作流快照，方便复盘与重跑。</small></label>
              <details class="prompt-review video-only-control"><summary>预览 / 修改提交给模型的完整提示词</summary><label class="field">完整提示词（含导演控制参数）<textarea id="fullPromptPreview" rows="8" spellcheck="false" placeholder="填写提示词后自动生成，可在这里直接修改"></textarea></label><label class="field">负向提示词预览<pre id="negativePreview" class="negative-preview">—</pre></label></details>
              <details class="advanced-fields video-only-control"><summary>负向提示词与生成参数 <span>可选</span></summary><label class="field">负向提示词<textarea id="negative" rows="2" placeholder="face distortion, blurry face, subtitles, readable text, watermark"></textarea></label></details>
              <div class="settings-grid video-only-control"><label class="field">语言<select id="language"><option selected>无对白</option><option>普通话</option><option>English</option><option>粤语</option><option>四川话</option><option>上海话</option></select></label><label class="field">情绪<select id="emotion"><option>自然</option><option>温柔</option><option>喜悦</option><option>悲伤</option><option>紧张</option><option>克制</option><option>愤怒</option></select></label><label class="field">语速<select id="speed"><option>标准</option><option>偏慢</option><option>偏快</option></select></label><label class="field">画面规格<select id="resolution"><option value="540P" selected>540P · 这张卡的常规规格</option><option value="320P">320P · 更快、更稳</option><option value="720P" disabled>720P · 12GB 单卡不提交</option><option value="1080P" disabled>1080P · 12GB 单卡不提交</option></select></label></div>
              <div id="imageSettings" class="settings-grid image-settings hidden"><label class="field">宽度<input id="imageWidth" type="number" min="512" max="1536" step="64" value="1024"></label><label class="field">高度<input id="imageHeight" type="number" min="512" max="1536" step="64" value="1024"></label><label class="field">采样步数<select id="imageSteps"><option value="8" selected>8 步 · 推荐</option><option value="6">6 步 · 更快</option><option value="10">10 步 · 细节优先</option><option value="12">12 步</option></select></label><label class="field" id="denoiseField">重绘幅度<select id="imageDenoise"><option value="0.45">0.45 · 保留更多原图</option><option value="0.65" selected>0.65 · 平衡</option><option value="0.85">0.85 · 改动更多</option><option value="1">1.0 · 接近重新生成</option></select></label><label class="field">Seed<input id="imageSeed" type="number" min="0" placeholder="随机"></label><small class="image-help">图片任务会与视频任务进入同一 ComfyUI 队列。</small></div>
              <details class="advanced-fields director-controls video-only-control"><summary>导演控制 <span>镜头、对白角色、连续性参考</span></summary><div class="settings-grid"><label class="field">镜头结构<select id="shotMode"><option>一镜到底（默认）</option><option>按提示词逐镜头切换</option></select></label><label class="field">机位与运镜<select id="camera"><option>固定机位</option><option>极慢微推</option><option>轻微手持</option><option>平稳跟拍</option><option>按提示词</option></select></label><label class="field">转场<select id="transition"><option>无转场（默认）</option><option>仅硬切</option><option>淡入淡出</option><option>交叉溶解</option></select></label><label class="field">影像风格<select id="visualStyle"><option>自然写实电影感</option><option>复古胶片</option><option>时尚杂志大片</option><option>纪实摄影</option><option>动画风格</option><option>按提示词</option></select></label><label class="field">人物一致性<select id="identity"><option>严格锁定（默认）</option><option>平衡自然</option><option>按提示词</option></select></label><label class="field">背景人物<select id="backgroundPeople"><option>背景人物弱化并保持静止</option><option>不出现其他人物</option><option>按提示词</option></select></label><label class="field">说话结束后<select id="audioPolicy"><option>停止人声，保留环境/背景声</option><option>无对白，仅保留环境/背景声</option><option>按提示词</option></select></label></div>
                <label class="field prop-continuity-field">关键道具与颜色连续性（可选）<textarea id="propContinuity" rows="2" maxlength="1000" placeholder="例如：同一块鲜红色红石晶体，全程保持红色，不漂成绿色；外形、材质和大小一致。"></textarea><small>写正向外观和颜色约束；跨段最好使用完整场景关键帧，不能只依赖负向提示词。</small></label>
                <details class="speaker-plan"><summary>对白角色与逐句发言表 <span>可选 · 指定谁说哪句</span></summary><p class="speaker-plan-note">将每句对白分配给固定角色和声线。系统会要求逐句切到说话人、其他人物闭嘴；这能降低错位风险，生成后仍需听检。</p><div class="speaker-plan-head"><b>角色 / 声线表</b><button id="addSpeaker" class="button subtle small" type="button">＋ 添加角色</button></div><div id="speakerRows" class="speaker-rows"><div class="empty-state compact">尚未添加说话人</div></div><div class="speaker-plan-head dialogue-lines-head"><b>台词 / 说话人</b><button id="addDialogueLine" class="button subtle small" type="button">＋ 添加台词</button></div><div id="dialogueRows" class="dialogue-rows"><div class="empty-state compact">每句台词单独指定说话人</div></div></details>
                <div id="guideFrameSettings" class="guide-frame-settings hidden"><label class="field">中段画面锚定时间（秒）<input id="guideFrameSeconds" type="number" min="0.1" max="14.9" step="0.1" value="7.5"></label><small>仅对“中段关键帧锚定”工作流生效；第二张图必须是含人物、环境和关键道具的完整画面。</small></div>
                <small>FaceRefine 等处理需工作流中实际配置对应节点；中段画面锚定也要求所选工作流包含 MiniMaxH3AddGuide。</small></details>
              <div class="field-row duration-row video-only-control"><label class="field">时长<select id="duration"><option value="6">6 秒</option><option value="8">8 秒</option><option value="15" selected>15 秒</option></select></label><label class="field">Seed<input id="seed" type="number" min="0" placeholder="随机"></label></div>
              <label class="field video-only-control">接上一段<select id="carryTask"><option value="">不接，这是新的一段</option></select></label>
              <small class="carry-note video-only-control">只用于同一空间的下一段。换场景不要接。所选工作流里要有 {{IMAGE_1}}。</small>
              <div class="field"><div class="field-title"><span id="imageFieldTitle">关键帧参考图</span> <span id="imageFieldOptional" class="optional">可选 · 支持多张</span></div><label class="upload-zone" for="images"><span class="upload-plus">＋</span><span><b id="imageUploadTitle">添加参考图片</b><small id="imageUploadHelp">JPG / PNG / WebP · 可不上传；视频工作流可使用 {{IMAGE_1}}、{{IMAGE_2}} 等</small></span><input id="images" type="file" accept="image/jpeg,image/png,image/webp" multiple></label><div id="imageList" class="image-list"></div><p id="continuityGuideNote" class="continuity-guide-note hidden">所选锚定工作流要求上传两张完整画面：第1张是首帧，第2张是指定时间的中段锚点。中段图中请让目标人物和关键道具（如红色红石）清楚可见，不要上传单独道具抠图。</p></div>
              <div id="productionGate" class="production-gate"><b>正在检查这张卡</b><span>一次只跑一条。这一段只做画面，默认闭嘴、不念台词。对白和口型在成片之后补。</span></div>
              <div class="composer-footer"><span class="safe-note"><i>✓</i> 默认无字幕、无画面文字、一镜到底</span><button id="submitTask" class="button primary submit-button">提交生成 <span>↗</span></button></div>
            </section>
            <aside class="right-rail">
              <section class="panel focus-panel"><div class="focus-top"><span>任务监视器</span><span class="live-dot"><i></i> LIVE</span></div><div class="monitor-art"><div class="monitor-lines"></div><div class="monitor-orbit orbit-a"></div><div class="monitor-orbit orbit-b"></div><div class="monitor-center"><span>H3</span><small>LOCAL RENDER</small></div><span class="monitor-label label-a">PROMPT → FRAME</span><span class="monitor-label label-b">COMFYUI / API</span></div><div class="monitor-status"><span id="monitorState" class="state-dot"></span><div><b id="monitorTitle">等待提交任务</b><small id="monitorSub">任务状态将在这里实时更新</small></div></div><div id="latestResult" class="latest-result hidden"></div></section>
              <section class="panel queue-panel"><div class="section-head"><div><p class="eyebrow">ACTIVE QUEUE</p><h3>正在处理</h3></div><button class="text-button" data-goto="tasks">全部任务 ↗</button></div><div id="gpuSummary" class="gpu-stack"><span class="gpu-chip">等待读取 GPU 状态</span></div><div id="activeTasks" class="active-list"><div class="empty-state compact">当前没有运行中的任务</div></div></section>
              <section class="panel queue-panel"><div class="section-head"><div><p class="eyebrow">FILE SCHEDULER</p><h3>自动生产 v2 队列</h3></div><a class="text-button" href="v2queue.php">队列详情 ↗</a></div><div id="v2SchedulerLive"><div class="empty-state compact">正在读取自动生产队列…</div></div></section><div class="tip-panel"><span class="tip-spark">✳</span><p><b>制作顺序</b><br>先出一段没有人声的画面。同一空间要接着拍，就接上一段尾帧。换场景不要接。台词写在任务详情里，用音色念出来；露脸才对口型，不露脸就只配旁白。</p></div>
            </aside>
          </div>
          <section class="recent-section"><div class="section-head"><div><p class="eyebrow">RECENT ACTIVITY</p><h3>最近任务</h3></div><button class="text-button" data-goto="tasks">查看任务档案 ↗</button></div><div id="recentTasks" class="recent-table-wrap"><div class="empty-state">还没有任务记录。选择一个模板并提交你的第一个生成任务。</div></div></section>
        </section>


        <section id="page-prompt-workshop" class="page">
          <div class="page-heading"><div><p class="eyebrow">PROMPT / OFFICIAL STRUCTURE</p><h1>提示词工坊<span class="heading-dot">.</span></h1><p class="subheading">按 MiniMax H3 官方结构排提示词草稿，再一键填回工作台。本地模型扩写尚未接入。</p></div><button class="button subtle" data-goto="workspace">返回工作台</button></div>
          <div class="workspace-grid workshop-grid">
            <section class="panel composer">
              <div class="panel-heading"><div><span class="step-number">PW</span><div><h2>官方结构草稿</h2><p>标签与对齐句保持官方英文；描述正文请用英文补全</p></div></div><span class="panel-kicker">H3 PROMPT</span></div>
              <div class="settings-grid">
                <label class="field">任务类型<select id="pwTaskMode"><option value="T2VA">文生音视频（T2VA）</option><option value="I2VA">首帧（I2VA）</option><option value="FL2VA" selected>首尾帧（FL2VA）· 默认</option><option value="L2VA">尾帧（L2VA）</option><option value="Ref2VA">多参考（Ref2VA）</option></select></label>
                <label class="field">时长<select id="pwDurationMode"><option value="6">6 秒</option><option value="7.5" selected>7.5 秒 · 生产默认</option><option value="8">8 秒</option><option value="15">15 秒</option><option value="custom">自定义…</option></select></label>
                <label class="field hidden" id="pwDurationCustomWrap">自定义秒数<input id="pwDurationCustom" type="number" min="0.01" max="15" step="0.01" value="7.50"></label>
                <label class="field">分辨率<select id="pwResolution"><option value="540P" selected>540P · 推荐</option><option value="320P">320P</option><option value="768P">768P · 仅作参考，本机默认不提交</option></select></label>
                <label class="field">画幅<select id="pwAspect"><option value="16:9" selected>16:9 横屏</option><option value="9:16">9:16 竖屏</option><option value="4:3">4:3</option><option value="3:4">3:4</option><option value="1:1">1:1</option></select></label>
                <label class="field">末镜头编号 N<input id="pwFinalShot" type="number" min="1" max="12" step="1" value="1" title="用于 FL2VA / L2VA 对齐句中的 Shot N"></label>
              </div>
              <label class="field">短指令（可中英文）<textarea id="pwShortPrompt" rows="3" placeholder="一句话说明想拍什么。生成骨架时会放进第一镜开头，不会伪装成模型扩写完稿。"></textarea></label>
              <label class="field">对白 / 歌词 / 屏上文字（原文保留，不翻译）<textarea id="pwDialogue" rows="2" placeholder="有对白、歌词或屏幕文字时原样粘贴；生成时会标注保留原文，不会自动翻译。"></textarea></label>
              <p class="preset-note" id="pwKeyframeNote">首尾帧请在工作台上传图片；这里只生成对齐句与官方字段骨架。</p>
              <div id="pwBaseFields">
                <label class="field">画面综合描述 · integrated_multimodal_description<textarea id="pwIntegrated" rows="6" placeholder="用英文写镜头画面、动作、运镜与画内声音。可先留空，点生成后会用短指令起一个草稿骨架。"></textarea></label>
                <label class="field">整体声景 · overall_soundscape<textarea id="pwSoundscape" rows="3" placeholder="用英文写环境声、动作声、非语言人声；全程静音才写 N/A。"></textarea></label>
                <label class="field">画外配乐 · non_diegetic_music<textarea id="pwMusic" rows="3" placeholder="用英文写观众才能听到的配乐（乐器、节奏、力度变化）；没有就写 N/A。"></textarea></label>
              </div>
              <div id="pwRefFields" class="hidden">
                <p class="preset-note">多参考（Ref2VA）使用六段官方结构。本版先给出标题骨架与中文说明，描述请用英文补全。</p>
                <label class="field">主体定义 · subject_definitions<textarea id="pwSubjectDefs" rows="3" placeholder="用英文定义参考标签（如 Character A / Object B），全文标签保持一致。"></textarea></label>
                <label class="field">摘要 · summary<textarea id="pwSummary" rows="2" placeholder="用英文写整体摘要。"></textarea></label>
                <label class="field">保留分析 · retention_analysis<textarea id="pwRetention" rows="3" placeholder="用英文写哪些参考要保留、哪些可改写。"></textarea></label>
                <label class="field">详细描述 · detailed_description<textarea id="pwDetailed" rows="5" placeholder="用英文写分镜细节；可把短指令放这里起步。"></textarea></label>
                <label class="field">整体声景 · overall_soundscape<textarea id="pwRefSoundscape" rows="3" placeholder="用英文写环境声与动作声；或 N/A。"></textarea></label>
                <label class="field">画外配乐 · non_diegetic_music<textarea id="pwRefMusic" rows="3" placeholder="用英文写画外配乐；或 N/A。"></textarea></label>
              </div>
              <div class="field-row workshop-actions">
                <button id="pwGenerate" class="button primary" type="button">生成官方结构提示词</button>
                <button id="pwCopy" class="button subtle" type="button">复制预览</button>
                <button id="pwFillWorkspace" class="button subtle" type="button">填入工作台 <span>↗</span></button>
              </div>
              <p id="pwMetaLine" class="preset-note">规格备注仅供对照，不会写入提示词正文。</p>
              <label class="field">完整预览（可复制 / 可再改）<textarea id="pwFullPreview" rows="14" spellcheck="false" placeholder="点击「生成官方结构提示词」后出现草稿。这是按官方格式排好的提示词草稿，描述正文请用英文补全；本地模型扩写尚未接入。"></textarea></label>
            </section>
            <aside class="side-stack">
              <section class="panel tip-panel workshop-rules">
                <span class="tip-spark">✎</span>
                <div>
                  <b>简短规则</b>
                  <p>1. 对白、歌词、屏上文字保持原文，不翻译、不改写错别字。<br>2. 时长必须与描述相符；对齐句里的秒数固定两位小数。<br>3. 首帧 / 首尾帧 / 尾帧必须带官方对齐句，后面空一行再写三字段。<br>4. T2VA 没有对齐句，直接从 integrated_multimodal_description 开始。<br>5. 字段名必须是英文官方名；描述正文用英文。<br>6. 图片请在工作台上传；工坊只负责对齐句和文本骨架。<br>7. 填回工作台后，请再检查完整提示词预览，确认提交用的是这份官方结构。</p>
                </div>
              </section>
              <section class="panel tip-panel">
                <span class="tip-spark">✳</span>
                <p><b>和生产的关系</b><br>工坊默认 7.5 秒、540P、首尾帧，方便两段拼接。工作台原有默认时长不会被改掉。本地 Gemma 扩写模型尚未接入，这里不会自动“写完”画面描述。</p>
              </section>
            </aside>
          </div>
        </section>


        <section id="page-scenes" class="page">
          <div class="page-heading"><div><p class="eyebrow">PERSON / SCENES</p><h1>人物穿场景<span class="heading-dot">.</span></h1><p class="subheading">穿场景 #1 失败。四段的人物和背景都没留住原图。每一段画质强了很多。</p></div></div>
          <p class="preset-note">画质变强是因为 Z-Image 以 0.66 把整张图重绘了一遍，光线、室内和完成度高于原照片，H3 再让这张静帧动起来。人和场景对不上也是这一步造成的。下一套要保住这次的画面完成度，同时把人物和场景拉回原图。在此之前不再提交。</p>
          <div class="panel voice-generator">
            <div class="scene-grid">
              <label class="field">人物照片<input id="scenePerson" type="file" accept="image/*"><small id="sceneKeepPerson"></small></label>
              <label class="field">人物外观（可选）<input id="scenePersonNote" maxlength="80" placeholder="例如：短发，深色外套"></label>
            </div>
            <div class="scene-shots">
              <div class="scene-row"><span>1</span><label class="field">场景图<input id="sceneFile1" type="file" accept="image/*"><small id="sceneKeep1"></small></label><label class="field">动作<input id="sceneAction1" maxlength="80" placeholder="例如：走进来，停在画面中间"></label><label class="field">时长<select id="sceneDuration1"><option value="6" selected>6 秒</option><option value="8">8 秒</option><option value="15">15 秒</option></select></label></div>
              <div class="scene-row"><span>2</span><label class="field">场景图<input id="sceneFile2" type="file" accept="image/*"><small id="sceneKeep2"></small></label><label class="field">动作<input id="sceneAction2" maxlength="80" placeholder="例如：转身，看向画面左侧"></label><label class="field">时长<select id="sceneDuration2"><option value="6" selected>6 秒</option><option value="8">8 秒</option><option value="15">15 秒</option></select></label></div>
              <div class="scene-row"><span>3</span><label class="field">场景图<input id="sceneFile3" type="file" accept="image/*"><small id="sceneKeep3"></small></label><label class="field">动作<input id="sceneAction3" maxlength="80" placeholder="可选"></label><label class="field">时长<select id="sceneDuration3"><option value="6" selected>6 秒</option><option value="8">8 秒</option><option value="15">15 秒</option></select></label></div>
              <div class="scene-row"><span>4</span><label class="field">场景图<input id="sceneFile4" type="file" accept="image/*"><small id="sceneKeep4"></small></label><label class="field">动作<input id="sceneAction4" maxlength="80" placeholder="可选"></label><label class="field">时长<select id="sceneDuration4"><option value="6" selected>6 秒</option><option value="8">8 秒</option><option value="15">15 秒</option></select></label></div>
            </div>
            <div class="voice-generator-foot"><small>失败案例保留在这台浏览器和服务器上。提交已关闭。</small><button id="submitScene" class="button primary" type="button" disabled>这套做法已停用</button></div>
          </div>
          <div id="sceneRuns" class="scene-list"><div class="empty-state">还没有穿场景任务</div></div>
        </section>

        <section id="page-workflows" class="page"><div class="page-heading"><div><p class="eyebrow">WORKFLOW LIBRARY</p><h1>工作流模板<span class="heading-dot">.</span></h1><p class="subheading">导入 ComfyUI 导出的 API JSON，完整查看、编辑和版本化使用。</p></div><button id="newTemplate" class="button primary">导入 API 工作流 <span>＋</span></button></div><div class="workflow-notice"><b>如何导入</b><span>在 ComfyUI 中使用「Save (API Format)」导出 JSON，再导入这里。Studio 负责任务调度，节点图仍由 ComfyUI 编辑。</span><a href="http://localhost:8188/" target="_blank" rel="noopener">打开 ComfyUI ↗</a></div><div id="workflowGrid" class="workflow-grid"><div class="empty-state">正在读取模板…</div></div></section>

        <section id="page-tasks" class="page"><div class="page-heading"><div><p class="eyebrow">TASK ARCHIVE</p><h1>任务档案<span class="heading-dot">.</span></h1><p class="subheading">视频、H3/SHOP/ComfyUI 图片统一归档；可按 H3 视频、ComfyUI 视频和来源分类查看。</p></div><button id="refreshTasks" class="button subtle">↻ 刷新任务</button></div><div class="task-filter-groups"><div class="task-tabs"><span class="task-filter-label">任务类别</span><button class="task-tab scope-tab" data-scope-filter="studio-video">H3 视频 <span id="countH3Video">0</span></button><button class="task-tab scope-tab" data-scope-filter="comfyui-video">ComfyUI 视频 <span id="countComfyVideo">0</span></button><button class="task-tab scope-tab" data-scope-filter="studio-image">H3 图片 <span id="countH3Image">0</span></button><button class="task-tab scope-tab" data-scope-filter="shop-image">SHOP 图片 <span id="countShopImage">0</span></button><button class="task-tab scope-tab" data-scope-filter="comfyui-image">ComfyUI 直跑 <span id="countComfyImage">0</span></button><button class="task-tab scope-tab active" data-scope-filter="all">全部任务 <span id="countTaskAll">0</span></button></div><div class="task-tabs status-tabs"><span class="task-filter-label">任务状态</span><button class="task-tab active" data-filter="all">全部 <span id="countAll">0</span></button><button class="task-tab" data-filter="active">排队 / 运行 <span id="countActive">0</span></button><button class="task-tab" data-filter="completed">已完成 <span id="countCompleted">0</span></button><button class="task-tab" data-filter="failed">失败 / 取消 <span id="countFailed">0</span></button></div></div><div id="taskArchive" class="task-archive"><div class="empty-state">正在加载任务…</div></div><section class="panel" style="margin-top:18px"><div class="section-head"><div><p class="eyebrow">FILE SCHEDULER</p><h3>自动生产 v2 队列</h3></div><a class="text-button" href="v2queue.php">打开队列详情 ↗</a></div><div id="v2SchedulerArchive"><div class="empty-state">正在读取自动生产队列…</div></div></section></section>


        <section id="page-voices" class="page"><div class="page-heading"><div><p class="eyebrow">VOICE LAB</p><h1>音色档案<span class="heading-dot">.</span></h1><p class="subheading">上传有授权的样板录音，选择情绪与语速生成语音，并在历史中试听和下载。</p></div></div><div class="voice-layout"><section class="panel voice-create"><div class="panel-heading"><div><span class="step-number">01</span><div><h2>建立音色档案</h2><p>管理员上传样板录音并记录使用授权</p></div></div></div><form id="voiceForm"><label class="field">档案名称<input name="name" required placeholder="例如：旁白女声 · 温柔"></label><label class="field">语言<select name="language"><option>普通话</option><option>English</option><option>粤语</option><option>其他</option></select></label><label class="field">备注 / 授权说明<textarea name="notes" rows="3" placeholder="录音来源、授权情况与声音特点"></textarea></label><label class="upload-zone audio-zone" for="sample"><span class="upload-plus">♫</span><span><b>选择样板录音</b><small>MP3 / WAV / M4A / OGG / FLAC</small></span><input id="sample" name="sample" type="file" accept="audio/*" required></label><div id="audioName" class="file-name"></div><button class="button primary wide" type="submit">保存音色档案</button></form></section><section class="voice-library"><div class="section-head"><div><p class="eyebrow">YOUR VOICES</p><h3>已保存音色</h3></div><span id="ttsStatus" class="service-badge">检查服务状态</span></div><div id="voiceList" class="voice-list"><div class="empty-state">正在读取音色档案…</div></div><div class="voice-info"><span>ⓘ</span><p>音色样板与生成音频只对管理员开放。生成采用样板音频作为说话人参考，情绪与语速通过模型指令控制；音色一致性取决于样板清晰度和 TTS 模型效果。</p></div></section></div><section class="panel voice-generator"><div class="panel-heading"><div><span class="step-number">02</span><div><h2>文本生成语音</h2><p>使用所选样板音色克隆；首次生成可能需要等待模型加载</p></div></div></div><form id="voiceGenerateForm"><div class="voice-generate-grid"><label class="field">音色档案<select name="voice_id" id="voiceSelect" required><option value="">请先建立音色档案</option></select></label><label class="field">语言<select name="language"><option>普通话</option><option>English</option><option>粤语</option><option>四川话</option><option>上海话</option></select></label><label class="field">情绪<select name="emotion"><option>自然</option><option>温柔</option><option>愉快</option><option>悲伤</option><option>愤怒</option><option>平静</option><option>坚定</option><option>耳语</option></select></label><label class="field">语速<select name="speed"><option>标准</option><option>稍慢</option><option>稍快</option></select></label><label class="field voice-text-field">生成文本<textarea name="text" rows="4" maxlength="2000" required placeholder="输入要合成的文本，最多 2000 字"></textarea></label></div><div class="voice-generator-foot"><small>仅生成你拥有授权的声音；模型会尽量保持样板声色，无法保证与真人录音完全一致。</small><button class="button primary" type="submit">生成语音 ↗</button></div></form></section><section class="panel voice-history"><div class="section-head"><div><p class="eyebrow">VOICE HISTORY</p><h3>生成历史</h3></div><button id="refreshVoiceHistory" class="button subtle small" type="button">↻ 刷新</button></div><div id="voiceHistoryList" class="voice-history-list"><div class="empty-state">正在读取生成记录…</div></div></section></section>

        <section id="page-media" class="page media-page"><header class="media-hero"><div class="media-hero-copy"><p class="eyebrow">PROJECT MATERIALS · 资料工作台</p><h1>素材库<span class="heading-dot">.</span></h1><p class="media-hero-subtitle">集中管理当前项目的图片、视频、录音和文档。素材只会在你明确要求后读取或分析。</p><div class="media-hero-tags"><span><i>01</i> 分块上传，支持大文件</span><span><i>02</i> 当前项目与备份分开</span><span><i>03</i> 不自动读取素材</span></div></div><div class="media-hero-actions"><button id="mediaShowBackups" class="button subtle">查看备份</button><button id="mediaRefresh" class="button subtle">↻ 刷新列表</button><button id="mediaArchiveCurrent" class="button primary">归档当前项目</button></div><div class="media-hero-orbit" aria-hidden="true"></div></header><section class="panel media-upload-panel"><div class="media-upload-intro"><div class="media-upload-icon">＋</div><div><p class="eyebrow">ADD TO CURRENT PROJECT</p><h2>添加项目素材</h2><p>选择多个文件，或从电脑拖入。上传过程会显示每个文件的进度和结果。</p></div></div><form id="mediaUploadForm"><label class="media-drop-zone" id="mediaDropZone" for="mediaFiles"><span class="media-drop-icon">⇧</span><span class="media-drop-copy"><b>拖放文件到这里，或点击浏览</b><small>图片、音频、视频、PDF、TXT 和压缩包</small><small>单文件最多 2 GB · 手机录音支持 M4A、3GP、AMR、OPUS、CAF</small></span><span class="media-drop-cta">选择文件</span><input id="mediaFiles" name="files" type="file" multiple accept="audio/*,video/*,image/*,.pdf,.txt,.md,.zip,.7z,.rar,.tar,.gz,.tgz,.bz2,.xz,.zst,.heic,.heif,.avif,.caf,.amr,.3gp"></label><div id="mediaUploadProgress" class="media-upload-progress" aria-live="polite"></div><div class="media-submit-row"><small>压缩包仅保存，不会自动解压。上传后也不会自动转录或分析。</small><button class="button primary" type="submit">上传到当前项目 <span>↗</span></button></div></form></section><div class="media-list-toolbar"><div class="media-list-title"><p class="eyebrow" id="mediaScopeEyebrow">CURRENT PROJECT</p><h2 id="mediaScopeTitle">当前项目素材</h2><p>素材详情、文件大小与上传时间</p></div><span id="mediaCount" class="media-count-pill">读取中</span></div><div id="mediaAssetList" class="media-asset-list"><div class="empty-state">正在读取素材…</div></div></section>

        <section id="page-settings" class="page"><div class="page-heading"><div><p class="eyebrow">SYSTEM PROFILE</p><h1>系统与硬件<span class="heading-dot">.</span></h1><p class="subheading">自动读取 ComfyUI、GPU 类型与显存，据此给出生成规格建议。</p></div><button class="button subtle" data-goto="workspace">返回工作台</button></div><div class="system-grid"><section class="panel system-card"><p class="eyebrow">COMFYUI SERVICE</p><h2 id="settingsComfy">读取中</h2><p id="settingsComfyUrl" class="mono-line">—</p><a id="settingsComfyLink" class="text-button" href="http://localhost:8188/" target="_blank" rel="noopener">打开官方控制台 ↗</a></section><section class="panel system-card"><p class="eyebrow">OUTPUT LOCATION</p><h2>生成文件</h2><p id="settingsOutput" class="mono-line">[configured output directory]</p><small>对应 AISERVER Y: 共享目录根目录下的 outputs 文件夹。</small></section><section class="panel system-card recommendation-card"><p class="eyebrow">HARDWARE GUIDANCE</p><h2>硬件适配建议</h2><p id="gpuRecommendation">读取显卡后自动生成建议。</p><div id="settingsGpuList" class="settings-gpu-list"></div></section><section class="panel system-card"><p class="eyebrow">VOICE SERVICE</p><h2 id="settingsTts">未配置</h2><small>本地音色克隆 TTS 接口经确认后配置；当前只管理加密存放的音色样板档案。</small></section></div><div class="system-note"><b>迁移部署原则</b><span>硬件状态由系统工具自动发现；ComfyUI、TTS 地址与存储路径通过部署环境配置维护。这里不展示数据库密码或 API 密钥。</span></div></section>
      </div>
      <footer class="footer"><span>H3 STUDIO</span><span>本地推理 · 数据由你掌控</span><span>COMFYUI POWERED</span></footer>
    </main>
  </div>

  <dialog id="workflowDialog" class="modal"><form method="dialog" class="modal-head"><div><p class="eyebrow">API WORKFLOW</p><h2 id="workflowDialogTitle">工作流详情</h2></div><button class="icon-button" value="cancel" aria-label="关闭">×</button></form><div id="workflowMeta" class="modal-meta"></div><textarea id="workflowJson" class="code-editor" spellcheck="false" aria-label="ComfyUI API 工作流 JSON"></textarea><div class="modal-actions"><button id="saveTemplate" class="button primary">保存模板</button><button class="button subtle" onclick="document.getElementById('workflowDialog').close()" type="button">取消</button></div></dialog>
  <dialog id="taskDialog" class="modal wide-modal"><form method="dialog" class="modal-head"><div><p class="eyebrow">TASK SNAPSHOT</p><h2>任务详情</h2></div><button class="icon-button" value="cancel" aria-label="关闭">×</button></form><div id="taskDetail" class="task-detail"></div></dialog>
  <dialog id="osdDialog" class="modal osd-dialog"><form id="osdForm"><div class="modal-head"><div><p class="eyebrow">POST-PROCESS</p><h2>补加 / 修改 OSD</h2></div><button id="closeOsdDialog" class="icon-button" type="button" aria-label="关闭">×</button></div><input id="osdTaskId" name="task_id" type="hidden"><div class="settings-grid osd-form-grid"><label class="field osd-label-field">左上角 · 年代显示文字<input id="osdDialogCustomLabel" type="text" maxlength="40" placeholder="史前250万年·恐龙时代" required></label><label class="field osd-time-field">时<input id="osdDialogHour" type="number" min="0" max="23" required></label><label class="field osd-time-field">分<input id="osdDialogMinute" type="number" min="0" max="59" required></label><label class="field">左下角 · 机位<input id="osdDialogCameraLabel" name="camera" maxlength="30" required></label><label class="field">右下角 · 广告<input id="osdDialogAdLabel" name="advertisement" maxlength="30" required></label></div><p class="muted">秒数随视频递增。只对已生成 MP4 做后期合成，不会重新运行 H3；原片和旧版本都会保留。</p><div class="modal-actions"><button id="runOsd" class="button primary" type="submit">开始合成 OSD</button><button id="cancelOsd" class="button subtle" type="button">取消</button></div></form></dialog>
  <script>window.H3Studio={comfyBrowserUrl:<?= json_encode(app_config()['comfy_browser_url'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,outputDir:<?= json_encode(app_config()['output_dir'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,internalShareRoot:"",internalShareLinuxRoot:""};</script><script src="assets/app.js?v=47"></script>
</body>
</html>
