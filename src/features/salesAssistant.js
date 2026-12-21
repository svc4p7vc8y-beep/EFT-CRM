import projects from './eft-projects.json' with {type:'json'};
import { prepareDraft } from './avitoBrief.js';

// Only unambiguous figures from the published catalogue. A room need not be a bedroom.
const number = v => Number(String(v).replace(',', '.')) || undefined;
const areaOf = s => number(String(s || '').match(/(?:^|[^\d.,])(\d{1,4}(?:[.,]\d+)?)\s*(?:м[²2]|кв\.?\s*м|квадрат)/i)?.[1]);
export const catalog = projects.map(p=>({
  ...p, area:areaOf(p.meta[0]),
  bedrooms:p.id==='cabin-studio' ? 0 : number([p.tag,...p.meta].join(' ').match(/(\d+)\s+спальн/i)?.[1]),
}));
const numerals = {одна:1, одну:1, одной:1, две:2, двумя:2, три:3, тремя:3, четыре:4, пять:5};
function bedroomCount(s) {
  if (/без (?:отдельной )?спальни|спальня не нужна/i.test(s)) return 0;
  const match=s.toLowerCase().match(/(?:^|[\s,])(одна|одну|одной|две|двумя|три|тремя|четыре|пять|\d)\s+(?:отдельн[а-я]+\s+)?спальн/);
  return match ? numerals[match[1]] ?? Number(match[1]) : undefined;
}
export const formatArea = value => String(value).replace('.',',')+' м²';
const house = p => ['family','compact'].includes(p.type);
function matchesType(p,kind) {
  return kind==='house' ? house(p) : p.type===kind;
}
function rank(p,{kind,bedrooms,area}) {
  const distance=area ? (p.area ? Math.abs(p.area-area) : 10000) : 0;
  const bedroomPenalty=bedrooms==null || p.bedrooms===bedrooms ? 0 : p.bedrooms==null ? 18 : 22;
  return (matchesType(p,kind) ? 0 : 100000)+bedroomPenalty+distance;
}
function chatId(m) {
  const party=m.direction==='outgoing'?'recipient':'sender';
  if (m.channel==='email') return m.attachments?.find(a=>a?.kind===party)?.email?.toLowerCase() || '';
  return m.attachments?.find(a=>a?.kind===m.channel+'_chat')?.id || '';
}
function inferType(text) {
  if (/бан[яюи]|саун/i.test(text)) return 'bath';
  if (/гараж/i.test(text)) return 'garage';
  if (/пристройк/i.test(text)) return 'extension';
  if (/хозблок|мастерск/i.test(text)) return 'outbuilding';
  return 'house';
}

export function salesContext(thread,briefs,site,available=catalog) {
  const saved=site?.buildingBrief || {};
  const messages=thread.filter(m=>['avito','max','email','telegram','whatsapp'].includes(m.channel)
    && ['incoming','outgoing'].includes(m.direction) && !m.ignored && !/^\[Системное сообщение\]/.test(m.text || ''));
  const item=messages.at(-1);
  const incoming=messages.filter(m=>m.channel===item.channel && m.direction==='incoming');
  const peer=chatId(item || {}) || chatId(incoming.at(-1) || {});
  const sameChat=incoming.filter(m=>chatId(m)===peer);
  const index=sameChat.findLastIndex(m=>briefs.has(m.id));
  const brief=briefs.get(sameChat[index]?.id);
  const values=brief?.values || {};
  const texts=sameChat.slice(index+1).reverse().map(m=>String(m.text || ''));
  const area=texts.filter(s=>!/(?:террас|кухн|участ(?:ок|ка)|спальн[яию]\s+\d)/i.test(s)).map(areaOf).find(Boolean) || areaOf(values.area) ||
    number(saved.approxArea) || areaOf(saved.approxArea);
  const bedrooms=texts.map(bedroomCount).find(n=>n!=null) ??
    (/^\d+$/.test(saved.bedrooms) ? Number(saved.bedrooms) : undefined);
  const kind=inferType([texts[0],values.house,saved.buildingType].filter(Boolean).join(' '));
  const facts={kind,area,bedrooms};
  const ranked=[...available].sort((a,b)=>rank(a,facts)-rank(b,facts));
  const best=ranked[0];
  const fit=area && best?.area && matchesType(best,kind) && Math.abs(best.area-area)<=Math.min(area*0.25,15) &&
    (bedrooms==null || best.bedrooms===bedrooms) && !/кирпич|газобетон|бревн|брус/i.test(values.house || '');
  const suggestion=fit ? best : null;
  const context={...facts,brief,ranked,suggestion,item, draft:null,step:''};
  if (item?.direction!=='incoming' || ['closed','waiting'].includes(item.workflowStatus)) return context;
  const text=String(item.text || '').trim();
  let reply='', step='';
  if (/не пишите|не интересует|не актуально|неактуально|не присылайте|отказались/i.test(text)) return context;
  if (briefs.has(item.id)) {
    reply=prepareDraft(brief);
    step='Уточнить исходные данные';
  } else if (/^(спасибо|благодарю|хорошо|ок|понятно|не актуально|не пишите)([.! ,]*(всё получил[аи]?|понял[аи]?|не нужно))?[.! ]*$/i.test(text)) {
    return context;
  } else if (/планиров|проект|вариант|фасад|фото|спальн/i.test(text)) {
    step='Подобрать планировку';
    if (suggestion) {
      const name=best.name.includes('«') ? best.name : '«'+best.name+'»';
      const detail=best.bedrooms===0 ? ' Это студия без отдельной спальни.' :
        best.bedrooms===1 ? ' В доме одна отдельная спальня.' : '';
      reply='В каталоге есть '+name+' ('+best.meta[0]+').'+detail+' '+
        (best.area!==area ? 'Рассмотрите такую площадь или ориентируемся строго на '+formatArea(area)+'?' :
          bedrooms==null && kind==='house' ? 'Сколько отдельных спален вам нужно?' : 'Какие ещё помещения важно предусмотреть?');
    } else reply=area ? 'Какие помещения обязательно предусмотреть в планировке?' : 'На какую площадь ориентироваться при подборе проекта?';
  } else if (/цен[ауые]|стоим|расч[её]т|смет|сколько стоит|поч[её]м/i.test(text)) {
    step='Уточнить состав расчёта';
    reply='Подскажите, пожалуйста, рассчитать домокомплект или стоимость со сборкой?'+
      (area ? '' : ' На какую площадь ориентироваться?');
  } else if (/срок|когда|успеете/i.test(text)) {
    step='Проверить сроки';
    reply='Вас интересует срок производства домокомплекта или строительства со сборкой?'+
      (values.place || saved.region ? '' : ' Где находится участок?');
  } else if (/^здравствуй|^добрый (день|вечер)|^доброе утро/i.test(text) && text.length<24) {
    step='Уточнить запрос';
    reply='Здравствуйте! Подскажите, у вас уже есть проект или помочь с подбором планировки?';
  }
  return {...context,step,draft:reply ? {item,text:reply} : null};
}
