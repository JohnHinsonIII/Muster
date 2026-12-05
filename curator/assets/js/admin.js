/* Muster Content Curator: administrator page. Where the curator is on (per client, per project) and its status. */
(function(){
const E=s=>Muster.ESC(s==null?'':String(s));
const A={data:null,loading:false};
async function load(){if(A.loading||A.data)return;A.loading=true;try{A.data=await Muster.api('cuAdmin')}catch(e){A.data={error:e.message}}finally{A.loading=false}if(Muster.page==='curator')Muster.render()}
function page(){
  const h='<h1>Content Curator</h1><p class="sub">Turns raw documents into draft lessons, key facts, check questions, misconceptions and practice tasks mapped to each project’s skills. Unit leaders review and approve every item; nothing reaches learners until a lesson is published.</p>';
  if(!A.data){load();return h+'<div class="card"><div class="loading">Loading…</div></div>'}
  if(A.data.error)return h+`<div class="card"><p>${E(A.data.error)}</p></div>`;
  const d=A.data,st=d.status,c=d.counts||{};
  const rows=d.clients.map(cl=>{const ps=d.projects.filter(p=>p.clientId===cl.id);
    return `<tr><th scope="row">${E(cl.name)}</th><td><label class="inl"><input type="checkbox" name="cuCl" value="${E(cl.id)}" ${d.clientOn[cl.id]?'checked':''}> On for this client</label></td></tr>`+
      ps.map(p=>`<tr><td class="pj">${E(p.name)}</td><td><label class="cu-sr" for="cuPm-${E(p.id)}">Curator setting for ${E(p.name)}</label><select id="cuPm-${E(p.id)}" class="cuPm" data-p="${E(p.id)}">
        <option value="inherit" ${!d.projectMode[p.id]?'selected':''}>Follow the client</option><option value="on" ${d.projectMode[p.id]==='on'?'selected':''}>Always on</option><option value="off" ${d.projectMode[p.id]==='off'?'selected':''}>Off for this project</option></select></td></tr>`).join('')}).join('');
  return h+`<div class="card"><h2>Status</h2><ul class="cu-status">
    <li>Drafting: ${st.ai?`<span class="cu-ok">Claude</span> (${E(st.model)}) drafts, and every item is checked against the source text. Documents with SSNs, card numbers, CUI or classification markings never go to the AI.`:'<span class="cu-no">Built-in rules.</span> No Anthropic key is set, so section text becomes the lesson, definitions become key facts and step lists become practice tasks.'}</li>
    <li>Office files: ${st.office?'<span class="cu-ok">Word, PowerPoint and Excel can be read</span> (PHP zip extension found).':'<span class="cu-no">The PHP zip extension is missing</span>, so only PDF, text, Markdown and CSV can be curated. Ask your host to enable it.'}</li>
    <li>PDF text is read in the person’s browser (pdf.js). Scanned pages without text are flagged, not read.</li>
    <li>Packages: ${['review','added','published'].map(k=>`${c[k]||0} ${{review:'in review',added:'with lessons added',published:'published'}[k]}`).join(' · ')}</li>
    <li class="hint" style="margin:0">The AI key is shared with the avatar interviewer: ${E(st.secretsHint)}. Keys never reach the browser.</li></ul></div>
   <form class="card mt" id="cuEnableForm"><h2>Where it is on</h2><p class="hint">Turn the curator on for a client and every project of that client gets the Curate content page, unless you turn a project off.</p>
    ${d.clients.length?`<div class="scroll"><table class="cu-tbl"><thead><tr><th>Client and projects</th><th>Content Curator</th></tr></thead><tbody>${rows}</tbody></table></div>`:'<div class="empty">No clients yet.</div>'}
    <div class="mt"><button class="btn pri" type="submit">Save where it is on</button></div></form>`;
}
document.addEventListener('submit',async e=>{if(e.target.id!=='cuEnableForm')return;e.preventDefault();const clients=[],projects={};
  document.querySelectorAll('input[name=cuCl]').forEach(x=>{if(x.checked)clients.push(x.value)});document.querySelectorAll('select.cuPm').forEach(x=>{if(x.value!=='inherit')projects[x.dataset.p]=x.value});
  const b=e.target.querySelector('button[type=submit]');b.disabled=true;
  try{await Muster.api('cuEnableSave',{clients,projects});A.data=null;Muster.toast('Saved where Content Curator is on.');if(window.CU_STATE){CU_STATE.cfg=null}load()}catch(er){Muster.toast(er.message,true)}finally{if(b.isConnected)b.disabled=false}});
Muster.on('render',p=>{if(p!=='curator'&&A.data&&!A.loading)A.data=null});
Muster.addPage('curator','Content Curator','❖',page);
})();
