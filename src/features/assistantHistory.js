const channels=['avito','max','email','telegram','whatsapp'];

export function maskContacts(text, names=[]) {
  let clean=String(text || '')
    .replace(/(?:https?:\/\/|www\.)\S+|[\p{L}\d._%+-]+@[\p{L}\d.-]+\.\p{L}+|@[\w.]{3,}/giu,'[скрыто]')
    .replace(/(?<!\d)(?:\+?\d[ ().-]*){9,18}(?!\d)/g,'[скрыто]')
    .replace(/(?:адрес|улица|ул\.|проспект|переулок|кадастровый номер|паспорт|фио)\s*[:. ]+[^\n]+/gi,'[скрыто]');
  for(const name of names) {
    for(const part of String(name || '').split(/\s+/).filter(s=>s.length>=3)){
      const literal=part.replace(/[.*+?^$()|[\]\\]/g,'\\$&');
      clean=clean.replace(new RegExp('(?<![\\p{L}\\d])'+literal+'(?![\\p{L}\\d])','giu'),'[имя]');
    }
  }
  return clean;
}

function peer(item) {
  const a=item.attachments || [];
  if (item.channel==='email') {
    const kind=item.direction==='incoming'?'sender':'recipient';
    return a.find(v=>v?.kind===kind)?.email?.toLowerCase();
  }
  return a.find(v=>v?.kind===item.channel+'_chat')?.id;
}

// Only text from the selected correspondence. Never include attachments, staff notes or other recipients.
export function assistantHistory(thread,channel,client,includeOthers=false) {
  const allowed=thread.filter(m=>channels.includes(m.channel) &&
    ['incoming','outgoing'].includes(m.direction) && !m.ignored && m.deliveryStatus!=='error' &&
    !/^\[Системное сообщение\]/.test(m.text || '') && (m.text || m.subject));
  const messages=allowed.filter(m=>m.channel===channel);
  const last=messages.at(-1);
  const recent=messages.findLast(m=>peer(m));
  const contact=last?.direction==='incoming' ? peer(last) : recent && peer(recent);
  const peers=new Set(messages.map(peer).filter(Boolean));
  const current=messages.filter(m=>peer(m)===contact ||
    (peers.size===1 && !peer(m) && m.direction==='outgoing' && m.siteId));
  // Merging is explicit. Never mix unassigned threads, site IDs or channels with multiple peers.
  const extras=channels.filter(c=>c!==channel && last?.siteId && new Set(allowed.filter(m=>m.channel===c).map(peer).filter(Boolean)).size<=1);
  const others=allowed.filter(m=>extras.includes(m.channel) && m.siteId===last.siteId);
  const rows=includeOthers ? allowed.filter(m=>current.includes(m) || others.includes(m)) : current;
  const names=[client?.name,...rows.flatMap(m=>(m.attachments || []).filter(a=>a?.kind==='sender').map(a=>a.name))];
  const identities=[...new Set(names.filter(Boolean))];
  const text=rows.map(m=>{
    const author=m.direction==='incoming'?'Клиент':'Менеджер';
    const body=maskContacts([m.subject,m.text].filter(Boolean).join('\n'),identities);
    const day=String(m.createdAt || '').slice(0,10);
    return [day,includeOthers?m.channel:'',author].filter(Boolean).join(' · ')+' — '+body;
  }).join('\n\n');
  return {text,count:rows.length,lastId:last?.id,excluded:messages.length-current.length,otherCount:others.length};
}

export function projectSelection(projects,ranked) {
  return projects.flatMap(match=>{
    const project=ranked.find(p=>p.id===match.id);
    return project ? [{...project,reason:match.reason}] : [];
  });
}
