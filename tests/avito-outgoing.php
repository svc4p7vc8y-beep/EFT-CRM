<?php
declare(strict_types=1);
require __DIR__.'/../server/beget-api/avito.php';
function crm_text(mixed $text,int $limit): string { return mb_substr((string)$text,0,$limit); }
function check_avito(bool $ok,string $label): void { if (!$ok) throw new RuntimeException($label); }
$chat = 'u2i-demoA~b_8';
check_avito(crm_avito_chat_id($chat)===$chat, 'Tilde is a valid part of Avito chat IDs');
$path = '/messenger/v3/accounts/123/chats/'.rawurlencode($chat).'/messages/?limit=100&offset=0';
check_avito(crm_avito_messenger_url($path)==='https://api.avito.ru'.$path, 'Sync path accepts a literal tilde');
foreach (['', '../path','a/b','a?b','a#b','a%2fb',"abc\n",str_repeat('a',101)] as $bad) {
    try { crm_avito_chat_id($bad); throw new RuntimeException('Invalid chat ID accepted'); }
    catch (InvalidArgumentException) {}
}
$photo=['mime'=>'image/jpeg','name'=>'photo.jpg'];$pdf=['mime'=>'application/pdf','name'=>'Проект.pdf'];
$calls=[];
$send=static function(string $path,array $body) use (&$calls): array { $calls[]=[$path,$body];return ['id'=>'sent-'.count($calls)]; };
$sent=crm_avito_send_parts('123',$chat,'Текст',[$photo,$pdf],$send,static fn($file)=>'image-12',static fn($file)=>'https://crm.eftsip.ru/download');
check_avito($sent['error']==='' && count($sent['sentIds'])===3,'All parts must be confirmed');
check_avito($calls[1][0]==='/messenger/v1/accounts/123/chats/u2i-demoA~b_8/messages/image' && $calls[1][1]===['image_id'=>'image-12'],'Photo must use native image endpoint');
check_avito(str_contains($calls[2][1]['message']['text'],'Проект.pdf') && str_contains($calls[2][1]['message']['text'],'https://crm.eftsip.ru/download'),'Document must include name and download link');
$calls=[];
$sent=crm_avito_send_parts('123','chat','',[$photo],$send,static fn($file)=>'image-12',static fn($file)=>'unused');
check_avito(count($calls)===1 && $sent['error']==='','Photo-only message must work');
$calls=[];
$sent=crm_avito_send_parts('123','chat','text',[$photo],$send,static function($file): string {throw new RuntimeException('upload failed');},static fn($file)=>'unused');
check_avito(!$calls && $sent['error']!=='' && !$sent['sentIds'],'Upload failure must not send text');
$calls=[];
$partial=crm_avito_send_parts('123','chat','text',[$photo],static function($path,$body) use (&$calls) {if($calls)throw new RuntimeException('provider failed');$calls[]=$path;return ['id'=>'accepted'];},static fn($file)=>'image',static fn($file)=>'unused');
check_avito(crm_avito_delivery($partial)['status']==='error' && $partial['sentIds']===['accepted'],'Partial failure must retain provider ids and show error');
$meta=crm_avito_chat_metadata(['users'=>[['id'=>123,'name'=>'Company','public_user_profile'=>['avatar'=>['default'=>'https://www.avito.st/company.png']]],['id'=>456,'name'=>'Клиент','public_user_profile'=>['avatar'=>['images'=>['256x256'=>'https://www.avito.st/client.png']]]]],'context'=>['value'=>['images'=>['main'=>['image'=>'https://www.avito.st/house.jpg']]]]],'123');
check_avito($meta['sender']==='Клиент' && $meta['avatar']==='https://www.avito.st/client.png','Use client avatar, never company or listing image');
foreach (['javascript:alert(1)','https://avito.st.evil.test/avatar','http://www.avito.st/a','https://u:p@www.avito.st/a','https://www.avito.st:8080/a','https://127.0.0.1/a'] as $url) check_avito(crm_avito_avatar_url($url)==='','Unsafe avatar rejected');
echo "Avito native photos, document links, photo-only send, partial failures and avatar selection passed\n";

