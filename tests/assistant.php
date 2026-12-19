<?php
declare(strict_types=1);
require __DIR__.'/../server/beget-api/assistant.php';
function verify_ai(bool $value): void {
    if (!$value) throw new RuntimeException('Assistant test failed at line '.debug_backtrace()[0]['line']);
}
$secret=str_repeat('t',40);
$openai=eft_ai_config([],['provider'=>'openai','key'=>$secret,'model'=>'gpt-5-mini','limit'=>50]);
$yandex=eft_ai_config($openai,['provider'=>'yandex','key'=>str_repeat('y',40),'folder'=>'folder-test','model'=>'yandexgpt-5.1','limit'=>25]);
foreach ([true,false] as $admin) {
    $status=eft_ai_status($yandex,3,$admin);
    verify_ai(!str_contains(json_encode($status),$secret) && !str_contains(json_encode($status),str_repeat('y',40)));
    verify_ai(isset($status['options'])===$admin);
}
foreach ([['provider'=>'arbitrary'],['provider'=>'openai','model'=>'bogus'],['provider'=>'yandex','model'=>'yandexgpt-lite','folder'=>'folder-test'],['provider'=>'local','limit'=>0]] as $invalid) {
    try {eft_ai_config($openai,$invalid+['limit'=>10]);throw new RuntimeException('Invalid configuration accepted');}
    catch(InvalidArgumentException) {}
}
$body="Нужен дом 30 м². +7 (999) 123-45-67\nme@example.org\nул. Пушкина, 22\nhttps://example.com/a";
foreach ([$openai,$yandex] as $cfg) {
    [$url,$headers,$payload]=eft_ai_request($cfg,$body,'natural');
    $gpt=$cfg['provider']==='openai';
    verify_ai(parse_url($url,PHP_URL_HOST)===($gpt?'api.openai.com':'ai.api.cloud.yandex.net'));
    verify_ai(str_contains($headers[1],$gpt?'Bearer '.$secret:'Api-Key '.str_repeat('y',40)));
    verify_ai($payload['model']===($gpt?'gpt-5-mini':'gpt://folder-test/yandexgpt-5.1'));
    verify_ai(!isset($payload['tools']) && !isset($payload['functions']));
    verify_ai(!preg_match('/999|example|Пушкина/',$payload['messages'][1]['content']));
    verify_ai(str_contains($payload['messages'][1]['content'],'30 м²'));
    verify_ai(str_contains($payload['messages'][0]['content'],'Лесная студия'));
    verify_ai(str_contains($payload['messages'][0]['content'],'пенополистирол'));
}
[$catalog,$facts]=eft_ai_catalog();
verify_ai(count($catalog)>=29 && count($facts)>=12);
$data=['summary'=>'Студия','reply'=>'Сколько спален нужно?','next'=>'Уточнить комнаты','projects'=>[
    ['id'=>'cabin-studio','reason'=>'30 м²'],['id'=>'unknown','reason'=>'Выдумка'],['id'=>'cabin-studio','reason'=>'Повтор'],
],'send'=>true];
$wrap=fn($d)=>['choices'=>[['message'=>['content'=>json_encode($d)]]]];
$parsed=eft_ai_parse($wrap($data),$catalog);
verify_ai(count($parsed['projects'])===1 && !isset($parsed['send']) && $parsed['reply']===$data['reply']);
$data['reply']='Гарантируем цену 200 000 рублей';
verify_ai(eft_ai_parse($wrap($data),$catalog)['reply']==='');
try {eft_ai_parse([], $catalog);throw new LogicException('Malformed response accepted');}catch(RuntimeException){}
echo "Offline provider formats, credentials, project validation, masking, pricing and drafts passed\n";
