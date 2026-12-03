/* Muster avatar interviewer: administrator pages.
   Avatar interviewer: where it is on (per client, per project), the default avatar per client, and the avatars themselves
   (add, edit, reorder, deactivate, upload portraits). Voices: who hears natural voices, voice codes, character caps and usage. */
(function(){
const E=s=>Muster.ESC(s==null?'':String(s));const $=id=>document.getElementById(id);
const A={data:null,loading:false,codes:null,edit:null,up:{}};
async function load(force){if(A.loading)return;if(A.data&&!force)return;A.loading=true;
  try{A.data=await Muster.api('avAdmin');A.codes=A.data.codes.map(c=>({...c}))}catch(e){A.data={error:e.message}}finally{A.loading=false}
  if(['avatars','voices'].includes(Muster.page))Muster.render()}
const wait=t=>`<h1>${t}</h1><div class="card"><div class="loading">Loading…</div></div>`;

/* ---------- Avatar interviewer page ---------- */
function pageAvatars(){
  if(!A.data){load();return wait('Avatar interviewer')}if(A.data.error)return `<h1>Avatar interviewer</h1><div class="card"><p class="amsg">${E(A.data.error)}</p></div>`;
  const d=A.data,st=d.status,P=d.personas,act=P.filter(p=>p.active);
  const perOpts=sel=>`<option value="">First active avatar</option>`+act.map(p=>`<option value="${E(p.id)}" ${p.id===sel?'selected':''}>${E(p.name)}</option>`).join('');
  const rows=d.clients.map(c=>{const on=!!d.clientOn[c.id];const ps=d.projects.filter(p=>p.clientId===c.id);
    return `<tr><th scope="row">${E(c.name)}</th><td><label class="inl"><input type="checkbox" name="avCl" value="${E(c.id)}" ${on?'checked':''}> On for this client</label></td><td><label class="av-sr" for="avDef-${E(c.id)}">Default avatar for ${E(c.name)}</label><select id="avDef-${E(c.id)}" data-c="${E(c.id)}" class="avDef">${perOpts(d.defaults[c.id]||'')}</select></td></tr>`+
     ps.map(p=>`<tr><td class="pj" colspan="2">${E(p.name)}</td><td><label class="av-sr" for="avPm-${E(p.id)}">Interview setting for ${E(p.name)}</label><select id="avPm-${E(p.id)}" data-p="${E(p.id)}" class="avPm">
       <option value="inherit" ${!d.projectMode[p.id]?'selected':''}>Follow the client</option><option value="on" ${d.projectMode[p.id]==='on'?'selected':''}>Always on</option><option value="off" ${d.projectMode[p.id]==='off'?'selected':''}>Off for this project</option></select></td></tr>`).join('')}).join('');
  return `<h1>Avatar interviewer</h1><p class="sub">An optional AI avatar that asks the SME interview questions on Capture knowledge out loud and drafts the answers into the form. People always review and approve before anything is saved, through the same Save as a typed interview.</p>
  <div class="card"><h2>Status</h2><ul style="margin:0;padding-left:18px;display:grid;gap:6px;font-size:14px">
    <li>Interviewer: ${st.ai?`<span class="av-ok">Claude</span> (${E(st.model)}) words the questions and drafts.`:'<span class="av-no">Scripted interviewer.</span> No Anthropic key is set, so a built-in script asks the questions and tidies the answers. Add a key to use Claude.'}</li>
    <li>Natural voices: ${st.natural?'<span class="av-ok">ElevenLabs key found.</span> Choose who hears them on the Voices page.':'<span class="av-no">Not set up.</span> Everyone hears the free browser voices.'} <a class="al" href="#voices">Voices</a></li>
    <li class="hint" style="margin:0">Keys go in ${E(st.secretsHint)}. Copy avatar/secrets.example.php there. Keys never reach the browser.</li></ul></div>
  <form class="card" id="avEnableForm"><h2>Where it is on</h2><p class="hint">Turn the interviewer on for a client; every project of that client gets the “Start avatar interview” button unless you turn a project off. The typed interview always works as before.</p>
   ${d.clients.length?`<div class="scroll"><table class="av-tbl"><thead><tr><th>Client and projects</th><th>Interviewer</th><th>Default avatar</th></tr></thead><tbody>${rows}</tbody></table></div>`:'<div class="empty">No clients yet.</div>'}
   <div class="mt"><button class="btn pri" type="submit">Save where it is on</button></div></form>
  <div class="card mt"><h3 style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin:0 0 10px"><span>Avatars (${act.length} active of ${P.length})</span><button class="btn" type="button" data-av="padd">＋ Add avatar</button></h3>
   <p class="hint">People choose from the active avatars when they start. Order here is the order they see.</p>
   <div class="av-plist">${P.map((p,i)=>`<div class="av-pcard ${p.active?'':'off'}"><img src="${E(p.thumb)}" alt="Portrait of ${E(p.name)}" loading="lazy">
     <div><b>${E(p.name)}</b> <span class="pill ${p.active?'q-mastery':'q-un'}">${p.active?'Active':'Off'}</span><div class="hint" style="margin:2px 0 0">${E(p.title)} · ${p.gender==='m'?'man':'woman'} · natural voice ${p.naturalVoice?'set':'not set'}</div>
     <div class="row"><button class="btn sm" type="button" data-av="pedit" data-id="${E(p.id)}">Edit</button><button class="btn sm" type="button" data-av="ptoggle" data-id="${E(p.id)}">${p.active?'Turn off':'Turn on'}</button>
     <button class="btn sm" type="button" data-av="pup" data-i="${i}" ${i?'':'disabled'} aria-label="Move ${E(p.name)} up">↑</button><button class="btn sm" type="button" data-av="pdown" data-i="${i}" ${i<P.length-1?'':'disabled'} aria-label="Move ${E(p.name)} down">↓</button></div></div></div>`).join('')}</div></div>`;
}
function personaDlg(p){A.edit=p?{...p}:{id:'',name:'',gender:'f',title:'',greeting:'',voiceKey:'',browserVoice:'',active:true,thumb:''};A.up={};const x=A.edit;
  const voices=AV.Speech.freeVoices();
  Muster.openDlg(`<div class="dlghead"><h2>${p?'Edit avatar':'Add an avatar'}</h2>${Muster.XBTN}</div><form class="stackf" id="avPersonaForm">
   <div class="row2"><label>Name<input type="text" id="apName" value="${E(x.name)}" maxlength="40" required autofocus></label><label>Voice and look<select id="apGender"><option value="f" ${x.gender==='f'?'selected':''}>Woman</option><option value="m" ${x.gender==='m'?'selected':''}>Man</option></select></label></div>
   <label>Title shown to people<input type="text" id="apTitle" value="${E(x.title)}" maxlength="80" placeholder="e.g. Knowledge capture lead"></label>
   <label>Greeting (optional)<textarea id="apGreet" rows="2" maxlength="600" placeholder="Hi {name}, I'm ${E(x.name||'Jill')}. I'll ask you {count} questions about {skill}.">${E(x.greeting)}</textarea></label>
   <p class="hint" style="margin:-6px 0 0">{name} is the person’s first name, {skill} the skill, {count} the number of questions. The first question is added after the greeting.</p>
   <div class="row2"><label>Natural voice key<input type="text" id="apVoice" value="${E(x.voiceKey)}" maxlength="40" placeholder="e.g. ${E((x.name||'jill').toLowerCase())}"></label>
     <label>Preferred free voice<select id="apBV"><option value="">Automatic (matches woman or man)</option>${voices.map(v=>`<option value="${E(v.name)}" ${v.name===x.browserVoice?'selected':''}>${E(v.name)} (${E(v.lang)})</option>`).join('')}</select></label></div>
   <p class="hint" style="margin:-6px 0 0">The voice key looks up an ElevenLabs voice ID in secrets.php (elevenlabs_voices). ${p?(p.naturalVoice?'<span class="av-ok">A natural voice is set for this avatar.</span>':'No natural voice ID is set, so the default for women or men is used if there is one.'):''}</p>
   <div class="dsec" style="margin-top:4px"><h3>Portrait</h3>
    <div class="av-preview" id="apPrev">${x.thumb?`<img src="${E(x.thumb)}" alt="Current portrait">`:''}</div>
    <label>Upload a portrait photo (JPEG, PNG or WebP, face toward the camera)<input type="file" id="apFile" accept="image/jpeg,image/png,image/webp"></label>
    <label class="inl"><input type="checkbox" id="apKey" checked> Remove a plain background in the browser (simple colour key)</label>
    <label>Or upload a ready cut-out with a transparent background<input type="file" id="apCut" accept="image/png,image/webp"></label>
    <p class="hint" style="margin:0">For the cleanest cut-outs run <span class="code">python3 tools/avatars/build_portraits.py</span> (rembg, firm, defringe, shoulder fade) and upload the .webp it makes. Faces are found in the browser so the avatar can blink and talk.</p>
    <p class="hint" id="apMsg" aria-live="polite" style="margin:0"></p></div>
   <label class="inl"><input type="checkbox" id="apActive" ${x.active?'checked':''}> Active (people can choose this avatar)</label>
   <div class="row-form"><button class="btn pri" type="submit">${p?'Save avatar':'Add avatar'}</button>${p&&!p.builtin?`<button class="btn warn" type="button" data-av="pdel" data-id="${E(p.id)}">Delete</button>`:''}</div></form>`);
}

/* --- portrait processing in the browser: find the face, crop to 4:5, optional colour-key cut-out with a shoulder fade --- */
let fmFrame=null,fmReady=null,fmSeq=0;const fmWait={};
// The face finder runs in a small same-origin frame (?avfm=1) with its own policy, because MediaPipe's loader evaluates code.
function faceFrame(){if(fmReady)return fmReady;fmReady=new Promise((res,rej)=>{fmFrame=document.createElement('iframe');fmFrame.title='Face finder';fmFrame.hidden=true;fmFrame.src='?avfm=1&v='+AV.version;
  const t=setTimeout(()=>{fmReady=null;rej(new Error('face finder did not load'))},20000);
  addEventListener('message',e=>{if(e.origin!==location.origin||!e.data)return;if(e.data.ready){clearTimeout(t);res(fmFrame)}if(e.data.id&&fmWait[e.data.id]){fmWait[e.data.id](e.data.lm);delete fmWait[e.data.id]}});
  document.body.appendChild(fmFrame)});return fmReady}
async function findFace(canvas){try{const fr=await faceFrame();const bmp=await createImageBitmap(canvas);const id=++fmSeq;
  return await new Promise(res=>{const t=setTimeout(()=>{delete fmWait[id];res(null)},30000);fmWait[id]=lm=>{clearTimeout(t);res(lm&&lm.length===468?lm.map(([x,y])=>({x,y})):null)};fr.contentWindow.postMessage({id,bitmap:bmp},location.origin,[bmp])})}
  catch(e){console.warn(e);return null}}
async function readImage(file){const bmp=await createImageBitmap(file);const sc=Math.min(1,1400/Math.max(bmp.width,bmp.height));const c=document.createElement('canvas');c.width=Math.round(bmp.width*sc);c.height=Math.round(bmp.height*sc);c.getContext('2d').drawImage(bmp,0,0,c.width,c.height);return c}
function hasAlpha(c){const d=c.getContext('2d').getImageData(0,0,c.width,c.height).data;let n=0;for(let i=3;i<d.length;i+=40)if(d[i]<200)n++;return n>d.length/40*.03}
function onWhite(c){const o=document.createElement('canvas');o.width=c.width;o.height=c.height;const x=o.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,o.width,o.height);x.drawImage(c,0,0);return o}
function cropToFace(c,lm){const W=c.width,H=c.height;let x0=1e9,x1=-1e9,y0=1e9,y1=-1e9;for(const p of lm){x0=Math.min(x0,p.x*W);x1=Math.max(x1,p.x*W);y0=Math.min(y0,p.y*H);y1=Math.max(y1,p.y*H)}
  const fw=x1-x0,fh=y1-y0;let cw=Math.min(W,fw*2.4),ch=cw*1.25;if(ch>H){ch=H;cw=ch/1.25}
  let cx=(x0+x1)/2-cw/2,cy=y0-fh*.62;cx=Math.max(0,Math.min(W-cw,cx));cy=Math.max(0,Math.min(H-ch,cy));
  const o=document.createElement('canvas');o.width=640;o.height=800;o.getContext('2d').drawImage(c,cx,cy,cw,ch,0,0,640,800);
  return {canvas:o,lm:lm.map(p=>[+((p.x*W-cx)/cw).toFixed(4),+((p.y*H-cy)/ch).toFixed(4)])}}
function fit45(c){const W=c.width,H=c.height;let cw=W,ch=W*1.25;if(ch>H){ch=H;cw=H/1.25}const o=document.createElement('canvas');o.width=640;o.height=800;o.getContext('2d').drawImage(c,(W-cw)/2,0,cw,ch,0,0,640,800);return o}
/** Colour-key fallback: flood-fill the background from the edges where it is close to the edge colour, feather, then fade the shoulders. */
function colorKey(c){const W=c.width,H=c.height,x=c.getContext('2d'),im=x.getImageData(0,0,W,H),d=im.data;
  const edge=[];for(let i=0;i<W;i+=4){edge.push(i);edge.push((H-1)*W+i)}for(let j=0;j<H*.7;j+=4){edge.push(j*W);edge.push(j*W+W-1)}
  const med=k=>{const v=edge.map(p=>d[p*4+k]).sort((a,b)=>a-b);return v[v.length>>1]};const R=med(0),G=med(1),B=med(2);
  const dist=p=>Math.hypot(d[p*4]-R,d[p*4+1]-G,d[p*4+2]-B),T=46;const bg=new Uint8Array(W*H),q=[];
  for(const p of edge)if(dist(p)<T&&!bg[p]){bg[p]=1;q.push(p)}
  while(q.length){const p=q.pop(),px=p%W,py=(p/W)|0;for(const n of [px>0?p-1:-1,px<W-1?p+1:-1,py>0?p-W:-1,py<H-1?p+W:-1])if(n>=0&&!bg[n]&&dist(n)<T){bg[n]=1;q.push(n)}}
  const out=x.createImageData(W,H);for(let p=0;p<W*H;p++){out.data[p*4]=d[p*4];out.data[p*4+1]=d[p*4+1];out.data[p*4+2]=d[p*4+2];
    let a=bg[p]?0:255;if(!bg[p]){let near=0;const px=p%W,py=(p/W)|0;for(let dy=-2;dy<=2;dy++)for(let dx=-2;dx<=2;dx++){const xx=px+dx,yy=py+dy;if(xx>=0&&yy>=0&&xx<W&&yy<H&&bg[yy*W+xx])near++}a=Math.round(255*(1-near/25*.85))}
    const fade=py=>py>H*.93?Math.max(0,1-(py-H*.93)/(H*.07)):1;out.data[p*4+3]=Math.round(a*fade((p/W)|0))}
  const o=document.createElement('canvas');o.width=W;o.height=H;o.getContext('2d').putImageData(out,0,0);return o}
const toData=(c,type)=>{let u=c.toDataURL(type,.9);if(type==='image/webp'&&!u.startsWith('data:image/webp'))u=c.toDataURL('image/png');return u};
async function processUpload(file,isCut){const msg=$('apMsg');msg.textContent='Reading the image…';
  try{let c=await readImage(file);const alpha=isCut||hasAlpha(c);msg.textContent='Finding the face…';
    const lm=await findFace(onWhite(c));let lmOut=null;
    if(lm){const r=cropToFace(c,lm);c=r.canvas;lmOut=r.lm}else c=fit45(c);
    const flat=onWhite(c);A.up={portrait:toData(flat,'image/jpeg'),landmarks:lmOut};
    if(alpha)A.up.cutout=toData(c,'image/webp');else if($('apKey').checked)A.up.cutout=toData(colorKey(flat),'image/webp');
    const prev=$('apPrev');prev.innerHTML=`<img src="${A.up.portrait}" alt="New portrait">${A.up.cutout?`<img src="${A.up.cutout}" alt="Cut-out preview">`:''}`;
    msg.innerHTML=lmOut?'<span class="av-ok">Face found.</span> The avatar will blink and talk. Save to keep this portrait.':'No face was found, so the avatar will be shown still. A clear, front-facing photo works best.';
  }catch(e){msg.textContent='Could not read that image: '+e.message}}

/* ---------- Voices page ---------- */
function pageVoices(){
  if(!A.data){load();return wait('Voices')}if(A.data.error)return `<h1>Voices</h1><div class="card"><p class="amsg">${E(A.data.error)}</p></div>`;
  const d=A.data,v=d.voice,u=d.usage,n=x=>Number(x||0).toLocaleString();
  const userBox=(c,i)=>`<div class="pick" role="group" aria-label="People with code ${E(c.code||'(new)')}">${d.users.map(us=>`<label><input type="checkbox" name="avCU${i}" value="${E(us.id)}" ${c.users.includes(us.id)?'checked':''}> ${E(us.name)} <span class="hint" style="margin:0">${E(us.role)}</span></label>`).join('')}</div>`;
  const usageRows=Object.keys(u).sort().map(k=>`<tr><td>${E(k)}</td><td class="num">${n(u[k].today&&u[k].today.chars)}</td><td class="num">${n(u[k].today&&u[k].today.lines)}</td><td class="num">${n(u[k].month&&u[k].month.chars)}</td><td class="num">${n(u[k].month&&u[k].month.lines)}</td></tr>`).join('');
  return `<h1>Voices</h1><p class="sub">Free browser voices are always available. Natural ElevenLabs voices cost credits, so you decide who hears them. People cannot turn natural voices on for themselves.</p>
  ${d.status.natural?'':'<div class="card"><p class="amsg" style="margin:0">No ElevenLabs key is set in secrets.php, so everyone hears the free voices whatever you choose here.</p></div>'}
  <form class="card ${d.status.natural?'':'mt'}" id="avVoiceForm"><div class="av-steps">
   <div class="av-step"><h3>Step 1 · Who hears natural voices</h3><fieldset style="border:0;padding:0;margin:0"><legend class="av-sr">Who hears natural voices</legend>
     <label class="inl"><input type="radio" name="avMode" value="off" ${v.mode!=='all'?'checked':''}> Nobody: free voices for everyone, except people with a voice code (Step 2)</label>
     <label class="inl"><input type="radio" name="avMode" value="all" ${v.mode==='all'?'checked':''}> Everyone</label></fieldset></div>
   <div class="av-step"><h3>Step 2 · Special voice codes</h3><p class="hint">A code gives the people you tick natural voices even when Step 1 is Nobody, and lets you see usage for each group.</p>
     <div id="avCodes">${A.codes.map((c,i)=>`<div class="av-coderow" data-i="${i}"><label class="av-sr" for="avCC${i}">Code</label><input type="text" id="avCC${i}" value="${E(c.code)}" placeholder="CODE" maxlength="32" aria-label="Code">
       <input type="text" id="avCL${i}" value="${E(c.label)}" placeholder="Description, e.g. Proposal team pilot" maxlength="160" aria-label="Description">
       <label class="inl"><input type="checkbox" id="avCA${i}" ${c.active?'checked':''}> Active</label><button class="btn sm" type="button" data-av="cdel" data-i="${i}" aria-label="Remove code ${E(c.code)}">Remove</button>${userBox(c,i)}</div>`).join('')||'<p class="hint">No codes yet.</p>'}</div>
     <button class="btn" type="button" data-av="cadd">＋ Add a voice code</button></div>
   <div class="av-step"><h3>Step 3 · Character caps</h3><p class="hint">When a cap is reached everyone falls back to the free voices until the next day or month. 0 means no cap.</p>
     <div class="row2"><label>Characters per day<input type="number" id="avDaily" min="0" step="1000" value="${v.daily}"></label><label>Characters per month<input type="number" id="avMonthly" min="0" step="10000" value="${v.monthly}"></label></div>
     <p class="hint" style="margin:6px 0 0">Used today: ${n(d.usedToday)}${v.daily?` of ${n(v.daily)}`:''} · this month: ${n(d.usedMonth)}${v.monthly?` of ${n(v.monthly)}`:''}</p></div>
   <div><button class="btn pri" type="submit">Save voice settings</button></div></div></form>
  <div class="card mt"><h2>Usage by code</h2>${usageRows?`<div class="scroll"><table class="av-tbl"><thead><tr><th>Code</th><th class="num">Characters today</th><th class="num">Lines today</th><th class="num">Characters this month</th><th class="num">Lines this month</th></tr></thead><tbody>${usageRows}</tbody></table></div>`:'<div class="empty">No natural-voice use yet.</div>'}</div>
  <div class="card mt"><h2>Natural voice per avatar</h2><p class="hint">Voice IDs stay in secrets.php under elevenlabs_voices, looked up by each avatar’s voice key, with “women” and “men” as defaults.</p>
   <table class="av-tbl"><tbody>${d.personas.map(p=>`<tr><td><b>${E(p.name)}</b></td><td>key “${E(p.voiceKey||'—')}”</td><td>${p.naturalVoice?'<span class="av-ok">Natural voice set</span>':'<span class="av-no">Free voice only</span>'}</td></tr>`).join('')}</tbody></table></div>`;
}
function readCodes(){return A.codes.map((c,i)=>({code:($('avCC'+i)||{}).value||'',label:($('avCL'+i)||{}).value||'',active:!!($('avCA'+i)||{}).checked,users:[...document.querySelectorAll(`input[name="avCU${i}"]:checked`)].map(x=>x.value)}))}

/* ---------- events ---------- */
async function save(action,body,msg){try{await Muster.api(action,body);Muster.toast(msg);await load(true);AV.UI.loadConfig()}catch(e){Muster.toast(e.message,true)}}
document.addEventListener('click',e=>{const b=e.target.closest('[data-av]');if(!b||!A.data)return;const a=b.dataset.av,P=A.data.personas||[];
  const order=(i,j)=>{const ids=P.map(p=>p.id);[ids[i],ids[j]]=[ids[j],ids[i]];save('avPersonaOrder',{ids},'Order saved.')};
  const H={padd:()=>personaDlg(null),pedit:()=>personaDlg(P.find(p=>p.id===b.dataset.id)),
    ptoggle:()=>{const p=P.find(x=>x.id===b.dataset.id);save('avPersonaSave',{id:p.id,name:p.name,gender:p.gender,title:p.title,greeting:p.greeting,voiceKey:p.voiceKey,browserVoice:p.browserVoice,active:!p.active},p.active?`${p.name} turned off.`:`${p.name} turned on.`)},
    pup:()=>order(+b.dataset.i,+b.dataset.i-1),pdown:()=>order(+b.dataset.i,+b.dataset.i+1),
    pdel:()=>{if(b.dataset.arm!=='1'){b.dataset.arm='1';b.textContent='Click again to delete';return}Muster.closeDlg();save('avPersonaDelete',{id:b.dataset.id},'Avatar deleted.')},
    cadd:()=>{A.codes=readCodes();A.codes.push({code:'',label:'',active:true,users:[]});Muster.render()},
    cdel:()=>{A.codes=readCodes();A.codes.splice(+b.dataset.i,1);Muster.render()}};
  if(H[a]){e.preventDefault();H[a]()}});
document.addEventListener('change',e=>{if(e.target.id==='apFile'&&e.target.files[0])processUpload(e.target.files[0],false);if(e.target.id==='apCut'&&e.target.files[0])processUpload(e.target.files[0],true)});
document.addEventListener('submit',async e=>{const f=e.target;
  if(f.id==='avEnableForm'){e.preventDefault();const clients={},projects={},defaults={};
    document.querySelectorAll('input[name=avCl]').forEach(x=>clients[x.value]=x.checked);document.querySelectorAll('select.avPm').forEach(x=>projects[x.dataset.p]=x.value);
    document.querySelectorAll('select.avDef').forEach(x=>{if(x.value)defaults[x.dataset.c]=x.value});save('avEnableSave',{clients,projects,defaults},'Saved where the avatar interviewer is on.')}
  if(f.id==='avVoiceForm'){e.preventDefault();A.codes=readCodes();
    save('avVoiceSave',{mode:(f.querySelector('input[name=avMode]:checked')||{}).value,daily:+$('avDaily').value||0,monthly:+$('avMonthly').value||0,codes:A.codes},'Voice settings saved.')}
  if(f.id==='avPersonaForm'){e.preventDefault();const x=A.edit,btn=f.querySelector('button[type=submit]');
    const body={id:x.id,name:$('apName').value,gender:$('apGender').value,title:$('apTitle').value,greeting:$('apGreet').value,voiceKey:$('apVoice').value,browserVoice:$('apBV').value,active:$('apActive').checked};
    if(A.up.portrait){body.portrait=A.up.portrait;body.landmarks=A.up.landmarks||null;if(A.up.cutout)body.cutout=A.up.cutout;else body.clear_cutout=true}
    if(!x.id&&!A.up.portrait)return Muster.toast('Upload a portrait for the new avatar.',true);
    btn.disabled=true;try{await Muster.api('avPersonaSave',body);Muster.closeDlg();Muster.toast(x.id?'Avatar saved.':'Avatar added.');await load(true);AV.UI.loadConfig()}catch(er){Muster.toast(er.message,true);btn.disabled=false}}});


Muster.addPage('avatars','Avatar interviewer','☺',pageAvatars);
Muster.addPage('voices','Voices','♪',pageVoices);
Muster.on('render',p=>{if(p!=='avatars'&&p!=='voices'&&A.data&&!A.loading){A.data=null}});
// a page that was opened directly (#avatars) before this module loaded
if(/^#(avatars|voices)$/.test(location.hash))dispatchEvent(new HashChangeEvent('hashchange'));
else if(Muster.me&&document.getElementById('nav'))Muster.render();
})();
