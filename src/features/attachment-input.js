import { documentMime } from '../components/document-media.js';

export const attachmentAccept = 'image/jpeg,image/png,image/webp,application/pdf,text/plain,.zip,.docx,.xlsx';
export const attachmentTip = 'Прикрепить файл · Ctrl+V для скриншота · можно перетащить в диалог';

const allowed = new Set([
  'image/jpeg','image/png','image/webp','application/pdf','text/plain',
  'application/zip','application/x-zip-compressed',
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
]);

// Clipboard and drop events can provide the same file via both lists.
export function transferFiles(transfer) {
  if (transfer?.files?.length) return Array.from(transfer.files);
  return Array.from(transfer?.items || [])
    .filter(item=>item.kind==='file')
    .map(item=>item.getAsFile?.()).filter(Boolean);
}

export function carriesFiles(transfer) {
  return Array.from(transfer?.types || []).includes('Files') ||
    Boolean(transfer?.files?.length) || Array.from(transfer?.items || []).some(item=>item.kind==='file');
}

export function attachmentError(next) {
  if (next.length>8 || next.some(file=>file.size>10*1024*1024) ||
      next.reduce((total,file)=>total+file.size,0)>25*1024*1024) {
    return 'До 8 файлов. Каждый до 10 МБ, всего до 25 МБ.';
  }
  for (const file of next) {
    if (!file.size) return 'Пустой файл или папку прикрепить нельзя. Выберите отдельные файлы.';
    const mime = documentMime(file);
    if (allowed.has(mime)) continue;
    if ((!mime || mime==='application/octet-stream') && /\.(?:txt|zip|docx|xlsx)$/i.test(file.name)) continue;
    return 'Не удалось добавить вложения. Выберите JPEG, PNG, WebP, PDF, TXT, ZIP, DOCX или XLSX.';
  }
  return '';
}
