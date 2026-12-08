<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/app.php';
require dirname(__DIR__) . '/config/postprocess.php';
header('Cache-Control: no-store');
session_name('h3studio');
session_set_cookie_params(['httponly'=>true,'samesite'=>'Strict','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off']);
session_start();
if (!current_admin()) { header('Location: index.php'); exit; }
session_write_close();
$esc=static function($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');};
$dateFromTaskCode=static function(?string $code):?string{if(!$code||!preg_match('/^(\d{8})-(\d{6})-/',$code,$m))return null;$dt=DateTimeImmutable::createFromFormat('!Ymd-His',$m[1].'-'.$m[2],new DateTimeZone((string)app_config()['timezone']));$errors=DateTimeImmutable::getLastErrors();if(!$dt||($errors&&($errors['warning_count']||$errors['error_count'])))return null;return $dt->format('Y-m-d H:i:s');};
$hasSubtitles=static function(array $meta,string $label):bool{if(!empty($meta['subtitle_language'])||!empty($meta['subtitle_video'])||!empty($meta['subtitles']))return true;if(preg_match('/无字幕|(?:no|without)[\s_-]*subtitles?/i',$label))return false;return (bool)preg_match('/字幕|subtitle/i',$label);};
$hasNoSubtitles=static function(array $meta,string $label):bool{return (bool)(preg_match('/无字幕|(?:no|without)[\s_-]*subtitles?/i',$label)||(array_key_exists('subtitles',$meta)&&$meta['subtitles']===false));};
$groups=['segments'=>[],'full'=>[],'no_subtitles'=>[],'subtitles'=>[],'images'=>[]];$active=[];$error='';
try {
  $jobs=postprocess_job_list(200);
  foreach($jobs as $job){
    if(!$job['download_ready'])continue;
    $meta=(array)$job['metadata_json'];
    $label=(string)$job['title'].' '.(string)$job['output_filename'];
    $isSubtitle=$hasSubtitles($meta,$label);
    $isSegment=!empty($meta['segment'])||!empty($meta['task_id'])||preg_match('/sample|样片/i',$label);
    $jobCode=(string)$job['job_code'];$item=['kind'=>'job','id'=>(int)$job['id'],'title'=>$job['title'],'filename'=>$job['output_filename'],'date'=>$dateFromTaskCode($jobCode)??$job['created_at'],'status'=>$job['status'],'task_code'=>$jobCode];
    $groups[$isSegment?'segments':'full'][]=$item;
    if($isSubtitle)$groups['subtitles'][]=$item;
    elseif(!$isSegment&&$hasNoSubtitles($meta,$label))$groups['no_subtitles'][]=$item;
  }
  $activeRows=db()->query("SELECT task_code,external_product_title,template_name,status,prompt_id,created_at,result_json FROM tasks WHERE task_type='video' AND status IN ('submitting','queued','running','completed','failed','cancelled') ORDER BY task_code DESC,id DESC LIMIT 200")->fetchAll();
  $hasReadableArtifact=static function(array $task):bool{
    $result=json_decode((string)($task['result_json']??''),true);if(!is_array($result))return false;
    foreach(($result['outputs']??[]) as $output)foreach(['videos','gifs','images'] as $bucket)foreach(($output[$bucket]??[]) as $file){
      $filename=(string)($file['filename']??'');$subfolder=trim(str_replace('\\','/',(string)($file['subfolder']??'')),'/');
      if(($file['type']??'output')!=='output'||$filename===''||$filename!==basename($filename)||preg_match('/[\\r\\n]/',$filename)||strpos($subfolder,'..')!==false||strpos($subfolder,':')!==false)continue;
      foreach([app_config()['output_dir'],app_config()['comfy_output_dir']] as $rootValue){$root=realpath($rootValue);if(!$root||!is_dir($root))continue;$candidate=$root.DIRECTORY_SEPARATOR.($subfolder!==''?str_replace('/',DIRECTORY_SEPARATOR,$subfolder).DIRECTORY_SEPARATOR:'').$filename;$path=realpath($candidate);if($path&&strpos($path,$root.DIRECTORY_SEPARATOR)===0&&is_file($path)&&is_readable($path))return true;}
    }
    return false;
  };
  foreach($activeRows as $activeTask){
    $activeTask['created_at']=$dateFromTaskCode((string)$activeTask['task_code'])??$activeTask['created_at'];
    if($activeTask['status']==='completed'&&!$hasReadableArtifact($activeTask))continue;
    unset($activeTask['result_json']);$active[]=$activeTask;if(count($active)>=30)break;
  }
  $rows=db()->query("SELECT id,task_code,template_name,external_product_title,status,task_type,result_json,settings_json,created_at FROM tasks WHERE task_type='video' AND status='completed' ORDER BY id DESC LIMIT 200")->fetchAll();
  $seenImages=[];
  foreach($rows as $task){
    $result=json_decode((string)$task['result_json'],true);if(!is_array($result))continue;$index=0;
    foreach(($result['outputs']??[]) as $outputName=>$output)foreach(['videos','gifs','images'] as $bucket)foreach(($output[$bucket]??[]) as $file){
      $filename=(string)($file['filename']??'');$ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
      $isImage=in_array($ext,['png','jpg','jpeg','webp','bmp','tif','tiff','heic','heif','avif'],true);
      if($filename!==''&&(in_array($ext,['mp4','webm','mov','m4v','gif'],true)||$isImage)&&($file['type']??'output')==='output'){
        $label=(string)($task['external_product_title']?:$task['template_name']).' '.$filename;
        $settings=json_decode((string)$task['settings_json'],true);if(!is_array($settings))$settings=[];
        $isSubtitle=$hasSubtitles($settings,$label);
        $isFull=strtolower((string)$outputName)==='stitched_final'||(int)($settings['segments']??0)>1||preg_match('/完整成片|拼接成片|全片|full film|full cut|stitched/i',$label);
        $item=['kind'=>'task','id'=>(int)$task['id'],'artifact'=>$index,'title'=>$task['external_product_title']?:$task['template_name'],'filename'=>$filename,'date'=>$dateFromTaskCode((string)$task['task_code'])??$task['created_at'],'status'=>'completed','task_code'=>$task['task_code']];
        if($isImage){$groups['images'][]=$item;$seenImages[(int)$task['id'].':'.$index]=true;}
        elseif($isFull){$groups['full'][]=$item;if($isSubtitle)$groups['subtitles'][]=$item;elseif($hasNoSubtitles($settings,$label))$groups['no_subtitles'][]=$item;}
        elseif($isSubtitle)$groups['subtitles'][]=$item;
        else $groups['segments'][]=$item;
      }
      $index++;
    }
  }
  $imageRows=db()->query("SELECT id,task_code,template_name,external_product_title,status,task_type,result_json,settings_json,created_at FROM tasks WHERE status='completed' AND result_json LIKE '%\"images\"%' ORDER BY id DESC")->fetchAll();
  foreach($imageRows as $task){
    $result=json_decode((string)$task['result_json'],true);if(!is_array($result))continue;$index=0;
    foreach(($result['outputs']??[]) as $output)foreach(['videos','gifs','images'] as $bucket)foreach(($output[$bucket]??[]) as $file){
      $filename=(string)($file['filename']??'');$ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
      if($bucket==='images'&&$filename!==''&&in_array($ext,['png','jpg','jpeg','webp','bmp','tif','tiff','heic','heif','avif'],true)&&($file['type']??'output')==='output'){
        $key=(int)$task['id'].':'.$index;
        if(!isset($seenImages[$key])){$groups['images'][]=['kind'=>'task','id'=>(int)$task['id'],'artifact'=>$index,'title'=>$task['external_product_title']?:$task['template_name'],'filename'=>$filename,'date'=>$dateFromTaskCode((string)$task['task_code'])??$task['created_at'],'status'=>'completed','task_code'=>$task['task_code']];$seenImages[$key]=true;}
      }
      $index++;
    }
  }
  foreach($groups as &$items){
    usort($items,static function(array $a,array $b):int{
      $dateOrder=strcmp((string)($b['date']??''),(string)($a['date']??''));
      return $dateOrder!==0?$dateOrder:((int)($b['id']??0)<=>(int)($a['id']??0));
    });
  }
  unset($items);
} catch(Throwable $e){error_log('[H3Studio video library] '.$e->getMessage());$error='读取视频记录失败，请刷新重试。';}
$labels=['segments'=>'分节样片','full'=>'完整成片','no_subtitles'=>'无字幕成片','subtitles'=>'带字幕版本','images'=>'图片成果','active'=>'任务状态与最近记录'];$selectedTab=(string)($_GET['tab']??'segments');if(!array_key_exists($selectedTab,$labels))$selectedTab='segments';
function video_url(array $item,bool $download=false):string {
  $base='api.php?action=';
  if($item['kind']==='task')return $base.'task-download&id='.(int)$item['id'].'&artifact='.(int)$item['artifact'].($download?'&download=1':'');
  return $base.'postprocess-job-download&id='.(int)$item['id'].($download?'':'&inline=1');
}
?><!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#101719"><title>生成成果 · H3 Studio</title><link rel="stylesheet" href="assets/app.css?v=20"><style>
body{min-height:100vh;padding:20px 14px;background:#101719;color:#edf4ef}.downloads-page{width:min(1100px,100%);margin:auto}.downloads-head{display:flex;justify-content:space-between;align-items:center;gap:14px;margin:8px 0 18px}.downloads-head h1{margin:4px 0;font-size:clamp(25px,6vw,36px)}.downloads-head p{margin:0;color:#9baca4}.actions,.tabs{display:flex;gap:8px;flex-wrap:wrap}.tabs{position:sticky;top:0;z-index:3;padding:10px 0;background:#101719}.tab{border:1px solid #354a42;border-radius:999px;padding:9px 14px;background:#172321;color:#d7e5dc}.tab.active{background:#28523e;border-color:#6ba882}.group{margin:14px 0 26px}.group h2{font-size:19px}.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,320px),1fr));gap:13px}.card{border:1px solid #30413d;border-radius:12px;background:#151f20;padding:12px;min-width:0}.card h3{font-size:14px;margin:8px 0 4px;overflow-wrap:anywhere}.card small{color:#a8b9b0;overflow-wrap:anywhere}.card video{width:100%;max-height:65vh;background:#080b0a;border-radius:8px;display:block;aspect-ratio:16/9;object-fit:contain}.card .preview-gif,.card .preview-image{width:100%;height:auto;max-height:65vh;object-fit:contain;background:#080b0a;border-radius:8px;display:block}.image-preview-note{min-height:90px;display:grid;place-items:center;border-radius:8px;background:#101719;color:#a8b9b0}.actions{margin-top:10px}.delete-button{border:1px solid #754c49;border-radius:7px;background:#2a1b1a;color:#f1b8b2;padding:8px 12px}.empty{color:#aabbb2;padding:16px;border:1px dashed #354a42;border-radius:10px}.task-state{display:inline-block;border:1px solid #547862;border-radius:999px;padding:3px 9px;color:#b8e0c2;font-size:12px}.active-card p{margin:7px 0;color:#a8b9b0;overflow-wrap:anywhere}@media(max-width:600px){body{padding:12px}.downloads-head{align-items:flex-start;flex-direction:column}.tabs{overflow-x:auto;flex-wrap:nowrap}.tab{white-space:nowrap}}
</style></head><body><main class="downloads-page"><header class="downloads-head"><div><p class="eyebrow">VIDEO LIBRARY</p><h1>生成成果</h1><p>视频与 GIF 可直接播放，图片可预览，也可下载到手机；无需 SMB。</p></div><div class="actions"><a class="button subtle" href="index.php">返回 H3 Studio</a><a class="button subtle" href="downloads.php">↻ 刷新</a></div></header>
<?php if($error!==''):?><div class="empty"><?=$esc($error)?></div><?php endif;?>
<nav class="tabs" role="tablist" aria-label="视频类型"><?php foreach($labels as $key=>$label):$itemCount=$key==='active'?count($active):count($groups[$key]);?><a class="tab<?=$selectedTab===$key?' active':''?>" role="tab" aria-selected="<?=$selectedTab===$key?'true':'false'?>" href="downloads.php?tab=<?=$esc($key)?>"><?=$esc($label)?>（<?=$itemCount?>）</a><?php endforeach;?></nav>
<section class="group" id="<?=$esc($selectedTab)?>" role="tabpanel"><h2><?=$esc($labels[$selectedTab])?></h2>
<?php if($selectedTab==='active'):?><?php if(!$active):?><div class="empty">目前没有视频任务记录。</div><?php else:?><div class="grid"><?php foreach($active as $task):?><article class="card active-card"><span class="task-state"><?=$esc(['submitting'=>'提交中','queued'=>'排队中','running'=>'生成中','completed'=>'已完成','failed'=>'失败','cancelled'=>'已取消'][$task['status']]??$task['status'])?></span><h3><?=$esc($task['external_product_title']?:$task['template_name'])?></h3><p><?=$esc($task['task_code'])?> · <?=$esc($task['created_at'])?></p><?php if(!empty($task['prompt_id'])):?><small>ComfyUI Prompt ID：<?=$esc($task['prompt_id'])?></small><?php endif;?></article><?php endforeach;?></div><?php endif;?>
<?php else:?><?php if(!$groups[$selectedTab]):?><div class="empty">目前没有<?=$esc($labels[$selectedTab])?>。</div><?php else:?><div class="grid"><?php foreach($groups[$selectedTab] as $item):$ext=strtolower(pathinfo($item['filename'],PATHINFO_EXTENSION));$isGif=$ext==='gif';$isImage=in_array($ext,['png','jpg','jpeg','webp','bmp','tif','tiff','heic','heif','avif'],true);$canPreviewImage=in_array($ext,['png','jpg','jpeg','webp','bmp','gif'],true);?><article class="card"><?php if($canPreviewImage):?><img class="<?=$isGif?'preview-gif':'preview-image'?>" loading="lazy" src="<?=$esc(video_url($item))?>" alt="<?=$esc($item['title'])?>"><?php elseif($isImage):?><div class="image-preview-note">图片文件已保存；此格式请下载查看</div><?php else:?><video controls playsinline preload="none" loading="lazy" data-src="<?=$esc(video_url($item))?>"></video><?php endif;?><h3><?=$esc($item['title'])?></h3><small><?=$esc($item['filename'])?> · <?=$esc($item['date'])?><?=!empty($item['task_code'])?' · '.$esc($item['task_code']):''?></small><div class="actions"><a class="button primary" href="<?=$esc(video_url($item,true))?>" download>下载<?=$isGif?' GIF':($isImage?'图片':'视频')?> ↓</a><button class="delete-button" data-kind="<?=$esc($item['kind'])?>" data-id="<?=(int)$item['id']?>" data-artifact="<?=(int)($item['artifact']??-1)?>">删除成果</button></div></article><?php endforeach;?></div><?php endif;?><?php endif;?></section></main><script>
const lazyVideos=document.querySelectorAll('video[data-src]');
if('IntersectionObserver' in window){
  const videoObserver=new IntersectionObserver(entries=>{for(const entry of entries){if(entry.isIntersecting){const video=entry.target;video.preload='metadata';video.src=video.dataset.src;video.removeAttribute('data-src');videoObserver.unobserve(video);}}},{rootMargin:'220px 0px'});
  lazyVideos.forEach(video=>videoObserver.observe(video));
}
document.querySelectorAll('.delete-button').forEach(button=>button.addEventListener('click',async()=>{
  const card=button.closest('.card');const filename=card?.querySelector('small')?.textContent||'该视频';
  if(!confirm('确定删除这个生成成果？\n'+filename+'\n如果没有其他成果引用，服务器上的对应文件也会删除。'))return;
  button.disabled=true;button.textContent='正在删除…';
  try{const csrf=await fetch('api.php?action=csrf',{credentials:'same-origin',cache:'no-store'}).then(r=>r.json());const response=await fetch('api.php?action=video-asset-delete',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf.csrf},body:JSON.stringify({kind:button.dataset.kind,id:Number(button.dataset.id),artifact:Number(button.dataset.artifact)})});const data=await response.json();if(!response.ok)throw new Error(data.error||'删除失败');alert(data.message||'成果已删除');location.reload();}catch(error){alert(error.message||'删除失败');button.disabled=false;button.textContent='删除成果';}
}));
</script></body></html>
