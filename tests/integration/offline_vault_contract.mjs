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
let clockOffset=0, transport=null, lockHeld=false, sessionOverride=null, captureSessionTimeout=null;
const localFlags=new Map(), events=[];
const locks={async request(_name,options,callback){
    assert.equal(options.ifAvailable,true);assert.equal(options.mode,'exclusive');
    if(lockHeld)return callback(null);
    lockHeld=true;try{return await callback({name:_name});}finally{lockHeld=false;}
}};
function tab(withLocks=true,browserNet={onLine:false}){
    class LocalDate extends Date {static now(){return Date.now()+clockOffset;}}
    const handlers=new Map(), listeners=new Map();
    const context={TextEncoder,TextDecoder,Uint8Array,ArrayBuffer,AbortController,Date:LocalDate,performance,crypto:webcrypto,indexedDB:idb,isSecureContext:true,navigator:{get onLine(){return browserNet.onLine;},locks:withLocks?locks:undefined},wspace:{security:{getCSRFToken:()=> 'test-csrf'}},BroadcastChannel:Channel,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},setTimeout:(fn,ms)=>{if(ms===10000)captureSessionTimeout?.(fn);return ms===250?setTimeout(fn,0):setTimeout(fn,ms).unref();},clearTimeout,document:{currentScript:{dataset:{offlineBase:'/app'}},addEventListener(k,f){handlers.set(k,f);}},addEventListener(k,f){listeners.set(k,f);},dispatchEvent(event){events.push(event.detail.state);},localStorage:{getItem:k=>localFlags.get(k)??null,setItem:(k,v)=>localFlags.set(k,v),removeItem:k=>localFlags.delete(k)},fetch:async(url,options)=>{assert.equal(options.cache,'no-store');if(!network)throw Error('offline');
        if(url!=='/app/api/offline/session'){if(transport)return transport(url,options);return {status:200,ok:true,json:async()=>({success:true,scope,current:url.includes('/tasks/')?task:note})};}
        if(sessionOverride){const override=sessionOverride;sessionOverride=null;return override(options.signal);}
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
const denied=new Set();let failResponse=false,failAck=false,stall=null,applied=0, rejectCommand=false, routeMissing=false;
const response=(status,body)=>({status,ok:status>=200&&status<300,json:async()=>clone(body)});
transport=async(url,options)=>{
    const parts=url.split('/'),kind=parts.at(-2),id=parts.at(-1);
    assert.equal(options.headers['X-Offline-Scope'],scope);assert.equal(options.redirect,'error');
    if(routeMissing)return {status:404,ok:false,json:async()=>{throw Error('HTML');}};
    if(denied.has(kind)||id!==(kind==='tasks'?uid:nid))return response(404,{success:false,code:'offline_unavailable'});
    const version=kind==='tasks'?'version':'revision', field=kind==='tasks'?'expected_version':'revision', appliedField=kind==='tasks'?'applied_version':'applied_revision';
    if(options.method==='GET')return response(200,{success:true,scope,current:server[kind]});
    assert.equal(options.headers['X-CSRF-Token'],'test-csrf');
    const command=JSON.parse(options.body);posts.push(command);
    if(rejectCommand)return response(422,{success:false,code:'invalid_command'});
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
// К10.5: карантин, повторный допуск, исправление 422 и атомарная смена ключа.
denied.clear();await a.enable(pass);await a.select('tasks',uid);await a.select('notes',nid);
const rejected=taskCommand({title:'rejected'},a.newCommandId(),server.tasks.version);await a.enqueue(rejected);
rejectCommand=true;same((await a.sync())[0].state,'invalid_command');
same((await a.listCommands())[0].state,'invalid_command');const postsAfterReject=posts.length;
rejectCommand=false;same((await a.sync())[0].state,'invalid_command');same(posts.length,postsAfterReject);
const correction=await a.resolveConflict('tasks',uid,'merge',{title:'corrected'});same(correction.state,'pending');
same(correction.record.command.command_id===rejected.command_id,false);same((await a.sync())[0].state,'applied');
const rotating=taskCommand({description:'keep through rotation'},a.newCommandId(),server.tasks.version);
await a.enqueue(rotating);const queueBefore=await a.listCommands();const snapshotBefore=await a.get('tasks',uid);
await other.unlock(pass);const oldGeneration=head.generation,oldSalt=Array.from(head.salt),newPass='another test phrase 2026';
failPut=true;await fails(()=>a.rotateKey(newPass),'quota');failPut=false;
same(head.generation,oldGeneration);same(await a.listCommands(),queueBefore);same(await other.get('tasks',uid),snapshotBefore);
await a.rotateKey(newPass);same(head.generation===oldGeneration,false);same(JSON.stringify(Array.from(head.salt))===JSON.stringify(oldSalt),false);
same(await a.listCommands(),queueBefore);same(await a.get('tasks',uid),snapshotBefore);same((await other.status()).unlocked,false);
await fails(()=>other.unlock(pass),'decrypt');await other.unlock(newPass);same(await other.listCommands(),queueBefore);
routeMissing=true;await fails(()=>a.sync(),'route_unavailable');same((await a.status()).unlocked,false);
await fails(()=>other.unlock(newPass),'route_unavailable');same((await other.status()).unlocked,false);
routeMissing=false;await a.unlock(newPass);
const frozenQueue=queueBefore.map((item,index)=>index===0?{...item,state:'sending'}:item);
same(await a.listCommands(),frozenQueue);
denied.add('notes');a.lock();await a.unlock(newPass);same(await a.get('notes',nid),null);same(await a.listCommands(),frozenQueue);
denied.clear();await a.select('notes',nid);await other.unlock(newPass);
denied.add('notes');failPut=true;await fails(()=>a.select('notes',nid),'quota');failPut=false;
same((await a.status()).unlocked,false);same((await other.status()).unlocked,false);
denied.clear();await fails(()=>other.unlock(newPass),'cleanup_required');same((await other.status()).enabled,false);same(events.includes('cleanup_required'),true);
scope='2'.repeat(64);await a.enable(pass);await a.select('tasks',uid);http=401;failPut=true;
await fails(()=>a.verifySession(),'quota');failPut=false;http=200;
await fails(()=>a.unlock(pass),'cleanup_required');same((await a.status()).enabled,false);await fails(()=>a.enable(pass),'session');
// Поздний 401 прежнего поколения должен отозвать и уже сменённый ключ той же сессии.
scope='3'.repeat(64);await a.enable(pass);await a.select('tasks',uid);await other.unlock(pass);
let authEnter,authRelease;const authEntered=new Promise(resolve=>authEnter=resolve),authReleased=new Promise(resolve=>authRelease=resolve);
sessionOverride=async()=>{authEnter();await authReleased;return response(401,{code:'authentication_required'});};
const checking=other.verifySession();await authEntered;
try{await a.rotateKey(newPass);}finally{authRelease();}
same(await checking,false);same(await a.status(),{enabled:false,unlocked:false});
await fails(()=>a.enable(newPass),'session');
scope='4'.repeat(64);await a.enable(pass);await a.clear();
// К10.6: согласованный снимок интерфейса и защита от устаревшей формы.
scope='5'.repeat(64);await a.enable(pass);await a.select('tasks',uid);await other.unlock(pass);
const initialUi=await a.inspect(),uiTask=initialUi.entries[0].snapshot;
same(initialUi.commands,[]);same(uiTask,server.tasks);
const uiCommand=taskCommand({title:'edited from form'},a.newCommandId(),uiTask.version);
await a.enqueue(uiCommand,uiTask);
const nextUi=await other.inspect();
same(nextUi.entries[0].snapshot.title,'edited from form');
same(nextUi.commands[0].command.command_id,uiCommand.command_id);
await fails(()=>other.enqueue(taskCommand({title:'stale form'},other.newCommandId(),uiTask.version),uiTask),'changed');
same(await other.inspect(),nextUi);
await a.clear();await fails(()=>other.inspect(),'locked');
// Адаптер штатных редакторов использует тот же vault, без сети и повторного ядра.
const uiSource=readFileSync(new URL('../../assets/js/offline-ui.js',import.meta.url),'utf8');
scope='6'.repeat(64);await a.enable(pass);
server.tasks={...server.tasks,due_date:'2026-12-20 12:30:45'};
await a.select('tasks',uid);await a.select('notes',nid);
const fakeNodes=new Map();
const fakeNode=selector=>{
    if(!fakeNodes.has(selector))fakeNodes.set(selector,{hidden:false,open:false,value:'',addEventListener(){},replaceChildren(){},
        querySelector:fakeNode,elements:{namedItem:fakeNode}});
    return fakeNodes.get(selector);
};
const uiWindow={wspace:{offlineVault:a},wspaceRuntime:{},addEventListener(){}};
vm.runInNewContext(uiSource,{window:uiWindow,document:{getElementById:fakeNode,querySelector:()=>null,addEventListener(){}},
    navigator:{onLine:true},Element:class{}});
const ui=uiWindow.wspace.offlineUI,uiBase=await a.get('tasks',uid);
const uiSaved=await ui.saveEditor('tasks',uid,uiBase.version,uiBase,{...uiBase,description:'local form edit',due_date:'2026-12-20T12:30'});
same(uiSaved.pending,true);same(uiSaved.snapshot.due_date,'2026-12-20 12:30:45');
same((await a.listCommands())[0].command.changes,{description:'local form edit'});
same((await ui.editorState('tasks',uid,uiSaved.snapshot)).state,'pending');
await fails(()=>ui.saveEditor('tasks',uid,uiBase.version,uiBase,{...uiBase,title:'stale'}));
same((await a.listCommands()).length,1);
uiWindow.wspaceRuntime.licenseReadOnly=true;
await fails(()=>ui.saveEditor('tasks',uid,uiBase.version,uiSaved.snapshot,{...uiSaved.snapshot,title:'blocked'}));
uiWindow.wspaceRuntime.licenseReadOnly=false;
const uiNoteBase=await a.get('notes',nid);
const uiNoteSaved=await ui.saveEditor('notes',nid,uiNoteBase.revision,uiNoteBase,{...uiNoteBase,content:'local note edit'});
same(uiNoteSaved.pending,true);same((await a.listCommands()).length,2);
same((await a.sync()).map(item=>item.state),['applied','applied']);
same((await ui.editorState('tasks',uid,uiSaved.snapshot)).state,'saved');
same((await ui.editorState('notes',nid,uiNoteSaved.snapshot)).state,'saved');
await a.clear();await fails(()=>ui.editorState('notes',nid,uiNoteSaved.snapshot),'locked');
// К10.7: повторная проверка состояния не стирает ввод и не прерывает выбор записи.
class PanelNode {
    constructor(){
        this.nodes=new Map();this.children=[];this.handlers=new Map();this.attrs=new Map();
        this.value='';this.hidden=false;this.open=false;
        this.elements={namedItem:k=>this.querySelector(k)};
    }
    querySelector(k){if(!this.nodes.has(k))this.nodes.set(k,new PanelNode());return this.nodes.get(k);}
    addEventListener(k,f){this.handlers.set(k,f);}
    emit(k,e={}){return this.handlers.get(k)?.({preventDefault(){},...e});}
    replaceChildren(){this.children=[];}
    append(...nodes){this.children.push(...nodes);}
    setAttribute(k,v){this.attrs.set(k,v);}
    removeAttribute(k){this.attrs.delete(k);}
    hasAttribute(k){return this.attrs.has(k);}
    closest(){return this;}
    focus(){}
    close(){this.open=false;}
}
const panelNode=new PanelNode(),panelWindow=new PanelNode(),panelDoc=new PanelNode(),panelTrigger=new PanelNode();
panelNode.showModal=()=>{panelNode.open=true;panelWindow.emit('focus');};
panelTrigger.dataset={offlineSelect:'tasks',offlineUid:uid};
const panelForm=panelNode.querySelector('[data-offline-key-form]'),panelPhrase=panelForm.elements.namedItem('passphrase');
const panelEditor=panelNode.querySelector('[data-offline-editor]');
let panelEnabled=false,panelUnlocked=false,panelEntries=[],panelSelected=0,panelReceived=null;
const panelEvent=state=>panelWindow.emit('notes:offline-vault',{detail:{state}});
const panelVault={
    async status(){await Promise.resolve();return {enabled:panelEnabled,unlocked:panelUnlocked};},
    async inspect(){await Promise.resolve();if(!panelUnlocked)throw Error('locked');return {entries:panelEntries,commands:[]};},
    async enable(phrase){
        panelReceived=phrase;if(!phrase)throw Error('empty phrase');
        panelEvent('locked');await Promise.resolve();panelEnabled=panelUnlocked=true;panelEvent('unlocked');
    },
    async select(kind,id){
        panelSelected++;panelEntries=[{kind,uid:id,snapshot:task}];panelEvent('changed');return task;
    }
};
panelWindow.wspace={offlineVault:panelVault};panelWindow.wspaceRuntime={};
panelDoc.getElementById=()=>panelNode;panelDoc.querySelector=()=>null;panelDoc.createElement=()=>new PanelNode();
vm.runInNewContext(uiSource,{window:panelWindow,document:panelDoc,navigator:{onLine:true},Element:PanelNode});
const settlePanel=async()=>{for(let i=0;i<80;i++)await Promise.resolve();};
await settlePanel();panelDoc.emit('click',{target:panelTrigger});await settlePanel();
panelPhrase.value=pass;panelWindow.emit('focus');await settlePanel();
same(panelPhrase.value,pass);
panelForm.emit('submit');await settlePanel();
same(panelReceived,pass);same(panelSelected,1);
same(panelEditor.hidden,false);same(panelEditor.children.length>0,true);
panelUnlocked=false;panelEvent('locked');await settlePanel();
same(panelEditor.hidden,true);same(panelEditor.children.length,0);
// С08: ручное открытие и уже начатая фоновая проверка могут получить ответы в разном порядке.
const raceTab=tab();
await raceTab.clear();
await raceTab.enable(pass);
await raceTab.put('tasks',uid,task);
raceTab.lock();
async function startDelayedVerification() {
    let captureTimeout, complete, started;
    const start=new Promise(resolve=>started=resolve);
    captureSessionTimeout=fn=>{captureTimeout=fn;};
    sessionOverride=signal=>new Promise((resolve,reject)=>{
        complete=resolve;
        signal.addEventListener('abort',()=>reject(signal.reason),{once:true});
        started();
    });
    const result=raceTab.verifySession().catch(cause=>({code:cause.code,message:cause.message}));
    await start;
    captureSessionTimeout=null;
    return {result, expire:()=>captureTimeout(), deny:()=>complete({status:401,ok:false}),
        unavailable:()=>complete({status:503,ok:false})};
}
const oldRequest=await startDelayedVerification();
await raceTab.unlock(pass);
same(await raceTab.status(),{enabled:true,unlocked:true});
oldRequest.expire();
const oldResult=await oldRequest.result;
same(await raceTab.status(),{enabled:true,unlocked:true});
same(oldResult,false);
same(await raceTab.get('tasks',uid),task);

// Старая фоновая проверка не должна прерывать ещё идущее ручное открытие.
raceTab.lock();
const preReconnect=await startDelayedVerification();
let allowUnlock, startedUnlock;
const unlockStarted=new Promise(resolve=>startedUnlock=resolve);
sessionOverride=()=>new Promise(resolve=>{
    allowUnlock=()=>resolve({status:200,ok:true,json:async()=>({status:'ok',scope})});
    startedUnlock();
});
const manual=raceTab.unlock(pass).catch(cause=>cause.code);
await unlockStarted;
preReconnect.expire();
await preReconnect.result;
allowUnlock();
same(await manual,undefined);
same(await raceTab.status(),{enabled:true,unlocked:true});
same(await raceTab.get('tasks',uid),task);

// Не только тайм-аут: устаревший HTTP 503 также не отменяет свежий ответ.
const staleFailure=await startDelayedVerification();
await raceTab.unlock(pass);
staleFailure.unavailable();
same(await staleFailure.result,false);
same(await raceTab.status(),{enabled:true,unlocked:true});

const currentRequest=await startDelayedVerification();
currentRequest.expire();
same(await currentRequest.result,{code:'session_timeout',message:'Сервер не подтвердил сессию вовремя. Повторите попытку.'});
same(await raceTab.status(),{enabled:true,unlocked:false});
await raceTab.unlock(pass);
same(await raceTab.get('tasks',uid),task);

raceTab.lock();
const denial=await startDelayedVerification();
await raceTab.unlock(pass);
denial.deny();
same(await denial.result,false);
same(await raceTab.status(),{enabled:false,unlocked:false});
// После возврата сети первый ручной GET может оборваться, второй обязан заново подтвердить сессию.
const browserNet={onLine:false};
const retryTab=tab(true,browserNet);
await retryTab.clear();
await retryTab.enable(pass);
await retryTab.put('tasks',uid,task);
retryTab.lock();
browserNet.onLine=true;
let attempt=0;
function failTransport() {
    attempt++;
    throw new TypeError('Failed to fetch');
}
sessionOverride=failTransport;
await retryTab.unlock(pass);
same(attempt,1);
same(await retryTab.get('tasks',uid),task);

retryTab.lock(); attempt=0;
sessionOverride=()=>{sessionOverride=failTransport;return failTransport();};
await fails(()=>retryTab.unlock(pass),'session_transport');
same(attempt,2);
same(await retryTab.status(),{enabled:true,unlocked:false});

browserNet.onLine=false; attempt=0;
sessionOverride=failTransport;
await fails(()=>retryTab.unlock(pass),'session_transport');
same(attempt,1);

browserNet.onLine=true; attempt=0;
sessionOverride=()=>{attempt++;return response(401,{code:'authentication_required'});};
await fails(()=>retryTab.unlock(pass),'session');
same(attempt,1);
same(await retryTab.status(),{enabled:false,unlocked:false});

console.log(n+'/'+n+' проверок: настоящий Web Crypto, модель IndexedDB и HTTP');
