import test from 'node:test';
import assert from 'node:assert/strict';
import { statSync } from 'node:fs';
import { salesContext, catalog } from '../src/features/salesAssistant.js';
import { parseBrief } from '../src/features/avitoBrief.js';

const form={id:'1',channel:'avito',direction:'incoming',attachments:[{kind:'avito_chat',id:'test~chat'}],
  text:'Какой дом построить: Из СИП-панелей\nКакой будет площадь: 30 м²\nСколько этажей: 1\nГде находится объект: Москва'};
const incoming=(text,patch={})=>({...form,id:'2',text,...patch});
function context(...thread) {
  return salesContext(thread,new Map(thread.map(m=>[m.id,parseBrief(m)]).filter(([,brief])=>brief)));
}

test('Анкета и уточнение о спальне дают разные проекты. Площадь альтернативы явно указана',()=>{
  const studio=context(form);
  assert.equal(studio.suggestion.id,'cabin-studio');
  assert.equal(studio.suggestion.bedrooms,0);
  const refined=context(form,incoming('Есть планировка на 30 м²? Нужна одна отдельная спальня.'));
  assert.equal(refined.area,30);
  assert.equal(refined.bedrooms,1);
  assert.equal(refined.suggestion.id,'cabin-comfort');
  assert.match(refined.draft.text,/37,5 м²/);
  assert.match(refined.draft.text,/30 м²/);
  assert.equal(catalog.find(p=>p.id==='oniks').bedrooms,undefined);
  assert.equal(context(form,incoming('Терраса 8 м², покажите проект')).area,30);
});

test('Ответ, закрытие и отказ убирают подсказку. Чужие чаты и исходящие не меняют параметры',()=>{
  for(const entry of [incoming('Есть проект на 75 м²?',{direction:'outgoing'}),incoming('Спасибо!'),
    incoming('Не присылайте проекты'),incoming('Какая цена?',{workflowStatus:'closed'}),incoming('Смета',{workflowStatus:'waiting'})]){
    const c=context(form,entry);
    assert.equal(c.draft,null);
    assert.equal(c.area,30);
  }
  assert.equal(context(form,incoming('Подберите проект',{attachments:[{kind:'avito_chat',id:'other'}]})).brief,undefined);
  assert.equal(context(form,incoming('Цена?',{channel:'max'})).area,undefined);
  assert.equal(context(form,incoming('Две спальни',{ignored:true})).bedrooms,undefined);
  assert.equal(context(form,incoming('Две спальни',{channel:'note'})).bedrooms,undefined);
  assert.equal(context(form,incoming('Какой проект на 200 м²?')).suggestion,null);
});

test('Помощник уточняет состав и сроки без обещаний. Новая анкета сбрасывает старые пожелания',()=>{
  assert.match(context(form,incoming('Сколько стоит?')).draft.text,/со сборкой/);
  assert.match(context(form,incoming('Когда сможете построить?')).draft.text,/срок производства/);
  const updated=context(form,incoming('Нужны две спальни'),{...form,id:'3',text:form.text.replace('30 м²','80 м²')});
  assert.equal(updated.area,80);
  assert.equal(updated.bedrooms,undefined);
  assert.equal(updated.suggestion.id,'uyut-80');
});

test('Проекты ЭФТ содержат только локальные изображения допустимого размера',()=>{
  assert.ok(catalog.length>=29);
  assert.ok(catalog.filter(p=>p.plan).length>=23);
  for(const file of catalog.flatMap(p=>[p.image,p.plan]).filter(Boolean)){
    assert.match(file,/^[\w.-]+\.(jpg|png|webp|jpeg)$/);
    const {size}=statSync(new URL('../public/eft-materials/'+file,import.meta.url));
    assert.ok(size>0 && size<=10*1024*1024);
  }
});