$integration=['enabled'=>true,'webhook_secret'=>str_repeat('c',48)];
$receiver=crm_avito_callback_url($integration);
$registry=[];$registered=0;
$webhook=static function($path,$body) use (&$registry,&$registered,$receiver) {
    if ($path==='/messenger/v1/subscriptions') return ['subscriptions'=>$registry];
    check_avito($path==='/messenger/v3/webhook' && $body===['url'=>$receiver],'Only the CRM subscription may be restored');
    $registered++;
    $registry[]=$body;
    return [];
};
check_avito(crm_avito_check_subscription($integration,$webhook,false)==='missing' && !$registered,'Read only mode');
check_avito(crm_avito_check_subscription($integration,$webhook,true)==='restored','Re-read subscription after registration');
check_avito(crm_avito_check_subscription($integration,$webhook,true)==='active' && $registered===1,'No duplicate registration');
$registry=[['url'=>'https://example.org/other']];
check_avito(crm_avito_check_subscription($integration,$webhook,true)==='different_receiver' && $registered===1,'Preserve other receivers');
try {
    crm_avito_check_subscription($integration,static fn()=>[],true);
    throw new LogicException('Invalid subscription list accepted');
} catch (RuntimeException $e) { check_avito($e->getMessage()==='Unknown Avito subscription response','Fail closed'); }
echo "Avito callback recovery and deduplication passed\n";

$remoteId='123456.a-b_c~1';
$raw=json_encode([$remoteId=>['640x480'=>'https://example.org/preview.jpg']]);
check_avito(crm_avito_uploaded_image_id(200,$raw)===$remoteId,'Do not truncate dotted photo IDs');
foreach ([[500,$raw],[0,false],[200,'{}'],[200,'[{"url":"https://example.org"}]'],[200,'{"error":{"message":"bad file"}}'],[200,'{"bad/id":{"1x1":"https://example.org"}}']] as [$status,$response]) {
    try { crm_avito_uploaded_image_id($status,$response); throw new LogicException('Malformed upload accepted'); }
    catch (RuntimeException) {}
}
$files=[];$cleanup=[];
try {
    $img=imagecreatetruecolor(640,480);
    imagefill($img,0,0,0x2586ba);
    foreach (['jpeg','png','webp'] as $format) {
        $path=tempnam(sys_get_temp_dir(),'eft-input-');
        $cleanup[]=$path;
        check_avito(('image'.$format)($img,$path),'Create '.$format);
        $files[]=['path'=>$path,'mime'=>'image/'.$format,'name'=>'Фото дома.'.$format];
    }
    $requests=[];$uploads=[];$copies=[];
    $upload=static function($file) use (&$uploads,&$copies,$raw) {
        return crm_avito_with_photo($file,static function($path,$mime,$name) use (&$uploads,&$copies,$file,$raw) {
            $info=getimagesize($path);
            check_avito($info['mime']===$mime && $info[0]===640 && $info[1]===480,'Check encoded data');
            if ($path!==$file['path']) $copies[]=$path;
            $uploads[]=$mime;
            return crm_avito_uploaded_image_id(200,$raw);
        });
    };
    $simulate=static function($path,$body) use (&$requests,$remoteId) {
        check_avito(str_ends_with($path,'/messages/image') && $body===['image_id'=>$remoteId],'Exact image request');
        $requests[]=$path;
        return ['id'=>'dry-'.count($requests)];
    };
    $noShare=static function() { throw new LogicException('Photos must not become public links'); };
    $result=crm_avito_send_parts('123',$chat,'',$files,$simulate,$upload,$noShare);
    check_avito($result['error']==='' && count($result['sentIds'])===3 && count($requests)===3,'Three photos with no caption');
    check_avito($uploads===['image/jpeg','image/png','image/png'],'WebP is converted for Avito');
    check_avito(count($copies)===1 && !is_file($copies[0]) && is_file($files[2]['path']),'Clean up only temporary copies');
    $requests=[];
    // Regression: the previous 1x1 probe has a readable header but a corrupt IDAT chunk.
    file_put_contents($files[1]['path'],base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
    check_avito(!crm_avito_png_valid($files[1]['path']),'Reject a corrupt PNG before upload');
    $result=crm_avito_send_parts('123',$chat,'Текст',$files,$simulate,$upload,$noShare);
    check_avito(!$requests && $result['error']!=='','A broken second photo blocks all message requests');
} finally { foreach ($cleanup as $path) if (is_file($path)) unlink($path); }
echo "Avito JPEG, PNG, WebP and exact image message dry run passed\n";
