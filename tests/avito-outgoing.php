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
