/* Muster avatar interviewer: the talking head.
   Portraits are cut-outs with 468 precomputed face landmarks. Eyelids blink with a small triangle-mesh warp;
   the mouth opens with a column warp along the line between the lips (the Face to Face rig, adapted). */
(function(){
const IUP=[78,191,80,81,82,13,312,311,310,415,308],ILO=[308,324,318,402,317,14,87,178,88,95,78];
const ULID=[[246,161,160,159,158,157,173],[466,388,387,386,385,384,398]],LLID=[[7,163,144,145,153,154,155],[249,390,373,374,380,381,382]],CREASE=[[247,30,29,27,28,56,190],[467,260,259,257,258,286,414]];
const cache={};
function buildRig(src,lm,W,H){
  const r={src,W,H,pts:null};if(!lm||!window.Delaunator)return r;
  const F=lm.map(p=>[p[0]*W,p[1]*H]);
  let x0=1e9,x1=-1e9,y0=1e9,y1=-1e9;for(const [x,y] of F){x0=Math.min(x0,x);x1=Math.max(x1,x);y0=Math.min(y0,y);y1=Math.max(y1,y)}
  const cx=(x0+x1)/2,cy=(y0+y1)/2,rw=(x1-x0)*.85,rh=(y1-y0)*.85,ring=[];
  for(let i=0;i<20;i++){const t=i/20*2*Math.PI;ring.push([cx+Math.cos(t)*rw,cy+Math.sin(t)*rh])}
  const pts=[...F,...ring,[0,0],[W/2,0],[W,0],[W,H/2],[W,H],[W/2,H],[0,H],[0,H/2]].map(([x,y])=>[Math.max(0,Math.min(W,x)),Math.max(0,Math.min(H,y))]);
  const bdy=new Float32Array(pts.length);
  for(let s=0;s<2;s++)ULID[s].forEach((u,j)=>{const g=F[LLID[s][j]][1]-F[u][1];bdy[u]=g*.9;bdy[CREASE[s][j]]=g*.35});
  const T=Delaunator.from(pts).triangles,tris=[];
  for(let i=0;i<T.length;i+=3){const t=[T[i],T[i+1],T[i+2]];if(t.some(v=>bdy[v]>0))tris.push(t)}
  const line=ids=>ids.map(i=>F[i]).sort((a,b)=>a[0]-b[0]);
  const up=line(IUP),lo=line(ILO),L=F[78][0]<F[308][0]?F[78]:F[308],Rr=F[78][0]<F[308][0]?F[308]:F[78];
  const interp=(arr,x)=>{if(x<=arr[0][0])return arr[0][1];if(x>=arr[arr.length-1][0])return arr[arr.length-1][1];for(let i=1;i<arr.length;i++)if(x<=arr[i][0]){const [ax,ay]=arr[i-1],[bx,by]=arr[i];return ay+(by-ay)*(x-ax)/Math.max(1e-3,bx-ax)}return arr[arr.length-1][1]};
  const mouthY=(F[13][1]+F[14][1])/2,chin=F[152][1],span=Math.max(4,chin-mouthY),mcx=(L[0]+Rr[0])/2,mw=Math.max(4,(Rr[0]-L[0])/2);
  const openMouth=(F[14][1]-F[13][1])/span>.08;
  const yTop=Math.max(0,Math.min(F[0][1],F[37][1],F[267][1])-span*.35),yBot=Math.min(H-1,chin+span*.6);
  return Object.assign(r,{pts,bdy,tris,openMouth,span,mw,mcx,yTop,yBot,chin,mu:x=>interp(up,x),ml:x=>interp(lo,x),jaw:span*(openMouth?.13:.21)});
}
class Stage{
  constructor(canvas){this.c=canvas;this.x=canvas.getContext('2d');this.rig=null;this.state='idle';this.open=0;this.round=0;this.roundT=0;this.blink=0;
    this.nextBlink=performance.now()+2200;this.sylNext=0;this.sylT=0;this.wordAt=0;this.audio=null;this.env=null;this.lastLoud=0;this.lastDraw=0;this.lastAm=0;this.running=false;
    this.reduce=matchMedia('(prefers-reduced-motion: reduce)').matches;this.still=false;this.key=''}
  async load(p){
    const key=p.id+'|'+p.image;this.key=key;this.rig=null;
    if(!cache[key])cache[key]=(async()=>{
      const img=new Image();img.decoding='async';img.src=p.image;await img.decode();
      const sc=Math.min(1,760/Math.max(img.naturalWidth,img.naturalHeight)),W=Math.round(img.naturalWidth*sc),H=Math.round(img.naturalHeight*sc);
      const src=document.createElement('canvas');src.width=W;src.height=H;src.getContext('2d').drawImage(img,0,0,W,H);
      let lm=null;if(p.landmarks){try{const r=await fetch(p.landmarks,{credentials:'same-origin'});if(r.ok)lm=await r.json()}catch(e){}}
      return buildRig(src,Array.isArray(lm)&&lm.length===468?lm:null,W,H)})();
    try{const r=await cache[key];if(this.key!==key)return;this.rig=r;this.c.width=r.W;this.c.height=r.H;this.c.parentElement&&this.c.parentElement.classList.toggle('flat',!p.cutout);this.draw(0,0)}
    catch(e){delete cache[key];throw e}
  }
  setState(s){this.state=s;if(s!=='speaking'){this.audio=null;this.env=null}}
  word(){this.wordAt=performance.now();this.sylNext=0}
  useAudio(a,env){this.audio=a;this.env=env}
  start(){if(this.running)return;this.running=true;const f=t=>{if(!this.running)return;this.frame(t);requestAnimationFrame(f)};requestAnimationFrame(f)}
  stop(){this.running=false}
  drawTri(img,s0,s1,s2,d0,d1,d2){const ax=this.x;
    const [x0,y0]=s0,[x1,y1]=s1,[x2,y2]=s2,[u0,v0]=d0,[u1,v1]=d1,[u2,v2]=d2;const den=x0*(y1-y2)+x1*(y2-y0)+x2*(y0-y1);if(!den)return;
    const A=(u0*(y1-y2)+u1*(y2-y0)+u2*(y0-y1))/den,B=(u0*(x2-x1)+u1*(x0-x2)+u2*(x1-x0))/den,C=(u0*(x1*y2-x2*y1)+u1*(x2*y0-x0*y2)+u2*(x0*y1-x1*y0))/den;
    const D=(v0*(y1-y2)+v1*(y2-y0)+v2*(y0-y1))/den,E=(v0*(x2-x1)+v1*(x0-x2)+v2*(x1-x0))/den,F=(v0*(x1*y2-x2*y1)+v1*(x2*y0-x0*y2)+v2*(x0*y1-x1*y0))/den;
    const cx=(u0+u1+u2)/3,cy=(v0+v1+v2)/3,e=([px,py])=>{const dx=px-cx,dy=py-cy,l=Math.hypot(dx,dy)||1;return [px+dx/l*.7,py+dy/l*.7]};
    ax.save();ax.beginPath();const a=e(d0),b=e(d1),c=e(d2);ax.moveTo(a[0],a[1]);ax.lineTo(b[0],b[1]);ax.lineTo(c[0],c[1]);ax.closePath();ax.clip();ax.transform(A,D,B,E,C,F);
    const sx=Math.max(0,Math.floor(Math.min(x0,x1,x2))-2),sy=Math.max(0,Math.floor(Math.min(y0,y1,y2))-2),sw=Math.min(img.width-sx,Math.ceil(Math.max(x0,x1,x2))+2-sx),sh=Math.min(img.height-sy,Math.ceil(Math.max(y0,y1,y2))+2-sy);
    if(sw>0&&sh>0)ax.drawImage(img,sx,sy,sw,sh,sx,sy,sw,sh);ax.restore()}
  draw(a,b){const rig=this.rig,ax=this.x;if(!rig)return;ax.clearRect(0,0,rig.W,rig.H);ax.drawImage(rig.src,0,0);
    if(!rig.pts||(a<.01&&b<.01))return;const {pts,bdy}=rig;
    if(b>.01){const d=pts.map(([x,y],i)=>[x,y+bdy[i]*b]);for(const t of rig.tris)this.drawTri(rig.src,pts[t[0]],pts[t[1]],pts[t[2]],d[t[0]],d[t[1]],d[t[2]])}
    if(a<.01)return;
    const J=a*rig.jaw,rnd=this.round*Math.min(1,a*1.6),mw=rig.mw*(1-.22*rnd),reach=1.35*mw,{mcx,yTop,yBot,chin,span}=rig,img=rig.src,STEP=2;
    const D=x=>{const h=Math.abs(x-mcx)/reach;if(h>=1)return 0;return J*(1+.18*rnd)*Math.pow(Math.cos(h*Math.PI/2),1.15)};
    const U=x=>{const h=Math.abs(x-mcx)/mw;return h>=1?0:D(x)*.14};
    const xs=[];for(let x=Math.floor(mcx-reach);x<=Math.ceil(mcx+reach);x+=STEP)xs.push(x);
    if(!rig.openMouth){const top=x=>rig.mu(x)-U(x),bot=x=>rig.ml(x)+D(x);
      ax.save();ax.beginPath();xs.forEach((x,k)=>k?ax.lineTo(x,top(x)):ax.moveTo(x,top(x)));for(let k=xs.length-1;k>=0;k--)ax.lineTo(xs[k],bot(xs[k]));ax.closePath();
      const gy=(top(mcx)+bot(mcx))/2,g=ax.createRadialGradient(mcx,gy,0,mcx,gy,mw);g.addColorStop(0,'#160505');g.addColorStop(.75,'#3b1012');g.addColorStop(1,'#62282a');ax.fillStyle=g;ax.fill();ax.clip();
      const gap=bot(mcx)-top(mcx),th=Math.min(gap*.3,span*.06),tw=mw*.72;
      if(gap>1.5){ax.beginPath();let first=true;for(const x of xs){if(Math.abs(x-mcx)>tw)continue;const y=top(x)-1;first?(ax.moveTo(x,y),first=false):ax.lineTo(x,y)}
        for(let k=xs.length-1;k>=0;k--){const x=xs[k];if(Math.abs(x-mcx)>tw)continue;const e=Math.abs(x-mcx)/tw;ax.lineTo(x,top(x)+th*(1-e*e*.8))}ax.closePath();
        const tg=ax.createLinearGradient(0,top(mcx),0,top(mcx)+th);tg.addColorStop(0,'rgba(120,100,92,.55)');tg.addColorStop(.35,'rgba(214,204,188,.78)');tg.addColorStop(1,'rgba(176,164,148,.6)');ax.fillStyle=tg;ax.fill()}
      if(gap>span*.1){ax.fillStyle='rgba(150,60,62,.5)';ax.beginPath();ax.ellipse(mcx,bot(mcx)-gap*.1,mw*.5,gap*.2,0,0,Math.PI*2);ax.fill()}
      ax.restore()}
    for(const x of xs){const sx=Math.max(0,x),dd=D(x),uu=U(x);if(dd<.05)continue;
      const mu=rig.mu(x),ml=rig.openMouth?rig.ml(x):mu,cy=Math.max(ml+2,chin);
      ax.drawImage(img,sx,yTop,STEP,mu-yTop,sx,yTop,STEP+.6,mu-uu-yTop);
      if(rig.openMouth&&ml>mu)ax.drawImage(img,sx,mu,STEP,ml-mu,sx,mu-uu,STEP+.6,ml-mu+uu+dd);
      ax.drawImage(img,sx,ml,STEP,cy-ml,sx,ml+dd,STEP+.6,cy-ml-.3*dd);
      ax.drawImage(img,sx,cy,STEP,yBot-cy,sx,cy+.7*dd,STEP+.6,yBot-cy-.7*dd)}
  }
  level(){const a=this.audio,e=this.env;if(!a||!e)return -1;return (e[Math.floor(a.currentTime/e.step)]||0)}
  frame(now){
    let target=0;const lv=this.level();
    if(this.state==='speaking'&&!this.still){
      if(lv>=0){const v=lv/(this.env.norm||.1);target=Math.min(1,Math.pow(Math.max(0,v-.08)/.92,.8)*1.05);if(lv>.012)this.lastLoud=now;
        if(now>this.sylNext){this.sylNext=now+120+Math.random()*120;if(Math.random()<.45)this.roundT=Math.random()<.35?.8+Math.random()*.2:Math.random()*.35}}
      else{if(now>this.sylNext){const inWord=!this.wordAt||now-this.wordAt<420;
          this.sylT=Math.random()<.16?.06:inWord?.35+Math.random()*.6:.12+Math.random()*.2;this.sylNext=now+85+Math.random()*95;
          if(Math.random()<.45)this.roundT=Math.random()<.35?.8+Math.random()*.2:Math.random()*.35}
        target=this.sylT}
    }else this.roundT=0;
    this.open+=(target-this.open)*(target>this.open?.55:.3);this.round+=(this.roundT-this.round)*.18;
    if(now>this.nextBlink){this.blink=1;this.nextBlink=now+2200+Math.random()*3000}this.blink=Math.max(0,this.blink-.12);
    const bAmt=Math.sin(Math.min(1,this.blink)*Math.PI),talking=this.state==='speaking'&&(lv<0||now-this.lastLoud<260),am=this.open*(talking?1:.3);
    if(now-this.lastDraw>32||(am<.01&&bAmt<.01&&this.lastAm>=.01)){this.lastDraw=now;this.lastAm=am+bAmt;this.draw(am,bAmt)}
    if(!this.reduce){const lean=this.state==='listening'?1.03:1;this.c.style.transform=`scale(${lean+.006*Math.sin(now/900)}) rotate(${Math.sin(now/1700)*.6}deg)`}
  }
}
AV.Stage=Stage;
})();
