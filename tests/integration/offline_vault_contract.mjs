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
// К10.3: совместимость с прежним шифртекстом, очередь и атомарная локальная правка.
await a.enable(pass);await a.put('tasks',uid,task);await a.put('notes',nid,note);
const legacyMaterial=await webcrypto.subtle.importKey('raw',new TextEncoder().encode(pass),'PBKDF2',false,['deriveKey']);
const legacyKey=await webcrypto.subtle.deriveKey({name:'PBKDF2',hash:'SHA-256',salt:head.salt,iterations:600000},legacyMaterial,{name:'AES-GCM',length:256},false,['encrypt']);
head.iv=webcrypto.getRandomValues(new Uint8Array(12));
head.ciphertext=await webcrypto.subtle.encrypt({name:'AES-GCM',iv:head.iv,additionalData:new TextEncoder().encode(JSON.stringify(['notes-offline-v1','/app',head.scope,head.generation,head.version])),tagLength:128},legacyKey,new TextEncoder().encode(JSON.stringify([{kind:'tasks',uid,snapshot:task},{kind:'notes',uid:nid,snapshot:note}])));
a.lock();await a.unlock(pass);same(await a.listCommands(),[]);same(await a.get('tasks',uid),task);
const taskCommand=(changes,command_id=a.newCommandId(),expected_version=1)=>({schema_version:1,module:'tasks',entity_type:'task',uid,command_id,expected_version,changes});
const noteCommand=(changes,command_id=a.newCommandId())=>({schema_version:1,module:'notes',entity_type:'note',uid:nid,command_id,revision:note.revision,changes});
const first=taskCommand({status:'completed',title:'  PRIVATE_QUEUE_TITLE  '});
same(/^offline:[a-f0-9]{32}$/.test(first.command_id),true);same(first.command_id===a.newCommandId(),false);
network=false;
const saved=await a.enqueue(first);same(saved.base,task);same(saved.local,{...task,title:'PRIVATE_QUEUE_TITLE',status:'completed'});same(saved.state,'pending');
same(await a.get('tasks',uid),saved.local);same(await a.listCommands(),[saved]);
const writtenVersion=head.version;
same(await a.enqueue({...first,changes:{title:'PRIVATE_QUEUE_TITLE',status:'completed'}}),saved);same(head.version,writtenVersion);
await fails(()=>a.enqueue({...first,changes:{status:'pending'}}),'duplicate');
await fails(()=>a.enqueue(noteCommand({content:'other'},first.command_id)),'duplicate');
await fails(()=>a.enqueue(taskCommand({title:'bad'},a.newCommandId(),2)),'version');
await fails(()=>a.enqueue({...first,command_id:'invalid\n'}),'command');
await fails(()=>a.enqueue({...first,uid:'b'.repeat(31)+'\n'}),'command');
await fails(()=>a.enqueue({...first,schema_version:2}),'command');
await fails(()=>a.enqueue({...taskCommand({title:'bad'}),uid:'a'.repeat(32)}),'record');
await fails(()=>a.enqueue(taskCommand({completed_at:'now'})),'command');
await fails(()=>a.enqueue(taskCommand({due_date:'2026-12-14 00:00:00\n'})),'command');
await fails(()=>a.enqueue(taskCommand({title:' '})),'command');
await fails(()=>a.enqueue(taskCommand({status:'unknown'})),'record');
await fails(()=>a.enqueue(noteCommand({content:{text:'invalid'}})),'command');
await fails(()=>a.put('tasks',uid,task),'pending');await fails(()=>a.remove('tasks',uid),'pending');
failPut=true;await fails(()=>a.enqueue(taskCommand({priority:'urgent'})),'quota');failPut=false;
same(await a.get('tasks',uid),saved.local);same(await a.listCommands(),[saved]);
const second=await a.enqueue(taskCommand({priority:'high'}));same(second.base,task);same(second.local,{...saved.local,priority:'high'});same(second.command.expected_version,1);
const savedNote=await a.enqueue(noteCommand({content:'PRIVATE_QUEUE_BODY'}));same(savedNote.base,note);same(savedNote.local,{...note,content:'PRIVATE_QUEUE_BODY'});
same(Object.keys(head).sort(),['scope','generation','version','salt','iv','ciphertext'].sort());
const raw=new TextDecoder().decode(head.ciphertext);same(raw.includes('PRIVATE_QUEUE'),false);same(raw.includes(first.command_id),false);same(raw.includes(uid),false);
await fails(()=>a.enqueue(noteCommand({content:'x'.repeat(10*1024*1024)})),'quota');same(await a.get('notes',nid),savedNote.local);
a.lock();await fails(()=>a.listCommands(),'locked');let c=tab();await fails(()=>c.unlock(pass));network=true;await c.unlock(pass);
same(await c.listCommands(),[saved,second,savedNote]);same(await c.get('notes',nid),savedNote.local);await a.unlock(pass);
const left=taskCommand({description:'parallel'}),right=noteCommand({notename:'parallel'});
await Promise.all([a.enqueue(left),c.enqueue(right)]);let commands=await c.listCommands();same(commands.length,5);same(commands.some(item=>item.command.command_id===left.command_id),true);same(commands.some(item=>item.command.command_id===right.command_id),true);
same((await a.get('tasks',uid)).description,'parallel');same((await c.get('notes',nid)).notename,'parallel');
const shared=taskCommand({status:'review'});await Promise.all([a.enqueue(shared),c.enqueue(shared)]);same((await c.listCommands()).filter(item=>item.command.command_id===shared.command_id).length,1);
for(let i=6;i<100;i++)await c.enqueue(taskCommand({description:'edit '+i}));same((await c.listCommands()).length,100);same((await c.get('tasks',uid)).description,'edit 99');
await fails(()=>c.enqueue(taskCommand({description:'overflow'})),'quota');same((await c.get('tasks',uid)).description,'edit 99');same(await c.enqueue(first),saved);
http=401;same(await c.verifySession(),false);same('ciphertext' in head,false);await fails(()=>a.listCommands(),'locked');http=200;
console.log(n+'/'+n+' проверок: настоящий Web Crypto, модель IndexedDB и HTTP');
