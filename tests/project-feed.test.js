import test from 'node:test';
import assert from 'node:assert/strict';
import { salesContext } from '../src/features/salesAssistant.js';
import { attachmentName, projectDescription, siteCatalog } from '../src/features/projectFeed.js';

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
