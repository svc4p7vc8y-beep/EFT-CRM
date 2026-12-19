// Derived from messages only. Never infer a site address, pricing or promises.
const fields = {
  'какой дом построить': ['house', 'Дом'],
  'какой будет площадь': ['area', 'Площадь'],
  'сколько этажей': ['floors', 'Этажей'],
  'какие коммуникации': ['utilities', 'Коммуникации'],
  'какой сделать ремонт': ['finish', 'Отделка'],
  'материалы для работы': ['materials', 'Материалы'],
  'планируете ли ипотеку': ['mortgage', 'Ипотека'],
  'планируемый способ оплаты': ['payment', 'Оплата'],
  'где находится объект': ['place', 'Место'],
  'когда начать работы': ['start', 'Начало'],
  'есть ли проект': ['plan', 'Проект'],
  'есть ли планировка': ['layout', 'Планировка'],
  'есть ли фундамент': ['foundation', 'Фундамент'],
};
const normalize = value => value.replace(/[\s\u200b]+/g, ' ').trim();
export function parseBrief(item) {
  if (item.channel !== 'avito' || item.direction !== 'incoming' || item.ignored) return null;
  const source = String(item.text || '');
  if (!/какой дом построить|какой будет площадь|задача составлена/i.test(normalize(source))) return null;
  const rows = new Map();
  let current;
  for (const raw of source.split(/\r\n?|\n/)) {
    const line = normalize(raw);
    if (!line) continue;
    if (/^(?:✨\s*)?задача составлена|^если всё подходит|^если все подходит/i.test(line)) break;
    const heading = line.match(/^([^:?]{2,70})\s*[:?]\s*(.*)$/u);
    if (heading) {
      current = fields[heading[1].trim().toLowerCase()]?.[0];
      if (current) rows.set(current, []);
    }
    const answer = (heading ? heading[2] : line).replace(/^[-–•]\s*/, '');
    if (current && answer) rows.get(current).push(answer);
  }
  const details = Object.values(fields).flatMap(([key, label]) => {
    const value = rows.get(key)?.join(', ');
    return value ? [{key, label, value}] : [];
  });
  const values = Object.fromEntries(details.map(({key,value}) => [key,value]));
  if (!values.house || details.length < 3 || (!values.area && !values.floors)) return null;
  const house = values.house.replace(/^из /i, 'из ').replace(/сип-панел/i, 'СИП-панел');
  const title = [house.startsWith('из ') ? 'Дом ' + house : house, values.area].filter(Boolean).join(' · ');
  const floor = values.floors?.replace(/^(\d+)$/, (_, n) => n + ' ' + (n === '1' ? 'этаж' : /^[234]$/.test(n) ? 'этажа' : 'этажей'));
  return { title, subtitle: [floor,values.place,values.start].filter(Boolean).join(' · '), details, values };
}

export function prepareDraft(brief) {
  const { area, plan, layout, place, foundation } = brief.values;
  const safeArea = /^\d{1,5}(?:[.,]\d{1,2})?\s*м[²2]$/i.test(area || '');
  const intro = 'Здравствуйте! Спасибо за заявку' + (safeArea ? ' на дом площадью ' + area : '') + '.';
  const questions = [];
  if (!area) questions.push('Какую площадь дома вы рассматриваете?');
  if (!layout && !plan) questions.push('У вас уже есть планировка или помочь с подбором?');
  else if (/^(да|есть)$/i.test(layout || plan)) questions.push('Можете прислать планировку для расчёта?');
  else if (/^нет$/i.test(layout || plan)) questions.push('Сколько спален вы хотели бы предусмотреть?');
  if (!place) questions.push('Где планируете строить?');
  if (!foundation) questions.push('Нужно ли включить фундамент в расчёт?');
  if (!questions.length) questions.push('Что посчитать в первую очередь — домокомплект или дом со сборкой?');
  return [intro,...questions.slice(0,2)].join(' ');
}

// Only suggest for the last unanswered incoming brief. A reply or follow-up
// makes the initial suggestion stale, even if hidden by a search filter.
export function draftForThread(items, briefs) {
  const latest = items.findLast(item => ['incoming','outgoing'].includes(item.direction)
    && !item.ignored && !/^\[Системное сообщение\]/.test(item.text || ''));
  const brief = briefs.get(latest?.id);
  if (!brief || latest.workflowStatus === 'closed') return null;
  return { item: latest, text: prepareDraft(brief) };
}
