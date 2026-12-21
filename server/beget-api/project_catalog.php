<?php
declare(strict_types=1);

// Only the public site publishes this manifest. Never forward CRM cookies or request parameters.
function eft_site_read(string $path,int $limit): ?string {
    $file=dirname(__DIR__,3).'/mishin7t.beget.tech/public_html/'.$path;
    if (@is_readable($file)) {
        $data=@file_get_contents($file,false,null,0,$limit+1);
        if (is_string($data) && strlen($data)<=$limit) return $data;
    }
    if (!function_exists('curl_init')) return null;
    $handle=curl_init('https://www.eftsip.ru/'.$path);
    $data='';
    curl_setopt_array($handle,[
        CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>$limit>1000000?15:5,
        CURLOPT_WRITEFUNCTION=>static function($ch,$part) use (&$data,$limit) {
            if (strlen($data)+strlen($part)>$limit) return 0;
            $data.=$part;
            return strlen($part);
        },
    ]);
    $ok=curl_exec($handle) && curl_getinfo($handle,CURLINFO_RESPONSE_CODE)===200;
    curl_close($handle);
    return $ok?$data:null;
}

function eft_decode_catalog(?string $json): ?array {
    $feed=json_decode($json??'',true,12);
    $rows=$feed['projects']??null;
    if (($feed['version']??null)!==1 || !is_array($rows) || !array_is_list($rows) || !$rows) return null;
    $seen=[];
    foreach ($rows as $p) {
        foreach (['id','name','type','tag','desc','path','revision','image','plan'] as $key)
            if (!is_string($p[$key]??null)) return null;
        $id=$p['id'];
        if (isset($seen[$id]) || !preg_match('~^[a-z0-9-]+$~D',$id) || !trim($p['name']) ||
            !preg_match('~^[a-f0-9]{16}$~D',$p['revision']) ||
            !in_array($p['path'],["/projects/$id.html","/?plan=$id#house-estimate"],true) ||
            !is_array($p['meta']??null) || !array_is_list($p['meta']) || !$p['meta'] ||
            array_filter($p['meta'],static fn($s)=>!is_string($s))) return null;
        foreach (['image','plan','upperPlan'] as $key) {
            if ($key==='upperPlan' && !isset($p[$key])) continue;
            if (!is_string($p[$key]) || !preg_match('~^(?:[\w-]+/)*[\w-][\w.-]*\.(?:webp|png|jpe?g)$~D',$p[$key])) return null;
        }
        $seen[$id]=true;
    }
    return $rows;
}

function eft_site_catalog(bool $refresh=false,?callable $read=null,?string $cache=null): array {
    $cache??=__DIR__.'/.eft-assistant-projects.json';
    $saved=eft_decode_catalog(@file_get_contents($cache) ?: null);
    if (!$refresh && $saved && time()-@filemtime($cache)<60) return ['projects'=>$saved,'stale'=>false];
    $raw=($read??'eft_site_read')('projects/catalog.json',1000000);
    $projects=eft_decode_catalog($raw);
    if (!$projects) return ['projects'=>$saved,'stale'=>true];
    if (!$saved || $projects!==$saved) {
        $tmp=$cache.'.'.bin2hex(random_bytes(6));
        if (@file_put_contents($tmp,$raw)===strlen($raw) && @rename($tmp,$cache)) {
            clearstatcache(true,$cache);
        } else @unlink($tmp);
    } else @touch($cache);
    return ['projects'=>$projects,'stale'=>false];
}

function eft_site_attachment(array $projects,string $file): void {
    foreach ($projects as $p) {
        if (!in_array($file,[$p['image'],$p['plan'],$p['upperPlan']??null],true)) continue;
        $bytes=eft_site_read('site-assets/'.$file,10*1024*1024);
        $mime=$bytes ? (@getimagesizefromstring($bytes)['mime']??'') : '';
        if (!in_array($mime,['image/png','image/webp','image/jpeg'],true)) break;
        header('Content-Type: '.$mime);
        echo $bytes;
        exit;
    }
    crm_json(['ok'=>false,'message'=>'Изображение проекта недоступно.'],404);
}
