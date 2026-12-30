'use strict';
function actsChartPoints(candles, interval) {
    const step = {'1m':60000,'15m':900000,'1h':3600000,'1d':86400000}[interval];
    if (!step || !Array.isArray(candles) || candles.length > 100) throw Error('Invalid chart payload');
    let previous = null;
    return candles.map(c => {
        const t=c.open_time_ms;
        if (!Number.isSafeInteger(t) || (previous!==null&&t<=previous)) throw Error('Invalid timestamp');
        const [o,h,l,k,v]=['open','high','low','close','volume'].map(key=>{
            if(typeof c[key]!=='string'||!/^\d+(?:\.\d+)?$/.test(c[key])) throw Error('Invalid decimal');
            return Number(c[key]);
        });
        if (![o,h,l,k,v].every(Number.isFinite)||l<=0||o<l||k<l||h<o||h<k||v<0) throw Error('Invalid candle');
        const point={t,o,h,l,k,v,gap:previous!==null&&t-previous!==step};
        previous=t;return point;
    });
}
function actsDrawCandles(canvas, points) {
    const ctx=canvas.getContext('2d');const w=canvas.width,h=canvas.height;
    ctx.clearRect(0,0,w,h);ctx.fillStyle='#fff';ctx.fillRect(0,0,w,h);
    ctx.font='13px system-ui';ctx.fillStyle='#172645';
    if(!points.length){ctx.fillText('No saved candles',40,45);return;}
    const left=22,right=w-130,top=20,bottom=315,volumeTop=335,volumeBottom=403;
    const lo=Math.min(...points.map(p=>p.l)),hi=Math.max(...points.map(p=>p.h));
    const spread=hi-lo || Math.max(hi*0.005,Number.MIN_VALUE);
    const pad=spread*0.05,min=lo-pad,max=hi+pad+((hi===lo)?spread:0);
    const y=p=>bottom-(p-min)/(max-min)*(bottom-top);
    for(let i=0;i<=4;i++){
        const py=top+(bottom-top)*i/4,price=max-(max-min)*i/4;
        ctx.strokeStyle='#e1e8f5';ctx.beginPath();ctx.moveTo(left,py);ctx.lineTo(right,py);ctx.stroke();
        ctx.fillStyle='#425476';ctx.fillText(price.toPrecision(8),right+8,py+5);
    }
    const dx=(right-left)/points.length,body=Math.max(2,Math.min(20,dx*.62));
    const maxVolume=Math.max(1e-30,...points.map(p=>p.v));
    points.forEach((p,i)=>{
        const x=left+(i+.5)*dx,color=p.k>=p.o?'#087b58':'#b82c40';
        if(p.gap){ctx.strokeStyle='#8d98aa';ctx.setLineDash([4,4]);ctx.beginPath();ctx.moveTo(x-dx/2,top);ctx.lineTo(x-dx/2,volumeBottom);ctx.stroke();ctx.setLineDash([]);}
        ctx.strokeStyle=color;ctx.beginPath();ctx.moveTo(x,y(p.h));ctx.lineTo(x,y(p.l));ctx.stroke();
        ctx.fillStyle=color;ctx.fillRect(x-body/2,Math.min(y(p.o),y(p.k)),body,Math.max(1,Math.abs(y(p.k)-y(p.o))));
        const vh=p.v/maxVolume*(volumeBottom-volumeTop);ctx.globalAlpha=.45;ctx.fillRect(x-body/2,volumeBottom-vh,body,vh);ctx.globalAlpha=1;
    });
    ctx.fillStyle='#425476';ctx.fillText(new Date(points[0].t).toISOString().slice(0,16)+'Z',left,429);
    const last=new Date(points[points.length-1].t).toISOString().slice(0,16)+'Z';
    ctx.fillText(last,right-ctx.measureText(last).width,429);
}
if(typeof module!=='undefined') module.exports={actsChartPoints,actsDrawCandles};
if(typeof document!=='undefined' && document.querySelector('#chart-filters')){
    const form=document.querySelector('#chart-filters'),status=document.querySelector('#chart-status'),summary=document.querySelector('#chart-summary');
    const canvas=document.querySelector('#candles'),body=document.querySelector('#chart-rows');
    let selection={pair:document.querySelector('#chart-pair').value.trim(),interval:document.querySelector('#chart-interval').value},busy=false,lastSelection=null;
    function empty(message){actsDrawCandles(canvas,[]);body.replaceChildren();summary.textContent=message;}
    async function refresh(){
        if(busy||document.hidden)return;
        if(!selection.pair){status.textContent='Select a market pair first.';empty('No saved market pair selected.');return;}
        busy=true;const request={...selection};
        try{
            const url='chart-data.php?'+new URLSearchParams(request);
            const response=await fetch(url,{cache:'no-store',credentials:'same-origin'});
            if(response.status===429){setTimeout(refresh,2200);throw Error('Refresh limited; retry shortly.');}
            if(!response.ok)throw Error('Saved history unavailable.');
            const data=await response.json();
            if(request.pair!==selection.pair||request.interval!==selection.interval)return;
            if(data.pair!==request.pair||data.interval!==request.interval||data.execution_allowed!==false||data.live!==false||
                !['fresh','stale','missing'].includes(data.state))throw Error('Unverified chart response.');
            const points=actsChartPoints(data.candles,data.interval);actsDrawCandles(canvas,points);
            status.textContent=data.state.toUpperCase()+' · '+data.source+' · '+request.pair+' '+request.interval;
            summary.textContent=points.length+' closed candles · '+data.gaps+' gaps · checked '+new Date(data.checked_ms).toISOString();
            const rows=data.candles.slice(-12).reverse().map(c=>{
                const tr=document.createElement('tr');
                for(const val of [new Date(c.open_time_ms).toISOString(),c.open,c.high,c.low,c.close,c.volume]){
                    const td=document.createElement('td');td.textContent=val;tr.append(td);
                }return tr;
            });body.replaceChildren(...rows);lastSelection=request;
        }catch(e){if(request.pair!==selection.pair||request.interval!==selection.interval)return;status.textContent='UNAVAILABLE · '+e.message;
            if(!lastSelection||lastSelection.pair!==request.pair||lastSelection.interval!==request.interval)empty('No verified values for this selection.');
            else summary.textContent='Last displayed values only. Refresh failed; do not treat as fresh.';
        }finally{busy=false;if(request.pair!==selection.pair||request.interval!==selection.interval)setTimeout(refresh,2200);}
    }
    form.addEventListener('submit',e=>{e.preventDefault();selection={pair:document.querySelector('#chart-pair').value.trim().toUpperCase(),interval:document.querySelector('#chart-interval').value};empty('Loading selection…');status.textContent='Loading…';refresh();});
    refresh();setInterval(refresh,15000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
}
