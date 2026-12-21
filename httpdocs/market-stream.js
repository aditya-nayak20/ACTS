'use strict';
const ACTS_SOCKET_URL='wss://stream-spot.coindcx.com';
const ACTS_SOCKET_CDN='https://cdn.socket.io/4.8.4/socket.io.min.js';
const ACTS_SOCKET_SRI='sha384-fBrXvbDtHoeKWJ/hcA6M+YGueiDW+h45I7V6F2kD1S8bOkrF9rZYPLVkCR6BLR/1';
const ACTS_STREAM_MAX_AGE=30000;
function actsStreamChannel(pair,interval){
    if(typeof pair!=='string'||!(/^[A-Z0-9]{1,12}-[A-Z0-9]{1,24}_(INR|USDT)$/).test(pair)||
        !['1m','15m','1h','1d'].includes(interval))throw Error('Invalid public channel');
    return pair+'_'+interval;
}
function actsStreamDecode(message,pair,interval,now){
    const channel=actsStreamChannel(pair,interval);
    if(typeof message==='string'){if(message.length>16384)return null;try{message=JSON.parse(message);}catch{return null;}}
    if(!message||typeof message!=='object'||message.event!=='candlestick')return null;
    let data=message.data;
    if(typeof data==='string'){if(data.length>16384)return null;try{data=JSON.parse(data);}catch{return null;}}
    if(!data||typeof data!=='object'||Array.isArray(data)||data.channel!==channel||data.i!==interval||typeof data.x!=='boolean')return null;
    const step={'1m':60000,'15m':900000,'1h':3600000,'1d':86400000}[interval];
    if(![data.t,data.T,data.eT,now].every(Number.isSafeInteger)||data.t<1000000000000||
        data.T!==data.t+step||data.eT<data.t||data.eT>now+5000||now-data.eT>ACTS_STREAM_MAX_AGE||
        (data.x&&data.eT<data.T)||(!data.x&&data.eT>data.T+5000))return null;
    const bar={open_time_ms:data.t};
    for(const [target,key] of Object.entries({open:'o',high:'h',low:'l',close:'c',volume:'v'})){
        const val=data[key];
        if(typeof val!=='string'||!(/^(0|[1-9][0-9]{0,29})(\.[0-9]{1,18})?$/).test(val))return null;
        bar[target]=val;
    }
    const canon=s=>{const [i,f='']=s.split('.');return i.padStart(30,'0')+'.'+f.padEnd(18,'0');};
    const [o,h,l,c]=[bar.open,bar.high,bar.low,bar.close].map(canon);
    if(l===canon('0')||o<l||c<l||o>h||c>h)return null;
    return {bar,event_ms:data.eT,closed:data.x,pair,interval};
}
function actsStreamAccept(previous,next){
    if(!next)return false;
    if(!previous)return true;
    if(next.bar.open_time_ms<previous.bar.open_time_ms||next.event_ms<=previous.event_ms)return false;
    if(next.bar.open_time_ms===previous.bar.open_time_ms&&previous.closed)return false;
    return true;
}
// Injectable Socket.IO client factory and clock for deterministic tests without exchange calls.
function actsStreamConnect(factory,pair,interval,callbacks,clock=Date.now){
    const channel=actsStreamChannel(pair,interval);
    const socket=factory(ACTS_SOCKET_URL,{transports:['websocket'],autoConnect:false,reconnection:true,
        reconnectionAttempts:8,reconnectionDelay:1000,reconnectionDelayMax:15000,timeout:10000,forceNew:true,withCredentials:false});
    let active=true,connected=false,last=null,joinedAt=0;
    socket.on('connect',()=>{
        if(!active)return;
        connected=true;last=null;joinedAt=clock();callbacks.status('WAITING','Connected; awaiting a verified candle.');
        socket.emit('join',{channelName:channel});
    });
    socket.on('candlestick',message=>{
        if(!active||!connected)return;
        const next=actsStreamDecode(message,pair,interval,clock());
        if(!actsStreamAccept(last,next))return;
        last=next;callbacks.candle(next);callbacks.status('FRESH','Public spot data received.');
    });
    const lost=()=>{
        if(!active)return;
        connected=false;last=null;callbacks.clear();
        callbacks.status('DISCONNECTED','Connection lost; retrying when possible.');
    };
    socket.on('disconnect',lost);socket.on('connect_error',lost);
    if(socket.io&&typeof socket.io.on==='function'){
        socket.io.on('reconnect_attempt',()=>{if(active)callbacks.status('CONNECTING','Reconnecting public feed…');});
        socket.io.on('reconnect_failed',()=>{if(active)callbacks.status('DISCONNECTED','Retry limit reached. Stop and restart to try again.');});
    }
    callbacks.status('CONNECTING','Connecting to CoinDCX public spot…');socket.connect();
    return {
        check(){
            if(active&&connected&&clock()-(last?last.event_ms:joinedAt)>ACTS_STREAM_MAX_AGE){
                callbacks.clear();callbacks.status('STALE','No recent verified public candle.');
            }
        },
        stop(){
            if(!active)return;active=false;
            if(connected)socket.emit('leave',{channelName:channel});
            socket.disconnect();connected=false;last=null;callbacks.clear();callbacks.status('OFF','No live connection.');
        }
    };
}
if(typeof module!=='undefined')module.exports={actsStreamChannel,actsStreamDecode,actsStreamAccept,actsStreamConnect,ACTS_SOCKET_URL,ACTS_SOCKET_SRI};
if(typeof document!=='undefined'){
    const start=document.querySelector('#stream-start'),stop=document.querySelector('#stream-stop'),status=document.querySelector('#stream-status');
    const price=document.querySelector('#stream-price'),details=document.querySelector('#stream-details'),canvas=document.querySelector('#stream-candle');
    let controller=null,requested=false,generation=0,loading=null;
    const callbacks={
        status(state,info){status.textContent=state+' · '+info;},
        clear(){price.textContent='No verified live candle.';details.textContent='';actsDrawCandles(canvas,[]);},
        candle(next){
            const bar=next.bar;
            price.textContent=next.pair+' '+next.interval+' · '+(next.closed?'Closed':'Forming')+' candle close: '+bar.close;
            details.textContent='Open '+bar.open+' · High '+bar.high+' · Low '+bar.low+' · Volume '+bar.volume+
                ' · event '+new Date(next.event_ms).toISOString();
            actsDrawCandles(canvas,actsChartPoints([bar],next.interval));
        }
    };
    function client(){
        if(typeof window.io==='function')return Promise.resolve(window.io);
        if(loading)return loading;
        loading=new Promise((resolve,reject)=>{
            const el=document.createElement('script');el.src=ACTS_SOCKET_CDN;el.integrity=ACTS_SOCKET_SRI;
            el.crossOrigin='anonymous';el.referrerPolicy='no-referrer';
            el.onload=()=>typeof window.io==='function'?resolve(window.io):reject(Error('Client unavailable'));
            el.onerror=()=>reject(Error('Socket client could not be loaded or verified'));
            document.head.append(el);
        }).catch(e=>{loading=null;throw e;});
        return loading;
    }
    function shutdown(){generation++;if(controller){controller.stop();controller=null;}callbacks.clear();}
    async function begin(){
        shutdown();const current=generation;callbacks.status('CONNECTING','Loading verified Socket.IO client…');
        const pair=document.querySelector('#chart-pair').value.trim().toUpperCase(),interval=document.querySelector('#chart-interval').value;
        try{
            actsStreamChannel(pair,interval);const io=await client();
            if(!requested||current!==generation)return;
            controller=actsStreamConnect(io,pair,interval,callbacks);
        }catch(e){if(current===generation){callbacks.status('UNAVAILABLE',e.message);requested=false;start.disabled=false;stop.disabled=true;}}
    }
    start.addEventListener('click',()=>{requested=true;start.disabled=true;stop.disabled=false;begin();});
    stop.addEventListener('click',()=>{requested=false;shutdown();start.disabled=false;stop.disabled=true;callbacks.status('OFF','No live connection.');});
    document.querySelector('#chart-filters').addEventListener('submit',()=>{if(requested)begin();});
    window.addEventListener('pagehide',()=>{requested=false;shutdown();start.disabled=false;stop.disabled=true;});
    setInterval(()=>{if(controller)controller.check();},1000);callbacks.clear();
}
