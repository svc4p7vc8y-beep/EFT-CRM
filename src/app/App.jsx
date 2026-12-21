import { RecycleBin } from '../components/ClientLifecycle.jsx';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Bell, Search, RefreshCw, ChevronDown, Home, ClipboardList, Users, MessageSquare, MessageCircle, Factory, CheckSquare, CalendarDays, Package, HardHat, Truck, Database, X, CircleCheck, AlertCircle, Settings2, LogOut, ShieldCheck, House, FolderOpen } from 'lucide-react';
import { useWorkspace } from './useWorkspace.js';
import { applyCommand, createDemoState, employee, isOverdue, leadContext } from './model.js';
import { Dialog, VoiceInput } from '../components/UI.jsx';
import { DeletionDialog } from '../components/DeletionDialog.jsx';
import { prepareDeletion } from './deletion.js';
import { NotificationCenter } from '../components/NotificationCenter.jsx';
import { DocumentViewer } from '../components/DocumentViewer.jsx';
import { ThemeSwitcher } from '../components/ThemeSwitcher.jsx';
import { ActivityForm, ClientForm, DataTools, LeadForm, OrderForm, TaskForm } from '../components/Forms.jsx';
import { Leads } from '../features/Leads.jsx';
import { Production, TaskDetail } from '../features/Production.jsx';
import { Clients, Overview } from '../features/WorkspacePages.jsx';
import { Communications } from '../features/Communications.jsx';
import { InternalChat } from '../features/InternalChat.jsx';
import { StaffSettings, EmployeeForm, CrewForm } from '../features/StaffSettings.jsx';
import { Calendar } from '../features/Calendar.jsx';
import { Inventory } from '../features/Inventory.jsx';
import { Attendance } from '../features/Attendance.jsx';
import { ClientWorkspace } from '../features/ClientWorkspace.jsx';
import { MyTasks } from '../features/MyTasks.jsx';
import { Construction } from '../features/Construction.jsx';
import { Logistics } from '../features/Logistics.jsx';
import { SharedFiles } from '../features/SharedFiles.jsx';
import { INVENTORY_ACTIONS, RELEASE } from './operations.js';
import { crmApi, employeeFromApi } from './api.js';
import '@fontsource/golos-text/cyrillic-400.css';
import '@fontsource/golos-text/cyrillic-500.css';
import '@fontsource/golos-text/cyrillic-600.css';
import '@fontsource/golos-text/cyrillic-700.css';
import '@fontsource/golos-text/latin-400.css';
import '@fontsource/golos-text/latin-500.css';
import '@fontsource/golos-text/latin-600.css';
import '@fontsource/golos-text/latin-700.css';
import { newMessageAlerts } from './messageAlerts.js';
import './app.css';
import './message-alert.css';
import './operations.css';
import '../features/communications.css';
import './mobile.css';
import '../features/communications-dialogs.css';
import './mobile-brand.css';
import '../features/inbox.css';
import '../features/sales.css';
import '../features/assistant.css';

const navigation = [
  { id: 'overview', label: 'Обзор', icon: Home }, { id: 'leads', label: 'Заявки', icon: ClipboardList }, { id: 'clients', label: 'Клиенты и объекты', icon: Users }, { id: 'construction', label: 'Строительство', icon: House }, { id: 'communications', label: 'Общение', icon: MessageSquare }, { id: 'chat', label: 'Внутренний чат', icon: MessageCircle },
  { id: 'production', label: 'Производство', icon: Factory, separator: true }, { id: 'tasks', label: 'Мои задачи', icon: CheckSquare }, { id: 'calendar', label: 'Календарь', icon: CalendarDays }, { id: 'attendance', label: 'Табель', icon: ClipboardList },
  { id: 'supplies', label: 'Закупки и склад', icon: Package, separator: true }, { id: 'files', label: 'Файлы', icon: FolderOpen }, { id: 'crews', label: 'Бригады', icon: HardHat }, { id: 'logistics', label: 'Логистика', icon: Truck }, { id: 'settings', label: 'Настройки', icon: Settings2, separator: true },
];
const getRoute = () => { const [hash, query = ''] = window.location.hash.slice(1).split('?'); const params = new URLSearchParams(query); const focusEventId = params.get('event') || ''; const focusMessageId = params.get('message') || ''; const task = hash.match(/^task\/([A-Za-z0-9_-]{1,36})$/); if (task) return { page: 'tasks', leadId: '', siteId: '', taskId: task[1], focusEventId }; const chat = hash.match(/^chat\/([A-Za-z0-9_-]{1,36})$/); if (chat) return { page: 'chat', leadId: '', siteId: '', chatId: chat[1], focusMessageId }; const client = hash.match(/^client\/(.+)$/); if (client) return { page: 'client', leadId: decodeURIComponent(client[1]), siteId: '', focusEventId }; const construction = hash.match(/^construction\/(.+)$/); if (construction) return { page: 'construction', leadId: '', siteId: decodeURIComponent(construction[1]) }; return { page: navigation.some((v) => v.id === hash && !v.planned) ? hash : 'leads', leadId: '', siteId: '', focusMessageId }; };
const roleLabels = { owner: 'Владелец', admin: 'Администратор', finance: 'Финансы', manager: 'Менеджер', production: 'Производство', procurement: 'Закупки', foreman: 'Бригадир', employee: 'Сотрудник', viewer: 'Просмотр' };
const initials = (name = '') => name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase() || 'ЭФ';
const coreServerActions = new Set(['lead.create','lead.update','lead.check','client.update','activity.create','communication.send','communication.read','order.create','task.create','task.update','task.reschedule','task.check','construction.plan.initialize','construction.site.update','construction.stage.save','construction.stage.comment','logistics.save']);
const inventoryServerActions = INVENTORY_ACTIONS;

