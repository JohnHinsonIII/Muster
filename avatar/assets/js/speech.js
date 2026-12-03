/* Muster avatar interviewer: speaking and listening.
   Free voices come from the browser, matched to the avatar (Albert is never used; Eddy en-US is the fallback).
   Natural voices come through Muster's server relay only when an admin has turned them on for this person.
   Lessons from Face to Face: no interrupt-by-speaking (Stop and Ask now buttons instead); on iPhone and iPad let go of the
   microphone and switch the audio session to playback before a free-voice reply; unlock audio on the first tap;
   fall back to the free voice whenever a natural voice fails; never show provider errors. Audio is never recorded or stored. */
(function(){
const BADV=/^albert\b/i;
const FEM=/\bfemale\b|samantha|victoria|karen|moira|tessa|zira|\baria\b|jenny|google us english|serena|allison|\bava\b|emma|michelle|libby|sonia|natasha|clara|hazel|susan|linda|heather|catherine|kate|fiona|veena|nicky|joanna|salli|kimberly|ivy|jessa|ana\b/i,
      MAL=/(^|[^e])\bmale\b|daniel|\balex\b|fred|david|\bguy\b|aaron|\btom\b|rishi|evan|nathan|mark|george|james|richard|ryan|brian|andrew|christopher|eric|roger|steffan|william|thomas|oliver|arthur|gordon|lee\b|matthew|joey|justin|reed|ralph|albert|eddy/i;
const isTouchApple=/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
const PKEY='muster_avatar_prefs';
const store={get(){try{return Object.assign({voiceF:'',voiceM:'',mic:'',spk:'',captions:true,typed:false},JSON.parse(localStorage.getItem(PKEY)||'{}'))}catch(e){return {voiceF:'',voiceM:'',mic:'',spk:'',captions:true,typed:false}}},
  set(p){try{localStorage.setItem(PKEY,JSON.stringify(p))}catch(e){}}};
const audio=new Audio();audio.preload='auto';
let voices=[],ctx=null,unlocked=false,gen=0,curUtt=null,lastCancel=0,naturalOn=false,naturalFails=0,stage=null;

function loadVoices(){voices='speechSynthesis' in window?speechSynthesis.getVoices():[];return voices}
if('speechSynthesis' in window){loadVoices();speechSynthesis.addEventListener?.('voiceschanged',()=>{loadVoices();document.dispatchEvent(new Event('av:voices'))})}
setInterval(()=>{try{if(speechSynthesis.speaking&&!speechSynthesis.paused)speechSynthesis.resume()}catch(e){}},5000);   // Chrome pauses long speech

const eddy=()=>voices.find(v=>/^eddy\b/i.test(v.name)&&/^en[-_]US/i.test(v.lang))||voices.find(v=>/^eddy\b/i.test(v.name)&&/^en/i.test(v.lang))||null;
function autoVoice0(list,g){const en=list.filter(v=>/^en/i.test(v.lang)),loc=en.filter(v=>v.localService);const re=g==='m'?MAL:FEM,no=g==='m'?FEM:MAL;
  const fits=v=>re.test(v.name)&&!no.test(v.name),notOpp=v=>!no.test(v.name);
  return loc.find(fits)||en.find(fits)||loc.find(notOpp)||en.find(notOpp)||loc[0]||en[0]||null}
/** The free voice for an avatar: the person's own choice for that gender, then the avatar's preferred voice, then a gender match. */
function pickVoice(persona){
  if(!voices.length)loadVoices();const g=persona&&persona.gender==='m'?'m':'f',P=store.get();
  const byName=n=>n&&!BADV.test(n)?voices.find(v=>v.name===n):null;
  let v=byName(g==='m'?P.voiceM:P.voiceF)||byName(persona&&persona.browserVoice)||autoVoice0(voices.filter(x=>!BADV.test(x.name)),g);
  if(!v||BADV.test(v.name))v=eddy()||null;
  return v;
}
function freeVoices(){if(!voices.length)loadVoices();return voices.filter(v=>!BADV.test(v.name))}

function ensureCtx(){try{if(!ctx)ctx=new (window.AudioContext||window.webkitAudioContext)();if(ctx.state==='suspended')ctx.resume()}catch(e){}}
function setSession(t){try{if(navigator.audioSession&&navigator.audioSession.type!==t)navigator.audioSession.type=t}catch(e){}}
function playbackSession(){if(isTouchApple){releaseMeter();setSession('playback')}}
function recordSession(){if(isTouchApple)setSession('auto')}
function unlock(){if(unlocked)return;unlocked=true;ensureCtx();
  if(isTouchApple){try{const u=new SpeechSynthesisUtterance(' ');u.volume=0;speechSynthesis.speak(u)}catch(e){}}
  try{if(!audio.src){audio.muted=true;const p=audio.play();if(p)p.catch(()=>{}).finally(()=>{audio.pause();audio.muted=false})}}catch(e){audio.muted=false}}
document.addEventListener('pointerdown',unlock,{once:true,capture:true});document.addEventListener('keydown',unlock,{once:true,capture:true});
async function setSpeaker(id){if(!audio.setSinkId)return false;try{await audio.setSinkId(id||'');return true}catch(e){try{await audio.setSinkId('')}catch(_){}return false}}
setSpeaker(store.get().spk);

async function envelope(blob){try{ensureCtx();const c=ctx||new (window.AudioContext||window.webkitAudioContext)();const buf=await c.decodeAudioData(await blob.arrayBuffer());
  const step=.02,d=buf.getChannelData(0),n=Math.floor(buf.sampleRate*step),out=new Float32Array(Math.ceil(d.length/n));
  for(let i=0;i<out.length;i++){let s=0;const e=Math.min(d.length,(i+1)*n);for(let k=i*n;k<e;k+=4)s+=d[k]*d[k];out[i]=Math.sqrt(s/((e-i*n)/4||1))}
  const srt=Array.from(out).filter(v=>v>.004).sort((x,y)=>x-y);out.norm=srt.length?Math.max(.02,srt[Math.floor(srt.length*.9)]):.1;out.step=step;return out}catch(e){return null}}

/** Natural voice audio from the server relay, or null (then the free voice is used). The browser never sees a key or voice ID. */
async function naturalBlob(text,persona){
  if(!naturalOn)return null;
  try{const r=await fetch('?api=avTts',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF':Muster.csrf},body:JSON.stringify({personaId:persona.id,text})});
    if(r.ok&&/audio/.test(r.headers.get('content-type')||'')){naturalFails=0;return await r.blob()}
    if(r.status===403||r.status===404)naturalOn=false;else if(++naturalFails>=2)naturalOn=false;   // switched off, out of allowance, or failing: free voice for the rest of the visit
  }catch(e){if(++naturalFails>=2)naturalOn=false}
  return null;
}
function cancelSpeech(){try{speechSynthesis.cancel()}catch(e){}lastCancel=performance.now()}
function speakFree(text,persona,my,onStart){return new Promise(res=>{
  if(!('speechSynthesis' in window))return res(false);
  const v=pickVoice(persona);
  const go=(useVoice,attempt)=>{
    if(my!==gen)return res(false);
    const u=new SpeechSynthesisUtterance(text);if(useVoice&&v){u.voice=v;u.lang=v.lang}else u.lang=navigator.language||'en-US';u.rate=1;u.pitch=1;u.volume=1;
    u.onboundary=()=>stage&&stage.word();
    let started=false,done=false;const fin=ok=>{if(done)return;done=true;clearTimeout(t1);clearTimeout(t2);res(ok)};
    u.onstart=()=>{started=true;onStart()};u.onend=()=>fin(true);
    u.onerror=e=>{if(e.error==='interrupted'||e.error==='canceled')fin(true);else if(!started&&attempt===0){done=true;clearTimeout(t1);clearTimeout(t2);cancelSpeech();setTimeout(()=>go(false,1),150)}else fin(started)};
    const t1=setTimeout(()=>{if(started||done)return;done=true;clearTimeout(t2);cancelSpeech();if(attempt===0)setTimeout(()=>go(false,1),200);else res(false)},2500);
    const t2=setTimeout(()=>{if(!done){cancelSpeech();fin(true)}},4000+text.length*110);
    curUtt=u;speechSynthesis.speak(u)};
  const wait=Math.max(0,140-(performance.now()-lastCancel));
  if(speechSynthesis.speaking&&!curUtt){cancelSpeech();setTimeout(()=>go(true,0),160)}else setTimeout(()=>go(true,0),wait);
})}
/** Speak one line. Resolves 'done', 'stopped' or 'failed'. */
async function speak(text,persona,{onStart}={}){
  stopSpeaking();const my=++gen;ensureCtx();
  const started=()=>{if(my===gen){stage&&stage.setState('speaking');onStart&&onStart()}};
  // split long lines into sentences so the free voices don't stall
  const parts=text.match(/[^.!?]+[.!?]+["')\]]*\s*|[^.!?]+$/g)||[text];
  for(const part of parts.map(s=>s.trim()).filter(Boolean)){
    if(my!==gen)return 'stopped';
    const blob=await naturalBlob(part,persona);if(my!==gen)return 'stopped';
    if(blob){const env=await envelope(blob);if(my!==gen)return 'stopped';
      const url=URL.createObjectURL(blob);audio.src=url;
      const ok=await new Promise(res=>{audio.onended=()=>res(true);audio.onerror=()=>res(false);audio.play().then(()=>{started();stage&&stage.useAudio(audio,env)}).catch(()=>res(false))});
      URL.revokeObjectURL(url);if(my!==gen)return 'stopped';if(ok)continue;
      naturalOn=false;   // the natural voice failed: the free voice says this line and the rest
    }
    playbackSession();const ok=await speakFree(part,persona,my,started);curUtt=null;
    if(my!==gen)return 'stopped';if(!ok){stage&&stage.setState('idle');return 'failed'}
  }
  if(my===gen)stage&&stage.setState('idle');
  return my===gen?'done':'stopped';
}
function stopSpeaking(){gen++;curUtt=null;try{audio.pause()}catch(e){}if('speechSynthesis' in window&&(speechSynthesis.speaking||speechSynthesis.pending))cancelSpeech();stage&&stage.setState('idle')}

/* ---------- listening (browser speech recognition; words become text, sound is never kept) ---------- */
let rec=null,recSeq=0;
/** Start listening. Calls onInterim(text) while words arrive and onFinal(text) after a pause or finish(); onNothing() if nothing was heard. */
function listen({onInterim,onFinal,onNothing,onError,pauseMs=1600}){
  stopListening();
  if(!SR){onError&&onError('unsupported');return null}
  recordSession();
  const seq=++recSeq;let text='',interim='',silT=0,startAt=performance.now(),heard=false,ended=false;
  const finish=()=>{if(ended||seq!==recSeq)return;ended=true;clearTimeout(silT);recSeq++;try{r&&r.stop()}catch(e){}const t=(text+' '+interim).replace(/\s+/g,' ').trim();if(t)onFinal(t);else onNothing&&onNothing()};
  let r=null;
  const make=()=>{const x=new SR();x.lang=navigator.language||'en-US';x.interimResults=true;x.continuous=true;
    x.onresult=e=>{if(seq!==recSeq)return;let it='';for(let i=e.resultIndex;i<e.results.length;i++){const z=e.results[i];if(z.isFinal)text+=z[0].transcript+' ';else it+=z[0].transcript}
      interim=it;heard=true;onInterim&&onInterim((text+' '+it).replace(/\s+/g,' ').trim());clearTimeout(silT);silT=setTimeout(finish,pauseMs)};
    x.onerror=e=>{if(seq!==recSeq)return;if(e.error==='no-speech'||e.error==='aborted')return;
      if(e.error==='not-allowed'||e.error==='service-not-allowed'||e.error==='audio-capture'){ended=true;recSeq++;onError&&onError(e.error)}};
    x.onend=()=>{if(seq!==recSeq||ended)return;
      if(heard&&(text+interim).trim()){finish();return}
      if(performance.now()-startAt<25000){try{r=make();r.start()}catch(e){finish()}}   // Chrome stops after a short silence: keep listening for a while
      else finish()};
    return x};
  try{r=make();r.start()}catch(e){onError&&onError('start');return null}
  rec={finish,abort:()=>{ended=true;recSeq++;clearTimeout(silT);try{r&&r.abort()}catch(e){}}};
  return rec;
}
function stopListening(){if(rec){const r=rec;rec=null;r.abort()}}

/* ---------- microphone level meter (Settings only; speech recognition itself uses the default microphone) ---------- */
let meterStream=null,meterAn=null,meterRaf=0;
async function startMeter(deviceId,onLevel){
  releaseMeter();ensureCtx();
  meterStream=await navigator.mediaDevices.getUserMedia({audio:{deviceId:deviceId?{exact:deviceId}:undefined,echoCancellation:true,noiseSuppression:true}});
  const s=ctx.createMediaStreamSource(meterStream);meterAn=ctx.createAnalyser();meterAn.fftSize=1024;s.connect(meterAn);const b=new Float32Array(1024);
  const tick=()=>{if(!meterAn)return;meterAn.getFloatTimeDomainData(b);let q=0;for(let i=0;i<b.length;i++)q+=b[i]*b[i];onLevel(Math.min(1,Math.sqrt(q/b.length)/.12));meterRaf=requestAnimationFrame(tick)};tick();
}
function releaseMeter(){cancelAnimationFrame(meterRaf);if(meterStream){meterStream.getTracks().forEach(t=>t.stop());meterStream=null}meterAn=null}
async function devices(){try{const d=await navigator.mediaDevices.enumerateDevices();return {mics:d.filter(x=>x.kind==='audioinput'),spks:d.filter(x=>x.kind==='audiooutput')}}catch(e){return {mics:[],spks:[]}}}

AV.Speech={speak,stopSpeaking,listen,stopListening,pickVoice,freeVoices,store,setSpeaker,startMeter,releaseMeter,devices,unlock,
  canListen:()=>!!SR,canSpeak:()=>'speechSynthesis' in window,canPickSpeaker:()=>!!audio.setSinkId,isTouchApple,
  setNatural:on=>{naturalOn=!!on;naturalFails=0},get natural(){return naturalOn},attach:s=>{stage=s}};
})();
