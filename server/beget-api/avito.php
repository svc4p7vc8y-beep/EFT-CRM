<?php
declare(strict_types=1);

function crm_avito_token(array $config): string {
    $clientId = (string)($config['client_id'] ?? '');
    $clientSecret = (string)($config['client_secret'] ?? '');
    if ($clientId === '' || $clientSecret === '') throw new RuntimeException('Укажите Client ID и Client Secret Авито.');
    $curl = curl_init('https://api.avito.ru/token');
    if ($curl === false) throw new RuntimeException('Не удалось подготовить запрос к Авито.');
    curl_setopt_array($curl, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS=>http_build_query(['grant_type'=>'client_credentials','client_id'=>$clientId,'client_secret'=>$clientSecret])]);
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    $data = is_string($raw) ? json_decode($raw,true) : null;
    if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['access_token'])) throw new RuntimeException('Авито отклонил ключи API. Проверьте доступ к Messenger API и данные приложения.');
    return (string)$data['access_token'];
}

function crm_avito_messenger_url(string $path): string {
    if (!preg_match('#^/messenger/[a-zA-Z0-9/_?=&%~-]+$#D',$path)) throw new InvalidArgumentException('Недопустимый адрес API Авито.');
    return 'https://api.avito.ru'.$path;
}

function crm_avito_request(string $token, string $method, string $path, ?array $body = null): array {
    $curl = curl_init(crm_avito_messenger_url($path));
    if ($curl === false) throw new RuntimeException('Не удалось подготовить запрос к Авито.');
    $options = [CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json']];
    if ($method === 'POST') { $options[CURLOPT_POST]=true; $options[CURLOPT_HTTPHEADER][]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($body ?? [],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
    curl_setopt_array($curl,$options);
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    $data = is_string($raw) ? json_decode($raw,true) : null;
    if ($status < 200 || $status >= 300) throw new RuntimeException('Авито вернул ошибку '.($status ?: 'соединения').'. Проверьте доступ к мессенджеру и повторите попытку.');
    return is_array($data) ? $data : [];
}

function crm_avito_callback_url(array $config): string {
    $secret=(string)($config['webhook_secret'] ?? '');
    if (!preg_match('/^[a-f0-9]{48}$/D',$secret)) throw new RuntimeException('Avito callback key missing');
    return 'https://crm.eftsip.ru/api/api.php?action=connectors.avito.webhook&key='.$secret;
}

// Only restore this CRM's previously configured subscription. Never remove or
// replace another receiver, or print the callback URL (it contains a secret).
function crm_avito_check_subscription(array $config, callable $request, bool $restore): string {
    $url=crm_avito_callback_url($config);
    $read=static function() use ($request) {
        $response=$request('/messenger/v1/subscriptions',[]);
        $entries=$response['subscriptions'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) throw new RuntimeException('Unknown Avito subscription response');
        return $entries;
    };
    $subscriptions=$read();
    if (in_array($url,array_column($subscriptions,'url'),true)) return 'active';
    if ($subscriptions) return 'different_receiver';
    if (!$restore || empty($config['enabled'])) return 'missing';
    $request('/messenger/v3/webhook',['url'=>$url]);
    return in_array($url,array_column($read(),'url'),true) ? 'restored' : 'unconfirmed';
}

function crm_avito_chat_id(string $value): string {
    if (!preg_match('/^[A-Za-z0-9_~-]{1,100}$/D',$value)) throw new InvalidArgumentException('Некорректный идентификатор диалога Авито.');
    return $value;
}

function crm_avito_chat_metadata(array $chat, string $accountId): array {
    $name = 'Собеседник Авито';
    $avatar = '';
    foreach ((array)($chat['users'] ?? []) as $participant) {
        if (!is_array($participant) || (string)($participant['id'] ?? '') === $accountId) continue;
        if (trim((string)($participant['name'] ?? '')) !== '') $name=crm_text($participant['name'],100);
        $photo = (array)($participant['public_user_profile']['avatar'] ?? []);
        foreach ([$photo['images']['256x256'] ?? '', $photo['default'] ?? '', ...array_values((array)($photo['images'] ?? []))] as $candidate) {
            $avatar = crm_avito_avatar_url($candidate);
            if ($avatar !== '') break;
        }
        break;
    }
    $ad = is_array($chat['context']['value'] ?? null) ? $chat['context']['value'] : [];
    $url = (string)($ad['url'] ?? '');
    if (!preg_match('~^https://(?:www\.)?avito\.ru/~i',$url)) $url = '';
    return ['sender'=>$name,'avatar'=>$avatar,'adTitle'=>crm_text($ad['title'] ?? '',200),'adUrl'=>$url,'itemId'=>crm_text($ad['id'] ?? '',30)];
}

function crm_avito_avatar_url(mixed $value): string {
    if (!is_string($value) || strlen($value)>2048) return '';
    $parts=parse_url($value);
    if (!$parts || ($parts['scheme'] ?? '')!=='https' || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port']!==443)) return '';
    return preg_match('/(^|\.)(avito\.ru|avito\.st|avito\.net)$/i',(string)($parts['host'] ?? '')) ? $value : '';
}

function crm_avito_refresh_contact(string $siteId,array $meta,string $chatId): bool {
    if($siteId==='')return false;
    $db=crm_db();$changed=false;$sender=trim((string)($meta['sender'] ?? ''));$title=trim((string)($meta['adTitle'] ?? ''));
    $avatar=crm_avito_avatar_url($meta['avatar'] ?? '');
    if ($avatar!=='') {
        $q=$db->prepare('UPDATE crm_clients c JOIN crm_sites s ON s.client_id=c.id SET c.avito_avatar_url=? WHERE s.id=? AND c.avito_avatar_url<>?');
        $q->execute([$avatar,$siteId,$avatar]);$changed=$changed || $q->rowCount()>0;
    }
    if($sender!=='' && !in_array($sender,['Клиент Авито','Собеседник Авито','Авито'],true)) {
        $q=$db->prepare("UPDATE crm_clients c JOIN crm_sites s ON s.client_id=c.id SET c.display_name=? WHERE s.id=? AND c.display_name IN ('Клиент Авито','Собеседник Авито','Авито','')");$q->execute([$sender,$siteId]);$changed=$changed || $q->rowCount()>0;
    }
    if($title!=='') {$q=$db->prepare("UPDATE crm_sites SET name=? WHERE id=? AND name IN ('Обращение из Авито','Обращение из Авито ','')");$q->execute([$title,$siteId]);$changed=$changed || $q->rowCount()>0;}
    $q=$db->prepare("SELECT id,direction,subject,attachments_json FROM crm_communications WHERE site_id=? AND channel='avito' AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind','avito_chat','id',?))");$q->execute([$siteId,$chatId]);
    foreach($q->fetchAll() as $row) {
        $entries=json_decode((string)$row['attachments_json'],true) ?: []; $updated=false;$hasAd=false;
        foreach($entries as &$entry) {
            if(($entry['kind'] ?? '')==='sender' && $row['direction']==='incoming' && $sender!=='' && in_array($entry['name'] ?? '',['','Клиент Авито','Собеседник Авито','Авито'],true) && ($entry['name'] ?? '')!==$sender) {$entry['name']=$sender;$updated=true;}
            if(($entry['kind'] ?? '')==='avito_ad')$hasAd=true;
        } unset($entry);
        if(!$hasAd && $title!=='') {$entries[]=['kind'=>'avito_ad','title'=>$title,'url'=>$meta['adUrl'] ?? '','itemId'=>$meta['itemId'] ?? ''];$updated=true;}
        $subject=$row['subject'] ?: $title;
        if($updated || $subject!==$row['subject']) {$update=$db->prepare('UPDATE crm_communications SET attachments_json=?,subject=? WHERE id=?');$update->execute([json_encode($entries,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$subject,$row['id']]);$changed=true;}
    }
    return $changed;
}

function crm_avito_media(array $content): array {
    $sources = [];
    foreach (['file', 'document', 'video', 'audio'] as $kind) {
        $file = $content[$kind] ?? null;
        if (is_array($file) && is_string($file['url'] ?? $file['link'] ?? null)) $sources[] = ['url'=>$file['url'] ?? $file['link'], 'name'=>$file['name'] ?? $file['filename'] ?? $file['file_name'] ?? 'Файл из Авито'];
    }
    if (is_string($content['image']['url'] ?? null)) $sources[]=['url'=>$content['image']['url'],'name'=>'Фото из Авито'];
    $sizes = $content['image']['sizes'] ?? [];
    if (is_array($sizes) && $sizes) {
        uksort($sizes, static fn($a,$b) => (int)explode('x',(string)$b)[0] <=> (int)explode('x',(string)$a)[0]);
        foreach ($sizes as $url) if (is_string($url)) { $sources[]=['url'=>$url,'name'=>'Фото из Авито']; break; }
    }
    $result = [];
    foreach (array_slice($sources,0,8) as $source) {
        $parts = parse_url($source['url']); $host = strtolower((string)($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || !preg_match('/(^|\.)(avito\.ru|avito\.st|avito\.net)$/', $host) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) continue;
        $directory = dirname(__DIR__).'/uploads/communications';
        if (!is_dir($directory) && !mkdir($directory,0770,true) && !is_dir($directory)) continue;
        $temporary = tempnam($directory,'avito-'); if ($temporary === false) continue;
        $stream = fopen($temporary,'wb'); if ($stream === false) { unlink($temporary); continue; }
        $size=0; $curl=curl_init($source['url']);
        curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use($stream,&$size):int { if ($size+strlen($chunk)>25*1024*1024) return 0; $written=fwrite($stream,$chunk); $size+=(int)$written; return (int)$written; }]);
        curl_exec($curl); $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl); fclose($stream);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($temporary);
        $extensions=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf','text/plain'=>'txt','application/zip'=>'zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>'xlsx'];
        if ($status!==200 || !$size || !isset($extensions[$mime])) { unlink($temporary); continue; }
        $key='m-'.bin2hex(random_bytes(16)).'.'.$extensions[$mime];
        if (!rename($temporary,$directory.'/'.$key)) { unlink($temporary); continue; }
        $result[]=['kind'=>'avito_media','key'=>$key,'name'=>crm_text($source['name'],220),'mime'=>$mime,'size'=>$size,'url'=>'/api/api.php?action=communications.file&key='.rawurlencode($key)];
    }
    return $result;
}

function crm_avito_import_message(array $config, string $chatId, array $message, array $metadata = [], ?string &$notificationKey = null): bool {
    $notificationKey = null;
    $id = (string)($message['id'] ?? '');
    if ($id === '' || strlen($id) > 200 || !preg_match('/^[A-Za-z0-9_~-]+$/D',$id)) return false;
    $sentQuery=crm_db()->prepare("SELECT id FROM crm_communications WHERE channel='avito' AND direction='outgoing' AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind','avito_sent','id',?)) LIMIT 1");
    $sentQuery->execute([$id]);if($sentQuery->fetchColumn())return false;
    $existingQuery=crm_db()->prepare('SELECT id,attachments_json FROM crm_communications WHERE external_key=? LIMIT 1');
    $existingQuery->execute(['avito-'.$id]); $existing=$existingQuery->fetch();
    $oldEntries=$existing ? (json_decode((string)$existing['attachments_json'],true) ?: []) : [];
    $mappedSite=(string)($config['chat_site_ids'][$chatId] ?? '');
    if ($mappedSite === '') $mappedSite=crm_external_conversation_site('avito',$chatId,(string)($metadata['sender'] ?? 'Клиент Авито'),(string)($metadata['adTitle'] ?? ''));
    $mappedSite=crm_resolve_site($mappedSite);
    crm_avito_refresh_contact($mappedSite,$metadata,$chatId);
    if ($existing && array_filter($oldEntries,static fn($entry)=>($entry['kind'] ?? '')==='avito_media')) return false;
    $own = isset($message['author_id'], $config['account_id']) && (string)$message['author_id'] === (string)$config['account_id'];
    $direction = $own || ($message['direction'] ?? 'in') === 'out' ? 'outgoing' : 'incoming';
    $content = is_array($message['content'] ?? null) ? $message['content'] : [];
    $kind = (string)($message['type'] ?? 'text');
    $body = trim((string)($content['text'] ?? $content['link']['text'] ?? $content['item']['title'] ?? ''));
    if ($body === '') $body = match ($kind) { 'file'=>'Документ из Авито','document'=>'Документ из Авито','image'=>'Фото в Авито','voice'=>'Голосовое сообщение в Авито','call'=>'Звонок через Авито','deleted'=>'Сообщение удалено','system'=>'Системное сообщение Авито',default=>'Сообщение в Авито' };
    $body = crm_text($body,20000);
    $media=crm_avito_media($content);
    if ($existing) {
        if (!$media) {
            if (!in_array($kind,['file','document','image','voice','video'],true) || array_filter($oldEntries,static fn($entry)=>($entry['kind'] ?? '')==='avito_media_unavailable' || !empty($entry['key']))) return false;
            $media=[['kind'=>'avito_media_unavailable','name'=>in_array($kind,['file','document'],true)?'Документ из Авито':'Вложение из Авито','chatId'=>$chatId]];
        }
        $update=crm_db()->prepare('UPDATE crm_communications SET attachments_json=?,body=? WHERE id=?');
        $update->execute([json_encode([...$oldEntries,...$media],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$body,$existing['id']]);
        return true;
    }
    $sender = (string)($metadata['sender'] ?? 'Собеседник Авито');
    $attachments = [['kind'=>'avito_chat','id'=>$chatId],['kind'=>'sender','name'=>$sender],['kind'=>'workflow','status'=>$direction==='incoming'?'reply':'waiting','followUpAt'=>'']];
    if (!empty($metadata['adTitle']) || !empty($metadata['adUrl'])) $attachments[] = ['kind'=>'avito_ad','title'=>(string)($metadata['adTitle'] ?? ''),'url'=>(string)($metadata['adUrl'] ?? ''),'itemId'=>(string)($metadata['itemId'] ?? '')];
    $attachments = [...$attachments,...$media];
    if (!$media && in_array($kind,['image','file','document','video','voice'],true)) $attachments[]=['kind'=>'avito_media_unavailable','name'=>in_array($kind,['file','document'],true)?'Документ из Авито':'Вложение из Авито','chatId'=>$chatId];
    $siteId = $mappedSite;
    $site = null;
    if ($siteId !== '') { $check=crm_db()->prepare('SELECT id FROM crm_sites WHERE id=?'); $check->execute([$siteId]); $site=$check->fetchColumn() ?: null; }
    $created = (int)($message['created'] ?? 0);
    if ($created >= 1000000000000) $created = intdiv($created, 1000);
    $dated = $created >= 946684800 && $created <= time()+300;
    if (!$dated) $created=time(); // Storage fallback only, never evidence of a new message.
    $read = $direction === 'outgoing' || !empty($message['isRead']) || !empty($message['is_read']);
    $externalKey = 'avito-'.$id;
    $statement = crm_db()->prepare("INSERT IGNORE INTO crm_communications (id,site_id,task_id,activity_type,channel,direction,external_key,subject,body,is_read,attachments_json,delivery_status,delivery_error,occurred_at,author_id,author_employee_id) VALUES (?,?,NULL,'message','avito',?,?,?, ?,?,?,?,'',?,NULL,NULL)");
    $eventId = crm_uuid();
    $statement->execute([$eventId,$site,$direction,$externalKey,crm_text($metadata['adTitle'] ?? '',200),$body,(int)$read,json_encode($attachments,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'delivered',date('Y-m-d H:i:s',$created)]);
    if ($statement->rowCount() && !$read && $dated && !in_array($kind,['system','deleted'],true)) {
        try { $notificationKey = crm_push_notify_site((string)($site ?: ''),$eventId); } catch (Throwable $error) { error_log('EFT CRM Avito push failed: '.$error->getMessage()); }
    }
    return $statement->rowCount() > 0;
}

// Track the scheduler and push callbacks separately. Manual imports must never
// make a stopped background job look healthy. Do not store customer data here.
function crm_avito_record_sync(string $source, array $config, ?array $summary = []): void {
    try {
        $value = ['time'=>time(), 'ok'=>$summary !== null, 'skipped'=>(int)($summary['skipped'] ?? 0)];
        $key = 'avito_sync_'.$source.'_'.($config['account_id'] ?? '');
        crm_db()->prepare('INSERT INTO crm_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
            ->execute([$key,json_encode($value)]);
    } catch (Throwable) {
        error_log('EFT CRM: cannot save Avito sync status');
    }
}

function crm_avito_sync(array $config, int $chatLimit = 30): array {
    $accountId = (string)($config['account_id'] ?? '');
    if (!preg_match('/^\d{1,20}$/',$accountId)) throw new RuntimeException('Укажите ID профиля Авито.');
    $token=crm_avito_token($config);
    $list=crm_avito_request($token,'GET','/messenger/v2/accounts/'.$accountId.'/chats?limit='.$chatLimit.'&offset=0');
    if (!is_array($list['chats'] ?? null)) throw new RuntimeException('Авито не вернул список диалогов.');
    $chats=$list['chats'];
    $skipped=0; $contactUpdates=0; $imported=0; $processed=0; $metadataMap=is_array($config['chat_metadata'] ?? null)?$config['chat_metadata']:[];
    foreach ($chats as $chat) {
        if (!is_array($chat)) { $skipped++; continue; }
        try { $chatId=crm_avito_chat_id((string)($chat['id'] ?? '')); } catch (InvalidArgumentException) { $skipped++; continue; }
        $meta=crm_avito_chat_metadata($chat,$accountId); $metadataMap[$chatId]=$meta;
        $siteId=(string)($config['chat_site_ids'][$chatId] ?? '') ?: crm_external_conversation_site('avito',$chatId,$meta['sender'],$meta['adTitle']);
        if(crm_avito_refresh_contact($siteId,$meta,$chatId))$contactUpdates++;
        $messages=crm_avito_request($token,'GET','/messenger/v3/accounts/'.$accountId.'/chats/'.rawurlencode($chatId).'/messages/?limit=100&offset=0');
        if (!array_is_list($messages)) $messages=$messages['messages'] ?? [];
        if (!is_array($messages)) $messages=[];
        foreach (array_reverse($messages) as $message) if (is_array($message) && crm_avito_import_message($config,$chatId,$message,$meta)) $imported++;
        $processed++;
    }
    $config['chat_metadata']=array_slice($metadataMap,-500,null,true);
    crm_store_private_integration('avito',$config);
    if ($imported || $contactUpdates) crm_db()->exec("UPDATE crm_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key='workspace_revision'");
    return ['chats'=>$processed,'skipped'=>$skipped,'imported'=>$imported,'contactsUpdated'=>$contactUpdates];
}

function crm_avito_send(array $config, string $chatId, string $text, array $files = []): array {
    $accountId=(string)($config['account_id'] ?? '');
    if (!preg_match('/^\d{1,20}$/',$accountId)) throw new RuntimeException('Не указан профиль Авито.');
    $chatId=crm_avito_chat_id($chatId);
    if (mb_strlen($text)>1000) throw new RuntimeException('Ответ в Авито должен быть не длиннее 1000 символов.');
    $token=crm_avito_token($config);
    return crm_avito_send_parts($accountId,$chatId,$text,$files,
        static fn(string $path,array $body): array => crm_avito_request($token,'POST',$path,$body),
        static fn(array $file): string => crm_avito_upload_image($token,$accountId,$file),
        'crm_avito_share_file');
}

/** Each accepted provider id is retained, including partial failures. */
function crm_avito_send_parts(string $accountId,string $chatId,string $text,array $files,callable $request,callable $upload,callable $share): array {
    $base='/messenger/v1/accounts/'.$accountId.'/chats/'.rawurlencode($chatId).'/messages';
    $ids=[];$error='';
    try {
        // Prepare attachments before sending anything to avoid a text-only partial send on upload failure.
        $parts=[];
        if (trim($text)!=='') $parts[]=['path'=>$base,'body'=>['type'=>'text','message'=>['text'=>$text]]];
        foreach ($files as $file) {
            if (in_array($file['mime'] ?? '',['image/jpeg','image/png','image/webp'],true)) $parts[]=['path'=>$base.'/image','body'=>['image_id'=>$upload($file)]];
            else {
                $link=$share($file);
                $label=mb_substr((string)($file['name'] ?? 'Документ'),0,220);
                $parts[]=['path'=>$base,'body'=>['type'=>'text','message'=>['text'=>$label."\n".$link."\nСсылка на скачивание действует 30 дней."]]];
            }
        }
        if (!$parts) throw new RuntimeException('Добавьте текст или вложение.');
        foreach ($parts as $part) {
            $sent=$request($part['path'],$part['body']);
            $id=(string)($sent['id'] ?? '');
            if ($id==='') throw new RuntimeException('Авито не подтвердил отправку сообщения.');
            $ids[]=$id;
        }
    } catch (Throwable $failure) { $error=($ids?'Отправлено частей: '.count($ids).'. Остальное не отправлено. ':'').$failure->getMessage(); }
    return ['id'=>$ids[0] ?? '', 'sentIds'=>$ids, 'error'=>$error];
}

// Avito returns a map keyed by an opaque image ID, often "number.token".
// Keep the full ID for the JSON message. Never turn the returned URLs into links.
function crm_avito_uploaded_image_id(int $status, string|false $raw): string {
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Авито не принял фото (код '.($status ?: 'соединения').').');
    }
    $data=is_string($raw) ? json_decode($raw,true,16) : null;
    if (is_array($data) && count($data)===1 && !array_is_list($data)) {
        $id=(string)array_key_first($data);
        $sizes=$data[$id];
        if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.~-]{0,254}$/D',$id) && is_array($sizes)) {
            foreach ($sizes as $url) {
                if (is_string($url) && str_starts_with($url,'https://')) return $id;
            }
        }
    }
    throw new RuntimeException('Авито не подтвердил загрузку изображения.');
}

// getimagesize() reads only the header. Check chunk lengths and CRCs without
// decoding a potentially large bitmap or buffering its entire contents.
function crm_avito_png_valid(string $path): bool {
    $stream=fopen($path,'rb');
    if (!$stream) return false;
    try {
        if (fread($stream,8)!=="\x89PNG\r\n\x1a\n") return false;
        $hasData=false;
        while (strlen($header=fread($stream,8))===8) {
            $length=unpack('N',$header)[1];
            $type=substr($header,4);
            if ($length>24*1024*1024) return false;
            $crc=hash_init('crc32b');
            hash_update($crc,$type);
            if ($length && hash_update_stream($crc,$stream,$length)!==$length) return false;
            if (hash_final($crc,true)!==fread($stream,4)) return false;
            if ($type==='IDAT' && $length) $hasData=true;
            if ($type==='IEND') return $hasData && !$length;
        }
        return false;
    } finally { fclose($stream); }
}

// Preserve the original CRM attachment. Convert only the transport copy of WebP.
function crm_avito_with_photo(array $file, callable $upload): string {
    $path=(string)($file['path'] ?? '');
    $info=$path!=='' ? @getimagesize($path) : false;
    if (!$info || $info['mime']!==($file['mime'] ?? '') || !$info[0] || !$info[1]) {
        throw new RuntimeException('Не удалось прочитать фото. Выберите исправный JPEG, PNG или WebP.');
    }
    if ($info[0]*$info[1]>75000000) throw new RuntimeException('Уменьшите разрешение фото до 75 Мп.');
    if ($info['mime']==='image/jpeg') return $upload($path,'image/jpeg','photo.jpg');
    if ($info['mime']==='image/png') {
        if (!crm_avito_png_valid($path)) throw new RuntimeException('PNG повреждён. Сохраните его заново или выберите другое фото.');
        return $upload($path,'image/png','photo.png');
    }
    if ($info['mime']!=='image/webp' || !function_exists('imagecreatefromwebp') || !function_exists('imagepng') || $info[0]*$info[1]>16000000) {
        throw new RuntimeException('Для этого изображения выберите JPEG или PNG.');
    }
    $image=@imagecreatefromwebp($path);
    if (!$image) throw new RuntimeException('Не удалось прочитать WebP. Выберите JPEG или PNG.');
    $tmp=tempnam(sys_get_temp_dir(),'eft-avito-');
    if (!$tmp) throw new RuntimeException('Не удалось подготовить фото.');
    try {
        imagesavealpha($image,true);
        if (!imagepng($image,$tmp) || !crm_avito_png_valid($tmp) || filesize($tmp)>24*1024*1024) {
            throw new RuntimeException('Не удалось преобразовать WebP. Выберите JPEG или PNG.');
        }
        unset($image);
        return $upload($tmp,'image/png','photo.png');
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

function crm_avito_upload_image(string $token,string $accountId,array $file): string {
    if (!preg_match('/^\d{1,20}$/D',$accountId)) throw new RuntimeException('Не указан профиль Авито.');
    return crm_avito_with_photo($file,static function(string $path,string $mime,string $name) use ($token,$accountId): string {
        $curl=curl_init(crm_avito_messenger_url('/messenger/v1/accounts/'.$accountId.'/uploadImages'));
        if ($curl===false) throw new RuntimeException('Не удалось подготовить загрузку фото в Авито.');
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>60,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
            CURLOPT_POSTFIELDS=>['uploadfile[]'=>new CURLFile($path,$mime,$name)]]);
        $raw=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return crm_avito_uploaded_image_id($status,$raw);
    });
}

function crm_avito_share_file(array $file): string {
    $key=basename((string)$file['path']);
    if (!preg_match('/^m-[a-f0-9]{32}\.(pdf|txt|zip|docx|xlsx)$/',$key)) throw new RuntimeException('Этот тип файла нельзя отправить ссылкой.');
    $token=bin2hex(random_bytes(32));
    crm_db()->prepare('INSERT INTO crm_communication_shares (token_hash,file_key,file_name,expires_at) VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 30 DAY))')->execute([hash('sha256',$token),$key,(string)$file['name']]);
    return 'https://crm.eftsip.ru/api/api.php?action=communications.shared&token='.$token;
}

function crm_avito_delivery(array $result): array {
    return ['status'=>empty($result['error'])?'sent':'error','externalKey'=>!empty($result['id'])?'avito-'.$result['id']:'',
        'error'=>$result['error'] ?? '', 'sentIds'=>$result['sentIds'] ?? []];
}

function crm_avito_greeting_settings(): array {
    $q=crm_db()->prepare('SELECT setting_value FROM crm_settings WHERE setting_key=?');$q->execute(['avito_greeting_settings']);$stored=json_decode((string)$q->fetchColumn(),true);
    return is_array($stored)?$stored:['enabled'=>false,'text'=>'Здравствуйте! Спасибо за обращение в ЭФТ. Чтобы подготовить расчёт, заполните короткую анкету: https://eftsip.ru/EFT_client_questionnaire.html . Если удобнее, опишите задачу прямо здесь — мы поможем.'];
}
function crm_avito_greet_new_chat(array $config,string $chatId,array $message,array $meta): void {
    $settings=crm_avito_greeting_settings();
    if(empty($settings['enabled']) || ($message['type'] ?? '')==='system' || ($message['direction'] ?? 'in')==='out' || abs(time()-(int)($message['created'] ?? 0))>300) return;
    $db=crm_db();$q=$db->prepare("SELECT id,site_id,direction FROM crm_communications WHERE channel='avito' AND body NOT LIKE '[Системное сообщение]%' AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind','avito_chat','id',?)) ORDER BY occurred_at LIMIT 2");$q->execute([$chatId]);$rows=$q->fetchAll();
    if(count($rows)!==1 || $rows[0]['direction']!=='incoming') return;
    $claim='avito-greeting:'.substr(hash('sha256',$chatId),0,40);
    $q=$db->prepare('INSERT IGNORE INTO crm_settings (setting_key,setting_value) VALUES (?,?)');$q->execute([$claim,'sending']);if(!$q->rowCount())return;
    $text=(string)$settings['text'];$status='sent';$error='';$external=$claim;
    try { $sent=crm_avito_send($config,$chatId,$text);if(!empty($sent['error']))throw new RuntimeException($sent['error']);$external=!empty($sent['id'])?'avito-'.$sent['id']:$claim; }
    catch(Throwable $failure) { $status='error';$error=crm_text($failure->getMessage(),1000); }
    $entries=[['kind'=>'avito_chat','id'=>$chatId],['kind'=>'auto_greeting'],['kind'=>'sender','name'=>'ЭФТ']];
    $db->prepare("INSERT IGNORE INTO crm_communications (id,site_id,activity_type,channel,direction,external_key,subject,body,is_read,attachments_json,delivery_status,delivery_error,occurred_at) VALUES (?,?,'message','avito','outgoing',?,'Приветствие ЭФТ',?,1,?,?,?,NOW())")->execute([crm_uuid(),$rows[0]['site_id'],$external,$text,json_encode($entries,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$status,$error]);
    $db->prepare('UPDATE crm_settings SET setting_value=? WHERE setting_key=?')->execute([$status,$claim]);
    $db->exec("UPDATE crm_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key='workspace_revision'");
}
