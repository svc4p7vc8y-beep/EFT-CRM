import test from 'node:test';
import assert from 'node:assert/strict';
import { attachmentError, carriesFiles, transferFiles } from '../src/features/attachment-input.js';

const MB=1024*1024;
const photo={name:'Снимок.png',type:'image/png',size:MB};
const pdf={name:'Проект.pdf',type:'application/pdf',size:2*MB};
const item={kind:'file',getAsFile:()=>photo};

test('Вставка берёт файл один раз, даже когда браузер заполнил оба списка',()=>{
  assert.deepEqual(transferFiles({files:[photo,pdf],items:[item]}),[photo,pdf]);
  assert.deepEqual(transferFiles({items:[{kind:'string'},item,{kind:'file',getAsFile:()=>null}]}),[photo]);
  assert.deepEqual(transferFiles(undefined),[]);
  assert.deepEqual(transferFiles({types:['text/plain'],items:[{kind:'string'}]}),[]);
});
test('Распознаём перетаскивание файлов до выдачи браузером их содержимого',()=>{
  assert.ok(carriesFiles({types:['Files'],files:[]}));
  assert.ok(carriesFiles({items:[item]}));
  assert.ok(!carriesFiles({types:['text/plain','text/uri-list'],items:[{kind:'string'}]}));
  assert.ok(!carriesFiles(null));
});
test('Скрепка, буфер и перетаскивание соблюдают общие ограничения для всего черновика',()=>{
  const ten={...photo,size:10*MB};
  assert.equal(attachmentError([ten,ten,{...pdf,size:5*MB}]),'');
  assert.equal(attachmentError(Array(8).fill(photo)),'');
  assert.match(attachmentError(Array(9).fill(photo)),/8 файлов/);
  assert.match(attachmentError([{...ten,size:ten.size+1}]),/10 МБ/);
  assert.match(attachmentError([ten,ten,{...pdf,size:5*MB+1}]),/25 МБ/);
  assert.match(attachmentError([photo,{...pdf,size:0}]),/Пустой/);
  assert.match(attachmentError([photo,{name:'installer.exe',type:'application/octet-stream',size:12}]),/Выберите/);
  for (const name of ['дом.JPG','План.webp','Смета.XLSX','Акт.docx','чертежи.zip','смета.PDF','запись.txt']) {
    assert.equal(attachmentError([{name,type:'',size:500}]),'');
  }
});
