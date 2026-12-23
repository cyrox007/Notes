import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { writeFile,readFile,stat,utimes } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
const patch=process.env.E2E_SAME_VERSION_PATCH==='1';
const {chromium,firefox}=createRequire(import.meta.url)('playwright');
const base=(process.env.E2E_ORIGIN||'http://127.0.0.1:18093')+(process.env.E2E_BASE_PATH||'/workspace');
const nonce=Date.now().toString(36);
const marker='S10-HTTP-'+nonce;
const markerFile=marker+'-file.bin';
const bytes=Array.from(new TextEncoder().encode(marker+'-bytes'));
const browser=await (process.env.E2E_E2EE_BROWSER==='firefox'?firefox:chromium).launch({headless:true});
const contexts=[];
const violations=[];
const pending=[];
const protectedOpen=new Map();
let messengerRequests=0,checkedBodies=0,unreadBodies=0,wsFrames=0,protectedBodies=0,protectedSettled=0,protectedUnread=0;
const hasMarker=value=>[marker,markerFile].some(part=>Buffer.from(value||'').includes(Buffer.from(part)));
const inspectFrame=payload=>{wsFrames++;if(hasMarker(payload))violations.push('websocket');};
async function login(username,{messenger=true}={}){
    const context=await browser.newContext();
    contexts.push(context);
    const page=await context.newPage();
    page.on('request',req=>{
        if(!req.url().includes('/messenger/'))return;
        messengerRequests++;
        if(hasMarker(req.url())||hasMarker(req.postData()||''))violations.push('request');
    });
    page.on('response',response=>{
        if(!response.url().includes('/messenger/')||response.url().includes('/sdk/')||response.url().includes('/client/'))return;
        if(response.status()>=300&&response.status()<400){if(hasMarker(response.headers().location||''))violations.push('redirect');return;}
        const protectedRoute=response.url().includes('/messenger/e2ee/');
        const bodyId=protectedRoute?++protectedBodies:0;
        if(bodyId)protectedOpen.set(bodyId,{route:new URL(response.url()).pathname.replace(/\/media\/[^/]+$/,'/media/:uid'),method:response.request().method(),status:response.status()});
        pending.push(response.body().then(body=>{checkedBodies++;if(hasMarker(body))violations.push('response');}).catch(()=>{unreadBodies++;if(protectedRoute)protectedUnread++;}).finally(()=>{if(protectedRoute){protectedSettled++;protectedOpen.delete(bodyId);}}));
    });
    page.on('websocket',ws=>{ws.on('framesent',frame=>inspectFrame(frame.payload));ws.on('framereceived',frame=>inspectFrame(frame.payload));});
    page.on('requestfailed',request=>{
        if(request.url().includes('/messenger/e2ee/'))console.log('С10: сетевой отказ '+request.method()+' '+new URL(request.url()).pathname.replace(/\/media\/[^/]+$/,'/media/:uid')+' '+(request.failure()?.errorText||'unknown'));
    });
    await page.goto(base+'/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([page.waitForURL(url=>!url.pathname.includes('/auth/login')),page.getByRole('button',{name:'Войти',exact:true}).click()]);
    if(messenger){
        await page.goto(base+'/messenger/');
        await page.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
    }
    return page;
}
async function initialize(page,id,first=true,oldSdk=false){
    return page.evaluate(async({id,first,base,oldSdk})=>{
        const path=new URL(base).pathname+'/messenger/e2ee/';
        const client=name=>import(path+'client/'+name+'.mjs');
        const sdk=await import(path+(oldSdk?'sdk/index.mjs':'sdk/19.3.1/index.mjs'));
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
    },{id,first,base,oldSdk});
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
    console.log('С10: штатный вход двух независимых браузеров завершён.');
    const aid=await initialize(a,'SDK_A_'+nonce,true,patch);
    const bid=await initialize(b,'SDK_B_'+nonce,true,patch);
    const dialog=await a.evaluate(async uid=>(await window.__e2eeSmoke.transport.createEncryptedDialog(uid)).dialog.uid,bid.uid);
    await confirm(a,bid);await confirm(b,aid);
    console.log('С10: исходные устройства опубликованы и сверены.');
    if(!patch){
        assert.equal(process.env.CI,'true');assert.ok(new URL(base).hostname==='127.0.0.1');
        const license='modules/messenger/crypto/sdk/LICENSE';
        const original=await readFile(license);const info=await stat(license);const corrupted=Buffer.from(original);corrupted[0]^=1;
        const headers={'X-Notes-E2EE-SDK':'19.3.1','Accept':'application/json'};
        async function endpoints(){return Promise.all([
            a.request.get(base+'/messenger/e2ee/devices?user_uid='+aid.uid,{headers}),
            b.request.get(base+'/messenger/e2ee/devices?user_uid='+bid.uid,{headers}),
            a.request.get(base+'/messenger/e2ee/sdk/19.3.1/index.mjs')
        ]).then(responses=>responses.map(r=>r.status()));}
        assert.deepEqual(await endpoints(),[200,200,200]);
        try{
            await writeFile(license,corrupted);await utimes(license,info.atime,info.mtime);
            assert.deepEqual(await endpoints(),[426,426,503]);
        }finally{await writeFile(license,original);await utimes(license,info.atime,info.mtime);}
        assert.deepEqual(await endpoints(),[200,200,200]);
        console.log('HTTP SDK: две независимые сессии, повреждение LICENSE и восстановление: 200→426/503→200.');
    }
    const group=patch?await a.evaluate(async source=>(await window.__e2eeSmoke.transport.createEncryptedGroup(source)).dialog.uid,process.env.E2E_SOURCE_GROUP):null;
    let groupCursor=0;
    if(group){
        await a.evaluate(async({group,marker})=>window.__e2eeSmoke.conversation.send(group,marker+'-group-before'),{group,marker});
        const history=await b.evaluate(group=>window.__e2eeSmoke.conversation.receive(group,0),group);
        assert.equal(history.messages[0]?.text,marker+'-group-before');groupCursor=history.next_cursor;
    }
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
    console.log('С10: прежняя история и зашифрованные байты получены.');
    // Архив создаётся только на клиенте; его содержимое не передаётся стенду.
    const archive=await b.evaluate(async()=>{
        const s=window.__e2eeSmoke;
        return s.archiveApi.createEncryptedRoomKeyArchive({sdk:s.sdk,machine:s.machine,userUid:s.uid,passphrase:s.passphrase});
    });
    assert.ok(archive.keyCount>0); assert.ok(!archive.archive.includes(marker));
    console.log('С10: локальный зашифрованный архив подготовлен.');

    const profile=async page=>page.evaluate(async()=>{
        const s=window.__e2eeSmoke;const timings=[];
        for(let i=0;i<5;i++){const start=performance.now();await s.transport.getDevices(s.uid);timings.push(performance.now()-start);}
        timings.sort((a,b)=>a-b);return {median:timings[2],min:timings[0],max:timings[4]};
    });
    // Оператор имеет отдельную сессию: старые пользовательские вкладки
    // сохраняют память/IndexedDB, но отключены от сети на время закрытого updater.
    // Оператор не является третьим пользователем Messenger: не открываем
    // лишнюю вкладку с фоновым polling. A/B продолжают работать штатно.
    const operator=patch?await login(process.env.E2E_USER,{messenger:false}):null;
    async function moduleState(enabled,change){
        // Готовность подтверждается реальной строкой и кнопками ниже,
        // а не загрузкой всех ресурсов страницы.
        await operator.goto(base+'/admin/modules',{waitUntil:'domcontentloaded'});
        const row=operator.locator('.admin-users-table tbody tr').filter({has:operator.locator('td:first-child small',{hasText:'messenger'})});
        await row.waitFor({state:'visible'});
        if(change){
            const navigation=operator.waitForNavigation({waitUntil:'domcontentloaded'});
            await row.getByRole('button',{name:enabled?'Включить':'Отключить',exact:true}).click();
            const dialog=operator.locator('.wspace-dialog').last();
            if(await dialog.waitFor({state:'visible',timeout:1000}).then(()=>true,()=>false)){
                await dialog.locator('.wspace-dialog__button--danger, .wspace-dialog__button--primary').last().click();
            }
            await navigation;
        }
        await row.getByRole('button',{name:enabled?'Отключить':'Включить',exact:true}).waitFor({state:'visible'});
    }
    async function disabledRoutes(){
        const oldAsset=await operator.request.get(base+'/messenger/e2ee/sdk/index.mjs',{maxRedirects:0});
        const inbox=await operator.request.get(base+'/messenger/e2ee/inbox?device_id='+aid.id,{maxRedirects:0});
        assert.notEqual(oldAsset.status(),200);assert.notEqual(inbox.status(),200);
        const freshTab=await operator.context().newPage();
        const nav=await freshTab.goto(base+'/messenger/',{waitUntil:'domcontentloaded'});
        assert.ok(nav.status()!==200 || !await freshTab.evaluate(()=>Boolean(window.wspace?.messenger?.userUid)));
        await freshTab.close();
    }
    if(patch){
        console.log('HTTP SDK 18.9.0, пять полных GET: '+JSON.stringify(await profile(a)));
        // Перед защитной точкой закрываем Messenger; восстановленная БД должна оставить его закрытым.
        // Старую вкладку A оставляем открытой на неизменённом синтетическом профиле.
        await closeMachine(b);
        await moduleState(false,true);
        await a.context().setOffline(true);await b.context().setOffline(true);
        assert.equal(await a.evaluate(()=>navigator.onLine),false);assert.equal(await b.evaluate(()=>navigator.onLine),false);
        await disabledRoutes();
        for(const phase of ['migrations','postcheck']){
            const env={...process.env,E2E_INTERRUPT_PHASE:phase};delete env.E2E_EXPECT_BACKUP_TABLES_FILE;
            execFileSync(process.execPath,['tests/e2e/admin-update-interrupt.mjs'],{env,stdio:'inherit'});
            execFileSync(process.execPath,[process.env.E2E_OLD_SDK_INSTALLER,'--verify',process.env.E2E_APP_ROOT+'/modules/messenger/crypto/sdk'],{stdio:'inherit'});
            // Boot recovery мог завершить сессию; используем штатный вход оператора заново.
            await operator.goto(base+'/auth/login/');
            if(await operator.locator('#login').isVisible()){await operator.locator('#login').fill(process.env.E2E_USER);await operator.locator('#password').fill(process.env.E2E_PASSWORD);await Promise.all([operator.waitForURL(u=>!u.pathname.includes('/auth/login')),operator.getByRole('button',{name:'Войти',exact:true}).click()]);}
            await moduleState(false,false);await disabledRoutes();
        }
        execFileSync(process.execPath,['tests/e2e/admin-update-apply.mjs'],{stdio:'inherit'});
        execFileSync(process.execPath,['tools/install-messenger-e2ee-sdk.mjs','--verify',process.env.E2E_APP_ROOT+'/modules/messenger/crypto/sdk'],{stdio:'inherit'});
        await moduleState(false,false);await disabledRoutes();
        await moduleState(true,true);
        await a.context().setOffline(false);await b.context().setOffline(false);
        // Старый импортированный транспорт больше не может выполнять штатные операции.
        assert.equal(await a.evaluate(async dialog=>window.__e2eeSmoke.transport.participants(dialog).then(()=>false,()=>true),dialog),true);
        assert.equal(await a.evaluate(async({dialog,marker})=>window.__e2eeSmoke.conversation.send(dialog,marker+'-stale').then(()=>false,()=>true),{dialog,marker}),true);
    }
    // Старый клиент штатно пытается обратиться без маркера; все шесть
    // значимых операций проверяются отдельно, без искусственной конкуренции.
    async function staleRequests(page){
        return page.evaluate(async({base,dialog,uid})=>{
            const root=new URL(base).pathname+'/messenger/e2ee/';
            const token=window.wspace.security.getCSRFToken();
            const headers={'X-CSRF-Token':token,'Accept':'application/json','X-Requested-With':'XMLHttpRequest'};
            const readStatus=async(label,options,url=label)=>{
                try{
                    const response=await fetch(root+url,{credentials:'same-origin',cache:'no-store',...options});
                    await response.arrayBuffer();
                    return response.status;
                }catch(error){throw new Error('С10 HTTP '+label+': '+error.name+' '+error.message);}
            };
            const result=[];
            for(const route of ['room-events','send','prekeys']){
                result.push(await readStatus(route,{method:'POST',headers:{...headers,'Content-Type':'application/x-www-form-urlencoded'},body:'payload=%7B%7D'}));
            }
            result.push(await readStatus('inbox',{headers},'inbox?device_id='+window.__e2eeSmoke.id));
            result.push(await readStatus('media',{headers},'media/'+uid));
            const form=new FormData();form.append('dialog_uid',dialog);form.append('attachment_uid',crypto.randomUUID());
            form.append('file',new Blob([new Uint8Array(33)],{type:'application/octet-stream'}),'encrypted.bin');
            result.push(await readStatus('upload',{method:'POST',headers,body:form}));
            return result;
        },{base,dialog,uid:old.uid});
    }
    async function assets(page){
        // Прямые проверки установленного SDK: не только MIME, но и все байты
        // закреплённого WASM. При отказе диагностируем, не превращая повтор в PASS.
        const pathname=new URL(base).pathname+'/messenger/e2ee/sdk/19.3.1/pkg/matrix_sdk_crypto_wasm_bg.wasm';
        const expectedWasm='b88c2f3fdc9476afa004735c06119075cced1a45f8d8ca7f64af3ee00b2db2c5';
        const headersOnly=headers=>({
            length:headers['content-length']??headers['Content-Length']??null,
            encoding:headers['content-encoding']??headers['Content-Encoding']??null
        });
        const network=new Map();
        const cdp=patch&&process.env.E2E_E2EE_BROWSER!=='firefox'?await page.context().newCDPSession(page):null;
        if(cdp){
            cdp.on('Network.requestWillBeSent',event=>{
                if(new URL(event.request.url).pathname===pathname)network.set(event.requestId,{received:0,encoded:0});
            });
            cdp.on('Network.responseReceived',event=>{
                const row=network.get(event.requestId);
                if(row)Object.assign(row,{status:event.response.status,...headersOnly(event.response.headers)});
            });
            cdp.on('Network.dataReceived',event=>{
                const row=network.get(event.requestId);
                if(row){row.received+=event.dataLength;row.encoded+=event.encodedDataLength;}
            });
            cdp.on('Network.loadingFinished',event=>{
                const row=network.get(event.requestId);
                if(row)row.finished=event.encodedDataLength;
            });
            cdp.on('Network.loadingFailed',event=>{
                const row=network.get(event.requestId);
                if(row)row.failure=event.errorText;
            });
            await cdp.send('Network.enable');
        }
        try{
            const result=await page.evaluate(async base=>{
                const root=new URL(base).pathname+'/messenger/e2ee/';
                const result={received:0};
                try{
                    const sdk=await fetch(root+'sdk/19.3.1/pkg/matrix_sdk_crypto_wasm_bg.wasm',{cache:'no-store',signal:AbortSignal.timeout(10000)});
                    Object.assign(result,{status:sdk.status,mime:sdk.headers.get('content-type'),cache:sdk.headers.get('cache-control'),
                        length:sdk.headers.get('content-length'),encoding:sdk.headers.get('content-encoding')});
                    // Реальный SDK сначала импортирует JS bindings, а затем
                    // initAsync сразу потребляет поток WASM (instantiateStreaming).
                    // Проверочный GET уже после initAsync также немедленно читаем,
                    // не удерживая тело до дополнительных JS/stale заголовков.
                    const chunks=[];
                    const reader=sdk.body.getReader();
                    for(;;){
                        const {done,value}=await reader.read();
                        if(done)break;
                        chunks.push(value);result.received+=value.byteLength;
                    }
                    const merged=new Uint8Array(result.received);
                    let offset=0;
                    for(const chunk of chunks){merged.set(chunk,offset);offset+=chunk.byteLength;}
                    const digest=async data=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',data)),v=>v.toString(16).padStart(2,'0')).join('');
                    result.sha256=await digest(merged);
                    const js=await fetch(root+'sdk/19.3.1/pkg/matrix_sdk_crypto_wasm_bg.js',{cache:'no-store',signal:AbortSignal.timeout(10000)});
                    const jsBody=await js.arrayBuffer();
                    Object.assign(result,{jsStatus:js.status,jsMime:js.headers.get('content-type'),jsCache:js.headers.get('cache-control'),
                        jsLength:js.headers.get('content-length'),jsEncoding:js.headers.get('content-encoding'),
                        jsReceived:jsBody.byteLength,jsSha256:await digest(jsBody)});
                    const stale=await fetch(root+'sdk/index.mjs',{redirect:'manual',cache:'no-store',signal:AbortSignal.timeout(10000)});
                    await stale.arrayBuffer();
                    result.stale=stale.status;
                }catch(error){result.error=error.name;}
                return result;
            },base);
            console.log('С10 WASM browser '+JSON.stringify(result));
            if(result.error||result.sha256!==expectedWasm||result.status!==200){
                if(patch){
                    const file=process.env.E2E_APP_ROOT+'/modules/messenger/crypto/sdk/pkg/matrix_sdk_crypto_wasm_bg.wasm';
                    console.log('С10 WASM disk '+JSON.stringify({bytes:(await stat(file)).size,sha256:createHash('sha256').update(await readFile(file)).digest('hex')}));
                    // Независимый HTTP-клиент в той же авторизованной сессии.
                    // Три ограниченных GET диагностируют сетевой отказ; исходная
                    // ошибка ниже остаётся блокирующей даже после успешного GET.
                    for(let i=0;i<3;i++){
                        let response;
                        try{
                            response=await page.request.get(new URL(pathname,base).href,{timeout:10000,maxRedirects:0});
                            const body=await response.body();
                            console.log('С10 WASM API '+JSON.stringify({attempt:i+1,status:response.status(),...headersOnly(response.headers()),
                                bytes:body.length,sha256:createHash('sha256').update(body).digest('hex')}));
                        }catch(error){
                            console.log('С10 WASM API '+JSON.stringify({attempt:i+1,error:error.name,timeout:error.name==='TimeoutError'}));
                        }finally{await response?.dispose();}
                    }
                }
            }
            assert.equal(result.error,undefined,'Первоначальный GET WASM/JS не завершился');
            assert.equal(result.status,200);assert.equal(result.sha256,expectedWasm);
            if(result.length!==null && !result.encoding)assert.equal(result.received,Number(result.length));
            assert.match(result.mime,/application\/wasm/);assert.match(result.cache,/no-store/);
            assert.equal(result.jsStatus,200);
            assert.equal(result.jsSha256,'e69914a982f0b777ec0c086384b70b46ae8a04591208058b728d99b05099204e');
            if(result.jsLength!==null && !result.jsEncoding)assert.equal(result.jsReceived,Number(result.jsLength));
            assert.match(result.jsMime,/javascript/);assert.match(result.jsCache,/no-store/);assert.notEqual(result.stale,200);
        }finally{
            if(cdp){
                console.log('С10 WASM CDP '+JSON.stringify([...network.values()]));
                await cdp.detach();
            }
        }
    }
    const rejected=await staleRequests(a);
    if(patch){assert.ok(rejected.every(status=>[401,403,419,426].includes(status)));console.log('С10: старый профиль, защищённые маршруты '+JSON.stringify(rejected));}
    else{assert.deepEqual(rejected,[426,426,426,426,426,426]);await assets(a);}
    if(patch){await closeMachine(a);}
    else{await closeMachine(b);}
    async function reopen(page,username,identity){
        await page.goto(base+'/messenger/');
        if(await page.locator('#login').isVisible()){
            await page.locator('#login').fill(username); await page.locator('#password').fill(process.env.E2E_PASSWORD);
            await Promise.all([page.waitForURL(u=>!u.pathname.includes('/auth/login')),page.getByRole('button',{name:'Войти',exact:true}).click()]);
            await page.goto(base+'/messenger/');
        }
        await page.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
        return initialize(page,identity.id,false);
    }
    if(patch){
        assert.deepEqual(await reopen(a,process.env.E2E_USER,aid),aid);
        assert.deepEqual(await staleRequests(a),[426,426,426,426,426,426]);await assets(a);
        console.log('HTTP SDK 19.3.1, пять полных GET: '+JSON.stringify(await profile(a)));
    }
    const reloaded=await reopen(b,process.env.E2E_TARGET_USER,bid);
    const cacheState=await b.evaluate(async()=>{
        const names=await caches.keys();const urls=[];
        for(const name of names){for(const request of await (await caches.open(name)).keys())urls.push(request.url);}
        return {sdk:urls.some(url=>url.includes('/messenger/e2ee/sdk/')),workers:(await navigator.serviceWorker.getRegistrations()).length};
    });
    assert.equal(cacheState.sdk,false);console.log('С10 CacheStorage: SDK не сохранён, регистраций SW: '+cacheState.workers);
    assert.deepEqual(reloaded,bid);
    console.log('С10: идентичность после повторного открытия совпала.');
    const reopened=await b.evaluate(async({dialog,uid})=>{
        const s=window.__e2eeSmoke;
        const history=await s.conversation.receive(dialog,0);
        const message=history.messages.find(m=>m.attachment?.uid===uid);
        return {text:history.messages.find(m=>m.type==='text')?.text,bytes:Array.from(await s.conversation.receiveFile(dialog,message.attachment))};
    },{dialog,uid:old.uid});
    assert.equal(reopened.text,old.text);assert.deepEqual(reopened.bytes,bytes);
    if(group){
        const history=await b.evaluate(group=>window.__e2eeSmoke.conversation.receive(group,0),group);
        assert.equal(history.messages[0]?.text,marker+'-group-before');
        await b.evaluate(async({group,marker})=>window.__e2eeSmoke.conversation.send(group,marker+'-group-after'),{group,marker});
        const received=await a.evaluate(async({group,groupCursor})=>window.__e2eeSmoke.conversation.receive(group,groupCursor),{group,groupCursor});
        assert.deepEqual(received.messages.map(m=>m.text),[marker+'-group-after']);
    }
    await b.evaluate(async({dialog,marker})=>window.__e2eeSmoke.conversation.send(dialog,marker+'-reply'),{dialog,marker});
    const response=await a.evaluate(async({dialog,cursor})=>(await window.__e2eeSmoke.conversation.receive(dialog,cursor)).messages.map(m=>m.text),{dialog,cursor:old.cursor});
    assert.deepEqual(response,[marker+'-reply']);
    if(patch){
        // После успешного commit новый SDK уже открыл прежние IndexedDB и
        // обменялся сообщениями. Возврат старого кода — только offline.
        await closeMachine(a);await closeMachine(b);
        await moduleState(false,true);await disabledRoutes();
        execFileSync('bash',['tests/support/messenger-e2ee-signed-patch.sh','offline-old'],{stdio:'inherit'});
        const oldUrl=base+'/messenger/e2ee/sdk/index.mjs';
        assert.equal(await a.request.get(oldUrl,{timeout:3000}).then(()=>false,()=>true),true);
        const offlineTab=await a.context().newPage();
        assert.equal(await offlineTab.goto(base+'/messenger/',{timeout:3000}).then(()=>false,()=>true),true);
        await offlineTab.close();
        execFileSync('bash',['tests/support/messenger-e2ee-signed-patch.sh','offline-fixed'],{stdio:'inherit'});
        // Никакой браузерный профиль не открывался старым SDK после перехода.
        await moduleState(false,false);await disabledRoutes();await moduleState(true,true);
        assert.deepEqual(await reopen(a,process.env.E2E_USER,aid),aid);
        assert.deepEqual(await reopen(b,process.env.E2E_TARGET_USER,bid),bid);
        const persisted=await b.evaluate(async({dialog,uid})=>{
            const s=window.__e2eeSmoke;const history=await s.conversation.receive(dialog,0);
            const file=history.messages.find(m=>m.attachment?.uid===uid);
            return {text:history.messages.map(m=>m.text),bytes:Array.from(await s.conversation.receiveFile(dialog,file.attachment))};
        },{dialog,uid:old.uid});
        assert.ok(persisted.text.includes(old.text));assert.ok(persisted.text.includes(marker+'-reply'));assert.deepEqual(persisted.bytes,bytes);
        await operator.close();
    }
    const fresh=await login(process.env.E2E_TARGET_USER);
    const freshIdentity=await initialize(fresh,'SDK_C_'+nonce);await confirm(fresh,aid);await confirm(fresh,bid);
    const restored=await fresh.evaluate(async({dialog,archive,uid})=>{
        const s=window.__e2eeSmoke;
        const result=await s.archiveApi.restoreEncryptedRoomKeyArchive({sdk:s.sdk,machine:s.machine,userUid:s.uid,passphrase:s.passphrase,archive});
        await s.trust.recordRestoredRoomKeys(result.sessions);
        const previous=await s.conversation.receive(dialog,0);
        const attachment=previous.messages.find(m=>m.attachment?.uid===uid);
        return {count:result.importedCount,text:previous.messages.find(m=>m.type==='text')?.text,bytes:Array.from(await s.conversation.receiveFile(dialog,attachment.attachment))};
    },{dialog,archive:archive.archive,uid:old.uid});
    assert.ok(restored.count>0); assert.equal(restored.text,old.text);assert.deepEqual(restored.bytes,bytes);
    console.log('С10: архив прочитан настоящим SDK на отдельном профиле.');
    if(patch){
        await b.evaluate(async id=>window.__e2eeSmoke.transport.revokeDevice(id),freshIdentity.id);
        const live=await b.evaluate(async()=>{const s=window.__e2eeSmoke;return (await s.transport.getDevices(s.uid)).devices.map(d=>d.device_id);});
        assert.ok(!live.includes(freshIdentity.id));
        const revoked=await fresh.request.get(base+'/messenger/e2ee/inbox?device_id='+freshIdentity.id,{headers:{'X-Notes-E2EE-SDK':'19.3.1'},maxRedirects:0});
        assert.notEqual(revoked.status(),200);
    }
    await closeMachine(fresh); await closeMachine(a);await closeMachine(b);
    let timeout;try{await Promise.race([Promise.all([...pending]),new Promise(resolve=>{timeout=setTimeout(resolve,15000);})]);}finally{clearTimeout(timeout);}
    if(protectedOpen.size)console.error('Незавершённые защищённые HTTP-тела: '+JSON.stringify([...protectedOpen.values()]));
    assert.equal(protectedSettled,protectedBodies,'Не все реальные защищённые HTTP-ответы прочитаны');
    assert.equal(protectedUnread,0,'Часть защищённых HTTP-тел не доступна для проверки');
    assert.deepEqual(violations,[]);
    console.log(JSON.stringify({messengerRequests,checkedBodies,unreadBodies,pendingBodies:pending.length-checkedBodies-unreadBodies,protectedBodies,wsFrames}));
    if(process.env.E2E_LEAK_MARKER_FILE)await writeFile(process.env.E2E_LEAK_MARKER_FILE,marker+'\n');
    console.log('Реальный Notes HTTP: независимые сессии, сверка устройств, текст/вложение, повторное открытие, ответ, барьер 426, MIME/no-store; контрольный текст отсутствует в проверенных E2EE запросах/ответах.');
}finally{
    await Promise.all(contexts.map(c=>c.close()));await browser.close();
}
