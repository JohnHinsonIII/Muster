/* Muster avatar interviewer: what people see. Start button and consent, the avatar dock beside the form (on top on phones,
   with a full-screen talking head), captions, progress, controls, the review step, transcripts and the voice settings. */
(function(){
const E=s=>Muster.ESC(s==null?'':String(s));
const MIC='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>';
const UI={cfg:null,dock:null,stage:null,sessions:{},sessLoading:{},typeOpen:false};
const $=id=>document.getElementById(id);
const canRun=()=>Muster.me&&['admin','leader'].includes(Muster.me.role)&&Muster.S.role!=='learner';
const prefs=()=>AV.Speech.store.get();
const setPref=(k,v)=>{const p=prefs();p[k]=v;AV.Speech.store.set(p)};

async function loadConfig(){try{UI.cfg=await Muster.api('avConfig');AV.Speech.setNatural(UI.cfg.natural);if(['knowledge','account'].includes(Muster.page))Muster.render()}catch(e){UI.cfg=null}}
const enabledHere=pr=>UI.cfg&&pr&&UI.cfg.enabledProjects.includes(pr.id);

/* ---------- Capture knowledge page ---------- */
function knowledge(){
  const pr=Muster.P(),f=$('ivForm');if(!pr||!f)return;const card=f.closest('.card');const on=enabledHere(pr)&&canRun();
  if(on&&!AV.Int.active&&!card.querySelector('.av-start')){
    const d=document.createElement('div');d.className='av-start';
    d.innerHTML=`<button class="btn pri" type="button" data-av="open">${MIC} Start avatar interview</button><p>An AI avatar asks these questions out loud, one at a time, and drafts each answer into the form. You review and approve everything before it is saved. Typing below works as before.</p>`;
    card.insertBefore(d,f)}
  if(AV.Int.active&&AV.Int.state.projectId===pr.id)place();
  AV.Fields.restore();
  if(on||(UI.sessions[pr.id]&&UI.sessions[pr.id].length))transcripts(pr);else if(UI.sessions[pr.id]===undefined&&canRun())loadSessions(pr.id);
}
function place(){
  const f=$('ivForm');if(!f||!UI.dock)return;const card=f.closest('.card'),grid=card.parentElement;
  grid.classList.add('av-grid');[...grid.children].forEach(c=>{if(c!==card&&c!==UI.dock)c.classList.add('av-hidden')});
  if(UI.dock.parentElement!==grid||UI.dock.nextElementSibling!==card)grid.insertBefore(UI.dock,card);
  const s=card.querySelector('.av-start');s&&s.remove();
}
function startDialog(){
  const pr=Muster.P(),cfg=UI.cfg;if(!pr||!cfg)return;
  if(!cfg.personas.length)return Muster.toast('No avatars are active. An administrator can turn one on.',true);
  const def=(cfg.defaults&&cfg.defaults[pr.clientId])||cfg.personas[0].id,sk=$('ivSkill'),P=prefs(),voiceOk=AV.Speech.canSpeak();
  const skills=sk?[...sk.options].map(o=>`<option value="${E(o.value)}" ${o.value===sk.value?'selected':''}>${E(o.textContent)}</option>`).join(''):'';
  Muster.openDlg(`<div class="dlghead"><div><h2>Start an avatar interview</h2><p class="hint" style="margin:0">${E(pr.name)} · ${AV.Fields.fields().length} questions</p></div>${Muster.XBTN}</div>
  <form class="stackf" id="avStartForm">
    <fieldset style="border:0;padding:0;margin:0"><legend class="flabel">Choose your interviewer</legend><div class="av-pick" role="radiogroup">
    ${cfg.personas.map(p=>`<label><input type="radio" name="avPer" value="${E(p.id)}" ${p.id===def?'checked':''}><img src="${E(p.thumb)}" alt="" loading="lazy"><b>${E(p.name)}</b><small class="hint" style="margin:0">${E(p.title)}</small></label>`).join('')}</div></fieldset>
    ${skills?`<label>Skill this interview covers<select id="avSkill">${skills}</select></label>`:''}
    <fieldset style="border:0;padding:0;margin:0"><legend class="flabel">How do you want to answer?</legend>
      <label class="inl"><input type="radio" name="avMode" value="voice" ${!P.typed&&voiceOk?'checked':''} ${voiceOk?'':'disabled'}> Talk and listen: the avatar speaks and you answer out loud${AV.Speech.canListen()?'':' (this browser can’t hear speech, so you will type)'}</label>
      <label class="inl"><input type="radio" name="avMode" value="typed" ${P.typed||!voiceOk?'checked':''}> Typed only: no sound and no microphone; read the questions and type</label></fieldset>
    <div class="note" style="margin:0"><b>Before you start</b><ul style="margin:6px 0 0;padding-left:18px;font-size:13.5px">
      <li>The avatar is an AI${cfg.ai?' (Claude)':' interviewer'}. It asks the questions in order, at most one follow-up each.</li>
      <li>What you say is turned into text in your browser. Muster keeps a text transcript of this interview; audio is never recorded or stored.</li>
      <li>The avatar only uses this project’s information and documents you are allowed to see.</li>
      <li>Answers are drafted into the form marked “not yet saved”. Nothing is saved until you review it and press Approve and save.</li></ul></div>
    <label class="inl"><input type="checkbox" id="avConsent" required> I understand and agree to start the avatar interview.</label>
    <div class="row-form"><button class="btn pri" type="submit">Start interview</button><button class="btn" type="button" data-act="dlgclose">Cancel</button></div>
  </form>`);
}
async function startFromDialog(f){
  const per=UI.cfg.personas.find(p=>p.id===(f.querySelector('input[name=avPer]:checked')||{}).value);if(!per)return Muster.toast('Choose an avatar.',true);
  const mode=(f.querySelector('input[name=avMode]:checked')||{}).value||'typed';const sk=$('avSkill'),ivs=$('ivSkill');
  if(sk&&ivs){ivs.value=sk.value}
  const btn=f.querySelector('button[type=submit]');btn.disabled=true;btn.textContent='Starting…';
  try{Muster.closeDlg();await AV.Int.start({persona:per,mode,projectId:Muster.P().id,skill:ivs?ivs.value:'',skillName:ivs?ivs.options[ivs.selectedIndex].textContent:''})}
  catch(e){Muster.toast(e.message,true);teardown()}
}

/* ---------- the dock ---------- */
function mount(){
  const st=AV.Int.state,p=st.persona,typed=st.mode==='typed';
  if(!UI.dock){UI.dock=document.createElement('section');UI.dock.id='avDock';UI.dock.className='card av-dock';}
  UI.typeOpen=typed;
  UI.dock.setAttribute('aria-label','Avatar interviewer');
  UI.dock.innerHTML=`<div class="av-stage" id="avStage"><canvas id="avCanvas" role="img" aria-label="${E(p.name)}, the AI interviewer"></canvas>
    <span class="av-badgest" id="avPhase" data-p="idle"><i></i><span>Ready</span></span>
    <button class="av-fs" type="button" data-av="full" aria-pressed="false" aria-label="Full-screen talking head" title="Full screen">⤢</button>
    <div class="av-who"><b>${E(p.name)}</b> · AI interviewer${typed?' · typed only':''}</div></div>
  <div class="av-prog"><span id="avProg">Starting…</span><div class="progress" aria-hidden="true"><div id="avBar" style="width:0"></div></div></div>
  <div class="av-cap" id="avCap" role="status" aria-live="polite"></div>
  <div class="av-heard" id="avHeard" aria-live="polite"></div>
  <div class="av-err" id="avNote" role="alert" hidden></div>
  <div class="av-recap" id="avRecap" hidden></div>
  <div class="av-ctl" id="avCtl1">
    ${typed?'':`<button class="btn" type="button" data-av="stop">■ Stop</button><button class="btn pri" type="button" data-av="asknow" id="avAsk">${MIC} Ask now</button><button class="btn live" type="button" data-av="done" id="avDone" hidden>✓ Done talking</button>`}
    <button class="btn" type="button" data-av="repeat">↻ Repeat</button><button class="btn" type="button" data-av="skip">Skip ›</button><button class="btn" type="button" data-av="back">‹ Go back</button>
  </div>
  <form class="av-type" id="avTypeForm" ${UI.typeOpen?'':'hidden'}><label for="avTypeIn" class="flabel" style="margin:0">Type your answer</label><textarea id="avTypeIn" rows="3" placeholder="Type your answer, then press Send (Ctrl+Enter)"></textarea><div class="row"><button class="btn pri" type="submit">Send answer</button></div></form>
  <div class="av-ctl2"><div class="av-ctl">
    ${typed?'':`<button class="btn sm" type="button" data-av="typetoggle" aria-pressed="${UI.typeOpen}" id="avTypeBtn">⌨ Type instead</button>`}
    <button class="btn sm" type="button" data-av="pause" id="avPause">❚❚ Pause</button><button class="btn sm" type="button" data-av="finish">Finish early</button></div>
    <div class="av-ctl"><label class="inl" style="font-size:13px"><input type="checkbox" id="avCapChk" ${prefs().captions?'checked':''}> Captions</label><button class="btn sm" type="button" data-av="end">End interview</button></div></div>`;
  place();
  if(UI.stage)UI.stage.stop();
  UI.stage=new AV.Stage($('avCanvas'));UI.stage.still=typed;AV.Speech.attach(UI.stage);
  UI.stage.load(p).catch(()=>note('The avatar picture could not load. The interview still works.'));UI.stage.start();
  applyCaptions();
}
function setPhase(ph){const el=$('avPhase');if(!el)return;el.dataset.p=ph;el.querySelector('span').textContent={speaking:'Speaking',listening:'Listening… answer now',thinking:'Thinking…',paused:'Paused',idle:'Ready'}[ph]||'Ready';
  UI.stage&&UI.stage.setState(ph==='speaking'?'speaking':ph);const ask=$('avAsk'),done=$('avDone');if(ask&&done){done.hidden=ph!=='listening';ask.hidden=ph==='listening'}}
function caption(t){const c=$('avCap');if(c)c.textContent=t;note('')}
function heard(t,interim,final){const h=$('avHeard');if(!h)return;h.innerHTML=t?(interim||final?`<b>You:</b> ${E(t)}${interim?' …':''}`:E(t)):''}
function note(t){const n=$('avNote');if(!n)return;n.hidden=!t;n.textContent=t||''}
function progress(i,n){const p=$('avProg'),b=$('avBar');if(p)p.textContent=`Question ${Math.min(i+1,n)} of ${n}`;if(b)b.style.width=Math.round(100*Math.min(i+1,n)/Math.max(1,n))+'%'}
function paused(on){const b=$('avPause');if(b){b.textContent=on?'▶ Resume':'❚❚ Pause';b.dataset.av=on?'resume':'pause'}setPhase(on?'paused':'idle')}
function focusType(){const f=$('avTypeForm');if(!f)return;f.hidden=false;UI.typeOpen=true;const b=$('avTypeBtn');b&&b.setAttribute('aria-pressed','true');const t=$('avTypeIn');if(t&&document.activeElement!==t&&!document.activeElement.closest?.('#ivForm'))t.focus({preventScroll:true})}
function applyCaptions(){const c=$('avCap');if(c)c.classList.toggle('av-sr',!prefs().captions)}
function showRecap(list){const r=$('avRecap');if(!r)return;const cur=AV.Fields.values();
  r.hidden=false;r.innerHTML=`<h3>Review and approve</h3><p class="av-note">Read each drafted answer in the form and change anything you like. Nothing is saved until you press Approve and save.</p>
  <ol>${list.map(q=>{const v=(cur[q.fieldId]||'').trim();return `<li>${E(q.label)} <span class="pill ${v?'q-mastery':'q-un'}">${v?(v!==q.draft&&q.draft?'Edited':'Drafted'):'No answer'}</span></li>`}).join('')}</ol>
  <button class="btn pri" type="button" data-av="approve">✓ Approve and save</button>`;
  $('avCtl1')&&$('avCtl1').querySelectorAll('[data-av=skip],[data-av=asknow],[data-av=stop]').forEach(b=>b.disabled=true)}
function hideRecap(){const r=$('avRecap');if(r){r.hidden=true;r.innerHTML=''}$('avCtl1')&&$('avCtl1').querySelectorAll('button').forEach(b=>b.disabled=false)}
function full(on){if(!UI.dock)return;UI.dock.classList.toggle('av-full',on);document.body.classList.toggle('av-lock',on);const b=UI.dock.querySelector('[data-av=full]');if(b){b.setAttribute('aria-pressed',String(on));b.textContent=on?'✕':'⤢';b.setAttribute('aria-label',on?'Leave full screen':'Full-screen talking head')}}
function teardown(){full(false);if(UI.stage){UI.stage.stop();UI.stage=null}AV.Speech.attach(null);
  if(UI.dock){const grid=UI.dock.parentElement;UI.dock.remove();if(grid){grid.classList.remove('av-grid');[...grid.children].forEach(c=>c.classList.remove('av-hidden'))}}
  if(Muster.page==='knowledge')knowledge()}

/* ---------- transcripts ---------- */
async function loadSessions(pid){if(UI.sessLoading[pid])return;UI.sessLoading[pid]=1;
  try{const j=await Muster.api('avSessions',{projectId:pid});UI.sessions[pid]=j.sessions}catch(e){UI.sessions[pid]=[]}finally{UI.sessLoading[pid]=0}
  if(Muster.page==='knowledge'&&Muster.P()&&Muster.P().id===pid){const old=$('avTrans');old&&old.remove();knowledge()}}
function refreshTranscripts(){const pr=Muster.P();if(pr){delete UI.sessions[pr.id];loadSessions(pr.id)}}
const STATUS={active:'In progress',paused:'Paused',recap:'Awaiting approval',approved:'Approved',saved:'Saved',stopped:'Stopped'};
function transcripts(pr){
  if($('avTrans'))return;const list=UI.sessions[pr.id];if(list===undefined){loadSessions(pr.id);return}
  const main=$('main'),last=[...main.children].pop();const c=document.createElement('div');c.className='card mt';c.id='avTrans';
  c.innerHTML=`<h2>Avatar interview transcripts</h2><p class="hint">Text transcripts of avatar interviews on this project${Muster.me.role==='admin'||Muster.S.role!=='learner'?'':' that you ran'}. No audio is kept.</p>`+
   (list.length?`<div class="scroll"><table class="stack av-tlist"><thead><tr><th>Started</th><th>Skill</th><th>Expert</th><th>Avatar</th><th>Status</th><th></th></tr></thead><tbody>${list.map(s=>`<tr>
     <td data-l="Started">${E(new Date(s.started).toLocaleString(undefined,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'}))}</td><td data-l="Skill"><b>${E(s.skill)}</b></td><td data-l="Expert">${E(s.expert)}${s.by!==s.expert?`<div class="hint" style="margin:0">Run by ${E(s.by)}</div>`:''}</td>
     <td data-l="Avatar">${E(s.persona)}</td><td data-l="Status"><span class="pill ${s.status==='saved'?'q-mastery':s.status==='stopped'?'q-un':'q-doubt'}">${E(STATUS[s.status]||s.status)}</span> <span class="hint">${s.answers} answer${s.answers===1?'':'s'}</span></td>
     <td data-l=""><button class="btn sm" type="button" data-av="tview" data-id="${E(s.id)}">View</button><a class="btn sm" href="?avdl=${encodeURIComponent(s.id)}&amp;fmt=txt" download>TXT</a><a class="btn sm" href="?avdl=${encodeURIComponent(s.id)}&amp;fmt=pdf" download>PDF</a></td></tr>`).join('')}</tbody></table></div>`
   :'<div class="empty">No avatar interviews on this project yet.</div>');
  main.appendChild(c);
}
async function viewTranscript(id){try{const j=await Muster.api('avTranscript',{sessionId:id});
  const body=j.lines.map(([st,t])=>st==='h'?`<h4>${E(t)}</h4>`:st==='gap'?'':`<div class="${st}">${E(t)}</div>`).join('');
  Muster.openDlg(`<div class="dlghead"><h2>Avatar interview transcript</h2>${Muster.XBTN}</div><div class="av-trans">${body}</div>
   <div class="row-form mt"><a class="btn" href="?avdl=${encodeURIComponent(id)}&amp;fmt=txt" download>Download TXT</a><a class="btn" href="?avdl=${encodeURIComponent(id)}&amp;fmt=pdf" download>Download PDF</a></div>`)}
  catch(e){Muster.toast(e.message,true)}}

/* ---------- My account: voice and device settings ---------- */
function voiceOpts(sel){return `<option value="">Automatic (matches the avatar)</option>`+AV.Speech.freeVoices().map(v=>`<option value="${E(v.name)}" ${v.name===sel?'selected':''}>${E(v.name)} (${E(v.lang)})</option>`).join('')}
async function accountCard(){
  const main=$('main');if(!main||$('avSet'))return;const P=prefs(),nat=UI.cfg&&UI.cfg.natural;
  const c=document.createElement('div');c.className='card mt';c.id='avSet';
  c.innerHTML=`<h2>Avatar interviewer: voice and devices</h2><p class="hint">These settings stay on this device and browser.</p><div class="av-set">
   <p class="av-note" style="font-size:13.5px"><b>Natural voices:</b> ${nat?'<span class="av-ok">On</span>, turned on for you by an administrator. If a natural voice fails or the allowance runs out, the free voice is used.':'<span class="av-no">Off</span>. The free voices built into your browser are used. Only an administrator can turn natural voices on.'}</p>
   <div class="row2"><label>Free voice for women avatars<select id="avVoiceF">${voiceOpts(P.voiceF)}</select></label><label>Free voice for men avatars<select id="avVoiceM">${voiceOpts(P.voiceM)}</select></label></div>
   <div class="row-form"><button class="btn" type="button" data-av="vtest" data-g="f">▶ Test women’s voice</button><button class="btn" type="button" data-av="vtest" data-g="m">▶ Test men’s voice</button><span class="hint" id="avVRes" style="margin:0" aria-live="polite"></span></div>
   <div class="row2"><label>Microphone<select id="avMic"><option value="">System default</option></select></label><label>Speaker<select id="avSpk" ${AV.Speech.canPickSpeaker()?'':'disabled'}><option value="">System default</option></select></label></div>
   <div><button class="btn" type="button" data-av="mtest" id="avMBtn">🎙 Test microphone</button><div class="av-meter" aria-hidden="true"><div id="avMeter"></div></div></div>
   <p class="av-note">Speech-to-text listens on your device’s default microphone; the meter checks the one chosen here. Speaker choice applies only to natural voices: free voices always play through your device’s default speaker.${AV.Speech.canPickSpeaker()?'':' This browser cannot send sound to a chosen speaker.'}${AV.Speech.isTouchApple?' On iPhone and iPad, turn off silent mode if you cannot hear the free voices.':''}</p>
   <label class="inl"><input type="checkbox" id="avCapPref" ${P.captions?'checked':''}> Show captions of what the avatar says</label>
   <label class="inl"><input type="checkbox" id="avTypedPref" ${P.typed?'checked':''}> Start interviews in typed-only mode (no sound or microphone)</label></div>`;
  main.appendChild(c);fillDevices();
}
async function fillDevices(){const {mics,spks}=await AV.Speech.devices(),P=prefs();
  const fill=(id,list,sel,lab)=>{const s=$(id);if(!s)return;s.innerHTML='<option value="">System default</option>'+list.filter(d=>d.deviceId&&d.deviceId!=='default'&&d.deviceId!=='communications').map((d,i)=>`<option value="${E(d.deviceId)}" ${d.deviceId===sel?'selected':''}>${E(d.label||lab+' '+(i+1))}</option>`).join('')};
  fill('avMic',mics,P.mic,'Microphone');fill('avSpk',spks,P.spk,'Speaker')}
document.addEventListener('av:voices',()=>{if(Muster.page==='account'&&$('avSet')){const P=prefs();$('avVoiceF').innerHTML=voiceOpts(P.voiceF);$('avVoiceM').innerHTML=voiceOpts(P.voiceM)}});

/* ---------- events ---------- */
document.addEventListener('click',async e=>{const b=e.target.closest('[data-av]');if(!b)return;const a=b.dataset.av,C=AV.Int.ctl;
  const H={open:startDialog,stop:C.stop,asknow:C.asknow,done:C.done,repeat:C.repeat,skip:C.skip,back:C.back,pause:C.pause,resume:C.resume,finish:C.finish,approve:C.approve,
    end:()=>{if(b.dataset.arm!=='1'){b.dataset.arm='1';b.textContent='Click again to end';setTimeout(()=>{if(b.isConnected){b.dataset.arm='';b.textContent='End interview'}},3500);return}C.end()},
    full:()=>full(!UI.dock.classList.contains('av-full')),
    typetoggle:()=>{const f=$('avTypeForm');UI.typeOpen=f.hidden;f.hidden=!f.hidden;b.setAttribute('aria-pressed',String(!f.hidden));if(!f.hidden){C.stop();$('avTypeIn').focus()}},
    tview:()=>viewTranscript(b.dataset.id),
    vtest:()=>{const g=b.dataset.g,r=$('avVRes');AV.Speech.unlock();r.textContent='Playing…';const per={id:'test',gender:g,browserVoice:''};const nat=AV.Speech.natural;AV.Speech.setNatural(false);
      AV.Speech.speak('Hello. This is how I will sound when I ask your interview questions.',per).then(x=>{AV.Speech.setNatural(nat);r.textContent=x==='done'?'If you heard that, the free voice works.':x==='failed'?'No sound played. Check your volume and speaker.':''})},
    mtest:async()=>{if(b.dataset.on==='1'){AV.Speech.releaseMeter();b.dataset.on='';b.textContent='🎙 Test microphone';$('avMeter').style.width='0';return}
      try{await AV.Speech.startMeter($('avMic').value,l=>{const m=$('avMeter');if(m)m.style.width=Math.round(l*100)+'%';else AV.Speech.releaseMeter()});b.dataset.on='1';b.textContent='■ Stop test';fillDevices()}
      catch(er){Muster.toast(er.name==='NotAllowedError'?'The microphone is blocked for this site. Allow it in your browser’s site settings.':'Could not open that microphone.',true)}}};
  if(H[a]){e.preventDefault();H[a]()}});
document.addEventListener('submit',e=>{const f=e.target;if(f.id==='avStartForm'){e.preventDefault();startFromDialog(f)}
  if(f.id==='avTypeForm'){e.preventDefault();const t=$('avTypeIn');const v=t.value;t.value='';AV.Int.ctl.type(v)}});
document.addEventListener('keydown',e=>{if(e.target&&e.target.id==='avTypeIn'&&e.key==='Enter'&&(e.ctrlKey||e.metaKey)){e.preventDefault();$('avTypeForm').requestSubmit()}
  if(e.key==='Escape'&&UI.dock&&UI.dock.classList.contains('av-full')&&!document.querySelector('dialog[open]'))full(false)});
document.addEventListener('change',e=>{const t=e.target,id=t.id;
  if(id==='avCapChk'||id==='avCapPref'){setPref('captions',t.checked);applyCaptions()}
  if(id==='avTypedPref')setPref('typed',t.checked);
  if(id==='avVoiceF')setPref('voiceF',t.value);if(id==='avVoiceM')setPref('voiceM',t.value);
  if(id==='avMic')setPref('mic',t.value);
  if(id==='avSpk'){setPref('spk',t.value);AV.Speech.setSpeaker(t.value)}});

Muster.on('render',page=>{
  const st=AV.Int.state,pr=Muster.P();
  if(AV.Int.active&&st.status==='active'&&(page!=='knowledge'||!pr||pr.id!==st.projectId))AV.Int.ctl.pause();   // leaving the page pauses the interview
  if(page!=='knowledge')AV.Speech.releaseMeter();
  if(page==='knowledge')knowledge();
  if(page==='account')accountCard();
});
Muster.on('api',(a,data)=>{if(a==='bootstrap')loadConfig();if(a==='interviewSave'&&!AV.Int.active){AV.Fields.clear();refreshTranscripts()}});
Muster.on('boot',loadConfig);
AV.UI={mount,setPhase,caption,heard,note,progress,paused,focusType,showRecap,hideRecap,teardown,refreshTranscripts,loadConfig,get cfg(){return UI.cfg}};
if(Muster.me)loadConfig();
})();
