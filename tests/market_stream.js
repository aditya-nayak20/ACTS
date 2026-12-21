'use strict';
const assert=require('node:assert/strict');
const {actsStreamChannel,actsStreamDecode,actsStreamAccept,actsStreamConnect,ACTS_SOCKET_URL,ACTS_SOCKET_SRI}=require('../httpdocs/market-stream.js');
const pair='B-BTC_USDT',interval='1m',start=1800000000000;
let now=start+10000;
function event(diff=0,override={}){
    return {event:'candlestick',data:{channel:pair+'_1m',i:interval,t:start,T:start+60000,eT:start+10000+diff,
        o:'10.123456789012345678',h:'12',l:'9',c:'11',v:'1.25',x:false,...override}};
}
assert.equal(actsStreamChannel(pair,'1d'),'B-BTC_USDT_1d');
assert.throws(()=>actsStreamChannel('coindcx','1m'));assert.throws(()=>actsStreamChannel(pair,'5m'));
const first=actsStreamDecode(event(),pair,interval,now);
assert(first&&first.bar.open==='10.123456789012345678'&&!first.closed);
assert.deepEqual(actsStreamDecode(JSON.stringify(event()),pair,interval,now),first);
assert.equal(actsStreamDecode(event(0,{channel:'I-BTC_INR_1m'}),pair,interval,now),null);
assert.equal(actsStreamDecode(event(0,{c:'20'}),pair,interval,now),null);
assert.equal(actsStreamDecode(event(0,{x:true}),pair,interval,now),null);
assert.equal(actsStreamDecode(event(60000),pair,interval,now),null);
assert.equal(actsStreamDecode(event(),pair,interval,now+31000),null);
assert.equal(actsStreamAccept(first,first),false);
assert(ACTS_SOCKET_SRI.startsWith('sha384-'));

let handlers={},manager={},sent=[],states=[],received=[],cleared=0,disconnected=false;
const socket={
    on(n,f){handlers[n]=f;},io:{on(n,f){manager[n]=f;}},emit(n,d){sent.push([n,d]);},
    connect(){},disconnect(){disconnected=true;if(handlers.disconnect)handlers.disconnect();}
};
const ctl=actsStreamConnect((url,options)=>{
    assert.equal(url,ACTS_SOCKET_URL);
    assert.deepEqual(options.transports,['websocket']);assert.equal(options.withCredentials,false);
    assert(!options.auth&&!options.query);return socket;
},pair,interval,{status(s){states.push(s);},candle(c){received.push(c);},clear(){cleared++;}},()=>now);
handlers.connect();
assert.deepEqual(sent,[['join',{channelName:pair+'_1m'}]]);
handlers.candlestick(event());handlers.candlestick(event());assert.equal(received.length,1);
assert.equal(states.at(-1),'FRESH');
now+=31000;ctl.check();assert.equal(states.at(-1),'STALE');assert(cleared>0);
handlers.disconnect();assert.equal(states.at(-1),'DISCONNECTED');manager.reconnect_attempt();assert.equal(states.at(-1),'CONNECTING');
handlers.connect();assert.equal(sent.filter(x=>x[0]==='join').length,2);
const changed=event(31000);handlers.candlestick(changed);assert.equal(received.length,2);
ctl.stop();assert(disconnected);assert.equal(states.at(-1),'OFF');assert.deepEqual(sent.at(-1),['leave',{channelName:pair+'_1m'}]);
handlers.candlestick(changed);assert.equal(received.length,2);
console.log('PASS: public spot channel, exact payload, stale/disconnect/reconnect and opt-out; no credentials or orders.');
