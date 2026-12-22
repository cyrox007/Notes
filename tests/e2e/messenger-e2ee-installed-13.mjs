import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { writeFile } from 'node:fs/promises';
const {chromium}=createRequire(import.meta.url)('playwright');
const base=(process.env.E2E_ORIGIN||'http://127.0.0.1:18093')+(process.env.E2E_BASE_PATH||'/workspace');
const nonce=Date.now().toString(36);
const marker='S10-HTTP-'+nonce;
const markerFile=marker+'-file.bin';
const bytes=Array.from(new TextEncoder().encode(marker+'-bytes'));
const browser=await chromium.launch({headless:true});
const contexts=[];
const violations=[];
const pending=[];
async function login(username){
    const context=await browser.newContext();
    contexts.push(context);
    const page=await context.newPage();
    page.on('request',req=>{
        if(req.url().includes('/messenger/e2ee/') && [marker,markerFile].some(value=>(req.postData()||'').includes(value)))violations.push('request');
    });
    page.on('response',response=>{
        if(!response.url().includes('/messenger/e2ee/')||response.url().includes('/sdk/')||response.url().includes('/client/'))return;
        pending.push(response.body().then(body=>{
            if([marker,markerFile].some(value=>body.includes(Buffer.from(value))))violations.push('response');
        }).catch(()=>{}));
    });
    await page.goto(base+'/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([page.waitForURL(url=>!url.pathname.includes('/auth/login')),page.getByRole('button',{name:'Войти',exact:true}).click()]);
    await page.goto(base+'/messenger/');
    await page.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
    return page;
}
async function initialize(page,id,first=true){
    return page.evaluate(async({id,first,base})=>{
        const path=new URL(base).pathname+'/messenger/e2ee/';
        const client=name=>import(path+'client/'+name+'.mjs');
        const sdk=await import(path+'sdk/19.3.1/index.mjs');
        const bootstrap=await client('matrix-device-bootstrap');
        const http=await client('matrix-http-transport');
        const trustApi=await client('matrix-device-trust');
        const pairing=await client('matrix-device-pairing');
        const archiveApi=await client('matrix-room-key-archive');
        const {createE2eeConversation}=await client('matrix-conversation');
        const uid=window.wspace.messenger.userUid;
        const passphrase='Синтетическая-парольная-фраза-С10';
        const {machine}=await bootstrap.openClientMachine(sdk,uid,id,passphrase);
        const db=await trustApi.openTrustDatabase(uid);
        const trust=trustApi.createLocalDeviceTrust(db);
        const transport=http.createMessengerE2eeTransport({messengerPath:new URL(base).pathname+'/messenger',getCsrfToken:()=>window.wspace.security.getCSRFToken()});
        const keys=machine.identityKeys;
        const signing=keys.ed25519.toBase64(),agreement=keys.curve25519.toBase64();
        const code=await pairing.deviceComparisonCode({userUid:uid,deviceId:id,signingKey:signing,agreementKey:agreement});
        if(first)await bootstrap.publishInitialKeys(machine,uid,id,(route,body)=>route==='/e2ee/devices'?transport.registerDevice(body.device_id,body.identity):transport.publishPrekeys(body.device_id,body.keys));
        await trust.pin(uid,id,signing,()=>true);
        const conversation=createE2eeConversation({sdk,machine,transport,trust,userUid:uid,deviceId:id});
        window.__e2eeSmoke={uid,id,sdk,machine,db,trust,transport,conversation,pairing,archiveApi,passphrase};
        return {uid,id,signing,agreement,code};
    },{id,first,base});
}
async function confirm(page,peer){
    await page.evaluate(async peer=>{
        const s=window.__e2eeSmoke;
        const row=(await s.transport.getDevices(peer.uid)).devices.find(row=>row.device_id===peer.id);
        if(!row||row.signing_key!==peer.signing||row.agreement_key!==peer.agreement)throw Error('Не совпала публичная идентичность');
        await s.pairing.confirmIndependentDevice({userUid:peer.uid,device:row,input:peer.code,fetchDevices:s.transport.getDevices,localTrust:s.trust});
    },peer);
}
async function closeMachine(page){
    await page.evaluate(async()=>{const s=window.__e2eeSmoke;await s.machine.close();s.db.close();delete window.__e2eeSmoke;});
}
try{
    const a=await login(process.env.E2E_USER);
    const b=await login(process.env.E2E_TARGET_USER);
    const aid=await initialize(a,'SDK_A_'+nonce);
    const bid=await initialize(b,'SDK_B_'+nonce);
    const dialog=await a.evaluate(async uid=>(await window.__e2eeSmoke.transport.createEncryptedDialog(uid)).dialog.uid,bid.uid);
    await confirm(a,bid);await confirm(b,aid);
    await a.evaluate(async({dialog,marker,markerFile,bytes})=>{
        const s=window.__e2eeSmoke;
        await s.conversation.send(dialog,marker+'-text');
        await s.conversation.sendFile(dialog,Uint8Array.from(bytes),markerFile);
    },{dialog,marker,markerFile,bytes});
    const old=await b.evaluate(async dialog=>{
        const s=window.__e2eeSmoke;
        const history=await s.conversation.receive(dialog,0);
        const message=history.messages.find(m=>m.type==='file');
        return {text:history.messages.find(m=>m.type==='text')?.text,name:message.attachment.name,
            uid:message.attachment.uid,bytes:Array.from(await s.conversation.receiveFile(dialog,message.attachment)),cursor:history.next_cursor};
    },dialog);
    assert.equal(old.text,marker+'-text');assert.equal(old.name,markerFile);assert.deepEqual(old.bytes,bytes);
    // Старый клиент штатно пытается обратиться без маркера; отказ до записи.
    const rejected=await a.evaluate(async({base,dialog,uid})=>{
        const root=new URL(base).pathname+'/messenger/e2ee/';
        const token=window.wspace.security.getCSRFToken();
        const posts=['room-events','send','prekeys'];
        const result=await Promise.all(posts.map(p=>fetch(root+p,{method:'POST',
            headers:{'X-CSRF-Token':token,'Content-Type':'application/x-www-form-urlencoded'},body:'payload=%7B%7D'}).then(r=>r.status)));
        result.push((await fetch(root+'inbox?device_id='+window.__e2eeSmoke.id)).status);
        result.push((await fetch(root+'media/'+uid)).status);
        const form=new FormData();form.append('dialog_uid',dialog);form.append('attachment_uid',crypto.randomUUID());
        form.append('file',new Blob([new Uint8Array(33)],{type:'application/octet-stream'}),'encrypted.bin');
        result.push((await fetch(root+'upload',{method:'POST',headers:{'X-CSRF-Token':token},body:form})).status);
        const sdk=await fetch(root+'sdk/19.3.1/pkg/matrix_sdk_crypto_wasm_bg.wasm');
        const stale=await fetch(root+'sdk/index.mjs',{redirect:'manual'});
        return {result,mime:sdk.headers.get('content-type'),cache:sdk.headers.get('cache-control'),stale:stale.status};
    },{base,dialog,uid:old.uid});
    assert.deepEqual(rejected.result.slice(0,5),[426,426,426,426,426]);assert.equal(rejected.result[5],426);
    assert.match(rejected.mime,/application\/wasm/);assert.match(rejected.cache,/no-store/);assert.notEqual(rejected.stale,200);
    await closeMachine(b);await b.reload();
    await b.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
    const reloaded=await initialize(b,bid.id,false);
    assert.deepEqual(reloaded,bid);
    const reopened=await b.evaluate(async({dialog,uid})=>{
        const s=window.__e2eeSmoke;
        const history=await s.conversation.receive(dialog,0);
        const message=history.messages.find(m=>m.attachment?.uid===uid);
        return {text:history.messages.find(m=>m.type==='text')?.text,bytes:Array.from(await s.conversation.receiveFile(dialog,message.attachment))};
    },{dialog,uid:old.uid});
    assert.equal(reopened.text,old.text);assert.deepEqual(reopened.bytes,bytes);
    // Архив создаётся только на клиенте; его содержимое не передаётся стенду.
    const archive=await b.evaluate(async()=>{
        const s=window.__e2eeSmoke;
        return s.archiveApi.createEncryptedRoomKeyArchive({sdk:s.sdk,machine:s.machine,userUid:s.uid,passphrase:s.passphrase});
    });
    assert.ok(archive.keyCount>0); assert.ok(!archive.archive.includes(marker));
    await b.evaluate(async({dialog,marker})=>window.__e2eeSmoke.conversation.send(dialog,marker+'-reply'),{dialog,marker});
    const response=await a.evaluate(async({dialog,cursor})=>(await window.__e2eeSmoke.conversation.receive(dialog,cursor)).messages.map(m=>m.text),{dialog,cursor:old.cursor});
    assert.deepEqual(response,[marker+'-reply']);
    const fresh=await login(process.env.E2E_TARGET_USER);
    await initialize(fresh,'SDK_C_'+nonce);await confirm(fresh,aid);await confirm(fresh,bid);
    const restored=await fresh.evaluate(async({dialog,archive,uid})=>{
        const s=window.__e2eeSmoke;
        const result=await s.archiveApi.restoreEncryptedRoomKeyArchive({sdk:s.sdk,machine:s.machine,userUid:s.uid,passphrase:s.passphrase,archive});
        await s.trust.recordRestoredRoomKeys(result.sessions);
        const previous=await s.conversation.receive(dialog,0);
        const attachment=previous.messages.find(m=>m.attachment?.uid===uid);
        return {count:result.importedCount,text:previous.messages.find(m=>m.type==='text')?.text,bytes:Array.from(await s.conversation.receiveFile(dialog,attachment.attachment))};
    },{dialog,archive:archive.archive,uid:old.uid});
    assert.ok(restored.count>0); assert.equal(restored.text,old.text);assert.deepEqual(restored.bytes,bytes);
    await closeMachine(fresh); await closeMachine(a);await closeMachine(b);
    await Promise.all(pending);assert.deepEqual(violations,[]);
    if(process.env.E2E_LEAK_MARKER_FILE)await writeFile(process.env.E2E_LEAK_MARKER_FILE,marker+'\n');
    console.log('Реальный Notes HTTP: независимые сессии, сверка устройств, текст/вложение, повторное открытие, ответ, барьер 426, MIME/no-store; контрольный текст отсутствует в проверенных E2EE запросах/ответах.');
}finally{
    await Promise.all(contexts.map(c=>c.close()));await browser.close();
}
