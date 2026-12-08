'use strict';
document.querySelectorAll('form[data-calc]').forEach(form=>{
 const fields=form.elements;
 const amount=v=>Math.max(0,Number(v)||0);
 const money=c=>new Intl.NumberFormat('de-DE',{style:'currency',currency:'EUR'}).format(c/100);
 const preview=()=>{
  const read=k=>amount(fields.namedItem(k)?.value);
  let unit,qty=1;
  if(form.dataset.calc==='print'){
   qty=read('quantity');
   unit=Math.round(read('grams')*Math.round(read('material_rate')*100)/1000+read('minutes')*Math.round(read('print_rate')*100)/60);
   if(fields.namedItem('override_price').value!=='')unit=Math.round(read('override_price')*100);
  }else unit=Math.round(read('minutes')*Math.round(read('cad_rate')*100)/60);
  form.querySelector('[data-preview]').textContent='Einzelpreis: '+money(unit)+' · Gesamt: '+money(unit*qty);
 };
 const select=form.querySelector('[data-material]');
 if(select)select.addEventListener('change',()=>{const rate=select.selectedOptions[0]?.dataset.rate;if(rate!==undefined)fields.namedItem('material_rate').value=rate;preview();});
 form.addEventListener('input',preview);preview();
});
