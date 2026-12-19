import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ChevronLeft, ChevronRight, ImageOff, Paperclip, PenLine, X } from 'lucide-react';
import { openDocument } from '../components/DocumentViewer.jsx';
import { documentMime } from '../components/document-media.js';
import './message-photos.css';

export const isPhoto = file => ['image/jpeg','image/png','image/webp'].includes(documentMime(file));
export const avitoPhotos = item => item.channel === 'avito'
  ? (item.attachments || []).filter(file => file?.key && file.url && isPhoto(file))
  : [];

export function messageCaption(item) {
  const photos = avitoPhotos(item);
  if (photos.length && (['Фото','Фото в Авито'].includes(item.text) ||
    (item.direction === 'outgoing' && item.text === photos.map(photo => photo.name).join(', ')))) return '';
  return item.text;
}

export function appendAttachments(files, input, setFiles, notify) {
  const next = [...files, ...input.files];
  input.value = '';
  if (next.length > 8 || next.some(file => file.size > 10*1024*1024) ||
      next.reduce((total,file) => total + file.size,0) > 25*1024*1024) {
    notify('До 8 файлов. Каждый до 10 МБ, всего до 25 МБ.',true);
    return;
  }
  setFiles(next);
}

// Blob URLs are local to this component. Pending files never enter the CRM viewer.
function Picture({file, local, full = false}) {
  const ref = useRef(null);
  const [failed,setFailed] = useState(false);
  useEffect(() => {
    setFailed(false);
    if (!local) return;
    const url = URL.createObjectURL(file);
    if (ref.current) ref.current.src = url;
    return () => URL.revokeObjectURL(url);
  },[file,local]);
  return <>
    <img ref={ref} src={local ? undefined : file.url} alt={file.name || 'Фото из Авито'}
      loading={full || local ? 'eager' : 'lazy'} decoding="async" hidden={failed}
      onError={()=>setFailed(true)} onLoad={()=>setFailed(false)}/>
    {failed && <span className="photo-unavailable"><ImageOff size={21}/>{full ? 'Не удалось открыть фото' : 'Нет превью'}</span>}
  </>;
}

function PhotoViewer({photos, initial, local = false, siteId, close}) {
  const dialog = useRef(null);
  const start = useRef(null);
  const [index,setIndex] = useState(initial);
  const current = photos[index];
  const step = delta => setIndex(n => Math.max(0,Math.min(photos.length-1,n+delta)));
  useEffect(() => {
    const el = dialog.current;
    el.showModal();
    // The last navigation button loses focus when it leaves the DOM.
    const onKey = event => {
      if (event.key==='ArrowRight') step(1);
      if (event.key==='ArrowLeft') step(-1);
    };
    document.addEventListener('keydown',onKey);
    return () => { document.removeEventListener('keydown',onKey); el.close(); };
  },[photos.length]);
  return createPortal(<dialog ref={dialog} className="photo-viewer" aria-label={local?'Просмотр перед отправкой':'Фотографии Авито'}
    onCancel={close} onClick={e=>{if(e.target===e.currentTarget) close();}}
    >
    <header>
      <span aria-live="polite">{index+1} из {photos.length}</span>
      <strong>{current.name || 'Фото из Авито'}</strong>
      {!local && <button type="button" title="Открыть в редакторе" aria-label="Открыть в редакторе"
        onClick={()=>{close(); openDocument({...current,siteId});}}><PenLine size={19}/></button>}
      <button type="button" aria-label="Закрыть просмотр" onClick={close}><X size={23}/></button>
    </header>
    <div className="photo-stage" onClick={e=>{if(e.target===e.currentTarget) close();}}
      onTouchStart={e=>{start.current=e.touches.length===1 ? e.touches[0] : null;}}
      onTouchEnd={e=>{
        if (!start.current) return;
        const dx=e.changedTouches[0].clientX-start.current.clientX;
        const dy=e.changedTouches[0].clientY-start.current.clientY;
        if (Math.abs(dx)>55 && Math.abs(dx)>Math.abs(dy)*1.5) step(dx>0?-1:1);
        start.current=null;
      }}>
      <Picture file={current} local={local} full key={index}/>
      {index>0 && <button type="button" aria-label="Предыдущее фото" onClick={()=>step(-1)}><ChevronLeft/></button>}
      {index<photos.length-1 && <button type="button" className="photo-next" aria-label="Следующее фото" onClick={()=>step(1)}><ChevronRight/></button>}
    </div>
    {local && <footer>Предпросмотр · фото ещё не отправлены</footer>}
  </dialog>,document.body);
}

export function AvitoPhotos({item, gallery}) {
  const photos = avitoPhotos(item);
  const [opened,setOpened] = useState(null);
  if (!photos.length) return null;
  const album = gallery || photos;
  return <div className="avito-photos" data-count={photos.length}>
    {photos.map(photo=><button type="button" key={photo.key} aria-label={'Открыть изображение: '+photo.name}
      onClick={()=>setOpened({photos:album,initial:album.indexOf(photo)})}>
      <Picture file={photo}/>
    </button>)}
    {opened && <PhotoViewer {...opened} siteId={item.siteId} close={()=>setOpened(null)}/>}
  </div>;
}

export function DraftAttachments({files,setFiles,busy}) {
  const [opened,setOpened] = useState(null);
  const strip=useRef(null);
  const previousCount=useRef(0);
  useEffect(()=>{
    if (strip.current && files.length>previousCount.current) strip.current.scrollLeft=strip.current.scrollWidth;
    previousCount.current=files.length;
  },[files.length]);
  if (!files.length) return null;
  const photos=files.filter(isPhoto);
  return <div className="draft-attachments" ref={strip} role="group" aria-label="Вложения к сообщению">
    {files.map((file,i)=><div key={i} className={isPhoto(file)?'draft-photo':'draft-document'}>
      {isPhoto(file) ? <button className="draft-thumbnail" type="button" aria-label={'Посмотреть '+file.name}
        onClick={()=>setOpened({photos,initial:photos.indexOf(file)})}>
        <Picture file={file} local/>
      </button> : <><Paperclip size={16}/><span title={file.name}>{file.name}</span></>}
      <button type="button" className="draft-remove" disabled={busy} aria-label={'Убрать '+file.name}
        onClick={()=>setFiles(prev=>prev.filter((_,j)=>i!==j))}><X size={16}/></button>
    </div>)}
    {opened && <PhotoViewer {...opened} local close={()=>setOpened(null)}/>}
  </div>;
}
