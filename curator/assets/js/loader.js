/* Muster Content Curator: loader. index.php adds this one script tag; it loads the module's styles and scripts.
   Every file carries the release version so a deploy never serves stale copies. pdf.js loads later, only when a PDF is curated. */
(function(){
  if(!window.Muster)return;   // not a Muster page
  const me=document.currentScript,v=((me&&me.src)||'').split('?v=')[1]||String(Date.now()),base='curator/';
  window.CUX={version:v,base,url:f=>base+f+(f.includes('?')?'&':'?')+'v='+v};
  const l=document.createElement('link');l.rel='stylesheet';l.href=CUX.url('assets/css/curator.css');document.head.appendChild(l);
  ['assets/js/curator.js','assets/js/admin.js'].forEach(f=>{const s=document.createElement('script');s.src=CUX.url(f);s.async=false;document.head.appendChild(s)});
})();
