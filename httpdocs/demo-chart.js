'use strict';
(()=>{
    const form=document.querySelector('#demo-chart-form');if(!form)return;
    const plan=document.querySelector('#demo-chart-plan'),interval=document.querySelector('#demo-chart-interval'),
        status=document.querySelector('#demo-chart-status'),summary=document.querySelector('#demo-chart-summary'),
        canvas=document.querySelector('#demo-chart-candles'),rows=document.querySelector('#demo-chart-rows');
    let busy=false,version=0;
    const clear=()=>{actsDrawCandles(canvas,[]);rows.replaceChildren();summary.textContent='No verified candles.';};
    async function refresh(){
        if(busy||document.hidden)return;
        busy=true;const v=version,option=plan.selectedOptions[0],id=Number(option.value),tf=interval.value;
        try{
            const r=await fetch('demo-chart-data.php?'+new URLSearchParams({plan_id:id,interval:tf}),{cache:'no-store',credentials:'same-origin'});
            if(!r.ok)throw Error('Exchange response unavailable ('+r.status+').');
            const d=await r.json();if(v!==version)return;
            if(d.plan_id!==id||d.provider!==option.dataset.provider||d.symbol!==option.dataset.symbol||d.interval!==tf||
                d.execution_allowed!==false||d.live!==false||!['fresh','stale','missing'].includes(d.state))throw Error('Unverified response.');
            const points=actsChartPoints(d.candles,tf);actsDrawCandles(canvas,points);
            status.textContent=d.state.toUpperCase()+' · '+d.provider+' · '+d.symbol+' · '+tf;
            summary.textContent=points.length+' closed candles · '+d.gaps+' gaps · checked '+new Date(d.checked_ms).toISOString();
            rows.replaceChildren(...d.candles.slice(-12).reverse().map(c=>{
                const tr=document.createElement('tr');
                for(const val of [new Date(c.open_time_ms).toISOString(),c.open,c.high,c.low,c.close,c.volume]){
                    const td=document.createElement('td');td.textContent=val;tr.append(td);
                }return tr;
            }));
        }catch(e){if(v===version){clear();status.textContent='UNAVAILABLE · '+e.message;}}
        finally{busy=false;if(v!==version)setTimeout(refresh,5000);}
    }
    form.addEventListener('submit',e=>{e.preventDefault();version++;clear();status.textContent='Loading…';refresh();});
    refresh();setInterval(refresh,15000);
})();
