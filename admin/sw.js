'use strict';
// Deliberately network-only: never cache authenticated responses, documents or form submissions.
self.addEventListener('install',()=>self.skipWaiting());
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
self.addEventListener('fetch',event=>{if(event.request.method==='GET'&&event.request.mode==='navigate'){event.respondWith(fetch(event.request).catch(()=>new Response('<!doctype html><html lang="de"><meta name="viewport" content="width=device-width,initial-scale=1"><title>HEROPRINT offline</title><h1>Keine Verbindung</h1><p>HEROPRINT benötigt aus Datenschutzgründen eine Internetverbindung.</p><a href="">Erneut versuchen</a></html>',{status:503,headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store','Content-Security-Policy':"default-src 'none'; base-uri 'none'; frame-ancestors 'none'"}})));}});
