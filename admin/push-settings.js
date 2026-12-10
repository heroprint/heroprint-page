'use strict';
const form=document.querySelector('#push-register');
if(form){
 const button=document.querySelector('#push-enable'),result=document.querySelector('#push-result');
 const supported='serviceWorker' in navigator&&'PushManager' in window&&'Notification' in window;
 if(!supported)result.textContent='Web Push nicht verfügbar. Auf dem iPhone bitte über das Home-Bildschirm-Symbol öffnen.';
 else {
 let registration;
 navigator.serviceWorker.register('sw.js',{scope:'./'}).then(()=>navigator.serviceWorker.ready).then(r=>{registration=r;button.disabled=false;result.textContent='Bereit. Push mit einem Tippen aktivieren.';}).catch(()=>{result.textContent='Service Worker nicht verfügbar.';});
 button.addEventListener('click',async()=>{
  button.disabled=true;
  try{
   const permission=await Notification.requestPermission();
   if(permission!=='granted')throw new Error('Berechtigung nicht erteilt.');
   const raw=form.dataset.key.replace(/-/g,'+').replace(/_/g,'/');const key=Uint8Array.from(atob(raw.padEnd(Math.ceil(raw.length/4)*4,'=')),c=>c.charCodeAt(0));
   let sub=await registration.pushManager.getSubscription();
   if(!sub)sub=await registration.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
   const data=new URLSearchParams(new FormData(form));data.set('action','subscribe');data.set('subscription',JSON.stringify(sub));
   const response=await fetch('notifications.php',{method:'POST',body:data,credentials:'same-origin'});const reply=await response.json();
   if(!response.ok||!reply.ok)throw new Error(reply.message||'Registrierung fehlgeschlagen.');
   result.textContent='Gerät registriert.';location.reload();
  }catch(e){result.textContent=e.message;button.disabled=false;}
 });
 }
}
