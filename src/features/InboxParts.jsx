import { ChevronRight, Search, SlidersHorizontal, Sparkles, X } from 'lucide-react';
import { ClientAvatar } from '../components/ClientAvatar.jsx';

const day = new Intl.DateTimeFormat('ru', {day:'numeric', month:'short'});
const time = new Intl.DateTimeFormat('ru', {hour:'2-digit',minute:'2-digit'});
function shortDate(value) {
  const date = new Date(value);
  if (!Number.isFinite(+date)) return '';
  return (date.toDateString() === new Date().toDateString() ? time : day).format(date);
}

export function DialogList({rows, activeId, channels, channel, folder, query, setQuery, chooseChannel, filter, setFilter, select, extraFilters}) {
  return <section className="conversation-column">
    <div className="dialog-list-controls">
      <label className="dialog-list-search"><Search size={17}/>
        <input aria-label="Поиск по переписке" value={query} onChange={event=>setQuery(event.target.value)} placeholder="Поиск по переписке"/>
        {query && <button type="button" aria-label="Очистить поиск" onClick={()=>setQuery('')}><X size={15}/></button>}
      </label>
      <div className="inbox-channels">
        <select aria-label="Канал общения" value={channel} onChange={event=>chooseChannel(event.target.value)}>
          {channels.map(({id,label})=><option value={id} key={id}>{label}</option>)}
        </select>
        <details className="dialog-filter-more">
          <summary aria-label="Другие фильтры"><SlidersHorizontal size={17}/></summary>
          <div onClick={e=>{if(e.target.closest('button')) e.currentTarget.parentElement.open=false;}}>{extraFilters}</div>
        </details>
      </div>
      <div className="dialog-filter-row">
        {[['all','Все'],['unread','Новые'],['reply','Ждут ответа'],['brief','Анкеты']].map(([key,label])=>
          <button key={key} type="button" aria-pressed={key===filter} className={key===filter?'active':''} onClick={()=>setFilter(key)}>{label}</button>)}
      </div>
      {(folder!=='all'||filter==='overdue') && <button type="button" className="inbox-reset" onClick={()=>setFilter('all')}>
        {filter==='overdue'?'Срок прошёл':({incoming:'Входящие',outgoing:'Отправленные',ignored:'Не учитывать'})[folder]} <X size={13}/>
      </button>}
    </div>
    {rows.map(row=><button type="button" key={row.id} className={'conversation-card'+(row.id===activeId?' active':'')} onClick={()=>select(row)}>
      <ClientAvatar client={row.client} className="conversation-avatar"/>
      <span className="conversation-copy">
        <strong>{row.client?.name||'Клиент'}</strong>
        <span>{row.preview||'Начать общение'}</span>
        <small>{row.channelLabel}{row.group?' · Без клиента':''}{row.unread>0 && <b>{row.unread}</b>}</small>
      </span>
      <span className="conversation-meta"><time>{shortDate(row.last?.createdAt)}</time></span>
    </button>)}
    {!rows.length && <div className="inbox-empty">Диалогов нет</div>}
  </section>;
}

export function BriefCard({brief, source}) {
  return <div className="inbox-brief">
    <strong>{brief.title}</strong>
    <span>{brief.subtitle}</span>
    <details><summary>Все ответы <ChevronRight size={15}/></summary>
      <dl>{brief.details.map(({key,label,value})=><div key={key}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      <details><summary>Исходное сообщение</summary><p>{source}</p></details>
    </details>
  </div>;
}

export function DraftPreview({draft,insert,hide,disabled}) {
  return <aside className="inbox-draft" aria-label="Черновик ответа">
    <div><strong><Sparkles size={16}/>Черновик ответа</strong><p>{draft.text}</p></div>
    <button type="button" className="draft-insert" disabled={disabled} onClick={()=>insert()}>Вставить в ответ</button>
    <button type="button" className="draft-edit" disabled={disabled} onClick={()=>insert(true)}>Изменить</button>
    <button type="button" className="draft-dismiss" aria-label="Скрыть черновик" onClick={hide}><X size={16}/></button>
  </aside>;
}
