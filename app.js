const reduceMotion=window.matchMedia('(prefers-reduced-motion: reduce)').matches;
if(window.gsap&&window.ScrollTrigger&&!reduceMotion){
 gsap.registerPlugin(ScrollTrigger);
 gsap.to('.hero-bg',{scale:1.18,yPercent:8,ease:'none',scrollTrigger:{trigger:'.hero',start:'top top',end:'bottom top',scrub:true}});
 const stages=gsap.utils.toArray('.stage');
 const show=i=>{stages.forEach((s,j)=>{s.classList.toggle('active',i===j);gsap.to(s,{opacity:i===j?1:0,y:i===j?0:(j<i?-30:30),duration:.4,overwrite:true})});gsap.to('.orb',{rotate:i*55,scale:1+i*.04,duration:.65,overwrite:true})};
 stages.forEach((el,i)=>ScrollTrigger.create({trigger:'.story',start:()=>`top+=${i*window.innerHeight} top`,end:()=>`top+=${(i+1)*window.innerHeight} top`,onEnter:()=>show(i),onEnterBack:()=>show(i)}));
 gsap.utils.toArray('.split img,.materials img,.portfolio-card').forEach(el=>gsap.from(el,{y:55,opacity:0,duration:.85,scrollTrigger:{trigger:el,start:'top 88%'}}));
}
const form=document.querySelector('#projectForm');
if(form){
 const note=document.querySelector('#formNote');
 const files=document.querySelector('#projectFiles');
 let limits=null;
 if(files)fetch('contact.php?upload_config=1',{cache:'no-store'}).then(r=>r.json()).then(r=>{
 if(r.enabled===true&&r.limits){limits=r.limits;files.hidden=false;files.disabled=false;document.querySelector('#projectFileLimits').textContent='Maximal '+limits.count+' Dateien, '+limits.mb+' MB je Datei, '+limits.total+' MB insgesamt.';}
 }).catch(()=>{});
 
 const button=form.querySelector('button[type="submit"]');
 form.addEventListener('submit',async e=>{
  e.preventDefault();
  if(button.disabled)return;
  if(files&&!files.disabled&&limits){
 const selected=Array.from(files.querySelector('input[type=file]').files);
 if(selected.length&&(selected.length>limits.count||selected.some(f=>f.size>limits.mb*1048576)||selected.reduce((a,f)=>a+f.size,0)>limits.total*1048576||!files.querySelector('input[type=checkbox]').checked)){note.textContent='Bitte Dateigrenzen und Sicherheitshinweis prüfen.';note.dataset.state='error';return;}
 }
 const data=new FormData(form);
  if(!data.get('cf-turnstile-response')){note.textContent='Bitte warte auf die Sicherheitsprüfung.';note.dataset.state='error';return;}
  button.disabled=true;button.setAttribute('aria-busy','true');const originalLabel=button.textContent;button.textContent='Wird gesendet …';note.textContent='Anfrage wird gesendet …';note.dataset.state='pending';
  try{
   const response=await fetch(form.action,{method:'POST',body:data,headers:{Accept:'application/json'},cache:'no-store'});
   const result=await response.json();
   if(!response.ok||result.ok!==true)throw new Error(typeof result.message==='string'?result.message:'Versand fehlgeschlagen.');
   form.reset();note.textContent=result.duplicate?'Deine identische Anfrage '+result.request_id+' ist bereits angekommen. Du musst sie nicht erneut absenden.':result.request_id?'Vielen Dank! Deine Anfrage '+result.request_id+' wurde gespeichert. '+(result.confirmation_sent?'Eine Bestätigung wurde versendet.':'Die E-Mail-Bestätigung konnte derzeit nicht versendet werden. Bitte notiere deine Anfrage-ID.'):'Vielen Dank! Deine Anfrage wurde versendet.';if(result.attachment_error){note.textContent+=' Die Anhänge wurden bei dieser Übermittlung nicht gespeichert. Bitte kontaktiere uns unter Angabe der Anfrage-ID; sende die Anfrage nicht erneut.';note.dataset.state='error';}else note.dataset.state='success';
  }catch(error){note.textContent=error instanceof SyntaxError?'Der Versanddienst ist derzeit nicht verfügbar. Bitte versuche es später erneut oder schreibe an info@heroprint.de.':(error.message==='Failed to fetch'?'Keine Verbindung zum Versanddienst. Bitte versuche es erneut.':error.message);note.dataset.state='error';}
  finally{button.disabled=false;button.removeAttribute('aria-busy');button.textContent=originalLabel;if(window.turnstile)window.turnstile.reset();}
 });
}

const menuToggle=document.querySelector('.menu-toggle');
const mainNav=document.querySelector('#mainNav');
if(menuToggle&&mainNav){
 const closeMenu=()=>{menuToggle.setAttribute('aria-expanded','false');menuToggle.setAttribute('aria-label','Menü öffnen');mainNav.classList.remove('open');document.body.classList.remove('menu-open')};
 menuToggle.addEventListener('click',()=>{const open=menuToggle.getAttribute('aria-expanded')!=='true';menuToggle.setAttribute('aria-expanded',String(open));menuToggle.setAttribute('aria-label',open?'Menü schließen':'Menü öffnen');mainNav.classList.toggle('open',open);document.body.classList.toggle('menu-open',open)});
 mainNav.querySelectorAll('a').forEach(a=>a.addEventListener('click',closeMenu));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')closeMenu()});
}
