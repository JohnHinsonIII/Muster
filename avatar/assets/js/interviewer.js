/* Muster avatar interviewer: runs one interview. The server decides the order of questions and validates every AI turn;
   this file speaks the lines, listens, shows drafts, and hands the approved answers to Muster's own Save. */
(function(){
const I={s:null,persona:null,mode:'voice',status:'idle',phase:'idle',last:'',index:0,total:0,projectId:'',busy:false,pendingSave:false,listener:null};
async function call(action,data){return Muster.api(action,data)}
function setPhase(p){I.phase=p;AV.UI.setPhase(p)}

async function start({persona,mode,projectId,skill,skillName}){
  AV.Speech.unlock();
  const fields=AV.Fields.fields();if(!fields.length)throw new Error('The interview form has no questions.');
  AV.Fields.prefill(Muster.me.name,skill);
  const j=await call('avStart',{projectId,personaId:persona.id,mode,skill,skillName,expert:AV.Fields.expert,fields,consent:true});
  Object.assign(I,{s:j.sessionId,persona,mode,status:'active',index:j.index,total:j.total,projectId,pendingSave:false});
  AV.UI.mount();AV.UI.progress(I.index,I.total);AV.Fields.setCurrent(j.fieldId);
  say(j.say,true);
}
/** Say a line (or just show it in typed-only mode), then listen if this is a question. */
async function say(text,thenListen){
  I.last=text;AV.UI.caption(text);AV.UI.heard('');
  if(I.mode==='typed'||!AV.Speech.canSpeak()){setPhase('idle');AV.UI.focusType();return}
  setPhase('speaking');
  const r=await AV.Speech.speak(text,I.persona);
  if(r==='stopped')return;
  if(r==='failed')AV.UI.note('The voice did not play. Check your volume'+(AV.Speech.isTouchApple?' and turn off silent mode':'')+', or read the caption and type your answer.');
  if(thenListen&&I.status==='active')listen();else setPhase('idle');
}
function listen(){
  if(I.status!=='active')return;
  if(I.mode==='typed'||!AV.Speech.canListen()){setPhase('idle');if(!AV.Speech.canListen())AV.UI.note('This browser cannot turn speech into text. Type your answer below.');AV.UI.focusType();return}
  AV.Speech.stopSpeaking();setPhase('listening');AV.UI.heard('');
  I.listener=AV.Speech.listen({
    onInterim:t=>AV.UI.heard(t,true),
    onFinal:t=>{I.listener=null;send('answer',t)},
    onNothing:()=>{I.listener=null;setPhase('idle');AV.UI.heard('I didn’t hear anything. Press Ask now to answer by voice, or type your answer.')},
    onError:e=>{I.listener=null;setPhase('idle');AV.UI.note(e==='not-allowed'||e==='service-not-allowed'?'The microphone is blocked for this site. Allow it in your browser’s site settings, or type your answer.':e==='audio-capture'?'No microphone was found. Type your answer instead.':'Listening could not start. Type your answer instead.');AV.UI.focusType()}});
}
async function send(action,text){
  if(!I.s||I.busy)return;I.busy=true;AV.Speech.stopListening();AV.Speech.stopSpeaking();
  if(action==='answer')AV.UI.heard(text,false,true);
  setPhase('thinking');
  try{const j=await call('avTurn',{sessionId:I.s,action,text:text||''});handle(j)}
  catch(e){setPhase('idle');AV.UI.note(e.message)}
  finally{I.busy=false}
}
function handle(j){
  if(j.draftField)AV.Fields.setDraft(j.draftField,j.draft||'');
  if(j.kind==='repeat'){say(I.last,true);return}
  I.index=j.index;I.total=j.total;AV.UI.progress(I.index,I.total);
  if(j.kind==='recap'){I.status='recap';AV.Fields.setCurrent('');AV.UI.showRecap(j.recap||[]);say(j.say,false);return}
  I.status='active';AV.UI.hideRecap();AV.Fields.setCurrent(j.fieldId);say(j.say,true);
}
const ctl={
  stop(){AV.Speech.stopSpeaking();AV.Speech.stopListening();I.listener=null;setPhase('idle')},
  asknow(){if(I.status==='paused')return ctl.resume();if(I.status!=='active')return;listen()},
  done(){if(I.listener)I.listener.finish()},
  skip(){if(I.status==='active')send('skip')},
  repeat(){if(I.last){AV.Speech.stopListening();say(I.last,I.status==='active')}},
  back(){if(I.status==='active'||I.status==='recap')send('back')},
  finish(){if(I.status==='active')send('finish')},
  async pause(){if(I.status!=='active')return;ctl.stop();I.status='paused';AV.UI.paused(true);try{await call('avState',{sessionId:I.s,status:'paused'})}catch(e){}},
  async resume(){if(I.status!=='paused')return;try{const j=await call('avState',{sessionId:I.s,status:'active'});I.status=j.status==='recap'?'recap':'active'}catch(e){AV.UI.note(e.message);return}AV.UI.paused(false);say(I.last,I.status==='active')},
  async end(){ctl.stop();const sid=I.s;I.s=null;I.status='idle';if(sid){try{await call('avState',{sessionId:sid,status:'stopped'})}catch(e){}}
    AV.UI.teardown();Muster.toast(AV.Fields.has()?'Interview stopped. The drafts are still in the form and are not saved.':'Interview stopped.')},
  type(text){text=(text||'').trim();if(!text)return;if(I.status==='paused'){I.status='active';AV.UI.paused(false);call('avState',{sessionId:I.s,status:'active'}).catch(()=>{})}
    if(I.status!=='active')return AV.UI.note('The interview is finished. Edit the drafts in the form, then press Approve and save.');send('answer',text)},
  /** The person approves: record approvals and edits, then save through Muster's existing interview form (no second save path). */
  async approve(){
    if(!AV.Fields.expert){AV.UI.note('Add the expert’s name and role at the top of the form before saving.');const e=document.getElementById('ivExpert');e&&e.focus();return}
    const vals=AV.Fields.values();if(!Object.values(vals).some(v=>v.trim())){AV.UI.note('There is nothing to save yet.');return}
    ctl.stop();
    try{await call('avApprove',{sessionId:I.s,fields:vals,expert:AV.Fields.expert})}catch(e){AV.UI.note(e.message);return}
    I.pendingSave=true;const f=document.getElementById('ivForm');
    if(f&&f.requestSubmit)f.requestSubmit();else if(f)f.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
  }
};
// Muster's own save finished: link the transcript to the saved interview, then close the interviewer.
Muster.on('api',(action,data,j)=>{
  if(action!=='interviewSave'||!I.pendingSave||!I.s)return;
  const sid=I.s;I.pendingSave=false;I.s=null;I.status='idle';
  call('avLink',{sessionId:sid,docId:j.id}).catch(()=>{}).finally(()=>AV.UI.refreshTranscripts());
  AV.Fields.clear();AV.UI.teardown();setTimeout(()=>Muster.toast('Interview approved and saved. The transcript is kept with it.'),400);
});
AV.Int={start,ctl,get active(){return !!I.s},get state(){return I}};
})();
