import { crmApi } from '../app/api.js';
import { attachmentName } from './projectFeed.js';

const siteFile=file=>file.startsWith('site-assets/');
export const materialUrl=file=>siteFile(file) ? 'https://www.eftsip.ru/'+file : import.meta.env.BASE_URL+'eft-materials/'+file;

export async function loadAttachment(key,signal) {
  const name=attachmentName(key);
  const url=siteFile(key) ? crmApi.projectImageUrl(key.slice('site-assets/'.length).split('?')[0]) : materialUrl(key);
  const response=await fetch(url,{signal});
  if (!response.ok) throw new Error('Не удалось загрузить '+name+'. Попробуйте ещё раз.');
  const blob=await response.blob();
  if (!/^image\/(png|webp|jpeg)$/.test(blob.type)) throw new Error('Не удалось прочитать изображение '+name);
  return new File([blob],name,{type:blob.type});
}
