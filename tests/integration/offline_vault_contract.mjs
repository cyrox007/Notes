import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import vm from 'node:vm';
const source = readFileSync(new URL('../../assets/js/offline-vault.js',import.meta.url),'utf8');
// Настоящий Web Crypto, модель атомарных транзакций IndexedDB и ответов HTTP.
let head=null, chain=Promise.resolve(), scope='a'.repeat(64), http=200, network=true, failPut=false;
const db={createObjectStore(){},close(){},transaction(){
    const tx={error:null,aborted:false, abort(){this.aborted=true;}, objectStore(){return {
        get(){const req={};chain=chain.then(()=>new Promise(resolve=>setImmediate(()=>{
            req.result=structuredClone(head);req.onsuccess();
            if(tx.aborted)tx.onabort();else{if(tx.staged!==undefined)head=structuredClone(tx.staged);tx.oncomplete();}resolve();
        })));return req;},
        put(value){if(failPut)throw Object.assign(new Error('quota'),{code:'quota'});tx.staged=structuredClone(value);}
    };}};return tx;
}};
const idb={open(){const req={result:db};setImmediate(()=>req.onsuccess());return req;}};
const channels=new Set();
class Channel{constructor(){channels.add(this);}postMessage(data){for(const c of channels)if(c!==this)c.onmessage?.({data});}}
let clockOffset=0;
function tab(){
    class LocalDate extends Date {static now(){return Date.now()+clockOffset;}}
    const handlers=new Map(), listeners=new Map();
    const context={TextEncoder,TextDecoder,Uint8Array,ArrayBuffer,AbortController,Date:LocalDate,performance,crypto:webcrypto,indexedDB:idb,isSecureContext:true,navigator:{onLine:false},BroadcastChannel:Channel,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},setTimeout:(fn,ms)=>setTimeout(fn,ms).unref(),clearTimeout,document:{currentScript:{dataset:{offlineBase:'/app'}},addEventListener(k,f){handlers.set(k,f);}},addEventListener(k,f){listeners.set(k,f);},dispatchEvent(){},localStorage:{setItem(){},removeItem(){}},fetch:async(url,options)=>{assert.equal(url,'/app/api/offline/session');assert.equal(options.cache,'no-store');if(!network)throw Error('offline');return{status:http,ok:http===200,json:async()=>({status:http===200?'ok':'error',scope})};}};
    context.window=context;vm.runInNewContext(source,context);return context.wspace.offlineVault;
}
const pass='test phrase 123456',uid='b'.repeat(32),nid='c'.repeat(32),task={version:1,title:'PRIVATE_TASK_SENTINEL',description:null,priority:'medium',due_date:null,status:'pending'},note={revision:'d'.repeat(64),notename:'PRIVATE_NOTE_SENTINEL',content:'PRIVATE_BODY_SENTINEL'};
let n=0;const same=(a,b)=>{assert.equal(JSON.stringify(a),JSON.stringify(b));n++};const fails=async(fn,code)=>{await assert.rejects(async()=>fn(),e=>!code||e.code===code);n++};
let a=tab();same(await a.status(),{enabled:false,unlocked:false});await a.enable(pass);same(await a.status(),{enabled:true,unlocked:true});
await a.put('tasks',uid,task);await a.put('notes',nid,note);same(await a.get('tasks',uid),task);same(await a.get('notes',nid),note);
same(Object.keys(head).sort(),['scope','generation','version','salt','iv','ciphertext'].sort());same(head.iv.length,12);same(head.salt.length,16);same(new TextDecoder().decode(head.ciphertext).includes('PRIVATE_'),false);
await fails(()=>a.put('files',uid,task),'record');await fails(()=>a.put('tasks',uid,{...task,extra:true}),'record');await fails(()=>a.put('notes',nid,{...note,content:'x'.repeat(10*1024*1024)}),'quota');same(await a.get('notes',nid),note);
failPut=true;await fails(()=>a.put('tasks',uid,{...task,title:'lost'}),'quota');failPut=false;same(await a.get('tasks',uid),task);
a.lock();await fails(()=>a.get('notes',nid),'locked');await fails(()=>a.unlock('wrong phrase 123'),'decrypt');
let b=tab();same(await b.status(),{enabled:true,unlocked:false});network=false;await fails(()=>b.unlock(pass));same(await b.status(),{enabled:true,unlocked:false});network=true;await b.unlock(pass);same(await b.get('notes',nid),note);
network=false;await b.put('tasks',uid,{...task,status:'completed'});same((await b.get('tasks',uid)).status,'completed');network=true;
for(let i=0;i<48;i++)await b.put('tasks',i.toString(16).padStart(32,'0'),task);await fails(()=>b.put('tasks','f'.repeat(32),task),'quota');same(await b.get('notes',nid),note);
await a.unlock(pass);await b.clear();same(await a.status(),{enabled:false,unlocked:false});same(await b.status(),{enabled:false,unlocked:false});same('ciphertext' in head,false);
await a.enable(pass);await a.put('notes',nid,note);scope='e'.repeat(64);same(await a.verifySession(),false);same(await a.status(),{enabled:false,unlocked:false});
await a.enable(pass);await a.put('notes',nid,note);http=401;same(await a.verifySession(),false);same('ciphertext' in head,false);http=200;await fails(()=>a.enable(pass),'session');scope='f'.repeat(64);await a.enable(pass);await a.put('notes',nid,note);clockOffset=3600001;same(await a.status(),{enabled:true,unlocked:false});await fails(()=>a.get('notes',nid),'locked');clockOffset=0;await a.unlock(pass);same(await a.get('notes',nid),note);
head.ciphertext=new Uint8Array(head.ciphertext).map((x,i)=>i===0?x^1:x).buffer;a.lock();await fails(()=>a.unlock(pass),'decrypt');await a.clear();same(await a.status(),{enabled:false,unlocked:false});
console.log(n+'/'+n+' проверок: настоящий Web Crypto, модель IndexedDB и HTTP');
