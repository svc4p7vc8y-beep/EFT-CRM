import { useEffect, useMemo, useRef, useState } from 'react';
import { Sparkles, X, Check, Search, Settings2 } from 'lucide-react';
import knowledge from './eft-knowledge.json';
import { InboxModal } from './SalesPanel.jsx';
import { assistantHistory, projectSelection } from './assistantHistory.js';
import { attachmentError } from './attachment-input.js';
import { loadAttachment, materialUrl } from './libraryFiles.js';
import { attachmentName } from './projectFeed.js';

const providers={local:'Локальные подсказки',openai:'OpenAI',yandex:'Яндекс AI Studio'};
const styles={natural:'Естественно',short:'Коротко',warm:'Теплее',expert:'Как специалист',projects:'Подбор проекта',objection:'Возражение',followup:'Вернуться к диалогу'};
const local={provider:'local',admin:false};
function Settings({status,onSave}) {
  const [provider,setProvider]=useState(status.provider);
  const [limit,setLimit]=useState(status.limit);
  const [model,setModel]=useState(status.model);
  const [key,setKey]=useState('');
  const [folder,setFolder]=useState(status.options?.yandex.folder || '');
  const [busy,setBusy]=useState(false);
  const [message,setMessage]=useState('');
  const option=status.options?.[provider];
  async function save(remove=false) {
    if (remove && !window.confirm('Удалить ключ '+providers[provider]+' из CRM?')) return;
    setBusy(true);
    setMessage('');
    try {
      const next=await onSave(remove?{remove:provider}:{provider,model,key,folder,limit});
      setKey('');
      setProvider(next.provider);
      setModel(next.model);
      setMessage(remove?'Ключ удалён.':next.provider==='local'?'Внешний ИИ отключён.':'Проверка прошла. Подключено · '+providers[next.provider]);
    } catch(e) {setMessage(e.message);}
    finally {setBusy(false);}
  }
  if (!status.admin) return <p>Подключение настраивает администратор в рабочей версии CRM.</p>;
  return <div className="ai-settings">
    <p>Сейчас · <b>{providers[status.provider]}</b> {status.model} · {status.used} из {status.limit} запросов за месяц</p>
    <label>Поставщик<select value={provider} disabled={busy} onChange={e=>{
      setProvider(e.target.value);setModel(status.options[e.target.value]?.model || '');setKey('');setMessage('');
    }}>{Object.entries(providers).map(([id,name])=><option key={id} value={id}>{name}</option>)}</select></label>
    {option && <>
      <label>Модель<select value={model} disabled={busy} onChange={e=>setModel(e.target.value)}>
        {option.models.map(id=><option key={id}>{id}</option>)}
      </select></label>
      {provider==='openai' && <small>API оплачивается отдельно от ChatGPT. Россия не входит в <a href="https://help.openai.com/en/articles/7947663-chatgpt-and-openai-api-supported-countries-and-territories" target="_blank" rel="noreferrer">список поддерживаемых стран OpenAI</a>.</small>}
      {provider==='yandex' && <label>Идентификатор каталога Яндекс Cloud<input disabled={busy} value={folder} onChange={e=>setFolder(e.target.value)} autoComplete="off"/></label>}
      <label>Ключ API {providers[provider]}<input type="password" autoComplete="new-password" disabled={busy} value={key}
        placeholder={option.configured?'Сохранён на сервере · оставьте пустым, чтобы сохранить текущий':'Введите ключ поставщика'} onChange={e=>setKey(e.target.value)}/></label>
    </>}
    <label>Лимит анализов для всей команды в месяц<input type="number" min="1" max="5000" disabled={busy} value={limit} onChange={e=>setLimit(e.target.value)}/></label>
    <small>Учитываются все попытки анализа, включая ошибки. Это лимит запросов, не расходов. {option?'При подключении выполняется один отдельный тест на вымышленном диалоге. Поставщик может списать плату за тест.':'Внешние запросы отключены в локальном режиме. Ключи можно удалить в настройках каждого поставщика.'}</small>
    <div className="ai-actions">
      <button type="button" className="sales-action green" disabled={busy || (option && !key && !option.configured)} onClick={()=>save()}>
        {busy?'Проверяем…':option?'Проверить и подключить':'Сохранить'}
      </button>
      {option?.configured && <button type="button" disabled={busy} onClick={()=>save(true)}>Удалить ключ</button>}
    </div>
    {message && <p role="status">{message}</p>}
  </div>;
}

