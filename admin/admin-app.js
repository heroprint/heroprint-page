'use strict';
if('serviceWorker' in navigator&&window.isSecureContext){navigator.serviceWorker.register('sw.js',{scope:'./'}).catch(()=>{});}
document.addEventListener('keydown',e=>{if(e.key==='Escape'){const menu=document.querySelector('.mobile-more[open]');if(menu){menu.open=false;menu.querySelector('summary').focus();}}});
document.addEventListener('click',e=>{const menu=document.querySelector('.mobile-more[open]');if(menu&&!menu.contains(e.target))menu.open=false;});
document.querySelectorAll('.calc-type').forEach(section=>section.addEventListener('toggle',()=>{if(section.open)document.querySelectorAll('.calc-type[open]').forEach(other=>{if(other!==section)other.open=false;});}));
