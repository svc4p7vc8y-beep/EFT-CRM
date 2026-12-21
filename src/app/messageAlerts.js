// The first poll establishes a baseline. A slow or empty response must never
// lower it and turn an older notification into a new one.
export function newMessageAlerts(previous, items) {
  const latest = Math.max(previous ?? 0, ...items.map(item => Number(item.id)));
  const messages = previous == null ? [] : items
    .filter(item => item.id > previous && item.popup && !item.read && item.kind === 'message')
    .sort((a, b) => a.id - b.id);
  return { latest, messages };
}
