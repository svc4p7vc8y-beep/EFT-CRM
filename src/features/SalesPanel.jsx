import { useEffect, useRef, useState } from 'react';
import { ArrowUpRight, ChevronDown, FileText, FolderOpen, Sparkles, X } from 'lucide-react';
import { LEAD_STAGES, dateLabel } from '../app/model.js';
import { CALCULATOR_URL } from '../app/buildingBrief.js';
import { openDocument } from '../components/DocumentViewer.jsx';
import { formatArea } from './salesAssistant.js';

export function useWideInbox() {
  const query='(min-width: 1280px)';
  const [wide,setWide]=useState(()=>typeof window!=='undefined' && window.matchMedia(query).matches);
  useEffect(()=>{
    const media=window.matchMedia(query);
    const change=()=>setWide(media.matches);
    media.addEventListener('change',change);
    return ()=>media.removeEventListener('change',change);
  },[]);
  return wide;
}

export function InboxModal({className,title,close,children}) {
  const ref=useRef(null);
  useEffect(()=>{
    const el=ref.current;
    el.showModal();
    return ()=>el.close();
  },[]);
  return <dialog ref={ref} className={'eft-modal '+className} aria-label={title}
    onCancel={event=>{event.stopPropagation();close();}} onClick={e=>{if(e.target===ref.current) close();}}>
    <div>{children}</div>
  </dialog>;
}

export function SalesPanel({context,site,lead,client,onLead,files,library,assistant,close,drawer,restore}) {
  const {brief,area,bedrooms,step,suggestion,item}=context;
  const v=brief?.values || {}, saved=site?.buildingBrief || {};
  const floors=String(v.floors || saved.floors || '').replace(/^(\d+)$/,(_,n)=>n+(/^[1]$/.test(n)?' этаж':/^[234]$/.test(n)?' этажа':' этажей'));
  const title=v.house ? (/^из сип/i.test(v.house) ? 'Дом из СИП' : v.house.replace(/^из /i,'Дом из ')) :
    saved.buildingType || site?.name || client?.name;
  const rows=[
    ['Спальни',bedrooms===0?'Без отдельной спальни':bedrooms],
    ['Отделка',v.finish || saved.interiorFinish],
    ['Оплата',v.payment],['Старт',v.start || saved.desiredStart],
  ].filter(([,value])=>value!=null && value!=='');
  const due=lead?.nextAction ? lead.dueAt : item?.followUpAt;
  const card=<aside className="sales-panel" aria-label="Карточка клиента">
    <div className="sales-heading"><strong>{drawer?client?.name || 'Клиент':'Заявка'}</strong>
      <button type="button" aria-label="Скрыть карточку" onClick={close}><X size={17}/></button>
    </div>
    {lead && <button className="sales-stage" type="button" onClick={()=>onLead(lead.id)} title="Открыть заявку">
      {LEAD_STAGES.find(s=>s.id===lead.status)?.label || 'Заявка'}<ArrowUpRight size={14}/>
    </button>}
    <h3>{[title,area?formatArea(area):v.area].filter(Boolean).join(' · ')}</h3>
    <div>{[v.place || saved.region || site?.address,floors].filter(Boolean).join(' · ')}</div>
    {(rows.length>0 || brief) && <section>
      <h4>Параметры</h4>
      <dl>{rows.map(([key,val])=><div key={key}><dt>{key}</dt><dd>{val}</dd></div>)}</dl>
      {brief && <details><summary className="sales-action">Все ответы анкеты <ChevronDown size={14}/></summary>
        <dl>{brief.details.map(d=><div key={d.key}><dt>{d.label}</dt><dd>{d.value}</dd></div>)}</dl>
      </details>}
    </section>}
    <section>
      <h4>Следующий шаг</h4>
      {(lead?.nextAction || step) && <div className="sales-step">{lead?.nextAction || step}
        {due && <small>{dateLabel(due)}</small>}</div>}
      {(suggestion || restore) && <div className="sales-advice">
        <strong><Sparkles size={15}/>Помощник</strong>
        {suggestion && <span>{suggestion.name} · {suggestion.meta[0]} · {suggestion.tag}
          {suggestion.area!==area && <b>{suggestion.area>area?'Больше':'Меньше'} на {formatArea(Number(Math.abs(suggestion.area-area).toFixed(2)))}</b>}
        </span>}
        {restore && <button type="button" onClick={restore}>Показать подсказку</button>}
      </div>}
      <button type="button" className="sales-action" onClick={assistant}><Sparkles size={15}/>Разобрать диалог</button>
      <button type="button" className="sales-action green"  onClick={()=>library('projects')}>Подобрать проект</button>
      <button type="button" className="sales-action" onClick={()=>library('materials')}><FolderOpen size={16}/>Материалы ЭФТ</button>
      <a href={CALCULATOR_URL} className="sales-action" target="_blank" rel="noopener noreferrer">Открыть калькулятор<ArrowUpRight size={15}/></a>
    </section>
    <section><strong>Файлы по заявке · {files.length}</strong>
      {files.length ? <div className="sales-files">{files.map((file,i)=><button key={file.key+i} type="button" onClick={()=>{if(drawer)close();openDocument(file);}}>
        <FileText size={16}/><span>{file.name}</span>
      </button>)}</div> : <small>В переписке пока нет файлов</small>}
    </section>
  </aside>;
  return drawer ? <InboxModal className="sales-drawer" title="Карточка клиента" close={close}>{card}</InboxModal> : card;
}
