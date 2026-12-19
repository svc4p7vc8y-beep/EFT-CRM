import test from 'node:test';
import assert from 'node:assert/strict';
import { assistantHistory, projectSelection, maskContacts } from '../src/features/assistantHistory.js';
import knowledge from '../src/features/eft-knowledge.json' with {type:'json'};
import quick from '../src/features/eft-quick.json' with {type:'json'};

const client={name:'Сергей Иванов'};
const msg=(id,text,extra={})=>({id,siteId:'1',channel:'avito',direction:'incoming',text,attachments:[{kind:'avito_chat',id:'abc'}],...extra});

test('Помощник берёт историю только нужного чата и скрывает контакты',()=>{
  const rows=[
    msg('1','Сергей, +7 (999) 111-22-33, тест@example.com\nДом 37,5 м².'),
    msg('2','Заметка',{channel:'note'}),
    msg('3','Не доставлено',{direction:'outgoing',deliveryStatus:'error'}),
    msg('4','Скрытое',{ignored:true}),
    msg('5','Чужой чат',{attachments:[{kind:'avito_chat',id:'b'}]}),
    msg('6','Сколько спален?',{direction:'outgoing',attachments:[{kind:'avito_chat',id:'abc'},{name:'Секрет',url:'https://example.com/file'}]}),
    msg('7','Одна спальня. Адрес: Москва, 1'),
  ];
  const result=assistantHistory(rows,'avito',client);
  assert.equal(result.count,3);
  assert.equal(result.excluded,1);
  assert.match(result.text,/37,5 м²[\s\S]*Сколько спален[\s\S]*Одна спальня/);
  assert.doesNotMatch(result.text,/Сергей|999|example|Заметка|доставлено|Скрытое|Чужой|Москва|Секрет/);
  assert.equal(maskContacts('Дом 30 м². @tester https://example.ru'), 'Дом 30 м². [скрыто] [скрыто]');
});

test('Другие каналы доступны только по выбору, без групп с несколькими адресатами',()=>{
  const rows=[msg('1','Почта',{channel:'email',attachments:[]}),msg('2','Другой объект',{siteId:'2',channel:'max'}),
    ...['a','b'].map(id=>msg(id,'Чужой',{channel:'telegram',attachments:[{kind:'telegram_chat',id}]})),msg('3','Авито')];
  assert.equal(assistantHistory(rows,'avito',client).count,1);
  const all=assistantHistory(rows,'avito',client,true);
  assert.equal(all.count,2);
  assert.match(all.text,/Почта/);
  assert.doesNotMatch(all.text,/Чужой|Другой/);
  assert.equal(assistantHistory(rows.map(m=>({...m,siteId:''})),'avito',client,true).count,1);
  assert.equal(assistantHistory([],'email',client,true).count,0);
});

test('От модели берутся только известные проекты и локальные файлы',()=>{
  const found=projectSelection([{id:'1',image:'https://example.org'},{id:'2'}],[{id:'1',image:'one.jpg'}]);
  assert.equal(found.length,1);
  assert.equal(found[0].image,'one.jpg');
  assert.ok(knowledge.length>=12 && knowledge.every(k=>k.source && k.title && k.text));
  assert.ok(quick.length>=24 && quick.every(k=>k.text.length<1000 && k.topic));
  assert.equal(new Set(quick.map(t=>t.id)).size,quick.length);
});
