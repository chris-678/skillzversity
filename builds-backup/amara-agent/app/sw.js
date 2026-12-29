self.addEventListener('install',e=>self.skipWaiting());
self.addEventListener('activate',e=>self.clients.claim());
self.addEventListener('fetch',e=>{e.respondWith(fetch(e.request).catch(()=>caches.match(e.request)))});
self.addEventListener('push',e=>{
 e.waitUntil(self.registration.showNotification('Amara noticed something',{
  body:'Open SV Agents to see her latest brief, draft or lesson.',
  icon:'icon-192.png',badge:'icon-192.png',tag:'amara-proactive'
 }));
});
self.addEventListener('notificationclick',e=>{
 e.notification.close();
 e.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(cs=>{
  for(const c of cs){if(c.url.includes('/agents/'))return c.focus()}
  return clients.openWindow('/agents/#pipeline');
 }));
});
