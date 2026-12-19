export const materialUrl=file=>import.meta.env.BASE_URL+'eft-materials/'+file;

export async function loadAttachment(name,signal) {
  const response=await fetch(materialUrl(name),{signal});
  if (!response.ok) throw new Error('Не удалось загрузить '+name+'. Попробуйте ещё раз.');
  const blob=await response.blob();
  if (!/^image\/(png|webp|jpeg)$/.test(blob.type)) throw new Error('Не удалось прочитать изображение '+name);
  return new File([blob],name,{type:blob.type});
}
