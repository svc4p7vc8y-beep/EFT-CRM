import { useMessageAttachments, AttachmentDropHint } from './MessageAttachmentInput.jsx';
import { attachmentAccept, attachmentTip } from './attachment-input.js';
import { AvitoPhotos, DraftAttachments, avitoPhotos, isPhoto, messageCaption } from './MessagePhotos.jsx';
import { lazy, Suspense } from 'react';
import extraTemplates from './eft-quick.json';
import { FolderOpen, PanelRight, Sparkles } from 'lucide-react';
import { SalesPanel, useWideInbox } from './SalesPanel.jsx';
import { catalog, salesContext } from './salesAssistant.js';
import { siteCatalog } from './projectFeed.js';
import { crmApi, serverMode } from '../app/api.js';
import { parseBrief } from './avitoBrief.js';
import { BriefCard, DraftPreview, DialogList } from './InboxParts.jsx';
import { ClientAvatar } from '../components/ClientAvatar.jsx';
import { ClientInfoBar } from '../components/ClientInfoBar.jsx';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AlertCircle, Archive, ArrowUpRight, Bell, Check, CheckCheck, ChevronDown, ChevronLeft, ChevronRight, Download, Eye, EyeOff, FileText, Inbox, Mail, MessageSquare, MoreHorizontal, Paperclip, Phone, Plus, RefreshCw, Reply, Search, Send, Settings2, SlidersHorizontal, X } from 'lucide-react';
import { Empty, PageHeading, VoiceInput } from '../components/UI.jsx';
import { openDocument } from '../components/DocumentViewer.jsx';
import { dateLabel, employee } from '../app/model.js';

const Assistant=lazy(()=>import('./Assistant.jsx'));
const EftLibrary = lazy(()=>import('./EftLibrary.jsx'));
const MY_MAX_URL = 'https://web.max.ru/';

function openMyMax(event) {
  // Preserve browser conventions for modified clicks and retain a normal link if popups are blocked.
  if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
  let popup;
  try {
    popup = window.open('about:blank', '_blank', 'popup=yes,width=1120,height=820,resizable=yes,scrollbars=yes');
    if (!popup) return;
    popup.opener = null;
    popup.location.replace(MY_MAX_URL);
    event.preventDefault();
  } catch {
    popup?.close();
  }
}

const CHANNELS = [
  { id: '', label: 'Все каналы', icon: MessageSquare }, { id: 'email', label: 'Почта', icon: Mail },
  { id: 'whatsapp', label: 'WhatsApp', icon: MessageSquare }, { id: 'telegram', label: 'Telegram', icon: Send },
  { id: 'max', label: 'MAX', icon: MessageSquare }, { id: 'avito', label: 'Авито', icon: MessageSquare }, { id: 'call', label: 'Звонки', icon: Phone }, { id: 'note', label: 'Внутренние', icon: Phone },
];
const QUICK_REPLIES = [
  { id: 'default-1', title: 'Получили', text: 'Спасибо, получили информацию.' },
  { id: 'default-2', title: 'Расчёт', text: 'Подготовим расчёт и вернёмся с ответом.' },
  { id: 'default-3', title: 'Звонок', text: 'Уточните, пожалуйста, удобное время для звонка.' },
];
const WORKFLOW = { '': 'Без статуса', reply: 'Нужно ответить', waiting: 'Ждём клиента', working: 'В работе', closed: 'Закрыто' };
const STATUS = { internal: ['В CRM', Check], saved: ['Сохранено', Check], queued: ['В очереди', Check], sent: ['Отправлено', CheckCheck], delivered: ['Доставлено', CheckCheck], error: ['Ошибка', AlertCircle] };
const channelName = (id) => CHANNELS.find((item) => item.id === id)?.label || (id === 'call' ? 'Звонок' : 'Система');
const filesOf = (item) => (item.attachments || []).filter((file) => file?.key && file?.name && file?.url);
const UNASSIGNED = '__unassigned_message__';
const senderOf = (item) => { const sender = item.attachments?.find((entry) => entry?.kind === 'sender'); return sender?.email || sender?.name || ''; };
const recipientOf = (item) => item.attachments?.find((entry) => entry?.kind === 'recipient')?.email || '';
const correspondentOf = (item) => item.direction === 'outgoing' ? recipientOf(item) : senderOf(item);
const maxChatOf = (item) => item.attachments?.find((entry) => entry?.kind === 'max_chat')?.id || '';
const avitoChatOf = (item) => item.attachments?.find((entry) => entry?.kind === 'avito_chat')?.id || '';
const targetSiteId = (state, type, id) => type === 'site' ? id : type === 'lead' ? state.leads.find((item) => item.id === id)?.siteId : state.orders.find((item) => item.id === id)?.siteId;
function AssignmentTargetSelect({ state, value, onChange, label = 'Связать с записью CRM' }) {
  return <select aria-label={label} value={value} onChange={onChange}><option value="">Выберите клиента, заявку или заказ</option><optgroup label="Заявки">{state.leads.map((lead) => { const site = state.sites.find((item) => item.id === lead.siteId); const client = state.clients.find((item) => item.id === site?.clientId); return <option key={lead.id} value={`lead:${lead.id}`}>{client?.name || 'Клиент'} · {site?.name || 'Объект'}</option>; })}</optgroup><optgroup label="Заказы">{state.orders.map((order) => { const site = state.sites.find((item) => item.id === order.siteId); const client = state.clients.find((item) => item.id === site?.clientId); return <option key={order.id} value={`order:${order.id}`}>{order.number} · {client?.name || 'Клиент'}</option>; })}</optgroup><optgroup label="Клиенты и объекты">{state.sites.map((site) => <option key={site.id} value={`site:${site.id}`}>{state.clients.find((item) => item.id === site.clientId)?.name || 'Клиент'} · {site.name}</option>)}</optgroup></select>;
}

