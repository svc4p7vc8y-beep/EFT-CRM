import test from 'node:test';
import assert from 'node:assert/strict';
import { salesContext } from '../src/features/salesAssistant.js';
import { attachmentName, projectDescription, siteCatalog, projectFilter, initialFilters } from '../src/features/projectFeed.js';

const mini={id:'lesnaya-mini',name:'Лесная мини',area:30,bedrooms:1,type:'compact',
  image:'mini.png',plan:'mini-interior.png',revision:'0123456789abcdef',
  path:'/projects/lesnaya-mini.html',meta:['Ориентир 30 м²','1 этаж'],tag:'1 спальня'};
test('site selection uses the full replacement catalogue and its numerical bedroom count',()=>{
  const rows=siteCatalog([{...mini,id:'studio',bedrooms:0},mini]);
  const result=salesContext([{channel:'avito',direction:'incoming',text:'Покажите проект на 30 м², одна спальня.'}],new Map(),null,rows);
  assert.equal(result.suggestion.id,mini.id);
  assert.match(result.draft.text,/Лесная мини/);
  assert.equal(result.ranked.length,2);
  assert.match(projectDescription(result.suggestion),/https:\/\/www.eftsip.ru\/projects\/lesnaya-mini.html/);
  assert.doesNotMatch(projectDescription(result.suggestion),/₽/);
  assert.throws(()=>siteCatalog([]));
});
test('second floor, nested asset paths and file names are retained',()=>{
  const [row]=siteCatalog([{...mini,upperPlan:'studio/album/93b.webp'}]);
  assert.equal(row.upperPlan,'site-assets/studio/album/93b.webp?v='+mini.revision);
  assert.equal(attachmentName(row.upperPlan),'93b.webp');
  assert.equal(attachmentName('panel.webp'),'panel.webp');
});
test('area limits include boundaries, accept decimals and combine with bedrooms and floors',()=>{
  const rows=[{area:30,bedrooms:0,floors:1},{area:37.5,bedrooms:1,floors:1},
    {area:75,bedrooms:2,floors:2},{area:76,bedrooms:3,floors:1},{}];
  const select=values=>rows.filter(projectFilter({...initialFilters,...values}).matches);
  assert.deepEqual(select({}),rows);
  assert.deepEqual(select({min:'37,5',max:'75',bedrooms:[1,2],floors:[1,2]}),rows.slice(1,3));
  assert.deepEqual(select({min:'37.5',max:'75',bedrooms:[1,2],floors:[2]}),[rows[2]]);
  assert.deepEqual(select({bedrooms:[0]}),[rows[0]]);
  assert.deepEqual(select({min:'75'}),rows.slice(2,4));
  assert.deepEqual(select({max:'30'}),[rows[0]]);
  for(const min of ['75','-1','abc']) assert.ok(projectFilter({...initialFilters,min,max:'35'}).error);
});
test('priced cards and drafts link directly to cost and keep estimates distinct',()=>{
  const [project]=siteCatalog([{...mini,estimated:true,kitPrice:750000,assembledPrice:1250000,loft:true,upperPlan:'upper.png'}]);
  assert.equal(project.floors,1);
  assert.equal(project.link,'https://www.eftsip.ru/projects/lesnaya-mini.html#price');
  const text=projectDescription(project);
  assert.ok(text.includes(project.link));
  assert.match(text,/Предварительный расчёт/);
  assert.match(text,/Домокомплект от 750\s000 ₽/);
  assert.match(text,/Со сборкой от 1\s250\s000 ₽/);
});
