(() => {
  'use strict';
  const API = 'api.php?action=';
  let csrf = '';
  let templates = [];
  let tasks = [];
  let currentFilter = 'all';
  let taskScopeFilter = 'all';
  let selectedImages = [];
  let gpuDevices = [];
  let workflowDraft = null;
  let workflowDraftTemplateId = '';
  let workflowDraftName = '';
  let workflowCategory = 'video';
  let pendingImageNames = [];
  let toastTimer = null;
  let polling = false;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  function osdClockData(prefix=''){
    const base=prefix||'osd';const id=s=>$('#'+base+s);const custom_label=id('CustomLabel').value.trim();const hour=Number(id('Hour').value),minute=Number(id('Minute').value);
    if(!custom_label||custom_label.length>40||/[\r\n%\\]/.test(custom_label)||!Number.isInteger(hour)||hour<0||hour>23||!Number.isInteger(minute)||minute<0||minute>59)return null;
    return {era:'custom',custom_label,hour,minute,date_time:custom_label+' '+String(hour).padStart(2,'0')+':'+String(minute).padStart(2,'0'),date_time_epoch:hour*3600+minute*60};
  }
  function setOsdClock(prefix,osd){
    const base=prefix||'osd';const id=s=>$('#'+base+s);const data=osd||{};let custom=data.custom_label||'',hour=data.hour,minute=data.minute;
    if(!custom){const raw=String(data.date_time||'');let m=raw.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);if(m){custom=`公元${Number(m[1])}年${Number(m[2])}月${Number(m[3])}日`;hour=Number(m[4]);minute=Number(m[5]);}else{m=raw.match(/(公元前|公元|史前)?(\d{1,6})年(\d{1,2})月(\d{1,2})日\s*(?:(\d{1,2}):(\d{2})|(子|丑|寅|卯|辰|巳|午|未|申|酉|戌|亥)时?)/);if(m){const shichen={子:23,丑:1,寅:3,卯:5,辰:7,巳:9,午:11,未:13,申:15,酉:17,戌:19,亥:21};custom=`${m[1]||'公元'}${Number(m[2])}年${Number(m[3])}月${Number(m[4])}日`;hour=m[5]?Number(m[5]):shichen[m[7]];minute=m[6]?Number(m[6]):0;}else if(data.year&&data.month&&data.day){custom=`${data.era==='bce'?'公元前':data.era==='prehistoric'?'史前':'公元'}${data.year}年${data.month}月${data.day}日`;}}}
    id('CustomLabel').value=custom;id('Hour').value=hour??12;id('Minute').value=minute??0;
  }
  const creativePresets = {
    visual_story: {
      title:'纯画面叙事', note:'适合无对白的氛围和动作短片，保留自然环境声。',
      prompt:'15秒写实短片。主体：[填写主体]。场景：[填写地点、时间和氛围]。动作：[填写一个连续、清楚、克制的动作]。一镜到底，固定机位，构图稳定，人物和环境保持一致。无人物对白，只保留与场景相符的自然环境声。画面清晰、曝光稳定。不要字幕、屏幕文字、标牌或任何可读文字。',
      negative:'人物变形、面部模糊、额外人物、动作突变、镜头抖动、自动转场、字幕、可读文字、标识、水印。',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',visualStyle:'自然写实电影感',identity:'严格锁定（默认）'}
    },
    image_to_video: {
      title:'图片转视频', note:'参考图为可选输入；上传图片后，模板会要求保留主体身份、服装和场景。',
      prompt:'以已上传参考图作为画面依据；若未上传参考图，则按文字描述生成。保持主体的脸部特征、年龄观感、发型、服装和场景布局稳定，不擅自添加主体或改变环境。动作自然细微：[填写动作]。15秒连续镜头，镜头稳定，主体始终清晰。无字幕、无屏幕文字、无背景可读文字。',
      negative:'身份漂移、换脸、服装变化、背景突变、多人融合、面部模糊、畸形、字幕、可读文字、标识、水印。',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',visualStyle:'自然写实电影感',identity:'严格锁定（默认）'}
    },
    mandarin_dialogue: {
      title:'普通话对白', note:'这一段只出闭嘴画面。台词写在任务详情里，用音色念，再决定旁白或对口型。',
      prompt:'人物闭嘴，不说话，不发出人声。场景：[填写场景]。动作：[填写动作]。正脸清楚、画面稳定，方便成片后对口型。无字幕、无任何可读文字。只保留轻微环境声。',
      negative:'额外台词、含糊人声、串音、错误口型、说话人混淆、面部变形、字幕、可读文字、标识、水印。',
      settings:{language:'无对白',emotion:'自然',speed:'标准',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',visualStyle:'自然写实电影感'}
    },
    mc_siblings: {
      title:'MC 兄妹连续剧情', note:'预填姐姐/弟弟固定角色与红色红石道具约束；每句台词仍需在导演控制中逐句分配说话人。',
      prompt:'15秒 Minecraft 方块体素动画连续剧情片段。固定角色：S1 刘亮帆，11岁姐姐，女孩方块角色，女童声；S2 刘敏楠，7岁弟弟，男孩方块角色，男童声。两人的发型、皮肤/方块外观、服装配色、身高差和声线在全片固定，不互换身份。场景与动作：[填写本段唯一连续事件]。本段开场从前一段最后一帧的构图、站位、光线和环境自然接续；结尾动作清楚稳定，供下一段从该尾帧接续。逐句台词必须在“导演控制→对白角色与逐句发言表”中指定角色；姐姐只对弟弟说话，弟弟称呼姐姐“姐姐”，禁止角色称谓和台词错位。除指定台词外无任何人声、旁白或群众声；所有角色说完立刻闭嘴，环境声继续。屏幕内容干净，无字幕、无中文或其他可读文字。',
      negative:'姐姐弟弟身份互换、男女声线互换、台词串角、说话人错位、角色复制、人物外观漂移、红石变绿、红石变成绿宝石、道具形状变化、额外人声、含糊对白、字幕、文字、标志、水印、分屏、九宫格。',
      propContinuity:'全片唯一关键道具是一块红色红石晶体/红石矿，颜色固定为鲜红至橙红，形状、尺寸、方块材质和发光强度保持一致；任何帧都不得变成绿色、绿宝石或其他物品。跨片段使用同一张红石参考图。',
      speakerPlan:{speakers:[{id:'S1',name:'刘亮帆',age:11,gender:'女',voice:'女童声'},{id:'S2',name:'刘敏楠',age:7,gender:'男',voice:'男童声'}],lines:[]},
      settings:{language:'无对白',emotion:'自然',speed:'标准',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',visualStyle:'动画风格',identity:'严格锁定（默认）',backgroundPeople:'不出现其他人物'}
    },
    two_character: {
      title:'双人情节短片', note:'适合两位成年角色的关系戏；动作克制，先明确位置和视线方向。',
      prompt:'15秒双人剧情短片。两位成年角色：A：[外貌、服装和身份特征]；B：[外貌、服装和身份特征]。整个镜头保持两人身份、服装、发型和相对位置一致。场景：[填写地点和时间]。两人位置：[填写谁在画面左/右及距离]；视线方向清楚，遵守同一180度轴线。情节：[填写一个简单连续的动作或情绪变化]。表演自然克制，不出现亲密肢体接触，除非提示词明确要求。固定机位，一镜到底。无字幕、无背景可读文字。',
      negative:'角色复制、身份漂移、五官畸变、肢体融合、视线错乱、轴线跳变、突然换装、擅自亲密接触、镜头切换、字幕、可读文字、水印。',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',emotion:'克制',speed:'标准',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',identity:'严格锁定（默认）',backgroundPeople:'不出现其他人物'}
    },
    face_refine: {
      title:'远景人物增强', note:'提示词预设不会启用节点；必须另选含 H3-FaceRefine 节点及所需权重的 API 工作流。',
      prompt:'保持原始镜头构图、人物身份、服装、姿态、环境和光线不变。优先清楚呈现人物面部结构和自然五官；远景人物保持比例真实，不把脸夸张放大，不改变表情和身份，不新增人物。动作连续克制，镜头稳定。画面清晰自然，不产生过度锐化、塑料皮肤或局部闪烁。无字幕、无可读文字。',
      negative:'身份改变、脸部重绘过度、五官错误、眼睛翻白、脸部糊成一团、面部闪烁、锐化光晕、塑料皮肤、背景变化、字幕、可读文字、水印。',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',transition:'无转场（默认）',identity:'严格锁定（默认）'}
    },
    cinematic_drama: {
      title:'电影叙事', note:'原创成年角色与年代氛围，不直接复刻具体电影角色、演员或镜头。',
      prompt:'15秒原创年代剧情片段，两位成年原创角色。室内场景：[填写年代、城市和地点]。视觉基调：低饱和暖棕色、柔和局部光、厚重但有层次的阴影、成熟电影摄影。人物造型：[角色A服装与特征]；[角色B服装与特征]。情绪从[起始状态]缓慢转向[结束状态]，动作和表情克制、细微、可信。镜头采用[特写/中近景]，严格保持人物位置与视线轴线稳定，连续完成一个情节，不自动增加转场。画面无字幕、无任何可读文字。',
      negative:'直接复刻现有影视角色或演员、夸张表演、身份漂移、脸部畸变、突然换装、轴线混乱、自动转场、露骨动作、字幕、可读文字、招牌、水印。',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',emotion:'克制',speed:'偏慢',shotMode:'一镜到底（默认）',camera:'极慢微推',transition:'无转场（默认）',visualStyle:'复古胶片',identity:'严格锁定（默认）',backgroundPeople:'不出现其他人物'}
    },
    ancient_cctv: {
      title:'古代 CCTV 固定机位', note:'画面生成阶段不出现文字；生成完成后自动在左上、左下和右下叠加可编辑 OSD。',
      prompt:'15秒古代场景监控视角短片，像一台安装在固定位置的 CCTV 摄像机持续观察真实发生的场景。时代与地点：[填写古代朝代、地点和环境]。画面内人物与事件：[填写人物和连续动作]。摄像机固定在同一位置、同一高度、同一焦段，锁定构图；全程不摇摄、不俯仰、不推拉、不变焦、不跟踪、不剪切、不转场。人物和环境在同一连续空间内自然活动。画面清晰、稳定、细节可辨、曝光正常，具有监控观察角度但不降低画质。明确不要雪花点、噪点、胶片颗粒、扫描线、闪烁、拖影、低分辨率、模糊或压缩伪影。视频生成画面中不要 OSD、时间戳、日期、频道号、台标、边框、字幕或任何可读文字；OSD 仅由成片后的后期步骤叠加。',
      negative:'camera movement, pan, tilt, zoom, tracking shot, cut, transition, OSD, timestamp, date stamp, channel number, logo, border, subtitles, readable text, static, snow, sensor noise, film grain, scan lines, flicker, motion smear, low resolution, blur, compression artifacts, watermark.',
      settings:{language:'无对白',audioPolicy:'无对白，仅保留环境/背景声',shotMode:'一镜到底（默认）',camera:'固定机位',transition:'无转场（默认）',visualStyle:'自然写实电影感',identity:'严格锁定（默认）',backgroundPeople:'按提示词'}
    }
  };
  const fmtDate = (v) => { if (!v) return '—'; const d = new Date(String(v).replace(' ', 'T') + (String(v).includes('Z') ? '' : 'Z')); return isNaN(d) ? v : d.toLocaleString('zh-CN', {month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'}); };
  const statusName = s => ({submitting:'提交状态待确认',queued:'排队中',running:'运行中',completed:'已完成',failed:'失败',cancelled:'已停止'}[s] || s);
  const elapsed = t => {const start=new Date(String(t.started_at||t.created_at||'').replace(' ','T')+'Z').getTime();const end=t.finished_at?new Date(String(t.finished_at).replace(' ','T')+'Z').getTime():Date.now();if(!start||isNaN(start)||isNaN(end))return '—';const s=Math.max(0,Math.floor((end-start)/1000));return s>=3600?`${Math.floor(s/3600)}h ${Math.floor(s%3600/60)}m`:`${Math.floor(s/60)}m ${s%60}s`;};
  const etaText = seconds => {if(seconds==null||!Number.isFinite(Number(seconds)))return 'ETA 暂不可估';const n=Math.max(0,Math.ceil(Number(seconds)/60));return n<1?'即将完成':`预计剩余约 ${n} 分钟`;};
  function taskProgressMarkup(t){
    const active=['submitting','queued','running'].includes(t.status),raw=t.progress_percent;
    const pct=raw==null?null:Math.max(0,Math.min(100,Number(raw)||0));
    const mode=t.progress_mode||'indeterminate';
    const width=pct==null?28:pct;
    const title=esc(t.progress_stage||statusName(t.status));
    const label=mode==='queued'?'排队中':(pct==null?'等待实时进度':`${pct}%${mode==='live'?' · 实时采样':' · 估算'}`);
    let eta=active?etaText(t.eta_seconds):(t.status==='completed'?'已完成':'');
    if((t.progress_detail||'').indexOf('超过历史参考')>=0)eta='已超历史估时，仍在运行';
    return `<div class="task-progress ${mode} ${mode==='indeterminate'?'indeterminate':''}"><div class="progress-track" role="progressbar" aria-label="${title}" ${pct==null?'':'aria-valuenow="'+pct+'" aria-valuemin="0" aria-valuemax="100"'}><i class="progress-fill" style="width:${width}%"></i></div><div class="progress-caption"><b>${esc(label)} · ${title}</b><span>${esc(eta)}${t.progress_detail?' · '+esc(t.progress_detail):''}</span></div></div>`;
  }
  function toast(msg, error=false) {
    const el=$('#toast'); el.textContent=msg; el.classList.toggle('error',error); el.classList.add('show');
    clearTimeout(toastTimer); toastTimer=setTimeout(()=>el.classList.remove('show'),3600);
  }
  function speakerRowData(row){return{id:row.dataset.speakerId,name:$('[data-speaker-name]',row).value.trim(),age:Number($('[data-speaker-age]',row).value),gender:$('[data-speaker-gender]',row).value,voice:$('[data-speaker-voice]',row).value};}
  function collectSpeakerPlan(){const speakers=$$('.speaker-row').map(speakerRowData).filter(s=>s.name&&s.age>=1&&s.gender&&s.voice);const lines=$$('.dialogue-row').map(row=>({speaker_id:$('[data-line-speaker]',row).value,text:$('[data-line-text]',row).value.trim(),shot:$('[data-line-shot]',row).value.trim()})).filter(x=>x.text);return{speakers,lines};}
  function speakerPlanText(plan){if(!plan.lines.length||!plan.speakers.length)return'';const byId=Object.fromEntries(plan.speakers.map(s=>[s.id,s]));const out=['对白角色与声线映射（制作指令，不可念出）：'];plan.speakers.forEach(s=>out.push(`${s.id} = ${s.name}，${s.age}岁，${s.gender}，固定使用${s.voice}。`));out.push('对白逐句执行：严格按下列顺序。每一行单独切到指定说话人；画面中只允许该说话人开口，其他人物闭嘴聆听。只逐字说出引号内台词，不增词、不换人、不串声线；角色编号、姓名和制作说明都不能念出来。');plan.lines.forEach((line,i)=>{const s=byId[line.speaker_id];if(s)out.push(`对白镜头 ${i+1}：只显示 ${s.name}（${s.gender}，${s.voice}）说话。${line.shot?`画面：${line.shot}。`:''}台词（普通话）：“${line.text}”`);});out.push('未列入对白表的角色全程不发声；不得出现含糊人声、群众声、哼唱或额外台词。每句结束后说话人闭嘴，保留环境音。');return'\n'+out.join('\n');}
  function nextSpeakerId(){const used=$$('.speaker-row').map(r=>Number((r.dataset.speakerId||'').slice(1))||0);for(let i=1;i<=6;i++)if(!used.includes(i))return'S'+i;return'';}
  function refreshLineSpeakerOptions(){const speakers=$$('.speaker-row').map(speakerRowData);$$('.dialogue-row').forEach(row=>{const select=$('[data-line-speaker]',row),old=select.value;select.innerHTML='<option value="">选择说话人</option>'+speakers.map(s=>`<option value="${esc(s.id)}">${esc(s.id)} · ${esc(s.name||'未命名角色')}</option>`).join('');if(speakers.some(s=>s.id===old))select.value=old;else if(speakers.length)select.value=speakers[0].id;});}
  function addSpeakerRow(data={}){const id=data.id||nextSpeakerId();if(!id){toast('最多设置6位说话人',true);return;}const host=$('#speakerRows');if($('.empty-state',host))host.innerHTML='';const row=document.createElement('div');row.className='speaker-row';row.dataset.speakerId=id;row.innerHTML=`<span class="speaker-tag">${esc(id)}</span><label class="field">角色姓名<input data-speaker-name maxlength="80" placeholder="例如：刘亮帆" value="${esc(data.name||'')}"></label><label class="field">年龄<input data-speaker-age type="number" min="1" max="120" value="${data.age?Number(data.age):''}" placeholder="岁"></label><label class="field">性别<select data-speaker-gender><option value="">选择</option><option ${data.gender==='女'?'selected':''}>女</option><option ${data.gender==='男'?'selected':''}>男</option><option ${data.gender==='未指定'?'selected':''}>未指定</option></select></label><label class="field">声线<select data-speaker-voice><option value="">选择声线</option><option ${data.voice==='女童声'?'selected':''}>女童声</option><option ${data.voice==='男童声'?'selected':''}>男童声</option><option ${data.voice==='成年女声'?'selected':''}>成年女声</option><option ${data.voice==='成年男声'?'selected':''}>成年男声</option><option ${data.voice==='低沉男声'?'selected':''}>低沉男声</option><option ${data.voice==='清亮女声'?'selected':''}>清亮女声</option><option ${data.voice==='按角色描述'?'selected':''}>按角色描述</option></select></label><button class="mini-action speaker-remove" type="button">删除</button>`;$('.speaker-remove',row).addEventListener('click',()=>{row.remove();if(!$('.speaker-row'))host.innerHTML='<div class="empty-state compact">尚未添加说话人</div>';refreshLineSpeakerOptions();composePromptPreview();});host.appendChild(row);refreshLineSpeakerOptions();composePromptPreview();}
  function addDialogueRow(data={}){if(!$('.speaker-row')){addSpeakerRow();if(!$('.speaker-row'))return;}const host=$('#dialogueRows');if($('.empty-state',host))host.innerHTML='';const row=document.createElement('div');row.className='dialogue-row';row.innerHTML=`<label class="field">说话人<select data-line-speaker></select></label><label class="field dialogue-shot-field">镜头动作（可选）<input data-line-shot maxlength="160" placeholder="例如：只拍姐姐正脸，弟弟闭嘴聆听" value="${esc(data.shot||'')}"></label><label class="field dialogue-text-field">逐字台词<textarea data-line-text rows="2" maxlength="500" placeholder="只填要念出的原句"></textarea></label><button class="mini-action dialogue-remove" type="button">删除</button>`;$('[data-line-text]',row).value=data.text||'';$('.dialogue-remove',row).addEventListener('click',()=>{row.remove();if(!$('.dialogue-row'))host.innerHTML='<div class="empty-state compact">每句台词单独指定说话人</div>';composePromptPreview();});host.appendChild(row);refreshLineSpeakerOptions();if(data.speaker_id)$('[data-line-speaker]',row).value=data.speaker_id;composePromptPreview();}
  function restoreSpeakerPlan(plan){$('#speakerRows').innerHTML='';$('#dialogueRows').innerHTML='';(plan&&plan.speakers||[]).forEach(s=>addSpeakerRow(s));(plan&&plan.lines||[]).forEach(line=>addDialogueRow(line));if(!$('.speaker-row'))$('#speakerRows').innerHTML='<div class="empty-state compact">尚未添加说话人</div>';if(!$('.dialogue-row'))$('#dialogueRows').innerHTML='<div class="empty-state compact">每句台词单独指定说话人</div>';composePromptPreview();}
  function syncGuideWorkflowUi(){const json=workflowDraft?JSON.stringify(workflowDraft):'';const guided=json.includes('{{GUIDE_FRAME_INDEX}}')&&json.includes('{{IMAGE_2}}');$('#guideFrameSettings').classList.toggle('hidden',!guided);$('#continuityGuideNote').classList.toggle('hidden',!guided);if(guided){$('#imageFieldOptional').textContent='必需 · 2张完整画面';$('#imageUploadTitle').textContent='选择首帧和中段锚点';$('#imageUploadHelp').textContent='第1张为首帧；第2张为指定秒数的完整构图关键帧';}else if($('#taskType').value==='video'){$('#imageFieldOptional').textContent='可选 · 支持多张';$('#imageUploadTitle').textContent='添加参考图片';$('#imageUploadHelp').textContent='JPG / PNG / WebP · 可不上传；视频工作流可使用 {{IMAGE_1}}、{{IMAGE_2}} 等';}return guided;}
  $('#addSpeaker').addEventListener('click',()=>addSpeakerRow());$('#addDialogueLine').addEventListener('click',()=>addDialogueRow());
  $('#speakerRows').addEventListener('input',()=>{refreshLineSpeakerOptions();composePromptPreview();});$('#speakerRows').addEventListener('change',()=>{refreshLineSpeakerOptions();composePromptPreview();});
  $('#dialogueRows').addEventListener('input',composePromptPreview);$('#dialogueRows').addEventListener('change',composePromptPreview);
  function composePromptPreview(){
    const language=$('#language').value,emotion=$('#emotion').value,speed=$('#speed').value,shot=$('#shotMode').value,camera=$('#camera').value,transition=$('#transition').value,style=$('#visualStyle').value,identity=$('#identity').value,background=$('#backgroundPeople').value,audio=$('#audioPolicy').value;
    const speakerLock=language==='无对白'||audio==='无对白，仅保留环境/背景声'?'':'\n说话人身份与声线锁定：提示词明确的角色姓名、身份、年龄、性别与声线为固定绑定；每句对白只由标注的角色说出，不得串角或互换。男角色使用男声，女角色使用女声；未成年角色使用符合其年龄的童声。S1/S2等说话人标签仅为制作指令，不得念出。只说明确写出的台词，不补台词。';
    const dialogue=language==='无对白'||audio==='无对白，仅保留环境/背景声'?'无任何人物对白或人声；保留自然环境声与背景声。':`对白语言：${language}；情绪：${emotion}；语速：${speed}。仅演绎提示词明确写出的台词；最后一句结束后闭口，不再说话或发出人声，继续保留环境声与背景声。${speakerLock}`;
    const shotInstruction=shot==='一镜到底（默认）'?'一镜到底，连续自然，不自行添加转场或镜头切换。':'严格按提示词中的逐镜头时间轴执行；不得额外增加镜头或转场。';
    const transitionInstruction=transition==='无转场（默认）'?'不添加转场。':`只允许指定的“${transition}”，不得自行增加其他转场。`;
    const silent=language==='无对白'||audio==='无对白，仅保留环境/背景声';
    const planText=silent?'':speakerPlanText(collectSpeakerPlan()),prop=$('#propContinuity').value.trim(),guided=syncGuideWorkflowUi();
    const propText=prop?`\n关键道具颜色连续性：${prop}。跨镜头保持同一物品的外形、材质和颜色，不重绘、不变色；关键帧参考优先。`:'';
    const guideText=guided?`\n关键帧锚定：使用上传的第2张完整场景参考图，在约 ${Number($('#guideFrameSeconds').value||7.5)} 秒的位置保持人物、环境和关键道具构图及颜色一致。`:'';
    const body=$('#prompt').value.trim();$('#fullPromptPreview').value=body?(isOfficialH3Prompt(body)?body:`${body}\n\n导演控制：\n${dialogue}${planText}${propText}${guideText}\n镜头结构：${shotInstruction}\n机位与运镜：${camera}。\n转场：${transitionInstruction}\n影像风格：${style}。\n人物一致性：${identity}；面部五官清晰稳定、眼睛自然，不变脸、不畸形。\n背景人物：${background}；避免人物融合、复制或突然运动。\n画面规格：${$('#resolution').value}；目标时长：${Number($('#duration').value)} 秒。\n禁止字幕、标题、招牌、海报、屏幕及背景中任何可读文字；动作克制自然。`):'';
    $('#negativePreview').textContent=$('#negative').value.trim()||'未填写';
  }
  ['prompt','negative','language','emotion','speed','resolution','duration','shotMode','camera','transition','visualStyle','identity','backgroundPeople','audioPolicy','propContinuity','guideFrameSeconds'].forEach(id=>$('#'+id).addEventListener('input',composePromptPreview));
  composePromptPreview();
  $('#creativePreset').addEventListener('change',e=>{
    const preset=creativePresets[e.target.value];
    $('#creativePresetNote').textContent=preset?`${preset.title}：${preset.note} 仍需另选 ComfyUI API 工作流。`:'创作预设只填入提示词与导演参数；下方仍需选择已导入的 ComfyUI API 工作流才能提交任务。';
    $('#cctvOsdFields').classList.toggle('hidden',e.target.value!=='ancient_cctv');
  });
  $('#applyCreativePreset').addEventListener('click',()=>{
    const id=$('#creativePreset').value,preset=creativePresets[id];
    if(!preset){toast('请先选择一种创作模板',true);return;}
    if($('#prompt').value.trim()&&!confirm(`套用“${preset.title}”会替换当前整体提示词和负向提示词，是否继续？`))return;
    $('#prompt').value=preset.prompt;
    $('#negative').value=preset.negative;
    if(preset.propContinuity)$('#propContinuity').value=preset.propContinuity;
    if(preset.speakerPlan)restoreSpeakerPlan(preset.speakerPlan);
    if(id==='ancient_cctv'){
      setOsdClock('',{});
      $('#osdCameraLabel').value='码头右侧机位';
      $('#osdAdLabel').value='凯尔电脑';
      $('#cctvOsdFields').classList.remove('hidden');
    }
    Object.entries(preset.settings||{}).forEach(([id,value])=>{
      const select=$('#'+id);if(!select)return;
      const option=Array.from(select.options).find(o=>o.value===value||o.text===value);
      if(option)select.value=option.value;
    });
    composePromptPreview();
    $('#prompt').focus();
    toast(`${preset.title}已套用${id==='face_refine'?'；请确认 API 工作流含 FaceRefine 节点和模型':''}`);
  });
  async function request(action, options={}) {
    const headers=Object.assign({}, options.headers||{});
    if (csrf && options.method && options.method !== 'GET') headers['X-CSRF-Token']=csrf;
    if (options.body && !(options.body instanceof FormData)) headers['Content-Type']='application/json';
    const res=await fetch(API+action,Object.assign({credentials:'same-origin'},options,{headers}));
    const type=res.headers.get('content-type')||'';
    if(type.includes('application/json')) { const data=await res.json(); if(!res.ok) throw new Error(data.error||('HTTP '+res.status)); return data; }
    if(!res.ok) throw new Error('HTTP '+res.status);
    return res;
  }
  async function init() {
    syncTaskTypeUI();
    try {
      const token=await fetch(API+'csrf',{credentials:'same-origin'}).then(r=>r.json()); csrf=token.csrf;
      const me=await request('me');
      if(me.authenticated) showApp(); else showLogin();
    } catch(e) { showLogin(); toast('后台暂不可用：请先配置数据库并创建管理员',true); }
  }
  function showLogin(){ $('#app').classList.add('hidden'); $('#login').classList.remove('hidden'); }
  async function showApp(){ $('#login').classList.add('hidden'); $('#app').classList.remove('hidden'); await Promise.allSettled([loadDashboard(),loadTemplates(),loadTasks(),loadVoices(),loadCarryTasks(),loadSceneRuns(),loadV2Scheduler()]); }

  $('#loginForm').addEventListener('submit', async e=>{
    e.preventDefault(); const formEl=e.currentTarget; const form=new FormData(formEl); const btn=$('button[type=submit]',formEl); btn.disabled=true;
    try { const r=await request('login',{method:'POST',body:JSON.stringify({username:form.get('username'),password:form.get('password')})});csrf=r.csrf; formEl.reset(); showApp(); }
    catch(err){toast(err.message,true);} finally{btn.disabled=false;}
  });
  $('#logout').addEventListener('click',async()=>{try{await request('logout',{method:'POST',body:'{}'});showLogin();}catch(e){toast(e.message,true);}});

  $('#nav').addEventListener('click',e=>{const b=e.target.closest('[data-page]');if(!b)return;goto(b.dataset.page);});

  ['pwTaskMode','pwDurationMode','pwDurationCustom','pwResolution','pwAspect','pwFinalShot'].forEach(id=>{const el=$('#'+id);if(el)el.addEventListener('input',syncWorkshopUi);if(el)el.addEventListener('change',syncWorkshopUi);});
  if($('#pwGenerate'))$('#pwGenerate').addEventListener('click',generateWorkshopPrompt);
  if($('#pwCopy'))$('#pwCopy').addEventListener('click',copyWorkshopPreview);
  if($('#pwFillWorkspace'))$('#pwFillWorkspace').addEventListener('click',fillWorkshopToWorkspace);
  syncWorkshopUi();

  document.addEventListener('click',e=>{const b=e.target.closest('[data-goto]');if(b)goto(b.dataset.goto);});

  function isOfficialH3Prompt(text){
    const t=String(text||'').trim();
    if(!t)return false;
    return /integrated_multimodal_description\s*:/.test(t)
      || /subject_definitions\s*:/.test(t)
      || /^How the reference pictures align with the target video/.test(t)
      || /^For the target video, at 0\.00 seconds into the target video/.test(t);
  }
  function workshopDurationSeconds(){
    const mode=$('#pwDurationMode')&&$('#pwDurationMode').value;
    if(!mode)return 7.5;
    if(mode==='custom'){
      const n=Number($('#pwDurationCustom').value);
      return Number.isFinite(n)&&n>0?n:7.5;
    }
    const n=Number(mode);
    return Number.isFinite(n)&&n>0?n:7.5;
  }
  function workshopDurationLabel(sec){return Number(sec).toFixed(2);}
  function syncWorkshopUi(){
    if(!$('#pwTaskMode'))return;
    const mode=$('#pwTaskMode').value;
    const isRef=mode==='Ref2VA';
    $('#pwBaseFields').classList.toggle('hidden',isRef);
    $('#pwRefFields').classList.toggle('hidden',!isRef);
    const needsFrames=mode==='I2VA'||mode==='FL2VA'||mode==='L2VA';
    $('#pwKeyframeNote').textContent=needsFrames
      ?'首尾帧 / 关键帧请在工作台上传图片；这里只生成对齐句与官方字段骨架。'
      :(mode==='Ref2VA'?'多参考素材请在工作台或工作流里准备；这里先生成六段标题骨架。':'文生模式不需要对齐句；直接生成三字段正文。');
    const custom=$('#pwDurationMode').value==='custom';
    $('#pwDurationCustomWrap').classList.toggle('hidden',!custom);
    const dur=workshopDurationLabel(workshopDurationSeconds());
    $('#pwMetaLine').textContent=`规格备注：${$('#pwResolution').value} · ${$('#pwAspect').value} · ${dur} 秒 · ${mode}（备注不写入提示词正文）`;
  }
  function buildOfficialPromptFromWorkshop(){
    const mode=$('#pwTaskMode').value;
    const dur=workshopDurationLabel(workshopDurationSeconds());
    const shotN=Math.max(1, Math.floor(Number($('#pwFinalShot').value)||1));
    const short=$('#pwShortPrompt').value.trim();
    const dialogue=$('#pwDialogue').value.trim();
    if(mode==='Ref2VA'){
      const seed=short||'[describe subjects, actions, and retained reference details in English]';
      let subject=$('#pwSubjectDefs').value.trim()||'[define reference labels in English; keep labels consistent]';
      let summary=$('#pwSummary').value.trim()||seed;
      let retention=$('#pwRetention').value.trim()||'[state what must be retained vs rewritten, in English]';
      let detailed=$('#pwDetailed').value.trim()||`[Shot 1] ${seed}`;
      if(dialogue&&!detailed.includes(dialogue)) detailed+=` Dialogue/lyrics/on-screen text (preserve original language): ${dialogue}`;
      let sound=$('#pwRefSoundscape').value.trim()||'[ambient and physical action sounds in English; N/A only for complete silence]';
      let music=$('#pwRefMusic').value.trim()||'[non-diegetic music instrumentation/tempo in English, or N/A]';
      return [
        'subject_definitions:',
        subject,
        '',
        'summary:',
        summary,
        '',
        'retention_analysis:',
        retention,
        '',
        'detailed_description:',
        detailed,
        '',
        'overall_soundscape:',
        sound,
        '',
        'non_diegetic_music:',
        music
      ].join('\n');
    }
    let desc=$('#pwIntegrated').value.trim();
    let sound=$('#pwSoundscape').value.trim();
    let music=$('#pwMusic').value.trim();
    const emptyBody=!desc&&!sound&&!music;
    if(!desc){
      const seed=short||'[describe visuals, actions, camera, and diegetic audio in English]';
      desc=`[Shot 1] ${seed}`;
    }
    if(dialogue&&!desc.includes(dialogue)){
      desc+=` Dialogue/lyrics/on-screen text (preserve original language): ${dialogue}`;
    }
    if(!sound) sound=emptyBody?'[ambient and physical action sounds in English; use N/A only for complete silence]':'N/A';
    if(!music) music=emptyBody?'[non-diegetic music instrumentation/tempo in English, or N/A]':'N/A';
    const body=`integrated_multimodal_description: ${desc}\n\noverall_soundscape: ${sound}\n\nnon_diegetic_music: ${music}`;
    let align='';
    if(mode==='I2VA'){
      align='For the target video, at 0.00 seconds into the target video, <Picture 1> (from [Shot 1]) is fully referenced.';
    }else if(mode==='FL2VA'){
      align=`How the reference pictures align with the target video — Picture 1 (from Shot 1) aligns with the 0.00-second mark of the target video; Picture 2 (from Shot ${shotN}) aligns with the ${dur}-second mark of the target video.`;
    }else if(mode==='L2VA'){
      align=`How the reference pictures align with the target video — <Picture 1> (from [Shot ${shotN}]) aligns with the ${dur}-second mark of the target video.`;
    }
    return align?`${align}\n\n${body}`:body;
  }
  function generateWorkshopPrompt(){
    syncWorkshopUi();
    const text=buildOfficialPromptFromWorkshop();
    $('#pwFullPreview').value=text;
    const mode=$('#pwTaskMode').value;
    if(mode!=='Ref2VA'){
      // mirror editable fields from generated draft when user left them blank
      const m=text.match(/integrated_multimodal_description:\s*([\s\S]*?)\n\noverall_soundscape:/);
      const s=text.match(/overall_soundscape:\s*([\s\S]*?)\n\nnon_diegetic_music:/);
      const u=text.match(/non_diegetic_music:\s*([\s\S]*)$/);
      if(m&&!$('#pwIntegrated').value.trim())$('#pwIntegrated').value=m[1].trim();
      if(s&&!$('#pwSoundscape').value.trim())$('#pwSoundscape').value=s[1].trim();
      if(u&&!$('#pwMusic').value.trim())$('#pwMusic').value=u[1].trim();
    }
    toast('已生成官方结构提示词草稿（正文请用英文补全）');
  }
  async function copyWorkshopPreview(){
    const text=$('#pwFullPreview').value.trim();
    if(!text){toast('请先生成预览',true);return;}
    try{
      await navigator.clipboard.writeText(text);
      toast('已复制完整预览');
    }catch(err){
      $('#pwFullPreview').focus();$('#pwFullPreview').select();
      toast('无法自动复制，请手动 Ctrl+C',true);
    }
  }
  function selectDetailText(target){
    if(!target)return;
    try{
      const selection=window.getSelection();
      const range=document.createRange();
      range.selectNodeContents(target);
      selection.removeAllRanges();
      selection.addRange(range);
    }catch(e){}
  }
  async function copyDetailText(text,selectionTarget){
    const value=String(text||'').trim();
    if(!value){toast('没有可复制的内容',true);return false;}
    if(navigator.clipboard&&window.isSecureContext){
      try{await navigator.clipboard.writeText(value);return true;}catch(e){}
    }
    const field=document.createElement('textarea');
    field.value=value;field.readOnly=true;field.setAttribute('aria-hidden','true');
    field.style.cssText='position:fixed;left:-9999px;top:0;width:1px;height:1px;font-size:16px;opacity:0';
    document.body.appendChild(field);
    field.focus({preventScroll:true});field.select();field.setSelectionRange(0,field.value.length);
    let copied=false;
    try{copied=document.execCommand('copy');}catch(e){}
    field.remove();
    if(!copied&&selectionTarget)selectDetailText(selectionTarget);
    return copied;
  }
  function detailAction(label,onClick){
    const button=document.createElement('button');
    button.type='button';button.className='detail-copy-button';button.textContent=label;
    button.addEventListener('click',onClick);
    return button;
  }
  function attachTaskDetailCopyTools(){
    const detail=$('#taskDetail');
    const grid=detail.querySelector('.detail-grid');
    if(grid){
      const cells=Array.from(grid.querySelectorAll('.detail-cell'));
      const toolbar=document.createElement('div');toolbar.className='detail-copy-toolbar';
      const copyAll=detailAction('复制全部参数',async()=>{
        const text=cells.map(cell=>`${cell.querySelector('small')?.innerText?.trim()||''}：${cell.querySelector('b')?.innerText?.trim()||''}`).filter(line=>!line.endsWith('：')).join('\n');
        const ok=await copyDetailText(text,grid);toast(ok?'已复制全部任务参数':'已选中参数；请使用手机菜单复制',!ok);
      });
      const selectAll=detailAction('全选参数',()=>{selectDetailText(grid);toast('已全选参数，可长按后使用手机菜单复制');});
      toolbar.append(copyAll,selectAll);grid.before(toolbar);
      cells.forEach(cell=>{
        const value=cell.querySelector('b');if(!value)return;
        value.classList.add('detail-selectable');
        const tools=document.createElement('div');tools.className='detail-cell-tools';
        const label=cell.querySelector('small')?.innerText?.trim()||'参数';
        tools.appendChild(detailAction('复制',async()=>{
          const ok=await copyDetailText(value.innerText||value.textContent,value);
          toast(ok?`已复制${label}`:`已选中${label}；请使用手机菜单复制`,!ok);
        }));
        cell.appendChild(tools);
      });
    }
    detail.querySelectorAll('.detail-block pre').forEach((pre,index)=>{
      if(pre.closest('#taskTimeline'))return;
      pre.classList.add('detail-selectable');
      const toolbar=document.createElement('div');toolbar.className='detail-copy-toolbar';
      const title=pre.closest('.detail-block')?.querySelector('h3')?.innerText?.trim()||'内容';
      toolbar.append(
        detailAction('复制',async()=>{const ok=await copyDetailText(pre.innerText||pre.textContent,pre);toast(ok?`已复制${title}`:`已选中内容；请使用手机菜单复制`,!ok);}),
        detailAction('全选',()=>{selectDetailText(pre);toast(`已全选${title}，可长按后使用手机菜单复制`);})
      );
      pre.before(toolbar);
    });
  }
  function fillWorkshopToWorkspace(){
    const text=($('#pwFullPreview').value.trim()||buildOfficialPromptFromWorkshop()).trim();
    if(!text){toast('请先生成官方结构提示词',true);return;}
    $('#pwFullPreview').value=text;
    const res=$('#pwResolution').value;
    const resEl=$('#resolution');
    if(resEl){
      const opt=Array.from(resEl.options).find(o=>o.value===res&&!o.disabled);
      if(opt)resEl.value=res;
    }
    // Do not force workspace duration: workspace options are 6/8/15 and keep their own default.
    $('#prompt').value=text;
    composePromptPreview();
    // Prefer the official structure for submission preview even if director fields exist.
    if(isOfficialH3Prompt(text))$('#fullPromptPreview').value=text;
    const review=document.querySelector('details.prompt-review');
    if(review)review.open=true;
    goto('workspace');
    try{$('#prompt').scrollIntoView({behavior:'smooth',block:'center'});}catch(e){}
    $('#prompt').focus({preventScroll:true});
    toast('已填入工作台：官方结构提示词');
  }

  function goto(page){
    $$('.nav-item').forEach(b=>b.classList.toggle('active',b.dataset.page===page));
    $$('.page').forEach(p=>p.classList.toggle('active',p.id==='page-'+page));
    $('#crumb').textContent=({workspace:'工作台','prompt-workshop':'提示词工坊',scenes:'穿场景',workflows:'工作流模板',tasks:'任务档案',voices:'音色档案',media:'素材库',settings:'系统与硬件'})[page]||'工作台';
    if(page==='tasks')loadTasks();if(page==='workflows')loadTemplates();if(page==='voices')loadVoices();if(page==='media')loadMediaAssets();if(page==='settings')loadDashboard();if(page==='workspace')loadCarryTasks();if(page==='scenes')loadSceneRuns();
  }
  $('#refresh').addEventListener('click',()=>refreshAll());
  $('#refreshTasks').addEventListener('click',()=>loadTasks());
  async function refreshAll(){await Promise.allSettled([loadDashboard(),loadTasks(),loadTemplates(),loadV2Scheduler()]);toast('状态已刷新');}

  async function loadV2Scheduler(){
    const hosts=[$('#v2SchedulerLive'),$('#v2SchedulerArchive')].filter(Boolean);
    if(!hosts.length)return;
    try{
      const response=await fetch('v2queue.php?partial=live',{credentials:'same-origin',cache:'no-store'});
      if(!response.ok||response.redirected)throw new Error('登录状态或队列接口不可用');
      const html=await response.text();
      hosts.forEach(host=>host.innerHTML=html);
    }catch(err){
      hosts.forEach(host=>host.innerHTML='<div class="empty-state">v2 队列读取失败：'+esc(err.message)+'</div>');
    }
  }
  async function loadDashboard(){
    try{
      const d=await request('dashboard');
      const badge=$('#comfyBadge');badge.classList.toggle('online',d.comfy_online);badge.classList.toggle('offline',!d.comfy_online);badge.innerHTML='<i></i>'+ (d.comfy_online?'ComfyUI 在线':'ComfyUI 离线');
      $('#serviceText').textContent=d.comfy_online?'服务可连接':'服务不可连接';
      $('#settingsComfy').textContent=d.comfy_online?'ComfyUI 在线':'ComfyUI 离线';
      $('#settingsComfyUrl').textContent=d.comfy_url||'未配置';
      $('#settingsComfyLink').href=(d.comfy_url||'http://localhost:8188').replace(/\/$/,'')+'/';
      $('#settingsOutput').textContent=d.output_dir||'未配置';
      $('#gpuRecommendation').textContent=d.gpu_recommendation||'没有可用建议';
      renderProductionGate(d.production_gate);
      $('#settingsTts').textContent=d.tts_configured?'在线 · 按需加载模型':'离线';
      const counts={};(d.stats||[]).forEach(x=>counts[x.status]=Number(x.n));
      $('#runningCount').textContent=(counts.running||0)+(counts.queued||0)+(counts.submitting||0);$('#totalCount').textContent=Object.values(counts).reduce((a,b)=>a+b,0);
      gpuDevices=d.gpus||[];renderGpuCards();
      const sg=$('#settingsGpuList');if(sg)sg.innerHTML=gpuDevices.length?gpuDevices.map((g,i)=>`<div class="settings-gpu"><b>GPU${g.index??i} · ${esc(g.vendor||'GPU')}</b><span>${esc(g.name||'未知型号')} · ${g.memory_total?esc(g.memory_total)+' MiB':'显存信息未读到'}</span></div>`).join(''):'<div class="settings-gpu"><b>未检测到 GPU</b><span>ComfyUI 在线后检查 nvidia-smi / amd-smi / ROCm。</span></div>';
    }catch(e){$('#serviceText').textContent='检查失败';const b=$('#comfyBadge');b.classList.add('offline');b.innerHTML='<i></i>ComfyUI 未连接';}
  }
  function renderProductionGate(gate){
    const el=$('#productionGate'); if(!el) return;
    const open=!gate || gate.open!==false;
    const reasons=(gate && gate.reasons || []).filter(Boolean);
    el.classList.toggle('blocked', !open);
    el.innerHTML=open
      ? '<b>可以提交</b><span>一次只跑一条。单段最多 15 秒。这张卡用 320P 或 540P。口播默认先出无字幕画面。成片后到任务里勾选验收。</span>'
      : `<b>现在不能提交</b><span>${esc(reasons.join(' '))}</span>`;
  }
  function renderGpuCards(){
    const host=$('#gpuSummary');if(!host)return;
    if(!gpuDevices.length){host.innerHTML='<div class="gpu-empty">ComfyUI 实例 · 8188 <span>未读取到 GPU 遥测；请检查 nvidia-smi 或 amd-smi。</span></div>';return;}
    host.innerHTML=gpuDevices.map((g,i)=>`<article class="gpu-card"><div class="gpu-card-head"><span class="gpu-port">8188</span><b>GPU${g.index??i} · ${esc(g.name||g.vendor||'GPU')}</b><span class="gpu-util">${g.utilization!==null&&g.utilization!==''?esc(g.utilization)+'%':'—'}</span></div><div class="gpu-metrics"><div><small>温度</small><b>${g.temperature!==null&&g.temperature!==''?esc(g.temperature)+'°C':'—'}</b></div><div><small>风扇</small><b>${g.fan!==null&&g.fan!==''?esc(g.fan)+'%':'—'}</b></div><div><small>功耗</small><b>${g.power!==null&&g.power!==''?esc(g.power)+' W':'—'}${g.power_limit?` <i>/ ${esc(g.power_limit)} W</i>`:''}</b></div><div><small>显存</small><b>${g.memory_used!==null&&g.memory_total!==null?`${esc(g.memory_used)} / ${esc(g.memory_total)} MiB`:'—'}</b></div></div></article>`).join('');
  }

  async function loadTemplates(){
    try{const d=await request('templates');templates=d.items||[];renderTemplateSelect();renderTemplateGrid();renderProductionTemplates();}
    catch(e){$('#workflowGrid').innerHTML=`<div class="empty-state">无法读取模板：${esc(e.message)}</div>`;}
  }
  function renderProductionTemplates(){
    const select=$('#productionTemplate'); if(!select) return;
    const old=select.value;
    const videos=templates.filter(t=>(t.category||'video')==='video');
    select.innerHTML='<option value="">选择带首帧的视频工作流</option>'+videos.map(t=>`<option value="${t.id}">${esc(t.name)}</option>`).join('');
    if(old && videos.some(t=>String(t.id)===old)) select.value=old;
  }
  function renderTemplateSelect(){
    const select=$('#templateSelect'),old=select.value,category=$('#taskType').value==='video'?'video':$('#taskType').value;
    const compatible=templates.filter(t=>(t.category||'video')===category);
    select.innerHTML=`<option value="">${compatible.length?'选择此类型工作流':'此类型工作流尚未导入'}</option>`+compatible.map(t=>`<option value="${t.id}">${esc(t.name)}</option>`).join('');
    if(old && compatible.some(t=>String(t.id)===old))select.value=old;else if(old){workflowDraft=null;workflowDraftTemplateId='';workflowDraftName='';}
  }
  function syncTaskTypeUI(){
    const type=$('#taskType').value,isVideo=type==='video',isI2I=type==='image_to_image';
    $$('.video-only-control').forEach(el=>el.classList.toggle('hidden',!isVideo));
    $('#imageSettings').classList.toggle('hidden',isVideo);$('#denoiseField').classList.toggle('hidden',!isI2I);
    $('#panelTaskLabel').textContent=isVideo?'VIDEO STUDIO':(isI2I?'IMAGE TO IMAGE':'TEXT TO IMAGE');
    $('#promptLabel').textContent=isVideo?'整体提示词':'图片生成提示词';
    $('#prompt').placeholder=isVideo?'描述人物、场景、动作、镜头和声音……\n\n例如：一镜到底，固定机位，人物自然交谈，柔和的窗边光。画面不要字幕，不出现中文或其他可读文字。':'描述要生成的画面主体、构图、光线、风格和细节。';
    $('#promptHelp').textContent=isVideo?'任务提交后会保存提示词和完整工作流快照，方便复盘与重跑。':'使用本机 Z-Image Turbo INT8；图片任务与视频任务共用同一队列，避免 GPU 冲突。';
    $('#imageFieldTitle').textContent=isVideo?'关键帧参考图':'参考图片';
    $('#imageFieldOptional').textContent=isVideo?'可选 · 支持多张':(isI2I?'必需 · 仅一张':'不适用');
    $('#imageUploadTitle').textContent=isVideo?'添加参考图片':(isI2I?'选择待重绘图片':'视频以外无需上传图片');
    $('#imageUploadHelp').textContent=isVideo?'JPG / PNG / WebP · 可不上传；视频工作流可使用 {{IMAGE_1}}、{{IMAGE_2}} 等':(isI2I?'JPG / PNG / WebP · 上传一张作为图生图输入':'文生图不需要上传图片');
    $('#images').multiple=isVideo;$('#images').required=isI2I;$('#images').disabled=type==='text_to_image';
    if(!isVideo){$('#creativePreset').value='';$('#cctvOsdFields').classList.add('hidden');}
    renderTemplateSelect();syncGuideWorkflowUi();
  }
  $('#taskType').addEventListener('change',()=>{selectedImages=[];pendingImageNames=[];$('#images').value='';$('#imageList').innerHTML='';workflowDraft=null;workflowDraftTemplateId='';workflowDraftName='';syncTaskTypeUI();});
  function renderTemplateGrid(){
    const grid=$('#workflowGrid');
    if(!templates.length){grid.innerHTML='<div class="empty-state">还没有导入模板。请从 ComfyUI 导出 API 格式工作流 JSON，再点击右上角导入。</div>';return;}
    grid.innerHTML=templates.map((t,i)=>`<article class="workflow-card" data-template="${t.id}"><div class="workflow-card-top"><span class="workflow-icon">${i%3===0?'◈':i%3===1?'▧':'✦'}</span><span class="workflow-category">${esc(t.category||'video').toUpperCase()}</span></div><h3>${esc(t.name)}</h3><p>${esc(t.description||'已保存的 ComfyUI API 工作流，可查看完整 JSON 并直接用于任务生成。')}</p><div class="workflow-card-foot"><span>更新于 ${esc(fmtDate(t.updated_at))}</span><span>打开 ↗</span></div></article>`).join('');
    $$('.workflow-card').forEach(el=>el.addEventListener('click',()=>openTemplate(el.dataset.template)));
  }
  $('#templateSelect').addEventListener('change',async e=>{
    if(!e.target.value)return;
    try{const r=await request('template&id='+encodeURIComponent(e.target.value));workflowDraft=JSON.parse(r.item.workflow_json);workflowDraftTemplateId=String(r.item.id);workflowDraftName=r.item.name;workflowCategory=r.item.category||'video';$('#workflowJson').value=JSON.stringify(workflowDraft,null,2);$('#workflowMeta').textContent=r.item.name+' · '+r.item.category;$('#workflowDialogTitle').textContent='当前任务工作流';$('#saveTemplate').dataset.id='';syncGuideWorkflowUi();composePromptPreview();}
    catch(err){toast(err.message,true);}
  });
  $('#openWorkflow').addEventListener('click',()=>{
    const id=$('#templateSelect').value;
    if(workflowDraft&&(!id||workflowDraftTemplateId===String(id))){$('#workflowDialogTitle').textContent=workflowDraftName||'任务工作流副本';$('#workflowMeta').textContent='当前工作台工作流草稿 · 修改后直接用于下一次提交';$('#workflowJson').value=JSON.stringify(workflowDraft,null,2);$('#saveTemplate').dataset.id='';$('#workflowDialog').showModal();}
    else if(id)openTemplate(id);else{ $('#workflowDialogTitle').textContent='当前任务工作流';$('#workflowMeta').textContent='先选择模板，或导入新的 API 格式工作流。';$('#workflowJson').value='';$('#saveTemplate').dataset.id='';$('#workflowDialog').showModal(); }
  });
  async function openTemplate(id){try{const r=await request('template&id='+encodeURIComponent(id));const t=r.item;workflowDraft=JSON.parse(t.workflow_json);workflowDraftTemplateId=String(t.id);workflowDraftName=t.name;workflowCategory=t.category||'video';$('#workflowDialogTitle').textContent=t.name;$('#workflowMeta').textContent=`${t.category} · 最近修改 ${fmtDate(t.updated_at)}`;$('#workflowJson').value=JSON.stringify(workflowDraft,null,2);$('#saveTemplate').dataset.id=t.id;$('#workflowDialog').showModal();}catch(e){toast(e.message,true);}}
  $('#workflowJson').addEventListener('input',e=>{try{workflowDraft=JSON.parse(e.target.value);syncGuideWorkflowUi();composePromptPreview();}catch(err){}});
  $('#newTemplate').addEventListener('click',()=>{
    $('#workflowDialogTitle').textContent='导入 API 工作流';workflowCategory=$('#taskType').value;$('#workflowMeta').innerHTML='填写模板名称与类型，再粘贴 JSON 或选择导出的文件。<br><select id="templateCategory" style="margin-top:10px;height:36px;background:#111a1b;border:1px solid #354446;color:#e2ebe6;border-radius:7px;padding:0 10px"><option value="video">视频工作流</option><option value="text_to_image">文生图工作流</option><option value="image_to_image">图生图工作流</option></select> <label class="mini-action" style="cursor:pointer">选择 JSON 文件<input id="workflowFile" type="file" accept=".json,application/json" hidden></label><br><input id="templateName" placeholder="工作流名称" style="margin-top:10px;width:min(340px,100%);height:34px;background:#111a1b;border:1px solid #354446;color:#e2ebe6;border-radius:7px;padding:0 10px">';$('#workflowJson').value='';$('#saveTemplate').dataset.id='';$('#workflowDialog').showModal();$('#templateCategory').value=workflowCategory;
    setTimeout(()=>{const f=$('#workflowFile');if(f)f.addEventListener('change',async()=>{try{$('#workflowJson').value=JSON.stringify(JSON.parse(await f.files[0].text()),null,2);if(!$('#templateName').value)$('#templateName').value=f.files[0].name.replace(/\.json$/i,'');}catch(e){toast('JSON 文件格式错误',true);}});},0);
  });
  $('#saveTemplate').addEventListener('click',async()=>{
    try{const workflow=JSON.parse($('#workflowJson').value);workflowDraft=workflow;const existing=$('#saveTemplate').dataset.id;let name=$('#templateName')?.value||$('#workflowDialogTitle').textContent;
      if(existing){name=$('#workflowDialogTitle').textContent;}
      if(!name||name==='导入 API 工作流'||name==='当前任务工作流')name=prompt('给这个工作流起个名字：')||'';
      if(!name)return;
      const category=$('#templateCategory')?.value||workflowCategory;
      await request('template',{method:'POST',body:JSON.stringify({id:existing||undefined,name,category,description:'通过 H3 Studio 导入的 ComfyUI API 工作流。',workflow})});
      $('#workflowDialog').close();await loadTemplates();toast('工作流模板已保存');
    }catch(e){toast(e instanceof SyntaxError?'工作流 JSON 格式错误':e.message,true);}
  });

  $('#images').addEventListener('change',e=>{
    selectedImages=Array.from(e.target.files||[]);if($('#taskType').value==='image_to_image'&&selectedImages.length>1){selectedImages=selectedImages.slice(0,1);toast('图生图只能选择一张图片');}
    $('#imageList').innerHTML=selectedImages.map((f,i)=>f.type.startsWith('image/')?`<img class="image-thumb" src="${URL.createObjectURL(f)}" title="${esc(f.name)}">`:`<span class="image-file">${i+1}. ${esc(f.name)}</span>`).join('');
  });
  $('#submitTask').addEventListener('click',async()=>{
    const promptText=$('#prompt').value.trim(),templateId=$('#templateSelect').value;
    const taskType=$('#taskType').value;
    const guidedWorkflow=syncGuideWorkflowUi();const plan=collectSpeakerPlan();const rawDialogueRows=$$('.dialogue-row').filter(row=>$('[data-line-text]',row).value.trim());
    if(!promptText){toast('请先填写提示词',true);$('#prompt').focus();return;}
    if(taskType==='image_to_image'&&selectedImages.length+pendingImageNames.length!==1){toast('图生图必须选择一张参考图',true);$('#images').click();return;}
    if(taskType==='text_to_image'&&(selectedImages.length||pendingImageNames.length)){toast('文生图不需要参考图',true);return;}
    if(guidedWorkflow&&selectedImages.length+pendingImageNames.length!==2){toast('关键帧锚定工作流必须上传两张完整画面：首帧和中段参考帧',true);$('#images').click();return;}
    if(rawDialogueRows.length&&(plan.lines.length!==rawDialogueRows.length||plan.lines.some(line=>!plan.speakers.some(s=>s.id===line.speaker_id)))){toast('请为每句台词填写说话人姓名、年龄、性别和声线',true);$('#speakerPlan').open=true;return;}
    if(taskType==='video'&&$('#creativePreset').value==='ancient_cctv'&&!osdClockData()){toast('请填写左上年代文字及时、分',true);$('#osdCustomLabel').focus();return;}
    if(!templateId&&!workflowDraft){toast('请先导入并选择 ComfyUI API 工作流模板，或从任务档案复制一个工作流快照',true);return;}
    const gate=await request('production-gate');
    renderProductionGate(gate);
    if(!gate.open){toast((gate.reasons||['现在不能提交']).join(' '),true);return;}
    let acceptNativeSpeech=false;
    if(taskType==='video' && $('#language').value!=='无对白' && $('#audioPolicy').value!=='无对白，仅保留环境/背景声'){
      acceptNativeSpeech=confirm('这段会让 H3 自己念台词。以往成片常把字幕烧进画面。确定仍使用原生口播？取消后请把语言改成「无对白」，台词留到后期。');
      if(!acceptNativeSpeech){toast('已取消。把语言改成「无对白」后再提交。',true);return;}
    }
    const btn=$('#submitTask');btn.disabled=true;btn.textContent='正在提交…';
    try{
      const tr=templateId?await request('template&id='+encodeURIComponent(templateId)):null;
      if(!tr&&!workflowDraft)throw new Error('请先导入并选择 ComfyUI API 工作流模板');
      if(templateId&&(!workflowDraft||workflowDraftTemplateId!==String(templateId))){workflowDraft=JSON.parse(tr.item.workflow_json);workflowDraftTemplateId=String(templateId);workflowDraftName=tr.item.name;}
      const imgs=pendingImageNames.slice();
      for(const file of selectedImages){const fd=new FormData();fd.append('image',file);const ir=await request('upload-image',{method:'POST',body:fd});imgs.push(ir.file.subfolder?ir.file.subfolder+'/'+ir.file.name:ir.file.name);}
      const osdEnabled=$('#creativePreset').value==='ancient_cctv';const osdClock=osdEnabled?osdClockData():null;
      const settings={task_type:taskType,prompt:promptText,full_prompt:taskType==='video'?$('#fullPromptPreview').value:promptText,negative_prompt:taskType==='video'?$('#negative').value:'',template_id:templateId?Number(templateId):undefined,template_name:tr?tr.item.name:(workflowDraftName||'任务副本'),workflow:workflowDraft,images:imgs};
      if(taskType==='video')Object.assign(settings,{creative_preset:$('#creativePreset').value,osd:{enabled:osdEnabled,...(osdClock||{}),camera:$('#osdCameraLabel').value.trim(),advertisement:$('#osdAdLabel').value.trim()},language:$('#language').value,emotion:$('#emotion').value,speed:$('#speed').value,resolution:$('#resolution').value,duration:Number($('#duration').value),seed:$('#seed').value||undefined,shot_mode:$('#shotMode').value,camera:$('#camera').value,transition:$('#transition').value,visual_style:$('#visualStyle').value,identity:$('#identity').value,background_people:$('#backgroundPeople').value,audio_policy:$('#audioPolicy').value,speaker_plan:plan,prop_continuity:$('#propContinuity').value.trim(),guide_frame_seconds:Number($('#guideFrameSeconds').value||7.5),accept_native_speech:acceptNativeSpeech,carry_task_id:Number($('#carryTask').value||0)||undefined});
      else Object.assign(settings,{width:Number($('#imageWidth').value),height:Number($('#imageHeight').value),steps:Number($('#imageSteps').value),denoise:Number($('#imageDenoise').value),seed:$('#imageSeed').value===''?undefined:Number($('#imageSeed').value)});
      const r=await request('submit',{method:'POST',body:JSON.stringify(settings)});
      if(!r.ok)throw new Error(r.error||'任务提交失败');
      $('#monitorState').className='state-dot running';$('#monitorTitle').textContent='任务已进入队列';$('#monitorSub').textContent='任务号 '+r.task_code+' · '+settings.template_name;
      toast('任务 '+r.task_code+' 已提交');$('#prompt').value='';$('#images').value='';$('#carryTask').value='';selectedImages=[];pendingImageNames=[];$('#imageList').innerHTML='';await Promise.all([loadTasks(),loadDashboard(),loadCarryTasks()]);
    }catch(e){toast(e.message,true);}
    finally{btn.disabled=false;btn.innerHTML='提交生成 <span>↗</span>';}
  });

  async function loadCarryTasks(){
    const select=$('#carryTask'); if(!select) return;
    const current=select.value;
    try{
      const data=await request('carry-tasks');
      const items=data.items||[];
      select.innerHTML='<option value="">不接，这是新的一段</option>'+items.map(item=>`<option value="${item.id}">${esc(item.task_code)} · ${esc(item.template_name)}</option>`).join('');
      if(items.some(item=>String(item.id)===current)) select.value=current;
    }catch(e){}
  }
  async function loadTasks(){
    try{const d=await request('tasks&type=all&source=all');tasks=d.items||[];const scopeCounts={};(d.scope_counts||[]).forEach(x=>scopeCounts[x.source+':'+x.task_type]=Number(x.n));$('#countH3Video').textContent=scopeCounts['studio:video']||0;$('#countComfyVideo').textContent=scopeCounts['comfyui:video']||0;$('#countH3Image').textContent=scopeCounts['studio:image']||0;$('#countShopImage').textContent=scopeCounts['shop:image']||0;$('#countComfyImage').textContent=scopeCounts['comfyui:image']||0;$('#countTaskAll').textContent=Object.values(scopeCounts).reduce((a,b)=>a+b,0);updateTaskStatusCounts();renderTasks();renderActive();renderRecent();}
    catch(e){$('#taskArchive').innerHTML=`<div class="empty-state">任务列表读取失败：${esc(e.message)}</div>`;}
  }
  function statusClass(s){return s==='submitting'?'queued':(['running','queued','failed','cancelled'].includes(s)?s:'');}
  function taskTypeName(t){if(t.task_type!=='image')return '生视频';let s={};try{s=JSON.parse(t.settings_json||'{}')}catch(e){}return s.task_type==='text_to_image'?'文生图':s.task_type==='image_to_image'?'图生图':'生图';}
  function taskSourceName(t){let s={};try{s=JSON.parse(t.settings_json||'{}')}catch(e){}if(s.source_interface)return s.source_interface;if(t.source==='shop')return 'SHOP Worker';if(t.source==='comfyui')return 'ComfyUI 直跑';return 'H3 工作台';}
  function taskArchiveMeta(t){let s={};try{s=JSON.parse(t.settings_json||'{}')}catch(e){}const parts=[];if(s.interface_endpoint)parts.push('API '+s.interface_endpoint);if(s.model)parts.push('模型 '+s.model);if(s.width&&s.height)parts.push(s.width+'×'+s.height);if(s.steps)parts.push(s.steps+' 步');if(s.seed!==undefined&&s.seed!==null)parts.push('Seed '+s.seed);let file='',folder='';if(Array.isArray(s.outputs)&&s.outputs[0]){file=s.outputs[0].filename||'';folder=s.outputs[0].subfolder||'';}else{file=s.output_filename||'';folder=s.output_subfolder||'';}if(file)parts.push('文件 '+(folder?folder+'/':'')+file);return parts.map(esc).join(' · ');}
  function taskSourceDetails(t,s){const parts=[s.source_interface||taskSourceName(t)];if(s.interface_endpoint)parts.push(s.interface_endpoint);if(s.source_client_id)parts.push('client '+s.source_client_id);return parts.join(' · ');}
  function taskBadges(t){return `<span class="task-type-badge ${t.task_type==='image'?'image':''}">${taskTypeName(t)}</span><span class="task-source-badge ${t.source==='shop'?'shop':(t.source==='comfyui'?'comfyui':'')}">${taskSourceName(t)}</span>`;}
  function taskAllowsRunningDownload(t){
    if(t.source!=='comfyui'||!['running','queued'].includes(t.status))return false;
    let settings={};try{settings=JSON.parse(t.settings_json||'{}')}catch(e){}
    if(!settings.staged_gate)return false;
    let result={};try{result=JSON.parse(t.result_json||'{}')}catch(e){}
    const files=[];Object.values(result.outputs||{}).forEach(o=>['videos','gifs','images'].forEach(k=>(o[k]||[]).forEach(f=>{if(f.filename)files.push(f)})));
    return files.length>0;
  }
  function taskDownloadAction(t){
    if(t.status!=='completed'&&!taskAllowsRunningDownload(t))return '';
    let result={};try{result=JSON.parse(t.result_json||'{}')}catch(e){}
    const files=[];Object.values(result.outputs||{}).forEach(o=>['videos','gifs','images'].forEach(k=>(o[k]||[]).forEach(f=>{if(f.filename)files.push(f)})));
    const i=files.findIndex(f=>['mp4','webm','mov','m4v'].includes((f.filename.split('.').pop()||'').toLowerCase()));
    if(i>=0)return `<a class="mini-action download-action" href="api.php?action=task-download&id=${encodeURIComponent(t.id)}&artifact=${i}&download=1" download>下载成片 ↓</a>`;
    const imageIndex=files.findIndex(f=>['png','jpg','jpeg','webp'].includes((f.filename.split('.').pop()||'').toLowerCase()));return imageIndex<0?'':`<a class="mini-action download-action" href="api.php?action=task-download&id=${encodeURIComponent(t.id)}&artifact=${imageIndex}&download=1" download>下载图片 ↓</a>`;
  }
  function taskOsdAction(t){
    if(t.status!=='completed')return '';
    let result={},settings={};try{result=JSON.parse(t.result_json||'{}')}catch(e){}try{settings=JSON.parse(t.settings_json||'{}')}catch(e){}
    const hasMp4=Object.values(result.outputs||{}).some(o=>['videos','gifs','images'].some(k=>(o[k]||[]).some(f=>(String(f.filename||'').split('.').pop()||'').toLowerCase()==='mp4')));
    if(!hasMp4)return '';
    const osd=settings.osd||{},busy=['queued','processing'].includes(osd.status);
    return `<button class="mini-action" data-osd-task="${t.id}" ${busy?'disabled':''}>${busy?'OSD 处理中':(osd.enabled?'修改 OSD':'补加 OSD')}</button>`;
  }
  function renderActive(){
    const rows=tasks.filter(t=>['submitting','running','queued'].includes(t.status)).slice(0,5);$('#activeTasks').innerHTML=rows.length?rows.map(t=>`<div class="active-row"><b>${taskBadges(t)} ${esc(t.external_product_title||t.template_name)} · ${esc(t.task_code)}</b><span class="task-state">${statusName(t.status)}</span><small>${esc(fmtDate(t.created_at))} · 已持续 ${elapsed(t)}</small>${taskProgressMarkup(t)}</div>`).join(''):'<div class="empty-state compact">当前没有运行中的任务</div>';
    if(rows.length){$('#monitorState').className='state-dot '+(rows.some(t=>t.status==='running')?'running':'ok');$('#monitorTitle').textContent=rows[0].status==='running'?'正在生成':(rows[0].status==='submitting'?'正在确认提交状态':'任务排队中');$('#monitorSub').textContent='任务号 '+rows[0].task_code+' · '+rows[0].template_name;}
  }
  function renderRecent(){
    const rows=tasks.slice(0,8);const el=$('#recentTasks');if(!rows.length){el.innerHTML='<div class="empty-state">还没有任务记录。选择一个模板并提交你的第一个生成任务。</div>';return;}
    el.innerHTML=`<table class="table"><thead><tr><th>任务编号</th><th>工作流 / 商品</th><th>状态</th><th>创建时间</th><th></th></tr></thead><tbody>${rows.map(t=>`<tr><td class="task-code">${esc(t.task_code)}</td><td>${taskBadges(t)} ${esc(t.external_product_title||t.template_name)}</td><td><span class="status-pill ${statusClass(t.status)}">${statusName(t.status)}</span></td><td>${fmtDate(t.created_at)}</td><td><button class="mini-action" data-detail="${t.id}">详情 ↗</button></td></tr>`).join('')}</tbody></table>`;
    $$('[data-detail]',el).forEach(b=>b.addEventListener('click',()=>showTask(b.dataset.detail)));
  }
  $$('.task-tab[data-filter]').forEach(b=>b.addEventListener('click',()=>{$$('.task-tab[data-filter]').forEach(x=>x.classList.toggle('active',x===b));currentFilter=b.dataset.filter;renderTasks();}));
  $$('.scope-tab').forEach(b=>b.addEventListener('click',()=>{$$('.scope-tab').forEach(x=>x.classList.toggle('active',x===b));taskScopeFilter=b.dataset.scopeFilter;updateTaskStatusCounts();renderTasks();}));
  function filterTaskScope(rows){return rows.filter(t=>taskScopeFilter==='all'||(taskScopeFilter==='studio-video'&&t.source==='studio'&&t.task_type==='video')||(taskScopeFilter==='studio-image'&&t.source==='studio'&&t.task_type==='image')||(taskScopeFilter==='shop-image'&&t.source==='shop'&&t.task_type==='image')||(taskScopeFilter==='comfyui-video'&&t.source==='comfyui'&&t.task_type==='video')||(taskScopeFilter==='comfyui-image'&&t.source==='comfyui'&&t.task_type==='image'));}
  function updateTaskStatusCounts(){const scoped=filterTaskScope(tasks);$('#countAll').textContent=scoped.length;$('#countActive').textContent=scoped.filter(t=>['submitting','running','queued'].includes(t.status)).length;$('#countCompleted').textContent=scoped.filter(t=>t.status==='completed').length;$('#countFailed').textContent=scoped.filter(t=>['failed','cancelled'].includes(t.status)).length;}
  function renderTasks(){
    const wanted=filterTaskScope(tasks).filter(t=>currentFilter==='all'||(currentFilter==='active'&&['submitting','running','queued'].includes(t.status))||(currentFilter==='completed'&&t.status==='completed')||(currentFilter==='failed'&&['failed','cancelled'].includes(t.status)));
    const el=$('#taskArchive');if(!wanted.length){el.innerHTML='<div class="empty-state">这个分类里还没有任务记录。</div>';return;}
    el.innerHTML=wanted.map(t=>`<article class="archive-row"><div class="archive-id">${esc(t.task_code)}</div><div class="archive-info"><b>${taskBadges(t)} ${esc(t.external_product_title||t.template_name)} <span class="status-pill ${statusClass(t.status)}">${statusName(t.status)}</span></b>${taskArchiveMeta(t)?`<small class="task-archive-meta">${taskArchiveMeta(t)}</small>`:''}<p>${esc(t.prompt_text)}</p><small>${fmtDate(t.created_at)} · 已持续 ${elapsed(t)} · ${esc(t.prompt_id||'尚无 ComfyUI ID')}</small>${['submitting','queued','running'].includes(t.status)?taskProgressMarkup(t):''}</div><div class="archive-actions">${['running','queued'].includes(t.status)?`<button class="mini-action" data-op="stop" data-id="${t.id}">停止</button>`:''}${['failed','cancelled'].includes(t.status)&&t.source!=='shop'?`<button class="mini-action" data-op="retry" data-id="${t.id}">重新运行</button>`:''}<button class="mini-action" data-detail="${t.id}">详情</button>${taskOsdAction(t)}${taskDownloadAction(t)}${['running','queued','submitting'].includes(t.status)?'':`<button class="mini-action" data-op="delete" data-id="${t.id}">删除记录</button>`}</div></article>`).join('');
    $$('[data-op]',el).forEach(b=>b.addEventListener('click',()=>taskOperation(b.dataset.id,b.dataset.op)));
    $$('[data-detail]',el).forEach(b=>b.addEventListener('click',()=>showTask(b.dataset.detail)));
    $$('[data-osd-task]',el).forEach(b=>b.addEventListener('click',()=>openOsdDialog(b.dataset.osdTask)));
  }
  function openOsdDialog(id){
    const task=tasks.find(t=>String(t.id)===String(id));if(!task)return;
    let settings={};try{settings=JSON.parse(task.settings_json||'{}')}catch(e){}
    const osd=settings.osd||{};$('#osdTaskId').value=task.id;
    setOsdClock('osdDialog',osd);
    $('#osdDialogCameraLabel').value=osd.camera||'码头右侧机位';
    $('#osdDialogAdLabel').value=osd.advertisement||'凯尔电脑';
    $('#osdDialog').showModal();
  }
  $('#osdForm').addEventListener('submit',async e=>{
    e.preventDefault();const btn=$('#runOsd');btn.disabled=true;btn.textContent='正在加入后期队列…';
    try{const clock=osdClockData('osdDialog');if(!clock)throw new Error('请填写左上年代文字及时、分');const r=await request('task-osd',{method:'POST',body:JSON.stringify({id:Number($('#osdTaskId').value),...clock,camera:$('#osdDialogCameraLabel').value,advertisement:$('#osdDialogAdLabel').value})});$('#osdDialog').close();toast(r.message||'OSD 后期合成已启动');await loadTasks();}
    catch(err){toast(err.message,true);}finally{btn.disabled=false;btn.textContent='开始合成 OSD';}
  });
  ['closeOsdDialog','cancelOsd'].forEach(id=>$('#'+id).addEventListener('click',()=>$('#osdDialog').close()));
  async function taskOperation(id,op){
    const labels={stop:'停止这一个任务？',delete:'只删除此任务记录，不会删除生成文件。继续？',retry:'按原始工作流重新创建一个任务？'};
    if(!confirm(labels[op]))return;
    try{const r=await request('task',{method:'POST',body:JSON.stringify({id:Number(id),op})});toast(op==='delete'?r.note:(op==='retry'?'新任务已创建：'+r.task_code:'操作完成'));await loadTasks();}
    catch(e){toast(e.message,true);}
  }
  async function showTask(id){
    const t=tasks.find(x=>String(x.id)===String(id));if(!t)return;
    if(!t.workflow_json){try{const full=await request('task-detail&id='+encodeURIComponent(id));if(full.item)Object.assign(t,full.item);}catch(e){toast(e.message,true);}}
    let settings={},result={};try{settings=JSON.parse(t.settings_json||'{}')}catch(e){}try{result=JSON.parse(t.result_json||'{}')}catch(e){}
    const artifacts=[];Object.values(result.outputs||{}).forEach(o=>['videos','gifs','images'].forEach(k=>(o[k]||[]).forEach(f=>{if(f.filename)artifacts.push(f);})));const hasMp4=artifacts.some(f=>(String(f.filename||'').split('.').pop()||'').toLowerCase()==='mp4');const media=artifacts.map((f,i)=>{const u=`api.php?action=task-download&id=${encodeURIComponent(t.id)}&artifact=${i}`;const download=u+'&download=1';const ext=(f.filename.split('.').pop()||'').toLowerCase();return ['mp4','webm','mov','m4v'].includes(ext)?`<video class="result-video" controls preload="metadata" src="${u}"></video><a class="text-button" href="${download}" download>${esc(f.filename)} · 下载视频 ↓</a>`:['png','jpg','jpeg','webp'].includes(ext)?`<img class="result-image" loading="lazy" src="${u}" alt="生成图片"><a class="text-button" href="${download}" download>${esc(f.filename)} · 下载图片 ↓</a>`:`<a class="result-file" href="${download}" download>${esc(f.filename)} · 下载文件 ↓</a>`;}).join('');
    const outputDir=(window.H3Studio&&window.H3Studio.outputDir)||'[configured output directory]';
    const advice=t.error_text?( /out of memory|cuda|rocm|显存|memory/i.test(t.error_text)?'显存不足建议：降低分辨率或帧数，确认模型使用 INT8/offload，并确保没有其他任务占用 GPU。':/node|class_type|unknown|not found|模型/i.test(t.error_text)?'节点/模型错误建议：从同一版本 ComfyUI 重新导出 API 工作流，安装缺失节点并确认模型文件名匹配。':/upload|image|400/i.test(t.error_text)?'图片上传建议：确认文件为 JPG/PNG/WebP、尺寸未超过限制，并检查 ComfyUI 上传接口状态。':/connect|timeout|offline|连接/i.test(t.error_text)?'连接建议：检查 ComfyUI 服务、8188 端口和工作流平台到 ComfyUI 的网络连通。':'查看事件时间线和错误详情；检查 ComfyUI、模型文件与 GPU 状态，修复后再重试。'):'';
    const progressSection=['submitting','queued','running'].includes(t.status)?`<div class="detail-block task-progress-detail">${taskProgressMarkup(t)}</div>`:'';
    const qa=settings.qa_review||{},qaChecks=qa.checks||{};const qaItems=[['speaker_assignment','姐姐/弟弟（及其他角色）的每句台词都由正确角色说出'],['extra_voice','无额外含糊人声、串声或台词结束后的续说'],['visual_text','无字幕及意外文字'],['prop_color','红石等关键道具颜色、形状保持一致'],['identity_scene','人物外观与场景衔接一致']];
    const qaSection=t.status==='completed'&&hasMp4?`<div class="detail-block quality-review"><h3>画面验收</h3><p class="muted">先看画面：字幕、招牌或乱码都不通过。对白不在这一步生成。</p><div class="quality-checks">${qaItems.map(([key,label])=>`<label><input type="checkbox" data-qa-check="${key}" ${qaChecks[key]?'checked':''}><span>${label}</span></label>`).join('')}</div><div class="quality-review-foot"><small>${qa.reviewed_at?'最近保存：'+esc(qa.reviewed_at)+' UTC':'尚未验收'} · ${qa.complete?'全部通过':'未全部通过'}</small><button class="button subtle small" data-save-review="${t.id}">保存验收结果</button></div></div>`:'';
    const dubSection=t.status==='completed'&&hasMp4&&t.source==='studio'&&t.task_type==='video'?`<div class="detail-block" id="dubBlock"><h3>后期声音</h3><p class="muted">画面已经做完。台词在这里念。露脸用对口型，不露脸用旁白。原片保留。</p><label class="field">台词<textarea id="dubLine" rows="3" maxlength="200" placeholder="只写要念出来的那几句"></textarea></label><div class="settings-grid"><label class="field">音色<select id="dubVoice"><option value="">读取音色…</option></select></label><label class="field">用法<select id="dubMode"><option value="voiceover">旁白 · 只换声音</option><option value="lipsync">对口型 · 改这段的嘴</option></select></label></div><div class="quality-review-foot"><button class="button primary small" id="submitDub" type="button">生成后期</button><small id="dubStatus">还没有后期</small></div></div>`:'';
    const osd=settings.osd||{};const busy=['queued','processing'].includes(osd.status);const osdSection=t.status==='completed'&&hasMp4?`<div class="detail-block"><h3>视频后期 OSD</h3>${osd.enabled?`<p class="muted">${esc(String(osd.date_time||'—').replace('T',' '))} · ${esc(osd.camera||'—')} · ${esc(osd.advertisement||'—')}</p><small class="muted">${esc(({queued:'排队中',processing:'正在补加 OSD',completed:'最近一次合成完成，原片和旧版本保留',failed:'上次处理失败：'+(osd.error||'请查看事件时间线')})[osd.status]||'可按需补加或修改 OSD')}</small>`:'<p class="muted">尚未配置 OSD，可在生成完成后补加屏幕信息。</p>'}<small class="muted">秒数随视频时间自动递增；合成版保存在 configured output directory，原始视频始终保留。</small><button class="button subtle small" data-osd-task="${t.id}" ${busy?'disabled':''}>${busy?'OSD 处理中':(osd.enabled?'补加 / 修改 OSD':'补加 OSD')}</button></div>`:'';
    const segList=Array.isArray(settings.segment_videos)?settings.segment_videos:[];
    const segmentSection=settings.staged_gate?`<div class="detail-block"><h3>分段进度（${esc(String(settings.segments_qc_pass??0))}/${esc(String(settings.segments_total??(segList.length||'—')))} QC 通过）</h3><p class="muted">${esc(settings.stage_detail||'—')}</p>${segList.map(s=>`<div class="path-box"><b>${esc(s.label||'segment')}</b> QC ${esc(s.qc_status||'—')}${s.similarity!=null?' · 相似度 '+esc(String(s.similarity)):''}${s.windows_path?`<code>${esc(s.windows_path)}</code>`:''}</div>`).join('')}${settings.review_dir_windows?`<small class="muted">合片输出：${esc(settings.review_dir_windows)}</small>`:''}</div>`:'';
    $('#taskDetail').innerHTML=`${progressSection}${segmentSection}<div class="detail-grid"><div class="detail-cell"><small>任务编号</small><b>${esc(t.task_code)}</b></div><div class="detail-cell"><small>任务类型 / 来源</small><b>${taskBadges(t)}</b></div><div class="detail-cell"><small>提交接口 / ComfyUI 客户端</small><b>${esc(taskSourceDetails(t,settings))}</b></div><div class="detail-cell"><small>状态</small><b>${statusName(t.status)}</b></div><div class="detail-cell"><small>工作流 / 商品</small><b>${esc(t.external_product_title||t.template_name)}</b></div><div class="detail-cell"><small>语言 / 情绪 / 语速</small><b>${esc(settings.language||'—')} / ${esc(settings.emotion||'—')} / ${esc(settings.speed||'—')}</b></div><div class="detail-cell"><small>尺寸 / 时长 / Seed</small><b>${settings.width&&settings.height?esc(settings.width)+'×'+esc(settings.height):esc(settings.resolution||'—')} / ${settings.duration?esc(settings.duration)+'s':'—'} / ${esc(settings.seed||'随机')}</b></div><div class="detail-cell"><small>镜头 / 转场</small><b>${esc(settings.shot_mode||'—')} / ${esc(settings.transition||'—')}</b></div><div class="detail-cell"><small>人物 / 背景</small><b>${esc(settings.identity||'—')} / ${esc(settings.background_people||'—')}</b></div><div class="detail-cell"><small>已运行</small><b>${elapsed(t)}</b></div></div>${qaSection}${dubSection}${osdSection}<div class="detail-block"><h3>事件时间线</h3><div id="taskTimeline" class="event-timeline">读取事件…</div></div><div class="detail-block"><h3>完整提示词</h3><pre>${esc(t.prompt_text)}</pre>${t.source==='shop'?'':`<button class=\"button subtle small\" data-edit-task=\"${t.id}\">复制到工作台修改后重新提交 ↗</button>`}</div>${t.error_text?`<div class="detail-block"><h3>失败原因</h3><pre>${esc(t.error_text)}</pre><p class="error-advice">处理建议：${esc(advice)}</p></div>`:''}${media?`<div class="detail-block"><h3>生成结果 · ${esc(outputDir)}</h3>${media}<small class="muted">删除任务记录不会删除这些输出文件。</small></div>`:''}<div class="detail-block"><h3>完整工作流 JSON 快照</h3><pre>${esc(JSON.stringify(JSON.parse(t.workflow_json||'{}'),null,2))}</pre></div>`;
    attachTaskDetailCopyTools();
    const editButton=$('[data-edit-task]');if(editButton)editButton.addEventListener('click',()=>copyTaskToComposer(t,settings));
    const osdButton=$('[data-osd-task]');if(osdButton)osdButton.addEventListener('click',()=>openOsdDialog(t.id));
    const reviewButton=$('[data-save-review]');if(reviewButton)reviewButton.addEventListener('click',async()=>{try{const checks={};$$('[data-qa-check]').forEach(input=>checks[input.dataset.qaCheck]=input.checked);const saved=await request('task-review',{method:'POST',body:JSON.stringify({id:Number(t.id),checks})});settings.qa_review=saved.review;t.settings_json=JSON.stringify(settings);toast(saved.review.complete?'画面验收已保存':'验收进度已保存，尚有项目未勾选');await loadTasks();}catch(e){toast(e.message,true);}});
    if($('#dubBlock')){
      const paintDub=item=>{
        const status=$('#dubStatus'); if(!status) return;
        if(!item){status.textContent='还没有后期';return;}
        const name=item.mode==='lipsync'?'对口型':'旁白';
        const state={queued:'排队',running:'正在做',completed:'已完成',failed:'失败'}[item.status]||item.status;
        status.textContent=name+' · '+state+(item.error_text?' · '+item.error_text:'');
        if(item.status==='completed') status.innerHTML=`${esc(name)} · 已完成 · <a href="api.php?action=task-dub-file&id=${item.id}">打开结果</a>`;
      };
      try{
        const voices=await request('voices');
        $('#dubVoice').innerHTML='<option value="">选择音色</option>'+(voices.items||[]).map(v=>`<option value="${v.id}">${esc(v.name)}</option>`).join('');
        const dub=await request('task-dub&task_id='+encodeURIComponent(t.id));
        if(dub.item){$('#dubLine').value=dub.item.line_text||'';$('#dubMode').value=dub.item.mode||'voiceover';paintDub(dub.item);}
      }catch(e){$('#dubStatus').textContent=e.message;}
      $('#submitDub').addEventListener('click',async()=>{
        const btn=$('#submitDub'); btn.disabled=true;
        try{
          const saved=await request('task-dub',{method:'POST',body:JSON.stringify({id:Number(t.id),text:$('#dubLine').value.trim(),voice_id:Number($('#dubVoice').value||0),mode:$('#dubMode').value})});
          paintDub({id:saved.id,mode:$('#dubMode').value,status:'queued',line_text:$('#dubLine').value.trim()});
          toast($('#dubMode').value==='lipsync'?'对口型已排队，原片保留':'旁白已排队，原片保留');
        }catch(e){toast(e.message,true);}
        finally{btn.disabled=false;}
      });
    }
    try{const events=await request('task-events&id='+encodeURIComponent(id));$('#taskTimeline').innerHTML=events.items.length?events.items.map(ev=>`<div class="event-item"><i class="event-marker ${ev.event_type==='failed'?'bad':''}"></i><div><b>${esc(ev.message)}</b><small>${esc(fmtDate(ev.created_at))}</small>${ev.details_json?`<pre>${esc(ev.details_json)}</pre>`:''}</div></div>`).join(''):'<div class="muted">暂无事件</div>';}catch(e){$('#taskTimeline').textContent='事件读取失败：'+e.message;}
    $('#taskDialog').showModal();
  }
  function copyTaskToComposer(task, settings){
    const savedType=settings.task_type||'video';$('#taskType').value=savedType;syncTaskTypeUI();
    const select=$('#templateSelect');const tid=String(task.template_id||'');select.value=templates.some(t=>String(t.id)===tid)?tid:'';
    $('#creativePreset').value=settings.creative_preset||'';$('#cctvOsdFields').classList.toggle('hidden',$('#creativePreset').value!=='ancient_cctv');
    const osd=settings.osd||{};setOsdClock('',osd);$('#osdCameraLabel').value=osd.camera||'码头右侧机位';$('#osdAdLabel').value=osd.advertisement||'凯尔电脑';
    $('#prompt').value=settings.base_prompt||task.prompt_text.split('\n\n导演控制：')[0];$('#negative').value=settings.negative_prompt||'';
    ['language','emotion','speed','resolution','duration'].forEach(k=>{const el=$('#'+k);if(el){const v=settings[k]||el.value;if(Array.from(el.options).some(o=>o.value===String(v)||o.text===String(v)))el.value=v;}});
    const map={shot_mode:'shotMode',camera:'camera',transition:'transition',visual_style:'visualStyle',identity:'identity',background_people:'backgroundPeople',audio_policy:'audioPolicy'};
    Object.keys(map).forEach(k=>{const el=$('#'+map[k]);const v=settings[k];if(el&&v&&Array.from(el.options).some(o=>o.value===v||o.text===v))el.value=v;});
    $('#seed').value=settings.seed||'';$('#imageSeed').value=settings.seed||'';if(settings.width)$('#imageWidth').value=settings.width;if(settings.height)$('#imageHeight').value=settings.height;if(settings.steps)$('#imageSteps').value=String(settings.steps);if(settings.denoise)$('#imageDenoise').value=String(settings.denoise);$('#propContinuity').value=settings.prop_continuity||'';$('#guideFrameSeconds').value=settings.guide_frame_seconds||7.5;restoreSpeakerPlan(settings.speaker_plan||{});workflowDraft=JSON.parse(task.source_workflow_json||task.workflow_json||'{}');workflowDraftTemplateId=select.value;workflowDraftName=task.template_name+' · 修改副本';pendingImageNames=settings.images||[];selectedImages=[];$('#images').value='';$('#imageList').innerHTML=pendingImageNames.map((n,i)=>`<span class="image-file">${i+1}. ${esc(n)}</span>`).join('');syncGuideWorkflowUi();composePromptPreview();
    $('#taskDialog').close();goto('workspace');$('#prompt').scrollIntoView({behavior:'smooth',block:'center'});$('#prompt').focus({preventScroll:true});toast('任务参数和原始工作流已复制到工作台，可修改后重新提交');
  }

  $('#sample').addEventListener('change',e=>$('#audioName').textContent=e.target.files[0]?e.target.files[0].name+' · '+(e.target.files[0].size/1024/1024).toFixed(1)+' MB':'' );
  $('#voiceForm').addEventListener('submit',async e=>{
    e.preventDefault();const formEl=e.currentTarget;const fd=new FormData(formEl);fd.set('op','create');
    try{await request('voice',{method:'POST',body:fd});formEl.reset();$('#audioName').textContent='';await loadVoices();toast('音色档案已保存');}catch(err){toast(err.message,true);}
  });
  $('#voiceGenerateForm').addEventListener('submit',async e=>{
    e.preventDefault();const form=new FormData(e.currentTarget);const btn=$('button[type=submit]',e.currentTarget);btn.disabled=true;
    try{const r=await request('voice-generate',{method:'POST',body:JSON.stringify({voice_id:Number(form.get('voice_id')),text:form.get('text'),language:form.get('language'),emotion:form.get('emotion'),speed:form.get('speed')})});toast('已加入语音生成：'+r.generation_code);await loadVoiceHistory();}
    catch(err){toast(err.message,true);}finally{btn.disabled=false;}
  });
  $('#refreshVoiceHistory').addEventListener('click',loadVoiceHistory);
  async function loadVoices(){
    try{const d=await request('voices');const b=$('#ttsStatus');b.className='service-badge '+(d.tts_configured?'online':'offline');b.innerHTML='<i></i>'+(d.tts_configured?'TTS 服务在线':'TTS 服务离线');const list=$('#voiceList');
      if(!d.items.length){list.innerHTML='<div class="empty-state">还没有音色档案。上传一段有授权的样板录音开始建立档案。</div>';$('#voiceSelect').innerHTML='<option value="">请先建立音色档案</option>';await loadVoiceHistory();return;}
      list.innerHTML=d.items.map(v=>`<article class="voice-card"><span class="voice-wave">♫</span><div class="voice-card-main"><b>${esc(v.name||'未命名音色')}</b><small>${esc(v.language)} · ${esc(v.status)} · ${fmtDate(v.created_at)}</small>${v.notes?`<small>${esc(v.notes)}</small>`:''}<audio controls preload="none" src="api.php?action=voice-audio&id=${v.id}"></audio></div><div class="voice-card-actions"><button class="mini-action" data-voice-delete="${v.id}">删除</button></div></article>`).join('');
      $('#voiceSelect').innerHTML='<option value="">选择音色档案</option>'+d.items.map(v=>`<option value="${v.id}">${esc(v.name)} · ${esc(v.language)}</option>`).join('');
      $$('[data-voice-delete]',list).forEach(btn=>btn.addEventListener('click',async()=>{if(!confirm('删除该音色档案及其样板录音？'))return;const fd=new FormData();fd.set('op','delete');fd.set('id',btn.dataset.voiceDelete);try{await request('voice',{method:'POST',body:fd});await loadVoices();toast('音色档案已删除');}catch(e){toast(e.message,true);}}));
      await loadVoiceHistory();
    }catch(e){$('#voiceList').innerHTML=`<div class="empty-state">${esc(e.message)}</div>`;}
  }
  async function loadVoiceHistory(){
    const list=$('#voiceHistoryList');if(!list)return;
    try{const d=await request('voice-generations');const badge=$('#ttsStatus');badge.className='service-badge '+(d.tts_configured?'online':'offline');badge.innerHTML='<i></i>'+(d.tts_configured?'TTS 服务在线':'TTS 服务启动中 / 离线');if(!d.items.length){list.innerHTML='<div class="empty-state">还没有生成记录。</div>';return;}
      list.innerHTML=d.items.map(v=>{const audio=v.status==='completed'?`<audio controls preload="none" src="api.php?action=voice-generation-audio&id=${v.id}"></audio><a class="text-button" href="api.php?action=voice-generation-audio&id=${v.id}" download="voice-${esc(v.generation_code)}.wav">下载 WAV ↓</a>`:'';const err=v.error_text?`<div class="voice-gen-error"><b>失败原因</b><p>${esc(v.error_text)}</p><small>建议：检查 TTS 服务日志、样板录音格式与显存余量后重新提交。</small></div>`:'';const retry=v.status==='failed'?`<button class="mini-action" data-voice-generation-retry="${v.id}">重新生成</button>`:'';return `<article class="voice-history-item"><div class="voice-history-head"><div><b>${esc(v.generation_code)} · ${esc(v.voice_name)}</b><small>${esc(v.language)} / ${esc(v.emotion)} / ${esc(v.speed)} · ${esc(fmtDate(v.created_at))}</small></div><span class="status-pill ${v.status==='completed'?'completed':(v.status==='failed'?'failed':'running')}">${v.status==='completed'?'已完成':(v.status==='failed'?'失败':(v.status==='running'?'生成中':'排队中'))}</span></div><p>${esc(v.text_content)}</p>${audio}${err}${retry}<button class="mini-action" data-voice-generation-delete="${v.id}">删除记录</button></article>`;}).join('');
      $$('[data-voice-generation-delete]',list).forEach(btn=>btn.addEventListener('click',async()=>{if(!confirm('删除这条生成记录及其音频文件？'))return;try{await request('voice-generation',{method:'DELETE',body:JSON.stringify({id:Number(btn.dataset.voiceGenerationDelete)})});await loadVoiceHistory();toast('记录已删除');}catch(e){toast(e.message,true);}}));
      $$('[data-voice-generation-retry]',list).forEach(btn=>btn.addEventListener('click',async()=>{try{const r=await request('voice-generation',{method:'POST',body:JSON.stringify({id:Number(btn.dataset.voiceGenerationRetry)})});await loadVoiceHistory();toast('已创建重试记录：'+r.generation_code);}catch(e){toast(e.message,true);}}));
    }catch(e){list.innerHTML=`<div class="empty-state">${esc(e.message)}</div>`;}
  }
  let mediaScope='current';
  let mediaMaxUploadMb=2048;
  function mediaFormatBytes(value){let n=Number(value)||0;if(n<1024)return n+' B';if(n<1048576)return (n/1024).toFixed(1)+' KB';if(n<1073741824)return (n/1048576).toFixed(1)+' MB';return (n/1073741824).toFixed(2)+' GB';}
  function mediaAssetCard(item){
    const url='api.php?action=media-asset-download&id='+encodeURIComponent(item.id);
    const inline=url+'&inline=1';
    const canPreview=item.category==='image'||item.category==='audio'||item.category==='video'||['application/pdf','text/plain','text/markdown'].indexOf(item.mime_type)>=0;
    const categoryNames={image:'图片',audio:'音频',video:'视频',document:'文档',archive:'压缩包'};
    const categoryIcons={image:'▧',audio:'♫',video:'▶',document:'▤',archive:'▣'};
    const cat=String(item.category||'file').toLowerCase();
    const preview=canPreview?'<a class="button subtle small" href="'+inline+'" target="_blank" rel="noopener">预览</a>':'';
    const batch=item.batch_code?'<small class="media-batch-code">备份批次 '+esc(item.batch_code)+'</small>':'';
    return '<article class="media-asset-card"><header><span class="media-file-icon media-icon-'+esc(cat)+'">'+(categoryIcons[cat]||'⌑')+'</span><span class="media-card-title"><b class="media-asset-name">'+esc(item.original_name)+'</b><span class="media-type-label">'+esc(categoryNames[cat]||cat)+'</span></span></header><div class="media-asset-meta"><span>'+esc(String(item.extension).toUpperCase())+'</span><span>'+mediaFormatBytes(item.size_bytes)+'</span><span>'+esc(fmtDate(item.created_at))+'</span>'+batch+'</div><div class="media-asset-actions">'+preview+'<a class="button subtle small" href="'+url+'">下载</a><button class="button subtle small media-delete-button" data-media-delete="'+Number(item.id)+'">删除</button></div></article>';
  }
  async function loadMediaAssets(){
    const list=$('#mediaAssetList');if(!list)return;
    try{
      const d=await request('media-assets&scope='+encodeURIComponent(mediaScope));mediaMaxUploadMb=Number(d.max_upload_mb)||2048;
      $('#mediaScopeEyebrow').textContent=mediaScope==='current'?'CURRENT PROJECT':'ARCHIVED PROJECTS';
      $('#mediaScopeTitle').textContent=mediaScope==='current'?'当前项目素材':'备份素材';
      $('#mediaCount').textContent=d.items.length+' 个文件';
      $('#mediaArchiveCurrent').hidden=mediaScope!=='current';
      $('#mediaShowBackups').textContent=mediaScope==='current'?'查看备份':'返回当前项目';
      if(!d.items.length){list.innerHTML='<div class="empty-state">'+(mediaScope==='current'?'当前项目还没有上传素材。':'还没有备份项目。')+'</div>';return;}
      if(mediaScope==='current')list.innerHTML=d.items.map(mediaAssetCard).join('');
      else{
        const groups={};d.items.forEach(function(item){const key=item.batch_code||'未分组';(groups[key]||(groups[key]=[])).push(item);});
        list.innerHTML=Object.keys(groups).map(function(key){return '<section class="media-backup-batch"><h4>备份批次 · '+esc(key)+' · '+groups[key].length+' 个文件</h4><div class="media-asset-list">'+groups[key].map(mediaAssetCard).join('')+'</div></section>';}).join('');
      }
      $$('[data-media-delete]',list).forEach(function(btn){btn.addEventListener('click',async function(){if(!confirm('删除这个素材文件？'))return;try{await request('media-asset-delete',{method:'POST',body:JSON.stringify({id:Number(btn.dataset.mediaDelete)})});await loadMediaAssets();toast('素材已删除');}catch(e){toast(e.message,true);}});});
    }catch(e){list.innerHTML='<div class="empty-state">'+esc(e.message)+'</div>';}
  }
  function mediaProgress(index,name,percent,detail,state){
    let host=document.getElementById('mediaUpload_'+index);
    if(!host){host=document.createElement('div');host.id='mediaUpload_'+index;host.className='media-progress-row';$('#mediaUploadProgress').appendChild(host);}
    host.className='media-progress-row'+(state?' '+state:'');
    host.innerHTML='<span class="media-file-label">'+esc(name)+'</span><small class="media-file-status">'+esc(detail||'')+' · '+Math.round(Math.max(0,Math.min(100,percent)))+'%</small><progress max="100" value="'+Math.max(0,Math.min(100,percent))+'"></progress>';
  }
  function mediaBatchProgress(percent,message){
    let host=document.getElementById('mediaBatchProgress');
    if(!host){host=document.createElement('div');host.id='mediaBatchProgress';host.className='media-batch-progress';$('#mediaUploadProgress').insertBefore(host,$('#mediaUploadProgress').firstChild);}
    host.innerHTML='<b>'+esc(message)+'</b><progress max="100" value="'+Math.max(0,Math.min(100,percent))+'"></progress>';
  }
  function mediaUploadChunk(form,onProgress){
    return new Promise(function(resolve,reject){
      const xhr=new XMLHttpRequest();xhr.open('POST',API+'media-upload-chunk',true);xhr.withCredentials=true;xhr.timeout=180000;
      if(csrf)xhr.setRequestHeader('X-CSRF-Token',csrf);
      xhr.upload.onprogress=function(e){if(e.lengthComputable)onProgress(e.loaded,e.total);};
      xhr.onload=function(){let data={};try{data=JSON.parse(xhr.responseText||'{}');}catch(ignore){}if(xhr.status>=200&&xhr.status<300)resolve(data);else reject(new Error(data.error||('分块上传失败，HTTP '+xhr.status)));};
      xhr.onerror=function(){reject(new Error('网络连接中断，分块没有确认完成'));};
      xhr.ontimeout=function(){reject(new Error('分块上传超时'));};
      xhr.send(form);
    });
  }
  async function uploadMediaFile(file,index,onProgress){
    mediaProgress(index,file.name,0,'正在准备上传 · '+mediaFormatBytes(file.size),'is-uploading');
    try{
      if(file.size>mediaMaxUploadMb*1024*1024)throw new Error('超过 '+mediaMaxUploadMb+' MB 限制');
      const started=await request('media-upload-start',{method:'POST',body:JSON.stringify({name:file.name,size:file.size,mime:file.type})});
      const uploadId=started.upload_id,chunkBytes=Number(started.chunk_bytes)||8388608;
      try{
        let lastReported=0;
        for(let offset=0;offset<file.size;offset+=chunkBytes){
          const end=Math.min(file.size,offset+chunkBytes),chunk=file.slice(offset,end),form=new FormData();
          form.set('upload_id',uploadId);form.set('offset',String(offset));form.set('chunk',chunk,file.name||'chunk.bin');
          let sent=false,lastError=null;
          for(let attempt=0;attempt<3&&!sent;attempt++){
            try{
              const response=await mediaUploadChunk(form,function(loaded){lastReported=Math.max(lastReported,Math.min(file.size,offset+loaded));mediaProgress(index,file.name,100*lastReported/file.size,mediaFormatBytes(lastReported)+' / '+mediaFormatBytes(file.size),'is-uploading');onProgress(lastReported);});
              sent=true;lastReported=Math.max(lastReported,Number(response.received)||end);mediaProgress(index,file.name,100*lastReported/file.size,mediaFormatBytes(lastReported)+' / '+mediaFormatBytes(file.size),'is-uploading');onProgress(lastReported);
            }catch(err){lastError=err;if(attempt<2)await new Promise(resolve=>setTimeout(resolve,700*(attempt+1)));}
          }
          if(!sent)throw lastError||new Error('分块上传失败');
        }
        await request('media-upload-complete',{method:'POST',body:JSON.stringify({upload_id:uploadId})});
        mediaProgress(index,file.name,100,'上传成功 · '+mediaFormatBytes(file.size)+' · 未读取','is-success');onProgress(file.size);
      }catch(err){try{await request('media-upload-abort',{method:'POST',body:JSON.stringify({upload_id:uploadId})});}catch(ignore){}throw err;}
    }catch(err){mediaProgress(index,file.name,0,'上传失败：'+err.message,'is-failed');throw err;}
  }
  const mediaDropZone=$('#mediaDropZone');
  mediaDropZone.addEventListener('dragover',function(e){e.preventDefault();mediaDropZone.classList.add('drag-active');});
  mediaDropZone.addEventListener('dragleave',function(){mediaDropZone.classList.remove('drag-active');});
  mediaDropZone.addEventListener('drop',function(e){e.preventDefault();mediaDropZone.classList.remove('drag-active');if(e.dataTransfer&&e.dataTransfer.files.length){$('#mediaFiles').files=e.dataTransfer.files;$('#mediaFiles').dispatchEvent(new Event('change',{bubbles:true}));}});
  $('#mediaUploadForm').addEventListener('submit',async function(e){
    e.preventDefault();const files=Array.from($('#mediaFiles').files||[]);if(!files.length){toast('先选择要上传的文件',true);return;}
    const btn=$('button[type="submit"]',e.currentTarget);btn.disabled=true;$('#mediaUploadProgress').innerHTML='';
    const totalBytes=files.reduce(function(sum,file){return sum+file.size;},0);let settledBytes=0,success=0,failures=[];
    mediaBatchProgress(0,'正在上传 '+files.length+' 个文件 · 0%');
    try{
      for(let i=0;i<files.length;i++){
        let currentBytes=0;
        try{
          await uploadMediaFile(files[i],i,function(value){currentBytes=Math.max(currentBytes,value);const pct=totalBytes?100*(settledBytes+currentBytes)/totalBytes:0;mediaBatchProgress(pct,'正在上传 '+files.length+' 个文件 · '+mediaFormatBytes(settledBytes+currentBytes)+' / '+mediaFormatBytes(totalBytes)+' · '+Math.round(pct)+'%');});
          success++;settledBytes+=files[i].size;
        }catch(err){failures.push(files[i].name+': '+err.message);settledBytes+=currentBytes;}
        const handled=success+failures.length;mediaBatchProgress(100*handled/files.length,'已处理 '+handled+' / '+files.length+' 个 · 成功 '+success+' · 失败 '+failures.length);
      }
      $('#mediaFiles').value='';await loadMediaAssets();
      if(failures.length){toast('上传结束：成功 '+success+' 个，失败 '+failures.length+' 个',true);mediaBatchProgress(100,'上传结束：成功 '+success+' 个，失败 '+failures.length+' 个。失败原因见各文件状态。');}
      else{toast('上传成功 '+success+' 个；素材没有被自动读取');mediaBatchProgress(100,'上传成功 '+success+' 个；素材没有被自动读取。');}
    }finally{btn.disabled=false;}
  });
  $('#mediaRefresh').addEventListener('click',loadMediaAssets);
  $('#mediaShowBackups').addEventListener('click',function(){mediaScope=mediaScope==='current'?'backup':'current';loadMediaAssets();});
  $('#mediaArchiveCurrent').addEventListener('click',async function(){
    if(!confirm('将当前项目素材复制到备份目录，并清空当前上传区以准备下一个项目？素材不会被读取。'))return;
    const btn=$('#mediaArchiveCurrent');btn.disabled=true;
    try{const result=await request('media-archive-current',{method:'POST',body:'{}'});mediaScope='current';await loadMediaAssets();toast(result.archived?'已备份 '+result.archived+' 个文件；当前项目区已清空':'当前项目没有文件');}
    catch(e){toast(e.message,true);}finally{btn.disabled=false;}
  });


  setInterval(()=>{if(!$('#app').classList.contains('hidden')&&$('#page-voices').classList.contains('active'))loadVoiceHistory();},5000);
  let sceneBusy=false;
  setInterval(async()=>{if($('#app').classList.contains('hidden')||polling||sceneBusy)return;polling=true;try{const jobs=[loadDashboard(),loadV2Scheduler()];if(!$('#page-scenes').classList.contains('active'))jobs.push(loadTasks(),loadCarryTasks());else jobs.push(loadSceneRuns());await Promise.allSettled(jobs);}finally{polling=false;}},7000);
  async function loadSceneRuns(){
    const host=$('#sceneRuns'); if(!host) return;
    let data;
    try { data=await request('scene-runs'); }
    catch(e){ host.innerHTML='<div class="empty-state">'+esc(e.message)+'</div>'; return; }
    const items=data.items||[];
    if(!items.length){host.innerHTML='<div class="empty-state">还没有穿场景任务</div>';return;}
    const label={queued:'排队',running:'进行中',cancelling:'正在停止',cancelled:'已停止',completed:'完成',failed:'失败',pending:'等待',still:'静帧',video:'视频',done:'完成'};
    host.innerHTML=items.map(run=>{
      const status=run.stalled?'中断':(label[run.status]||run.status);
      const shots=(run.shots||[]).map(shot=>{
        const still=shot.still_ready?'<img alt="第'+Number(shot.position)+'场静帧" src="'+API+'scene-shot-file&run_id='+Number(run.id)+'&position='+Number(shot.position)+'&kind=still">':'';
        const video=shot.video_ready?'<a href="'+API+'scene-shot-file&run_id='+Number(run.id)+'&position='+Number(shot.position)+'&kind=video" target="_blank" rel="noopener">第'+Number(shot.position)+'场视频</a>':'';
        const preview=(still||video)?'<div class="scene-shot-preview">'+still+video+'</div>':'';
        const redo=(run.status!=='queued'&&run.status!=='running'&&run.status!=='cancelling')?'<button class="mini-action" type="button" data-scene-redo="'+Number(run.id)+'" data-scene-position="'+Number(shot.position)+'">重做这一场</button>':'';
        const err=shot.error_text?'<p>'+esc(shot.error_text)+'</p>':'';
        return '<div class="scene-shot"><b>第'+esc(shot.position)+'场 · '+Number(shot.duration_seconds||6)+' 秒 · '+esc(label[shot.status]||shot.status)+'</b><small>'+esc(shot.action_text)+'</small>'+err+preview+redo+'</div>';
      }).join('');
      const file=run.final_ready?'<p><a href="'+API+'scene-run-file&id='+Number(run.id)+'" target="_blank" rel="noopener">下载拼接成片</a></p>':'';
      const error=run.error_text?'<p>'+esc(run.error_text)+'</p>':'';
      const stop=(run.status==='queued'||run.status==='running'||run.status==='cancelling')?'<button class="mini-action" type="button" data-scene-stop="'+Number(run.id)+'">停止</button>':'';
      const resume=(run.stalled||run.status==='failed'||run.status==='cancelled')?'<button class="mini-action" type="button" data-scene-resume="'+Number(run.id)+'">继续</button>':'';
      return '<article class="scene-card"><b>#'+Number(run.id)+' '+esc(status)+'</b>'+(run.person_note?'<small>'+esc(run.person_note)+'</small>':'')+error+shots+file+'<div class="scene-actions">'+stop+resume+'</div></article>';
    }).join('');
  }
  $('#sceneRuns').addEventListener('click',async e=>{
    const stop=e.target.closest('[data-scene-stop]');
    const resume=e.target.closest('[data-scene-resume]');
    const redo=e.target.closest('[data-scene-redo]');
    if(!stop&&!resume&&!redo) return;
    try{
      if(stop) await request('scene-run',{method:'POST',body:JSON.stringify({op:'stop',id:Number(stop.dataset.sceneStop)})});
      if(resume) await request('scene-run',{method:'POST',body:JSON.stringify({op:'resume',id:Number(resume.dataset.sceneResume)})});
      if(redo) await request('scene-run',{method:'POST',body:JSON.stringify({op:'redo',id:Number(redo.dataset.sceneRedo),position:Number(redo.dataset.scenePosition)})});
      await loadSceneRuns();
    }catch(err){toast(err.message,true);}
  });
  const sceneKept={person:null,files:[null,null,null,null]};
  function sceneDraftDb(){return new Promise((resolve,reject)=>{const req=indexedDB.open('h3studio-scene',1);req.onupgradeneeded=()=>{if(!req.result.objectStoreNames.contains('draft'))req.result.createObjectStore('draft');};req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error);});}
  function sceneFileRecord(file){return file?file.arrayBuffer().then(buffer=>({name:file.name,type:file.type||'image/jpeg',buffer})):Promise.resolve(null);}
  function sceneRecordFile(record){return record&&record.buffer?new File([record.buffer],record.name||'image.jpg',{type:record.type||'image/jpeg'}):null;}
  let sceneDraftTimer=0;
  function scheduleSceneDraft(){clearTimeout(sceneDraftTimer);sceneDraftTimer=setTimeout(saveSceneDraft,300);}
  async function saveSceneDraft(){
    try{
      const db=await sceneDraftDb();
      const person=await sceneFileRecord($('#scenePerson').files[0]||sceneKept.person);
      const scenes=[];
      for(let i=1;i<=4;i++) scenes.push({action:$('#sceneAction'+i).value,duration:$('#sceneDuration'+i).value,file:await sceneFileRecord($('#sceneFile'+i).files[0]||sceneKept.files[i-1])});
      await new Promise((resolve,reject)=>{const tx=db.transaction('draft','readwrite');tx.objectStore('draft').put({note:$('#scenePersonNote').value,person,scenes},'current');tx.oncomplete=()=>resolve();tx.onerror=()=>reject(tx.error);});
    }catch(e){}
  }
  async function restoreSceneDraft(){
    try{
      const db=await sceneDraftDb();
      const saved=await new Promise((resolve,reject)=>{const req=db.transaction('draft','readonly').objectStore('draft').get('current');req.onsuccess=()=>resolve(req.result||null);req.onerror=()=>reject(req.error);});
      if(!saved)return;
      if(saved.note)$('#scenePersonNote').value=saved.note;
      sceneKept.person=sceneRecordFile(saved.person);
      if(sceneKept.person)$('#sceneKeepPerson').textContent='已保留：'+sceneKept.person.name;
      (saved.scenes||[]).forEach((scene,index)=>{
        const n=index+1;
        if(!$('#sceneAction'+n))return;
        if(scene.action)$('#sceneAction'+n).value=scene.action;
        if(scene.duration&&$('#sceneDuration'+n).querySelector('option[value="'+scene.duration+'"]'))$('#sceneDuration'+n).value=String(scene.duration);
        sceneKept.files[index]=sceneRecordFile(scene.file);
        if(sceneKept.files[index])$('#sceneKeep'+n).textContent='已保留：'+sceneKept.files[index].name;
      });
    }catch(e){}
  }
  $('#scenePerson').addEventListener('change',()=>{sceneKept.person=$('#scenePerson').files[0]||null;$('#sceneKeepPerson').textContent=sceneKept.person?'已保留：'+sceneKept.person.name:'';scheduleSceneDraft();});
  $('#scenePersonNote').addEventListener('input',scheduleSceneDraft);
  for(let i=1;i<=4;i++){
    $('#sceneFile'+i).addEventListener('change',()=>{sceneKept.files[i-1]=$('#sceneFile'+i).files[0]||null;$('#sceneKeep'+i).textContent=sceneKept.files[i-1]?'已保留：'+sceneKept.files[i-1].name:'';scheduleSceneDraft();});
    $('#sceneAction'+i).addEventListener('input',scheduleSceneDraft);
    $('#sceneDuration'+i).addEventListener('change',scheduleSceneDraft);
  }
  $('#submitScene').addEventListener('click',async()=>{
    const button=$('#submitScene');
    const person=$('#scenePerson').files[0]||sceneKept.person;
    if(!person){toast('先上传人物照片',true);return;}
    const picked=[];
    for(let i=1;i<=4;i++){
      const file=$('#sceneFile'+i).files[0]||sceneKept.files[i-1];
      const action=$('#sceneAction'+i).value.trim();
      const duration=Number($('#sceneDuration'+i).value);
      if(!file&&!action) continue;
      if(!file||!action){toast('第 '+i+' 场要同时有场景图和动作',true);return;}
      if(![6,8,15].includes(duration)){toast('第 '+i+' 场时长只接受 6、8 或 15 秒',true);return;}
      picked.push({file,action,duration});
    }
    if(picked.length<2){toast('至少两场',true);return;}
    button.disabled=true;
    sceneBusy=true;
    const oldText=button.textContent;
    try{
      const upload=async(file,label)=>{button.textContent=label;const fd=new FormData();fd.append('image',file);const ir=await request('upload-image',{method:'POST',body:fd});if(!ir.file||!ir.file.name)throw new Error('图片上传没有返回文件名');return ir.file.subfolder?ir.file.subfolder+'/'+ir.file.name:ir.file.name;};
      const personName=await upload(person,'正在上传人物照');
      const scenes=[];
      for(let index=0;index<picked.length;index++) scenes.push({image:await upload(picked[index].file,'正在上传场景 '+(index+1)+'/'+picked.length),action:picked[index].action,duration:picked[index].duration});
      button.textContent='正在提交';
      const payload=JSON.stringify({person_image:personName,person_note:$('#scenePersonNote').value.trim(),scenes});
      let result;
      try{result=await request('scene-run',{method:'POST',body:payload});}
      catch(err){if(!err||err.message!=='Failed to fetch')throw err;result=await request('scene-run',{method:'POST',body:payload});}
      toast('穿场景 #'+result.id+' 已排队');
      await loadSceneRuns();
    }catch(err){toast(err&&err.message==='Failed to fetch'?'网络被打断了。图片已经传上的话，直接再点一次。':(err.message||'提交失败'),true);}
    finally{sceneBusy=false;button.disabled=false;button.textContent=oldText;}
  });
  restoreSceneDraft();
  init();
})();
