import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { writeFile,readFile,stat,utimes } from 'node:fs/promises';
import { execFileSync,spawn } from 'node:child_process';
import { openSync,closeSync } from 'node:fs';
import { join } from 'node:path';
import { once } from 'node:events';
import { createHash } from 'node:crypto';
const patch=process.env.E2E_SAME_VERSION_PATCH==='1';
const cohost=!patch&&process.env.E2E_REALTIME_COHOST==='1';
const {chromium,firefox}=createRequire(import.meta.url)('playwright');
const base=(process.env.E2E_ORIGIN||'http://127.0.0.1:18093')+(process.env.E2E_BASE_PATH||'/workspace');
const nonce=Date.now().toString(36);
const marker='S10-HTTP-'+nonce;
const markerFile=marker+'-file.bin';
const bytes=Array.from(new TextEncoder().encode(marker+'-bytes'));
const browser=await (process.env.E2E_E2EE_BROWSER==='firefox'?firefox:chromium).launch({headless:true});
const contexts=[];
const violations=[];
// Синтетический контрольный текст известен серверной проверке даже при
// остановке браузера: это не меняет неуспешный статус браузерного сценария.
if(process.env.E2E_LEAK_MARKER_FILE)await writeFile(process.env.E2E_LEAK_MARKER_FILE,marker+'\n');
const pending=[];
const protectedOpen=new Map();
const protectedRecords=new WeakMap();
const protectedActive=new Map();
const observedPages=new WeakMap();
const transitionByPage=new WeakMap();
const protectedFailures=[];
const protectedWithoutHeaders=[];
let messengerRequests=0,checkedBodies=0,unreadBodies=0,wsFrames=0,protectedBodies=0,protectedSettled=0,protectedUnread=0,protectedStarted=0,pageSerial=0,apiChecked=0,apiUnread=0;
const hasMarker=value=>[marker,markerFile].some(part=>Buffer.from(value||'').includes(Buffer.from(part)));
const inspectFrame=payload=>{wsFrames++;if(hasMarker(payload))violations.push('websocket');};
const nativeEvidence=new WeakMap();
function nativeProof(page){
    if(!nativeEvidence.has(page))nativeEvidence.set(page,{wsAuthorized:0,wsReceived:0,wsDialogs:new Set(),wsSearchMessages:0,wsSearchAll:0,wsSearchMessagesSent:0,wsSearchAllSent:0,wsValidationErrors:0,lpStarted:0,lpResponses:0,lpDialogs:new Set(),lpActive:new Set(),lpOutcome:new WeakMap(),lpStatusCounts:{}});
    return nativeEvidence.get(page);
}
function nativeEvent(page,event,transport){
    if(!event||typeof event!=='object')return;
    const proof=nativeProof(page);
    if(transport==='ws'){
        if(event.action==='Authorized')proof.wsAuthorized++;
        if(event.action==='search_messages')proof.wsSearchMessages++;
        if(event.action==='search_all')proof.wsSearchAll++;
        if(event.action==='error'&&event.code==='validation_error')proof.wsValidationErrors++;
    }
    if(event.action==='get_dialogs'&&Array.isArray(event.dialogs)){
        for(const row of event.dialogs){
            if(row.encryption_mode==='e2ee'&&typeof row.uid==='string'){
                (transport==='ws'?proof.wsDialogs:proof.lpDialogs).add(row.uid);
            }
        }
    }
}
function inspectNativeSent(page,payload){
    if(!cohost)return;
    try{
        const event=JSON.parse(Buffer.from(payload).toString('utf8')),proof=nativeProof(page);
        if(event.action==='SearchSocket:messages')proof.wsSearchMessagesSent++;
        if(event.action==='SearchSocket:all')proof.wsSearchAllSent++;
    }catch(_){}
}
function inspectNativeFrame(page,payload){
    if(!cohost)return;
    const proof=nativeProof(page);proof.wsReceived++;
    try{nativeEvent(page,JSON.parse(Buffer.from(payload).toString('utf8')),'ws');}catch(_){/* Обычные нетекстовые кадры учитываются только счётчиком. */}
}
function inspectPollBody(page,response,body){
    if(!cohost||!new URL(response.url()).pathname.endsWith('/messenger/realtime/poll'))return;
    const proof=nativeProof(page),outcome=proof.lpOutcome.get(response.request());
    if(outcome)outcome.bodyRead=true;
    if(response.status()!==200)return;
    try{
        const data=JSON.parse(body.toString('utf8'));
        if(data.status==='ok'&&data.transport==='long_poll'&&!data.suspended&&Array.isArray(data.events)){
            if(outcome)outcome.events=data.events.length;
            nativeProof(page).lpResponses++;
            for(const event of data.events)nativeEvent(page,event,'lp');
        }
    }catch(_){/* Некорректное тело не учитываем как доказательство Long Poll. */}
}
const isProtected=url=>url.includes('/messenger/e2ee/')&&!url.includes('/sdk/')&&!url.includes('/client/');
const safeRoute=url=>new URL(url,base).pathname.replace(new RegExp('/media/[^/]+$'),'/media/:uid');
function newProtectedRecord(page,request){
    const row={id:++protectedStarted,page:observedPages.get(page),route:safeRoute(request.url()),method:request.method(),status:null,phase:transitionByPage.get(page)};
    row.done=new Promise(resolve=>{row.resolve=resolve;});
    protectedRecords.set(request,row);protectedActive.get(page).set(row.id,row);
    return row;
}
function metadata(row){
    return {id:row.id,page:row.page,route:row.route,method:row.method,status:row.status,phase:row.phase??null,failedPhase:row.failedPhase??null,failed:row.failed??null,error:row.error??null};
}
function finishProtected(page,row){
    protectedActive.get(page).delete(row.id);row.resolve();
}
function observePage(page){
    if(observedPages.has(page))return;
    observedPages.set(page,++pageSerial);protectedActive.set(page,new Map());transitionByPage.set(page,'active');
    page.on('request',req=>{
        if(!req.url().includes('/messenger/'))return;
        messengerRequests++;
        if(cohost&&new URL(req.url()).pathname.endsWith('/messenger/realtime/poll')){
            const proof=nativeProof(page);proof.lpStarted++;proof.lpActive.add(req);
            proof.lpOutcome.set(req,{status:null,headersAt:null,bodyRead:false,events:null,finished:false});
        }
        if(hasMarker(req.url())||hasMarker(req.postData()||''))violations.push('request');
        if(isProtected(req.url()))newProtectedRecord(page,req);
    });
    if(cohost){
        const finishPoll=request=>{
            const proof=nativeProof(page),outcome=proof.lpOutcome.get(request);
            if(outcome)outcome.finished=true;
            proof.lpActive.delete(request);
        };
        page.on('requestfinished',finishPoll);page.on('requestfailed',finishPoll);
    }
    page.on('response',response=>{
        if(!response.url().includes('/messenger/')||response.url().includes('/sdk/')||response.url().includes('/client/'))return;
        const request=response.request();
        if(cohost){
            const outcome=nativeProof(page).lpOutcome.get(request);
            if(outcome){outcome.status=response.status();outcome.headersAt=Date.now();const counts=nativeProof(page).lpStatusCounts;counts[outcome.status]=(counts[outcome.status]||0)+1;}
        }
        const protectedRoute=isProtected(response.url());
        let row=protectedRoute?protectedRecords.get(request):null;
        if(protectedRoute&&!row){violations.push('missing-protected-request');row=newProtectedRecord(page,request);}
        if(row){
            row.status=response.status();protectedBodies++;
            protectedOpen.set(row.id,row);
        }
        const isRedirect=response.status()>=300&&response.status()<400;
        if(isRedirect&&hasMarker(response.headers().location||''))violations.push('redirect');
        // Даже protected redirect нельзя засчитать по одним заголовкам.
        // Если браузер не предоставляет его тело, это блокирующий unread.
        if(isRedirect&&!row)return;
        const bodyPromise=response.body();
        const reading=bodyPromise.then(body=>{checkedBodies++;if(hasMarker(body))violations.push('response');inspectPollBody(page,response,body);}).catch(error=>{
            unreadBodies++;
            if(row){protectedUnread++;row.error=error.name;protectedFailures.push(row);}
        }).finally(()=>{
            if(row){protectedSettled++;protectedOpen.delete(row.id);finishProtected(page,row);}
        });
        if(cohost){const outcome=nativeProof(page).lpOutcome.get(request);if(outcome)outcome.bodyDone=reading;}
        pending.push(reading);
    });
    page.on('websocket',ws=>{
        ws.on('framesent',frame=>{inspectFrame(frame.payload);inspectNativeSent(page,frame.payload);});
        ws.on('framereceived',frame=>{inspectFrame(frame.payload);inspectNativeFrame(page,frame.payload);});
    });
    page.on('requestfailed',request=>{
        if(!request.url().includes('/messenger/e2ee/'))return;
        const rawFailure=request.failure()?.errorText||'unknown';
        const failure=/^[A-Za-z0-9_: .-]{1,80}$/.test(rawFailure)?rawFailure:'other';
        const row=protectedRecords.get(request);
        if(row){
            row.failed=failure;row.failedPhase=transitionByPage.get(page);
            if(row.status===null){
                // HTTP-заголовки не получены: отдельно учитываем транспортный
                // отказ, а не утверждаем, что тело было проверено.
                protectedWithoutHeaders.push(row);finishProtected(page,row);
            }
            console.log('С10 protected requestfailed '+JSON.stringify(metadata(row)));
        }else console.log('С10: сетевой отказ '+request.method()+' '+safeRoute(request.url())+' '+failure);
    });
}
// Плановая навигация не должна уничтожать доступ к уже начатому HTTP-телу.
// Не перехватываем/не отменяем новые фоновые запросы, не ждём весь networkidle;
// только текущие protected операции должны успеть перед штатным переходом.
async function drainProtected(page,phase){
    const rows=protectedActive.get(page);
    if(!rows?.size)return;
    const deadline=Date.now()+15000;
    let waited=0;
    while(rows.size){
        const current=[...rows.values()];
        const remaining=deadline-Date.now();
        if(remaining<=0)throw Error('С10: не завершены protected операции перед '+phase+' '+JSON.stringify(current.map(metadata)));
        let timer;
        try{
            const complete=await Promise.race([
                Promise.all(current.map(row=>row.done)).then(()=>true),
                new Promise(resolve=>{timer=setTimeout(()=>resolve(false),remaining);})
            ]);
            if(!complete)throw Error('С10: прервано ожидание protected операций перед '+phase+' '+JSON.stringify([...rows.values()].map(metadata)));
        }finally{clearTimeout(timer);}
        waited+=current.length;
    }
    console.log('С10 protected drain '+JSON.stringify({page:observedPages.get(page),phase,waited}));
}
async function observedGoto(page,url,options){
    await drainProtected(page,'navigation');
    transitionByPage.set(page,'navigation');
    try{return await page.goto(url,options);}finally{transitionByPage.set(page,'active');}
}
async function observedClose(page){
    await drainProtected(page,'close');
    transitionByPage.set(page,'close');
    await page.close();
}
async function protectedApiGet(page,url,options){
    const row={id:++protectedStarted,page:observedPages.get(page),route:safeRoute(url),method:'GET',status:null};
    assert.ok(isProtected(url));
    if(hasMarker(url))violations.push('api-request');
    let response;
    try{
        response=await page.request.get(url,{...options,maxRedirects:0});
        row.status=response.status();protectedBodies++;
        const body=await response.body().catch(error=>{
            protectedUnread++;unreadBodies++;apiUnread++;row.error=error.name;protectedFailures.push(row);
            throw error;
        }).finally(()=>{protectedSettled++;});
        checkedBodies++;apiChecked++;
        if(hasMarker(body))violations.push('api-response');
        if(hasMarker(response.headers().location||''))violations.push('api-redirect');
        return response.status();
    }catch(error){
        if(row.status===null){row.error=error.name;protectedWithoutHeaders.push(row);}
        console.log('С10 protected API failure '+JSON.stringify(metadata(row)));
        throw error;
    }finally{await response?.dispose();}
}
// Воспроизводим только штатную потерю/возврат собственного loopback-WS
// в одноразовом CI, не подменяем серверные события или транспорт шифрования.
let wsServer=null;
async function startCohost(){
    assert.equal(process.env.CI,'true');
    assert.equal(new URL(base).origin,'http://127.0.0.1:18093');
    assert.equal(process.env.DBHOST,'127.0.0.1');
    assert.equal(process.env.DBNAME,'ajax_browser_lifecycle');
    const log=join(process.env.RUNNER_TEMP,'e2ee-real-ws.log');
    assert.equal(process.env.E2E_WS_LOG_FILE,log);
    const fd=openSync(log,'a',0o600);
    let startupError=null;
    try{wsServer=spawn('php',['ws_server/server.php','run'],{stdio:['ignore',fd,fd]});wsServer.once('error',error=>{startupError=error.name;});}finally{closeSync(fd);}
    for(let i=0;i<80;i++){
        if(startupError||wsServer.exitCode!==null||wsServer.signalCode!==null)throw Error('С10: штатный тестовый WS остановился при запуске');
        try{execFileSync('php',['ws_server/server.php','status'],{stdio:'ignore'});return;}catch(_){}
        await new Promise(resolve=>setTimeout(resolve,250));
    }
    throw Error('С10: не запущен штатный loopback WS');
}
async function stopCohost(){
    const process=wsServer;wsServer=null;
    if(!process||!process.pid||process.exitCode!==null||process.signalCode!==null)return;
    const stopped=once(process,'exit');
    process.kill('SIGTERM');
    let timer;
    try{
        const done=await Promise.race([stopped.then(()=>true),new Promise(resolve=>{timer=setTimeout(()=>resolve(false),5000);})]);
        if(!done){process.kill('SIGKILL');await stopped;throw Error('С10: штатный loopback WS не завершился');}
    }finally{clearTimeout(timer);}
}
async function waitNative(predicate,reason){
    const deadline=Date.now()+30000;
    while(Date.now()<deadline){
        if(predicate())return;
        await new Promise(resolve=>setTimeout(resolve,50));
    }
    throw Error('С10: нет доказательства '+reason);
}
async function waitWebsocket(page){
    try{
        await page.waitForFunction(()=>window.wspace?.messenger?.socketAuthorized===true
            && window.wspace.messenger.longPollActive===false);
    }catch(error){
        const proof=nativeProof(page);
        const state=await page.evaluate(()=>{
            const app=window.wspace?.messenger;
            return {socketAuthorized:app?.socketAuthorized??null,longPollActive:app?.longPollActive??null,
                readyState:app?.socket?.readyState??null,reconnectAttempt:app?.reconnectAttempt??null};
        }).catch(()=>null);
        console.log('С10 WS STARTUP '+JSON.stringify({browser:process.env.E2E_E2EE_BROWSER,authorized:proof.wsAuthorized,received:proof.wsReceived,state}));
        throw error;
    }
}
async function openNativeProtected(page,dialog){
    await page.setViewportSize({width:1440,height:900});
    const search=page.locator('#dialog-search');
    await search.fill('CI-нет-диалога-'+nonce);
    await page.locator('#dialog-list-empty').getByText('Чаты не найдены',{exact:true}).waitFor();
    await search.fill('');
    const card=page.locator('.messenger-dialog-item[data-dialog-uid="'+dialog+'"]');
    await card.waitFor();
    assert.equal(await card.locator('.messenger-dialog-item__preview').textContent(),'Только сквозное шифрование');
    assert.equal(hasMarker(await card.textContent()),false);
    await card.click();
    await page.waitForFunction(()=>document.querySelector('#messenger-app')?.dataset.dialogMode==='e2ee');
    await page.locator('#messenger-e2ee-panel').waitFor();
    assert.equal(await page.locator('#message-input').isDisabled(),true);
    assert.equal(await page.locator('#message-send-button').isDisabled(),true);
}
async function verifyNativeSearch(page){
    const proof=nativeProof(page),validationBefore=proof.wsValidationErrors;
    const menu=page.getByRole('button',{name:'Действия с чатом',exact:true});
    const opener=page.getByRole('button',{name:'Поиск сообщений',exact:true});
    if(await menu.isVisible())await menu.click();
    await opener.click();
    const modal=page.getByRole('dialog',{name:'Поиск сообщений',exact:true});
    const input=modal.getByRole('searchbox',{name:'Поисковый запрос'});
    // Пользовательская строка запроса не является автоматически раскрытым
    // содержимым. Ищем уникальную часть синтетического маркера, не отправляя
    // полный контрольный текст в обычный поиск.
    const query=marker.slice(0,-2);
    const beforeChat=proof.wsSearchMessages,beforeChatSent=proof.wsSearchMessagesSent;
    await input.fill(query);await input.press('Enter');
    await waitNative(()=>proof.wsSearchMessages>beforeChat&&proof.wsSearchMessagesSent>beforeChatSent,'штатного запроса и ответа поиска в чате через WS');
    await modal.getByText('Ничего не найдено',{exact:true}).waitFor();
    // Быстрая смена области при непустом запросе: обычные события кнопок
    // в одном пользовательском цикле, без сетевой имитации.
    const beforeAll=proof.wsSearchAll,beforeAllSent=proof.wsSearchAllSent;
    const chatSent=proof.wsSearchMessagesSent;
    await modal.getByRole('group',{name:'Область поиска'}).evaluate(tabs=>{
        const buttons=Array.from(tabs.querySelectorAll('button'));
        buttons[1].click();buttons[0].click();buttons[1].click();
    });
    assert.equal(await modal.getByRole('button',{name:'Во всех чатах',exact:true}).getAttribute('aria-pressed'),'true');
    try{await waitNative(()=>proof.wsSearchAll>beforeAll&&proof.wsSearchAllSent>beforeAllSent,'штатного запроса и ответа поиска во всех чатах через WS');}
    catch(error){
        console.log('С10 NATIVE SEARCH '+JSON.stringify({chatRequests:proof.wsSearchMessagesSent,chatResponses:proof.wsSearchMessages,globalRequests:proof.wsSearchAllSent,globalResponses:proof.wsSearchAll,
            validationErrors:proof.wsValidationErrors}));
        throw error;
    }
    await modal.getByText('Ничего не найдено',{exact:true}).waitFor();
    assert.equal(proof.wsSearchMessagesSent,chatSent,'Быстрая смена области отправила промежуточный запрос');
    assert.equal(proof.wsSearchAllSent,beforeAllSent+1,'Не сохранён один итоговый запрос');
    assert.equal(proof.wsSearchAll,beforeAll+1,'Не подтверждён ответ итоговой области');
    assert.equal(hasMarker(await modal.textContent()),false);
    await modal.getByRole('button',{name:'Закрыть поиск',exact:true}).click();
    await modal.waitFor({state:'hidden'});
    assert.equal(proof.wsValidationErrors,validationBefore,'Штатный поиск получил ошибку валидации');
    console.log('С10 NATIVE SEARCH '+JSON.stringify({chatRequests:proof.wsSearchMessagesSent,chatResponses:proof.wsSearchMessages,globalRequests:proof.wsSearchAllSent,globalResponses:proof.wsSearchAll,validationErrors:proof.wsValidationErrors}));
}
async function login(username,{messenger=true}={}){
    const context=await browser.newContext();
    contexts.push(context);
    context.on('page',observePage);
    const page=await context.newPage();
    observePage(page);
    await page.goto(base+'/auth/login/');
    await page.locator('#login').fill(username);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    await Promise.all([page.waitForURL(url=>!url.pathname.includes('/auth/login')),page.getByRole('button',{name:'Войти',exact:true}).click()]);
    if(messenger){
        if(patch){
            // Старый установленный код до подписанного обновления ещё не
            // содержит границы документной навигации.
            await observedGoto(page,base+'/messenger/');
        }else{
            await page.waitForFunction(()=>Boolean(window.wspace?.navigation));
            await page.evaluate(()=>{window.__dashboardDocumentProbe=true;});
            const [response]=await Promise.all([
                page.waitForNavigation({waitUntil:'domcontentloaded'}),
                page.locator('.sidebar__menu [data-nav-key="messenger"]').click()
            ]);
            assert.ok(response);
            const csp=response.headers()['content-security-policy']||'';
            assert.ok(csp.includes("'wasm-unsafe-eval'"));
            assert.ok(!csp.includes("'unsafe-eval'"));
            assert.equal(await page.evaluate(()=>window.__dashboardDocumentProbe),undefined);
        }
        await page.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
    }
    return page;
}
async function initialize(page,id,first=true,oldSdk=false){
    return page.evaluate(async({id,first,base,oldSdk,marker})=>{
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
        const staleResponses=[];
        // Старый транспорт на точном ec15ed7 отвергает !ok до чтения тела.
        // В испытании двух прежних participants после обновления требуется
        // фактическое содержимое HTTP426, а не только заголовки. Используем
        // штатный fetchRequest, не подменяем URL/options/HTTP status/Response.
        // Успешные ответы и все остальные запросы остаются неизменными.
        const fetchRequest=async(url,options)=>{
            const response=await globalThis.fetch(url,options);
            if(oldSdk&&options?.method==='GET'&&new URL(url,location.origin).pathname.endsWith('/messenger/e2ee/participants')&&response.status===426){
                const body=await response.arrayBuffer();
                const text=new TextDecoder().decode(body);
                staleResponses.push({status:response.status,bytes:body.byteLength,dataStatus:JSON.parse(text).status,
                    cache:response.headers.get('cache-control'),markerPresent:text.includes(marker)});
            }
            return response;
        };
        const transport=http.createMessengerE2eeTransport({messengerPath:new URL(base).pathname+'/messenger',getCsrfToken:()=>window.wspace.security.getCSRFToken(),fetchRequest});
        const keys=machine.identityKeys;
        const signing=keys.ed25519.toBase64(),agreement=keys.curve25519.toBase64();
        const code=await pairing.deviceComparisonCode({userUid:uid,deviceId:id,signingKey:signing,agreementKey:agreement});
        if(first)await bootstrap.publishInitialKeys(machine,uid,id,(route,body)=>route==='/e2ee/devices'?transport.registerDevice(body.device_id,body.identity):transport.publishPrekeys(body.device_id,body.keys));
        await trust.pin(uid,id,signing,()=>true);
        const conversation=createE2eeConversation({sdk,machine,transport,trust,userUid:uid,deviceId:id});
        window.__e2eeSmoke={uid,id,sdk,machine,db,trust,transport,conversation,pairing,archiveApi,passphrase,staleResponses};
        return {uid,id,signing,agreement,code};
    },{id,first,base,oldSdk,marker});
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
    // Начальная авторизация в обычном доступном WS, затем реальный
    // останов/резервный канал и восстановление ниже.
    if(cohost)await startCohost();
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
            protectedApiGet(a,base+'/messenger/e2ee/devices?user_uid='+aid.uid,{headers}),
            protectedApiGet(b,base+'/messenger/e2ee/devices?user_uid='+bid.uid,{headers}),
            a.request.get(base+'/messenger/e2ee/sdk/19.3.1/index.mjs').then(async response=>{const status=response.status();await response.dispose();return status;})
        ]);}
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
        await observedGoto(operator,base+'/admin/modules',{waitUntil:'domcontentloaded'});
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
        const inbox=await protectedApiGet(operator,base+'/messenger/e2ee/inbox?device_id='+aid.id,{maxRedirects:0});
        assert.notEqual(oldAsset.status(),200);await oldAsset.dispose();assert.notEqual(inbox,200);
        const freshTab=await operator.context().newPage();
        const nav=await freshTab.goto(base+'/messenger/',{waitUntil:'domcontentloaded'});
        assert.ok(nav.status()!==200 || !await freshTab.evaluate(()=>Boolean(window.wspace?.messenger?.userUid)));
        await observedClose(freshTab);
    }
    if(patch){
        console.log('HTTP SDK 18.9.0, пять полных GET: '+JSON.stringify(await profile(a)));
        // Перед защитной точкой закрываем Messenger; восстановленная БД должна оставить его закрытым.
        // Старую вкладку A оставляем открытой на неизменённом синтетическом профиле.
        await closeMachine(b);
        await moduleState(false,true);
        await Promise.all([drainProtected(a,'offline'),drainProtected(b,'offline')]);
        transitionByPage.set(a,'offline');transitionByPage.set(b,'offline');
        await a.context().setOffline(true);await b.context().setOffline(true);
        assert.equal(await a.evaluate(()=>navigator.onLine),false);assert.equal(await b.evaluate(()=>navigator.onLine),false);
        await disabledRoutes();
        for(const phase of ['migrations','postcheck']){
            const env={...process.env,E2E_INTERRUPT_PHASE:phase};delete env.E2E_EXPECT_BACKUP_TABLES_FILE;
            execFileSync(process.execPath,['tests/e2e/admin-update-interrupt.mjs'],{env,stdio:'inherit'});
            execFileSync(process.execPath,[process.env.E2E_OLD_SDK_INSTALLER,'--verify',process.env.E2E_APP_ROOT+'/modules/messenger/crypto/sdk'],{stdio:'inherit'});
            // Boot recovery мог завершить сессию; используем штатный вход оператора заново.
            await observedGoto(operator,base+'/auth/login/');
            if(await operator.locator('#login').isVisible()){await operator.locator('#login').fill(process.env.E2E_USER);await operator.locator('#password').fill(process.env.E2E_PASSWORD);await Promise.all([operator.waitForURL(u=>!u.pathname.includes('/auth/login')),operator.getByRole('button',{name:'Войти',exact:true}).click()]);}
            await moduleState(false,false);await disabledRoutes();
        }
        execFileSync(process.execPath,['tests/e2e/admin-update-apply.mjs'],{stdio:'inherit'});
        execFileSync(process.execPath,['tools/install-messenger-e2ee-sdk.mjs','--verify',process.env.E2E_APP_ROOT+'/modules/messenger/crypto/sdk'],{stdio:'inherit'});
        await moduleState(false,false);await disabledRoutes();
        await moduleState(true,true);
        await a.context().setOffline(false);await b.context().setOffline(false);
        transitionByPage.set(a,'active');transitionByPage.set(b,'active');
        // Старый импортированный транспорт больше не может выполнять штатные операции.
        const staleProof=await a.evaluate(async({dialog,marker})=>{
            const state=window.__e2eeSmoke;
            const expectOldRejection=async operation=>{
                try{await operation();return false;}
                catch(error){return error.message==='Зашифрованный транспорт отклонён сервером: HTTP 426';}
            };
            const rejected=[];
            rejected.push(await expectOldRejection(()=>state.transport.participants(dialog)));
            rejected.push(await expectOldRejection(()=>state.conversation.send(dialog,marker+'-stale')));
            return {rejected,responses:state.staleResponses};
        },{dialog,marker});
        assert.deepEqual(staleProof.rejected,[true,true],'Прежние операции должны отклоняться старым transport после реального HTTP426');
        assert.equal(staleProof.responses.length,2);
        for(const response of staleProof.responses){
            assert.equal(response.status,426);assert.ok(response.bytes>0);
            assert.equal(response.dataStatus,'error');assert.match(response.cache,/no-store/);
            assert.equal(response.markerPresent,false);
        }
        console.log('С10 old participants rejection '+JSON.stringify(staleProof));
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
        await observedGoto(page,base+'/messenger/');
        if(await page.locator('#login').isVisible()){
            await page.locator('#login').fill(username); await page.locator('#password').fill(process.env.E2E_PASSWORD);
            await Promise.all([page.waitForURL(u=>!u.pathname.includes('/auth/login')),page.getByRole('button',{name:'Войти',exact:true}).click()]);
            await observedGoto(page,base+'/messenger/');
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
    if(cohost){
        // Настоящие клиентские модули для защищённого обмена и обычный
        // пользовательский интерфейс для preview/поиска/realtime.
        await Promise.all([waitWebsocket(a),waitWebsocket(b)]);
        await openNativeProtected(b,dialog);
        await waitNative(()=>nativeProof(b).wsDialogs.has(dialog),'снимка защищённого диалога в живом WS');
        console.log('С10 NATIVE WS '+JSON.stringify({authorizedA:nativeProof(a).wsAuthorized,authorizedB:nativeProof(b).wsAuthorized,protectedSnapshot:true,wsFrames}));
        await verifyNativeSearch(b);
        const wsBefore=nativeProof(b).wsAuthorized;
        const lpBefore=nativeProof(b).lpResponses,lpStartedBefore=nativeProof(b).lpStarted;
        nativeProof(b).lpDialogs.clear();
        await stopCohost();
        for(const page of [a,b])await page.waitForFunction(()=>window.wspace?.messenger?.socketAuthorized===false
            && window.wspace.messenger.longPollActive===true);
        await a.evaluate(async({dialog,marker})=>window.__e2eeSmoke.conversation.send(dialog,marker+'-cohost-lp'),{dialog,marker});
        assert.ok((await b.evaluate(dialog=>window.__e2eeSmoke.conversation.receive(dialog,0),dialog))
            .messages.some(message=>message.text===marker+'-cohost-lp'));
        console.log('С10: штатный защищённый обмен при недоступном собственном WS завершён.');
        // Штатное повторное открытие того же браузерного профиля при
        // недоступном WS даёт собственный первоначальный Long Poll-снимок.
        await closeMachine(b);
        assert.deepEqual(await reopen(b,process.env.E2E_TARGET_USER,bid),bid);
        try{
            await waitNative(()=>nativeProof(b).lpStarted>lpStartedBefore&&nativeProof(b).lpResponses>lpBefore&&nativeProof(b).lpDialogs.has(dialog),'завершённого Long Poll-снимка защищённого диалога');
        }catch(error){
            console.log('С10 NATIVE LP '+JSON.stringify({started:nativeProof(b).lpStarted-lpStartedBefore,
                completed:nativeProof(b).lpResponses-lpBefore,protectedSnapshot:nativeProof(b).lpDialogs.has(dialog)}));
            throw error;
        }
        console.log('С10 NATIVE LP '+JSON.stringify({started:nativeProof(b).lpStarted-lpStartedBefore,
            completed:nativeProof(b).lpResponses-lpBefore,protectedSnapshot:true}));
        await openNativeProtected(b,dialog);
        const offlineHistory=await b.evaluate(async dialog=>(await window.__e2eeSmoke.conversation.receive(dialog,0)).messages.map(message=>message.text),dialog);
        assert.equal(offlineHistory.filter(text=>text===marker+'-cohost-lp').length,1);
        await startCohost();
        await Promise.all([waitWebsocket(a),waitWebsocket(b)]);
        assert.ok(nativeProof(b).wsAuthorized>wsBefore,'Нет нового подтверждённого соединения WS');
        await b.evaluate(async({dialog,marker})=>window.__e2eeSmoke.conversation.send(dialog,marker+'-cohost-ws'),{dialog,marker});
        const finalHistory=await a.evaluate(async dialog=>(await window.__e2eeSmoke.conversation.receive(dialog,0)).messages.map(message=>message.text),dialog);
        assert.equal(finalHistory.filter(text=>text===marker+'-cohost-ws').length,1);
        const proof=nativeProof(b);
        console.log('С10 REALTIME '+JSON.stringify({wsFrames,wsAuthorizedA:nativeProof(a).wsAuthorized,wsAuthorizedB:proof.wsAuthorized,
            wsReceivedB:proof.wsReceived,lpCompletedB:proof.lpResponses-lpBefore,protectedWsSnapshot:proof.wsDialogs.has(dialog),
            protectedLpSnapshot:proof.lpDialogs.has(dialog),searchChat:proof.wsSearchMessages,searchAll:proof.wsSearchAll,
            protectedDuringFallback:1,protectedAfterReconnect:1}));
    }
    if(patch){
        // После успешного commit новый SDK уже открыл прежние IndexedDB и
        // обменялся сообщениями. Возврат старого кода — только offline.
        await closeMachine(a);await closeMachine(b);
        await moduleState(false,true);await disabledRoutes();
        await Promise.all([drainProtected(a,'offline-restore'),drainProtected(b,'offline-restore'),drainProtected(operator,'offline-restore')]);
        execFileSync('bash',['tests/support/messenger-e2ee-signed-patch.sh','offline-old'],{stdio:'inherit'});
        const oldUrl=base+'/messenger/e2ee/sdk/index.mjs';
        assert.equal(await a.request.get(oldUrl,{timeout:3000}).then(()=>false,()=>true),true);
        const offlineTab=await a.context().newPage();
        assert.equal(await offlineTab.goto(base+'/messenger/',{timeout:3000}).then(()=>false,()=>true),true);
        await observedClose(offlineTab);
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
        await observedClose(operator);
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
    if(cohost){
        // Штатное удаление дополнительного устройства из уже проверенного
        // браузерного профиля владельца, при активном резервном транспорте.
        await stopCohost();
        await fresh.waitForFunction(()=>window.wspace?.messenger?.socketAuthorized===false
            && window.wspace.messenger.longPollActive===true);
        const proof=nativeProof(fresh);
        await waitNative(()=>proof.lpResponses>0&&proof.lpActive.size>0,'штатного активного Long Poll дополнительного устройства');
        const priorPolls=[...proof.lpActive];
        await b.evaluate(async id=>window.__e2eeSmoke.transport.revokeDevice(id),freshIdentity.id);
        const revokeReturnedAt=Date.now();
        const live=await b.evaluate(async()=>{const s=window.__e2eeSmoke;return (await s.transport.getDevices(s.uid)).devices.map(d=>d.device_id);});
        assert.ok(!live.includes(freshIdentity.id),'Устройство осталось в списке после отзыва');
        const outcomes=priorPolls.map(request=>proof.lpOutcome.get(request));
        let lifecycleError=null;
        try{
            await fresh.waitForFunction(()=>location.pathname.includes('/auth/login')
                ||(window.wspace?.messenger?.sessionUnavailable===true&&window.wspace.messenger.longPollActive===false),
                {},{timeout:45000});
            await waitNative(()=>priorPolls.every(request=>!proof.lpActive.has(request)),'завершения ранее активных запросов Long Poll');
            await Promise.all(outcomes.map(row=>row.bodyDone).filter(Boolean));
        }catch(error){lifecycleError=error;}
        // Учитываем только полученные телом ответы, не засчитываем отмену
        // браузером как HTTP-отказ. Момент получения HTTP-заголовков в
        // браузере не равен моменту создания снимка на сервере.
        const afterReturn=outcomes.filter(row=>row.headersAt!==null&&row.headersAt>=revokeReturnedAt);
        const state=await fresh.evaluate(()=>{
            const app=window.wspace?.messenger;
            return {loginPage:location.pathname.includes('/auth/login'),sessionUnavailable:app?.sessionUnavailable??null,
                longPollActive:app?.longPollActive??null,transportSuspended:app?.transportSuspended??null};
        }).catch(()=>null);
        console.log('С10 DEVICE LIFECYCLE '+JSON.stringify({activeAtRevokeStart:priorPolls.length,settledPrior:outcomes.filter(row=>row.finished).length,
            priorOutcomes:outcomes.map(row=>({status:row.status,bodyRead:row.bodyRead,events:row.events,
                headersAfterRevokeReturn:row.headersAt!==null&&row.headersAt>=revokeReturnedAt})),
            completedWithHeadersAfterReturn:afterReturn.length,pollStatuses:proof.lpStatusCounts,state,deviceRemoved:true,
            lifecyclePassed:lifecycleError===null}));
        if(lifecycleError)throw lifecycleError;
    }
    if(patch){
        await b.evaluate(async id=>window.__e2eeSmoke.transport.revokeDevice(id),freshIdentity.id);
        const live=await b.evaluate(async()=>{const s=window.__e2eeSmoke;return (await s.transport.getDevices(s.uid)).devices.map(d=>d.device_id);});
        assert.ok(!live.includes(freshIdentity.id));
        const revoked=await protectedApiGet(fresh,base+'/messenger/e2ee/inbox?device_id='+freshIdentity.id,{headers:{'X-Notes-E2EE-SDK':'19.3.1'},maxRedirects:0});
        assert.notEqual(revoked,200);
    }
    if(!cohost||!new URL(fresh.url()).pathname.includes('/auth/login'))await closeMachine(fresh);
    await closeMachine(a);await closeMachine(b);
    if(cohost){
        // Сценарий отзыва при остановленном WS уже завершён и проверен.
        // Отдельная проверка повседневного UI выполняется при штатном канале,
        // без фоновых Long Poll от неиспользуемого первого профиля.
        await observedClose(a);
        await startCohost();
        await waitWebsocket(b);
        // Тот же синтетический профиль и реальные ранее сверенные локальные
        // ключи, созданные штатным SDK. Передаём интерфейсу его идентификатор,
        // после чего открываем машину и историю через обычную форму.
        await b.evaluate(({uid,id})=>localStorage.setItem('notes:e2ee:device:v1:'+uid,id),bid);
        await observedGoto(b,base+'/messenger/');
        await b.waitForFunction(()=>Boolean(window.wspace?.messenger?.userUid));
        await waitWebsocket(b);
        await openNativeProtected(b,dialog);
        await b.setViewportSize({width:390,height:844});
        await b.locator('#messenger-e2ee-passphrase').fill('Синтетическая-парольная-фраза-С10');
        await b.locator('#messenger-e2ee-activate').click();
        try{
            await b.waitForFunction(()=>document.querySelector('#messenger-e2ee-keys')?.dataset.verification==='confirmed');
        }catch(error){
            // Только обезличенная категория состояния; без текста ошибок,
            // идентификаторов, кодов, отпечатков, паролей и сообщений.
            const diagnostic=await b.evaluate(()=>{
                const keys=document.querySelector('#messenger-e2ee-keys'), setup=document.querySelector('#messenger-e2ee-setup');
                const status=document.querySelector('#messenger-e2ee-status');
                const categories=['Браузер не поддерживает безопасную межвкладочную блокировку E2EE',
                    'Криптодвижок недоступен. Отправка заблокирована.',
                    'Устройство подготовлено. Требуется сверка ключей участников.',
                    'Устройство подготовлено. Ключи сверены локально.',
                    'Загружается локальный криптографический движок…',
                    'Загружается список устройств участников…'];
                return {verification:keys?.dataset.verification,keysHidden:keys?.hidden,setupHidden:setup?.hidden,
                    secureContext:isSecureContext,locks:typeof navigator.locks?.request==='function',
                    error:status?.classList.contains('messenger-e2ee-status--error'),
                    statusCategory:categories.indexOf(status?.textContent),
                    pending:document.querySelector('#messenger-e2ee-activate')?.disabled,
                    unconfirmed:document.querySelectorAll('.messenger-e2ee-device .messenger-e2ee-pairing-form').length};
            }).catch(()=>null);
            console.log('С10 MOBILE UI DIAGNOSTIC '+JSON.stringify(diagnostic));
            throw error;
        }
        await b.waitForFunction(()=>document.querySelectorAll('#messenger-e2ee-messages .messenger-e2ee-message').length>=3);
        assert.equal(await b.locator('#messenger-e2ee-keys').getAttribute('open'),null);
        assert.equal(await b.locator('#messenger-e2ee-info').getAttribute('open'),null);
        const metrics=await b.evaluate(()=>{
            const panel=document.querySelector('#messenger-e2ee-panel'), messages=document.querySelector('#messenger-e2ee-messages');
            return {viewport:innerWidth,document:document.documentElement.scrollWidth,
                dialogue:messages.clientHeight,panelScroll:panel.scrollWidth,panelWidth:panel.clientWidth};
        });
        assert.ok(metrics.document<=metrics.viewport&&metrics.panelScroll<=metrics.panelWidth+1);
        assert.ok(metrics.dialogue>=180);
        const summary=b.locator('#messenger-e2ee-keys > summary');
        await summary.focus();await b.keyboard.press('Enter');
        assert.equal(await b.locator('#messenger-e2ee-keys').getAttribute('open'),'');
        const archive=b.locator('.messenger-e2ee-archive > summary');
        await archive.scrollIntoViewIfNeeded();await archive.click();
        await b.locator('#messenger-e2ee-archive-restore').scrollIntoViewIfNeeded();
        await summary.scrollIntoViewIfNeeded();await summary.click();
        console.log('С10 MOBILE UI '+JSON.stringify(metrics));
        await observedClose(b);
    }
    await Promise.all([...protectedActive.keys()].map(page=>drainProtected(page,'final')));
    let timeout;try{await Promise.race([Promise.all([...pending]),new Promise(resolve=>{timeout=setTimeout(resolve,15000);})]);}finally{clearTimeout(timeout);}
    if(protectedOpen.size)console.error('Незавершённые защищённые HTTP-тела: '+JSON.stringify([...protectedOpen.values()].map(metadata)));
    if(protectedFailures.length)console.error('С10 unread protected bodies '+JSON.stringify(protectedFailures.map(metadata)));
    console.log('С10 protected accounting '+JSON.stringify({started:protectedStarted,bodies:protectedBodies,settled:protectedSettled,unread:protectedUnread,withoutHeaders:protectedWithoutHeaders.map(metadata)}));
    assert.equal(protectedStarted,protectedBodies+protectedWithoutHeaders.length,'Не учтены protected запросы');
    const unexplained=protectedWithoutHeaders.filter(row=>!['navigation','offline','close'].includes(row.failedPhase));
    assert.deepEqual(unexplained.map(metadata),[],'Необъяснимый protected сетевой отказ до HTTP-заголовков');
    assert.equal(protectedSettled,protectedBodies,'Не все реальные защищённые HTTP-ответы прочитаны');
    assert.equal(protectedUnread,0,'Часть защищённых HTTP-тел не доступна для проверки');
    assert.deepEqual(violations,[]);
    console.log(JSON.stringify({messengerRequests,checkedBodies,unreadBodies,pendingBodies:pending.length-checkedBodies-unreadBodies+apiChecked+apiUnread,protectedBodies,wsFrames}));
    console.log('Реальный Notes HTTP: независимые сессии, сверка устройств, текст/вложение, повторное открытие, ответ, барьер 426, MIME/no-store; контрольный текст отсутствует в проверенных E2EE запросах/ответах.');
}finally{
    try{await Promise.all(contexts.map(c=>c.close()));await browser.close();}finally{if(cohost)await stopCohost();}
}
