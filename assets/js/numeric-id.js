/* Indonesian numeric editor. Native number remains the canonical field for
 * validation, FormData, existing scripts and backend; proxy has no name. */
(function(root){
  'use strict';
  function format(raw){
    if(raw==='')return '';
    const parts=String(raw).split('.');
    const integer=parts.shift();
    return integer.replace(/\B(?=(\d{3})+(?!\d))/g,'.')+(parts.length?','+parts.join(''):'');
  }
  function parse(display){
    const v=String(display).trim().replace(/[\s.]/g,'').replace(',','.');
    return /^-?\d*(?:\.\d*)?$/.test(v)?v:null;
  }
  function pasteValue(value){
    if(/[\t\r\n]/.test(String(value).trim()))return null;
    let v=String(value).trim().replace(/^Rp\s*/i,'').replace(/\s/g,'');
    // A lone dot with 1–2 trailing digits is accepted as a decimal from Excel.
    if(/^-?\d+\.\d{1,2}$/.test(v))return v;
    return parse(v);
  }
  if(typeof module==='object'&&module.exports)module.exports={format,parse,pasteValue};
  if(!root.document)return;
  const doc=root.document, proto=Object.getOwnPropertyDescriptor(root.HTMLInputElement.prototype,'value'), pairs=new WeakMap();
  function attach(n){
    if(pairs.has(n)||n.matches('[data-no-numeric-format]'))return;
    const p=doc.createElement('input'); p.type='text';p.inputMode='decimal';p.autocomplete='off';
    p.className=n.className+' bo-numeric-editor';p.style.cssText=n.style.cssText;p.style.textAlign='right';
    for(const a of ['placeholder','title','aria-label','aria-labelledby','aria-describedby','tabindex'])if(n.hasAttribute(a))p.setAttribute(a,n.getAttribute(a));
    if(n.id){const labels=Array.from(n.labels||[]);if(labels.length&&!p.hasAttribute('aria-label'))p.setAttribute('aria-label',labels.map(l=>l.textContent.trim()).join(' '));}
    function refresh(){p.setCustomValidity('');p.value=format(proto.get.call(n));p.disabled=n.disabled;p.readOnly=n.readOnly;p.required=n.required;}
    refresh();pairs.set(n,{p,refresh});n.insertAdjacentElement('afterend',p);
    n.classList.add('bo-numeric-native');n.tabIndex=-1;n.setAttribute('aria-hidden','true');
    Object.defineProperty(n,'value',{configurable:true,get(){return proto.get.call(this);},set(v){proto.set.call(this,v);refresh();}});
    function update(raw,caret){
      if(raw===null){p.value=format(n.value);return;}
      const display=format(raw);p.value=display;
      proto.set.call(n,raw==='-'||raw==='.'||raw==='-.'?'':raw.replace(/\.$/,''));
      if(caret!==undefined){let index=0,count=0;while(index<display.length&&count<caret){if(display[index]!=='.')count++;index++;}p.setSelectionRange(index,index);}
      n.dispatchEvent(new Event('input',{bubbles:true}));
    }
    p.addEventListener('input',()=>{const caret=p.value.slice(0,p.selectionStart).replace(/\./g,'').length;update(parse(p.value),caret);});
    p.addEventListener('paste',e=>{const raw=pasteValue(e.clipboardData.getData('text'));e.preventDefault();if(raw===null)return;const start=p.selectionStart,end=p.selectionEnd;const combined=p.value.slice(0,start)+format(raw)+p.value.slice(end);update(parse(combined));});
    p.addEventListener('blur',()=>{refresh();n.dispatchEvent(new Event('change',{bubbles:true}));});
    n.addEventListener('invalid',e=>{e.preventDefault();p.setCustomValidity(n.validationMessage);p.reportValidity();p.focus();});
    p.addEventListener('input',()=>p.setCustomValidity(''));
    n.addEventListener('input',()=>{if(doc.activeElement!==p)refresh();});
    n.addEventListener('change',refresh);
    if(n.form)n.form.addEventListener('reset',()=>setTimeout(refresh,0));
    for(const label of Array.from(n.labels||[]))label.addEventListener('click',e=>{if(e.target===label){e.preventDefault();p.focus();}});
  }
  function scan(node){if(node.nodeType!==1&&node.nodeType!==9)return;if(node.matches?.('input[type=number]'))attach(node);node.querySelectorAll('input[type=number]').forEach(attach);}
  function totals(){for(const out of doc.querySelectorAll('[data-salary-total]')){const form=doc.getElementById(out.dataset.salaryTotal);if(!form)continue;let cents=0n,missing=0;for(const n of form.elements){if(!n.name?.startsWith('base_salary['))continue;if(n.value===''){missing++;continue;}const match=n.value.match(/^(\d+)(?:\.(\d{1,2}))?$/);if(!match){missing++;continue;}cents+=BigInt(match[1])*100n+BigInt((match[2]||'').padEnd(2,'0'));}const fraction=String(cents%100n).padStart(2,'0');out.textContent='Rp '+format(String(cents/100n)+(fraction==='00'?'':'.'+fraction))+(missing?' ('+missing+' belum diisi)':'');}}
  function init(){scan(doc);totals();doc.addEventListener('input',e=>{if(e.target.name?.startsWith('base_salary['))totals();});new MutationObserver(records=>{for(const r of records){if(r.type==='childList'){r.addedNodes.forEach(scan);r.removedNodes.forEach(n=>{if(pairs.has(n))pairs.get(n).p.remove();});}else{const n=r.target;if(pairs.has(n))pairs.get(n).refresh();else scan(n);}}}).observe(doc.body,{childList:true,subtree:true,attributes:true,attributeFilter:['disabled','readonly','required','value','type']});}
  if(doc.readyState==='loading')doc.addEventListener('DOMContentLoaded',init);else init();
})(typeof window==='undefined'?globalThis:window);
