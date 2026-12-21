// A site file is separate from the local materials library, even if names coincide.
export function siteCatalog(rows) {
  if (!Array.isArray(rows) || !rows.length) throw Error('Каталог временно недоступен');
  return rows.map(p=>{
    const asset=file=>file && 'site-assets/'+file+'?v='+p.revision;
    return {...p,image:asset(p.image),plan:asset(p.plan),upperPlan:asset(p.upperPlan),
      link:'https://www.eftsip.ru'+p.path};
  });
}

export const attachmentName=key=>key.split('?')[0].split('/').pop();

export function projectDescription(p) {
  const money=n=>n.toLocaleString('ru-RU')+' ₽';
  return [p.name+' · '+p.meta.join(' · '),p.desc,p.included && 'Комплектация по каталогу ЭФТ — '+p.included,
    p.kitPrice && 'Домокомплект от '+money(p.kitPrice),
    p.assembledPrice && 'Со сборкой от '+money(p.assembledPrice),
    p.quoteDate && 'Смета от '+p.quoteDate+'. Итог уточняется по проекту.',p.link].filter(Boolean).join('\n');
}