export function App({ runtime = { mode: 'demo' } }) {
  const { state: localState, command, storageError, replace } = useWorkspace();
  const liveSession = runtime.mode === 'server'; const sessionUser = runtime.user;
  const canSaveWorkspace = !liveSession || runtime.capabilities?.includes('*') || (runtime.capabilities?.includes('clients.manage') && runtime.capabilities?.includes('tasks.manage'));
  const canManageTasks = !liveSession || runtime.capabilities?.includes('*') || runtime.capabilities?.includes('tasks.manage');
  const canCreateTask = canManageTasks || (runtime.capabilities?.includes('tasks.self') && Boolean(sessionUser?.employeeId));
  const canSaveInventory = !liveSession || runtime.capabilities?.includes('*') || runtime.capabilities?.includes('procurement.manage');
  const canManageIntegrations = !liveSession || runtime.capabilities?.includes('*') || runtime.capabilities?.includes('integrations.manage');
  const canHandleUnassigned = canManageIntegrations || Boolean(runtime.serverData?.unassignedMaxAccess);
  const [serverOverride, setServerOverride] = useState(null);
  const [inventoryOverride, setInventoryOverride] = useState(null);
  const revisionRef = useRef(Number(runtime.serverData?.workspaceRevision || 0));
  const inventoryRevisionRef = useRef(Number(runtime.serverData?.inventoryRevision || 0));
  const saveQueue = useRef(Promise.resolve());
  const taskActionQueue = useRef(Promise.resolve());
  const inventorySaveQueue = useRef(Promise.resolve());
  const refreshInFlight = useRef(null);
  const [refreshing, setRefreshing] = useState(false);
  const mutationGeneration = useRef(0);
  const activeTaskCreates = useRef(0);
  const refreshWorkspaceRef = useRef(runtime.refreshWorkspace);
  refreshWorkspaceRef.current = runtime.refreshWorkspace;
  const initializing = useRef(false);
  const inventoryInitializing = useRef(false);
  const seenCommunications = useRef(null);
  const serverCore = serverOverride || runtime.serverData || {};
  const serverInventory = inventoryOverride || runtime.serverData || {};
  const localInventory = useMemo(() => localState.materials?.length ? localState : createDemoState(), [localState]);
  const inventorySource = serverInventory.inventoryInitialized === false ? localInventory : serverInventory;
  const state = liveSession ? { ...localState, clients: serverCore.clients || [], sites: serverCore.sites || [], leads: serverCore.leads || [], orders: serverCore.orders || [], tasks: serverCore.tasks || [], activities: serverCore.activities || [], attachments: serverCore.attachments || [], constructionStages: serverCore.constructionStages || [], logistics: serverCore.logistics || [], employees: (runtime.serverData?.employees || []).map(employeeFromApi), crews: runtime.serverData?.crews || [], attendance: runtime.serverData?.attendance || [], materials: inventorySource.materials || [], suppliers: inventorySource.suppliers || [], supplyNeeds: inventorySource.supplyNeeds || [], purchases: inventorySource.purchases || [], stockDocuments: inventorySource.stockDocuments || [], tools: inventorySource.tools || [], toolEvents: inventorySource.toolEvents || [] } : localState;
  const personnelState = state;
  const initialRoute = getRoute();
  const themeKey = `eft-crm-theme:${sessionUser?.username || 'local'}`;
  const [page, setPage] = useState(initialRoute.page); const [search, setSearch] = useState(''); const [selectedLead, setSelectedLead] = useState(initialRoute.leadId); const [selectedSite, setSelectedSite] = useState(initialRoute.siteId); const [chatThreadId, setChatThreadId] = useState(initialRoute.chatId || ''); const [chatContext, setChatContext] = useState(null); const [modal, setModal] = useState(initialRoute.taskId ? { type: 'task', id: initialRoute.taskId } : null); const [toast, setToast] = useState(null); const [sidebar, setSidebar] = useState(false); const [mobileSearch, setMobileSearch] = useState(false); const [now,setNow]=useState(()=>new Date());
  const [focusEventId, setFocusEventId] = useState(initialRoute.focusEventId || '');
  const [focusMessageId, setFocusMessageId] = useState(initialRoute.focusMessageId || '');
  const swipeStart = useRef(null);
  const lastNotification = useRef({ user: null, id: null });
  const [alerts, setAlerts] = useState([]);
  const alert = alerts[0];
  const dismissAlert = () => setAlerts(queue => queue.slice(1));
  useEffect(() => {
    if (!alert || toast) return undefined;
    const timeout = window.setTimeout(dismissAlert, 7000);
    return () => window.clearTimeout(timeout);
  }, [alert, toast]);
  const [notificationUnread, setNotificationUnread] = useState(0);
  const [deletionUnlockedUntil, setDeletionUnlockedUntil] = useState(0);
  const [leadUnread, setLeadUnread] = useState(0);
  const [theme, setTheme] = useState(() => { const saved = localStorage.getItem(themeKey); return ['light', 'dark', 'brand'].includes(saved) ? saved : 'brand'; });
  const selected = state.leads.find((l) => l.id === selectedLead);
  const late = state.leads.filter((l) => l.status !== 'lost' && isOverdue(l.dueAt)); const blocked = state.tasks.filter((t) => t.status === 'blocked'); const openTaskCount = state.tasks.filter((task) => task.status !== 'done').length;
  async function refreshData(silent = false) {
    if (!liveSession || !refreshWorkspaceRef.current) {
      if (!silent) setToast({ text: 'В демо-режиме данные хранятся на этом устройстве', error: false });
      return;
    }
    if (activeTaskCreates.current) {
      if (!silent) setToast({ text: 'Сначала дождитесь сохранения задачи', error: false });
      return;
    }
    if (refreshInFlight.current) return refreshInFlight.current;
    const pending = (async () => {
      await Promise.all([saveQueue.current, inventorySaveQueue.current]);
      const generation = mutationGeneration.current;
      const fresh = await refreshWorkspaceRef.current();
      if (!fresh || generation !== mutationGeneration.current || activeTaskCreates.current) return false;
      if (Number(fresh.workspaceRevision || 0) >= revisionRef.current) { revisionRef.current = Number(fresh.workspaceRevision || 0); setServerOverride(fresh); }
      if (Number(fresh.inventoryRevision || 0) >= inventoryRevisionRef.current) { inventoryRevisionRef.current = Number(fresh.inventoryRevision || 0); setInventoryOverride(fresh); }
      return true;
    })();
    refreshInFlight.current = pending;
    setRefreshing(true);
    try {
      const updated = await pending;
      if (!silent) setToast({ text: updated ? 'Данные обновлены с сервера' : 'Данные изменились во время обновления. Повторите попытку.', error: !updated });
      return updated;
    } catch (error) {
      if (!silent) setToast({ text: error.message || 'Не удалось обновить данные', error: true });
      return false;
    } finally {
      refreshInFlight.current = null;
      setRefreshing(false);
    }
  }
  useEffect(() => { const change = () => { const route = getRoute(); setPage(route.page); setSelectedLead(route.leadId); setSelectedSite(route.siteId); setChatThreadId(route.chatId || ''); setFocusEventId(route.focusEventId || ''); setFocusMessageId(route.focusMessageId || ''); if (route.page !== 'chat') setChatContext(null); if (route.taskId) setModal({ type: 'task', id: route.taskId }); setSearch(''); setSidebar(false); setMobileSearch(false); }; window.addEventListener('hashchange', change); return () => window.removeEventListener('hashchange', change); }, []);
  useEffect(() => {
    const user = liveSession ? sessionUser?.id : null;
    if (lastNotification.current.user !== user) {
      lastNotification.current = { user, id: null };
      setAlerts([]);
    }
    if (!liveSession || !runtime.notifications) return undefined;
    let active = true;
    let loading = false;
    const refresh = () => {
      if (loading || document.visibilityState === 'hidden') return;
      loading = true;
      runtime.notifications().then((result) => {
        if (!active) return;
        setNotificationUnread(Number(result.unread || 0));
        setLeadUnread(Number(result.leadUnread || 0));
        const items = result.items || [];
        const { latest, messages } = newMessageAlerts(lastNotification.current.id, items);
        lastNotification.current.id = latest;
        setAlerts(queue => [...queue.filter(old => items.some(item => item.id === old.id && item.popup && !item.read)), ...messages]);
      }).catch(() => {}).finally(() => { loading = false; });
    };
    refresh(); const timer = window.setInterval(refresh, 15000);
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    return () => { active = false; window.clearInterval(timer); window.removeEventListener('focus', refresh); document.removeEventListener('visibilitychange', refresh); };
  }, [liveSession, sessionUser?.id, runtime.notifications]);
  useEffect(() => {
    if (!liveSession || page !== 'client' || !selectedLead || !leadUnread || !runtime.readLeadNotifications) return undefined;
    let active = true;
    runtime.readLeadNotifications(selectedLead).then((result) => { if (active) { setNotificationUnread(Number(result.unread || 0)); setLeadUnread(Number(result.leadUnread || 0)); } }).catch(() => {});
    return () => { active = false; };
  }, [liveSession, page, selectedLead, leadUnread, runtime.readLeadNotifications]);
  useEffect(() => {
    if (!liveSession) return undefined;
    const refresh = () => { if (document.visibilityState !== 'hidden') refreshData(true); };
    const timer = window.setInterval(refresh, page === 'communications' ? 15000 : 60000);
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    return () => { window.clearInterval(timer); window.removeEventListener('focus', refresh); document.removeEventListener('visibilitychange', refresh); };
  }, [liveSession, page]);
  useEffect(() => { if (!sidebar) return; const close = (event) => { if (event.key === 'Escape') setSidebar(false); }; window.addEventListener('keydown', close); return () => window.removeEventListener('keydown', close); }, [sidebar]);
  useEffect(() => { window.scrollTo({ top: 0, behavior: 'instant' }); }, [page, selectedLead]);
  useEffect(() => { if (!toast) return; const id = setTimeout(() => setToast(null), 4500); return () => clearTimeout(id); }, [toast]);
  useEffect(() => { const id=setInterval(()=>setNow(new Date()),1000); return ()=>clearInterval(id); }, []);
  useEffect(() => {
    const incoming = state.activities.filter((item) => item.direction === 'incoming' && !item.ignored);
    if (seenCommunications.current === null) { seenCommunications.current = new Set(incoming.map((item) => item.id)); return; }
    const fresh = incoming.filter((item) => !seenCommunications.current.has(item.id));
    incoming.forEach((item) => seenCommunications.current.add(item.id));
    if (!liveSession && fresh.length && localStorage.getItem('eft-crm-browser-alerts') === 'on' && 'Notification' in window && Notification.permission === 'granted') {
      for (const item of fresh.slice(0, 3)) new Notification('Новое сообщение в ЭФТ CRM', { body: `${item.subject || item.channel}: ${item.text.slice(0, 120)}` });
    }
  }, [state.activities, liveSession]);
  useEffect(() => { document.documentElement.dataset.theme = theme; localStorage.setItem(themeKey, theme); const color = theme === 'dark' ? '#101820' : theme === 'brand' ? '#282b27' : '#142b3b'; document.querySelector('meta[name="theme-color"]')?.setAttribute('content', color); }, [theme, themeKey]);
  useEffect(() => { revisionRef.current = Math.max(revisionRef.current, Number(runtime.serverData?.workspaceRevision || 0)); }, [runtime.serverData?.workspaceRevision]);
  useEffect(() => { inventoryRevisionRef.current = Math.max(inventoryRevisionRef.current, Number(runtime.serverData?.inventoryRevision || 0)); }, [runtime.serverData?.inventoryRevision]);
  useEffect(() => {
    if (!liveSession || !canSaveWorkspace || runtime.serverData?.workspaceInitialized !== false || initializing.current || !runtime.saveWorkspace) return;
    initializing.current = true;
    const initial = { ...localState, employees: localState.employees || [] };
    runtime.saveWorkspace(initial, Number(runtime.serverData?.workspaceRevision || 0), true).then((saved) => {
      revisionRef.current = saved.workspaceRevision; setServerOverride(saved); setToast({ text: 'Данные этого устройства перенесены на сервер', error: false });
    }).catch((error) => setToast({ text: error.message, error: true }));
  }, [canSaveWorkspace, liveSession, localState, runtime]);
  useEffect(() => {
    if (!liveSession || !canSaveInventory || runtime.serverData?.inventoryInitialized !== false || inventoryInitializing.current || !runtime.saveInventory) return;
    inventoryInitializing.current = true;
    const initial = {
      materials: localInventory.materials || [], suppliers: localInventory.suppliers || [], supplyNeeds: localInventory.supplyNeeds || [],
      purchases: localInventory.purchases || [], stockDocuments: localInventory.stockDocuments || [], tools: localInventory.tools || [], toolEvents: localInventory.toolEvents || [],
    };
    runtime.saveInventory(initial, Number(runtime.serverData?.inventoryRevision || 0)).then((saved) => {
      inventoryRevisionRef.current = saved.inventoryRevision; setInventoryOverride(saved); setToast({ text: 'Прайс, закупки и склад перенесены на сервер', error: false });
    }).catch((error) => { inventoryInitializing.current = false; setToast({ text: error.message, error: true }); });
  }, [canSaveInventory, liveSession, localInventory, runtime]);
  function navigate(id) { const item = navigation.find((v) => v.id === id); if (item?.planned) { setModal({ type: 'planned', id }); return; } setPage(id); setSearch(''); setSidebar(false); setMobileSearch(false); if (id !== 'chat') setChatContext(null); else { setChatContext(null); setChatThreadId(''); } window.location.hash = id; }
  const mobileTabs = ['chat', 'tasks', 'leads', 'communications'];
  function beginTabSwipe(event, onTabs = false) {
    if (window.innerWidth > 900 || modal || (!onTabs && event.target.closest('input,textarea,select,button,a,[contenteditable="true"],.segmented,.table-wrap,.task-board,.task-week,.task-month,.chat-message-list,.chat-thread-items,.communication-workspace'))) { swipeStart.current = null; return; }
    swipeStart.current = { x: event.touches[0].clientX, y: event.touches[0].clientY };
  }
  function endTabSwipe(event) {
    const start = swipeStart.current; swipeStart.current = null;
    if (!start || window.innerWidth > 900 || modal) return;
    const dx = event.changedTouches[0].clientX - start.x; const dy = event.changedTouches[0].clientY - start.y;
    if (Math.abs(dx) < 75 || Math.abs(dx) < Math.abs(dy) * 1.5) return;
    const index = mobileTabs.indexOf(page === 'client' ? 'leads' : page);
    const next = mobileTabs[index + (dx < 0 ? 1 : -1)];
    if (next) { event.preventDefault(); navigate(next); }
  }
  function openContextChat(type, id) {
    const task = type === 'task' ? state.tasks.find((item) => item.id === id) : null;
    const lead = type === 'lead' ? state.leads.find((item) => item.id === id) : null;
    const employeeIds = task?.assigneeIds || lead?.ownerIds || [task?.assigneeId || lead?.ownerId].filter(Boolean);
    const title = task?.title || (lead ? leadContext(state, lead).client.name : '');
    setModal(null); setPage('chat'); setChatThreadId(''); setChatContext({ type, id, title, suggestedEmployeeIds: employeeIds });
    setSidebar(false); window.location.hash = 'chat';
  }
  function mutate(action, payload, message = 'Сохранено', awaitSave = false) {
    if (!liveSession) { const next = command(action, payload); if (action !== 'communication.read') setToast({ text: message, error: false }); return next; }
    if (coreServerActions.has(action) && !canSaveWorkspace) throw new Error('Для этого действия недостаточно прав. Обратитесь к администратору CRM.');
    if (inventoryServerActions.has(action) && !canSaveInventory) throw new Error('Для изменения закупок и склада нужны права снабжения.');
    const next = applyCommand(state, action, payload);
    if (coreServerActions.has(action) || inventoryServerActions.has(action)) mutationGeneration.current++;
    if (!coreServerActions.has(action) && !inventoryServerActions.has(action)) replace(next);
    if (!inventoryServerActions.has(action) && action !== 'communication.read') setToast({ text: message, error: false });
    if (coreServerActions.has(action) && runtime.saveWorkspace) {
      const snapshot = { clients: next.clients, sites: next.sites, leads: next.leads, orders: next.orders, tasks: next.tasks, activities: next.activities, constructionStages: next.constructionStages, logistics: next.logistics };
      setServerOverride(snapshot);
      const persistence = saveQueue.current.then(() => runtime.saveWorkspace(snapshot, revisionRef.current, false)).then((saved) => {
        revisionRef.current = saved.workspaceRevision; setServerOverride(saved);
        return saved;
      }).catch(async (error) => {
        setToast({ text: error.message, error: true });
        try { const fresh = await runtime.refreshWorkspace?.(); if (fresh) { revisionRef.current = fresh.workspaceRevision; setServerOverride(fresh); } } catch { /* The original error is more useful. */ }
        if (awaitSave) throw error;
      });
      saveQueue.current = persistence.catch(() => undefined);
      if (awaitSave) return persistence.then(() => next);
    }
    if (inventoryServerActions.has(action) && runtime.saveInventory) {
      const snapshot = { materials: next.materials, suppliers: next.suppliers, supplyNeeds: next.supplyNeeds, purchases: next.purchases, stockDocuments: next.stockDocuments, tools: next.tools, toolEvents: next.toolEvents };
      setInventoryOverride({ ...snapshot, inventoryInitialized: true, inventoryRevision: inventoryRevisionRef.current });
      const persistence = inventorySaveQueue.current.then(() => runtime.saveInventory(snapshot, inventoryRevisionRef.current)).then((saved) => {
        inventoryRevisionRef.current = saved.inventoryRevision; setInventoryOverride(saved);
        setToast({ text: message, error: false }); return saved;
      }).catch(async (error) => {
        setToast({ text: `Не сохранено: ${error.message}`, error: true });
        try { const fresh = await runtime.refreshWorkspace?.(); if (fresh) { inventoryRevisionRef.current = fresh.inventoryRevision; setInventoryOverride(fresh); } } catch { /* The original error is more useful. */ }
        throw error;
      });
      inventorySaveQueue.current = persistence.catch(() => undefined);
      return persistence.then(() => next);
    }
    return next;
  }
  function safeMutate(action, payload, message) { try { mutate(action, payload, message); return true; } catch (e) { setToast({ text: e.message, error: true }); return false; } }
  async function createTask(payload) {
    if (!liveSession) return mutate('task.create', payload, 'Задача создана');
    if (!canCreateTask) throw new Error('У вашего аккаунта нет права создавать задачи.');
    const prepared = { ...payload, assigneeIds: canManageTasks ? (payload.assigneeIds || (payload.assigneeId ? [payload.assigneeId] : [])) : [sessionUser.employeeId] };
    const next = applyCommand(state, 'task.create', prepared);
    mutationGeneration.current++; activeTaskCreates.current++;
    try {
      await saveQueue.current;
      const result = await runtime.createTask(prepared);
      revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current);
      setServerOverride(result.workspace);
      setToast({ text: 'Задача сохранена на сервере', error: false });
      return { ...next, createdTaskId: result.taskId, tasks: result.workspace.tasks };
    } finally { activeTaskCreates.current--; }
  }
  function openLead(id) { if (!id) return; setSelectedLead(id); setPage('client'); setSearch(''); setSidebar(false); window.location.hash = `client/${encodeURIComponent(id)}`; }
  function openSite(id) { setSelectedSite(id); setPage('construction'); setSearch(''); setSidebar(false); window.location.hash = id ? `construction/${encodeURIComponent(id)}` : 'construction'; }
  async function setClientHidden(id,hidden) {try{const r=await runtime.setClientHidden(id,hidden);revisionRef.current=r.workspace.workspaceRevision;setServerOverride(r.workspace);setToast({text:hidden?'Клиент скрыт. Новое сообщение вернёт его в список.':'Клиент снова виден',error:false});}catch(e){setToast({text:e.message,error:true});}}
  async function restoreTrash(id) {const r=await runtime.restoreTrash(id);if(r.workspace){revisionRef.current=r.workspace.workspaceRevision;setServerOverride(r.workspace);}if(r.inventory){inventoryRevisionRef.current=r.inventory.inventoryRevision;setInventoryOverride(r.inventory);}setToast({text:'Записи восстановлены',error:false});}
  async function requestDeletion(type,id,label) { try { const prepared=prepareDeletion(state,type,id); const access=await runtime.deletionAccess?.(); setDeletionUnlockedUntil(Number(access?.unlockedUntil||0)); setModal({type:'delete',target:{type,id,label},counts:prepared.counts}); } catch(error) { setToast({text:error.message,error:true}); } }
  async function confirmDeletion(password) {
    const target=modal?.target; if(!target) return;
    const prepared=prepareDeletion(state,target.type,target.id);
    try { if(prepared.domain==='inventory') {
      await inventorySaveQueue.current;
      const saved=await runtime.saveInventory(prepared.snapshot,inventoryRevisionRef.current,password);
      inventoryRevisionRef.current=saved.inventoryRevision; setInventoryOverride(saved);
    } else {
      await saveQueue.current;
      const saved=await runtime.saveWorkspace(prepared.snapshot,revisionRef.current,false,password);
      revisionRef.current=saved.workspaceRevision; setServerOverride(saved);
    }
    } catch (error) { if (!password) setDeletionUnlockedUntil(0); throw error; }
    if (password) setDeletionUnlockedUntil(Math.floor(Date.now()/1000)+1800);
    mutationGeneration.current++; setModal(null); setToast({text:'Запись перемещена в корзину',error:false});
    if(target.type==='leads'&&selectedLead===target.id) navigate('leads');
    if(target.type==='sites'&&selectedSite===target.id) navigate('clients');
  }
  async function uploadConstructionPhoto(stageId, file) {
    try {
      if (!liveSession || !runtime.uploadConstructionPhoto) throw new Error('Загрузка фотографий доступна в серверной версии CRM.');
      const fresh = await runtime.uploadConstructionPhoto(stageId, file); revisionRef.current = Number(fresh.workspaceRevision || revisionRef.current); setServerOverride(fresh); setToast({ text: 'Фотография этапа загружена', error: false });
    } catch (error) { setToast({ text: error.message, error: true }); throw error; }
  }
  async function sendCommunication(payload) {
    if (!liveSession || !runtime.sendCommunication) return null;
    const result = await runtime.sendCommunication(payload);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function syncMail() {
    const result = await runtime.syncMail();
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function syncAvito() {
    const result = await runtime.syncAvito();
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function assignCommunication(messageId, targetType, targetId) {
    const result = await runtime.assignCommunication(messageId, targetType, targetId);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function replyUnassigned(messageId, text, subject, files) {
    const result = await runtime.replyUnassigned(messageId, text, subject, files);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function ignoreCommunication(messageId, ignored) {
    const result = await runtime.ignoreCommunication(messageId, ignored);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function uploadCommunicationAttachment(messageId,file) {
    const result=await runtime.uploadCommunicationAttachment(messageId,file);
    if(result.workspace) {revisionRef.current=Number(result.workspace.workspaceRevision||revisionRef.current);setServerOverride(result.workspace);}
    return result;
  }
  async function syncMaxFiles() {const result=await runtime.syncMaxFiles();if(result.workspace){revisionRef.current=result.workspace.workspaceRevision;setServerOverride(result.workspace);}return result;}
  async function recoverMaxImages(messageId) {
    const result = await runtime.recoverMaxImages(messageId);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function batchCommunications(messageIds, operation, siteId) {
    const result = await runtime.batchCommunications(messageIds, operation, siteId);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function updateCommunicationWorkflow(messageId, status, followUpAt) {
    const result = await runtime.updateCommunicationWorkflow(messageId, status, followUpAt);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  async function mergeClients(targetId, sourceId, deletionPassword) {
    const result = await runtime.mergeClients(targetId, sourceId, deletionPassword);
    if (result.workspace) { revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current); setServerOverride(result.workspace); }
    return result;
  }
  function moveTask(id, status) { if (status === 'done') setModal({ type: 'task', id }); else if (status === 'blocked') setModal({ type: 'task-edit', id, status }); else safeMutate('task.update', { id, status, authorId: sessionUser?.employeeId || 'manager-1' }, 'Статус задания обновлён'); }
  function runTaskAction(request) {
    const operation = taskActionQueue.current.then(async () => {
      await saveQueue.current;
      const result = await request();
      mutationGeneration.current++;
      revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current);
      setServerOverride(result.workspace);
      return result;
    });
    taskActionQueue.current = operation.catch(() => undefined);
    return operation;
  }
  async function answerTask(id, answer) {
    if (liveSession) {
      const result = await runtime.answerTask(id, answer);
      revisionRef.current = Number(result.workspace.workspaceRevision || revisionRef.current);
      setServerOverride(result.workspace);
    } else mutate('task.answer', { id, answer }, 'Ответ сохранён');
    setToast({ text: 'Ответ отправлен автору вопроса', error: false });
  }
  async function commentTask(id, text) {
    const task = state.tasks.find((item) => item.id === id);
    if (!task) throw new Error('Задача не найдена');
    if (liveSession) {
      await runTaskAction(() => runtime.commentTask(id, text));
    } else mutate('activity.create', { siteId: task.siteId || state.orders.find((item) => item.id === task.orderId)?.siteId || '', taskId: id, type: 'note', text, authorId: sessionUser?.employeeId || 'manager-1' }, 'Комментарий добавлен');
    setToast({ text: 'Комментарий добавлен', error: false });
  }
  async function completeTask(id, text) {
    if (liveSession) {
      await runTaskAction(() => runtime.completeTask(id, text));
    } else mutate('task.complete', { id, text, authorId: sessionUser?.employeeId || 'manager-1' }, 'Задача завершена');
    setToast({ text: 'Результат сохранён, задача завершена', error: false });
  }
  async function checkTask(payload) {
    if (liveSession) {
      await runTaskAction(() => runtime.checkTask(payload.id, payload.checkId || '', payload.title || ''));
    } else mutate('task.check', { ...payload, authorId: sessionUser?.employeeId || 'manager-1' }, 'Чек-лист обновлён');
    return true;
  }
  const closeModal = () => setModal(null);
  const modalLead = state.leads.find((l) => l.id === modal?.id); const modalTask = state.tasks.find((t) => t.id === modal?.id);
  let dialog = null;
  if (modal?.type === 'lead-new' || (modal?.type === 'lead-edit' && modalLead)) {
    const fromMessage = modal.type === 'lead-new' && Boolean(modal.sourceMessageId);
    const defaults = fromMessage ? { name: modal.sourceChannel === 'email' ? 'Новый клиент' : modal.sourceName, email: modal.sourceChannel === 'email' ? modal.sourceName : '', siteName: 'Запрос с сайта', source: modal.sourceChannel === 'max' ? 'MAX · сайт' : 'Почта · сайт', nextAction: 'Ответить на обращение', notes: modal.sourceText?.slice(0, 5000) || '' } : {};
    dialog = <Dialog key={`${modal.type}-${modal.id || modal.sourceMessageId || ''}`} title={modal.type === 'lead-new' ? 'Новая заявка' : 'Изменить заявку'} onClose={closeModal} wide><LeadForm state={state} lead={modalLead} site={state.sites.find((site) => site.id === modalLead?.siteId)} defaults={defaults} onClose={closeModal} onSubmit={async (p, files = []) => {
      const next = mutate(modal.type === 'lead-new' ? 'lead.create' : 'lead.update', { ...p, id: modal?.id }, modal.type === 'lead-new' ? 'Заявка создана' : 'Заявка обновлена');
      if (modal.type === 'lead-new') {
        const leadId = next.leads[0].id;
        const siteId = next.leads[0].siteId;
        if ((fromMessage || files.length) && liveSession) {
          await saveQueue.current;
          const fresh = await runtime.refreshWorkspace?.();
          if (!fresh?.leads?.some((item) => item.id === leadId)) throw new Error('Заявка не сохранилась на сервере. Проверьте подключение и повторите.');
        }
        if (fromMessage && liveSession) {
          try { await assignCommunication(modal.sourceMessageId, 'lead', leadId); }
          catch (error) { setToast({ text: `Заявка создана, но диалог не связан: ${error.message}`, error: true }); }
        }
        if (files.length) {
          let uploaded = 0;
          try {
            for (const file of files) {
              if (liveSession) await crmApi.filesUpload(file, siteId);
              else {
                if (file.size > 800000) throw new Error(`${file.name}: максимальный размер в демоверсии 800 КБ`);
                const dataUrl = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = () => reject(new Error(`Не удалось прочитать ${file.name}`)); reader.readAsDataURL(file); });
                mutate('attachment.add', { siteId, name: file.name, type: file.type, size: file.size, dataUrl });
              }
              uploaded++;
            }
            setToast({ text: `Заявка и вложения сохранены: ${uploaded}`, error: false });
          } catch (error) { setToast({ text: `Заявка создана. Загружено файлов: ${uploaded} из ${files.length}. ${error.message}`, error: true }); }
        }
        openLead(leadId);
      }
      closeModal();
    }} /></Dialog>;
  }
  if (modal?.type === 'client-edit' && modalLead) { const { client, site } = leadContext(state, modalLead); dialog = <Dialog title="Контакты и объект" onClose={closeModal}><ClientForm client={client} site={site} onClose={closeModal} onSubmit={(p) => { mutate('client.update', { ...p, id: client.id, siteId: site.id }); closeModal(); }} /></Dialog>; }
  if (modal?.type === 'activity') dialog = <Dialog title="Записать общение" onClose={closeModal}><ActivityForm state={state} siteId={modal.siteId} onClose={closeModal} onSubmit={(p) => { mutate('activity.create', p, 'Запись добавлена в историю'); closeModal(); }} /></Dialog>;
  if (modal?.type === 'order' && modalLead) dialog = <Dialog title="Передать заказ в производство" onClose={closeModal}><OrderForm state={state} onClose={closeModal} onSubmit={(p) => { mutate('order.create', { ...p, leadId: modal.id }, 'Созданы заказ и первое задание цеху'); closeModal(); }} /></Dialog>;
  if (modal?.type === 'task-new' || (modal?.type === 'task-edit' && modalTask)) dialog = <Dialog key={`${modal.type}-${modal.id}`} title={modal.type === 'task-new' ? 'Новое задание' : 'Изменить задание'} onClose={closeModal}><TaskForm state={state} task={modalTask ? { ...modalTask, status: modal.status || modalTask.status } : null} defaults={canManageTasks ? modal : { ...modal, assigneeId: sessionUser?.employeeId }} ownTaskOnly={!canManageTasks} onClose={closeModal} onSubmit={async (p) => { const data = { ...p, id: modal.id, questionRequesterName: sessionUser?.displayName || 'Автор вопроса', createdByName: sessionUser?.displayName || 'Автор не указан', authorId: sessionUser?.employeeId || 'manager-1' }; if (modal.type === 'task-new') { const next = await createTask(data); setModal({ type: 'task', id: next.createdTaskId || next.tasks[0]?.id }); } else { mutate('task.update', data, 'Задание сохранено'); setModal({ type: 'task', id: modal.id }); } }} /></Dialog>;
  if (modal?.type === 'task' && modalTask) dialog = <Dialog title={modalTask.title} onClose={closeModal} wide><TaskDetail state={state} task={modalTask} focusEventId={focusEventId} onEdit={canSaveWorkspace ? () => setModal({ type: 'task-edit', id: modalTask.id }) : null} onCheck={(!liveSession || canManageTasks || modalTask.assigneeIds?.includes(sessionUser?.employeeId)) ? checkTask : null} onMove={canSaveWorkspace ? moveTask : null} onComment={(!liveSession || canManageTasks || modalTask.assigneeIds?.includes(sessionUser?.employeeId)) ? (text) => commentTask(modalTask.id, text) : null} onComplete={(!liveSession || canManageTasks || modalTask.assigneeIds?.includes(sessionUser?.employeeId)) ? (text) => completeTask(modalTask.id, text) : null} onAnswer={(!liveSession || canSaveWorkspace || modalTask.assigneeIds?.includes(sessionUser?.employeeId)) ? (answer) => answerTask(modalTask.id, answer) : null} />{canSaveWorkspace&&liveSession?<footer className="dialog-actions"><button className="button deletion-link" onClick={()=>requestDeletion('tasks',modalTask.id,modalTask.title)}>Удалить задачу</button></footer>:null}</Dialog>;
  if (modal?.type === 'data') dialog = <Dialog title="Данные на этом устройстве" onClose={closeModal}><DataTools state={state} replace={replace} onClose={closeModal} /></Dialog>;
  if (modal?.type === 'profile') dialog = <Dialog title="Рабочий аккаунт" onClose={closeModal}><div className="form-content account-summary"><span className="profile-avatar">{initials(sessionUser?.displayName)}</span><div><strong>{sessionUser?.displayName}</strong><span>{roleLabels[sessionUser?.role] || sessionUser?.role}</span><small>Логин: {sessionUser?.username}</small></div><p><ShieldCheck size={17} />Сессия защищена. Права доступа назначаются администратором CRM.</p></div><footer className="dialog-actions"><button className="button" onClick={closeModal}>Закрыть</button><button className="button logout-button" onClick={runtime.onLogout}><LogOut size={16} />Выйти</button></footer></Dialog>;
  if (modal?.type === 'employee-form') dialog = <Dialog key={`employee-${modal.id || 'new'}`} title={modal.id ? 'Редактировать сотрудника' : 'Новый сотрудник'} onClose={closeModal}><EmployeeForm person={personnelState.employees.find((p) => p.id === modal.id)} serverMode={liveSession} onClose={closeModal} onSubmit={async (p) => { if (liveSession) await runtime.saveEmployee({ ...p, id: modal.id }); else mutate('employee.save', { ...p, id: modal.id }, 'Сотрудник сохранён'); setToast({ text: 'Сотрудник сохранён', error: false }); closeModal(); }} /></Dialog>;
  if (modal?.type === 'crew-form') dialog = <Dialog key={`crew-${modal.id || 'new'}`} title={modal.id ? 'Редактировать бригаду' : 'Новая бригада'} onClose={closeModal}><CrewForm state={personnelState} crew={personnelState.crews.find((c) => c.id === modal.id)} onClose={closeModal} onSubmit={async (p) => { if (liveSession) await runtime.saveCrew({ ...p, id: modal.id }); else mutate('crew.save', { ...p, id: modal.id }, 'Бригада сохранена'); setToast({ text: 'Бригада сохранена', error: false }); closeModal(); }} /></Dialog>;
  if (modal?.type === 'notifications') dialog = <Dialog title="Уведомления" onClose={closeModal} wide>{liveSession ? <NotificationCenter runtime={runtime} late={late} blocked={blocked} onLead={(id) => { openLead(id); closeModal(); }} onTask={(id) => setModal({ type: 'task', id })} onOpen={(target) => { closeModal(); if (!target?.startsWith('#')) return; window.location.hash = target; const route = getRoute(); setPage(route.page); setSelectedLead(route.leadId); setChatThreadId(route.chatId || ''); setFocusEventId(route.focusEventId || ''); setFocusMessageId(route.focusMessageId || ''); if (route.taskId) setModal({ type: 'task', id: route.taskId }); }} onCount={(total, leads) => { setNotificationUnread(Number(total || 0)); setLeadUnread(Number(leads || 0)); }} /> : <div className="form-content">{!late.length && !blocked.length ? <p>Просроченных контактов и блокировок нет.</p> : null}{late.map((l) => <button className="action-row" key={l.id} onClick={() => { openLead(l.id); closeModal(); }}><CalendarDays size={18} /><div><strong>{leadContext(state, l).client.name}</strong><span>{l.nextAction}</span></div></button>)}{blocked.map((t) => <button className="action-row" key={t.id} onClick={() => setModal({ type: 'task', id: t.id })}><AlertCircle size={18} /><div><strong>{t.title}</strong><span>{t.blockReason}</span></div></button>)}</div>}</Dialog>;
  if (modal?.type === 'planned') dialog = <Dialog title={navigation.find((n) => n.id === modal.id)?.label} onClose={closeModal}><div className="form-content"><p className="data-explanation">Этот раздел входит в следующие этапы разработки.</p><p>{modal.id === 'supplies' ? 'Потребности по объектам, заказы поставщикам, приёмка, резервы, выдача материалов и учёт инструмента.' : modal.id === 'crews' ? 'Состав бригад, специализации, назначение на строительные этапы и проверка занятости.' : 'Комплектация, рейсы, окна доставки и подтверждение приёмки на объекте.'}</p><p className="muted small">Сейчас доступны заявки, клиенты, история общения, цех, задачи и календарь.</p></div><footer className="dialog-actions"><button className="button primary" onClick={closeModal}>Понятно</button></footer></Dialog>;
  if (modal?.type === 'trash') dialog=<RecycleBin runtime={runtime} onClose={closeModal} onRestore={restoreTrash}/>;
  if (modal?.type === 'delete') dialog = <DeletionDialog target={modal.target} counts={modal.counts} unlocked={deletionUnlockedUntil > Math.floor(Date.now()/1000)} onClose={closeModal} onConfirm={confirmDeletion}/>;
  const taskProps = { state, search, onCreate: (orderId) => setModal({ type: 'task-new', orderId }), onOpen: (id) => setModal({ type: 'task', id }), onMove: moveTask };
  return <div className="app-shell">
    {sidebar ? <button className="sidebar-backdrop" aria-label="Закрыть меню" onClick={() => setSidebar(false)} /> : null}
    <aside className={`sidebar ${sidebar ? 'is-open' : ''}`}><a href="#overview" className="brand" onClick={() => navigate('overview')}><img className="brand-logo" src="./eft-logo.jpg" alt="ЭФТ"/><span>Управление<br />строительством</span></a><nav aria-label="Основная навигация">{navigation.map(({ id, icon: Icon, label, separator, planned }) => { const active = page === id || (page === 'client' && id === 'leads'); return <div className={separator ? 'nav-group-start' : ''} key={id}><button className={`nav-item ${active ? 'active' : ''} ${planned ? 'planned' : ''}`} aria-current={active ? 'page' : undefined} onClick={() => navigate(id)}><Icon size={20} /><span>{label}</span>{id === 'leads' && leadUnread ? <span className="nav-count" title="Новые сообщения по заявкам">{leadUnread > 99 ? '99+' : leadUnread}</span> : null}{id === 'tasks' && openTaskCount ? <span className="nav-count" title="Открытые задачи">{openTaskCount}</span> : null}{planned ? <span className="planned-dot" title="Следующий этап" /> : null}</button></div>; })}</nav><div className="sidebar-bottom"><button onClick={() => { setSidebar(false); refreshData(); }} disabled={refreshing}><RefreshCw size={17} className={refreshing ? 'refresh-spinning' : ''} /><span>{refreshing ? 'Обновляем данные…' : 'Обновить данные'}</span></button><button onClick={() => setModal({ type: 'data' })}><Database size={17} /><span>Данные и резервная копия</span></button><span className={`demo-label ${liveSession ? 'server-online' : ''}`}><span />{liveSession ? 'Серверная сессия активна' : 'Демо · на этом устройстве'}</span><small>Версия {RELEASE} · {__BUILD_REVISION__}</small></div></aside>
    <div className="workspace"><header className={`topbar ${mobileSearch ? 'mobile-search-open' : ''}`}><span className="release-badge">v{RELEASE}</span><button className="mobile-top-logo" aria-label="ЭФТ — перейти к обзору" onClick={() => navigate('overview')}><span className="mobile-logo-lockup" aria-hidden="true"><svg className="mobile-logo-roof" viewBox="0 0 52 24" fill="none"><path d="M2 17 14 8l36 14" stroke="#8cc63f" strokeWidth="4" strokeLinecap="square"/><path d="M15 3 50 16" stroke="#f5f8f2" strokeWidth="3" strokeLinecap="square"/></svg><span className="mobile-logo-wordmark">ЭФТ</span></span></button><div className="topbar-clock" aria-label="Текущие дата и время"><strong>{now.toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',second:'2-digit'})}</strong><span>{now.toLocaleDateString('ru-RU',{day:'2-digit',month:'2-digit',year:'numeric'})}</span></div><ThemeSwitcher value={theme} onChange={setTheme}/><button className="icon-button mobile-settings-toggle" aria-label="Настройки" onClick={() => navigate('settings')}><Settings2 size={21} /></button><button className="icon-button mobile-search-toggle" aria-label={mobileSearch ? 'Закрыть поиск' : 'Открыть поиск'} aria-expanded={mobileSearch} onClick={() => setMobileSearch((value) => !value)}>{mobileSearch ? <X size={21} /> : <Search size={21} />}</button><label className="global-search"><Search size={19} /><VoiceInput><input aria-label="Общий поиск" placeholder="Поиск по клиентам, объектам, задачам…" value={search} onChange={(e) => { setSearch(e.target.value); if (page === 'overview') { setPage('leads'); window.history.replaceState(null, '', '#leads'); } }} /></VoiceInput>{search ? <button className="icon-button" aria-label="Очистить поиск" onClick={() => setSearch('')}><X size={14} /></button> : null}</label><button className="notification-button icon-button" aria-label={`Уведомления: ${notificationUnread} новых`} onClick={() => setModal({ type: 'notifications' })}><Bell size={21} />{notificationUnread || late.length + blocked.length ? <i /> : null}</button><button className="profile-button" onClick={() => setModal({ type: liveSession ? 'profile' : 'data' })}><span className="profile-avatar">{liveSession ? initials(sessionUser?.displayName) : 'ЭФ'}</span><span>{liveSession ? sessionUser?.displayName : 'Рабочее пространство'}<small>{liveSession ? (roleLabels[sessionUser?.role] || sessionUser?.role) : 'Ознакомительная версия'}</small></span><ChevronDown size={15} /></button></header>
    {storageError ? <div className="storage-error" role="alert">{storageError}<button onClick={() => setModal({ type: 'data' })}>Открыть данные</button></div> : null}
      <main className="workspace-body" onTouchStart={beginTabSwipe} onTouchEnd={endTabSwipe}>
      {page === 'leads' ? <Leads onHide={canSaveWorkspace&&liveSession?setClientHidden:null} onMerge={canSaveWorkspace&&liveSession?mergeClients:null} onTrash={runtime.listTrash?()=>setModal({type:'trash'}):null} state={state} search={search} selectedId="" onSelect={openLead} onCreate={() => setModal({ type: 'lead-new' })} onEdit={(id) => setModal({ type: 'lead-edit', id })} onDelete={canSaveWorkspace&&liveSession?(id,label)=>requestDeletion('leads',id,label):null} onChangeStage={(id, status) => safeMutate('lead.update', { id, status }, 'Этап обновлён')} /> : null}
      {page === 'client' && selected ? <ClientWorkspace key={selected.id} sendCommunication={runtime.sendCommunication ? sendCommunication : undefined} state={state} focusEventId={focusEventId} lead={selected} liveSession={liveSession} currentEmployeeId={sessionUser?.employeeId || 'manager-1'} command={mutate} onBack={() => navigate('leads')} onEditLead={() => setModal({ type: 'lead-edit', id: selected.id })} onEditClient={() => setModal({ type: 'client-edit', id: selected.id })} onTransfer={() => setModal({ type: 'order', id: selected.id })} onOpenTask={(id) => setModal({ type: 'task', id })} onChat={(id) => openContextChat('lead', id)} notify={(text, error = false) => setToast({ text, error })} /> : null}
      {page === 'client' && !selected ? <section className="page"><p>Заявка не найдена.</p><button className="button" onClick={() => navigate('leads')}>Вернуться к заявкам</button></section> : null}
      {page === 'production' ? <Production key={page} {...taskProps} /> : null}
      {page === 'tasks' ? <MyTasks state={state} search={search} command={mutate} createTask={createTask} ownTaskOnly={!canManageTasks} ownEmployeeId={sessionUser?.employeeId || ''} onCreate={() => setModal({ type: 'task-new' })} onOpen={(id) => setModal({ type: 'task', id })} onEdit={(id) => setModal({ type: 'task-edit', id })} onDelete={canSaveWorkspace&&liveSession?(id,label)=>requestDeletion('tasks',id,label):null} onMove={moveTask} /> : null}
      {page === 'overview' ? <Overview state={state} navigate={navigate} onLead={openLead} onTask={taskProps.onOpen} /> : null}
      {page === 'clients' ? <Clients state={state} search={search} onLead={openLead} onSite={openSite} onCreate={() => setModal({ type: 'lead-new' })} onDelete={canSaveWorkspace&&liveSession?requestDeletion:null} /> : null}
      {page === 'construction' ? <Construction state={state} search={search} selectedSiteId={selectedSite} onSelectSite={openSite} command={mutate} uploadPhoto={liveSession ? uploadConstructionPhoto : null} onCreateTask={(stage) => setModal({ type: 'task-new', title: stage.title, siteId: stage.siteId, constructionStageId: stage.id, crewId: stage.crewId, assigneeId: stage.assigneeId, dueAt: stage.plannedFinish ? `${stage.plannedFinish}T17:00` : undefined })} /> : null}
      {page === 'communications' ? <Communications state={state} search={search} focusMessageId={focusMessageId} command={mutate} runtime={{ ...runtime, syncMaxFiles: canManageIntegrations && runtime.syncMaxFiles ? syncMaxFiles : undefined, uploadCommunicationAttachment: runtime.uploadCommunicationAttachment ? uploadCommunicationAttachment : undefined, sendCommunication: runtime.sendCommunication ? sendCommunication : undefined, syncMail: canManageIntegrations && runtime.syncMail ? syncMail : undefined, saveAvitoSettings: canManageIntegrations ? runtime.saveAvitoSettings : undefined, syncAvito: canManageIntegrations && runtime.syncAvito ? syncAvito : undefined, assignCommunication: canHandleUnassigned && runtime.assignCommunication ? assignCommunication : undefined, ignoreCommunication: canManageIntegrations && runtime.ignoreCommunication ? ignoreCommunication : undefined, recoverMaxImages: canManageIntegrations && runtime.recoverMaxImages ? recoverMaxImages : undefined, batchCommunications: canManageIntegrations && runtime.batchCommunications ? batchCommunications : undefined, updateCommunicationWorkflow: runtime.updateCommunicationWorkflow ? updateCommunicationWorkflow : undefined, saveCommunicationTemplates: canManageIntegrations ? runtime.saveCommunicationTemplates : undefined, saveCommunicationRules: canManageIntegrations ? runtime.saveCommunicationRules : undefined, createTelegramLink: canManageIntegrations ? runtime.createTelegramLink : undefined, createMaxLink: canManageIntegrations ? runtime.createMaxLink : undefined, checkMaxConnection: canManageIntegrations ? runtime.checkMaxConnection : undefined, replyUnassigned: canHandleUnassigned ? replyUnassigned : undefined, mergeClients: runtime.mergeClients ? mergeClients : undefined }} notify={(text,error=false)=>setToast({text,error})} onCreate={(siteId) => setModal({ type: 'activity', siteId })} onTask={(siteId, activity) => setModal({type:'task-new', siteId, title: activity?.subject || 'Ответить клиенту', description: activity ? `По письму: ${activity.text.slice(0, 500)}` : ''})} onLead={openLead} onCreateLead={(group, messageId) => setModal({ type: "lead-new", sourceMessageId: messageId, sourceName: group?.sender || "", sourceChannel: group?.channel || "", sourceText: group?.latest?.text || "" })} onNotifications={() => setModal({ type: 'notifications' })} /> : null}
      {page === 'chat' ? <InternalChat runtime={runtime} employees={state.employees} focusMessageId={focusMessageId} requestedThreadId={chatThreadId} context={chatContext} onContextConsumed={() => setChatContext(null)} onSelectThread={(id) => { setChatThreadId(id); window.history.replaceState(null, '', `#chat/${id}`); }} onOpenContext={(type, id) => { if (type === 'task') setModal({ type: 'task', id }); else openLead(id); }} /> : null}
      {page === 'supplies' ? <Inventory state={state} command={mutate} search={search} onDelete={canSaveInventory&&liveSession?requestDeletion:null}/> : null}
      {page === 'files' ? <SharedFiles liveSession={liveSession} localAttachments={localState.attachments || []} /> : null}
      {page === 'logistics' ? <Logistics state={state} command={mutate} search={search}/> : null}
      {page === 'attendance' ? <Attendance state={personnelState} command={command} search={search} runtime={runtime} notify={(text,error=false)=>setToast({text,error})}/> : null}
      {page === 'calendar' ? <Calendar state={state} search={search} onLead={openLead} onTask={taskProps.onOpen} /> : null}
      {page === 'settings' || page === 'crews' ? <StaffSettings key={page} state={personnelState} focus={page === 'crews' ? 'crews' : 'employees'} search={search} onEmployee={(id) => setModal({ type: 'employee-form', id })} onCrew={(id) => setModal({ type: 'crew-form', id })} command={mutate} runtime={runtime} /> : null}
    </main><nav className="mobile-bottom-nav" aria-label="Быстрый переход" onTouchStart={(event) => beginTabSwipe(event, true)} onTouchEnd={endTabSwipe}><button className={`mobile-more-button ${sidebar || !['chat','tasks','leads','client','communications'].includes(page) ? 'active' : ''}`} aria-label="Открыть остальные разделы" aria-expanded={sidebar} onClick={() => setSidebar(true)}><svg className="mobile-more-mark" viewBox="0 0 28 24" fill="none" aria-hidden="true"><path d="M2 12 10 6 26 15" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round"/><path d="M2 19 10 13 26 22" stroke="currentColor" strokeWidth="3" strokeLinecap="round"/><path d="M10 1 26 10" stroke="currentColor" strokeWidth="3" strokeLinecap="round"/></svg><span>Ещё</span></button>{[['chat','Чат',MessageCircle],['tasks','Задачи',CheckSquare],['leads','Заявки',ClipboardList],['communications','Общение',MessageSquare]].map(([id,label,Icon]) => <button key={id} className={page === id || (page === 'client' && id === 'leads') ? 'active' : ''} aria-current={page === id || (page === 'client' && id === 'leads') ? 'page' : undefined} onClick={() => navigate(id)}><Icon size={21} /><span>{label}</span>{id === 'leads' && leadUnread ? <i title="Новые сообщения по заявкам">{leadUnread > 99 ? '99+' : leadUnread}</i> : null}{id === 'tasks' && openTaskCount ? <i>{openTaskCount > 99 ? '99+' : openTaskCount}</i> : null}</button>)}</nav></div><DocumentViewer sites={state.sites.map((site) => ({ id: site.id, label: `${state.clients.find((client) => client.id === site.clientId)?.name || 'Клиент'} · ${site.name}` }))} liveSession={liveSession} canSend={liveSession && (runtime.capabilities?.includes('*') || runtime.capabilities?.includes('clients.manage'))} canManageFiles={liveSession && sessionUser?.role !== 'viewer'} sendCommunication={sendCommunication} notify={(text) => setToast({ text, error: false })}/>{dialog}
    {!toast && alert ? <div key={alert.id} className="toast message-alert" role="status">
      <MessageSquare size={20} aria-hidden="true"/>
      <button type="button" className="message-alert-open" onClick={() => { window.location.hash = alert.target; dismissAlert(); }}>
        <strong>{alert.title}</strong><span>{alert.body}</span>
      </button>
      <button type="button" className="icon-button" onClick={dismissAlert} aria-label="Закрыть уведомление"><X size={16}/></button>
    </div> : null}
    {toast ? <div className={`toast ${toast.error ? 'error' : ''}`} role={toast.error ? 'alert' : 'status'}>{toast.error ? <AlertCircle size={19} /> : <CircleCheck size={19} />}<span>{toast.text}</span>{toast.target ? <button className="text-link" onClick={() => { window.location.hash = toast.target; setToast(null); }}>Открыть</button> : null}<button className="icon-button" onClick={() => setToast(null)} aria-label="Закрыть уведомление"><X size={15} /></button></div> : null}
  </div>;
}
