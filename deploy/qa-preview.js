'use strict';
const frame=document.getElementById('qa-frame');
frame.addEventListener('load',()=>{try{const w=frame.contentWindow;const d=frame.contentDocument;document.getElementById('qa-size').textContent='Viewport: '+w.innerWidth+' × '+w.innerHeight+' CSS-Pixel · Dokumentbreite: '+d.documentElement.scrollWidth+' px · '+(d.documentElement.scrollWidth>w.innerWidth?'Horizontaler Überlauf':'Kein Seitenüberlauf');}catch(e){document.getElementById('qa-size').textContent='Viewport konnte nicht gemessen werden.';}});
