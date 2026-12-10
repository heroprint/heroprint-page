'use strict';
// Deliberately network-only: never cache authenticated responses, documents or form submissions.
self.addEventListener('install',()=>self.skipWaiting());
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
self.addEventListener('fetch',event=>{if(event.request.method==='GET'&&event.request.mode==='navigate'){event.respondWith(fetch(event.request).catch(()=>new Response('<!doctype html><html lang="de"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT offline</title><h1>Keine Verbindung</h1><p>HEROPRINT benötigt aus Datenschutzgründen eine Internetverbindung.</p><a href="">Erneut versuchen</a></html>',{status:503,headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store','Content-Security-Policy':"default-src 'none'; base-uri 'none'; frame-ancestors 'none'"}})));}});

self.addEventListener('push',event=>{
 let p={};try{p=event.data.json();}catch(e){}
 const url=new URL(typeof p.url==='string'?p.url:'/admin/',self.location.origin);
 const target=url.origin===self.location.origin&&url.pathname.startsWith('/admin/')?url.href:new URL('/admin/',self.location.origin).href;
 event.waitUntil((async()=>{await self.registration.showNotification(typeof p.title==='string'?p.title:'HEROPRINT',{body:typeof p.body==='string'?p.body:'Neue Benachrichtigung',tag:typeof p.tag==='string'?p.tag:undefined,data:{url:target}});if('setAppBadge' in self.navigator){try{const pending=await self.registration.getNotifications();await self.navigator.setAppBadge(pending.length||1);}catch(e){}}})());
});
self.addEventListener('notificationclick',event=>{event.notification.close();event.waitUntil((async()=>{
 const target=new URL(event.notification.data?.url||'/admin/',self.location.origin);
 if(target.origin!==self.location.origin||!target.pathname.startsWith('/admin/'))return;
 if('clearAppBadge' in self.navigator){try{await self.navigator.clearAppBadge();}catch(e){}}
 const clients=await self.clients.matchAll({type:'window',includeUncontrolled:true});
 for(const client of clients){if(new URL(client.url).pathname.startsWith('/admin/')){await client.navigate(target.href);return client.focus();}}
 return self.clients.openWindow(target.href);
})());});