function Knowledge({status,save}) {
  const [notes,setNotes]=useState(status?.notes || '');
  const [feedback,setFeedback]=useState('');
  const [saving,setSaving]=useState(false);
  async function update() {
    setSaving(true);
    try {
      const saved=await save(notes);
      setNotes(saved);setFeedback('Сохранено для команды');
    } catch(e) {setFeedback(e.message);}
    finally {setSaving(false);}
  }
  const [query,setQuery]=useState('');
  const all=status?.notes?[{topic:'Общие правила',title:'Дополнения ЭФТ',source:'Администратор CRM',text:status.notes},...knowledge]:knowledge;
  const rows=all.filter(p=>Object.values(p).join(' ').toLowerCase().includes(query.trim().toLowerCase()));
  return <div className="ai-knowledge">
    <label><Search size={16}/><input type="search" aria-label="Поиск по знаниям" placeholder="Найти в базе знаний" value={query} onChange={e=>setQuery(e.target.value)}/></label>
    {status?.admin && <details>
      <summary>Изменить дополнения ЭФТ</summary>
      <small>Видны команде и передаются модели при анализе. Вносите только проверенные условия без контактов, паролей и данных клиентов.</small>
      <textarea aria-label="Дополнения ЭФТ" maxLength={4000} rows={5} disabled={saving} value={notes} onChange={e=>{setNotes(e.target.value);setFeedback('');}}/>
      <button type="button" className="sales-action" disabled={saving || notes===(status.notes || '')} onClick={update}>Сохранить дополнения</button>
      <small role="status">{feedback}</small>
    </details>}
    {rows.map(item=><article key={item.title}>
      <small>{item.topic}</small><strong>{item.title}</strong><p>{item.text}</p><small>{item.source}</small>
    </article>)}
    {!rows.length && <p>По этому запросу ничего не найдено.</p>}
  </div>;
}

