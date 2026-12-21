<?php
declare(strict_types=1);
// Deployment diagnostics only: never expose credentials or customer content over HTTP.
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require __DIR__.'/bootstrap.php';require __DIR__.'/avito.php';
restore_exception_handler();
// Upload generated fixtures only. No customer data, chat lookups or message API.
if ($argv===[$argv[0],'--test-upload']) {
    ini_set('display_errors','0');
    try {
        $config=crm_integration_config('avito');
        if (empty($config['enabled'])) throw new RuntimeException();
        $token=crm_avito_token($config);
        $account=(string)$config['account_id'];
        $image=imagecreatetruecolor(640,480);
        imagefill($image,0,0,0xf1f5f9);
        imagefilledrectangle($image,140,190,500,370,0x3e718d);
        imagefilledpolygon($image,[90,190,320,52,550,190],0x164666);
        imagefilledrectangle($image,205,230,290,310,0xffffff);
        imagefilledrectangle($image,355,230,435,370,0x172c42);
    } catch (Throwable) {
        fwrite(STDERR,"Cannot prepare Avito photo check. Verify integration and PHP GD.\n");
        exit(1);
    }
    $failed=false;
    foreach (['jpeg','png','webp'] as $format) {
        $temp=tempnam(sys_get_temp_dir(),'eft-probe-');
        try {
            if (!$temp || !('image'.$format)($image,$temp)) throw new RuntimeException();
            $file=['path'=>$temp,'name'=>'test.'.$format,'mime'=>'image/'.$format];
            $imageId=crm_avito_upload_image($token,$account,$file);
            printf("Avito %s: upload OK, ID format %s\n",$format,str_contains($imageId,'.')?'dotted':'plain');
        } catch (Throwable $error) {
            $failed=true;
            $reason=preg_match('/код (\d{3})/u',$error->getMessage(),$match) ? 'HTTP '.$match[1] :
                (str_contains($error->getMessage(),'не подтвердил') ? 'unexpected upload response' : 'image preparation or connection');
            printf("Avito %s: failed (%s)\n",$format,$reason);
        } finally {
            if ($temp && is_file($temp)) unlink($temp);
        }
    }
    exit($failed ? 1 : 0);
}
crm_schema_ensure_v30();
$report=[];
foreach (['mail','telegram','max','avito'] as $channel) {
    $config=crm_integration_config($channel);
    if (empty($config['enabled'])) { $report[$channel]=['configured'=>false];continue; }
    try {
        if ($channel==='mail') {
            if (!function_exists('imap_open')) throw new RuntimeException('imap_unavailable');
            imap_timeout(IMAP_OPENTIMEOUT,10);
            $imap=@imap_open('{'.$config['imap_host'].':'.(int)($config['imap_port'] ?? 993).'/imap/ssl/validate-cert}INBOX',(string)$config['imap_user'],(string)$config['imap_password'],OP_READONLY,1);
            if (!$imap) throw new RuntimeException('mail_connection_failed');
            imap_close($imap);$report[$channel]=['configured'=>true,'connected'=>true];
        } elseif ($channel==='telegram') {
            $info=crm_http_get_json('https://api.telegram.org/bot'.$config['bot_token'].'/getWebhookInfo');
            $report[$channel]=['configured'=>true,'connected'=>!empty($info['ok']),'webhookRegistered'=>!empty($info['result']['url']),'pendingUpdates'=>(int)($info['result']['pending_update_count'] ?? 0),'webhookHasError'=>!empty($info['result']['last_error_message'])];
        } elseif ($channel==='max') {
            $info=crm_http_get_json('https://platform-api2.max.ru/subscriptions',['Authorization: '.$config['bot_token']]);
            $report[$channel]=['configured'=>true,'connected'=>true,'webhookCount'=>count($info['subscriptions'] ?? [])];
        } else {
            $token=crm_avito_token($config);$account=(string)$config['account_id'];
            $info=crm_avito_request($token,'POST','/messenger/v1/subscriptions',[]);
            $report[$channel]=['configured'=>true,'connected'=>true,'webhookCount'=>count($info['subscriptions'] ?? [])];
            $chats=crm_avito_request($token,'GET','/messenger/v2/accounts/'.$account.'/chats?limit=100&offset=0');$updated=0;
            foreach ($chats['chats'] ?? [] as $chat) {
                $id=crm_avito_chat_id((string)($chat['id'] ?? ''));
                $q=crm_db()->prepare("SELECT site_id FROM crm_communications WHERE channel='avito' AND site_id IS NOT NULL AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind','avito_chat','id',?)) LIMIT 1");$q->execute([$id]);$site=$q->fetchColumn();
                if ($site && crm_avito_refresh_contact(crm_resolve_site((string)$site),crm_avito_chat_metadata($chat,$account),$id))$updated++;
            }
            if ($updated)crm_db()->exec("UPDATE crm_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key='workspace_revision'");
            $report[$channel]['contactsRefreshed']=$updated;
        }
    } catch (Throwable $failure) { $report[$channel]=['configured'=>true,'connected'=>false,'checkFailed'=>true]; }
}
$report['whatsapp']=['configured'=>false,'note'=>'No WhatsApp Business API connector configured'];
$report['push']=['activeDevices'=>(int)crm_db()->query('SELECT COUNT(*) FROM crm_push_subscriptions WHERE active=1')->fetchColumn(),
    'pending'=>(int)crm_db()->query('SELECT COUNT(*) FROM crm_notifications WHERE '.crm_push_pending_filter().' AND push_attempts<3')->fetchColumn(),
    'failed'=>(int)crm_db()->query('SELECT COUNT(*) FROM crm_notifications WHERE '.crm_push_pending_filter().' AND push_attempts>=3')->fetchColumn()];
echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n";

foreach ($report as $name=>$check) echo '::notice::CRM '.$name.': '.json_encode($check,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