export function Communications({ state, search, command, runtime = { mode: 'demo' }, notify, onCreate, onCreateLead, onTask, onLead, onNotifications, focusMessageId = '' }) {
  const [greeting,setGreeting]=useState({enabled:false,text:''});const [greetingBusy,setGreetingBusy]=useState(false);
  useEffect(()=>{if(runtime.loadAvitoGreeting)runtime.loadAvitoGreeting().then(result=>setGreeting(result.settings)).catch(()=>{});},[runtime.loadAvitoGreeting]);
  const [channel, setChannel] = useState(''); const [mailFolder, setMailFolder] = useState('all');  const [chosenChannel, setSendChannel] = useState(''); const [selectedSite, setSelectedSite] = useState(''); const [mobileThreadOpen, setMobileThreadOpen] = useState(false);
  const [recoveringImage, setRecoveringImage] = useState('');
  const [brokenImages, setBrokenImages] = useState([]);
  const [query, setQuery] = useState(''); const [selectedMessages, setSelectedMessages] = useState([]); const [batchSite, setBatchSite] = useState(''); const [batchBusy, setBatchBusy] = useState(false);
  const [dialogOwners, setDialogOwners] = useState([]); const [savingDialogOwners, setSavingDialogOwners] = useState(false);
  const [attentionFilter, setAttentionFilter] = useState('all');
  const [templates, setTemplates] = useState(QUICK_REPLIES); const [templateOpen, setTemplateOpen] = useState(false); const [templateTitle, setTemplateTitle] = useState(''); const [templateText, setTemplateText] = useState(''); const [fileView, setFileView] = useState(false);
  const [rules, setRules] = useState([]); const [ruleField, setRuleField] = useState('sender'); const [ruleContains, setRuleContains] = useState(''); const [ruleOperation, setRuleOperation] = useState('ignore'); const [ruleSite, setRuleSite] = useState('');
  const [onlyUnread, setOnlyUnread] = useState(false); const [message, setMessage] = useState(''); const [subject, setSubject] = useState('');
  const [settingsOpen, setSettingsOpen] = useState(false); const [connectors, setConnectors] = useState([]); const [files, setFiles] = useState([]); const [replyTo, setReplyTo] = useState(null); const [busy, setBusy] = useState(false); const [syncing, setSyncing] = useState(false); const [assignments, setAssignments] = useState({});
  const [mailAddress, setMailAddress] = useState('sale@eftsip.ru'); const [mailPassword, setMailPassword] = useState(''); const [showMailPassword, setShowMailPassword] = useState(false); const [savingMail, setSavingMail] = useState(false);
  const [telegramToken, setTelegramToken] = useState(''); const [showTelegramToken, setShowTelegramToken] = useState(false); const [savingTelegram, setSavingTelegram] = useState(false);
  const [telegramLink, setTelegramLink] = useState('');
  const [maxToken, setMaxToken] = useState(''); const [showMaxToken, setShowMaxToken] = useState(false); const [savingMax, setSavingMax] = useState(false); const [checkingMax, setCheckingMax] = useState(false);
  const [avitoClientId, setAvitoClientId] = useState(''); const [avitoSecret, setAvitoSecret] = useState(''); const [avitoAccountId, setAvitoAccountId] = useState(''); const [savingAvito, setSavingAvito] = useState(false); const [syncingAvito, setSyncingAvito] = useState(false);
  const [maxLink, setMaxLink] = useState('');
  const [maxRecipients, setMaxRecipients] = useState({ users: [], selectedIds: [] });
  const [savingMaxRecipients, setSavingMaxRecipients] = useState(false);
  const [assistantOpen, setAssistantOpen] = useState(false);
  const [alertsOn, setAlertsOn] = useState(() => localStorage.getItem('eft-crm-browser-alerts') === 'on');
  const fileInput = useRef(null);
  const threadRef = useRef(null);const readingHistory=useRef(false);const nearBottom=useRef(true);const openedThread=useRef('');const focusedMessage=useRef('');
  useEffect(() => { if (!runtime.loadConnectorStatuses) return; const controller = new AbortController(); runtime.loadConnectorStatuses(controller.signal).then(setConnectors).catch(() => setConnectors([])); return () => controller.abort(); }, [runtime.loadConnectorStatuses, settingsOpen, syncingAvito]);
  useEffect(() => { if (!settingsOpen || !runtime.loadMaxRecipients || !(runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage'))) return; runtime.loadMaxRecipients().then((result) => setMaxRecipients({ users: result.users || [], selectedIds: result.selectedIds || [] })).catch((error) => notify(error.message, true)); }, [settingsOpen, runtime.loadMaxRecipients, runtime.capabilities]);
  useEffect(() => { if (!runtime.loadCommunicationTemplates) return; runtime.loadCommunicationTemplates().then((rows) => { if (Array.isArray(rows)) setTemplates(rows); }).catch(() => {}); }, [runtime.loadCommunicationTemplates]);
  useEffect(() => { if (!runtime.loadCommunicationRules) return; runtime.loadCommunicationRules().then(setRules).catch(() => {}); }, [runtime.loadCommunicationRules]);
  const [hiddenDraft, setHiddenDraft] = useState('');
  const [infoOpen, setInfoOpen] = useState(false);
  const pageRef = useRef(null);
  useEffect(()=>{
    function dismissMenus(event) {
      const root = pageRef.current;
      root?.querySelectorAll('.communication-more[open],.dialog-filter-more[open],.dialog-thread-menu[open]').forEach(menu=>{
        if (event.key==='Escape'||!menu.contains(event.target)) menu.open=false;
      });
    }
    const escape = event=>{if (event.key==='Escape') dismissMenus(event);};
    document.addEventListener('pointerdown',dismissMenus);
    document.addEventListener('keydown',escape);
    return ()=>{document.removeEventListener('pointerdown',dismissMenus);document.removeEventListener('keydown',escape);};
  },[]);
  const [showEmpty, setShowEmpty] = useState(false);
  const needle = [search, query].filter(Boolean).join(' ').trim().toLowerCase();
  const today = new Date().toISOString().slice(0,10);
  const briefs = useMemo(() => {
    const result = new Map();
    for (const item of state.activities) {
      const brief = parseBrief(item);
      if (brief) result.set(item.id, brief);
    }
    return result;
  }, [state.activities]);

  // Filter whole conversations, never the history shown in a matching chat.
  const groups = useMemo(() => {
    const clients = new Map(state.clients.map(c=>[c.id,c]));
    const byId = new Map(state.sites.map(site=>[site.id, {
      id:site.id, site, client:clients.get(site.clientId), messages:[],
    }]));
    for (const item of state.activities) {
      if (item.channel==='system' || (channel && item.channel!==channel)) continue;
      if ((mailFolder==='ignored') !== Boolean(item.ignored)) continue;
      if (['incoming','outgoing'].includes(mailFolder) && (item.channel!=='email'||item.direction!==mailFolder)) continue;
      if (item.siteId) {
        byId.get(item.siteId)?.messages.push(item);
        continue;
      }
      if (!['email','max','avito'].includes(item.channel)||!['incoming','outgoing'].includes(item.direction)) continue;
      const key = item.channel==='max' ? maxChatOf(item) : item.channel==='avito' ? avitoChatOf(item) : correspondentOf(item).toLowerCase();
      const id = UNASSIGNED + item.channel + ':' + (key || item.id);
      if (!byId.has(id)) byId.set(id, {id, channel:item.channel, group:true, messages:[]});
      byId.get(id).messages.push(item);
    }
    return [...byId.values()].map(row=>{
      row.messages.sort((a,b)=>new Date(b.createdAt)-new Date(a.createdAt));
      const last = row.messages[0];
      if (row.group) {
        row.sender = senderOf(row.messages.find(m=>m.direction==='incoming') || {}) || correspondentOf(last) || 'Без имени';
        row.client = {name:row.sender};
      }
      return {...row,last,latest:last,unread:row.messages.filter(m=>!m.read&&!m.ignored).length,
        preview:briefs.get(last?.id)?.title || (last?.channel==='email' && last.subject) || last?.text,
        channelLabel:last ? channelName(last.channel) : row.site?.name};
    }).sort((a,b)=>new Date(b.last?.createdAt||0)-new Date(a.last?.createdAt||0));
  },[channel,mailFolder,state.activities,state.sites,state.clients,briefs]);
  const rows = useMemo(()=>groups.filter(row=>{
    if (!row.last && (!showEmpty || channel || mailFolder!=='all')) return false;
    if (onlyUnread && !row.unread && row.id!==selectedSite) return false;
    if (attentionFilter==='reply' && (row.last?.direction!=='incoming'||['closed','waiting'].includes(row.last?.workflowStatus))) return false;
    if (attentionFilter==='brief' && !row.messages.some(m=>briefs.has(m.id))) return false;
    if (attentionFilter==='overdue' && !row.messages.some(m=>m.followUpAt && m.followUpAt<today && m.workflowStatus!=='closed')) return false;
    return !needle || [row.client?.name,row.site?.name].join(' ').toLowerCase().includes(needle) ||
      row.messages.some(m=>[m.subject,m.text,correspondentOf(m),...(m.attachments||[]).map(f=>f.name)].join(' ').toLowerCase().includes(needle));
  }),[groups,needle,attentionFilter,onlyUnread,briefs,showEmpty,selectedSite,today,channel,mailFolder]);
  const current = rows.find(row=>row.id===selectedSite) || rows[0];
  const activeId = current?.id || '';
  const inboxSelected = Boolean(current?.group);
  const activeGroup = inboxSelected ? current : undefined;
  const active = current?.site;
  const client = current?.client;
  const lead = active && state.leads.find(item=>item.siteId===activeId);

  useEffect(() => { setDialogOwners(lead?.ownerIds || (lead?.ownerId ? [lead.ownerId] : [])); }, [lead?.id, lead?.ownerIds?.join(','), lead?.ownerId]);
  async function saveDialogOwners() { if (!lead) return; setSavingDialogOwners(true); try { await Promise.resolve(command('lead.update', { id: lead.id, ownerIds: dialogOwners, ownerId: dialogOwners[0] || '' })); notify('Ответственные по переписке сохранены'); } catch (error) { notify(error.message, true); } finally { setSavingDialogOwners(false); } }
  const linkMessageId = activeGroup?.messages.find((item) => item.direction === 'incoming')?.id || '';
  const thread = useMemo(()=>[...(current?.messages||[])].reverse(),[current]);
  const gallery = useMemo(()=>thread.flatMap(avitoPhotos),[thread]);
  const sendChannel=chosenChannel || thread.findLast(m=>['email','avito','telegram','whatsapp','max'].includes(m.channel))?.channel || 'email';
  const wide=useWideInbox();
  const [collapsed,setCollapsed]=useState(false);
  const [drawer,setDrawer]=useState(false);
  const [aiTab,setAiTab]=useState('');
  const [library,setLibrary]=useState('');
  const [feed,setFeed]=useState({rows:catalog,status:''});
  const refreshProjects=Boolean(library || aiTab);
  useEffect(()=>{
    if (!serverMode) return;
    if (!refreshProjects && feed.rows!==catalog) return;
    const controller=new AbortController();
    setFeed(prev=>({...prev,status:'Обновляем каталог…'}));
    crmApi.siteProjects(controller.signal).then(result=>{
      if (!controller.signal.aborted) setFeed({rows:siteCatalog(result.projects),status:result.stale?'Резервная копия':'С сайта'});
    }).catch(()=>{
      if (!controller.signal.aborted) setFeed(prev=>({...prev,status:'Нет связи с каталогом. Показана сохранённая копия'}));
    });
    return ()=>controller.abort();
  },[refreshProjects]);
  const context=useMemo(()=>salesContext(thread,briefs,active,feed.rows),[thread,briefs,active,feed.rows]);
  const draft=mailFolder==='all' ? context.draft : null;
  const cardOpen=Boolean(current && (wide ? !collapsed : drawer));
  const destination=activeGroup?.channel || sendChannel;
  const conversationFiles=useMemo(()=>thread.flatMap(item=>filesOf(item).map(file=>({...file,siteId:item.siteId}))).reverse(),[thread]);
  function openAssistant(tab) {
    setSelectedSite(activeId);
    setDrawer(false);
    setAiTab(tab);
  }
  const draftActions=<div className="eft-draft-actions">
    <button type="button" disabled={busy} onClick={()=>openAssistant('analysis')}><Sparkles size={14}/>Помощник ЭФТ</button>
    <button type="button" disabled={busy} onClick={()=>openLibrary('templates')}>Быстрые ответы</button>
  </div>;
  function closePanel() { if(wide) setCollapsed(true); else setDrawer(false); }
  function openLibrary(tab) {
    setDrawer(false);
    setSelectedSite(activeId);
    setLibrary(tab);
  }
  function focusComposer(edit=false) {
    requestAnimationFrame(()=>{
      const input=pageRef.current?.querySelector('.message-composer textarea');
      input?.focus();
      if(edit) input?.select();
    });
  }
  function insertMaterials(text,additions) {
    setSelectedSite(activeId);
    setMessage(text);
    setFiles(prev=>[...prev,...additions]);
    setLibrary('');
    setAiTab('');
    focusComposer();
  }
  useEffect(()=>{setAiTab('');},[activeId,channel,mailFolder,destination,fileView]);
  useEffect(()=>{ setLibrary('');setDrawer(false); },[activeId,channel,mailFolder,wide,mobileThreadOpen,fileView]);
  useEffect(()=>{
    setMessage(''); setFiles([]); setReplyTo(null); setSubject(''); setSelectedMessages([]);
    setInfoOpen(false); setAssistantOpen(false); setHiddenDraft('');
    setTelegramLink(''); setMaxLink('');
    setSendChannel('');
  },[activeId,channel]);
  function insertDraft(edit=false) {
    if (!draft || message || busy) return;
    setSelectedSite(activeId);
    setReplyTo(draft.item);
    setSendChannel(draft.item.channel);
    if (draft.item.channel==='email' && draft.item.subject && !subject) setSubject('Re: '+draft.item.subject.replace(/^Re:\s*/i,''));
    setMessage(draft.text);
    focusComposer(edit);
  }
  useEffect(() => {
    if (!focusMessageId || focusedMessage.current===focusMessageId) return;
    const item = state.activities.find((row) => row.id === focusMessageId);
    if (!item) return;
    if (channel || mailFolder !== (item.ignored ? 'ignored' : 'all') || query || onlyUnread || attentionFilter !== 'all') {
      setChannel(''); setMailFolder(item.ignored ? 'ignored' : 'all'); setQuery(''); setOnlyUnread(false); setAttentionFilter('all');
      return;
    }
    if (item.siteId) setSelectedSite(item.siteId);
    else { const group = groups.find((row) => row.messages.some((message) => message.id === focusMessageId)); if (group) {  setSelectedSite(group.id); } }
    setMobileThreadOpen(true);
  }, [focusMessageId, state.activities, channel, mailFolder, query, onlyUnread, attentionFilter, groups]);
  useEffect(() => {const el=threadRef.current;if(!el)return;const threadKey=`${activeId}:${mobileThreadOpen}`;const opening=openedThread.current!==threadKey;openedThread.current=threadKey;const entry=focusMessageId&&focusedMessage.current!==focusMessageId&&[...el.children].find(item=>item.dataset.notificationMessage===focusMessageId);if(entry){entry.scrollIntoView({block:'center'});focusedMessage.current=focusMessageId;}else if(opening||nearBottom.current){if(opening)readingHistory.current=false;el.scrollTop=el.scrollHeight;nearBottom.current=true;}},[activeId,thread.length,focusMessageId,mobileThreadOpen,files.length]);
  const activeConnector = connectors.find((item)=>item.id===sendChannel);

  const overdueCount = state.activities.filter((item)=>item.followUpAt && item.followUpAt < today && item.workflowStatus!=='closed'&&!item.ignored).length;

  const latestIncoming = [...thread].reverse().find((item)=>item.direction==='incoming');
  const assistantSummary = thread.length ? `${thread.length} сообщений. Последнее обращение: ${latestIncoming ? latestIncoming.text.slice(0,240) : 'входящих сообщений нет'}` : 'Сообщений пока нет.';
  const allFiles = useMemo(() => state.activities.filter((item)=>item.siteId).flatMap((item)=>filesOf(item).filter((file)=>file.key).map((file)=>({...file,siteId:item.siteId,activityId:item.id}))), [state.activities]);
  const duplicates = useMemo(() => { const seen=new Map(); const result=[]; for (const client of state.clients) { const key=String(client.email||'').trim().toLocaleLowerCase('ru'); if (!key) continue; if (seen.has(key)) result.push([seen.get(key),client]); else seen.set(key,client); } return result; }, [state.clients]);
  async function send(event) {
    event.preventDefault(); if (busy) return;
    if (['telegram', 'max', 'avito'].includes(sendChannel) && !activeConnector?.linkedSiteIds?.includes(activeId)) { notify(`Сначала привяжите ${sendChannel === 'max' ? 'MAX' : sendChannel === 'avito' ? 'Авито' : 'Telegram'}-чат к этому клиенту.`, true); return; }
    setBusy(true);
    try {
      if (runtime.sendCommunication) {
        const result = await runtime.sendCommunication({siteId:activeId,channel:sendChannel,subject,text:message,replyTo:replyTo?.id||'',files});
        if (result.deliveryStatus==='error') notify(`Сообщение сохранено, но не отправлено: ${result.deliveryError}`,true); else notify(result.deliveryStatus==='sent'?'Сообщение отправлено':'Сообщение сохранено в CRM');
      } else command('communication.send',{siteId:activeId,channel:sendChannel,subject,text:message,attachments:files.map((file)=>({name:file.name,size:file.size,mime:file.type}))});
      setMessage(''); setSubject(''); setFiles([]); setReplyTo(null);
    } catch(error) { notify(error.message,true); } finally { setBusy(false); }
  }
  const attachmentInput=useMessageAttachments({
    files, setFiles, notify, inbox:true, onAttach:()=>setSelectedSite(activeId),
    enabled:Boolean(activeId && !busy && (!inboxSelected || (linkMessageId && runtime.replyUnassigned && mailFolder!=='ignored'))),
    context:activeId+'|'+(activeGroup?.channel || sendChannel),
  });
  async function selectConversation(id) {
    setSelectedSite(id);
    setMobileThreadOpen(true);
    if (!rows.find(row=>row.id===id)?.unread) return;
    try { await command('communication.read',{siteId:id,channel}); }
    catch(error) { notify(error.message,true); }
  }
  async function syncInbox() { if (syncing) return; setSyncing(true); try { const result = await runtime.syncMail(); notify(`Почта проверена: новых писем ${result.summary.imported}, без клиента ${result.summary.unassigned}.`); } catch (error) { notify(error.message, true); } finally { setSyncing(false); } }
  async function assignMessage(id) { const selection = assignments[id] || ''; const [targetType, targetId] = selection.split(':'); const siteId = targetSiteId(state, targetType, targetId); if (!siteId || !runtime.assignCommunication) return; try { await runtime.assignCommunication(id, targetType, targetId); setAssignments((current) => { const next = { ...current }; delete next[id]; return next; }); setSelectedSite(siteId); if (runtime.loadConnectorStatuses) runtime.loadConnectorStatuses().then(setConnectors).catch(() => {}); notify(targetType === 'order' ? 'Диалог привязан к заказу' : targetType === 'lead' ? 'Диалог привязан к заявке' : 'Диалог привязан к клиенту'); } catch (error) { notify(error.message, true); } }
  async function replyToUnassigned(event) { event.preventDefault(); if (busy || !runtime.replyUnassigned || !linkMessageId || (!message.trim() && !files.length)) return; const sourceId = activeGroup?.messages.some((item) => item.id === replyTo?.id && item.direction === 'incoming') ? replyTo.id : linkMessageId; setBusy(true); try { const result = await runtime.replyUnassigned(sourceId, message, subject, files); if (result.deliveryStatus !== 'sent') { notify(result.deliveryStatus === 'error' ? `Ответ не доставлен: ${result.deliveryError}` : 'Ответ сохранён в CRM, но канал не подтвердил доставку.', true); return; } notify('Ответ отправлен'); setMessage(''); setSubject(''); setFiles([]); setReplyTo(null); } catch (error) { notify(error.message, true); } finally { setBusy(false); } }
  async function ignoreMessage(id, ignored) { try { await runtime.ignoreCommunication(id, ignored); notify(ignored ? 'Сообщение перенесено в «Не учитывать»' : 'Сообщение возвращено во входящие'); } catch (error) { notify(error.message, true); } }
  async function recoverChatImages() {
    if (!activeGroup || !runtime.recoverMaxImages || recoveringImage) return;
    const candidates = activeGroup.messages.filter((item) => item.channel === 'max' && item.attachments?.some((entry) => entry?.kind === 'max_image_unavailable' || entry?.mime?.startsWith('image/')));
    setRecoveringImage('chat');
    let recovered = 0; let remaining = 0;
    try {
      for (const item of candidates) { const result = await runtime.recoverMaxImages(item.id); recovered += result.recovered || 0; remaining += result.remaining || 0; }
      setBrokenImages([]);
      notify(recovered ? `Восстановлено фото: ${recovered}` : remaining ? 'MAX пока не отдал фотографии. Попробуйте позже.' : 'Фотографии сохранены на сервере CRM.', !!remaining && !recovered);
    } catch (error) { notify(error.message, true); }
    finally { setRecoveringImage(''); }
  }
  async function runBatch(operation) { if (!selectedMessages.length || batchBusy || !runtime.batchCommunications) return; setBatchBusy(true); try { const result=await runtime.batchCommunications(selectedMessages,operation,batchSite); setSelectedMessages([]); notify(`Обработано писем: ${result.changed}`); } catch (error) { notify(error.message,true); } finally { setBatchBusy(false); } }
  async function setWorkflow(item, status, followUpAt=item.followUpAt||'') { if (!runtime.updateCommunicationWorkflow) return; try { await runtime.updateCommunicationWorkflow(item.id,status,followUpAt); notify('Статус письма сохранён'); } catch(error) { notify(error.message,true); } }
  async function addTemplate(event) { event.preventDefault(); const next=[...templates,{id:crypto.randomUUID(),title:templateTitle.trim(),text:templateText.trim()}]; if (!runtime.saveCommunicationTemplates) { setTemplates(next); } else try { setTemplates(await runtime.saveCommunicationTemplates(next)); } catch(error) { notify(error.message,true); return; } setTemplateTitle(''); setTemplateText(''); notify('Шаблон добавлен'); }
  async function removeTemplate(id) { const next=templates.filter((item)=>item.id!==id); if (!runtime.saveCommunicationTemplates) setTemplates(next); else try { setTemplates(await runtime.saveCommunicationTemplates(next)); } catch(error) { notify(error.message,true); return; } notify('Шаблон удалён'); }
  async function addRule(event) { event.preventDefault(); const next=[...rules,{id:crypto.randomUUID(),field:ruleField,contains:ruleContains.trim(),operation:ruleOperation,siteId:ruleOperation==='assign'?ruleSite:''}]; try { setRules(await runtime.saveCommunicationRules(next)); setRuleContains(''); notify('Правило сохранено. Оно применяется при следующей загрузке новых писем.'); } catch(error) { notify(error.message,true); } }
  async function removeRule(id) { try { setRules(await runtime.saveCommunicationRules(rules.filter((item)=>item.id!==id))); notify('Правило удалено'); } catch(error) { notify(error.message,true); } }
  async function mergeDuplicate(target, source) { if (!window.confirm(`Объединить «${source.name}» с «${target.name}»? Все объекты и история перейдут к основному клиенту.`)) return; try { const access=await runtime.deletionAccess?.(); const password=Number(access?.unlockedUntil||0)>Math.floor(Date.now()/1000)?'':window.prompt('Введите пароль удаления. После этого повторный ввод 30 минут не потребуется.'); if (password===null) return; await runtime.mergeClients(target.id,source.id,password); notify('Карточки объединены'); } catch(error) { notify(error.message,true); } }
  async function saveMail(event) { event.preventDefault(); if (savingMail) return; setSavingMail(true); try { const statuses = await runtime.saveMailSettings(mailAddress, mailPassword); setConnectors(statuses); setMailPassword(''); notify('Почтовый ящик сохранён на сервере. Теперь нажмите «Проверить почту».'); } catch (error) { notify(error.message, true); } finally { setSavingMail(false); } }
  async function saveTelegram(event) { event.preventDefault(); if (savingTelegram) return; setSavingTelegram(true); try { const result = await runtime.saveTelegramSettings(telegramToken); setConnectors(result.connectors); setTelegramToken(''); notify(`Бот @${result.username} подключён. Следующий шаг — привязать чаты клиентов и бригад.`); } catch (error) { notify(error.message, true); } finally { setSavingTelegram(false); } }
  async function makeTelegramLink() { try { setTelegramLink(await runtime.createTelegramLink(activeId)); notify('Ссылка действует 24 часа. Отправьте её клиенту удобным способом.'); } catch(error) { notify(error.message,true); } }
  async function saveMax(event) { event.preventDefault(); if (savingMax) return; setSavingMax(true); try { const result = await runtime.saveMaxSettings(maxToken); setConnectors(result.connectors); setMaxToken(''); notify(`MAX-бот @${result.username} подключён. Теперь привяжите диалоги клиентов.`); } catch (error) { notify(error.message, true); } finally { setSavingMax(false); } }
  async function saveAvito(event) { event.preventDefault(); if (savingAvito) return; setSavingAvito(true); try { const result = await runtime.saveAvitoSettings(avitoClientId.trim(), avitoSecret.trim(), avitoAccountId.trim()); setConnectors(result.connectors); setAvitoSecret(''); notify('Авито подключено. Новые сообщения появятся в диалогах; историю загрузите кнопкой синхронизации.'); } catch (error) { notify(error.message, true); } finally { setSavingAvito(false); } }
  async function syncAvito() { if (syncingAvito) return; setSyncingAvito(true); try { const result = await runtime.syncAvito(); notify(`Авито: проверено диалогов ${result.summary.chats}, загружено сообщений ${result.summary.imported}, пропущено диалогов ${result.summary.skipped || 0}.`); } catch (error) { notify(error.message, true); } finally { setSyncingAvito(false); } }
  async function checkMax() { if (checkingMax) return; setCheckingMax(true); try { const result = await runtime.checkMaxConnection(); notify(result.repaired ? 'Подписка MAX на сообщения восстановлена. Отправьте боту новое сообщение.' : `Подписка MAX работает. Привязано диалогов: ${result.linkedChats}. Непривязанные сообщения появятся в «Без клиента».`); } catch (error) { notify(error.message, true); } finally { setCheckingMax(false); } }
  async function makeMaxLink() { try { setMaxLink(await runtime.createMaxLink(activeId)); notify('Ссылка действует 24 часа. Отправьте её клиенту удобным способом.'); } catch(error) { notify(error.message,true); } }
  async function saveMaxRecipientSettings() { if (savingMaxRecipients) return; setSavingMaxRecipients(true); try { const result = await runtime.saveMaxRecipients(maxRecipients.selectedIds); setMaxRecipients((current) => ({ ...current, selectedIds: result.selectedIds })); notify('Получатели уведомлений MAX сохранены.'); } catch (error) { notify(error.message, true); } finally { setSavingMaxRecipients(false); } }
  async function toggleAlerts() { if (alertsOn) { localStorage.removeItem('eft-crm-browser-alerts'); setAlertsOn(false); return; } if (!('Notification' in window)) { notify('Этот браузер не поддерживает уведомления.',true); return; } const permission=await Notification.requestPermission(); if (permission==='granted') { localStorage.setItem('eft-crm-browser-alerts','on'); setAlertsOn(true); notify('Уведомления о новых сообщениях включены для этого браузера.'); } else notify('Браузер не разрешил уведомления.',true); }
  const canConfigureMail = runtime.saveMailSettings && (runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage'));
  const canConfigureTelegram = runtime.saveTelegramSettings && (runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage'));
  const canConfigureMax = runtime.saveMaxSettings && (runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage'));
  const canConfigureAvito = runtime.saveAvitoSettings && (runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage'));
  return <section ref={pageRef} className="page communications-page inbox-page">
    <PageHeading title="Общение"><div className="communication-heading-actions"><details className="communication-more"><summary aria-label="Дополнительные действия"><MoreHorizontal size={20}/></summary><div onClick={e=>{if(e.target.closest("button,a")) e.currentTarget.parentElement.open=false;}}><a className="button my-max-link" href={MY_MAX_URL} target="_blank" rel="noopener noreferrer" onClick={openMyMax} aria-label="Мой MAX — открыть в отдельном окне" title="Личный MAX в отдельном окне. Вход выполняется на официальном сайте MAX."><ArrowUpRight size={18}/><span>Мой MAX</span></a>{runtime.syncMaxFiles ? <button type="button" className="button" disabled={!!recoveringImage} onClick={async()=>{setRecoveringImage("sync");try{const r=await runtime.syncMaxFiles();notify(`MAX: загружено вложений ${r.summary.recovered}, недоступно ${r.summary.failed}`);}catch(error){notify(error.message,true);}finally{setRecoveringImage("");}}}>Загрузить файлы MAX</button>:null}{runtime.syncAvito ? <button type="button" className="button" aria-label="Загрузить чаты Авито" title="Загрузить чаты Авито" onClick={syncAvito} disabled={syncingAvito}><RefreshCw size={17}/><span>{syncingAvito ? "Загружаем…" : "Загрузить чаты Авито"}</span></button> : null}<button className="button" aria-label="Проверить почту" onClick={syncInbox} disabled={!runtime.syncMail||syncing}><RefreshCw size={17}/><span>{syncing?'Проверяем…':'Проверить почту'}</span></button><button className="button primary" aria-label="Записать звонок" onClick={()=>onCreate(activeId)} disabled={!activeId||inboxSelected}><Plus size={18}/><span>Записать звонок</span></button><button type="button" onClick={()=>setFileView((value)=>!value)}><Paperclip size={16}/>Файлы переписки · {allFiles.length}</button><button type="button" onClick={()=>openAssistant('settings')}><Sparkles size={16}/>Настройки ИИ</button><button type="button" onClick={()=>openAssistant('knowledge')}>База знаний ЭФТ</button><button type="button" onClick={()=>setTemplateOpen((value)=>!value)}><MessageSquare size={16}/>Шаблоны ответов</button><button type="button" onClick={()=>setSettingsOpen((value)=>!value)}><Settings2 size={16}/>Подключения и правила</button><button type="button" onClick={runtime.mode==='server' ? onNotifications : toggleAlerts}><Bell size={16}/>Уведомления</button></div></details></div></PageHeading>
    {settingsOpen?<section className="connector-panel"><div><strong>Каналы связи</strong><span>Ключи хранятся только на сервере CRM</span></div>{(connectors.length?connectors:[{id:'email',name:'Почта'},{id:'telegram',name:'Telegram'},{id:'whatsapp',name:'WhatsApp'},{id:'max',name:'MAX'},{id:'avito',name:'Авито'}]).map((item)=><article key={item.id}><span className={`connector-mark ${item.status||'pending'}`}/><div><strong>{item.name}</strong><small>{item.detail||'Ожидает настройки'}</small></div></article>)}{canConfigureMail?<form className="mail-setup" onSubmit={saveMail}><strong>Подключить рабочую почту</strong><p>Введите пароль внешнего приложения. Он сохранится только в закрытом файле на сервере и не появится в ответе CRM.</p><label>Адрес ящика<input type="email" value={mailAddress} onChange={(event)=>setMailAddress(event.target.value)} autoComplete="username" required/></label><label>Пароль приложения<span className="mail-password-field"><input type={showMailPassword?'text':'password'} value={mailPassword} onChange={(event)=>setMailPassword(event.target.value)} autoComplete="new-password" required minLength={6}/><button type="button" aria-label={showMailPassword?'Скрыть пароль':'Показать пароль'} onClick={()=>setShowMailPassword((value)=>!value)}>{showMailPassword?<EyeOff size={17}/>:<Eye size={17}/>}</button></span></label><button className="button primary" disabled={savingMail}>{savingMail?'Сохраняем…':'Подключить почту'}</button></form>:null}{canConfigureTelegram?<form className="mail-setup" onSubmit={saveTelegram}><strong>Подключить Telegram-бота</strong><p>Создайте бота у <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a> командой /newbot. Токен вводите здесь, не в чат. Пока подключается сам бот; привязку диалогов добавим следующим шагом.</p><label>Токен бота<span className="mail-password-field"><input type={showTelegramToken?'text':'password'} value={telegramToken} onChange={(event)=>setTelegramToken(event.target.value)} autoComplete="off" required/><button type="button" aria-label={showTelegramToken?'Скрыть токен':'Показать токен'} onClick={()=>setShowTelegramToken((value)=>!value)}>{showTelegramToken?<EyeOff size={17}/>:<Eye size={17}/>}</button></span></label><button className="button primary" disabled={savingTelegram}>{savingTelegram?'Проверяем…':'Подключить бота'}</button></form>:null}{runtime.saveCommunicationRules?<div className="mail-rules"><strong>Автоматическая сортировка новых писем</strong><div>{rules.map((rule)=><span key={rule.id}>{rule.field==='sender'?'Отправитель':'Тема'} содержит «{rule.contains}» → {rule.operation==='ignore'?'Не учитывать':'Привязать к клиенту'} <button type="button" onClick={()=>removeRule(rule.id)} aria-label="Удалить правило"><X size={13}/></button></span>)}</div><form onSubmit={addRule}><select value={ruleField} onChange={(event)=>setRuleField(event.target.value)}><option value="sender">Отправитель</option><option value="subject">Тема</option></select><input value={ruleContains} onChange={(event)=>setRuleContains(event.target.value)} placeholder="Содержит текст" maxLength={100} required/><select value={ruleOperation} onChange={(event)=>setRuleOperation(event.target.value)}><option value="ignore">Не учитывать</option><option value="assign">Привязать</option></select>{ruleOperation==='assign'?<select value={ruleSite} onChange={(event)=>setRuleSite(event.target.value)} required><option value="">Клиент и объект</option>{state.sites.map((site)=><option key={site.id} value={site.id}>{state.clients.find((row)=>row.id===site.clientId)?.name||'Клиент'} · {site.name}</option>)}</select>:null}<button className="button">Добавить правило</button></form></div>:null}</section>:null}
    {settingsOpen && canConfigureAvito && runtime.saveAvitoGreeting ? <form className="connector-panel" onSubmit={async(event)=>{event.preventDefault();setGreetingBusy(true);try{const result=await runtime.saveAvitoGreeting(greeting);setGreeting(result.settings);notify('Приветствие Авито сохранено');}catch(error){notify(error.message,true);}finally{setGreetingBusy(false);}}}><strong>Приветствие ЭФТ в Авито</strong><p>Отправляется один раз на первое сообщение в новом чате. Старые диалоги не получают рассылку. Перед включением отключите ассистента и другие автоответы в кабинете Авито.</p><label><input type="checkbox" checked={greeting.enabled} onChange={(event)=>setGreeting({...greeting,enabled:event.target.checked})}/>Включить приветствие · ассистент Авито отключён</label><textarea aria-label="Текст приветствия Авито" value={greeting.text} maxLength={1000} rows={4} required onChange={(event)=>setGreeting({...greeting,text:event.target.value})}/><button className="button primary" disabled={greetingBusy}>{greetingBusy?'Сохраняем…':'Сохранить приветствие'}</button></form> : null}
    {settingsOpen && canConfigureAvito ? <section className="connector-panel"><form className="mail-setup" onSubmit={saveAvito}><strong>Подключить Авито</strong><p>Введите ключи приложения с доступом к Messenger API и ID профиля Авито. Секретный ключ останется на сервере CRM.</p><label>Client ID<input value={avitoClientId} onChange={(event) => setAvitoClientId(event.target.value)} autoComplete="off" required/></label><label>Client Secret<input type="password" value={avitoSecret} onChange={(event) => setAvitoSecret(event.target.value)} autoComplete="new-password" required/></label><label>ID профиля Авито<input inputMode="numeric" pattern="[0-9]+" value={avitoAccountId} onChange={(event) => setAvitoAccountId(event.target.value)} required/></label><button className="button primary" disabled={savingAvito}>{savingAvito ? 'Проверяем…' : 'Подключить Авито'}</button></form>{connectors.some((item) => item.id === 'avito' && item.status === 'active') && runtime.syncAvito ? <button type="button" className="button" onClick={syncAvito} disabled={syncingAvito}>{syncingAvito ? 'Загружаем…' : 'Загрузить диалоги Авито'}</button> : null}</section> : null}
    {settingsOpen && canConfigureMax ? <section className="connector-panel"><form className="mail-setup" onSubmit={saveMax}><strong>Подключить MAX-бота</strong><p>Токен опубликованного бота возьмите в MAX для бизнеса: «Чат-боты → ⋮ → Настройки». Он сохранится только на сервере CRM.</p><label>Токен бота<span className="mail-password-field"><input type={showMaxToken ? 'text' : 'password'} value={maxToken} onChange={(event) => setMaxToken(event.target.value)} autoComplete="off" required/><button type="button" aria-label={showMaxToken ? 'Скрыть токен' : 'Показать токен'} onClick={() => setShowMaxToken((value) => !value)}>{showMaxToken ? <EyeOff size={17}/> : <Eye size={17}/>}</button></span></label><button className="button primary" disabled={savingMax}>{savingMax ? 'Проверяем…' : 'Подключить MAX'}</button></form>{connectors.some((item) => item.id === 'max' && item.status === 'active') && runtime.checkMaxConnection ? <button className="button" type="button" onClick={checkMax} disabled={checkingMax}>{checkingMax ? 'Проверяем подписку…' : 'Проверить приём сообщений MAX'}</button> : null}</section> : null}
    {settingsOpen && canConfigureMax && runtime.saveMaxRecipients ? <section className="connector-panel max-recipient-panel"><strong>Кому сообщать о новых сообщениях MAX</strong><p>Уведомления получат выбранные участники CRM, в том числе о диалогах без привязанного клиента. Для push каждый участник включает уведомления на своём устройстве.</p><div className="max-recipient-list">{maxRecipients.users.map((user) => <label key={user.id}><input type="checkbox" checked={maxRecipients.selectedIds.includes(user.id)} onChange={(event) => setMaxRecipients((current) => ({ ...current, selectedIds: event.target.checked ? [...current.selectedIds, user.id] : current.selectedIds.filter((id) => id !== user.id) }))}/><span>{user.name}<small>@{user.username}</small></span></label>)}</div><button type="button" className="button primary" onClick={saveMaxRecipientSettings} disabled={savingMaxRecipients || !maxRecipients.users.length}>{savingMaxRecipients ? 'Сохраняем…' : 'Сохранить получателей'}</button><small>Если никого не выбрать, сообщения по привязанным объектам продолжит получать ответственный.</small></section> : null}
    {(infoOpen||maxLink) && active && !inboxSelected && runtime.createMaxLink && connectors.some((item) => item.id === 'max' && item.status === 'active') ? <div className="telegram-link"><button className="text-link" onClick={makeMaxLink}>Привязать MAX к {active.name}</button>{maxLink ? <><span>Ссылка клиенту: <a href={maxLink} target="_blank" rel="noopener noreferrer">{maxLink}</a></span><button onClick={() => navigator.clipboard.writeText(maxLink).then(() => notify('Ссылка скопирована')).catch(() => notify('Не удалось скопировать ссылку', true))}>Скопировать</button><button aria-label="Скрыть ссылку" onClick={() => setMaxLink('')}><X size={14}/></button></> : null}</div> : null}
    {aiTab && <Suspense fallback={<span role="status">Загрузка помощника…</span>}>
      <Assistant key={[activeId,destination,thread.at(-1)?.id].join('|')} initial={aiTab} context={context}
        thread={thread} client={client} channel={destination} channelName={channelName(destination)}
        files={files} message={message} insert={insertMaterials} close={()=>setAiTab('')} runtime={runtime}/>
    </Suspense>}
    {templateOpen?<section className="communication-templates"><strong>Быстрые ответы</strong><div>{templates.map((item)=><span key={item.id}>{item.title}{(runtime.mode!=='server'||runtime.saveCommunicationTemplates)?<button title={`Удалить ${item.title}`} onClick={()=>removeTemplate(item.id)}><X size={13}/></button>:null}</span>)}</div>{(runtime.mode!=='server'||runtime.saveCommunicationTemplates)?<form onSubmit={addTemplate}><input placeholder="Название" value={templateTitle} onChange={(event)=>setTemplateTitle(event.target.value)} maxLength={100} required/><input placeholder="Текст ответа" value={templateText} onChange={(event)=>setTemplateText(event.target.value)} maxLength={4000} required/><button className="button primary">Добавить</button></form>:null}</section>:null}
    {settingsOpen && duplicates.length?<details className="communication-duplicates"><summary><AlertCircle size={15}/>Возможные дубли клиентов · {duplicates.length}</summary><div>{duplicates.map(([first,second])=><span key={second.id}>{first.name} / {second.name}{runtime.mergeClients?<button onClick={()=>mergeDuplicate(first,second)}>Объединить</button>:null}</span>)}</div></details>:null}
    {fileView?<section className="communication-file-library"><header><strong>Файлы переписки</strong><span>{allFiles.length} файлов на сервере CRM</span></header>{allFiles.length?<div>{allFiles.map((file)=><a key={`${file.activityId}-${file.key}`} href={file.url} onClick={(event) => { event.preventDefault(); openDocument(file); }}><FileText size={18}/><span>{file.name}<small>{state.sites.find((site)=>site.id===file.siteId)?.name||'Объект'}</small></span><Download size={16}/></a>)}</div>:<Empty title="Файлов пока нет">Прикрепите файл к сообщению клиента.</Empty>}</section>:<div className={`communication-workspace ${cardOpen && wide ? 'with-sales-panel' : ''} ${mobileThreadOpen ? 'mobile-thread-open' : ''}`}>

      <DialogList rows={rows} activeId={activeId} channels={CHANNELS} channel={channel} folder={mailFolder}
        query={query} setQuery={setQuery} chooseChannel={value=>{setChannel(value);if(attentionFilter==='brief')setAttentionFilter('all');setMailFolder('all');setSelectedSite('');setMobileThreadOpen(false);}}
        filter={onlyUnread?'unread':attentionFilter}
        setFilter={value=>{setAttentionFilter(value==='unread'?'all':value);setOnlyUnread(value==='unread');setMailFolder('all');setSelectedSite('');if(value==='brief' || attentionFilter==='brief') setChannel('');}}
        select={row=>{if(row.group){setSelectedSite(row.id);setMobileThreadOpen(true);}else selectConversation(row.id);}}
        extraFilters={<>
          <button type="button" onClick={()=>{setAttentionFilter('overdue');setOnlyUnread(false);}}>Срок прошёл · {overdueCount}</button>
          <button type="button" onClick={()=>{setChannel('');setMailFolder('all');setAttentionFilter('all');setOnlyUnread(false);setShowEmpty(!showEmpty);}}>{showEmpty?'Скрыть пустые':'Показать без переписки'}</button>
          {[['incoming','Входящие письма'],['outgoing','Отправленные'],['ignored','Не учитывать'],['all','Все каналы']].map(([id,label])=><button type="button" key={id} onClick={()=>{setChannel(['incoming','outgoing'].includes(id)?'email':'');setMailFolder(id);setSelectedSite('');setAttentionFilter('all');setOnlyUnread(false);setQuery('');}}>{label}</button>)}
        </>}/>
      <section className="thread-column" key={activeId} {...attachmentInput.zoneProps}>
        {attachmentInput.dragging && <AttachmentDropHint recipient={client?.name || activeGroup?.sender} target={channelName(activeGroup?.channel || sendChannel)}/>}
        {active||inboxSelected?<><header className="thread-header"><button className="icon-button mobile-thread-back" type="button" aria-label="К списку диалогов" onClick={() => setMobileThreadOpen(false)}><ChevronLeft size={22} /></button><ClientAvatar client={client} className="conversation-avatar"/>
        <button type="button" className="dialog-thread-identity" aria-expanded={infoOpen} onClick={()=>setInfoOpen(!infoOpen)}>
          <strong>{client?.name} <ChevronDown size={14}/></strong>
          <span>{[current.channelLabel,inboxSelected?'Без клиента':active?.name].filter(Boolean).join(' · ')}</span>
        </button><div className="dialog-thread-header-actions">
          <button type="button" title="Библиотека ЭФТ" aria-label="Библиотека ЭФТ" className="sales-icon" onClick={()=>openLibrary('projects')}><FolderOpen size={18}/></button>
          <button type="button" title="Карточка клиента" aria-label="Карточка клиента" aria-expanded={cardOpen} className="sales-icon" onClick={()=>wide?setCollapsed(!collapsed):setDrawer(!drawer)}><PanelRight size={18}/></button>
          <details className="dialog-thread-menu"><summary aria-label="Действия с диалогом"><MoreHorizontal size={20}/></summary><div onClick={e=>{if(e.target.closest("button")) e.currentTarget.parentElement.open=false;}}><button type="button" onClick={()=>setInfoOpen(!infoOpen)}>Сведения и действия</button>{inboxSelected && onCreateLead ? <button type="button" onClick={()=>onCreateLead(activeGroup, linkMessageId)}>Создать заявку</button> : null}{inboxSelected && activeGroup?.channel === "max" && runtime.recoverMaxImages ? <button type="button" disabled={!!recoveringImage} onClick={recoverChatImages}>Восстановить фото MAX</button> : null}{inboxSelected ? <button type="button" onClick={()=>{setMailFolder(mailFolder === "ignored" ? "all" : "ignored");setChannel("");setSelectedSite("");setQuery("");}}>{mailFolder === "ignored" ? "Все диалоги" : "Не учитывать: посмотреть"}</button> : null}{lead?<button type="button" onClick={()=>onLead(lead.id)}>Открыть карточку клиента</button>:null}{active&&runtime.createTelegramLink?<button type="button" onClick={makeTelegramLink}>Привязать Telegram</button>:null}{active&&runtime.createMaxLink?<button type="button" onClick={makeMaxLink}>Привязать MAX</button>:null}{active&&!inboxSelected?<button type="button" onClick={()=>onCreate(activeId)}>Записать звонок</button>:null}</div></details></div></header>
        <section className="inbox-info" hidden={!infoOpen}>        <ClientInfoBar compact state={state} lead={lead} site={active} client={client} messages={inboxSelected ? activeGroup?.messages : undefined} source={inboxSelected ? channelName(activeGroup?.channel) : undefined}/>
        {lead && (runtime.mode === 'demo' || runtime.capabilities?.includes('*') || runtime.capabilities?.includes('clients.manage')) ? <details className="dialog-owners"><summary>Ответственные за переписку · {dialogOwners.length || 'не назначены'}</summary><div>{state.employees.filter((person) => person.active || dialogOwners.includes(person.id)).map((person) => <label key={person.id}><input type="checkbox" checked={dialogOwners.includes(person.id)} onChange={(event) => setDialogOwners((ids) => event.target.checked ? [...ids, person.id] : ids.filter((id) => id !== person.id))}/>{person.name}</label>)}<button type="button" className="button primary" disabled={savingDialogOwners} onClick={saveDialogOwners}>{savingDialogOwners ? 'Сохраняем…' : 'Сохранить ответственных'}</button></div></details> : null}
        {inboxSelected && linkMessageId && runtime.assignCommunication && mailFolder !== 'ignored' ? <div className="unassigned-link-bar"><strong>{activeGroup?.channel !== 'email' ? 'Связать диалог' : 'Связать сообщение'}</strong><AssignmentTargetSelect state={state} value={assignments[linkMessageId] || ''} onChange={(event) => setAssignments((current) => ({ ...current, [linkMessageId]: event.target.value }))}/><button className="button primary" type="button" disabled={!assignments[linkMessageId]} onClick={() => assignMessage(linkMessageId)}>Привязать</button>{onCreateLead ? <button className="button" type="button" onClick={() => onCreateLead(activeGroup, linkMessageId)}>Новая заявка</button> : null}</div> : null}
        {telegramLink&&active&&!inboxSelected?<div className="telegram-link"><span>Ссылка клиенту: <a href={telegramLink} target="_blank" rel="noopener noreferrer">{telegramLink}</a></span><button onClick={()=>navigator.clipboard.writeText(telegramLink).then(()=>notify('Ссылка скопирована')).catch(()=>notify('Не удалось скопировать ссылку',true))}>Скопировать</button><button aria-label="Скрыть ссылку" onClick={()=>setTelegramLink('')}><X size={14}/></button></div>:null}
        {!draft && !inboxSelected && !message && !files.length && mailFolder==='all' && context.item===latestIncoming && latestIncoming?.channel==='email' && !['closed','waiting'].includes(latestIncoming.workflowStatus)?<div className="communication-assistant"><button onClick={()=>setAssistantOpen((value)=>!value)}>{assistantOpen?'Скрыть помощника':'Помощник по переписке'}</button>{assistantOpen?<div><strong>Кратко</strong><p>{assistantSummary}</p><button disabled={!latestIncoming} onClick={()=>{setSendChannel('email');setSubject(latestIncoming?.subject?`Re: ${latestIncoming.subject.replace(/^Re:\s*/i,'')}`:'');setMessage(`Здравствуйте! Спасибо за сообщение${latestIncoming?.subject?` по теме «${latestIncoming.subject}»`:''}. Мы уточним информацию и вернёмся к вам с ответом.`);}}>Подготовить черновик</button><small>Черновик составлен по шаблону. Проверьте его перед отправкой.</small></div>:null}</div>:null}
        {inboxSelected && activeGroup?.channel === 'email' && runtime.batchCommunications?<div className="communication-batch"><label><input type="checkbox" checked={!!thread.length&&thread.every((item)=>selectedMessages.includes(item.id))} onChange={(event)=>setSelectedMessages(event.target.checked?thread.map((item)=>item.id):[])}/>Все в диалоге</label><span>Выбрано: {selectedMessages.length}</span>{selectedMessages.length?<><select aria-label="Клиент для выбранных писем" value={batchSite} onChange={(event)=>setBatchSite(event.target.value)}><option value="">Объект клиента</option>{state.sites.map((site)=><option key={site.id} value={site.id}>{state.clients.find((row)=>row.id===site.clientId)?.name||'Клиент'} · {site.name}</option>)}</select><button className="button" disabled={!batchSite||batchBusy} onClick={()=>runBatch('assign')}>Привязать</button><button className="button" disabled={batchBusy} onClick={()=>runBatch(mailFolder==='ignored'?'restore':'ignore')}>{mailFolder==='ignored'?'Вернуть':'Не учитывать'}</button></>:null}</div>:null}</section>
        <div className="message-thread" ref={threadRef} tabIndex={0} onWheel={(e)=>{if(e.deltaY<0)readingHistory.current=true;}} onTouchMove={()=>{readingHistory.current=true;}} onKeyDown={(e)=>{if(["Home","PageUp","ArrowUp"].includes(e.key))readingHistory.current=true;}} onLoadCapture={()=>{const el=threadRef.current;if(el&&!readingHistory.current)el.scrollTop=el.scrollHeight;}} onScroll={(e)=>{const el=e.currentTarget;nearBottom.current=el.scrollHeight-el.scrollTop-el.clientHeight<80;if(nearBottom.current)readingHistory.current=false;}}>{thread.map((item)=>{
          const caption=messageCaption(item);
          const attachments=filesOf(item).filter(file=>item.channel!=='avito' || !isPhoto(file));
          const status=STATUS[item.deliveryStatus]||STATUS.saved; const StatusIcon=status[1];
          const linked=item.attachments?.find((entry)=>entry?.kind==='crm_link');
          const linkName=linked?.entity==='order'?`Заказ ${state.orders.find((row)=>row.id===linked.id)?.number||''}`:linked?.entity==='lead'?'Заявка клиента':linked?.entity==='site'?'Клиент и объект':'';
          return <article key={item.id} data-notification-message={item.id} className={`message-bubble ${item.direction} ${focusMessageId === item.id ? 'notification-focus' : ''}`}>
            <header>{infoOpen && inboxSelected && activeGroup?.channel === 'email' && runtime.batchCommunications?<input aria-label={`Выбрать сообщение ${item.subject||item.id}`} type="checkbox" checked={selectedMessages.includes(item.id)} onChange={(event)=>setSelectedMessages((current)=>event.target.checked?[...current,item.id]:current.filter((id)=>id!==item.id))}/>:null}<small>{briefs.has(item.id)?'Заявка с Авито':channelName(item.channel)}{item.subject && item.channel!=='avito'?` · ${item.subject}`:''}</small>{item.direction==='incoming' && (!inboxSelected || runtime.replyUnassigned)?<button type="button" title="Ответить" aria-label="Ответить на сообщение" onClick={()=>{setSelectedSite(activeId);setReplyTo(item);setSendChannel(['note','call'].includes(item.channel)?'email':item.channel);if(item.channel==='email')setSubject(item.subject?`Re: ${item.subject.replace(/^Re:\s*/i,'')}`:'Ответ ЭФТ');}}><Reply size={13}/></button>:null}</header>
            {item.channel==='email' && correspondentOf(item)?<small className="message-sender">{item.direction==='outgoing'?'Кому':'От'}: {correspondentOf(item)}</small>:null}
            {briefs.has(item.id)?<BriefCard brief={briefs.get(item.id)} source={item.text}/>:caption && (caption !== 'Фото' || !filesOf(item).some(isPhoto)) ? <p>{caption}</p> : null}
            {infoOpen && item.attachments?.filter((entry) => entry?.kind === 'avito_ad' && /^https:\/\/(?:www\.)?avito\.ru\//i.test(entry.url || '')).map((entry, index) => <a key={index} className="message-link-label" href={entry.url} target="_blank" rel="noopener noreferrer">Объявление: {entry.title || 'Открыть на Авито'} <ArrowUpRight size={13}/></a>)}
            {linkName?<small className="message-link-label">Связано: {linkName}</small>:null}
            <AvitoPhotos item={item} gallery={gallery}/>
            {attachments.length?<div className="message-files">{attachments.map((file,index)=>file.mime?.startsWith('image/') && item.channel !== 'avito' ? brokenImages.includes(file.key) ? <span className="message-media-error" key={file.key}>Фото не найдено на сервере</span> : <button className="message-image" type="button" key={file.key||`${file.name}-${index}`} onClick={()=>openDocument({ ...file, siteId: item.siteId })} aria-label={`Открыть изображение: ${file.name}`}><img src={file.url} alt={file.name} loading="lazy" onError={()=>setBrokenImages((current)=>current.includes(file.key)?current:[...current,file.key])}/></button>:<a key={file.key||`${file.name}-${index}`} href={file.url||'#'} onClick={(event) => { event.preventDefault(); openDocument({ ...file, siteId: item.siteId }); }}><FileText size={14}/><span>{file.name}</span><Download size={12}/></a>)}</div>:null}
            {item.attachments?.some((entry) => entry?.kind === 'avito_media_unavailable') && !filesOf(item).length ? <div className="avito-document-card"><FileText size={28}/><div><strong>{item.text==='Фото в Авито'?'Фото не загружено':'Вложение из Авито'}</strong><p>Файл недоступен в CRM. Проверьте исходную переписку.</p><a href={`https://www.avito.ru/profile/messenger/channel/${encodeURIComponent(avitoChatOf(item))}`} target="_blank" rel="noopener noreferrer">Открыть диалог в Авито ↗</a>{runtime.uploadCommunicationAttachment ? <label className="button">{recoveringImage===item.id?'Загружаем…':'Добавить копию файла'}<input type="file" hidden disabled={!!recoveringImage} accept=".pdf,.docx,.xlsx,.zip,.txt,image/jpeg,image/png,image/webp" onChange={async(event)=>{const file=event.target.files?.[0];if(!file)return;event.target.value='';setRecoveringImage(item.id);try{await runtime.uploadCommunicationAttachment(item.id,file);notify('Копия прикреплена к этому сообщению');}catch(error){notify(error.message,true);}finally{setRecoveringImage('');}}}/></label> : null}</div></div> : null}
            {item.attachments?.some((entry)=>entry?.kind==='max_file_unavailable') ? <p className="message-media-error">Файл MAX пока недоступен. Нажмите «Загрузить файлы MAX» для повторной попытки.</p>:null}
            {item.channel==='max' && (item.attachments?.some((entry) => entry?.kind === 'max_image_unavailable') || filesOf(item).some((file)=>brokenImages.includes(file.key))) ? <div className="message-media-error">Фото из MAX пока недоступно. {runtime.recoverMaxImages ? <button type="button" className="button" disabled={recoveringImage === item.id} onClick={async () => { setRecoveringImage(item.id); try { const result = await runtime.recoverMaxImages(item.id); notify(result.recovered ? `Восстановлено фото: ${result.recovered}` : 'MAX пока не отдал фото. Попробуйте позже.', !result.recovered); } catch (error) { notify(error.message, true); } finally { setRecoveringImage(''); } }}>{recoveringImage === item.id ? 'Загружаем…' : 'Повторить загрузку фото'}</button> : null}</div> : null}
            {infoOpen && inboxSelected?<div className="mail-assignment">
              {item.ignored ? null : <details className="mail-assignment-details"><summary>Связать с CRM <ChevronDown size={14}/></summary><div><AssignmentTargetSelect state={state} label="Запись CRM для сообщения" value={assignments[item.id]||''} onChange={(event)=>setAssignments((current)=>({...current,[item.id]:event.target.value}))}/><button className="button" disabled={!assignments[item.id]} onClick={()=>assignMessage(item.id)}>Привязать</button></div></details>}
              {runtime.ignoreCommunication?<button className="button" onClick={()=>ignoreMessage(item.id,!item.ignored)}>{item.ignored?'Вернуть во входящие':'Не учитывать'}</button>:null}
            </div>:infoOpen && !inboxSelected?<details className="communication-workflow"><summary>Действия с сообщением{item.workflowStatus?` · ${WORKFLOW[item.workflowStatus]}`:''}</summary><div><select aria-label="Статус переписки" value={item.workflowStatus||''} onChange={(event)=>setWorkflow(item,event.target.value)}>{Object.entries(WORKFLOW).map(([id,label])=><option key={id} value={id}>{label}</option>)}</select><label>Напомнить<input type="date" aria-label="Дата напоминания" value={item.followUpAt||''} onChange={(event)=>setWorkflow(item,item.workflowStatus||'',event.target.value)}/></label>{onTask?<button type="button" onClick={()=>onTask(item.siteId,item)}>Создать задачу</button>:null}</div></details>:null}
            <footer><span>{item.direction==='incoming'?(senderOf(item)||client?.name||'Клиент'):(employee(item.authorId,state)?.name||'ЭФТ')}</span><span className={`delivery-status ${item.deliveryStatus==='error'?'error':''}`} title={item.deliveryError||status[0]}><StatusIcon size={12}/>{status[0]}</span><time>{dateLabel(item.createdAt)}</time></footer>
          </article>;
        })}{!thread.length?<Empty title="В этом канале сообщений нет">Напишите первое сообщение ниже.</Empty>:null}</div>
        {draft && draft.item.channel===destination && hiddenDraft!==draft.item.id && !message && !replyTo ?
          <DraftPreview draft={draft} insert={insertDraft} hide={()=>setHiddenDraft(draft.item.id)} disabled={busy}/> : null}
        {inboxSelected?<form className="message-composer unassigned-composer external-compose" onSubmit={replyToUnassigned}><div className="compose-destination">Клиент · {activeGroup?.sender} · {channelName(activeGroup?.channel)}</div>{replyTo?<div className="reply-preview"><Reply size={14}/><span><strong>Ответ на сообщение</strong>{briefs.get(replyTo.id)?.title || replyTo.text}</span><button type="button" aria-label="Сбросить ответ" onClick={()=>setReplyTo(null)}><X size={14}/></button></div>:null}{activeGroup?.channel === 'email'?<input aria-label="Тема ответа" value={subject} onChange={(event)=>setSubject(event.target.value)} placeholder="Тема письма" maxLength={500}/>:null}<DraftAttachments key={activeId} files={files} setFiles={setFiles} busy={busy}/>{draftActions}<div className="unassigned-composer-row"><VoiceInput><textarea aria-label="Ответ клиенту" value={message} onChange={(event)=>{setSelectedSite(activeId);setMessage(event.target.value);}} placeholder={activeGroup?.channel==='max'?'Ответить в MAX…':activeGroup?.channel==='avito'?'Ответить в Авито…':'Ответить по почте…'} rows={2} maxLength={activeGroup?.channel==='avito'?1000:20000} required={!files.length}/></VoiceInput><input ref={fileInput} disabled={busy} hidden type="file" multiple accept={attachmentAccept} onChange={attachmentInput.pick}/><button className="button attach-button" type="button" aria-label="Прикрепить фото или файл" title={attachmentTip} disabled={busy||mailFolder==='ignored'} onClick={()=>fileInput.current?.click()}><Paperclip size={18}/></button><button className="button primary" type="submit" disabled={busy||!linkMessageId||!runtime.replyUnassigned||mailFolder==='ignored'||(!message.trim()&&!files.length)}><Send size={17}/>{busy?'Отправляем…':'Ответить'}</button></div><small>Ответ и вложения уйдут в {activeGroup?.channel==='max'?'этот MAX-диалог':activeGroup?.channel==='avito'?'этот диалог Авито (документы — ссылкой на 30 дней)':'переписку по почте'} и сохранятся в CRM.</small></form>:<form className={`message-composer ${['note','call'].includes(sendChannel) ? 'internal-compose' : 'external-compose'}`} onSubmit={send}><div className="compose-destination">{['note','call'].includes(sendChannel) ? 'Внутренняя запись · видят сотрудники CRM' : `Сообщение клиенту · ${client?.name || 'Клиент'} · ${channelName(sendChannel)}`}</div>{replyTo?<div className="reply-preview"><Reply size={14}/><span><strong>Ответ на сообщение</strong>{briefs.get(replyTo.id)?.title || replyTo.text}</span><button type="button" onClick={()=>setReplyTo(null)}><X size={14}/></button></div>:null}{sendChannel==='email'?<input value={subject} onChange={(event)=>setSubject(event.target.value)} placeholder="Тема письма" maxLength={500}/>:null}<DraftAttachments key={activeId} files={files} setFiles={setFiles} busy={busy}/>{draftActions}<div className="composer-row"><select aria-label="Канал отправки" value={sendChannel} onChange={(event)=>{if((message.trim()||files.length)&&['note','call'].includes(sendChannel)&&!['note','call'].includes(event.target.value)&&!window.confirm('Перенести содержимое внутренней записи в сообщение клиенту?'))return; setSendChannel(event.target.value); }}><option value="email">Почта</option><option value="telegram">Telegram</option><option value="whatsapp">WhatsApp</option><option value="max">MAX</option><option value="avito">Авито</option><option value="note">Внутренняя заметка</option><option value="call">Итог звонка</option></select><VoiceInput><textarea aria-label="Новое сообщение" value={message} onChange={(event)=>{setSelectedSite(activeId);setMessage(event.target.value);}} placeholder={sendChannel==="avito"?"Ответить в Авито…":"Введите сообщение…"} rows={2} maxLength={sendChannel==='avito'?1000:20000} required={!files.length}/></VoiceInput><input ref={fileInput} disabled={busy} hidden type="file" multiple accept={attachmentAccept} onChange={attachmentInput.pick}/><button type="button" disabled={busy} className="button attach-button" aria-label="Прикрепить фото или файл" title={attachmentTip} onClick={()=>fileInput.current?.click()}><Paperclip size={18}/></button><button className="button primary" aria-label="Отправить" disabled={busy||(!message.trim()&&!files.length)}><Send size={18}/></button></div><small>{['note','call'].includes(sendChannel)?'Запись останется внутри CRM.':sendChannel==='avito'?'Авито: фото отправляется изображением, документы — ссылкой на скачивание на 30 дней. Текст до 1000 символов.':activeConnector?.status==='active'?'Канал подключён: сообщение будет отправлено адресату.':'Канал ожидает подключения: сообщение надёжно сохранится в CRM.'}</small></form>}</>:<Empty title="Выберите диалог"/>}</section>

      {cardOpen && <SalesPanel key={'panel-'+activeId} context={context} client={client} site={active} lead={lead} files={conversationFiles}
        onLead={onLead} drawer={!wide} library={openLibrary} assistant={()=>openAssistant('analysis')} close={closePanel}
        restore={draft && draft.item.id===hiddenDraft && !message && !replyTo && draft.item.channel===destination
          ? ()=>{setHiddenDraft('');setDrawer(false);} : null}/>}
      {library && current && <Suspense fallback={<span role="status">Открываем библиотеку…</span>}>
        <EftLibrary key={activeId+'|'+destination} initial={library} context={context} catalogStatus={feed.status} templates={[...templates,...extraTemplates]}
          recipient={[client?.name,channelName(destination)].filter(Boolean).join(' · ')}
          message={message} files={files} limit={destination==='avito'?1000:20000}
          close={()=>setLibrary('')} insert={insertMaterials}/>
      </Suspense>}
    </div>}
  </section>;
}