export default function Assistant({initial,context,thread,client,channel,channelName,files,message,insert,close,runtime}) {
  const [tab,setTab]=useState(initial);
  const [status,setStatus]=useState(runtime.assistantStatus ? null : local);
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [style,setStyle]=useState('natural');
  const [allChannels,setAllChannels]=useState(false);
  const history=useMemo(()=>assistantHistory(thread,channel,client,allChannels),[thread,channel,client,allChannels]);
  function changeScope(checked) {
    if (text!==history.text && !window.confirm('Заменить отредактированный текст историей из CRM?')) return;
    setAllChannels(checked);
    setText(assistantHistory(thread,channel,client,checked).text);
    accept(null);
  }
  const [text,setText]=useState(history.text);
  const [result,setResult]=useState(null);
  const [reply,setReply]=useState('');
  const [selected,setSelected]=useState([]);
  const controller=useRef(null);
  const cloud=status && status.provider!=='local';
  const combined=[message,reply.trim()].filter(Boolean).join('\n\n');
  const limit=channel==='avito'?1000:20000;
  const suggestions=projectSelection(result?.projects || [],context.ranked);
  const scroll=useRef(null);
  useEffect(()=>{
    let active=true;
    runtime.assistantStatus?.().then(s=>{if(active)setStatus(s);}).catch(e=>{if(active)setError(e.message);});
    return ()=>{active=false;controller.current?.abort();};
  },[runtime.assistantStatus]);

  function accept(data) {
    setResult(data);
    setReply(data?.reply || '');
    setSelected([]);
    if(scroll.current) scroll.current.scrollTop=0;
  }
  async function analyze() {
    setBusy(true);setError('');
    const abort=new AbortController();
    controller.current=abort;
    try {
      const response=await runtime.assistantAnalyze({provider:status.provider,model:status.model,text,style},abort.signal);
      if (abort.signal.aborted) return;
      setStatus({...status,used:response.used});
      accept(response.result);
    } catch(e) {if(!abort.signal.aborted)setError(e.message);}
    finally {if(!abort.signal.aborted)setBusy(false);}
  }
  async function attach() {
    setBusy(true);setError('');
    const abort=new AbortController();
    controller.current=abort;
    try {
      const additions=await Promise.all(selected.map(name=>loadAttachment(name,abort.signal)));
      if (abort.signal.aborted) return;
      const problem=attachmentError([...files,...additions]);
      if (problem) throw new Error(problem);
      insert(combined,additions);
    } catch(e) {if(!abort.signal.aborted){setError(e.message);setBusy(false);}}
  }
  function pick(file,title) {
    return <button type="button" disabled={busy || files.some(f=>f.name===attachmentName(file))} aria-pressed={selected.includes(file)}
      onClick={()=>setSelected(items=>items.includes(file)?items.filter(f=>f!==file):[...items,file])}>
      {selected.includes(file) && <Check size={14}/>}{title}
    </button>;
  }
  function localDraft() {
    const match=context.suggestion;
    accept({summary:context.brief?.title || 'Сведения из текущей переписки',next:context.step || 'Проверьте, нужен ли ответ.',
      reply:context.draft?.item.channel===channel ? context.draft.text : '',projects:match?[{id:match.id,reason:[match.meta[0],match.tag].join(' · ')}]:[]});
  }
  const showResult=tab==='analysis' && result;
  return <InboxModal className="eft-assistant" title="Помощник ЭФТ" close={close}>
    <header><div><strong><Sparkles size={19}/>Помощник ЭФТ</strong>
      <small>{[client?.name,channelName,status && providers[status.provider]].filter(Boolean).join(' · ')}</small>
    </div><button type="button" aria-label="Закрыть помощника" onClick={close}><X size={20}/></button></header>
    <nav>{[['analysis','Диалог'],['knowledge','База знаний'],['settings','Настройки']].map(([id,title])=>
      <button type="button" key={id} disabled={busy} aria-pressed={tab===id} onClick={()=>{setTab(id);setError('');}}>{id==='settings' && <Settings2 size={15}/>}{title}</button>)}</nav>
    <div className="ai-scroll" ref={scroll}>
      {tab==='knowledge'?<Knowledge key={status?'loaded':'loading'} status={status} save={async value=>{
        const {notes}=await runtime.assistantKnowledge(value);setStatus({...status,notes});return notes;
      }}/>:!status?<p>{error?'Не удалось загрузить настройки.':'Загрузка…'}</p>:
        tab==='settings'?<Settings status={status} onSave={async body=>{const next=await runtime.assistantSettings(body);setStatus(next);accept(null);return next;}}/>:
        !history.count?<p>Выберите переписку с клиентом и канал ответа.</p>:<>
          {showResult && <>
            <div className="ai-brief"><strong>О чём договорились</strong><p>{result.summary}</p><strong>Следующий шаг</strong><p>{result.next}</p></div>
            <label>Ответ клиенту<textarea value={reply} disabled={busy} rows={5} onChange={e=>setReply(e.target.value)} placeholder="Нет готового ответа. Можно написать свой."/></label>
            <small>{message?'Текст будет добавлен к вашему черновику. ':''}{combined.length} из {limit} символов{result.tokens?' · '+result.tokens+' токенов':''}</small>
            {suggestions.map(p=><article className="ai-project" key={p.id}>
              <img src={materialUrl(p.image)} alt={p.name}/><div><strong>{p.name}</strong><p>{p.reason}</p>
                <div className="ai-actions">{pick(p.image,'Фасад')}{p.plan && pick(p.plan,'План')}{p.upperPlan && pick(p.upperPlan,p.loft?'Антресоль':'2 этаж')}</div></div>
            </article>)}
          </>}
          {cloud?<div className="ai-input">
            {history.otherCount>0 && <label className="ai-scope"><input type="checkbox" checked={allChannels} disabled={busy}
              onChange={event=>changeScope(event.target.checked)}/>Добавить переписку из других каналов этой заявки ({history.otherCount})</label>}
            <details open={!result}><summary>Текст для анализа · сообщений {history.count}</summary>
              <small>Убраны вложения, внутренние заметки и распознанные контакты. Проверьте имена, адреса и другие личные данные перед передачей. {history.excluded?'Другие адресаты исключены.':''}</small>
              <textarea rows={7} aria-label="Переписка для анализа" value={text} disabled={busy} onChange={e=>setText(e.target.value)}/>
              <small>{text.length} из 40 000 символов. {text.length>40000?'Сократите переписку перед анализом.':''}</small>
            </details>
            <label>Стиль ответа<select disabled={busy} value={style} onChange={e=>setStyle(e.target.value)}>
              {Object.entries(styles).map(([id,name])=><option key={id} value={id}>{name}</option>)}
            </select></label>
            <small>По нажатию текст, каталог и база знаний уйдут в {providers[status.provider]} · {status.model}. Осталось запросов в месяце · {Math.max(0,status.limit-status.used)}.</small>
            <button type="button" className={'sales-action'+(result?'':' green')} disabled={busy || status.used>=status.limit || !text.trim() || text.length>40000} onClick={analyze}>{busy?'Подождите…':result?'Другой вариант':'Проанализировать и подготовить ответ'}</button>
          </div>:!result && <div className="ai-brief">
            <strong>Работают локальные подсказки</strong>
            <p>Можно подобрать проект и подготовить ответ по правилам ЭФТ. Для анализа истории моделью подключите поставщика в настройках.</p>
            <button type="button" className="sales-action green" onClick={localDraft}>Подобрать по данным заявки</button>
          </div>}
        </>}
    </div>
    <footer>{error && <p role="alert">{error}</p>}<div><small>Клиенту отправляет только менеджер</small>
      {showResult && <button type="button" className="sales-action green" disabled={busy || (!reply.trim() && !selected.length) || combined.length>limit || files.length+selected.length>8} onClick={attach}>В черновик{selected.length?' · '+selected.length:''}</button>}</div>
    </footer>
  </InboxModal>;
}
