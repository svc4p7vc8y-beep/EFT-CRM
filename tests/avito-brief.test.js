import test from 'node:test';
import assert from 'node:assert/strict';
import {parseBrief, prepareDraft, draftForThread} from '../src/features/avitoBrief.js';

const item = {channel:'avito',direction:'incoming',id:'brief',text:`Из сип-панелей · 64 м² · 1
Вот подробности 👇

Какой дом построить:
Из сип-панелей

Какой будет площадь:
64 м²

Сколько этажей:
1

Какие коммуникации:
- Электричество
- Водопровод
- Канализация

Какой сделать ремонт:
Черновая отделка

Материалы для работы:
Нужно закупить исполнителю

Планируете ли ипотеку:
Нет

Планируемый способ оплаты:
Поэтапная оплата

Где находится объект:
Тверь

Когда начать работы:
В течение месяца

Если всё подходит, давайте обсудим стоимость и сроки?
✨Задача составлена по ответам клиента в анкете`};
test('Анкета Авито сохраняет 10 ответов, включая многострочные списки', () => {
  const brief = parseBrief(item);
  assert.deepEqual(brief.values,{
    house:'Из сип-панелей', area:'64 м²',floors:'1', utilities:'Электричество, Водопровод, Канализация',
    finish:'Черновая отделка',materials:'Нужно закупить исполнителю',mortgage:'Нет',payment:'Поэтапная оплата',place:'Тверь',start:'В течение месяца',
  });
  assert.equal(brief.title,'Дом из СИП-панелей · 64 м²');
  assert.equal(brief.subtitle,'1 этаж · Тверь · В течение месяца');
  assert.match(prepareDraft(brief),/64 м².*планировк.*фундамент/);
  assert.doesNotMatch(prepareDraft(brief),/ипотек|где планируете|₽|http/i);
});
test('Обычные, исходящие и скрытые сообщения не становятся заявками',()=>{
  for (const patch of [{channel:'email'},{direction:'outgoing'},{ignored:true},{text:'Какой дом построить: из СИП?'},{text:'Системное сообщение Авито'}]) {
    assert.equal(parseBrief({...item,...patch}),null);
  }
});
test('Новые поля и переносы строк не смешиваются с известными ответами',()=>{
  const brief = parseBrief({...item,text:'Какой дом построить? Из СИП-панелей\r\nКакой будет площадь: 50 м²\r\nДругой вопрос: нет\r\nСколько этажей: 2\r\nЕсть ли планировка: Да'});
  assert.equal(brief.values.area,'50 м²');
  assert.match(brief.subtitle,/2 этажа/);
  assert.match(prepareDraft(brief),/прислать планировку/);
});
test('Ответ менеджера или новое сообщение отменяют устаревший черновик',()=>{
  const briefs = new Map([[item.id,parseBrief(item)]]);
  assert.equal(draftForThread([item],briefs).item.id,item.id);
  for(const m of [{direction:'outgoing',text:'У Вас есть пример планировки?'},{direction:'incoming',text:'Уже нашли проект'}]) {
    assert.equal(draftForThread([item,m],briefs),null);
  }
  assert.equal(draftForThread([{...item,workflowStatus:'closed'}],briefs),null);
});
