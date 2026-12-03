/* Muster avatar interviewer: loader. Index.php adds this one script tag; it loads the module's styles and scripts.
   Every file carries the release version so a deploy never serves stale copies (cache-busting). */
(function(){
  if(!window.Muster)return;   // not a Muster page
  const me=document.currentScript,v=((me&&me.src)||'').split('?v=')[1]||String(Date.now()),base='avatar/';
  window.AV={version:v,base,url:f=>base+f+(f.includes('?')?'&':'?')+'v='+v};
  const l=document.createElement('link');l.rel='stylesheet';l.href=AV.url('assets/css/avatar.css');document.head.appendChild(l);
  ['vendor/delaunator.min.js','assets/js/stage.js','assets/js/speech.js','assets/js/fields.js','assets/js/interviewer.js','assets/js/ui.js','admin/admin.js']
    .forEach(f=>{const s=document.createElement('script');s.src=AV.url(f);s.async=false;document.head.appendChild(s)});
})();
