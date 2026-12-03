/* Detect 468-point face meshes in images with the same MediaPipe Face Mesh build the app uses
   (avatar/vendor). Usage:  node tools/avatars/facemesh.js out.json img1.png img2.png ...
   Prints/writes {file: [[x,y,...468 points normalized 0..1], ...faces]} */
const {chromium}=require('playwright');const http=require('http');const fs=require('fs');const path=require('path');
const VENDOR=path.resolve(__dirname,'../../avatar/vendor');
const [out,...imgs]=process.argv.slice(2);
const types={'.js':'text/javascript','.wasm':'application/wasm','.data':'application/octet-stream','.binarypb':'application/octet-stream','.png':'image/png','.jpg':'image/jpeg','.webp':'image/webp','.html':'text/html'};
const srv=http.createServer((q,r)=>{const u=decodeURIComponent(q.url.split('?')[0]);let f;
  if(u==='/'){r.writeHead(200,{'content-type':'text/html'});return r.end('<!doctype html><script src="/v/face_mesh.js"></script>')}
  if(u.startsWith('/v/'))f=path.join(VENDOR,u.slice(3));else if(u.startsWith('/img/'))f=imgs[+u.slice(5)];
  if(!f||!fs.existsSync(f)){r.writeHead(404);return r.end()}r.writeHead(200,{'content-type':types[path.extname(f)]||'application/octet-stream'});fs.createReadStream(f).pipe(r)});
srv.listen(0,async()=>{const port=srv.address().port;const br=await chromium.launch();const p=await br.newPage();
  await p.goto(`http://127.0.0.1:${port}/`);const res={};
  for(let i=0;i<imgs.length;i++){
    res[path.basename(imgs[i])]=await p.evaluate(async src=>{const f=new FaceMesh({locateFile:n=>'/v/'+n});f.setOptions({maxNumFaces:4,refineLandmarks:false,minDetectionConfidence:.3});await f.initialize();
      const im=new Image();im.src=src;await im.decode();const c=document.createElement('canvas');c.width=im.naturalWidth;c.height=im.naturalHeight;c.getContext('2d').drawImage(im,0,0);
      return await new Promise(r=>{f.onResults(o=>r((o.multiFaceLandmarks||[]).map(l=>l.map(p=>[+p.x.toFixed(5),+p.y.toFixed(5)]))));f.send({image:c})})},`/img/${i}`);
    console.log(path.basename(imgs[i]),res[path.basename(imgs[i])].length,'faces')}
  fs.writeFileSync(out,JSON.stringify(res));await br.close();srv.close()});
