/* Muster avatar interviewer: the interview form's fields.
   Drafts go into the matching textarea, marked "Drafted by avatar, not yet saved". The person can edit any field at any time.
   Nothing here saves anything: saving is Muster's own interview form and its existing Save path. */
(function(){
const D={};          // fieldId -> {draft, value}
let expert=null,skill=null,current='';
const form=()=>document.getElementById('ivForm');
/** The questions the form holds right now, in order. */
function fields(){const f=form();if(!f)return [];
  return [...f.querySelectorAll('textarea[id^="ivA"]')].map(t=>{const l=t.closest('label');return {id:t.id,label:l?[...l.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join(' ').trim():t.id}})}
function badge(t,edited){const l=t.closest('label');if(!l)return;let b=l.querySelector('.av-dbadge');
  if(!b){b=document.createElement('span');b.className='av-dbadge';b.setAttribute('aria-hidden','true');const first=[...l.childNodes].find(n=>n.nodeType===3);l.insertBefore(b,first?first.nextSibling:l.firstChild)}
  b.className='av-dbadge'+(edited?' ed':'');b.textContent=edited?'Edited by you · not yet saved':'Drafted by avatar · not yet saved';
  t.setAttribute('aria-description',edited?'You edited this avatar draft. It is not saved yet.':'Drafted by the avatar. Not saved yet. You can edit it.')}
function paint(id){const t=document.getElementById(id),d=D[id];if(!t||!d)return;if(t.value!==d.value)t.value=d.value;
  const ed=d.value!==d.draft;t.classList.add('av-drafted');t.classList.toggle('av-edited',ed);badge(t,ed)}
function setDraft(id,text){if(!id)return;const prev=D[id];
  // if the person already changed this field by hand, keep their text and only update the draft underneath it
  D[id]={draft:text,value:prev&&prev.value!==prev.draft?prev.value:text};paint(id)}
function setCurrent(id){current=id;const f=form();if(!f)return;f.querySelectorAll('label.av-current').forEach(l=>l.classList.remove('av-current'));
  const t=document.getElementById(id);const l=t&&t.closest('label');if(l){l.classList.add('av-current');
    const r=l.getBoundingClientRect();if(r.top<0||r.bottom>innerHeight)l.scrollIntoView({block:'nearest',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'})}}
function prefill(name,sk){const e=document.getElementById('ivExpert');if(e&&!e.value.trim()){e.value=name;expert=name}else if(e)expert=e.value;
  const s=document.getElementById('ivSkill');skill=s?s.value:sk}
/** After Muster re-renders the page, put drafts and edits back. */
function restore(){Object.keys(D).forEach(paint);const e=document.getElementById('ivExpert');if(e&&expert!==null&&!e.value)e.value=expert;
  const s=document.getElementById('ivSkill');if(s&&skill)s.value=skill;if(current)setCurrent(current)}
function values(){const o={};fields().forEach(f=>{const t=document.getElementById(f.id);o[f.id]=t?t.value:''});return o}
function edited(){return Object.keys(D).filter(k=>D[k].value!==D[k].draft)}
function clear(){for(const k in D){const t=document.getElementById(k);if(t){t.classList.remove('av-drafted','av-edited');t.removeAttribute('aria-description');const b=t.closest('label')&&t.closest('label').querySelector('.av-dbadge');b&&b.remove()}delete D[k]}
  expert=skill=null;current='';const f=form();f&&f.querySelectorAll('label.av-current').forEach(l=>l.classList.remove('av-current'))}
document.addEventListener('input',e=>{const t=e.target;if(!t||!t.id)return;if(D[t.id]){D[t.id].value=t.value;paint(t.id)}
  if(t.id==='ivExpert'&&expert!==null)expert=t.value});
document.addEventListener('change',e=>{if(e.target&&e.target.id==='ivSkill'&&skill!==null)skill=e.target.value});
AV.Fields={fields,setDraft,setCurrent,prefill,restore,values,edited,clear,has:()=>Object.keys(D).length>0,get expert(){const e=document.getElementById('ivExpert');return e?e.value.trim():(expert||'')},get skill(){return skill}};
})();
