import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

test('непривязанный MAX-диалог предлагает ответ и связь с заявкой или заказом', async () => {
  globalThis.localStorage = { getItem: () => null };
  const vite = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
  try {
    const { Communications } = await vite.ssrLoadModule('/src/features/Communications.jsx');
    const { createDemoState } = await vite.ssrLoadModule('/src/app/model.js');
    const state = createDemoState();
    state.activities.unshift({ ...state.activities.find((item) => item.channel === 'email' && !item.siteId), id: 'max-test', channel: 'max', type: 'message', direction: 'incoming', subject: '', text: 'Фото', createdAt: new Date(Date.now() + 86400000).toISOString(), attachments: [{ kind: 'sender', name: 'Клиент MAX' }, { kind: 'max_chat', id: '12345' }, { key: 'm-12345678901234567890123456789012.jpg', name: 'Фото из MAX.jpg', mime: 'image/jpeg', url: '/api/api.php?action=communications.file&key=m-12345678901234567890123456789012.jpg' }] });
    const html = renderToStaticMarkup(React.createElement(Communications, {
      state, search: '', command: () => {}, notify: () => {}, onCreate: () => {}, onCreateLead: () => {}, onLead: () => {}, onNotifications: () => {},
      runtime: { mode: 'server', capabilities: ['*'], assignCommunication: async () => {}, replyUnassigned: async () => {} },
    }));
    assert.match(html, /Связать диалог/);
    assert.match(html, /Новая заявка/);
    assert.match(html, /optgroup label="Заявки"/);
    assert.match(html, /optgroup label="Заказы"/);
    assert.match(html, /Ответить в MAX/);
    assert.match(html, /Ответить на сообщение/);
    assert.match(html, /<img[^>]+alt="Фото из MAX.jpg"/);
    assert.match(html, /Открыть изображение: Фото из MAX.jpg/);
    assert.match(html, /aria-label="Прикрепить фото или файл"/);
    assert.match(html, /aria-label="Открыть изображение: Фото из MAX.jpg"[^>]*><img/);
  } finally {
    await vite.close();
    delete globalThis.localStorage;
  }
});
test('Анкета Авито видна до привязки и в карточке, ответ менеджера убирает черновик', async () => {
  globalThis.localStorage = { getItem: () => null };
  const vite = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
  try {
    const { Communications } = await vite.ssrLoadModule('/src/features/Communications.jsx');
    const { createDemoState } = await vite.ssrLoadModule('/src/app/model.js');
    const state = createDemoState();
    const form = {
      id: 'demo-form', siteId:'', channel:'avito', direction:'incoming',
      text: 'Какой дом построить: Из сип-панелей\nКакой будет площадь: 30 м²\nСколько этажей: 1',
      createdAt:'2099-01-01T01:00:00Z', attachments:[{kind:'avito_chat',id:'u2i-a~b'}],
    };
    state.activities.push(form);
    const render = () => renderToStaticMarkup(React.createElement(Communications, {
      state, search:'', runtime:{mode:'server',replyUnassigned:assert.fail,sendCommunication:assert.fail},
    }));
    assert.match(render(),/Черновик ответа/);
    form.siteId=state.sites[0].id;
    assert.match(render(),/Дом из СИП-панелей · 30 м²/);
    assert.match(render(),/type="button" class="draft-insert"/);
    state.activities.push({...form, id:'reply',direction:'outgoing',text:'Есть пример планировки?',createdAt:'2099-01-01T01:01:00Z'});
    assert.doesNotMatch(render(),/Черновик ответа/);
  } finally {
    await vite.close();
    delete globalThis.localStorage;
  }
});

test('Фото Авито видны в обе стороны, документы доступны отдельно, подписи сохраняются', async () => {
  globalThis.localStorage = { getItem: () => null };
  const vite = await createServer({ server: { middlewareMode: true }, appType: 'custom' });
  try {
    const { Communications } = await vite.ssrLoadModule('/src/features/Communications.jsx');
    const { ClientWorkspace } = await vite.ssrLoadModule('/src/features/ClientWorkspace.jsx');
    const { createDemoState } = await vite.ssrLoadModule('/src/app/model.js');
    const { DraftAttachments,appendAttachments } = await vite.ssrLoadModule('/src/features/MessagePhotos.jsx');
    const state=createDemoState();
    const lead=state.leads[0];
    const attachment=(name,mime)=>({key:name,name,mime,url:'/api/api.php?action=communications.file&key='+name});
    const photo=attachment('Фасад.jpg','image/jpeg');
    const plan=attachment('План.png','image/png');
    const doc=attachment('Смета.pdf','application/pdf');
    const incoming={id:'in',siteId:lead.siteId,channel:'avito',type:'message',direction:'incoming',text:'Фото в Авито',
      createdAt:'2099-01-01T02:00:00Z',attachments:[{kind:'avito_chat',id:'test~chat'},{...photo,kind:'avito_media'}]};
    state.activities=[
      incoming,
      {...incoming,id:'out',direction:'outgoing',createdAt:'2099-01-01T02:03:00Z',text:'Посмотрите план',attachments:[plan,doc]},
    ];
    const inbox=()=>renderToStaticMarkup(React.createElement(Communications,{state,search:'',runtime:{mode:'server',sendCommunication:assert.fail,replyUnassigned:assert.fail}}));
    for (const html of [inbox(),renderToStaticMarkup(React.createElement(ClientWorkspace,{state,lead,liveSession:true,sendCommunication:assert.fail}))]) {
      for (const name of ['Фасад.jpg','План.png']) {
        assert.equal(html.split('alt="'+name+'"').length,2);
      }
      assert.doesNotMatch(html,/<p>Фото в Авито<\/p>/);
      assert.match(html,/Смета.pdf/);
      assert.match(html,/Посмотрите план/);
    }
    state.activities=[{...incoming,siteId:''}];
    assert.match(inbox(),/alt="Фасад.jpg"/);
    const files=[{name:'Фасад.JPG',type:''},{name:'Смета.pdf',type:'application/pdf'}];
    const draft=renderToStaticMarkup(React.createElement(DraftAttachments,{files,setFiles:assert.fail}));
    assert.match(draft,/type="button" aria-label="Посмотреть Фасад.JPG"/);
    assert.match(draft,/Убрать Смета.pdf/);
    const input={files:[{size:11*1024*1024}],value:'photo.jpg'};
    let warning=false;
    appendAttachments([],input,assert.fail,()=>{warning=true;});
    assert.ok(warning);
    assert.equal(input.value,'');
  } finally {
    await vite.close();
    delete globalThis.localStorage;
  }
});
