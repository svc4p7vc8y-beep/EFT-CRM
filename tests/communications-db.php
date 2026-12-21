<?php
declare(strict_types=1);
if (getenv('CRM_TEST_DATABASE')!=='eft_crm_test') throw new RuntimeException('Isolated database required');
$configPath=__DIR__.'/../server/beget-api/config.local.php';
if (is_file($configPath)) { echo "::error::Communication test configuration unexpectedly exists\n";throw new RuntimeException('Refusing existing configuration'); }
file_put_contents($configPath,'<?php return '.var_export(['db_host'=>'127.0.0.1','db_name'=>'eft_crm_test','db_user'=>'root','db_password'=>'root','app_secret'=>str_repeat('t',40)],true).';');
try {
    require __DIR__.'/../server/beget-api/bootstrap.php';require __DIR__.'/../server/beget-api/avito.php';
    restore_exception_handler();crm_schema_ensure_v30();$db=crm_db();
    require_once __DIR__.'/../server/beget-api/assistant.php';
    crm_communication_texts_table();
    $db->beginTransaction();
    $insertText=$db->prepare('REPLACE INTO crm_communication_texts (id,body,updated_by) VALUES (?,?,1)');
    $insertText->execute([1,str_repeat('Длинный ответ.',1000)]);
    $insertText->execute([2,'Проверить комплектацию']);
    if(eft_ai_notes()!=='Проверить комплектацию' || (int)$db->query('SELECT CHAR_LENGTH(body) FROM crm_communication_texts WHERE id=1')->fetchColumn()<10000) throw new RuntimeException('Assistant notes or templates failed');
    $used=eft_ai_usage();
    if(eft_ai_usage($used+1)!==$used+1) throw new RuntimeException('Assistant quota failed');
    $db->rollBack();
    $users=[];$employees=[];
    foreach (['owner','manager','manager'] as $i=>$role) {
        $employee=crm_uuid();$employees[]=$employee;
        $db->prepare("INSERT INTO crm_employees (id,full_name,notes) VALUES (?,?,'')")->execute([$employee,'Notification '.$i]);
        $db->prepare("INSERT INTO crm_users (username,display_name,password_hash,role,employee_id) VALUES (?,?,'unused',?,?)")->execute(['notify-'.$i,'Notify '.$i,$role,$employee]);$users[]=(int)$db->lastInsertId();
    }
    $db->prepare('INSERT INTO crm_notification_preferences (user_id,all_events_enabled) VALUES (?,1)')->execute([$users[1]]);
    $client=crm_uuid();$site=crm_uuid();$lead=crm_uuid();
    $db->prepare("INSERT INTO crm_clients (id,display_name,notes,created_by) VALUES (?,'Photo client','',?)")->execute([$client,$users[0]]);
    $db->prepare("INSERT INTO crm_sites (id,client_id,name) VALUES (?,?,'House')")->execute([$site,$client]);
    $db->prepare("INSERT INTO crm_leads (id,site_id,public_number,owner_employee_id,notes) VALUES (?,?,'NOTIFY-1',?,'')")->execute([$lead,$site,$employees[0]]);
    foreach (['avito','max','email','telegram','whatsapp'] as $channel) {
        $id=crm_uuid();
        $db->prepare("INSERT INTO crm_communications (id,site_id,activity_type,channel,direction,external_key,body,attachments_json,occurred_at) VALUES (?,?,'message',?,'incoming',?,'Attachment message','[]',NOW())")->execute([$id,$site,$channel,$id]);
        crm_push_notify_site($site,$id);crm_push_notify_site($site,$id);
        $q=$db->prepare('SELECT user_id,target_path,title FROM crm_notifications WHERE event_key=?');$q->execute(['lead-message:'.$id]);$rows=$q->fetchAll();
        $ids=array_map('intval',array_column($rows,'user_id'));
        if (!in_array($users[0],$ids,true) || !in_array($users[1],$ids,true) || in_array($users[2],$ids,true) || count($ids)!==2) throw new RuntimeException('Notification recipients or deduplication failed: '.$channel);
        $label=['avito'=>'Авито','email'=>'Почта','max'=>'MAX','telegram'=>'Telegram','whatsapp'=>'WhatsApp'][$channel];
        if ($rows[0]['title']!==$label.' · Photo client · House' || crm_push_list($users[0])['items'][0]['title']!==$rows[0]['title']) throw new RuntimeException('Client notification title: '.$channel);
        if (!str_contains($rows[0]['target_path'],'#client/'.$lead.'?event='.$id)) throw new RuntimeException('Missing message deep link');
        $db->prepare('UPDATE crm_communications SET is_ignored=1 WHERE id=?')->execute([$id]);
        $db->prepare('DELETE FROM crm_notifications WHERE event_key=?')->execute(['lead-message:'.$id]);crm_push_notify_site($site,$id);
        $q->execute(['lead-message:'.$id]);if($q->fetch())throw new RuntimeException('Ignored message notified');
    }
    $id=crm_uuid();$db->prepare("INSERT INTO crm_communications (id,activity_type,channel,direction,external_key,body,attachments_json,occurred_at) VALUES (?,'message','email','incoming',?,'No client','[]',NOW())")->execute([$id,$id]);crm_push_notify_site('',$id);
    $q=$db->prepare('SELECT user_id FROM crm_notifications WHERE event_key=?');$q->execute(['message:'.$id]);$ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if(!in_array($users[0],$ids,true) || in_array($users[2],$ids,true))throw new RuntimeException('Unassigned inbox access failed');
    crm_avito_refresh_contact($site,['avatar'=>'https://www.avito.st/photo.png'],'chat');
    $db->prepare("UPDATE crm_clients SET notes='Edited' WHERE id=?")->execute([$client]);
    $q=$db->prepare('SELECT avito_avatar_url FROM crm_clients WHERE id=?');$q->execute([$client]);if($q->fetchColumn()!=='https://www.avito.st/photo.png')throw new RuntimeException('Avatar missing');
    $public=crm_public_workspace();$found=array_values(array_filter($public['clients'],static fn($c)=>$c['id']===$client));if(($found[0]['avitoAvatar'] ?? '')!=='https://www.avito.st/photo.png')throw new RuntimeException('Avatar not exposed to UI');
    // No real provider requests or subscriptions. Exercise both history and webhook imports.
    $config = ['account_id'=>'123', 'chat_site_ids'=>['test-chat'=>$site]];
    $before = (int)$db->query('SELECT COUNT(*) FROM crm_notifications')->fetchColumn();
    foreach ([
        ['created'=>time()-86400], ['created'=>(time()-86400)*1000], ['created'=>0],
        ['type'=>'system'], ['type'=>'deleted'], ['isRead'=>true], ['direction'=>'out'], ['author_id'=>123],
    ] as $case) {
        $message = $case + ['id'=>crm_uuid(), 'created'=>time(), 'content'=>['text'=>'History']];
        if (!crm_avito_import_message($config,'test-chat',$message,[],$key) || $key !== null) throw new RuntimeException('Unexpected history alert');
    }
    $workspace = json_decode(json_encode(crm_public_workspace(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    $editor = ['id'=>$users[2],'role'=>'owner','employeeId'=>$employees[2]];
    crm_workspace_save($workspace, $editor, $workspace['workspaceRevision'], false);
    if ((int)$db->query('SELECT COUNT(*) FROM crm_notifications')->fetchColumn() !== $before) throw new RuntimeException('Workspace save replayed messages');
    if ((int)$db->query("SELECT COUNT(*) FROM crm_communications WHERE body='History' AND author_id IS NULL")->fetchColumn() !== 8) throw new RuntimeException('Lost history or incorrectly attributed to editor');

    $subscribe = $db->prepare("INSERT INTO crm_push_subscriptions (user_id,endpoint_hash,endpoint,p256dh,auth_key) VALUES (?,?,?,'unused','unused')");
    foreach (['phone','desktop'] as $name) $subscribe->execute([$users[0],hash('sha256',$name),$name]);
    $message = ['id'=>crm_uuid(), 'created'=>time()-60, 'content'=>['text'=>'Fresh']];
    if (!crm_avito_import_message($config,'test-chat',$message,[],$key) || !$key) throw new RuntimeException('Fresh message missed');
    if (crm_avito_import_message($config,'test-chat',$message)) throw new RuntimeException('Webhook replay imported');
    $calls = [];
    $simulate = static function(array $device, string $payload, array $options) use (&$calls): string {
        $name = $device['endpoint'];
        $calls[$name] = ($calls[$name] ?? 0)+1;
        if ($options['TTL'] > CRM_MESSAGE_LIFETIME-60 || $options['TTL'] < 1) return 'retry';
        return $name === 'phone' && $calls[$name] === 1 ? 'retry' : 'sent';
    };
    if (crm_push_deliver(50,$key,$simulate) !== 1) throw new RuntimeException('First delivery failed');
    $db->prepare('UPDATE crm_notifications SET next_attempt_at=NOW() WHERE event_key=?')->execute([$key]);
    if (crm_push_deliver(50,$key,$simulate) !== 1 || $calls['phone'] !== 2 || $calls['desktop'] !== 1) throw new RuntimeException('Wrong device retried');
    $message['id'] = crm_uuid();
    crm_avito_import_message($config,'test-chat',$message,[],$key);
    crm_push_read_lead($users[0],$lead);
    if (!$key || crm_push_list($users[0])['leadUnread'] || crm_push_deliver(50,$key,$simulate)) throw new RuntimeException('Read deep link still notified');
    if (!crm_push_list($users[1])['leadUnread']) throw new RuntimeException('Read changed another employee');
    $message['id'] = crm_uuid();
    crm_avito_import_message($config,'test-chat',$message,[],$key);
    $db->prepare("UPDATE crm_communications SET occurred_at=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE external_key=?")->execute(['avito-'.$message['id']]);
    if (!$key || crm_push_deliver(50,$key,$simulate) || array_sum($calls)!==3) throw new RuntimeException('Stale queue replayed');
    // The author, a chat member and an unassigned viewer all have access.
    // No outgoing alert for a muted account or one without client access.
    foreach (['viewer','employee','viewer'] as $i=>$role) {
        $db->prepare("INSERT INTO crm_users (username,display_name,password_hash,role,active) VALUES (?,?,'unused',?,?)")
           ->execute(['reply-test-'.$i,'Reply '.$i,$role,$i===2?0:1]);
        $users[]=(int)$db->lastInsertId();
    }
    foreach ([1=>'sender-phone',3=>'viewer-phone',4=>'no-access',5=>'inactive'] as $i=>$endpoint) {
        $subscribe->execute([$users[$i],hash('sha256',$endpoint),$endpoint]);
    }
    $db->prepare('UPDATE crm_sites SET manager_employee_id=? WHERE id=?')->execute([$employees[2],$site]);
    $thread=crm_uuid();
    $db->prepare("INSERT INTO crm_chat_threads (id,thread_type,title,context_id) VALUES (?,'lead','House',?)")->execute([$thread,$lead]);
    $db->prepare("INSERT INTO crm_chat_members (thread_id,user_id) VALUES (?,?)")->execute([$thread,$users[2]]);
    $subscribe->execute([$users[2],hash('sha256','tablet'),'tablet']);
    $author=['id'=>$users[1],'displayName'=>'Мария'];
    $id=crm_uuid();
    $insert=$db->prepare("INSERT INTO crm_communications (id,site_id,channel,direction,external_key,body,delivery_status,occurred_at,author_id,is_read) VALUES (?,?,'email','outgoing',?,?,?,NOW(),?,1)");
    $insert->execute([$id,$site,$id,"  Добрый\nдень!  ".str_repeat('Дом ',80),'sent',$author['id']]);
    if (crm_push_notify_site($site,$id)!==null) throw new RuntimeException('Imported outgoing message notified');
    $key=crm_push_notify_site($site,$id,$author);
    crm_push_notify_site($site,$id,$author);
    $q=$db->prepare('SELECT user_id FROM crm_notifications WHERE event_key=? ORDER BY user_id');
    $q->execute([$key]);
    $ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if (array_values(array_intersect($users,$ids))!==array_slice($users,0,4)) throw new RuntimeException('Outgoing recipients');
    // Simulate the open lead being auto-read before the first dispatch.
    crm_push_read_lead($author['id'],$lead);
    $previews=[];
    $collect=static function($device,$payload) use (&$previews) {
        $previews[$device['endpoint']]=json_decode($payload,true);
        return 'sent';
    };
    if (crm_push_deliver(1,$key,$collect)!==5 || count($previews)!==5 || crm_push_deliver(1,$key,$collect)) throw new RuntimeException('Group delivery or duplicate');
    if (!isset($previews['sender-phone'],$previews['viewer-phone']) || $previews['sender-phone']['url']!=='#client/'.$lead.'?event='.$id) throw new RuntimeException('Author, viewer or deep link missing');
    $preview=$previews['tablet'];
    if (!str_contains($preview['title'],'Мария · Почта') || !str_contains($preview['title'],'Photo client') ||
        !str_starts_with($preview['body'],'Добрый день! Дом') || mb_strlen($preview['body'])!==200 || !str_ends_with($preview['body'],'…')) throw new RuntimeException('Outgoing preview');
    $db->prepare("UPDATE crm_notifications SET body='Откройте заявку для ответа.' WHERE event_key=?")->execute([$key]);
    $old=crm_push_list($users[2])['items'][0];
    if ($old['body']!==$preview['body'] || !$old['popup']) throw new RuntimeException('Legacy preview');
    $db->prepare("INSERT INTO crm_notification_preferences (user_id,message_enabled) VALUES (?,0)")->execute([$users[2]]);
    $db->prepare('UPDATE crm_sites SET manager_employee_id=NULL WHERE id=?')->execute([$site]);
    if (crm_push_list($users[2])['items'][0]['popup']) throw new RuntimeException('Muted popup');
    $id=crm_uuid();
    $insert->execute([$id,$site,$id,'Следующий ответ','sent',$author['id']]);
    $key=crm_push_notify_site($site,$id,$author);
    $q->execute([$key]);
    $ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if (array_values(array_intersect($users,$ids))!==[$users[0],$users[1],$users[3]]) throw new RuntimeException('Muted device');
    $db->prepare("UPDATE crm_users SET role='employee' WHERE id=?")->execute([$users[3]]);
    $previews=[];
    if (crm_push_deliver(1,$key,$collect)!==3 || isset($previews['viewer-phone']) || isset($previews['tablet'])) throw new RuntimeException('Revoked access');
    $db->prepare("UPDATE crm_users SET role='viewer' WHERE id=?")->execute([$users[3]]);
    // Restore the original device set before the incoming-message checks.
    $db->prepare('UPDATE crm_push_subscriptions SET active=0 WHERE user_id=?')->execute([$author['id']]);
    $id=crm_uuid();
    $insert->execute([$id,$site,$id,'Ошибка отправки','error',$author['id']]);
    if (crm_push_notify_site($site,$id,$author)!==null) throw new RuntimeException('Failed message notified');
    // Real incoming path with a generic ad title and an explicitly stated house size.
    $db->prepare('UPDATE crm_clients SET display_name=? WHERE id=?')->execute(['Клиент Авито',$client]);
    $db->prepare('UPDATE crm_sites SET name=? WHERE id=?')->execute(['Дома под ключ',$site]);
    $meta=json_encode([['kind'=>'sender','name'=>'Александр'],['kind'=>'avito_ad','title'=>'Дома под ключ']],JSON_UNESCAPED_UNICODE);
    $id=crm_uuid();
    $body='Здравствуйте! Сколько стоит одноэтажный дом 90 м² под ключ?';
    $db->prepare("INSERT INTO crm_communications (id,site_id,activity_type,channel,direction,external_key,body,attachments_json,occurred_at,is_read) VALUES (?,?,'message','avito','incoming',?,?,?,NOW(),0)")->execute([$id,$site,$id,$body,$meta]);
    $key=crm_push_notify_site($site,$id);
    $previews=[];
    if (!$key || crm_push_deliver(50,$key,$collect)!==2) throw new RuntimeException('Client push delivery');
    $expected='Авито · Александр · Дом 90 м²';
    foreach ($previews as $payload) {
        if ($payload['title']!==$expected || $payload['body']!==$body || $payload['url']!=='#client/'.$lead.'?event='.$id) throw new RuntimeException('Wrong client push preview');
    }
    if (crm_push_list($users[0])['items'][0]['title']!==$expected) throw new RuntimeException('Duplicate client context in popup');
    $data=['channel'=>'avito','attachments_json'=>$meta,'body'=>'Участок 1000 м² в 300 км от города'];
    if (crm_push_incoming_title('Авито',$data)!=='Авито · Александр · Дома под ключ') throw new RuntimeException('Unrelated measurements in title');
    $data['building_brief_json']=json_encode(['buildingType'=>'Баня','approxArea'=>'37.5']);
    if (crm_push_incoming_title('Авито',$data)!=='Авито · Александр · Баня 37,5 м²') throw new RuntimeException('Brief title');
    // An unassigned email stays restricted to users with inbox access.
    $id=crm_uuid();
    $insert->execute([$id,null,$id,'Письмо','sent',$users[0]]);
    $key=crm_push_notify_site('',$id,['id'=>$users[0],'displayName'=>'Владелец']);
    $q->execute([$key]);
    $ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if (array_values(array_intersect($users,$ids))!==[$users[0]]) throw new RuntimeException('Unassigned inbox visibility');
    $previews=[];
    if (crm_push_deliver(1,$key,$collect)!==2 || $previews['phone']['url']!=='#communications?message='.$id) throw new RuntimeException('Unassigned reply delivery');
    // The only assigned employee is the sender. A regular, unassigned manager
    // must still receive a new Avito reply without subscribing to all events.
    $db->prepare("UPDATE crm_notification_preferences SET all_events_enabled=0 WHERE user_id=?")->execute([$users[1]]);
    $db->prepare("UPDATE crm_push_subscriptions SET active=1 WHERE user_id=?")->execute([$users[1]]);
    $id=crm_uuid();
    $insert->execute([$id,$site,$id,'Стоимость рассчитали','sent',$users[0]]);
    $db->prepare("UPDATE crm_communications SET channel='avito' WHERE id=?")->execute([$id]);
    $key=crm_push_notify_site($site,$id,['id'=>$users[0],'displayName'=>'Владелец']);
    $previews=[];
    $retry=static function($device,$payload) use ($collect) {
        $collect($device,$payload);
        return $device['endpoint']==='phone' ? 'retry' : 'sent';
    };
    crm_push_read_lead($users[0],$lead);
    if (crm_push_deliver(1,$key,$retry)!==3 || count($previews)!==4 || !isset($previews['phone'],$previews['desktop'],$previews['sender-phone'],$previews['viewer-phone'])) throw new RuntimeException('Only author assigned');
    $db->prepare("UPDATE crm_notifications SET next_attempt_at=NOW() WHERE event_key=?")->execute([$key]);
    if (crm_push_deliver(1,$key,$collect)) throw new RuntimeException('Read reply retried');
    echo "Channel notifications, reply visibility, sender devices, silent history, read links and retries passed\n";
} catch (Throwable $failure) {
    echo '::error::Communications fixture: '.str_replace(["\r","\n"], ' ', $failure->getMessage())." at line ".$failure->getLine()."\n";
    throw $failure;
} finally { unlink($configPath); }
