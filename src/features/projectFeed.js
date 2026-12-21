// A site file is separate from the local materials library, even if names coincide.
export function siteCatalog(rows) {
  if (!Array.isArray(rows) || !rows.length) throw Error('Каталог временно недоступен');
  return rows.map(p=>{
    const asset=file=>file && 'site-assets/'+file+'?v='+p.revision;
    return {...p,image:asset(p.image),plan:asset(p.plan),upperPlan:asset(p.upperPlan),
      floors:p.floors ?? (p.upperPlan && !p.loft ? 2 : 1),
      link:'https://www.eftsip.ru'+p.path+(p.path.endsWith('.html')?'#price':'')};
  });
}

export const attachmentName=key=>key.split('?')[0].split('/').pop();

export const initialFilters={min:'',max:'',bedrooms:[],floors:[]};
export function projectFilter({min,max,bedrooms,floors}) {
  const parse=(v,fallback)=>!v.trim()?fallback:/^\d+(?:[,.]\d*)?$/.test(v.trim())?Number(v.replace(',','.')):NaN;
  const from=parse(min,0),to=parse(max,Infinity);
  const error=Number.isNaN(from)||Number.isNaN(to)?'Введите площадь в м².':
    from>to?'Минимальная площадь больше максимальной.':'';
  return {error, matches:p=>!error &&
    ((!min.trim()&&!max.trim()) || (Number.isFinite(p.area) && p.area>=from && p.area<=to)) &&
    (!bedrooms.length || bedrooms.includes(p.bedrooms)) &&
    (!floors.length || floors.includes(p.floors))};
}

export const priceText=n=>'от '+n.toLocaleString('ru-RU')+' ₽';

export function projectDescription(p) {
  return [p.name+' · '+p.meta.join(' · '),p.desc,p.included && 'Комплектация по каталогу ЭФТ — '+p.included,
    p.estimated && 'Предварительный расчёт по эскизу без террасы, крыльца, мебели, доставки и отделки.',
    p.kitPrice && 'Домокомплект '+priceText(p.kitPrice),
    p.assembledPrice && 'Со сборкой '+priceText(p.assembledPrice),
    p.quoteDate && 'Смета от '+p.quoteDate+'. Итог уточняется по проекту.',p.link].filter(Boolean).join('\n');
}
