import { useEffect, useRef, useState } from 'react';
import { ArrowUpRight, Check, RotateCcw, Search, X, ZoomIn } from 'lucide-react';
import { materialUrl as url, loadAttachment } from './libraryFiles.js';
import { attachmentError } from './attachment-input.js';
import { InboxModal } from './SalesPanel.jsx';
import { formatArea } from './salesAssistant.js';
import { attachmentName, projectDescription as description, initialFilters, projectFilter, priceText } from './projectFeed.js';

const materials=[
  ['panel.webp','СИП-панель с ОСП'],
  ['panel-csp-pps.webp','СИП-панель с ЦСП'],
  ['panel-minwool.webp','Панель с минватой'],
  ['osb-natural.png','Ориентированно-стружечная плита'],
  ['eps-natural.png','Пенополистирол'],
  ['fasteners.webp','Крепёж'],
  ['glued-board-pack.webp','Клеёная доска'],
  ['planed-timber.png','Строганый пиломатериал'],
].map(([image,name])=>({id:image,image,name}));
const tabs={projects:'Проекты',materials:'Стройматериалы',templates:'Ответы'};

const normalize=text=>text.toLowerCase().replaceAll('ё','е').replaceAll('.',',').replaceAll('²','2');

function ProjectFilters({value,change,reset,active,items,error}) {
  function group(key,title) {
    const options=[...new Set(items.map(p=>p[key]).filter(Number.isInteger))].sort((a,b)=>a-b);
    const chosen=value[key];
    return <fieldset><legend>{title}</legend><div>
      {options.map(n=><button type="button" key={n} aria-pressed={chosen.includes(n)}
        aria-label={title+' · '+n} onClick={()=>change({...value,[key]:chosen.includes(n)?chosen.filter(i=>i!==n):[...chosen,n]})}>{n}</button>)}
    </div></fieldset>;
  }
  return <section className="eft-filters" aria-label="Фильтры проектов">
    <fieldset><legend>Площадь, м²</legend><div>
      {['min','max'].map((key,i)=><input key={key} type="text" inputMode="decimal" placeholder={i?'до':'от'}
        aria-label={i?'Площадь до, м²':'Площадь от, м²'} value={value[key]} aria-invalid={Boolean(error)}
        onChange={e=>change({...value,[key]:e.target.value})}/>)}
    </div></fieldset>
    {group('bedrooms','Спальни')}{group('floors','Этажи')}
    <button type="button" className="eft-reset" disabled={!active} onClick={reset}><RotateCcw size={14}/>Сбросить</button>
  </section>;
}

function ProjectPrice({project:p}) {
  const priced=p.kitPrice || p.assembledPrice;
  return <a className="eft-price" href={p.link} target="_blank" rel="noopener noreferrer"
    aria-label={'Открыть карточку '+p.name+(priced?' с ценой':' · цена по запросу')}>
    <b>{priced?(p.estimated?'Предварительная стоимость':'Стоимость по смете'):'Цена по запросу'} <ArrowUpRight size={15}/></b>
    {p.kitPrice && <span>Домокомплект <strong>{priceText(p.kitPrice)}</strong></span>}
    {p.assembledPrice && <span>Со сборкой <strong>{priceText(p.assembledPrice)}</strong></span>}
  </a>;
}

