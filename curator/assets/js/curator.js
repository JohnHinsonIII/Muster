/* Muster Content Curator: the "Curate content" page for unit leaders and administrators.
   Pick a project document, let the curator split it into sections and suggest skills, draft each section (one request
   per section, so long documents never hit a server time limit), review side by side with the source, approve, then add
   the approved lessons to the project as unpublished drafts and publish a formatted Word/PDF training document. */
(function(){
const E=s=>Muster.ESC(s==null?'':String(s));const $=id=>document.getElementById(id);
const CU={cfg:null,loading:false,list:null,listFor:'',pkg:null,sel:0,busy:'',stop:false,mode:'claude',filter:'all'};
window.CU_STATE=CU;
const KIND={lesson:'Lesson',fact:'Key fact',check:'Check question',misconception:'Misconception',task:'Practice task'};
const STATUS={drafted:['Drafted · not yet saved','cu-st-d'],edited:['Edited · approve to keep','cu-st-e'],approved:['Approved','cu-st-a'],rejected:['Rejected','cu-st-r']};
const ext=n=>(String(n).split('.').pop()||'').toLowerCase();

async function loadConfig(){if(!Muster.me||Muster.me.role==='learner')return;try{CU.cfg=await Muster.api('cuConfig')}catch(e){CU.cfg={error:e.message,enabledProjects:[]}}
  if(['curate','knowledge','content'].includes(Muster.page))Muster.render()}
async function loadList(pid,force){if(CU.listFor===pid&&CU.list&&!force)return;CU.listFor=pid;CU.list=null;
  try{CU.list=(await Muster.api('cuList',{projectId:pid})).packages}catch(e){CU.list=[];Muster.toast(e.message,true)}if(Muster.page==='curate')Muster.render()}
const enabled=pr=>!!(CU.cfg&&pr&&CU.cfg.enabledProjects.includes(pr.id));

/* ---------- PDF text, read in the browser with pdf.js ---------- */
let pdfReady=null;
function loadPdfJs(){return pdfReady||(pdfReady=new Promise((res,rej)=>{if(window.pdfjsLib)return res(window.pdfjsLib);
  const s=document.createElement('script');s.src=CUX.url('vendor/pdfjs/pdf.min.js');s.onload=()=>{const L=window.pdfjsLib;if(!L)return rej(new Error('The PDF reader did not load.'));
    L.GlobalWorkerOptions.workerSrc=CUX.url('vendor/pdfjs/pdf.worker.min.js');res(L)};s.onerror=()=>{pdfReady=null;rej(new Error('The PDF reader did not load. Check your connection and try again.'))};document.head.appendChild(s)}))}
async function pdfPages(doc,onPage){
  const L=await loadPdfJs();const r=await fetch(Muster.dlUrl(doc,true),{credentials:'same-origin'});if(!r.ok)throw new Error('The PDF could not be downloaded ('+r.status+').');
  const pdf=await L.getDocument({data:new Uint8Array(await r.arrayBuffer()),isEvalSupported:false,disableFontFace:true}).promise;
  const pages=[],max=Math.min(pdf.numPages,300);
  for(let n=1;n<=max;n++){const pg=await pdf.getPage(n);const tc=await pg.getTextContent();let out='',lastY=null;
    for(const it of tc.items){if(!('str' in it))continue;const y=it.transform?Math.round(it.transform[5]):null;
      if(lastY!==null&&y!==null&&Math.abs(y-lastY)>2)out+='\n';else if(out&&!out.endsWith(' ')&&!out.endsWith('\n')&&it.str&&!it.str.startsWith(' '))out+=' ';
      out+=it.str;if(it.hasEOL)out+='\n';lastY=y}
    pages.push({n,text:out.replace(/[ \t]+\n/g,'\n').replace(/\n{3,}/g,'\n\n').trim()});if(onPage)onPage(n,max);pg.cleanup()}
  pdf.destroy();return pages}

/* ---------- page ---------- */
function page(D){
  const pr=Muster.P();const head=`<h1>Curate content</h1><p class="sub">Turn raw documents (manuals, SOPs, slide decks, spreadsheets) into draft lessons, key facts, check questions, misconceptions and practice tasks mapped to your skills. Nothing reaches learners until you approve it, add it, and publish the lesson.</p>`;
  if(!CU.cfg){loadConfig();return head+'<div class="card"><div class="loading">Loading…</div></div>'}
  if(!enabled(pr))return head+`<div class="card"><h2>Not turned on for ${E(pr.name)}</h2><p>An administrator turns Content Curator on per client or per project${Muster.me.role==='admin'?' on the <a class="al" href="#curator">Content Curator</a> settings page':''}. Until then, add lessons by hand on <a class="al" href="#content">Build content</a>.</p></div>`;
  if(CU.pkg&&CU.pkg.projectId===pr.id)return head+pkgView(D);
  CU.pkg=null;loadList(pr.id);
  const types=CU.cfg.types.filter(t=>CU.cfg.office||!['docx','pptx','xlsx'].includes(t));
  const docs=pr.assets.filter(a=>a.hasFile&&types.includes(ext(a.name)));
  const other=pr.assets.filter(a=>!docs.includes(a)).length;
  const mode=CU.cfg.ai?`<fieldset class="cu-mode"><legend>Who drafts</legend><label class="inl"><input type="radio" name="cuMode" value="claude" ${CU.mode==='claude'?'checked':''}> Claude (AI), with every item checked against the source</label><label class="inl"><input type="radio" name="cuMode" value="scripted" ${CU.mode==='scripted'?'checked':''}> Built-in rules only (nothing leaves this server)</label></fieldset>`
    :`<p class="hint">No AI key is set, so built-in rules draft the material: the section text becomes the lesson, definitions become key facts and step lists become practice tasks. An administrator can add a key.</p>`;
  const list=CU.list;
  return head+`<div class="card"><h2>1. Choose a document</h2>${mode}
   ${docs.length?`<div class="scroll"><table class="stack cu-docs"><thead><tr><th>Document</th><th>Type</th><th>Tagged skills</th><th></th></tr></thead><tbody>${docs.map(a=>`<tr><td data-l="Document"><b>${E(a.name)}</b></td><td data-l="Type">${E(ext(a.name).toUpperCase())}</td><td data-l="Tagged skills">${a.skills.length?a.skills.map(s=>E(Muster.skillName(s))).join(', '):'<span class="hint" style="margin:0">None yet</span>'}</td><td><button class="btn sm pri" type="button" data-cu="start" data-id="${E(a.id)}" ${CU.busy?'disabled':''}>Curate</button></td></tr>`).join('')}</tbody></table></div>`
   :`<div class="empty">No documents the curator can read yet. Upload Word, PowerPoint, Excel, PDF, text or Markdown files on <a class="al" href="#documents">Documents</a>.</div>`}
   ${other?`<p class="hint">${other} other source${other>1?'s':''} (video, images, files without content) cannot be curated.</p>`:''}
   ${CU.busy?`<p class="cu-busy" role="status">${E(CU.busy)}</p>`:''}</div>
   <div class="card mt cu-pkgs"><h2>Curation packages</h2>${list===null?'<div class="loading">Loading…</div>':list.length?`<div class="scroll"><table class="stack"><thead><tr><th>Source</th><th>Progress</th><th>Status</th><th>Updated</th><th></th></tr></thead><tbody>${list.map(p=>`<tr><td data-l="Source"><b>${E(p.sourceName)}</b><div class="hint" style="margin:0">by ${E(p.by)} · ${p.mode==='claude'?'Claude-assisted':'built-in rules'}${p.blocked?' · AI blocked':''}</div></td>
     <td data-l="Progress">${p.drafted}/${p.sectionCount} drafted · ${p.added} added</td><td data-l="Status"><span class="pill ${p.status==='published'?'q-mastery':p.status==='added'?'q-doubt':'q-un'}">${E({review:'In review',added:'Lessons added',published:'Published'}[p.status]||p.status)}</span></td>
     <td data-l="Updated">${E(new Date(p.updated).toLocaleDateString())}</td><td><button class="btn sm" type="button" data-cu="open" data-id="${E(p.id)}">Open</button> <button class="btn sm" type="button" data-cu="discard" data-id="${E(p.id)}" aria-label="Discard package for ${E(p.sourceName)}">Discard</button></td></tr>`).join('')}</tbody></table></div>`:'<div class="empty">No packages yet. Choose a document above to start one.</div>'}</div>`;
}

function itemsFor(i){return CU.pkg.items.filter(x=>x.section===i)}
function secState(s){const it=itemsFor(s.i);if(s.added)return['Added','cu-st-a'];if(!s.drafted)return['Not drafted','cu-st-n'];
  const open=it.filter(x=>x.status==='drafted'||x.status==='edited').length;return open?[open+' to review','cu-st-d']:['Reviewed','cu-st-a']}
function pkgView(D){
  const p=CU.pkg,S=p.sections,s=S[CU.sel]||S[0],st=p.stats||{},t=D.t;
  const appr=p.items.filter(x=>x.status==='approved'),apprL=appr.filter(x=>x.kind==='lesson').length;
  const left=S.map(x=>{const [lab,cls]=secState(x);return `<li><button type="button" class="cu-sec ${x.i===s.i?'on':''}" data-cu="sel" data-i="${x.i}" aria-current="${x.i===s.i?'true':'false'}"><span class="cu-sn">${x.i+1}</span><span class="cu-sh">${E(x.heading)}<small>${x.page?'Page '+x.page+' · ':''}${x.skill?E(Muster.skillName(x.skill)):'No skill'}${x.match&&x.match<100?' ('+x.match+'% match)':''}</small></span><span class="cu-chip ${cls}">${lab}</span></button></li>`}).join('');
  const items=itemsFor(s.i);const shown=CU.filter==='all'?items:items.filter(x=>x.status===CU.filter);
  const skOpts=`<option value="">Not mapped</option>`+t.skills.map(k=>`<option value="${E(k.id)}" ${k.id===s.skill?'selected':''}>${E(k.name)}</option>`).join('');
  return `<div class="card cu-head"><div class="cu-hrow"><div><h2 style="margin:0">${E(p.title)}</h2><p class="hint" style="margin:4px 0 0">From ${E(p.sourceName)} · ${S.length} sections${st.pages?' · '+st.pages+' pages':''} · ${p.mode==='claude'?'Claude-assisted, every item checked against the source':'Built-in rules'}${st.dropped?' · '+st.dropped+' unsupported AI items dropped':''}</p></div>
     <button class="btn sm" type="button" data-cu="back">← All packages</button></div>
    ${p.blocked?`<p class="cu-warn" role="note"><b>AI turned off for this document.</b> It contains ${E(p.blocked)}, so nothing from it is sent to an AI service. Built-in rules draft it instead.</p>`:''}
    ${st.scanned?`<p class="cu-warn" role="note"><b>${st.scanned} page${st.scanned>1?'s':''} had no readable text</b> (probably scanned pictures). Run the PDF through OCR and curate it again to include them.</p>`:''}
    <div class="cu-actions"><button class="btn" type="button" data-cu="draftall" ${CU.busy?'disabled':''}>${S.every(x=>x.drafted)?'Redraft all unreviewed':'Draft all sections'}</button>
     ${CU.busy&&CU.busy.startsWith('Drafting')?'<button class="btn" type="button" data-cu="stop">Stop</button>':''}
     <button class="btn" type="button" data-cu="approveall" ${CU.busy?'disabled':''}>Approve everything drafted</button>
     <button class="btn pri" type="button" data-cu="add" ${CU.busy||!apprL?'disabled':''}>Add approved lessons to project</button>
     <span class="cu-pub"><label class="cu-sr" for="cuFmt">Training document format</label><select id="cuFmt"><option value="both">Word and PDF</option><option value="docx">Word only</option><option value="pdf">PDF only</option></select>
     <button class="btn" type="button" data-cu="publish" ${CU.busy||!apprL?'disabled':''}>Publish training document</button></span></div>
    <p class="hint" style="margin:6px 0 0">${appr.length} items approved (${apprL} lessons). Added lessons arrive on Build content as unpublished drafts, with a quiz generated from the key facts plus your approved check questions.${p.outDocs.length?' Published documents are on the Documents page.':''}</p>
    ${CU.busy?`<p class="cu-busy" role="status" aria-live="polite">${E(CU.busy)}</p>`:''}</div>
   <div class="cu-grid mt"><nav class="card cu-left" aria-label="Sections"><h3>Sections</h3><ol class="cu-secs">${left}</ol></nav>
    <section class="card cu-right" aria-label="Section ${s.i+1}"><div class="cu-hrow"><h3 style="margin:0">${s.i+1}. ${E(s.heading)}</h3>
      <div class="cu-row"><label class="cu-skl">Teaches <select id="cuSkill" data-i="${s.i}">${skOpts}</select></label><button class="btn sm" type="button" data-cu="draft" data-i="${s.i}" ${CU.busy?'disabled':''}>${s.drafted?'Redraft':'Draft this section'}</button></div></div>
     <div class="cu-split"><div class="cu-src"><h4>Source${s.page?' · page '+s.page:''}</h4><div class="cu-srctext" tabindex="0" aria-label="Source text">${E(s.text)}</div></div>
      <div class="cu-drafts"><h4>Drafts</h4>${items.length?`<div class="cu-filter" role="group" aria-label="Show">${['all','drafted','approved','rejected'].map(f=>`<button type="button" class="btn sm ${CU.filter===f?'pri':''}" data-cu="filter" data-f="${f}" aria-pressed="${CU.filter===f}">${f[0].toUpperCase()+f.slice(1)}</button>`).join('')}<button type="button" class="btn sm" data-cu="approvesec" data-i="${s.i}">Approve this section</button></div>`:''}
       ${s.drafted?(shown.length?shown.map(itemCard).join(''):'<div class="empty">Nothing here.</div>'):'<div class="empty">Not drafted yet. Choose “Draft this section” or “Draft all sections”.</div>'}</div></div></section></div>`;
}
function itemBody(x){const d=x.data;switch(x.kind){
  case 'lesson':return `<b>${E(d.title)}</b><div class="cu-body">${E(d.body)}</div>`;
  case 'fact':return `<b>${E(d.prompt)}</b> — ${E(d.answer)}`;
  case 'check':return `<b>${E(d.q)}</b><ol class="cu-opts" type="A">${d.opts.map((o,i)=>`<li class="${i===d.a?'ok':''}">${E(o)}${i===d.a?' <span class="cu-right-a">(correct)</span>':''}</li>`).join('')}</ol>`;
  case 'misconception':return `<span class="cu-not">Not true:</span> ${E(d.claim)}<br><span class="cu-yes">Actually:</span> ${E(d.correction)}`;
  case 'task':return E(d.task)}return ''}
function itemCard(x){const [lab,cls]=STATUS[x.status]||['',''];const q=x.cite&&x.cite.quote;
  return `<article class="cu-item ${x.status}" aria-label="${E(KIND[x.kind])}, ${E(lab)}"><div class="cu-ihead"><span class="cu-kind">${E(KIND[x.kind])}</span><span class="cu-chip ${cls}">${E(lab)}</span></div>
   <div class="cu-ibody">${itemBody(x)}</div>${q?`<blockquote class="cu-cite"><span class="cu-sr">Source quote: </span>“${E(q)}”${x.cite.page?` <small>— page ${x.cite.page}</small>`:''}</blockquote>`:''}
   <div class="cu-ibtn">${x.status!=='approved'?`<button class="btn sm pri" type="button" data-cu="ok" data-id="${x.id}">Approve</button>`:''}<button class="btn sm" type="button" data-cu="edit" data-id="${x.id}">Edit</button>${x.status!=='rejected'?`<button class="btn sm" type="button" data-cu="no" data-id="${x.id}">Reject</button>`:`<button class="btn sm" type="button" data-cu="undo" data-id="${x.id}">Restore</button>`}</div></article>`}

function editDlg(x){const d=x.data;let f='';
  if(x.kind==='lesson')f=`<label>Title<input type="text" id="cuE1" value="${E(d.title)}" maxlength="90" required autofocus></label><label>Lesson text<textarea id="cuE2" rows="12" maxlength="6000">${E(d.body)}</textarea></label>`;
  if(x.kind==='fact')f=`<label>Prompt (term or cue)<input type="text" id="cuE1" value="${E(d.prompt)}" maxlength="80" required autofocus></label><label>Answer<input type="text" id="cuE2" value="${E(d.answer)}" maxlength="200" required></label>`;
  if(x.kind==='check')f=`<label>Question<input type="text" id="cuE1" value="${E(d.q)}" maxlength="240" required autofocus></label><fieldset class="cu-optf"><legend>Options (choose the correct one)</legend>${d.opts.map((o,i)=>`<div class="cu-optrow"><input type="radio" name="cuEa" id="cuEa${i}" value="${i}" ${i===d.a?'checked':''} aria-label="Option ${'ABCD'[i]} is correct"><label class="cu-sr" for="cuEo${i}">Option ${'ABCD'[i]}</label><input type="text" id="cuEo${i}" value="${E(o)}" maxlength="160" required></div>`).join('')}</fieldset>`;
  if(x.kind==='misconception')f=`<label>What people wrongly believe<input type="text" id="cuE1" value="${E(d.claim)}" maxlength="240" required autofocus></label><label>What is actually true<input type="text" id="cuE2" value="${E(d.correction)}" maxlength="300" required></label>`;
  if(x.kind==='task')f=`<label>Practice task<input type="text" id="cuE1" value="${E(d.task)}" maxlength="240" required autofocus></label>`;
  Muster.openDlg(`<div class="dlghead"><h2>Edit ${E(KIND[x.kind].toLowerCase())}</h2>${Muster.XBTN}</div><form class="stackf" id="cuEditForm" data-id="${x.id}">${f}
   ${x.cite&&x.cite.quote?`<blockquote class="cu-cite">Source: “${E(x.cite.quote)}”</blockquote>`:''}<p class="hint">Saving approves the item. Keep it true to the source.</p><div class="row"><button class="btn pri" type="submit">Save and approve</button></div></form>`)}

/* ---------- actions ---------- */
async function start(id){const pr=Muster.P(),doc=pr.assets.find(a=>a.id===id);if(!doc||CU.busy)return;
  const body={projectId:pr.id,docId:id,mode:(document.querySelector('input[name=cuMode]:checked')||{}).value||CU.mode,skills:Muster.tpl().skills.map(s=>({id:s.id,name:s.name,dom:s.dom||''}))};
  CU.mode=body.mode;
  try{if(ext(doc.name)==='pdf'){setBusy('Reading the PDF in your browser…');body.pages=await pdfPages(doc,(n,m)=>setBusy(`Reading the PDF: page ${n} of ${m}…`))}
    setBusy('Splitting into sections and matching skills…');const j=await Muster.api('cuStart',body);CU.pkg=j.package;CU.sel=0;CU.filter='all';CU.list=null;
    Muster.toast(`${j.package.sections.length} sections found. Draft them next.`)}catch(e){Muster.toast(e.message,true)}finally{setBusy('')}}
function setBusy(m){CU.busy=m;if(Muster.page==='curate')Muster.render()}
async function openPkg(id){try{const j=await Muster.api('cuPackage',{id});CU.pkg=j.package;CU.sel=0;CU.filter='all';Muster.render()}catch(e){Muster.toast(e.message,true)}}
async function draft(i){const j=await Muster.api('cuDraft',{id:CU.pkg.id,section:i});const p=CU.pkg;
  p.sections[i]=j.section;p.items=p.items.filter(x=>x.section!==i).concat(j.items);if(j.dropped)p.stats.dropped=(p.stats.dropped||0)+j.dropped;return j}
async function draftAll(){const p=CU.pkg;CU.stop=false;const todo=p.sections.filter(s=>!s.added&&(!s.drafted||!itemsFor(s.i).some(x=>x.status==='approved'))).map(s=>s.i);let n=0;
  try{for(const i of todo){if(CU.stop||!CU.pkg||CU.pkg.id!==p.id)break;setBusy(`Drafting section ${++n} of ${todo.length}…`);
      try{await draft(i)}catch(e){if(e.status===429){setBusy('Waiting a moment (drafting limit)…');await new Promise(r=>setTimeout(r,20000));n--;todo.push(i);continue}throw e}}
    Muster.toast(CU.stop?'Drafting stopped.':`Drafted ${n} section${n===1?'':'s'}. Review them next.`)}catch(e){Muster.toast(e.message,true)}finally{CU.stop=false;setBusy('')}}
async function setItem(id,patch){try{const j=await Muster.api('cuItem',{itemId:id,...patch});const p=CU.pkg;const k=p.items.findIndex(x=>x.id===id);if(k>=0)p.items[k]=j.item;Muster.render()}catch(e){Muster.toast(e.message,true)}}
async function approveAll(section){try{const j=await Muster.api('cuApproveAll',section==null?{id:CU.pkg.id}:{id:CU.pkg.id,section});
  CU.pkg.items.forEach(x=>{if((section==null||x.section===section)&&(x.status==='drafted'||x.status==='edited'))x.status='approved'});Muster.toast(`${j.approved} items approved.`);Muster.render()}catch(e){Muster.toast(e.message,true)}}
async function addLessons(){const pr=Muster.P(),p=CU.pkg;setBusy('Adding lessons…');
  try{const j=await Muster.api('cuAdd',{id:p.id});const ids=[],secs=[];
    for(const x of j.lessons){const L={id:Muster.uid('l'),title:x.title,skill:x.skill,assets:x.assets.filter(a=>pr.assets.some(b=>b.id===a)),body:x.body,facts:x.facts,quiz:[],published:false,completions:0};
      L.quiz=Muster.genQuiz(L.facts,L.id).concat(x.checks);pr.lessons.push(L);ids.push(L.id);secs.push(x.section)}
    Muster.save();
    const src=pr.assets.find(a=>a.id===p.sourceDocId);if(src)j.lessons.forEach(x=>{if(x.skill&&!src.skills.includes(x.skill))src.skills.push(x.skill)});
    await Muster.api('cuAdded',{id:p.id,sections:secs,lessonIds:ids});secs.forEach(i=>{p.sections[i].added=true});p.status=p.status==='published'?'published':'added';
    Muster.toast(`${ids.length} lesson${ids.length===1?'':'s'} added to Build content as unpublished drafts.`+(j.skipped.length?` ${j.skipped.length} section${j.skipped.length>1?'s':''} skipped: choose the skill they teach first.`:''),!!j.skipped.length)}catch(e){Muster.toast(e.message,true)}finally{setBusy('')}}
async function publish(){const p=CU.pkg,fmt=($('cuFmt')||{}).value||'both';setBusy('Building the training document…');
  try{const j=await Muster.api('cuPublish',{id:p.id,format:fmt});p.outDocs=p.outDocs.concat(j.docIds);p.status='published';await Muster.refreshDocs(p.projectId);
    Muster.toast(`Training document published to Documents (${j.docIds.length} file${j.docIds.length>1?'s':''}).`)}catch(e){Muster.toast(e.message,true)}finally{setBusy('')}}

document.addEventListener('click',async e=>{const b=e.target.closest('[data-cu]');if(!b)return;const a=b.dataset.cu,id=b.dataset.id;
  if(a==='start')return start(id);
  if(a==='open')return openPkg(id);
  if(a==='discard'){if(!b.dataset.sure){b.dataset.sure='1';b.textContent='Click again to discard';setTimeout(()=>{if(b.isConnected){delete b.dataset.sure;b.textContent='Discard'}},4000);return}
    try{await Muster.api('cuDiscard',{id});CU.list=CU.list.filter(p=>p.id!==id);Muster.toast('Package discarded. Lessons already added stay in the project.');Muster.render()}catch(er){Muster.toast(er.message,true)}return}
  if(!CU.pkg)return;
  if(a==='back'){CU.pkg=null;CU.list=null;CU.stop=true;Muster.render()}
  if(a==='sel'){CU.sel=+b.dataset.i;CU.filter='all';Muster.render();const h=document.querySelector('.cu-right h3');if(h){h.tabIndex=-1;h.focus()}}
  if(a==='filter'){CU.filter=b.dataset.f;Muster.render()}
  if(a==='draft'){setBusy('Drafting this section…');try{const j=await draft(+b.dataset.i);Muster.toast(`${j.items.length} items drafted${j.dropped?`; ${j.dropped} unsupported AI item${j.dropped>1?'s were':' was'} dropped`:''}.`)}catch(er){Muster.toast(er.message,true)}finally{setBusy('')}}
  if(a==='draftall')draftAll();
  if(a==='stop'){CU.stop=true;Muster.toast('Stopping after this section…')}
  if(a==='approveall')approveAll(null);
  if(a==='approvesec')approveAll(+b.dataset.i);
  if(a==='ok')setItem(+id,{status:'approved'});
  if(a==='no')setItem(+id,{status:'rejected'});
  if(a==='undo')setItem(+id,{status:'drafted'});
  if(a==='edit'){const x=CU.pkg.items.find(i=>i.id===+id);if(x)editDlg(x)}
  if(a==='add')addLessons();
  if(a==='publish')publish();
});
document.addEventListener('change',async e=>{const t=e.target;
  if(t.id==='cuSkill'&&CU.pkg){const i=+t.dataset.i;try{await Muster.api('cuMap',{id:CU.pkg.id,section:i,skill:t.value});CU.pkg.sections[i].skill=t.value;CU.pkg.sections[i].match=t.value?100:0;Muster.render()}catch(er){Muster.toast(er.message,true)}}
  if(t.name==='cuMode')CU.mode=t.value});
document.addEventListener('submit',e=>{const f=e.target;if(f.id!=='cuEditForm')return;e.preventDefault();const id=+f.dataset.id,x=CU.pkg.items.find(i=>i.id===id);if(!x)return;const v=k=>($(k)||{}).value||'';let data;
  if(x.kind==='lesson')data={title:v('cuE1'),body:v('cuE2')};if(x.kind==='fact')data={prompt:v('cuE1'),answer:v('cuE2')};
  if(x.kind==='check')data={q:v('cuE1'),opts:[0,1,2,3].map(i=>v('cuEo'+i)),a:+((f.querySelector('input[name=cuEa]:checked')||{}).value||0)};
  if(x.kind==='misconception')data={claim:v('cuE1'),correction:v('cuE2')};if(x.kind==='task')data={task:v('cuE1')};
  Muster.closeDlg();setItem(id,{data,status:'approved'})});

/* hint cards on Capture knowledge and Build content */
Muster.on('render',pg=>{const pr=Muster.P();if(!enabled(pr)||!['knowledge','content'].includes(pg)||document.getElementById('cuHint'))return;
  const h=document.querySelector('#main h1');if(!h)return;const n=pr.assets.filter(a=>a.hasFile&&CU.cfg.types.includes(ext(a.name))).length;
  const d=document.createElement('div');d.className='card cu-hint';d.id='cuHint';
  d.innerHTML=`<div><b>Content Curator</b> can turn ${n?`your ${n} readable document${n>1?'s':''}`:'uploaded documents'} into draft lessons, key facts and check questions mapped to your skills. You review every item before it is added.</div><a class="btn sm" href="#curate">Curate content</a>`;
  const sub=h.nextElementSibling&&h.nextElementSibling.classList.contains('sub')?h.nextElementSibling:h;sub.after(d)});
Muster.on('api',a=>{if(a==='bootstrap'&&!CU.cfg)loadConfig()});
Muster.on('boot',loadConfig);
Muster.addPage('curate','Curate content','✎',page,{group:'Readiness Engine',roles:['admin','leader'],noProject:false,after:'knowledge'});
if(Muster.me)loadConfig();
})();
