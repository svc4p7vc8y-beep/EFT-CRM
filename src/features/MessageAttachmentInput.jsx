import { useEffect, useRef, useState } from 'react';
import { Files } from 'lucide-react';
import { attachmentError, carriesFiles, transferFiles } from './attachment-input.js';

export function useMessageAttachments({files, setFiles, notify, enabled, context, onAttach, inbox=false}) {
  const zone=useRef(null);
  const [dragTarget,setDragTarget]=useState(null);
  const dragging=enabled && dragTarget===context;

  function add(selected) {
    if (!enabled || !selected.length) return;
    const next=[...files,...selected];
    const error=attachmentError(next);
    if (error) { notify(error,true); return; }
    onAttach?.();
    setFiles(next);
    zone.current?.querySelector('.message-composer textarea,.lead-chat-compose textarea')?.focus({preventScroll:true});
  }

  function pick(event) {
    const selected=Array.from(event.target.files);
    event.target.value='';
    add(selected);
  }

  // Only user-initiated paste events. Never read the clipboard in the background.
  useEffect(()=>{
    function paste(event) {
      const root=zone.current;
      if (event.defaultPrevented || !enabled || !root?.getClientRects().length || document.querySelector('dialog[open],[aria-modal="true"]')) return;
      const target=event.target;
      const inInbox=inbox && (target===document.body || target===document.documentElement ||
        target.closest?.('.conversation-card.active')?.closest('.communication-workspace')===root.parentElement);
      if (!root.contains(target) && !inInbox) return;
      if (target.closest?.('input,select,[contenteditable=true],.inbox-info') || (target.matches?.('textarea') && !target.closest('.message-composer,.lead-chat-compose'))) return;
      const selected=transferFiles(event.clipboardData);
      if (!selected.length) return;
      event.preventDefault();
      add(selected);
    }
    document.addEventListener('paste',paste);
    return ()=>document.removeEventListener('paste',paste);
  });

  useEffect(()=>{
    // A miss next to the composer should not replace the CRM tab with a file.
    const reset=()=>setDragTarget(null);
    function outside(event) {
      if (carriesFiles(event.dataTransfer)) {
        event.preventDefault();
        if (event.type==='dragover' && !zone.current?.contains(event.target)) {
          event.dataTransfer.dropEffect='none';
          reset();
        }
      }
      if (event.type==='drop') reset();
    }
    window.addEventListener('dragover',outside);
    window.addEventListener('drop',outside);
    window.addEventListener('dragend',reset);
    window.addEventListener('blur',reset);
    return ()=>{
      window.removeEventListener('dragover',outside);
      window.removeEventListener('drop',outside);
      window.removeEventListener('dragend',reset);
      window.removeEventListener('blur',reset);
    };
  },[]);

  function over(event) {
    if (!carriesFiles(event.dataTransfer)) return;
    event.preventDefault();
    const canDrop=enabled && (dragTarget===null || dragTarget===context) && event.currentTarget.contains(event.target);
    event.dataTransfer.dropEffect=canDrop?'copy':'none';
    if (canDrop && dragTarget===null) setDragTarget(context);
  }
  function leave(event) {
    if (!(event.relatedTarget instanceof Node) || !event.currentTarget.contains(event.relatedTarget)) setDragTarget(null);
  }
  function drop(event) {
    if (!carriesFiles(event.dataTransfer)) return;
    event.preventDefault();
    setDragTarget(null);
    if (!enabled || !event.currentTarget.contains(event.target) || (dragTarget!==null && dragTarget!==context)) return;
    const selected=transferFiles(event.dataTransfer);
    if (!selected.length) { notify('Перетащите отдельные файлы.',true); return; }
    add(selected);
  }
  return {pick, dragging, zoneProps:{ref:zone,onDragEnter:over,onDragOver:over,onDragLeave:leave,onDrop:drop}};
}

export function AttachmentDropHint({target,recipient}) {
  return <div className="message-drop-hint" role="status">
    <Files size={34} strokeWidth={1.7}/>
    <strong>Отпустите файлы здесь</strong>
    <span>{[recipient,target].filter(Boolean).join(' · ')}</span>
    <small>Файлы останутся в черновике</small>
  </div>;
}