export default function EftLibrary({initial,context,catalogStatus,templates,recipient,files,message,limit,close,insert}) {
  const [tab,setTab]=useState(initial);
  const [topic,setTopic]=useState('');
  const [query,setQuery]=useState('');
  const [filters,setFilters]=useState(initialFilters);
  const {matches,error:filterError}=projectFilter(filters);
  const active=Boolean(query || filters.min || filters.max || filters.bedrooms.length || filters.floors.length);
  const [selected,setSelected]=useState([]);
  const [text,setText]=useState('');
  const [error,setError]=useState('');
  const [busy,setBusy]=useState(false);
  const [preview,setPreview]=useState(null);
  const controller=useRef();
  const results=useRef();
  useEffect(()=>{results.current.scrollTop=0;},[tab,query,filters,topic]);
  useEffect(()=>()=>controller.current?.abort(),[]);
  const items=tab==='projects'?context.ranked:tab==='materials'?materials:templates;
  const list=items.filter(p=>(tab!=='projects' || matches(p)) && (!topic || (p.topic || 'Свои')===topic) && normalize([p.topic,p.name,p.title,p.tag,p.meta?.join(' '),p.text,p.number && '№ '+p.number].filter(Boolean).join(' ')).includes(normalize(query.trim())));
  const combined=[message,text].filter(Boolean).join('\n\n');
  function toggle(name) {
    setError('');
    setSelected(prev=>prev.includes(name)?prev.filter(n=>n!==name):prev.concat(name));
  }
  function pick(name,title) {
    const attached=files.some(f=>f.name===attachmentName(name));
    return <button type="button" disabled={attached} onClick={()=>toggle(name)} aria-pressed={selected.includes(name)}>
      {(attached || selected.includes(name)) && <Check size={14}/>}{title}
    </button>;
  }
  async function apply() {
    if (busy) return;
    setBusy(true);
    setError('');
    const abort=new AbortController();
    controller.current=abort;
    try {
      const additions=await Promise.all(selected.map(f=>loadAttachment(f,abort.signal)));
      if (abort.signal.aborted) return;
      const problem=attachmentError([...files,...additions]);
      if (problem) throw new Error(problem);
      insert(combined,additions);
    } catch (err) {
      if (!abort.signal.aborted) { setError(err.message); setBusy(false); }
      abort.abort();
    }
  }
  const tooMany=selected.length+files.length>8;
  const tooLong=combined.length>limit;
  return <InboxModal className="eft-library" title="Библиотека ЭФТ" close={close}>
    <header><div><h2>Библиотека ЭФТ</h2><small>В черновик · {recipient}</small></div>
      {tab==='projects' && <small role="status">{catalogStatus && catalogStatus+' · '}{list.length} из {items.length}</small>}
      <button type="button" aria-label="Закрыть библиотеку" onClick={close}><X size={21}/></button>
    </header>
    <div className="eft-tools">
      <div>{Object.entries(tabs).map(([id,label])=><button type="button" key={id} aria-pressed={id===tab}
        onClick={()=>{setTab(id);setQuery('');setTopic('');}}>{label}</button>)}</div>
      {tab==='templates' && <select aria-label="Категория ответов" value={topic} onChange={e=>setTopic(e.target.value)}>
        <option value="">Все темы</option>
        {[...new Set(items.map(t=>t.topic || 'Свои'))].map(name=><option key={name}>{name}</option>)}
      </select>}
      <label><Search size={16}/><input value={query} onChange={e=>setQuery(e.target.value)} aria-label="Поиск в библиотеке" placeholder="Поиск в библиотеке"/></label>
      {tab==='projects' && <ProjectFilters value={filters} change={setFilters} active={active} items={items} error={filterError}
        reset={()=>{setFilters(initialFilters);setQuery('');}}/>}
    </div>
    <div ref={results} className={'eft-list '+tab} inert={busy || undefined}>
      {list.map(p=>{
        const copy=p.text || (p.meta && description(p));
        const match=p.id===context.suggestion?.id;
        return <article key={p.id} className={match?'eft-match':''}>
          {p.image && <button className="eft-cover" type="button" aria-label={'Посмотреть '+p.name} onClick={()=>setPreview(p)}>
            <img src={url(p.image)} alt="" loading="lazy"/><ZoomIn size={19}/>
          </button>}
          <div className="eft-info">
            {p.topic && <small>{p.topic}</small>}
            {match && <small>{context.area===p.area?'По площади заявки':'Близкий вариант · запрос '+formatArea(context.area)}</small>}
            <strong>{p.link?<a className="eft-title" href={p.link} target="_blank" rel="noopener noreferrer">{p.name}</a>:p.name || p.title}</strong>
            {p.meta && <span>{[...new Set([p.meta[0],p.tag,p.floors && (p.loft?'1 этаж с антресолью':p.floors===1?'1 этаж':p.floors+' этажа')].filter(Boolean))].join(' · ')}</span>}
            {p.text && <p>{p.text}</p>}
            {p.plan && <button type="button" className="eft-plan" onClick={()=>setPreview({...p,image:p.plan})}>Смотреть план</button>}
            {p.upperPlan && <button type="button" className="eft-plan" onClick={()=>setPreview({...p,image:p.upperPlan})}>{p.loft?'Антресоль':'Второй этаж'}</button>}
          </div>
          {p.link && <ProjectPrice project={p}/>}
          <div className="eft-picks">
            {p.image && pick(p.image,p.meta?'Фасад':'Фото')}
            {p.plan && pick(p.plan,p.upperPlan?'1 этаж':'План')}
            {p.upperPlan && pick(p.upperPlan,p.loft?'Антресоль':'2 этаж')}
            {copy && <button type="button" aria-pressed={text===copy} onClick={()=>setText(text===copy?'':copy)}>{text===copy && <Check size={14}/>}{p.text?'Текст':'Описание'}</button>}
          </div>
        </article>;
      })}
      {!list.length && <p className="eft-empty" role="status">{tab==='projects' && filterError || 'Ничего не найдено. Попробуйте другой запрос.'}</p>}
    </div>
    <footer>
      {!!selected.length && <div className="eft-strip">{selected.map(name=><button key={name} type="button" disabled={busy} onClick={()=>toggle(name)} aria-label={'Убрать '+name}><img src={url(name)} alt=""/><X size={13}/></button>)}</div>}
      {text && <div className="eft-copy"><textarea aria-label="Текст из библиотеки" disabled={busy} value={text} onChange={e=>setText(e.target.value)}/>
        <button type="button" disabled={busy} onClick={()=>setText('')} aria-label="Убрать текст"><X size={16}/></button></div>}
      {(error || tooLong || tooMany) && <div role="alert">{tooMany?'Можно прикрепить до 8 файлов.':tooLong?'Сократите текст на '+(combined.length-limit)+' симв.':error}</div>}
      <div><span>{selected.length ? 'Файлов выбрано · '+selected.length : 'Отправка вручную'}</span>
        <button type="button" className="sales-action green" disabled={busy || tooLong || tooMany || (!selected.length && !text.trim())} onClick={apply}>
          {busy?'Загружаем…':'В черновик'}
        </button></div>
    </footer>
    {preview && <InboxModal className="eft-zoom" title={preview.name} close={()=>setPreview(null)}>
      <header><strong>{preview.name}</strong><button type="button" onClick={()=>setPreview(null)} aria-label="Закрыть просмотр"><X size={20}/></button></header>
      <img src={url(preview.image)} alt={preview.name}/>
      <p>{preview.meta?.join(' · ')}</p>
      {pick(preview.image,preview.image===preview.upperPlan?(preview.loft?'Антресоль':'2 этаж'):preview.image===preview.plan?'План':preview.meta?'Фасад':'Фото')}
    </InboxModal>}
  </InboxModal>;
}
