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
let clockOffset=0, transport=null, lockHeld=false;
const locks={async request(_name,options,callback){
    assert.equal(options.ifAvailable,true);assert.equal(options.mode,'exclusive');
    if(lockHeld)return callback(null);
    lockHeld=true;try{return await callback({name:_name});}finally{lockHeld=false;}
}};
function tab(withLocks=true){
    class LocalDate extends Date {static now(){return Date.now()+clockOffset;}}
    const handlers=new Map(), listeners=new Map();
    const context={TextEncoder,TextDecoder,Uint8Array,ArrayBuffer,AbortController,Date:LocalDate,performance,crypto:webcrypto,indexedDB:idb,isSecureContext:true,navigator:{onLine:false,locks:withLocks?locks:undefined},wspace:{security:{getCSRFToken:()=> 'test-csrf'}},BroadcastChannel:Channel,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},setTimeout:(fn,ms)=>ms===250?setTimeout(fn,0):setTimeout(fn,ms).unref(),clearTimeout,document:{currentScript:{dataset:{offlineBase:'/app'}},addEventListener(k,f){handlers.set(k,f);}},addEventListener(k,f){listeners.set(k,f);},dispatchEvent(){},localStorage:{setItem(){},removeItem(){}},fetch:async(url,options)=>{assert.equal(options.cache,'no-store');if(!network)throw Error('offline');
        if(url!=='/app/api/offline/session'){assert.ok(transport);return transport(url,options);}
        return{status:http,ok:http===200,json:async()=>({status:http===200?'ok':'error',scope})};}};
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
// К10.4: реальная криптография и модель сервера с идемпотентной квитанцией.
scope='1'.repeat(64);await a.enable(pass);
const clone=value=>JSON.parse(JSON.stringify(value));
const server={tasks:clone(task),notes:clone(note)}, receipts=new Map(), posts=[];
const denied=new Set();let failResponse=false,failAck=false,stall=null,applied=0;
const response=(status,body)=>({status,ok:status>=200&&status<300,json:async()=>clone(body)});
transport=async(url,options)=>{
    const parts=url.split('/'),kind=parts.at(-2),id=parts.at(-1);
    assert.equal(options.headers['X-Offline-Scope'],scope);assert.equal(options.redirect,'error');
    if(denied.has(kind)||id!==(kind==='tasks'?uid:nid))return response(404,{success:false,code:'offline_unavailable'});
    const version=kind==='tasks'?'version':'revision', field=kind==='tasks'?'expected_version':'revision', appliedField=kind==='tasks'?'applied_version':'applied_revision';
    if(options.method==='GET')return response(200,{success:true,scope,current:server[kind]});
    assert.equal(options.headers['X-CSRF-Token'],'test-csrf');
    const command=JSON.parse(options.body);posts.push(command);
    if(stall){const wait=stall;stall=null;wait.enter();await wait.release;}
    let receipt=receipts.get(command.command_id);
    if(receipt){assert.deepEqual(command,receipt.command);}
    else {
        const conflict=server[kind][version]!==command[field];
        if(!conflict){server[kind]={...server[kind],...command.changes,
            [version]:kind==='tasks'?server[kind].version+1:(++revisionCounter).toString(16).padStart(64,'0')};applied++;}
        receipt={command,conflict,applied:conflict?null:server[kind][version]};receipts.set(command.command_id,receipt);
    }
    if(failResponse){failResponse=false;throw Error('Ответ потерян после COMMIT');}
    if(failAck){failAck=false;failPut=true;}
    return response(receipt.conflict?409:200,{success:!receipt.conflict,code:receipt.conflict?'version_conflict':'applied',
        scope,[appliedField]:receipt.applied,current:server[kind]});
};
let revisionCounter=0;
same(await a.select('tasks',uid),task);same(await a.select('notes',nid),note);
await fails(()=>a.select('tasks','a'.repeat(32)),'denied');
same(await a.get('tasks','a'.repeat(32)),null);
const noLocks=tab(false);await noLocks.unlock(pass);await fails(()=>noLocks.sync(),'unavailable');
const firstSync=taskCommand({title:'aggregate'}),secondSync=taskCommand({priority:'high'});
await a.enqueue(firstSync);await a.enqueue(secondSync);await a.enqueue(noteCommand({content:'new note'}));
failResponse=true;failAck=true;
const lost=await a.sync();same(lost,[{kind:'tasks',uid,state:'quota'}]);
same(applied,1);same(posts.length,2);same(posts[0],posts[1]);same(posts[0].command_id,firstSync.command_id);
same(posts[0].changes,{title:'aggregate',priority:'high'});same((await a.listCommands())[0].state,'sending');
failPut=false;await fails(()=>a.enqueue(taskCommand({status:'review'})),'pending');
a.lock();await a.unlock(pass);same((await a.listCommands())[0].state,'sending');
// Более новая серверная версия после квитанции не заменяется историческим ответом.
server.tasks={...server.tasks,version:3,status:'review'};
same(await a.sync(),[{kind:'tasks',uid,state:'applied'},{kind:'notes',uid:nid,state:'applied'}]);
same(applied,2);same(await a.listCommands(),[]);same(await a.get('tasks',uid),server.tasks);same(await a.get('notes',nid),server.notes);
same(posts[0],posts[2]);
// Конфликт не отправляется повторно, даже если сеть вернулась.
const localConflict=taskCommand({status:'completed'},a.newCommandId(),3);await a.enqueue(localConflict);
server.tasks={...server.tasks,version:4,status:'pending'};
same(await a.sync(),[{kind:'tasks',uid,state:'conflict'},{kind:'notes',uid:nid,state:'refreshed'}]);
let conflict=(await a.listCommands())[0];same(conflict.state,'conflict');same(conflict.base.version,3);same(conflict.local.status,'completed');same(conflict.current,server.tasks);
let beforePosts=posts.length;await a.sync();same(posts.length,beforePosts);
server.tasks={...server.tasks,version:5,description:'fresh'};
await fails(()=>a.resolveConflict('tasks',uid,'local'),'conflict_changed');
same((await a.listCommands())[0].current,server.tasks);
const merged=await a.resolveConflict('tasks',uid,'merge',{status:'completed'});
same(merged.state,'pending');same(merged.record.command.expected_version,5);same(merged.record.command.command_id===localConflict.command_id,false);
same(merged.record.local.description,'fresh');await a.sync();same((await a.get('tasks',uid)).version,6);
const noteVersion=server.notes.revision, noteConflict={...noteCommand({content:'local alternative'}),revision:noteVersion};
await a.enqueue(noteConflict);server.notes={...server.notes,revision:'9'.repeat(64),content:'server alternative'};
await a.sync();same((await a.listCommands())[0].state,'conflict');
same((await a.resolveConflict('notes',nid,'server')).state,'resolved');same(await a.get('notes',nid),server.notes);same(await a.listCommands(),[]);
// Межвкладочный отправитель, замороженный payload и атомарное подтверждение.
const other=tab();await other.unlock(pass);
const parallel=taskCommand({status:'review'},a.newCommandId(),6);await a.enqueue(parallel);
let enter,release;const entered=new Promise(resolve=>enter=resolve),released=new Promise(resolve=>release=resolve);
stall={enter,release:released};
const sending=a.sync();await entered;
try{await fails(()=>other.sync(),'busy');await fails(()=>other.enqueue(taskCommand({status:'pending'},other.newCommandId(),6)),'pending');}
finally{release();}
await sending;same(await other.get('tasks',uid),server.tasks);same(await a.listCommands(),[]);
const revoked={...noteCommand({content:'secret local'}),revision:server.notes.revision};await a.enqueue(revoked);denied.add('notes');
same(await a.sync(),[{kind:'tasks',uid,state:'refreshed'},{kind:'notes',uid:nid,state:'unavailable'}]);
same(await a.get('notes',nid),null);same(await a.listCommands(),[]);same(await a.get('tasks',uid),server.tasks);same((await other.status()).unlocked,false);
await a.clear();same(await a.status(),{enabled:false,unlocked:false});
console.log(n+'/'+n+' проверок: настоящий Web Crypto, модель IndexedDB и HTTP');
