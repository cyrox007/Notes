import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
const { chromium, firefox } = createRequire(import.meta.url)('playwright');
const boardEngine = process.env.E2E_BOARDS_BROWSER || 'chromium';
assert.ok(['chromium','firefox'].includes(boardEngine));
const base = (process.env.E2E_ORIGIN || 'http://127.0.0.1:18093') + (process.env.E2E_BASE_PATH || '/workspace');
const channel = process.env.E2E_BROWSER_CHANNEL;
const executablePath = process.env.E2E_CHROMIUM_PATH;
if (channel && executablePath) throw new Error('Укажите либо канал, либо исполняемый файл браузера');
const browser = await (boardEngine === 'firefox' ? firefox : chromium).launch({ headless: true, ...(boardEngine === 'chromium' && channel ? { channel } : {}), ...(boardEngine === 'chromium' && executablePath ? { executablePath } : {}) });
const stamp = Date.now();
try {
    // Явный контекст нужен для проверки общего IndexedDB в нескольких вкладках.
    const offlineProfile = process.env.E2E_OFFLINE_FOCUSED;
    const context = await browser.newContext(offlineProfile === 'mobile'
        ? {hasTouch:true,isMobile:true,viewport:{width:390,height:844},deviceScaleFactor:2}
        : process.env.E2E_ADMIN_NOTIFICATION_REVIEW === '1' ? {hasTouch:true,isMobile:true} : {});
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(base + '/auth/login/');
    await page.locator('#login').fill(process.env.E2E_USER);
    await page.locator('#password').fill(process.env.E2E_PASSWORD);
    const legacyDraft = new URL(base).pathname + '/notes/legacy/edit';
    await page.evaluate(path => {
        localStorage.setItem('workspace.note.draft:' + path, JSON.stringify({title:'Чужой черновик',content:'Секрет'}));
        sessionStorage.setItem('wspace:messenger-dialogs:v1:legacy', JSON.stringify([{uid:'old',title:'Закрытый чат'}]));
        sessionStorage.setItem('wspace:messenger-active:v1:legacy', JSON.stringify({uid:'old',draft:'Секрет'}));
        localStorage.setItem('unrelated-fixture-preference','keep');
    }, legacyDraft);
    await Promise.all([
        page.waitForURL(url => !url.pathname.includes('/auth/login')),
        page.getByRole('button', { name: 'Войти', exact: true }).click(),
    ]);
    async function markDocument() {
        return page.evaluate(() => { window.ajaxDocumentMarker = crypto.randomUUID(); window.ajaxLoads = 0; document.addEventListener('wspace:page-loaded', () => window.ajaxLoads++); return window.ajaxDocumentMarker; });
    }
    let marker = await markDocument();
    assert.deepEqual(await page.evaluate(path => [
        localStorage.getItem('workspace.note.draft:' + path),
        sessionStorage.getItem('wspace:messenger-dialogs:v1:legacy'),
        sessionStorage.getItem('wspace:messenger-active:v1:legacy'),
        localStorage.getItem('unrelated-fixture-preference')
    ], legacyDraft), [null,null,null,'keep'], 'Старые приватные копии не удалены или удалены посторонние настройки');
    async function action(callback) {
        const before = await page.evaluate(() => window.ajaxLoads);
        await callback();
        await page.waitForFunction(before => window.ajaxLoads > before, before);
        assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker, 'Action reloaded the browser document');
    }
    async function navigateModule(key, callback) {
        const current = await page.locator('body').getAttribute('data-workspace-section');
        if ((current==='messenger') !== (key==='messenger')) {
            // Messenger имеет отдельный документ с серверной scoped policy.
            // Не ослабляем AJAX-контракт остальных модулей.
            const previous=marker;
            const [response] = await Promise.all([
                page.waitForResponse(r=>r.request().isNavigationRequest() && r.request().resourceType()==='document' && r.status()===200),
                callback(),
            ]);
            await page.waitForFunction(key=>document.body?.dataset.workspaceSection===key&&Boolean(window.wspace?.navigation),key);
            assert.notEqual(await page.evaluate(()=>window.ajaxDocumentMarker),previous);
            const policy=response.headers()['content-security-policy']||'';
            assert.equal(policy.includes(" 'wasm-unsafe-eval'"),key==='messenger');
            assert.equal(policy.includes(" 'unsafe-eval'"),false);
            marker=await markDocument();
            return;
        }
        await action(callback);
    }
    async function visit(key) {
        await navigateModule(key,async()=>{
            const primary = page.locator(`[data-mobile-nav-key="${key}"]`);
            if (await primary.count() && await primary.isVisible()) {
                const more = page.locator('.workspace-mobile-nav__more');
                if (await more.count() && await more.getAttribute('aria-expanded') === 'true') await page.keyboard.press('Escape');
                await primary.click();
                return;
            }
            const menu = page.locator(':is(.workspace-mobile-nav__more,.navbar__menu-button):visible');
            if (await menu.count() && await menu.getAttribute('aria-expanded') !== 'true') await menu.click();
            await page.locator(`.sidebar__menu [data-nav-key="${key}"]`).click();
        });
    }
    async function boardLibrary(root) {
        const back = root.locator('[data-board-back]');
        if (await back.isVisible()) await back.click();
        await root.locator('[data-board-library]').waitFor();
    }
    async function boardPanel(root, name) {
        const panel = root.locator('[data-board-' + name + ']');
        await panel.waitFor();
        if (await panel.getAttribute('open') === null) await panel.locator(':scope > summary').click();
    }
    async function closeBoardPanel(root,name) {
        const panel=root.locator('[data-board-'+name+'][open]');
        if (await panel.count()) await panel.locator(':scope > summary').click();
    }
    // waitForFunction проверяет сам Promise на истинность, а не его результат.
    // Для асинхронных проверок IndexedDB явно ожидаем значение каждого чтения.
    async function waitForOfflineState(browserPage, predicate, arg) {
        const deadline = Date.now() + 30000;
        do {
            if (await browserPage.evaluate(predicate, arg)) return;
            await new Promise(resolve => setTimeout(resolve, 50));
        } while (Date.now() < deadline);
        throw new Error('Не дождались состояния автономного хранилища: ' + predicate.toString());
    }
    if (offlineProfile) {
        assert.ok(['desktop','mobile'].includes(offlineProfile));
        const phrase = 'Сквозная автономная фраза 2026', rotatedPhrase = 'Новая сквозная фраза 2026';
        const taskTitle = 'Offline E2E task ' + stamp, noteTitle = 'Offline E2E note ' + stamp;
        const taskText = 'Локальное описание ' + stamp, noteText = 'Локальный текст ' + stamp;
        // На узком экране боковая панель может быть закрыта, но переход остаётся штатным AJAX.
        const go = key => action(() => page.evaluate(key => {
            const link = document.querySelector('.sidebar__menu [data-nav-key="' + key + '"]');
            return wspace.navigation.visit(link.href);
        }, key));
        await go('tasks');
        await page.locator('#open-create-task').click();
        await page.locator('#title').fill(taskTitle);
        await action(() => page.locator('#create-task-modal button[type="submit"]').click());
        const item = page.locator('.task-item').filter({hasText:taskTitle});
        await item.waitFor();
        const taskUid = await item.getAttribute('data-task-id');
        assert.match(taskUid,/^[a-f0-9]{32}$/);
        await go('notes');
        await page.locator('.notes__create input[name="notename"]').fill(noteTitle);
        await action(() => page.locator('.notes__create button[type="submit"]').click());
        const noteForm = page.locator('form.note__edit');
        await noteForm.waitFor();
        const noteUid = await page.locator('[data-note-editor-013]').getAttribute('data-offline-uid');
        assert.match(noteUid,/^[a-f0-9]{32}$/);
        const initial = await page.evaluate(async ({phrase,taskUid,noteUid})=>{
            const vault=wspace.offlineVault;
            await vault.enable(phrase);
            return {task:await vault.select('tasks',taskUid),note:await vault.select('notes',noteUid)};
        },{phrase,taskUid,noteUid});
        const panel = page.locator('#workspaceOffline');
        const openRecord = async (browserPage,title) => {
            await idle(browserPage);
            const dialog=browserPage.locator('#workspaceOffline');
            await dialog.locator('.workspace-offline__record').filter({hasText:title})
                .getByRole('button',{name:'Открыть',exact:true}).click();
            await dialog.locator('[data-offline-editor] form').waitFor();
            await idle(browserPage);
        };
        const idle = browserPage => browserPage.waitForFunction(()=>!document.getElementById('workspaceOffline').hasAttribute('aria-busy'));
        const queueCount = (browserPage,count) => waitForOfflineState(browserPage, async count=>{
            try{return (await wspace.offlineVault.listCommands()).length===count;}
            catch(error){if(['locked','changed'].includes(error.code))return false;throw error;}
        },count);
        await page.locator('[data-offline-open]').click();
        await panel.waitFor();
        await openRecord(page,taskTitle);
        await context.setOffline(true);
        try {
            await panel.locator('[data-offline-editor] textarea[name="description"]').fill(taskText);
            await panel.locator('[data-offline-editor] button[type="submit"]').click();
            await queueCount(page,1); await idle(page);
            await openRecord(page,noteTitle);
            await panel.locator('[data-offline-editor] textarea[name="content"]').fill(noteText);
            await panel.locator('[data-offline-editor] button[type="submit"]').click();
            await queueCount(page,2); await idle(page);
            assert.match(await panel.locator('[data-offline-status]').textContent(),/Автономно/);
            assert.equal(await panel.locator('[data-offline-sync]').isDisabled(),true);
            if(offlineProfile==='mobile'){
                const box=await panel.boundingBox(), viewport=page.viewportSize();
                assert.ok(box && box.x>=-1 && box.x+box.width<=viewport.width+1,'Диалог вышел за пределы мобильного экрана');
            }
            // Закрытие документа без очистки: на диске только зашифрованная очередь.
            await page.close();
        } finally { await context.setOffline(false); }

        const resumed=await context.newPage();
        const offlineRequests = new WeakMap(), offlineEndpoints = [];
        let reopenPhase = 'page';
        resumed.on('request', request => {
            const match = new URL(request.url()).pathname.match(/\/api\/offline\/(session|tasks|notes)(?:\/|$)/);
            if (match && request.method() === 'GET' && offlineEndpoints.length < 20) {
                const entry = { phase:reopenPhase, endpoint:match[1], start:Date.now() };
                offlineRequests.set(request, entry);
                offlineEndpoints.push(entry);
            }
        });
        const finish = (request, result) => {
            const entry = offlineRequests.get(request);
            if (entry) Object.assign(entry, { result, ms:Date.now() - entry.start });
        };
        resumed.on('response',response=>finish(response.request(),response.status()));
        resumed.on('requestfailed',request=>finish(request,request.failure()?.errorText || 'failed'));
        resumed.on('pageerror',error=>errors.push(error.message));
        await resumed.goto(base+'/');
        await resumed.waitForFunction(()=>!!window.wspace?.offlineUI);
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.status()),{enabled:true,unlocked:false});
        await resumed.locator('[data-offline-open]').click();
        const dialog=resumed.locator('#workspaceOffline');
        await dialog.waitFor();
        assert.equal(await dialog.locator('.workspace-offline__record').count(),0);
        await context.setOffline(true);
        try {
            await resumed.waitForFunction(()=>document.querySelector('[data-offline-key-submit]').disabled);
            assert.equal(await resumed.evaluate(async phrase=>{try{await wspace.offlineVault.unlock(phrase);return false;}catch(_){return true;}},phrase),true);
        } finally {await context.setOffline(false);}
        await resumed.waitForFunction(()=>!document.querySelector('[data-offline-key-submit]').disabled);
        await dialog.locator('input[name="passphrase"]').fill(phrase);
        reopenPhase = 'submit';
        await dialog.locator('[data-offline-key-submit]').click();
        try { await queueCount(resumed,2); } catch (error) {
            const vaultState = await resumed.evaluate(async()=>{
                const vault=wspace.offlineVault;
                const status=await vault.status();
                let pending=null;
                try { pending=(await vault.listCommands()).length; } catch (_) { /* Только число, без данных. */ }
                return { ...status, pending, online:navigator.onLine };
            });
            const endpoints=offlineEndpoints.map(({phase,endpoint,result,ms})=>({phase,endpoint,result,ms}));
            console.error('Offline reopen:', JSON.stringify({profile:offlineProfile,vaultState,endpoints}));
            throw error;
        }
        await idle(resumed);
        const frozen=await resumed.evaluate(()=>wspace.offlineVault.listCommands());
        assert.equal(frozen[0].local.description,taskText);assert.equal(frozen[1].local.content,noteText);
        await dialog.locator('[data-offline-close]').click();
        await dialog.waitFor({state:'hidden'});

        const taskUrl=base+'/api/offline/tasks/'+taskUid, noteUrl=base+'/api/offline/notes/'+noteUid;
        const headers=await resumed.evaluate(async()=>{
            const session=await fetch(wspace.path('/api/offline/session'),{cache:'no-store'});
            return {'X-Offline-Scope':(await session.json()).scope,'X-CSRF-Token':wspace.security.getCSRFToken(),Accept:'application/json'};
        });
        // Реальная транзакция на сервере завершается, но оба ответа теряются.
        const peer=await context.newPage();
        peer.on('pageerror',error=>errors.push(error.message));
        await peer.goto(base+'/');await peer.waitForFunction(()=>!!window.wspace?.offlineVault);
        await peer.evaluate(phrase=>wspace.offlineVault.unlock(phrase),phrase);
        let enteredResolve,releaseResolve;
        const entered=new Promise(resolve=>enteredResolve=resolve),released=new Promise(resolve=>releaseResolve=resolve);
        const posted=[];
        await resumed.route(taskUrl,async route=>{
            if(route.request().method()!=='POST')return route.continue();
            posted.push(route.request().postDataJSON());
            if(posted.length===1){enteredResolve();await released;}
            const upstream=await route.fetch();
            try {
                assert.equal(upstream.status(),200);
                assert.equal((await upstream.json()).code,'applied');
            } finally {await route.abort('connectionreset');}
        });
        const sending=resumed.evaluate(()=>wspace.offlineVault.sync());
        try {
            await Promise.race([entered,sending.then(()=>{throw Error('Отправка не достигла сервера');})]);
            assert.equal(await peer.evaluate(async()=>{try{await wspace.offlineVault.sync();return 'unexpected';}catch(error){return error.code;}}),'busy');
        } finally {releaseResolve();}
        const lost=await sending;
        await resumed.unroute(taskUrl);
        assert.deepEqual(lost,[{kind:'tasks',uid:taskUid,state:'network'}]);
        assert.equal(posted.length,2);assert.deepEqual(posted[0],posted[1]);
        assert.equal(posted[0].command_id,frozen[0].command.command_id);
        const committed=await resumed.request.get(taskUrl,{headers});
        assert.equal(committed.status(),200);
        const serverTask=(await committed.json()).current;
        assert.equal(serverTask.version,initial.task.version+1);assert.equal(serverTask.description,taskText);
        assert.equal((await resumed.evaluate(()=>wspace.offlineVault.listCommands()))[0].state,'sending');

        // Повтор после перезагрузки должен получить квитанцию, а не выполнить операцию повторно.
        await resumed.reload();await resumed.waitForFunction(()=>!!window.wspace?.offlineUI);
        assert.equal((await resumed.evaluate(()=>wspace.offlineVault.status())).unlocked,false);
        await resumed.evaluate(phrase=>wspace.offlineVault.unlock(phrase),phrase);
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.sync()),[
            {kind:'tasks',uid:taskUid,state:'applied'},{kind:'notes',uid:noteUid,state:'applied'}]);
        const actualTask=(await (await resumed.request.get(taskUrl,{headers})).json()).current;
        const actualNote=(await (await resumed.request.get(noteUrl,{headers})).json()).current;
        assert.equal(actualTask.version,serverTask.version);assert.equal(actualTask.description,taskText);
        assert.notEqual(actualNote.revision,initial.note.revision);assert.equal(actualNote.content,noteText);
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.listCommands()),[]);

        // Конфликт Notes в той же настольной/мобильной матрице: явное объединение в диалоге.
        const localConflict=await resumed.evaluate(async uid=>{
            const v=wspace.offlineVault,note=await v.get('notes',uid);
            return v.enqueue({schema_version:1,module:'notes',entity_type:'note',uid,command_id:v.newCommandId(),
                revision:note.revision,changes:{content:'Локальная версия конфликта'}});
        },noteUid);
        const external=await resumed.request.post(noteUrl,{headers,data:{schema_version:1,module:'notes',entity_type:'note',
            uid:noteUid,command_id:'offline:e2e-conflict:'+stamp,revision:actualNote.revision,changes:{content:'Серверная версия конфликта'}}});
        assert.equal(external.status(),200);
        const externalNote=(await external.json()).current;
        assert.notEqual(externalNote.revision,actualNote.revision);
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.sync()),[
            {kind:'tasks',uid:taskUid,state:'refreshed'},{kind:'notes',uid:noteUid,state:'conflict'}]);
        await resumed.locator('[data-offline-open]').click();await dialog.waitFor();
        await openRecord(resumed,noteTitle);
        await dialog.locator('.workspace-offline__compare').waitFor();
        assert.equal(await dialog.locator('.workspace-offline__compare section').count(),3);
        assert.match(await dialog.locator('.workspace-offline__compare').textContent(),/Серверная версия конфликта/);
        await dialog.locator('[data-offline-editor] textarea[name="content"]').fill('Объединённая версия конфликта');
        await dialog.getByRole('button',{name:'Сохранить объединённую',exact:true}).click();
        await waitForOfflineState(resumed, async()=>{
            try{return (await wspace.offlineVault.listCommands())[0]?.state==='pending';}
            catch(error){if(['locked','changed'].includes(error.code))return false;throw error;}
        });
        await idle(resumed);
        const mergedNote=(await resumed.evaluate(()=>wspace.offlineVault.listCommands()))[0];
        assert.equal(mergedNote.command.revision,externalNote.revision);
        assert.notEqual(mergedNote.command.command_id,localConflict.command.command_id);
        await dialog.locator('[data-offline-close]').click();await dialog.waitFor({state:'hidden'});
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.sync()),[
            {kind:'tasks',uid:taskUid,state:'refreshed'},{kind:'notes',uid:noteUid,state:'applied'}]);
        assert.equal((await (await resumed.request.get(noteUrl,{headers})).json()).current.content,'Объединённая версия конфликта');

        // Переполнение сохраняет прежний снимок, удалённая задача не получает ожидающую правку.
        const queued=await resumed.evaluate(async ({taskUid,noteUid})=>{
            const vault=wspace.offlineVault,task=await vault.get('tasks',taskUid),note=await vault.get('notes',noteUid);
            const taskCommand={schema_version:1,module:'tasks',entity_type:'task',uid:taskUid,command_id:vault.newCommandId(),
                expected_version:task.version,changes:{description:'Отозванная правка'}};
            const noteCommand={schema_version:1,module:'notes',entity_type:'note',uid:noteUid,command_id:vault.newCommandId(),
                revision:note.revision,changes:{content:'Правка переживает ротацию'}};
            await vault.enqueue(taskCommand);await vault.enqueue(noteCommand);
            const before=await vault.inspect();
            let quota;
            try{await vault.enqueue({...noteCommand,command_id:vault.newCommandId(),changes:{content:'x'.repeat(10*1024*1024)}});}
            catch(error){quota=error.code;}
            return {quota,before,after:await vault.inspect()};
        },{taskUid,noteUid});
        assert.equal(queued.quota,'quota');assert.deepEqual(queued.before,queued.after);
        const removed=await resumed.request.post(base+'/tasks/'+taskUid+'/delete',{
            headers:{'X-CSRF-Token':headers['X-CSRF-Token'],Accept:'application/json','X-Requested-With':'XMLHttpRequest'},
            form:{expected_version:String(actualTask.version),command_id:'web:e2e-delete:'+stamp}
        });
        assert.equal(removed.status(),200);assert.equal((await removed.json()).success,true);
        const denied=await resumed.request.get(taskUrl,{headers});
        assert.equal(denied.status(),404);assert.equal((await denied.json()).code,'offline_unavailable');
        const denialSync=await resumed.evaluate(()=>wspace.offlineVault.sync());
        assert.deepEqual(denialSync,[{kind:'tasks',uid:taskUid,state:'unavailable'},{kind:'notes',uid:noteUid,state:'applied'}]);
        assert.equal(await resumed.evaluate(uid=>wspace.offlineVault.get('tasks',uid),taskUid),null);
        assert.equal((await resumed.request.get(taskUrl,{headers})).status(),404);
        await waitForOfflineState(peer, async()=>!(await wspace.offlineVault.status()).unlocked);
        // Новый ключ сохраняет действительно неотправленную правку.
        const beforeRotation=await resumed.evaluate(async uid=>{
            const v=wspace.offlineVault,note=await v.get('notes',uid);
            await v.enqueue({schema_version:1,module:'notes',entity_type:'note',uid,command_id:v.newCommandId(),
                revision:note.revision,changes:{content:'Неотправленная правка после ротации'}});
            return v.inspect();
        },noteUid);
        await peer.evaluate(phrase=>wspace.offlineVault.unlock(phrase),phrase);
        await resumed.evaluate(phrase=>wspace.offlineVault.rotateKey(phrase),rotatedPhrase);
        await waitForOfflineState(peer, async()=>!(await wspace.offlineVault.status()).unlocked);
        assert.deepEqual(await resumed.evaluate(()=>wspace.offlineVault.inspect()),beforeRotation);
        assert.equal(await peer.evaluate(async phrase=>{try{await wspace.offlineVault.unlock(phrase);return false;}catch(error){return error.code==='decrypt';}},phrase),true);
        await peer.evaluate(phrase=>wspace.offlineVault.unlock(phrase),rotatedPhrase);
        assert.deepEqual(await peer.evaluate(()=>wspace.offlineVault.inspect()),beforeRotation);
        await resumed.locator('[data-offline-open]').click();
        await dialog.waitFor();
        await dialog.locator('[data-offline-clear]').waitFor();
        resumed.once('dialog',confirm=>confirm.accept());
        await dialog.locator('[data-offline-clear]').click();
        await waitForOfflineState(resumed, async()=>!(await wspace.offlineVault.status()).enabled);
        await waitForOfflineState(peer, async()=>{const state=await wspace.offlineVault.status();return !state.enabled&&!state.unlocked;});
        await idle(resumed);
        assert.equal(await dialog.locator('.workspace-offline__record').count(),0);
        const finalNote=(await (await resumed.request.get(noteUrl,{headers})).json()).current;
        assert.equal(finalNote.content,'Правка переживает ротацию');
        assert.equal(await resumed.evaluate(()=>Object.values(localStorage).some(value=>
            typeof value==='string' && (value.includes('Неотправленная правка после ротации') || value.includes('Отозванная правка')))),false);
        assert.deepEqual(errors,[]);
        console.log('Offline focused E2E OK: '+offlineProfile+'; '+browser.version()+'; restart, lost receipt, concurrent tabs, quota, revoke, rotation, clear.');
    } else if (process.env.E2E_SEARCH_EXPECTATIONS_FILE) {
        const fixture = JSON.parse(await readFile(process.env.E2E_SEARCH_EXPECTATIONS_FILE,'utf8'));
        const guest = await browser.newPage();
        await guest.goto(base + '/auth/login/');
        await guest.locator('#login').fill(process.env.E2E_TARGET_USER);
        await guest.locator('#password').fill(process.env.E2E_PASSWORD);
        await Promise.all([
            guest.waitForURL(url => !url.pathname.includes('/auth/login')),
            guest.getByRole('button', {name:'Войти',exact:true}).click(),
        ]);
        const readSearch = async (viewer, query, module = '', pageNo = 1, hasPagination = false) => {
            const started = performance.now();
            const response = await viewer.request.get(base + '/search/?' + new URLSearchParams({q:query,module,sort:'title',page:String(pageNo)}), {maxRedirects:0});
            assert.equal(response.status(),200, 'HTTP-поиск: ' + module);
            assert.match(response.headers()['cache-control'] || '', /\bno-store\b/i);
            const html = await response.text();
            const latency = performance.now() - started;
            await response.dispose();
            const result = await viewer.evaluate(html => {
                const root = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-workspace-search]');
                if (!root) throw new Error('Нет области поиска');
                return {rows:[...root.querySelectorAll('[data-search-result]')].map(a=>({
                    title:a.querySelector('strong').textContent.trim(),href:a.getAttribute('href'),
                })),empty:!!root.querySelector('[data-search-empty]'),
                partial:!!root.querySelector('p[role="status"]'),pages:!!root.querySelector('.list-pagination'),
                filters:[...root.querySelectorAll('[name="module"] option')].map(option=>option.value).filter(Boolean)};
            }, html);
            assert.match(html, /data-search-scope[^>]*>[^<]*до 50 результатов/, 'Не показана граница выдачи');
            assert.equal(result.partial,false,'Частичный отказ поставщика: ' + module);
            assert.equal(result.pages,hasPagination,'Неверная пагинация поиска');
            for (const uid of fixture.hidden) assert.ok(!html.includes(uid),'Раскрыт скрытый UID');
            return {...result,latency,rows:result.rows.map(row=>({...row,href:new URL(row.href,base).href}))};
        };
        const asRow = value => ({title:value.title,href:base+value.href});
        for (const [viewer, username, other] of [[page,process.env.E2E_USER,process.env.E2E_TARGET_USER],
            [guest,process.env.E2E_TARGET_USER,process.env.E2E_USER]]) {
            const own = fixture.users[username];
            const foreign = fixture.users[other];
            const result = await readSearch(viewer,fixture.query);
            assert.deepEqual(result.filters.sort(),Object.keys(own).sort());
            assert.deepEqual(result.rows,Object.values(own).map(asRow).sort((a,b)=>a.title<b.title?-1:a.title>b.title?1:0));
            assert.equal(new Set(result.rows.map(row=>row.href)).size,7);
            for (const [module, item] of Object.entries(own)) {
                assert.deepEqual((await readSearch(viewer,fixture.query,module)).rows,[asRow(item)]);
                const denied = await readSearch(viewer,foreign[module].title,module);
                assert.deepEqual(denied.rows,[]);
                assert.equal(denied.empty,true);
                const destination = await viewer.request.get(base+item.href);
                assert.equal(destination.status(),200,'Переход из поиска: ' + module);
                const url = new URL(destination.url());
                const expected = new URL(base+item.href);
                assert.equal(url.origin,expected.origin);
                assert.equal(url.pathname.replace(/\/$/,''),expected.pathname.replace(/\/$/,''));
                assert.equal(url.search,expected.search);
            }
            const body = await readSearch(viewer,fixture.body);
            assert.deepEqual(body.rows,[],'Поиск раскрыл содержимое');
            assert.equal(body.empty,true);
        }
        // Ограниченный HTTP-профиль: 50 активных записей на поставщика и владельца.
        // Два независимых сеанса; время HTTP отделено от разбора DOM и SQL-диагностики.
        const viewers = [[page,process.env.E2E_USER],[guest,process.env.E2E_TARGET_USER]];
        await Promise.all(viewers.map(([viewer])=>viewer.goto('about:blank')));
        const sortRows = rows => rows.sort((a,b)=>a.title<b.title?-1:a.title>b.title?1:0);
        const loadRows = viewers.map(([,username])=>sortRows(fixture.load.users[username].map(asRow)));
        const query = fixture.load.query;
        const cases = [
            {name:'narrow',query:query+' single',rows:loadRows.map(rows=>rows.filter(row=>row.title.startsWith(query+' single ')))},
            {name:'wide',query,rows:loadRows},
            {name:'miss',query:query+' absent',rows:[[],[]]},
        ];
        for (const rows of loadRows) assert.equal(rows.length,350);
        for (const rows of cases[0].rows) assert.equal(rows.length,7);
        const probe = async (scenario, index, pageNo = 1) => {
            const rows = scenario.rows[index];
            const result = await readSearch(viewers[index][0],scenario.query,'',pageNo,rows.length>20 || pageNo>1);
            assert.deepEqual(result.rows,rows.slice((pageNo-1)*20,pageNo*20));
            assert.equal(result.empty,rows.length===0);
            assert.equal(new Set(result.rows.map(row=>row.href)).size,result.rows.length);
            return result.latency;
        };
        // Полная сверка ограниченного окна 7 × 50, включая последнюю страницу.
        for (let index=0;index<viewers.length;index++) {
            for (let pageNo=1;pageNo<=Math.ceil(loadRows[index].length/20);pageNo++) {
                await probe(cases[1],index,pageNo);
            }
        }
        const percentile = (samples,p) => [...samples].sort((a,b)=>a-b)[Math.ceil(samples.length*p)-1];
        const summary = samples => ({
            samples:samples.length,p50_ms:+percentile(samples,0.5).toFixed(2),
            p95_ms:+percentile(samples,0.95).toFixed(2),max_ms:+Math.max(...samples).toFixed(2),
        });
        const http = [];
        for (const scenario of cases) {
            for (const concurrency of [1,2]) {
                // Два прогрева на режим, затем 30 измерений, поровну на оба сеанса.
                for (let i=0;i<2;i++) await Promise.all(Array.from({length:concurrency},(_,j)=>probe(scenario,(i+j)%2)));
                const samples = [];
                for (let i=0;i<30;i+=concurrency) {
                    samples.push(...await Promise.all(Array.from({length:concurrency},(_,j)=>probe(scenario,(i+j)%2))));
                }
                http.push({case:scenario.name,concurrency,...summary(samples)});
            }
        }
        assert.equal(process.env.CI,'true');
        assert.equal(process.env.DBHOST,'127.0.0.1');
        assert.equal(process.env.DBNAME,'ajax_browser_lifecycle');
        // General Log только для отдельной последовательной SQL-пробы.
        // Общий SqlProfile исключает наблюдателя и Prepare, не выводит исходные SQL.
        const sqlControl = (code,...args) => execFileSync('php',['-r',
            '$pdo = new PDO("mysql:host=127.0.0.1;port=3306;charset=utf8mb4",getenv("DBUSER"),getenv("DBPASS"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);'
            + "$pdo->exec(\"SET time_zone = '+00:00'\");" + code,...args],
            {encoding:'utf8',timeout:30000}).trim();
        const originalOutput = sqlControl('if ((int)$pdo->query("SELECT @@global.general_log")->fetchColumn() !== 0) throw new RuntimeException("General Log уже включён"); echo $pdo->query("SELECT @@global.log_output")->fetchColumn();');
        const sql = {narrow:[],wide:[]};
        try {
            sqlControl('$pdo->exec("SET GLOBAL log_output = \'TABLE\'"); $pdo->exec("SET GLOBAL general_log = ON");');
            for (let i=0;i<3;i++) {
                for (const scenario of cases.slice(0,2)) {
                    const since = sqlControl('require "tools/performance/SqlProfile.php"; (new SqlProfile($pdo,getenv("DBNAME")))->waitForQuiet(); echo $pdo->query("SELECT CAST(NOW(6) AS CHAR)")->fetchColumn();');
                    await probe(scenario,i%2);
                    const report = JSON.parse(execFileSync('php',['tools/performance/sample-metrics.php','--sql-general-counts','--since='+since],{
                        encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024,env:{...process.env,
                            PERF_FIXTURE_CONFIRM:'WORKSPACE_PERFORMANCE_ONLY',PERF_ISOLATED_STAND:'1',PERF_SQL_LOG_DISPOSABLE:'1',
                            PERF_SQL_DBUSER:process.env.DBUSER,PERF_SQL_DBPASS:process.env.DBPASS},
                    }));
                    assert.equal(report.valid,true,'Недостоверный SQL-профиль');
                    assert.ok(report.executions>0,'Пустой SQL-профиль');
                    sql[scenario.name].push(report.executions);
                }
            }
        } finally {
            sqlControl('$pdo->exec("SET GLOBAL general_log = OFF"); $pdo->exec("SET GLOBAL log_output = " . $pdo->quote($argv[1]));',originalOutput);
        }
        // Допуск на служебные запросы: рост на 49 кандидатов даже одного
        // поставщика не должен превращаться в отдельные SQL-вызовы на каждый UID.
        const narrowMedian = percentile(sql.narrow,0.5), wideMedian = percentile(sql.wide,0.5);
        console.log('WORKSPACE_SEARCH_PROFILE '+JSON.stringify({schema:1,prefix:process.env.DBPREFIX,
            sessions:2,rows_per_provider:50,scope:'bounded_ci_http_and_sequential_sql',http,sql,
            sql_source:'general_log_query_execute',sql_growth_budget:20}));
        assert.ok(wideMedian<=narrowMedian+20,'Рост SQL-выполнений при увеличении числа кандидатов: '+narrowMedian+' → '+wideMedian);
        await guest.close();
        assert.deepEqual(errors,[]);
        console.log('Общий HTTP-поиск: 7 поставщиков, 2 владельца, фильтры, скрытые записи, отсутствие дублей, ссылки и no-store — OK');
    } else if (process.env.E2E_ADMIN_NOTIFICATION_REVIEW === '1') {
        await page.setViewportSize({width:390,height:844});
        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/notifications'));
        const panel = page.locator('section.admin-notification-panel--wide')
            .filter({has:page.getByRole('heading',{name:'Ручная приёмка получения',exact:true})});
        const attention = panel.getByRole('navigation',{name:'Требуют внимания — страницы'});
        const pending = panel.getByRole('navigation',{name:'Ожидают подтверждения — страницы'});
        const attentionRows = panel.getByRole('table').nth(0).locator('tbody tr');
        assert.equal(await attentionRows.count(),20);
        let writes = 0;
        page.on('request', request => {
            if (request.method() !== 'GET' && /\/admin\/notifications(?:\/|$)/.test(new URL(request.url()).pathname)) writes++;
        });
        await action(() => attention.getByRole('link',{name:'Следующая страница'}).click());
        assert.match(await attention.innerText(),/Страница 2/);
        assert.equal(new URL(page.url()).searchParams.get('unverified_page'),'1');
        assert.match(await pending.innerText(),/Страница 1/);
        assert.equal(await pending.getByRole('link',{name:'Следующая страница'}).count(),0);
        assert.equal(await attentionRows.count(),1);
        assert.equal(await panel.getByRole('table').nth(1).locator('tbody tr').count(),1);
        await action(() => attentionRows.first().getByRole('link',{name:'История и проверка'}).press('Enter'));
        const detail = panel.getByText('Результат личной проверки:',{exact:false});
        await detail.waitFor();
        assert.equal(new URL(page.url()).searchParams.get('attention_page'),'2');
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),true);
        await page.setViewportSize({width:844,height:390});
        await detail.waitFor();
        assert.match(await attention.innerText(),/Страница 2/);
        assert.doesNotMatch(await panel.innerText(),/review-private@example\.test|QA_REVIEW_PRIVATE/);
        assert.equal(writes,0,'Чтение диагностики отправило изменяющий запрос');
        assert.deepEqual(errors,[]);
        console.log('Admin notification review: mobile AJAX pagination, keyboard detail, orientation and read-only state.');
    } else if (process.env.E2E_ADMIN_ROLE_RECOVERY === '1') {
        await page.setViewportSize({width:390,height:844});
        const rolesUrl = base + '/admin/roles';
        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), rolesUrl));
        const target = process.env.E2E_TARGET_USER;
        assert.ok(target, 'Укажите отдельного тестового пользователя');
        const row = tab => tab.locator('.admin-users-table tbody tr').filter({hasText:'@' + target});
        const form = row(page).locator('form[action*="/roles/assign"]');
        const role = tab => row(tab).getByRole('checkbox',{name:'Проверочная роль',exact:true});
        const credential = form.getByLabel('Текущий пароль',{exact:true});
        const apply = form.getByRole('button',{name:'Применить',exact:true});
        const confirm = page.getByRole('dialog',{name:'Изменение ролей',exact:true})
            .getByRole('button',{name:'Применить роли',exact:true});
        const success = page.getByText('Роли пользователя обновлены',{exact:true});
        const assignment = new URL(await form.getAttribute('action'), page.url());
        const isAssignment = url => url.origin === assignment.origin && url.pathname === assignment.pathname;
        assert.equal(await role(page).isChecked(),false);
        await role(page).check();

        // A wrong password uses the normal form and must not apply the selected role.
        await credential.fill('Неверный пароль стенда');
        await apply.click();
        await action(() => confirm.click());
        await page.getByText('Неверный текущий пароль',{exact:true}).waitFor();
        assert.equal(await role(page).isChecked(),false);
        assert.equal(await credential.inputValue(),'');
        await role(page).check();

        let attempts = 0;
        let ignoredResponse;
        const loseResponse = async route => {
            if (route.request().method() !== 'POST') return route.continue();
            if (++attempts !== 1) return route.continue();
            // Сервер получает штатный POST; только его ответ не доходит до страницы.
            const response = await route.fetch({maxRetries:0,maxRedirects:0});
            ignoredResponse = {status:response.status(), location:response.headers().location};
            await route.abort('connectionreset');
        };
        await page.route(isAssignment,loseResponse);
        try {
            await credential.fill(process.env.E2E_PASSWORD);
            await apply.click();
            const failed = page.waitForEvent('requestfailed',{
                predicate: request => request.method() === 'POST' && isAssignment(new URL(request.url())),
                timeout:15000,
            });
            await confirm.click();
            await failed;
            await form.locator('button[type=submit]:enabled').waitFor();
            assert.equal(attempts,1);
            assert.equal(await credential.inputValue(),'');
            assert.ok([302,303].includes(ignoredResponse?.status));
            assert.equal(new URL(ignoredResponse.location,rolesUrl).pathname.replace(/\/+$/,''),new URL(rolesUrl).pathname);
            assert.equal(await success.count(),0,'При потерянном ответе показан ложный успех');
            assert.equal(await role(page).isChecked(),true);
            assert.equal(await page.evaluate(() => window.ajaxDocumentMarker),marker);

            const fresh = await page.request.get(rolesUrl,{maxRedirects:0});
            assert.equal(fresh.status(),200);
            const assigned = await page.evaluate(({html,target}) => {
                const doc = new DOMParser().parseFromString(html,'text/html');
                const row = [...doc.querySelectorAll('.admin-users-table tbody tr')]
                    .find(row => row.querySelector('strong')?.textContent === '@' + target);
                return [...(row?.querySelectorAll('input[name="role_ids[]"]') || [])]
                    .some(input => input.checked && input.closest('label')?.textContent.trim() === 'Проверочная роль');
            },{html:await fresh.text(),target});
            assert.equal(assigned,true,'Свежий GET не увидел назначение после записи');

            await credential.fill(process.env.E2E_PASSWORD);
            await apply.click();
            await action(() => confirm.click());
            await success.waitFor();
            assert.equal(attempts,2);
            assert.equal(await role(page).isChecked(),true);
        } finally { await page.unroute(isAssignment,loseResponse); }

        // Вернуть одноразовую учётку к исходному набору ролей для остальных тестов.
        await role(page).uncheck();
        await credential.fill(process.env.E2E_PASSWORD);
        await apply.click();
        await action(() => confirm.click());
        await success.waitFor();
        assert.equal(await role(page).isChecked(),false);
        assert.deepEqual(errors,[]);
        console.log('Admin role recovery: committed response lost, no false success, retry and cleanup without document reload.');

        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/'));
        await page.setViewportSize({ width: 320, height: 780 });
        const addField = page.locator('#add-field-btn');
        const fieldRows = page.locator('#custom-fields-container .custom-field');
        const initialFieldCount = await fieldRows.count();
        const fieldName = (field) => field.locator('input[type="text"]').first();
        const originalFocusTarget = initialFieldCount ? fieldName(fieldRows.nth(initialFieldCount - 1)) : addField;
        const dynamicFields = fieldRows.filter({ has: page.locator('input[name^="fields[new_"]') });
        let fieldPosts = 0;
        let fieldNavigations = 0;
        const onFieldRequest = (request) => {
          // The global Messenger reconnects independently of the local fields.
          // Its socket ticket is read-only despite using POST.
          if (request.method() === 'POST' && request.url() !== base + '/messenger/socket-ticket') fieldPosts++;
          if (request.isNavigationRequest()) fieldNavigations++;
        };
        page.on('request', onFieldRequest);
        try {
          await addField.press('Enter');
          await addField.press('Enter');
          await dynamicFields.nth(1).waitFor({ state: 'visible' });
          const firstKey = await dynamicFields.nth(0).getAttribute('data-field-key');
          const secondKey = await dynamicFields.nth(1).getAttribute('data-field-key');
          if (!firstKey || !secondKey || firstKey === secondKey) throw new Error('Invalid dynamic field keys');
          const first = fieldRows.and(page.locator(`[data-field-key="${firstKey}"]`));
          const second = fieldRows.and(page.locator(`[data-field-key="${secondKey}"]`));
          await fieldName(second).fill('qa_unsaved_field');
          await first.locator('.remove-field').press('Enter');
          await first.waitFor({ state: 'detached' });
          await fieldName(second).and(page.locator(':focus')).waitFor({ state: 'visible', timeout: 5000 });
          if (await fieldName(second).inputValue() !== 'qa_unsaved_field') throw new Error('Sibling input was lost');
          await second.locator('.remove-field').press('Space');
          await second.waitFor({ state: 'detached' });
          await originalFocusTarget.and(page.locator(':focus')).waitFor({ state: 'visible', timeout: 5000 });
          if (fieldPosts || fieldNavigations) throw new Error('Local field editing sent a request or reloaded');
        } finally {
          page.off('request', onFieldRequest);
        }
        await page.setViewportSize({width:390,height:844});
        console.log('Admin custom profile fields: keyboard removal retains focus and unsaved sibling without requests.');

        const deactivate = row(page).getByRole('button',{name:'Деактивировать',exact:true});
        const deactivateDialog = page.getByRole('dialog',{name:'Деактивация пользователя',exact:true});
        const focusIsOn = control => control.evaluate(element => element === document.activeElement);
        const status = row(page).locator('.admin-status');
        let deactivationPosts = 0;
        let nativeDialogs = 0;
        page.on('dialog', async native => { nativeDialogs++; await native.dismiss(); });
        const deactivationPath = new URL(await deactivate.locator('xpath=ancestor::form').getAttribute('action'), page.url())
            .pathname.replace(/\/+$/, '');
        page.on('request', req => {
            if (req.method() === 'POST' && new URL(req.url()).pathname.replace(/\/+$/, '') === deactivationPath) {
                deactivationPosts++;
            }
        });
        for (const key of ['Escape', 'Enter']) {
            await deactivate.press('Enter');
            await deactivateDialog.waitFor({timeout:4000});
            assert.match(await deactivateDialog.innerText(), /Данные сохранятся/);
            const cancel = deactivateDialog.getByRole('button',{name:'Отмена',exact:true});
            // Общий диалог устанавливает начальный фокус в следующей задаче браузера.
            await cancel.and(page.locator(':focus')).waitFor({timeout:4000});
            await page.keyboard.press(key);
            await deactivateDialog.waitFor({state:'hidden'});
            assert.ok(await focusIsOn(deactivate), 'После отмены фокус не вернулся к кнопке');
            assert.equal(deactivationPosts,0);
            assert.equal(await status.innerText(),'Активен');
        }
        await deactivate.press('Enter');
        await action(() => deactivateDialog.getByRole('button',{name:'Деактивировать',exact:true}).press('Enter'));
        await page.getByText('Пользователь деактивирован, связанные данные сохранены',{exact:true}).waitFor();
        assert.equal(await status.innerText(),'Деактивирован');
        assert.equal(deactivationPosts,1);
        assert.equal(nativeDialogs,0,'Деактивация вызвала отдельный системный диалог');
        await action(() => row(page).getByRole('button',{name:'Активировать',exact:true}).click());
        assert.equal(await status.innerText(),'Активен');
        assert.deepEqual(errors,[]);
        console.log('Admin deactivation: mobile keyboard confirmation, zero writes on cancel and one AJAX POST on consent.');

        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/registration/'));
        await page.setViewportSize({width:320,height:800});
        const registration = page.locator('#registration_mode');
        const originalMode = await registration.inputValue();
        const selectedMode = originalMode === 'open' ? 'invite' : 'open';
        const saveMode = page.getByRole('button',{name:'Сохранить режим',exact:true});
        const modeDialog = page.getByRole('dialog',{name:'Изменение режима регистрации',exact:true});
        const modeCancel = modeDialog.getByRole('button',{name:'Отмена',exact:true});
        const modeConfirm = modeDialog.getByRole('button',{name:'Сохранить режим',exact:true});
        const modePath = new URL(await registration.locator('xpath=ancestor::form').getAttribute('action'),page.url())
            .pathname.replace(/\/+$/,'');
        let modeWrites = 0;
        page.on('request',req => {
            if (req.method() === 'POST' && new URL(req.url()).pathname.replace(/\/+$/,'') === modePath) modeWrites++;
        });
        await registration.selectOption(selectedMode);
        await saveMode.press('Enter');
        await modeCancel.and(page.locator(':focus')).waitFor({timeout:4000}).catch(() => {
            throw new Error('Нет диалога подтверждения режима. Отправлено POST: ' + modeWrites);
        });
        assert.match(await modeDialog.innerText(),/без инвайта/);
        await page.keyboard.press('Escape');
        await saveMode.and(page.locator(':focus')).waitFor({timeout:4000});
        assert.equal(modeWrites,0);
        assert.equal(await registration.inputValue(),selectedMode);
        const savedMode = page.getByText('Режим регистрации обновлён',{exact:true});
        await saveMode.press('Enter');
        await modeCancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await action(() => modeConfirm.press('Enter'));
        await savedMode.waitFor();
        assert.equal(modeWrites,1);
        assert.equal(await registration.inputValue(),selectedMode);
        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/registration/'));
        assert.equal(await registration.inputValue(),selectedMode);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),true);
        await registration.selectOption(originalMode);
        await saveMode.press('Enter');
        await modeCancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await action(() => modeConfirm.press('Enter'));
        await savedMode.waitFor();
        assert.equal(modeWrites,2);
        assert.equal(await registration.inputValue(),originalMode);
        assert.equal(nativeDialogs,0,'Режим регистрации вызвал системный диалог вместо общего');
        console.log('Registration mode: cancellation keeps focus and sends zero POST; one confirmed AJAX POST persists the selected mode.');
        await page.setViewportSize({width:390,height:844});
        await page.locator('#invite_label').fill('Browser invite to revoke');
        const creation = await page.locator('#invite_label').evaluate(input => ({
            url: input.form.action,
            form: Object.fromEntries(new FormData(input.form))
        }));
        const created = await page.request.post(creation.url,{form:creation.form,maxRedirects:0});
        assert.ok([302,303].includes(created.status()));
        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/registration/'));
        const invite = page.getByRole('row').filter({hasText:'Browser invite to revoke'});
        const revoke = invite.getByRole('button',{name:'Отозвать',exact:true});
        const inviteDialog = page.getByRole('dialog',{name:'Отзыв инвайта',exact:true});
        const cancel = inviteDialog.getByRole('button',{name:'Отмена',exact:true});
        const revokePath = new URL(await invite.locator('form').getAttribute('action'),page.url())
            .pathname.replace(/\/+$/,'');
        let revocations = 0;
        page.on('request',req => {
            if (req.method() === 'POST' && new URL(req.url()).pathname.replace(/\/+$/,'') === revokePath) revocations++;
        });
        await revoke.press('Enter');
        await cancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await page.keyboard.press('Escape');
        await revoke.and(page.locator(':focus')).waitFor({timeout:4000});
        assert.equal(revocations,0);
        assert.equal(await revoke.isVisible(),true);
        await revoke.press('Enter');
        await cancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await action(() => inviteDialog.getByRole('button',{name:'Отозвать',exact:true}).press('Enter'));
        await invite.getByText('Отозван',{exact:true}).waitFor();
        assert.equal(revocations,1);
        assert.deepEqual(errors,[]);
        console.log('Registration invite revocation: one confirmed AJAX POST, none on cancel.');
        await action(() => page.evaluate(url => window.wspace.navigation.visit(url), base + '/admin/settings/'));
        await page.setViewportSize({width:320,height:800});
        const policy = page.locator('#two_factor_required');
        const passwordInput = page.locator('#two_factor_admin_password');
        const savePolicy = page.getByRole('button',{name:'Сохранить политику 2FA',exact:true});
        const policyDialog = page.getByRole('dialog',{name:'Изменение политики 2FA',exact:true});
        const policyCancel = policyDialog.getByRole('button',{name:'Отмена',exact:true});
        const policyConfirm = policyDialog.getByRole('button',{name:'Сохранить политику 2FA',exact:true});
        const policyPath = new URL(await policy.locator('xpath=ancestor::form').getAttribute('action'),page.url())
            .pathname.replace(/\/+$/,'');
        let policyWrites = 0;
        page.on('request',req => {
            if (req.method() === 'POST' && new URL(req.url()).pathname.replace(/\/+$/,'') === policyPath) policyWrites++;
        });
        assert.equal(await policy.inputValue(),'0','Изолированный профиль должен начинаться с необязательной 2FA');
        await policy.selectOption('1');
        await passwordInput.fill('incorrect-fixture-password');
        await savePolicy.press('Enter');
        await policyCancel.and(page.locator(':focus')).waitFor({timeout:4000}).catch(() => {
            throw new Error('Нет диалога подтверждения политики 2FA. Отправлено POST: ' + policyWrites);
        });
        assert.match(await policyDialog.innerText(),/всех активных пользователей/);
        await page.keyboard.press('Escape');
        await savePolicy.and(page.locator(':focus')).waitFor({timeout:4000});
        assert.equal(policyWrites,0);
        assert.equal(await policy.inputValue(),'1');
        await savePolicy.press('Enter');
        await policyCancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await action(() => policyConfirm.press('Enter'));
        await page.getByText('Неверный текущий пароль',{exact:true}).waitFor();
        assert.equal(policyWrites,1);
        assert.equal(await policy.inputValue(),'0');
        await passwordInput.fill(process.env.E2E_PASSWORD);
        await savePolicy.press('Enter');
        await policyCancel.and(page.locator(':focus')).waitFor({timeout:4000});
        await action(() => policyConfirm.press('Enter'));
        await page.getByText('Обязательная 2FA отключена; личные настройки пользователей сохранены',{exact:true}).waitFor();
        assert.equal(policyWrites,2);
        assert.equal(await policy.inputValue(),'0');
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),true);
        assert.equal(nativeDialogs,0,'Политика 2FA вызвала системный диалог вместо общего');
        assert.deepEqual(errors,[]);
        console.log('2FA policy: no POST on cancel, wrong password rejected, current password accepted for one confirmed AJAX POST.');
    } else if (process.env.E2E_VISUAL_BOARDS_PREFLIGHT === '1') {
        // Без этого условия ошибки фикстуры выглядят как тайм-ауты всех сценариев досок.
        await page.locator('[data-home-boards]').waitFor({timeout:5000});
        await page.locator('.sidebar__menu [data-nav-key="boards"]').waitFor({timeout:5000});
        const list = await page.request.get(base+'/api/boards/');
        assert.equal(list.status(),200,'Модуль недоступен при штатной аутентификации');
        const result = await list.json();
        assert.ok(Array.isArray(result.items),'Неверный контракт списка досок');
        assert.equal(result.items.length,0,'Preflight должен использовать чистую базу');
        assert.deepEqual(errors,[]);
        console.log('BOARDS_PREFLIGHT SUCCESS '+boardEngine+' tile/sidebar/HTTP 200/empty');
    } else if (process.env.E2E_VISUAL_BOARDS_UI === '1') {
        await page.setViewportSize({width:360,height:800});
        await page.emulateMedia({reducedMotion:'reduce'});
        const tile = page.locator('[data-home-boards]');
        await tile.waitFor();
        assert.equal(await page.locator('[data-home-recent-board]').count(),0);
        const lists = url=>url.pathname.endsWith('/api/boards/');
        const invitations = url=>url.pathname.endsWith('/api/boards/invitations/list/');
        let releaseList;
        const gate = new Promise(resolve=>{ releaseList = resolve; });
        const unavailable = route=>route.fulfill({status:503,contentType:'application/json',body:'{}'});
        await page.route(lists,async route=>{ await gate; await unavailable(route); });
        await page.route(invitations,unavailable);
        await tile.click();
        const boards = page.locator('[data-visual-boards]');
        const list = state=>boards.locator(`[data-board-list-status][data-state="${state}"]`);
        const inbox = state=>boards.locator(`[data-board-inbox-status][data-state="${state}"]`);
        try { await list('loading').waitFor({timeout:10000}); }
        finally { releaseList(); }
        await list('error').waitFor();
        await inbox('error').waitFor();
        assert.equal(await list('error').textContent(),'Не удалось загрузить список досок.');
        assert.equal(await inbox('error').textContent(),'Не удалось загрузить приглашения.');
        await page.unroute(lists);
        await page.unroute(invitations);
        const ready = () => boards.locator('[data-board-filter] fieldset:enabled').waitFor();
        await ready();
        await boards.locator('[data-board-list-retry]').click();
        await list('empty').waitFor();
        assert.equal(await inbox('error').isVisible(),true,'Успешная загрузка списка не скрывает независимую ошибку приглашений');
        await ready();
        await boards.locator('[data-board-inbox-retry]').click();
        await inbox('empty').waitFor();
        await ready();
        const title = 'Мобильная доска <тест> ' + 'Д'.repeat(65);
        await boards.locator('[data-board-create] [name="title"]').fill(title);
        await boards.locator('[data-board-create] [name="title"]').press('Enter');
        await boards.locator('[data-board-canvas-empty]').waitFor();
        assert.equal(await boards.locator('[data-board-detail]').evaluate(el=>getComputedStyle(el).animationName),'none');
        assert.equal(await boards.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true,'Страница досок шире мобильного контейнера');
        assert.equal(await boards.locator('[data-board-library]').isVisible(),false);
        for (const [width,height] of [[320,600],[390,844],[844,390],[768,1024],[1366,768],[1440,900]]) {
            await page.setViewportSize({width,height});
            // На границе desktop меняется margin-left общей оболочки.
            // Ждём фактическое завершение CSS transition, а не произвольную паузу.
            await page.evaluate(async()=>{
                const shell=document.querySelector('.wrapper__content');
                shell.getBoundingClientRect();
                await Promise.all(shell.getAnimations().map(animation=>animation.finished.catch(()=>{})));
                await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
            });
            const main = page.locator('#main-content');
            const surface = boards.locator('[data-board-surface-home] [data-board-surface]');
            const surfaceBox = await surface.boundingBox();
            const mainBox = await main.boundingBox();
            for (const key of ['x','y','width','height']) assert.ok(Math.abs(surfaceBox[key]-mainBox[key]) <= 2,key);
            assert.ok(surfaceBox.height >= height-150);
            assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth+1),true);
            // ResizeObserver обновляет экранную матрицу камеры на следующем кадре.
            // Для новой пустой доски ожидаем центр именно нового viewport.
            await page.waitForFunction(()=>{
                const canvas=document.querySelector('[data-board-surface-home] [data-board-surface]');
                return document.querySelector('[data-board-world]').getAttribute('transform')
                    === 'translate('+canvas.clientWidth/2+' '+canvas.clientHeight/2+') scale(1)';
            });
            const camera=await boards.locator('[data-board-world]').getAttribute('transform');
            await boardPanel(boards,'tools');
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            assert.deepEqual(await surface.boundingBox(),surfaceBox,'Инструменты не двигают холст');
            assert.equal(await boards.locator('[data-board-world]').getAttribute('transform'),camera);
            await boards.locator('[data-board-tools] > summary').click();
            await boardPanel(boards,'settings');
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            assert.deepEqual(await surface.boundingBox(),surfaceBox,'Управление не двигает холст');
            assert.equal(await boards.locator('[data-board-world]').getAttribute('transform'),camera);
            console.log('Доски, реальный PHP/MySQL: '+boardEngine+' '+width+'×'+height);
            await boards.locator('[data-board-settings] > summary').click();
        }
        await page.setViewportSize({width:360,height:800});
        await boardPanel(boards,'tools');
        const newLabel=boards.locator('[data-board-object-form] textarea[name="label"]');
        await newLabel.fill('Черновик нового объекта '+stamp);
        const leaveAttempt=page.evaluate(href=>window.wspace.navigation.visit(href),base+'/');
        await page.getByText('Несохранённые изменения',{exact:true}).waitFor();
        await page.getByRole('button',{name:'Отмена',exact:true}).click();
        await leaveAttempt;
        assert.equal(await newLabel.inputValue(),'Черновик нового объекта '+stamp,'Отмена AJAX-перехода сохраняет черновик');
        assert.equal(await boards.locator('[data-board-detail]').isVisible(),true);
        await newLabel.fill('');
        await boards.locator('[data-board-tools] > summary').click();
        await page.evaluate(href=>window.wspace.navigation.visit(href),base+'/');
        const recent = page.locator('[data-home-recent-board]');
        await recent.waitFor();
        assert.equal(await recent.locator('small').textContent(),title);
        const href = new URL(await recent.getAttribute('href'),base);
        assert.match(href.searchParams.get('board'),/^[a-f0-9]{32}$/);
        await recent.click();
        await page.waitForFunction(title=>document.querySelector('[data-board-title]')?.textContent===title,title);
        // Проверяем штатный page-runtime при последовательных переходах между модулями.
        const goBoardModule = key => navigateModule(key, () => page.evaluate(key=> {
            const link=document.querySelector('.sidebar__menu [data-nav-key="'+key+'"]');
            return wspace.navigation.visit(link.href);
        },key));
        for (const key of ['notes','calendar','files','messenger']) {
            await goBoardModule(key);
            assert.equal(await page.locator('[data-visual-boards]').count(),0);
            assert.equal(await page.locator('[data-visual-boards][data-workspace-viewport]').count(),0,'Атрибут холста досок не должен переживать переход');
            await goBoardModule('boards');
            await ready();
            await boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true}).click();
            await page.waitForFunction(title=>document.querySelector('[data-board-title]')?.textContent===title,title);
            assert.equal(await page.locator('[data-board-surface-home] [data-board-surface]').count(),1);
        }
        await boardLibrary(boards);
        assert.equal(await page.evaluate(() => new URL(location.href).searchParams.has('board')),false);
        await ready();
        await boards.locator('[data-board-filter] [name="q"]').fill('нет такой доски');
        await boards.locator('[data-board-filter] button[type="submit"]').click();
        await list('empty').waitFor();
        assert.equal(await boards.locator('[data-board-detail]').isVisible(),false,'Поиск вновь открыл доску из исходного URL');
        assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
        const guest = await browser.newPage({viewport:{width:1280,height:800}});
        await guest.goto(base + '/auth/login/');
        await guest.locator('#login').fill(process.env.E2E_BOARDS_GUEST);
        await guest.locator('#password').fill(process.env.E2E_BOARDS_GUEST_PASSWORD);
        await Promise.all([
            guest.waitForURL(url=>!url.pathname.includes('/auth/login')),
            guest.getByRole('button',{name:'Войти',exact:true}).click(),
        ]);
        await guest.locator('[data-home-boards]').waitFor();
        assert.equal(await guest.locator('[data-home-recent-board]').count(),0,'Чужая доска раскрыта в личной сводке');
        assert.deepEqual(errors,[]);
        console.log('Visual Boards UI: dashboard and private recent link, loading/empty/error/retry, 360px and reduced-motion without page reload.');
    } else if (process.env.E2E_VISUAL_BOARDS_SAVING === '1') {
        await visit('boards');
        await page.setViewportSize({width:390,height:844});
        const boards = page.locator('[data-visual-boards]');
        const title = 'Сохранение ' + stamp;
        const feedback = message => page.waitForFunction(
            message => document.querySelector('[data-board-feedback]').textContent===message,message);
        const create = boards.locator('[data-board-create] [name="title"]');
        await create.fill(title);
        await create.press('Enter');
        await feedback('Доска создана.');
        const button = boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true});
        const uid = await button.getAttribute('data-uid');
        const api = base + '/api/boards/' + uid + '/';
        await boardPanel(boards,'tools');
        const form = boards.locator('[data-board-object-form]');
        const text = form.locator('[name="label"]');
        const save = form.locator('[data-board-object-save]');
        const undo = boards.locator('[data-board-undo]');
        const redo = boards.locator('[data-board-redo]');
        const state = boards.locator('[data-board-save-state]');
        const objects = boards.locator('[data-board-world] [data-board-object-uid]');
        const read = async () => (await page.request.get(api)).json();
        assert.equal(await undo.isDisabled(),true);
        await text.fill('Начальный текст');
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await objects.count(),1);
        await text.fill('Автосохранение');
        await page.waitForFunction(()=>document.querySelector('[data-board-save-state]').dataset.state==='unsaved');
        await page.waitForFunction(()=>document.querySelector('[data-board-world] .board-object__label')?.textContent==='Автосохранение');
        await feedback('Объект сохранён.');
        assert.equal((await read()).objects[0].text,'Автосохранение');
        await undo.click();
        await feedback('Действие отменено.');
        assert.equal((await read()).objects[0].text,'Начальный текст');
        await undo.click();
        await feedback('Действие отменено.');
        assert.equal(await objects.count(),0);
        await redo.click();
        await feedback('Действие повторено.');
        assert.equal(await objects.count(),1);
        await redo.click();
        await feedback('Действие повторено.');
        assert.equal((await read()).objects[0].text,'Автосохранение');
        const before = await read();
        const seen = [];
        const path = new URL(api).pathname.replace(/\/$/,'');
        const commands = (url) => url.pathname.replace(/\/$/,'')===path;
        await page.route(commands, async route=>{
            if (route.request().method()!=='POST') return route.continue();
            const payload = route.request().postDataJSON();
            seen.push(payload.command_id);
            const saved = await route.fetch();
            assert.ok(saved.ok());
            if (seen.length===1) await route.abort('failed');
            else await route.fulfill({response:saved});
        });
        await form.locator('[name="existing"]').selectOption(before.objects[0].uid);
        await text.fill('Ответ потерян после записи');
        await page.waitForFunction(()=>document.querySelector('[data-board-save-state]').textContent.includes('Связь прервана'));
        const confirmed = await read();
        assert.equal(confirmed.objects[0].text,'Ответ потерян после записи');
        assert.equal(confirmed.version,before.version+1);
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await feedback('Объект сохранён.');
        assert.equal((await read()).version,confirmed.version,'Повтор после потери ответа создал вторую ревизию');
        assert.equal(seen.length,2);
        assert.equal(seen[0],seen[1],'Автоповтор отправил новый command_id');
        assert.equal(await state.getAttribute('data-state'),'saved');
        await page.unroute(commands);
        await undo.click();
        await feedback('Действие отменено.');
        assert.equal((await read()).objects[0].text,'Автосохранение');
        assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
        assert.deepEqual(errors,[]);
        console.log('Visual Boards autosave, undo/redo and lost acknowledgement AJAX OK; ' + boardEngine + ' '+browser.version());
    } else if (process.env.E2E_VISUAL_BOARDS_DIAGRAMS === '1') {
        await visit('boards');
        await page.setViewportSize({width:390,height:844});
        const boards = page.locator('[data-visual-boards]');
        const title = 'Диаграммы ' + stamp;
        const feedback = message => page.waitForFunction(
            message => document.querySelector('[data-board-feedback]').textContent===message,message);
        const create = boards.locator('[data-board-create] [name="title"]');
        await create.fill(title);
        await create.press('Enter');
        await feedback('Доска создана.');
        await boardPanel(boards,'tools');
        const form = boards.locator('[data-board-object-form]');
        const world = boards.locator('[data-board-world]');
        const objects = world.locator('[data-board-object-uid]');
        const template = form.locator('[name="diagram_template"]');
        const choices = form.locator('[name="existing"]');
        const save = form.locator('[data-board-object-save]');
        const batch = async (control) => {
            const response = page.waitForResponse(resp=>resp.request().method()==='POST'
                && /\/api\/boards\/[0-9a-f]{32}\/?$/.test(new URL(resp.url()).pathname)
                && resp.request().postDataJSON()?.action==='object_batch');
            await control.click();
            assert.ok((await response).ok());
            await feedback('Изменения холста сохранены.');
        };
        assert.equal(await template.locator('option').count(),4);
        await template.selectOption('decision');
        await batch(form.locator('[data-board-template-insert]'));
        assert.equal(await objects.count(),10);
        assert.deepEqual(await world.locator('.board-connector__caption').allTextContents(),['Да','Нет']);
        assert.equal(await world.locator('polygon').count(),1);
        assert.equal(await world.locator('rect[rx="35"]').count(),2);
        const labeledBranch = (await choices.locator('option').allTextContents()).find(text=>text.endsWith(': Да'));
        assert.ok(labeledBranch);
        await choices.selectOption({label:labeledBranch});
        await form.locator('[name="connector_caption"]').fill('Да <1>');
        await save.click();
        await feedback('Объект сохранён.');
        assert.deepEqual(await world.locator('.board-connector__caption').allTextContents(),['Да <1>','Нет']);
        await form.locator('[name="shape_set"]').selectOption('data');
        assert.equal(await form.locator('[name="kind"]').inputValue(),'data');
        assert.equal(await form.locator('[name="label"]').inputValue(),'Ввод / вывод');
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await world.locator('polygon').count(),2);
        await template.selectOption('mind');
        await batch(form.locator('[data-board-template-insert]'));
        assert.equal(await objects.count(),20);
        const root = (await choices.locator('option').allTextContents()).find(text=>text.endsWith(': Главная тема'));
        assert.ok(root);
        await choices.selectOption({label:root});
        await form.locator('[name="child_topic"]').fill('Деталь <2>');
        await batch(form.locator('[data-board-topic-add]'));
        assert.equal(await objects.count(),22);
        assert.equal(await world.locator('.board-object__label').getByText('Деталь <2>',{exact:true}).count(),1);
        await template.selectOption('decision');
        await batch(form.locator('[data-board-template-insert]'));
        assert.equal(await objects.count(),32);
        const keys = await objects.evaluateAll(nodes=>nodes.map(node=>node.dataset.boardObjectUid));
        assert.equal(new Set(keys).size,keys.length,'Шаблон повторно использовал UID');
        await boardLibrary(boards);
        await boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true}).click();
        await page.waitForFunction(()=>document.querySelector('[data-board-world]').childElementCount===32);
        assert.equal(await world.locator('.board-connector__caption').getByText('Да <1>',{exact:true}).count(),1);
        const board = boards.locator('[data-board-fit]');
        await board.click();
        assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
        assert.deepEqual(errors,[]);
        console.log('Visual Boards diagram library and mind map AJAX OK; ' + boardEngine + ' '+browser.version());
    } else if (process.env.E2E_VISUAL_BOARDS_OBJECTS === '1') {
        await visit('boards');
        await page.setViewportSize({width:390,height:844});
        const boards = page.locator('[data-visual-boards]');
        const title = 'Схема ' + stamp;
        const feedback = (message) => page.waitForFunction(
            message => document.querySelector('[data-board-feedback]').textContent === message,message);
        const create = boards.locator('[data-board-create] [name="title"]');
        await create.fill(title);
        await create.press('Enter');
        await feedback('Доска создана.');
        await boardPanel(boards,'tools');
        const form = boards.locator('[data-board-object-form]');
        const world = boards.locator('[data-board-world]');
        const canvas = boards.locator('[data-board-surface]');
        const objects = world.locator('[data-board-object-uid]');
        const save = form.locator('[data-board-object-save]');
        const objectChoice = form.locator('[name="existing"]');
        const kind = form.locator('[name="kind"]');
        await form.locator('[name="label"]').fill('Эскиз <1>\nПлан');
        await form.locator('[name="bold"]').check();
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await objects.count(),1);
        assert.equal(await world.locator('.board-object__label').textContent(),'Эскиз <1>\nПлан');
        assert.equal(await world.locator('.board-object__label').evaluate(node => node.style.fontWeight),'bold');
        const sticky = await objectChoice.inputValue();
        await objectChoice.selectOption('');
        await kind.selectOption('ellipse');
        await form.locator('[name="color"]').selectOption('blue');
        await form.locator('[data-board-object-place]').click();
        await canvas.click({position:{x:235,y:175}});
        await feedback('Объект сохранён.');
        await boardPanel(boards,'tools');
        const ellipse = await objectChoice.inputValue();
        assert.equal(await world.locator('ellipse').count(),1);
        await objectChoice.selectOption('');
        await kind.selectOption('connector');
        await form.locator('[name="from"]').selectOption(sticky);
        await form.locator('[name="to"]').selectOption(ellipse);
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await objects.count(),3);
        assert.equal(await world.locator('path').count(),1);
        await objectChoice.selectOption('');
        await kind.selectOption('arrow');
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await objects.count(),4);
        await objectChoice.selectOption('');
        await kind.selectOption('line');
        await form.locator('[data-board-object-place]').click();
        await canvas.click({position:{x:25,y:185}});
        await canvas.click({position:{x:90,y:218}});
        await feedback('Объект сохранён.');
        assert.equal(await objects.count(),5);
        const button = boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true});
        await boardLibrary(boards);
        await button.click();
        await boardPanel(boards,'tools');
        await page.waitForFunction(() => document.querySelector('[data-board-world]').childElementCount === 5);
        await objectChoice.selectOption(sticky);
        await form.locator('[name="label"]').fill('Текст сохранён');
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await world.locator('.board-object__label').getByText('Текст сохранён',{exact:true}).count(),1);
        await form.locator('[data-board-object-remove]').click();
        await feedback('Объект удалён.');
        assert.equal(await objects.count(),3,'Связанный соединитель должен удалиться с объектом');
        assert.equal(await world.locator('path').count(),1,'Оставшаяся стрелка не должна удалиться');
        await objectChoice.selectOption('');
        await kind.selectOption('stroke');
        await form.locator('[data-board-object-place]').click();
        await canvas.scrollIntoViewIfNeeded();
        const canvasBox = await canvas.boundingBox();
        await page.mouse.move(canvasBox.x+48,canvasBox.y+170);
        await page.mouse.down();
        await page.mouse.move(canvasBox.x+113,canvasBox.y+91,{steps:10});
        await page.mouse.up();
        await feedback('Объект сохранён.');
        await boardPanel(boards,'tools');
        assert.equal(await objects.count(),4);
        const stroke = await objectChoice.inputValue();
        assert.equal(await objects.filter({has:page.locator('polyline')}).count(),1);
        const uidLocator = id => world.locator(`[data-board-object-uid="${id}"]`);
        const edit = async (operation, extra = []) => {
            for (const id of extra) {
                await form.locator('[name="additional"]').selectOption(id);
                await form.locator('[data-board-object-select-add]').click();
            }
            await form.locator('[name="operation"]').selectOption(operation);
            const response = page.waitForResponse(resp=>resp.request().method()==='POST'
                && /\/api\/boards\/[0-9a-f]{32}\/?$/.test(new URL(resp.url()).pathname)
                && resp.request().postDataJSON()?.action==='object_batch');
            await form.locator('[data-board-object-operate]').click();
            assert.ok((await response).ok(),operation);
            await feedback('Изменения холста сохранены.');
        };
        await objectChoice.selectOption(ellipse);
        await form.locator('[name="width"]').fill('116');
        await form.locator('[name="height"]').fill('80');
        await form.locator('[name="rotation"]').fill('45');
        await save.click();
        await feedback('Объект сохранён.');
        assert.match(await uidLocator(ellipse).getAttribute('transform'),/^rotate\(45 /);
        assert.equal(await uidLocator(ellipse).locator('ellipse').getAttribute('rx'),'58');
        await edit('left',[stroke]);
        const pointX = async id => Number((await uidLocator(id).locator('polyline').first().getAttribute('points')).split(',')[0]);
        const xBeforeDrag = await pointX(stroke);
        await edit('group');
        await objectChoice.selectOption(stroke);
        assert.equal(await world.locator('[data-board-object-selected]').count(),2);
        await boards.locator('[data-board-fit]').click();
        const shape = uidLocator(ellipse).locator('ellipse');
        // В новой компоновке инструменты поверх холста: закрываем штатной кнопкой,
        // затем подтверждаем реальное попадание указателя, а не кликаем через панель.
        await boards.locator('[data-board-tools] > summary').click();
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        await shape.scrollIntoViewIfNeeded();
        const point = await shape.evaluate((el,uid)=>{
            const r=el.getBoundingClientRect();
            for (const fx of [.5,.3,.7]) for (const fy of [.5,.3,.7]) {
                const x=r.left+r.width*fx,y=r.top+r.height*fy;
                if (document.elementFromPoint(x,y)?.closest('[data-board-object-uid]')?.dataset.boardObjectUid === uid) return {x,y};
            }
            return null;
        },ellipse);
        assert.ok(point,'Выбранный объект должен быть доступен для перетаскивания после закрытия панели');
        await page.mouse.move(point.x,point.y);
        await page.mouse.down();
        await page.mouse.move(point.x+30,point.y+18,{steps:8});
        await page.mouse.up();
        await page.waitForFunction(({stroke,x})=>Number(document.querySelector(`[data-board-object-uid="${stroke}"] polyline`)
            ?.getAttribute('points')?.split(',')[0])>x,{stroke,x:xBeforeDrag});
        await feedback('Изменения холста сохранены.');
        await boardPanel(boards,'tools');
        await edit('lock');
        assert.equal(await world.locator('[data-board-object-locked]').count(),2);
        assert.equal(await save.isDisabled(),true);
        await edit('unlock');
        assert.equal(await world.locator('[data-board-object-locked]').count(),0);
        await edit('back');
        const orderedUids = await objects.evaluateAll(nodes=>nodes.map(node=>node.dataset.boardObjectUid));
        assert.deepEqual(new Set(orderedUids.slice(0,2)),new Set([stroke,ellipse]));
        await edit('duplicate');
        assert.equal(await objects.count(),6);
        assert.equal(await world.locator('[data-board-object-selected]').count(),2);
        await edit('ungroup');
        const copied = await world.locator('[data-board-object-selected]').first().getAttribute('data-board-object-uid');
        const nonselected = await objects.evaluateAll(nodes=>nodes.filter(n=>!n.hasAttribute('data-board-object-selected')).map(n=>n.dataset.boardObjectUid));
        await edit('spreadX',[nonselected.find(id=>id!==ellipse && id!==stroke)]);
        await boardLibrary(boards);
        await button.click();
        await boardPanel(boards,'tools');
        await page.waitForFunction(()=>document.querySelector('[data-board-world]').childElementCount===6);
        assert.equal(await uidLocator(copied).count(),1);
        const regionNav = boards.locator('[data-board-region-nav]');
        const regionChoice = boards.locator('[data-board-region-choice]');
        const dialog = boards.locator('[data-board-presentation]');
        const enter = boards.locator('[data-board-presentation-open]');
        const position = boards.locator('[data-board-presentation-position]');
        assert.equal(await regionNav.isVisible(),false);
        async function createRegion(type,title) {
            await objectChoice.selectOption('');
            await kind.selectOption(type);
            await form.locator('[name="region_name"]').fill(title);
            await save.click();
            await feedback('Объект сохранён.');
            return objectChoice.inputValue();
        }
        const firstFrame = await createRegion('frame','Кадр <1>');
        assert.equal(await uidLocator(firstFrame).locator('text').textContent(),'Кадр <1>');
        await form.locator('[name="width"]').fill('2100');
        await save.click();
        await feedback('Объект сохранён.');
        assert.equal(await uidLocator(firstFrame).locator('rect').getAttribute('width'),'2100');
        await createRegion('frame','Кадр 2');
        const area = await createRegion('area','Рабочая область');
        assert.equal(await regionChoice.locator('option').count(),3);
        await closeBoardPanel(boards,'tools');
        await regionChoice.selectOption(area);
        await boards.locator('[data-board-region-jump]').click();
        const canvasView = async () => {
            await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
            return world.getAttribute('transform');
        };
        const beforePresentation = await canvasView();
        await regionChoice.selectOption(firstFrame);
        await enter.click();
        assert.equal(await dialog.isVisible(),true);
        assert.equal(await position.textContent(),'1 / 2: Кадр <1>');
        assert.equal(await world.getAttribute('clip-path'),'url(#visualBoardPresentationClip)');
        assert.equal(await world.locator('[data-board-region-kind]').count(),0);
        const firstView = await canvasView();
        await page.keyboard.press('ArrowRight');
        assert.equal(await position.textContent(),'2 / 2: Кадр 2');
        assert.notEqual(await canvasView(),firstView);
        assert.equal(await boards.locator('[data-board-presentation-next]').isDisabled(),true);
        await boards.locator('[data-board-presentation-prev]').click();
        assert.equal(await position.textContent(),'1 / 2: Кадр <1>');
        await page.keyboard.press('Escape');
        await dialog.waitFor({state:'hidden'});
        await page.waitForFunction(()=>document.querySelector('[data-board-surface-home] [data-board-surface]')!==null);
        assert.equal(await canvasView(),beforePresentation,'Выход не восстановил камеру редактора');
        assert.equal(await world.getAttribute('clip-path'),null);
        assert.equal(await world.locator('[data-board-region-kind]').count(),3);
        await boardPanel(boards,'tools');
        await objectChoice.selectOption(firstFrame);
        await edit('front');
        await closeBoardPanel(boards,'tools');
        await regionChoice.selectOption(firstFrame);
        await enter.click();
        assert.equal(await position.textContent(),'2 / 2: Кадр <1>');
        await boards.locator('[data-board-presentation-close]').click();
        await dialog.waitFor({state:'hidden'});

        await boardPanel(boards,'settings');
        await boards.getByRole('button',{name:'Архивировать',exact:true}).click();
        await feedback('Доска в архиве.');
        assert.equal(await form.isVisible(),false);
        assert.equal(await objects.count(),9);
        await closeBoardPanel(boards,'settings');
        await enter.click();
        assert.equal(await dialog.isVisible(),true,'Фреймы доступны на архивной доске без редактирования');
        await boards.locator('[data-board-presentation-close]').click();
        await dialog.waitFor({state:'hidden'});
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
        assert.equal(await page.evaluate(() => window.ajaxDocumentMarker),marker,'Объекты перезагрузили документ');
        assert.deepEqual(errors,[]);
        console.log('Visual Boards objects AJAX OK; ' + boardEngine + ' ' + browser.version());
    } else if (process.env.E2E_VISUAL_BOARDS_METADATA === '1') {
        await visit('boards');
        await page.setViewportSize({width:390,height:844});
        const boards = page.locator('[data-visual-boards]');
        const feedback = boards.locator('[data-board-feedback]');
        const create = boards.locator('[data-board-create]');
        const detail = boards.locator('[data-board-detail]');
        const list = boards.locator('[data-board-list]');
        const title = 'Личная доска ' + stamp;
        const renamed = title + ' обновлена';
        let writes = 0;
        page.on('request', request => {
            if (request.method() === 'POST' && /\/api\/boards\/[0-9a-f]{32}\/?$/.test(new URL(request.url()).pathname)) ++writes;
        });
        await create.locator('[name="title"]').fill(title);
        await create.locator('[name="title"]').press('Enter');
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Доска создана.');
        const viewport = boards.locator('[data-board-viewport]');
        const surface = viewport.locator('[data-board-surface]');
        const zoom = viewport.locator('[data-board-zoom-level]');
        const cameraTransform = () => viewport.locator('[data-board-world]').getAttribute('transform');
        const fit = viewport.getByRole('button',{name:'Показать всё',exact:true});
        await surface.scrollIntoViewIfNeeded();
        await page.waitForFunction(() => document.querySelector('[data-board-zoom-level]').value === '100%');
        const home = await cameraTransform();
        const screen = await surface.boundingBox();
        const x = Math.floor(screen.x + screen.width / 2);
        const y = Math.floor(screen.y + screen.height / 2);
        await page.mouse.move(x,y);
        await page.mouse.down();
        await page.mouse.move(x + 45,y - 30,{steps:4});
        await page.mouse.up();
        await page.waitForFunction(home => document.querySelector('[data-board-world]').getAttribute('transform') !== home,home);
        const dragged = await cameraTransform();
        await page.mouse.wheel(40,22);
        await page.waitForFunction(dragged => document.querySelector('[data-board-world]').getAttribute('transform') !== dragged,dragged);
        assert.equal(await zoom.textContent(),'100%','Прокрутка тачпада не должна менять масштаб');
        await page.keyboard.down('Control');
        await page.mouse.wheel(0,-100);
        await page.keyboard.up('Control');
        await page.waitForFunction(() => parseInt(document.querySelector('[data-board-zoom-level]').value,10) > 100);
        const enlarged = await zoom.textContent();
        await viewport.locator('[data-board-grid]').uncheck();
        await viewport.locator('[data-board-guides]').uncheck();
        await page.waitForFunction(() => document.querySelector('[data-board-guide-lines]').getAttribute('visibility') === 'hidden');
        const beforeMap = await cameraTransform();
        await viewport.locator('[data-board-minimap] svg').click({position:{x:14,y:16}});
        await page.waitForFunction(previous => document.querySelector('[data-board-world]').getAttribute('transform') !== previous,beforeMap);
        await boardLibrary(boards);
        await boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true}).click();
        await surface.waitFor();
        await page.waitForFunction(enlarged => document.querySelector('[data-board-zoom-level]').value === enlarged,enlarged);
        assert.equal(await viewport.locator('[data-board-grid]').isChecked(),false);
        await fit.click();
        await page.waitForFunction(() => document.querySelector('[data-board-zoom-level]').value === '100%');
        await surface.scrollIntoViewIfNeeded();
        const touchArea = await surface.boundingBox();
        const tx = Math.floor(touchArea.x + touchArea.width / 2);
        const ty = Math.floor(touchArea.y + touchArea.height / 2);
        if (boardEngine === 'chromium') {
        const cdp = await page.context().newCDPSession(page);
        await cdp.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:2});
        const point = (x,id) => ({x,y:ty,id});
        await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[point(tx-20,1),point(tx+20,2)]});
        await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[point(tx-42,1),point(tx+42,2)]});
        await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
        await page.waitForFunction(() => parseInt(document.querySelector('[data-board-zoom-level]').value,10) > 100);
        await cdp.send('Emulation.setTouchEmulationEnabled',{enabled:false});
        await cdp.detach();
        } else console.log('Pinch: CDP-профиль Chromium; Firefox проверяет остальные действия с камерой.');
        await surface.press('Home');
        await page.waitForFunction(() => document.querySelector('[data-board-zoom-level]').value === '100%');
        await viewport.locator('[data-board-world]').evaluate(world => {
            const rect = document.createElementNS('http://www.w3.org/2000/svg','rect');
            for (const [name,value] of Object.entries({x:17800,y:-35000,width:39000,height:20500})) rect.setAttribute(name,value);
            world.append(rect);
        });
        await fit.click();
        await page.waitForFunction(() => {
            const surface = document.querySelector('[data-board-surface]').getBoundingClientRect();
            const sample = document.querySelector('[data-board-world] rect').getBoundingClientRect();
            return sample.left > surface.left && sample.right < surface.right
                && sample.top > surface.top && sample.bottom < surface.bottom;
        });
        assert.ok(Number(await viewport.locator('[data-board-map-content]').getAttribute('width')) > 0);
        await viewport.locator('[data-board-world] rect').evaluate(rect => rect.remove());
        await surface.press('Escape');
        assert.equal(await fit.evaluate(button => button === document.activeElement),true);
        await boardPanel(boards,'settings');
        await detail.locator('[name="title"]').fill(renamed);
        await detail.getByRole('button',{name:'Переименовать'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Название сохранено.');
        await boardPanel(boards,'settings');
        await detail.getByRole('button',{name:'Дублировать'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Копия создана.');
        assert.equal(await list.getByRole('button',{name:renamed,exact:true,includeHidden:true}).count(),2);
        await boardPanel(boards,'settings');
        await detail.getByRole('button',{name:'Архивировать'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Доска в архиве.');
        assert.equal(await detail.getByRole('button',{name:'Переименовать'}).count(),0);
        assert.equal(await viewport.isVisible(),true,'Холст архива доступен для просмотра');
        await boardPanel(boards,'settings');
        await detail.getByRole('button',{name:'Переместить в корзину'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Доска в корзине.');
        assert.equal(await viewport.isVisible(),false,'Холст доски в корзине скрыт');
        await boardPanel(boards,'settings');
        await detail.getByRole('button',{name:'Восстановить'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Доска восстановлена.');
        assert.equal(await boards.locator('[data-board-filter] [name="state"]').inputValue(),'archived');
        await boardPanel(boards,'settings');
        await detail.getByRole('button',{name:'Восстановить'}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-feedback]').textContent === 'Доска восстановлена.');
        assert.equal(await boards.locator('[data-board-filter] [name="state"]').inputValue(),'active');
        await boardLibrary(boards);
        await boards.locator('[data-board-filter] [name="q"]').fill('ненайденное название');
        await boards.getByRole('button',{name:'Найти',exact:true}).click();
        await page.waitForFunction(() => document.querySelector('[data-board-list-status]').textContent === 'Досок не найдено.');
        await boards.locator('[data-board-filter] [name="q"]').fill(renamed);
        await boards.getByRole('button',{name:'Найти',exact:true}).click();
        await list.getByRole('button',{name:renamed,exact:true,includeHidden:true}).first().waitFor({state:'attached'});
        assert.equal(await list.getByRole('button',{name:renamed,exact:true,includeHidden:true}).count(),2);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            'Мобильный список не должен выходить за ширину окна');
        assert.equal(writes,7,'Одно действие должно отправлять ровно одну команду');
        assert.equal(await page.evaluate(() => window.ajaxDocumentMarker),marker,'Управление досками перезагрузило документ');
        assert.deepEqual(errors,[]);
        console.log('Visual Boards metadata AJAX OK; ' + boardEngine + ' ' + browser.version());
    } else if (process.env.E2E_VISUAL_BOARDS_ACCESS === '1' || process.env.E2E_VISUAL_BOARDS_FILES === '1' || process.env.E2E_VISUAL_BOARDS_COLLAB === '1' || process.env.E2E_VISUAL_BOARDS_DISCUSSIONS === '1' || process.env.E2E_VISUAL_BOARDS_HISTORY === '1' || process.env.E2E_VISUAL_BOARDS_ROLES === '1' || process.env.E2E_VISUAL_BOARDS_EXPORT === '1' || process.env.E2E_VISUAL_BOARDS_RESOURCES === '1') {
        await visit('boards');
        await page.setViewportSize({width:390,height:844});
        const guest = await browser.newPage({viewport:{width:1280,height:800}});
        guest.on('pageerror', error => errors.push(error.message));
        await guest.goto(base + '/auth/login/');
        await guest.locator('#login').fill(process.env.E2E_BOARDS_GUEST);
        await guest.locator('#password').fill(process.env.E2E_BOARDS_GUEST_PASSWORD);
        await Promise.all([
            guest.waitForURL(url => !url.pathname.includes('/auth/login')),
            guest.getByRole('button', {name:'Войти',exact:true}).click(),
        ]);
        await guest.locator('.sidebar__menu [data-nav-key="boards"]').click();
        const guestBoards = guest.locator('[data-visual-boards]');
        await guestBoards.waitFor();
        const guestMarker = await guest.evaluate(() => (window.ajaxDocumentMarker = crypto.randomUUID()));
        const accountId = (await guestBoards.getByText('Ваш ID для приглашений:').textContent()).match(/\d+$/)[0];
        const boards = page.locator('[data-visual-boards]');
        const title = 'Общая доска ' + stamp;
        const waitFeedback = (page, message) => page.waitForFunction(
            message => document.querySelector('[data-board-feedback]').textContent === message, message);
        await boards.locator('[data-board-create] [name="title"]').fill(title);
        await boards.locator('[data-board-create] [name="title"]').press('Enter');
        await waitFeedback(page,'Доска создана.');
        const button = boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true});
        const uid = await button.getAttribute('data-uid');
        const url = base + '/api/boards/' + uid;
        assert.equal((await guest.request.get(url)).status(),404);
        assert.equal((await guest.request.post(url,{data:{action:'rename'}})).status(),403,
            'Выдача доступа должна оставаться защищённой CSRF');
        const testFiles = process.env.E2E_VISUAL_BOARDS_FILES === '1';
        const testCollab = process.env.E2E_VISUAL_BOARDS_COLLAB === '1';
        const testDiscussions = process.env.E2E_VISUAL_BOARDS_DISCUSSIONS === '1';
        const testHistory = process.env.E2E_VISUAL_BOARDS_HISTORY === '1';
        const testRoles = process.env.E2E_VISUAL_BOARDS_ROLES === '1';
        const testExport = process.env.E2E_VISUAL_BOARDS_EXPORT === '1';
        const testResources = process.env.E2E_VISUAL_BOARDS_RESOURCES === '1';
        if (testCollab) assert.equal((await guest.request.post(url+'/sync/',{data:{cursor:null,selection:[]}})).status(),403,
            'Синхронизация не должна обходить CSRF');
        let privateHref, sharedHref, textHref;
        if (testFiles) {
            await boardPanel(boards,'tools');
            const editor = boards.locator('[data-board-object-form]');
            const kind = editor.locator('[name="kind"]');
            const ref = editor.locator('[name="file_reference"]');
            const pick = editor.locator('[name="file_choice"]');
            const save = editor.locator('[data-board-object-save]');
            const privateName = 'Личное изображение <1>';
            const openFile = href => new URL(href,base).href;
            const assertRaster = async (session, href) => {
                const response = await session.request.get(openFile(href));
                assert.equal(response.status(),200);
                assert.equal(response.headers()['content-type'],'image/png');
                assert.match(response.headers()['cache-control'],/no-store/);
                assert.match(response.headers()['content-disposition'],/^inline/);
                assert.deepEqual((await response.body()).subarray(0,8),Buffer.from([137,80,78,71,13,10,26,10]));
            };
            const world = boards.locator('[data-board-world]');
            await kind.selectOption('image');
            await editor.locator('[name="file_query"]').fill('Личное изображение');
            const searchResponse = page.waitForResponse(resp=>new URL(resp.url()).pathname.endsWith('/api/boards/file-targets/'));
            await editor.locator('[data-board-file-search]').click();
            const result = await searchResponse;
            assert.equal(result.status(),200,await result.text());
            await pick.selectOption({label:privateName});
            await save.click();
            await waitFeedback(page,'Объект сохранён.');
            const privateImage = world.locator('img').first();
            await privateImage.scrollIntoViewIfNeeded();
            await page.waitForFunction(()=>document.querySelector('[data-board-world] img')?.naturalWidth>0);
            privateHref = await privateImage.getAttribute('src');
            await assertRaster(page,privateHref);
            assert.equal((await guest.request.get(openFile(privateHref))).status(),404);
            await editor.locator('[name="existing"]').selectOption('');
            await kind.selectOption('image');
            await ref.fill('https://unrelated.invalid/files/spaces/global/download/1/');
            await save.click();
            assert.match(await editor.locator('[data-board-object-hint]').textContent(),/Выберите файл/);
            sharedHref = base + '/files/spaces/global/download/' + process.env.E2E_BOARDS_SHARED_IMAGE + '/';
            await ref.fill(sharedHref);
            await save.click();
            await waitFeedback(page,'Объект сохранён.');
            await assertRaster(page,sharedHref+'?preview=1');
            assert.match((await page.request.get(sharedHref)).headers()['content-disposition'],/^attachment/);
            textHref = base + '/files/spaces/global/download/' + process.env.E2E_BOARDS_SHARED_TEXT + '/';
            await editor.locator('[name="existing"]').selectOption('');
            await kind.selectOption('image');
            await ref.fill(textHref);
            await save.click();
            await waitFeedback(page,'Для вставки изображения нужен поддерживаемый растровый файл до 20 МБ');
            assert.equal((await page.request.get(textHref+'?preview=1')).status(),404);
            await kind.selectOption('file');
            await save.click();
            await waitFeedback(page,'Объект сохранён.');
            await editor.locator('[name="existing"]').selectOption('');
            await kind.selectOption('link');
            await ref.fill(textHref);
            await save.click();
            await waitFeedback(page,'Объект сохранён.');
            assert.equal(await world.locator('.board-file-card__link').count(),4);
        }
        if (testDiscussions || testHistory || testRoles) {
            await boardPanel(boards,'tools');
            const form = boards.locator('[data-board-object-form]');
            await form.locator('[name="kind"]').selectOption('area');
            await form.locator('[name="region_name"]').fill('Область ревью');
            await form.locator('[data-board-object-save]').click();
            await waitFeedback(page,'Объект сохранён.');
            assert.equal((await guest.request.get(url+'/discussions/')).status(),404);
        }
        if (testResources) {
            await boardPanel(boards,'tools');
            const form = boards.locator('[data-board-object-form]');
            for (const [source, query] of [['note','Заметка карточки'],['task','Задача карточки'],
                ['file','Личное изображение'],['event','Событие карточки']]) {
                await form.locator('[name="existing"]').selectOption('');
                await form.locator('[name="kind"]').selectOption('resource');
                await form.locator('[name="resource_kind"]').selectOption(source);
                await form.locator('[name="resource_query"]').fill(query);
                const pending = page.waitForResponse(response=>new URL(response.url()).pathname.endsWith('/api/boards/resource-targets/'));
                await form.locator('[data-board-resource-search]').click();
                const response = await pending;
                assert.equal(response.status(),200,await response.text());
                const {items} = await response.json();
                assert.equal(items.length,1,source);
                assert.match(items[0].title,new RegExp(query));
                await form.locator('[name="resource_choice"]').selectOption(items[0].uid);
                const world = boards.locator('[data-board-world]');
                await form.locator('[data-board-object-save]').click();
                await waitFeedback(page,'Объект сохранён.');
                await world.locator('.board-file-card__link').filter({hasText:query}).waitFor();
            }
        }
        if (testExport) {
            await boardPanel(boards,'tools');
            const form = boards.locator('[data-board-object-form]');
            await form.locator('[name="existing"]').selectOption('');
            await form.locator('[name="kind"]').selectOption('frame');
            await form.locator('[name="region_name"]').fill('Фрейм экспорта');
            await form.locator('[data-board-object-save]').click();
            await waitFeedback(page,'Объект сохранён.');
            await form.locator('[name="existing"]').selectOption('');
            await form.locator('[name="kind"]').selectOption('sticky');
            await form.locator('[name="label"]').fill('Схема <версия 1>');
            await form.locator('[data-board-object-save]').click();
            await waitFeedback(page,'Объект сохранён.');
        }
        await boardPanel(boards,'settings');
        const invite = boards.locator('[data-board-invite]');
        await invite.locator('[name="subject"]').fill(accountId);
        await invite.locator('[name="role"]').selectOption(testRoles ? 'viewer' : testDiscussions ? 'commenter' : 'editor');
        await invite.getByRole('button',{name:'Пригласить'}).click();
        await waitFeedback(page,'Приглашение создано.');
        await boardLibrary(guestBoards);
        await guestBoards.getByRole('button',{name:'Найти',exact:true}).click();
        await guestBoards.getByRole('button',{name:'Принять приглашение',exact:true}).click();
        await waitFeedback(guest,'Приглашение принято.');
        if (testResources) {
            const response = await guest.request.get(url);
            assert.equal(response.status(),200);
            assert.match(response.headers()['cache-control'],/no-store/);
            const projection = await response.json();
            assert.equal(projection.objects.length,4);
            assert.ok(projection.objects.every(o=>o.type==='resource' && !o.resource_uid && !o.resource_kind && !o.resource));
            const graphic = await (await guest.request.get(url+'/export/?format=svg')).json();
            assert.ok(graphic.objects.every(o=>o.type==='resource' && !o.resource_uid && !o.resource_kind && !o.resource));
            assert.equal(await guestBoards.locator('[data-board-world] .board-file-card').filter({hasText:'Ресурс недоступен'}).count(),4);
            assert.equal(await guestBoards.locator('[data-board-world] .board-file-card__link').count(),0);
            const target = boards.locator('[data-board-world] .board-file-card__link').filter({hasText:'Событие карточки'});
            const href = await target.getAttribute('href');
            assert.ok(href.startsWith(new URL(base).pathname+'/calendar/?event='),href);
            // Use keyboard activation: all four freshly created objects can overlap.
            await target.focus();
            await target.press('Enter');
            await page.waitForURL(u=>u.pathname.endsWith('/calendar/') && u.searchParams.has('event'));
            const eventEditor = page.locator('[data-calendar-editor]');
            await eventEditor.waitFor();
            await page.waitForFunction(()=>document.querySelector('[data-calendar-editor] [data-field="title"]').value==='Событие карточки');
            assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
            await eventEditor.getByRole('button',{name:'Закрыть',exact:true}).click();
            await eventEditor.waitFor({state:'hidden'});
            await page.setViewportSize({width:1280,height:800});
            await visit('boards');
            await boards.locator('[data-board-filter] fieldset:enabled').waitFor();
            await boardLibrary(boards);
            await boards.locator('[data-board-list] button[data-uid="'+uid+'"]').click();
            await boardPanel(boards,'settings');
            await boards.getByRole('button',{name:'Отозвать доступ'}).click();
            await waitFeedback(page,'Доступ отозван.');
            assert.equal((await guest.request.get(url)).status(),404);
            assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            assert.deepEqual(errors,[]);
            console.log('Visual Boards resource cards: four real source modules, private guest projection, AJAX navigation and board revoke.');
        }
        if (testFiles) {
            const response = await guest.request.get(url);
            const board = await response.json();
            assert.equal(response.status(),200);
            const attachments = board.objects.filter(o=>['image','file','link'].includes(o.type));
            assert.equal(attachments.length,4);
            assert.ok(!attachments[0].file_ref && !attachments[0].file,'Имя, адрес или ссылка личного файла раскрыты участнику');
            assert.ok(attachments[1].file.preview_href.endsWith('?preview=1'));
            assert.equal(await guestBoards.locator('[data-board-world] img').count(),1);
            const shared = await guest.request.get(sharedHref+'?preview=1');
            assert.equal(shared.status(),200);
            assert.match(shared.headers()['cache-control'],/no-store/);
            assert.equal((await guest.request.get(textHref)).status(),200);
        }
        if (testCollab) {
            await boardPanel(boards,'tools');
            const ownerForm = boards.locator('[data-board-object-form]');
            await boardPanel(guestBoards,'tools');
            const guestForm = guestBoards.locator('[data-board-object-form]');
            const guestWorld = guestBoards.locator('[data-board-world]');
            const ownerWorld = boards.locator('[data-board-world]');
            const label = text => guestWorld.getByText(text,{exact:true});
            const read = async () => (await page.request.get(url)).json();
            const before = await read();
            await page.locator('[data-board-title]').click();
            await page.waitForFunction(version=>document.querySelector('[data-board-state]').textContent.includes('версия '+version+' ·'),before.version);
            await ownerForm.locator('[name="label"]').fill('Общий стикер');
            await ownerForm.locator('[data-board-object-save]').click();
            await waitFeedback(page,'Объект сохранён.');
            await label('Общий стикер').waitFor();
            const visible = await read();
            assert.equal(visible.version,before.version+1,'Присутствие не должно менять версию');
            const object = visible.objects[0].uid;
            await guestForm.locator('[name="existing"]').selectOption(object);
            await closeBoardPanel(guestBoards,'tools');
            const guestCanvas=guestBoards.locator('[data-board-surface]');
            const hoverPoint=await guestCanvas.evaluate(el=>{
                const r=el.getBoundingClientRect();
                for (const [x,y] of [[140,85],[r.width/2,r.height/2],[r.width*.7,r.height*.65]]) {
                    if (el.contains(document.elementFromPoint(r.left+x,r.top+y))) return {x,y};
                }
                return null;
            });
            assert.ok(hoverPoint,'Живой указатель должен попадать в холст, а не в инструменты');
            await guestCanvas.hover({position:hoverPoint});
            await boards.locator('[data-board-presence]').getByText('На доске сейчас: ID ' + accountId,{exact:true}).waitFor();
            await boards.locator('[data-board-peer-id="'+accountId+'"]').waitFor({state:'attached'});
            await ownerWorld.locator('[data-board-object-uid="'+object+'"][data-board-peer-selected]').waitFor({state:'attached'});
            await boardPanel(guestBoards,'tools');
            assert.equal(await guestForm.locator('[name="existing"]').inputValue(),object,'Закрытие инструментов не сбрасывает выбранный объект');
            // Keep the editor's stale command in flight while another real user commits a new revision.
            let started, permit;
            const held = new Promise(resolve => {started=resolve;});
            const gate = new Promise(resolve => {permit=resolve;});
            const isCommand = candidate => candidate.pathname.replace(/\/$/,'')===new URL(url).pathname.replace(/\/$/,'');
            await guest.route(isCommand, async route=>{
                if (route.request().method()!=='POST') return route.continue();
                started();
                await gate;
                return route.continue();
            });
            await guestForm.locator('[name="label"]').fill('Частный несохранённый вариант');
            await held;
            try {
                await ownerForm.locator('[name="label"]').fill('Подтверждённое изменение');
                await ownerWorld.getByText('Подтверждённое изменение',{exact:true}).waitFor();
                assert.equal((await read()).version,visible.version+1);
            } finally { permit(); }
            await guestBoards.locator('[data-board-conflict]').waitFor();
            assert.equal(await guestBoards.locator('[data-board-conflict-copy]').inputValue(),'Частный несохранённый вариант');
            await label('Подтверждённое изменение').waitFor();
            assert.equal((await read()).version,visible.version+1,'Конфликт не должен записать вторую ревизию');
            await guest.unroute(isCommand);
            await guestBoards.locator('[data-board-conflict-dismiss]').click();
            await guestBoards.locator('[data-board-conflict]').waitFor({state:'hidden'});
            await guestForm.locator('[name="label"]').fill('Решённый вручную вариант');
            await waitFeedback(guest,'Объект сохранён.');
            // Focus outside the editor so the next authoritative projection can be used.
            await page.locator('[data-board-title]').click();
            await ownerWorld.getByText('Решённый вручную вариант',{exact:true}).waitFor();
        }
        if (testResources) {
            // Completed above using real source modules and two accounts.
        } else if (testExport) {
            await boardPanel(boards,'settings');
            const section = boards.locator('[data-board-export]');
            const exportForm = section.locator('form');
            const exportFile = async (format,frame='') => {
                await exportForm.locator('[name="format"]').selectOption(format);
                if (format!=='backup') await exportForm.locator('[name="frame"]').selectOption(frame);
                const pending = page.waitForEvent('download',{timeout:15000});
                await exportForm.getByRole('button',{name:'Скачать'}).click();
                const file = await pending;
                await waitFeedback(page,'Файл экспорта подготовлен.');
                return readFile(await file.path());
            };
            await section.locator('summary').click();
            const drawing = await (await page.request.get(url)).json();
            const frame = drawing.objects.find(o=>o.type==='frame');
            const svg = (await exportFile('svg')).toString();
            assert.match(svg,/Схема &lt;версия 1&gt;/);
            assert.ok(!/<foreignObject|<script|https?:\/\/(?!www\.w3\.org)/.test(svg),'В SVG осталась активная разметка или внешняя ссылка');
            const frameSvg = (await exportFile('svg',frame.uid)).toString();
            assert.match(frameSvg,/clip-path="url\(#notes-export-frame\)"/);
            assert.notEqual(svg.match(/viewBox="([^"]+)/)[1],frameSvg.match(/viewBox="([^"]+)/)[1]);
            if (testFiles) {
                assert.match(svg,/href="data:image\/png;base64,/,'Доступное растровое превью не встроено');
                const guestProjection = await (await guest.request.get(url+'/export/?format=svg')).json();
                assert.ok(!JSON.stringify(guestProjection).includes('Личное изображение'),'Имя личного файла раскрыто экспортом');
                assert.equal(guestProjection.objects.filter(o=>o.file?.preview_href).length,1);
            }
            const png = await exportFile('png',frame.uid);
            assert.deepEqual(png.subarray(0,8),Buffer.from([137,80,78,71,13,10,26,10]));
            assert.ok(png.readUInt32BE(16)>0 && png.readUInt32BE(20)>0 && png.length>100);
            const pdf = await exportFile('pdf');
            assert.ok(pdf.subarray(0,8).equals(Buffer.from('%PDF-1.4')));
            const start = Number(pdf.toString('latin1').match(/startxref\n(\d+)/)?.[1]);
            assert.equal(pdf.toString('ascii',start,start+4),'xref');
            assert.match(pdf.toString('latin1'),/\/Subtype \/Image/);
            const backup = await exportFile('backup');
            const archived = JSON.parse(backup.toString());
            assert.equal(archived.format,'notes.visual-board');
            assert.equal(archived.objects.length,drawing.objects.length);
            assert.equal((await guest.request.get(url+'/export/?format=backup')).status(),403);
            await boardLibrary(boards);
            const form = boards.locator('[data-board-import]');
            await form.locator('xpath=..').locator('summary').click();
            await form.locator('input[type="file"]').setInputFiles({name:'notes-board.json',mimeType:'application/json',buffer:backup});
            await form.getByRole('button',{name:'Проверить копию'}).click();
            await waitFeedback(page,'Копия проверена. Исходная доска не изменится.');
            await form.getByRole('button',{name:'Создать личную доску из копии'}).click();
            await waitFeedback(page,'Личная доска создана из копии.');
            const ids = await boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true})
                .evaluateAll(rows=>rows.map(row=>row.dataset.uid));
            assert.equal(ids.length,2);
            const copyUrl = base + '/api/boards/' + ids.find(id=>id!==uid);
            const restored = await (await page.request.get(copyUrl)).json();
            assert.deepEqual(restored.objects,drawing.objects);
            assert.equal((await guest.request.get(copyUrl+'/export/?format=svg')).status(),404);
            await boardLibrary(boards);
            await boards.locator('[data-board-list] button[data-uid="'+uid+'"]').click();
            await boardPanel(boards,'settings');
            await boards.getByRole('button',{name:'Отозвать доступ'}).click();
            await waitFeedback(page,'Доступ отозван.');
            assert.equal((await guest.request.get(url+'/export/?format=svg')).status(),404);
            assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
            assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            assert.deepEqual(errors,[]);
            console.log('Visual Boards export: real PNG/SVG/PDF downloads, frame, validated backup/import and revoke; ' + boardEngine + ' '+browser.version());
        } else if (testRoles) {
            await boardPanel(guestBoards,'settings');
            const panel = guestBoards.locator('[data-board-discussions]');
            const creation = panel.locator('[data-board-thread-create]');
            const source = (await (await page.request.get(url)).json()).objects[0].uid;
            await boardPanel(boards,'settings');
            const management = boards.locator('[data-board-access]');
            const revision = async () => (await (await page.request.get(url)).json()).version;
            const waitOwnerRevision = async () => page.waitForFunction(v =>
                document.querySelector('[data-board-state]').textContent.includes('версия '+v+' ·'),await revision());
            const verifyGuest = async (label,canRename,canDiscuss) => {
                await guest.waitForFunction(role => document.querySelector('[data-board-state]').textContent.endsWith(' · '+role),label);
                await boardPanel(guestBoards,'settings');
                assert.equal(await guestBoards.locator('[data-board-access]').isVisible(),false);
                assert.equal(await guestBoards.getByRole('button',{name:'Архивировать'}).count(),0);
                assert.equal(await guestBoards.locator('[data-board-rename]').isVisible(),canRename);
                if (await panel.evaluate(el=>!el.open)) await panel.locator('summary').click();
                assert.equal(await creation.isVisible(),canDiscuss);
            };
            const revoke = async () => {
                await waitOwnerRevision();
                await management.getByRole('button',{name:'Отозвать доступ',exact:true}).click();
                await waitFeedback(page,'Доступ отозван.');
                await guestBoards.locator('[data-board-detail]').waitFor({state:'hidden'});
                assert.equal((await guest.request.get(url)).status(),404);
            };
            const assign = async role => {
                await invite.locator('[name="subject"]').fill(accountId);
                await invite.locator('[name="role"]').selectOption(role);
                await invite.getByRole('button',{name:'Пригласить'}).click();
                await waitFeedback(page,'Приглашение создано.');
                await boardLibrary(guestBoards);
                await guestBoards.getByRole('button',{name:'Найти',exact:true}).click();
                await guestBoards.locator('[data-board-filter] fieldset:enabled').waitFor();
                await guestBoards.getByRole('button',{name:'Принять приглашение',exact:true}).click();
                await waitFeedback(guest,'Приглашение принято.');
            };
            assert.equal(await management.isVisible(),true);
            assert.equal(await boards.getByRole('button',{name:'Архивировать'}).count(),1);
            await verifyGuest('Просмотр',false,false);
            const beforeCamera = await revision();
            for (const board of [boards, guestBoards]) {
                // Действия с камерой проверяем на открытой рабочей области,
                // без намеренного попадания в перекрывающие её панели.
                for (const name of ['tools','settings']) {
                    const open=board.locator('[data-board-'+name+'][open]');
                    if (await open.count()) await open.locator(':scope > summary').click();
                }
                const canvas = board.locator('[data-board-surface]');
                const menu = board.locator('[data-board-camera-menu]');
                const zoom = board.locator('[data-board-zoom-level]');
                const renderedZoom = () => zoom.evaluate(el => new Promise(resolve => requestAnimationFrame(() => resolve(el.value))));
                for (const action of ['zoom-in','zoom-out','fit']) {
                    await board.locator('[data-board-fit]').click();
                    await board.locator('[data-board-'+action+']').click();
                    const expected = await renderedZoom();
                    await board.locator('[data-board-fit]').click();
                    await renderedZoom();
                    const point=await canvas.evaluate(el=>{
                        const r=el.getBoundingClientRect();
                        for (const [x,y] of [[4,4],[r.width/2,r.height/2],[r.width*.25,r.height*.65],[r.width*.75,r.height*.65]]) {
                            const hit=document.elementFromPoint(r.left+x,r.top+y);
                            if (el.contains(hit) && !hit.closest('a')) return {x,y};
                        }
                        return null;
                    });
                    assert.ok(point,'Не найден доступный участок холста для контекстного меню');
                    // Диагностика только DOM-событий синтетического теста, без содержимого доски.
                    await canvas.evaluate(el=>{
                        const menu=document.querySelector('[data-board-camera-menu]');
                        window.boardsMenuTrace=[];
                        for (const type of ['pointerdown','pointerup','contextmenu']) {
                            el.addEventListener(type,event=>window.boardsMenuTrace.push({
                                type,button:event.button,buttons:event.buttons,target:event.target.tagName
                            }),{once:true,capture:true});
                        }
                        menu.addEventListener('beforetoggle',event=>window.boardsMenuTrace.push({
                            type:'beforetoggle',state:event.newState
                        }),{once:true});
                        menu.addEventListener('toggle',event=>window.boardsMenuTrace.push({
                            type:'toggle',state:event.newState
                        }),{once:true});
                    });
                    await canvas.click({button:'right',position:point});
                    try { await menu.waitFor({timeout:5000}); }
                    catch (error) {
                        console.log('BOARDS_CAMERA_MENU_TRACE '+JSON.stringify(await canvas.evaluate(el=>({
                            trace:window.boardsMenuTrace,open:document.querySelector('[data-board-camera-menu]').matches(':popover-open'),
                            surface:el.getBoundingClientRect().toJSON()
                        }))));
                        throw error;
                    }
                    await menu.locator('[data-camera-action="'+action+'"]').click();
                    assert.equal(await renderedZoom(),expected);
                    assert.equal(await canvas.evaluate(el=>el===document.activeElement),true);
                }
                await canvas.press('Shift+F10');
                await menu.waitFor();
                await menu.locator('button').first().press('Escape');
                await menu.waitFor({state:'hidden'});
                assert.equal(await canvas.evaluate(el=>el===document.activeElement),true);
                await canvas.evaluate(el=>{
                    const rect=el.getBoundingClientRect();
                    el.dispatchEvent(new MouseEvent('contextmenu',{bubbles:true,cancelable:true,
                        clientX:Math.min(rect.right,innerWidth)-1,clientY:Math.min(rect.bottom,innerHeight)-1}));
                });
                assert.ok(await menu.evaluate(el=>{
                    const r=el.getBoundingClientRect();
                    return r.width>0 && r.left>=0 && r.top>=0 && r.right<=innerWidth && r.bottom<=innerHeight;
                }));
                await menu.locator('button').first().press('Escape');
            }
            assert.equal(await revision(),beforeCamera);
            await boardPanel(boards,'settings');
            await boardPanel(guestBoards,'settings');
            await verifyGuest('Просмотр',false,false);
            await revoke();
            await assign('commenter');
            await verifyGuest('Комментарии',false,true);
            await creation.locator('[name="anchor"]').selectOption(source);
            await creation.locator('[name="body"]').fill('Комментарий доступен этой роли');
            await creation.getByRole('button',{name:'Начать обсуждение'}).click();
            await waitFeedback(guest,'Обсуждение создано.');
            await revoke();
            await assign('editor');
            await verifyGuest('Редактирование',true,true);
            await boardPanel(guestBoards,'settings');
            await guestBoards.locator('[data-board-edit] [name="title"]').fill(title+' обновлена');
            await guestBoards.getByRole('button',{name:'Переименовать'}).click();
            await waitFeedback(guest,'Название сохранено.');
            assert.equal((await (await page.request.get(url)).json()).title,title+' обновлена');
            const deepLink = base + '/boards/?board=' + uid;
            await guest.evaluate(href=>window.wspace.navigation.visit(href),deepLink);
            await guest.waitForURL(u=>u.searchParams.get('board')===uid);
            await guest.waitForFunction(title=>document.querySelector('[data-board-title]')?.textContent===title,title+' обновлена');
            assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
            assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            assert.deepEqual(errors,[]);
            console.log('Visual Boards roles: management vs viewer, commenter, editor with revoke/reinvite; ' + boardEngine + ' '+browser.version());
        } else if (testHistory) {
            await boardPanel(boards,'settings');
            const ownerPanel = boards.locator('[data-board-versions]');
            await boardPanel(guestBoards,'settings');
            const editorPanel = guestBoards.locator('[data-board-versions]');
            const readRevision = async () => (await (await page.request.get(url)).json()).version;
            const waitRevision = (session,v) => session.waitForFunction(version =>
                document.querySelector('[data-board-state]').textContent.includes('версия '+version+' ·'),v);
            await waitRevision(page,await readRevision());
            const summary = ownerPanel.locator('summary');
            const status = ownerPanel.locator('[data-board-versions-status]');
            const historyUrl = url + '/history/';
            let attempted = 0, release;
            const onFirst = page.waitForRequest(historyUrl);
            const held = new Promise(resolve => { release = resolve; });
            const handle = async route => {
                if (++attempted !== 1) return route.continue();
                await held;
                return route.abort('failed');
            };
            await page.route(historyUrl,handle);
            try {
                await summary.press('Enter');
                await onFirst;
                const start = await status.innerText();
                assert.equal(start,'Загрузка истории…');
            } finally { release(); }
            await page.waitForFunction(() => {
                const text=document.querySelector('[data-board-versions-status]').textContent;
                return text && text !== 'Загрузка истории…';
            });
            console.log('History first failure:',await status.innerText());
            assert.equal(await status.innerText(),'Нет связи. Повторите загрузку истории.');
            assert.equal(attempted,1);
            const retry=ownerPanel.getByRole('button',{name:'Повторить загрузку истории'});
            assert.equal(await retry.isVisible(),true);
            await retry.press('Enter');
            await ownerPanel.getByText('Создание доски',{exact:false}).waitFor();
            assert.equal(attempted,2);
            assert.equal(await page.evaluate(()=>document.activeElement?.tagName),'SUMMARY');
            await page.unroute(historyUrl,handle);
            console.log('Boards history first failure and keyboard retry confirmed');
            const saving = page.waitForResponse(resp => resp.request().method()==='POST'
                && resp.request().postDataJSON()?.action==='checkpoint_create');
            await ownerPanel.getByRole('button',{name:'Сохранить точку восстановления'}).click();
            const savedPoint = await saving;
            assert.equal(savedPoint.status(),200,await savedPoint.text());
            await waitFeedback(page,'Точка восстановления сохранена.');
            await ownerPanel.getByRole('button',{name:'Открыть личную копию'}).waitFor();
            const access = await page.request.get(url+'/history/');
            assert.equal(access.status(),200);
            assert.match(access.headers()['cache-control'],/no-store/);
            const saved = await access.json();
            assert.ok(saved.checkpoints[0].version > 1);
            assert.deepEqual(Object.keys(saved.checkpoints[0]).sort(),['author_id','created_at','version']);
            await editorPanel.locator('summary').click();
            await editorPanel.getByText('Создание доски',{exact:false}).waitFor();
            assert.equal(await editorPanel.locator('[data-board-checkpoints]').isVisible(),false);
            await waitRevision(guest,await readRevision());
            await boardPanel(guestBoards,'tools');
            const guestEditor = guestBoards.locator('[data-board-object-form]');
            const source = (await (await page.request.get(url)).json()).objects[0];
            await guestEditor.locator('[name="existing"]').selectOption(source.uid);
            await guestEditor.locator('[name="region_name"]').fill('Более свежая область редактора');
            await guestEditor.locator('[data-board-object-save]').click();
            await waitFeedback(guest,'Объект сохранён.');
            await waitRevision(page,await readRevision());
            await ownerPanel.getByText(new RegExp('ID '+accountId+' · .*Сохранение объекта')).waitFor();
            const copyButton=ownerPanel.getByRole('button',{name:'Открыть личную копию'});
            const sent=[];
            const predicate=u=>u.pathname.startsWith(new URL(url).pathname+'/') || u.pathname===new URL(url).pathname;
            let lostStatus;
            const loseCopyAck=async route=>{
                const payload=route.request().method()==='POST' ? route.request().postDataJSON() : null;
                if(payload?.action!=='checkpoint_copy') return route.continue();
                sent.push(payload);
                if(sent.length!==1) return route.continue();
                const response=await route.fetch({maxRetries:0,maxRedirects:0});
                lostStatus=response.status();
                await route.abort('failed');
            };
            await page.route(predicate,loseCopyAck);
            await copyButton.press('Enter');
            await waitFeedback(page,'Нет связи. Повторите действие.');
            assert.equal(lostStatus,200,'Копия должна быть записана до потери ответа');
            assert.equal(sent.length,1);
            const first=(await page.request.get(base+'/api/boards/'+sent[0].copy_uid));
            assert.equal(first.status(),200);
            assert.deepEqual((await first.json()).objects,[source]);
            const versionAfterLostReply=await readRevision();
            assert.ok(versionAfterLostReply>sent[0].expected_version);
            await waitRevision(page,versionAfterLostReply);
            await editorPanel.getByText('Восстановление в личную копию',{exact:false}).waitFor();
            await copyButton.press('Enter');
            await waitFeedback(page,'Личная копия открыта. Оригинал не изменён.');
            assert.equal(sent.length,2);
            assert.deepEqual(sent[1],sent[0],'Ручной повтор должен сохранить идентификаторы команды и копии');
            await page.unroute(predicate,loseCopyAck);
            console.log('Checkpoint copy: response lost after commit, explicit keyboard retry used identical payload');
            const matching = boards.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true});
            const ids = await matching.evaluateAll(buttons=>buttons.map(node=>node.dataset.uid));
            assert.equal(ids.length,2);
            const copyUrl = base + '/api/boards/' + ids.find(id=>id!==uid);
            const copy = await (await page.request.get(copyUrl)).json();
            assert.deepEqual(copy.objects,[source],'Точка не восстановила выбранную версию');
            const original = await (await page.request.get(url)).json();
            assert.equal(original.objects[0].text,'Более свежая область редактора','Восстановление затёрло правку другого человека');
            assert.equal((await guest.request.get(copyUrl)).status(),404);
            await boardLibrary(boards);
            await boards.locator('[data-board-list] button[data-uid="'+uid+'"]').click();
            await boardPanel(boards,'settings');
            await boards.getByRole('button',{name:'Отозвать доступ'}).click();
            await waitFeedback(page,'Доступ отозван.');
            await guestBoards.locator('[data-board-detail]').waitFor({state:'hidden'});
            assert.equal((await guest.request.get(url+'/history/')).status(),404);
            assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);
            assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
            assert.deepEqual(errors,[]);
            console.log('Visual Boards history: owner/editor, attributed metadata, checkpoint and private copy without overwriting; ' + boardEngine + ' '+browser.version());
        } else if (testDiscussions) {
            await boardPanel(guestBoards,'settings');
            const opened = guestBoards.locator('[data-board-discussions]');
            const summary = opened.locator('summary');
            const loadUrl = target => target.pathname.replace(/\/$/,'')===new URL(url).pathname+'/discussions'
                && !target.searchParams.has('thread');
            let reads = 0;
            let releaseRead;
            const retryGate = new Promise(resolve=>{ releaseRead = resolve; });
            const intercept = async route=>{
                if (route.request().method()!=='GET') return route.continue();
                if (++reads===1) return route.abort('failed');
                await retryGate;
                return route.continue();
            };
            await guest.route(loadUrl,intercept);
            try {
                await summary.press('Enter');
                await opened.getByText('Нет связи. Повторите загрузку обсуждений.',{exact:true}).waitFor({timeout:5000});
                const retry = opened.getByRole('button',{name:'Повторить загрузку обсуждений'});
                assert.equal(reads,1);
                await retry.press('Enter');
                await opened.getByText('Загрузка обсуждений…',{exact:true}).waitFor();
                assert.equal(await retry.getAttribute('aria-disabled'),'true');
                await retry.press('Enter');
                releaseRead();
                await opened.getByText('Обсуждений пока нет.',{exact:true}).waitFor();
                assert.equal(await retry.isVisible(),false);
                assert.equal(await summary.evaluate(node=>document.activeElement===node),true);
                assert.equal(reads,2);
                assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            } finally {
                releaseRead();
                await guest.unroute(loadUrl,intercept);
            }
            console.log('Boards discussions: first read interrupted, one explicit retry, empty state and keyboard focus restored');
            const creation = opened.locator('[data-board-thread-create]');
            const objects = (await (await page.request.get(url)).json()).objects;
            assert.equal(objects[0].type,'area');
            await creation.locator('[name="anchor"]').selectOption(objects[0].uid);
            const literal = 'Согласовать <img src=x> как текст';
            await creation.locator('[name="body"]').fill(literal);
            await creation.getByRole('button',{name:'Начать обсуждение'}).click();
            await waitFeedback(guest,'Обсуждение создано.');
            const panel = opened.locator('[data-board-thread-detail]');
            assert.equal(await panel.locator('[data-board-thread-body]').textContent(),literal);
            assert.equal(await panel.locator('img').count(),0,'Комментарий не должен разбираться как разметка');
            const inbox = await (await page.request.get(base+'/api/notifications/?category=boards.discussions')).json();
            assert.equal(inbox.items.length,1);
            const info = inbox.items[0];
            assert.equal(info.delivery.state,'none');
            assert.ok(!info.body.includes(literal));
            assert.match(info.target_path,/\/boards\/\?board=[a-f0-9]{32}&thread=[a-f0-9]{32}$/);
            await page.getByRole('button',{name:'Центр уведомлений',exact:true}).click();
            const item = page.locator('[data-notification-list] article').filter({hasText:'Новое обсуждение на доске'});
            await item.getByRole('button',{name:'Открыть связанный объект'}).click();
            await boardPanel(boards,'settings');
            const ownerPanel = boards.locator('[data-board-thread-detail]');
            await ownerPanel.getByText(literal,{exact:true}).waitFor();
            assert.match(await ownerPanel.locator('[data-board-thread-anchor]').textContent(),/Область ревью/);
            const answer = ownerPanel.locator('[data-board-thread-reply]');
            const sent = [];
            const isBoardWrite = candidate => candidate.pathname.replace(/\/$/,'')===new URL(url).pathname.replace(/\/$/,'');
            await page.route(isBoardWrite, async route=>{
                if (route.request().method()!=='POST' || route.request().postDataJSON().action!=='thread_reply') return route.continue();
                sent.push(route.request().postDataJSON().command_id);
                const stored = await route.fetch();
                assert.equal(stored.status(),200);
                if (sent.length===1) await route.abort('failed');
                else await route.fulfill({response:stored});
            });
            await answer.locator('[name="body"]').fill('Проверено владельцем.');
            await answer.getByRole('button',{name:'Отправить ответ'}).click();
            await ownerPanel.locator('..').getByText(/Нет связи\. Текст сохранён/).waitFor();
            await panel.getByText('Проверено владельцем.',{exact:true}).waitFor();
            const updated = (await (await page.request.get(url)).json()).version;
            await page.locator('[data-board-title]').click();
            await page.waitForFunction(version=>document.querySelector('[data-board-state]').textContent.includes('версия '+version+' ·'),updated);
            await answer.getByRole('button',{name:'Отправить ответ'}).click();
            await waitFeedback(page,'Ответ отправлен.');
            await page.unroute(isBoardWrite);
            assert.equal(sent.length,2);
            assert.equal(sent[0],sent[1],'Потеря подтверждения не должна создавать новый ответ');
            assert.equal((await (await page.request.get(url)).json()).version,updated);
            const prefs = await (await page.request.get(base+'/api/notifications/preferences/')).json();
            assert.ok(prefs.subscriptions.find(s=>s.category==='boards.discussions')?.in_app_only);
            assert.equal(await panel.getByText('Проверено владельцем.',{exact:true}).count(),1);
            await ownerPanel.getByRole('button',{name:'Закрыть обсуждение',exact:true}).click();
            await waitFeedback(page,'Обсуждение закрыто.');
            await panel.getByText('Обсуждение закрыто',{exact:true}).waitFor();
            assert.equal(await panel.locator('[data-board-thread-reply]').isVisible(),false);
            await ownerPanel.getByRole('button',{name:'Открыть обсуждение снова',exact:true}).click();
            await waitFeedback(page,'Обсуждение снова открыто.');
            await panel.locator('[data-board-thread-reply]').waitFor();
            await boardPanel(boards,'settings');
            await boards.getByRole('button',{name:'Отозвать доступ'}).click();
            await waitFeedback(page,'Доступ отозван.');
            await guestBoards.locator('[data-board-detail]').waitFor({state:'hidden'});
            assert.equal((await guest.request.get(url+'/discussions/')).status(),404);
            assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker,'Переход из уведомления перезагрузил документ');
            assert.equal(await guest.evaluate(()=>window.ajaxDocumentMarker),guestMarker);
            assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth));
            assert.deepEqual(errors,[]);
            console.log('Visual Boards discussions: two sessions, area, literal text, in-app link, replies, resolve/reopen and revoke; ' + boardEngine + ' '+browser.version());
        } else {
        assert.equal(await guestBoards.locator('[data-board-access]').isVisible(),false);
        assert.equal(await guestBoards.getByRole('button',{name:'Архивировать'}).count(),0);
        await boardPanel(guestBoards,'settings');
        await guestBoards.locator('[data-board-edit] [name="title"]').fill(title + ' обновлена');
        await guestBoards.getByRole('button',{name:'Переименовать'}).click();
        await waitFeedback(guest,'Название сохранено.');
        assert.equal((await page.request.get(url)).status(),200);
        await boardLibrary(boards);
        await button.click();
        await boardPanel(boards,'settings');
        await boards.getByRole('button',{name:'Отозвать доступ'}).click();
        await waitFeedback(page,'Доступ отозван.');
        assert.equal((await guest.request.get(url)).status(),404,'Старая живая сессия сохранила доступ');
        if (testCollab) {
            await guestBoards.locator('[data-board-detail]').waitFor({state:'hidden'});
            await boards.locator('[data-board-peer-id="'+accountId+'"]').waitFor({state:'detached'});
            assert.equal(await guestBoards.locator('[data-board-conflict-copy]').inputValue(),'');
        }
        assert.equal((await guest.request.get(base + '/api/boards/')).status(),200);
        assert.equal(await page.evaluate(() => window.ajaxDocumentMarker),marker);
        assert.equal(await guest.evaluate(() => window.ajaxDocumentMarker),guestMarker);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
        assert.deepEqual(errors,[]);
        console.log((testCollab ? 'Visual Boards collaboration: two sessions, presence, cursor, selection, stale command and revocation; ' + boardEngine + ' '
            : 'Visual Boards access: two sessions, CSRF, invitation, editor and immediate revocation; ' + boardEngine + ' ') + browser.version());
        }
    } else if (process.env.E2E_WORKSPACE_VISUAL_BOARDS === '1') {
        await visit('boards');
        const title = 'Связанная доска <тест> & ' + stamp;
        const editor = page.locator('[data-visual-boards]');
        await editor.locator('[data-board-create] [name="title"]').fill(title);
        await editor.locator('[data-board-create] [name="title"]').press('Enter');
        const source = editor.locator('[data-board-list]').getByRole('button',{name:title,exact:true,includeHidden:true});
        await source.waitFor({state:'attached'});
        const boardUid = await source.getAttribute('data-uid');
        const boardApi = base+'/api/boards/'+boardUid;
        const focus = base+'/boards/?board='+boardUid;
        const cookieCsrf = async view => view.locator('input[name="csrf_token"]').first().inputValue();
        const ownerCsrf = await cookieCsrf(editor);
        const command = () => 'workspace-board-'+stamp+'-'+Math.random().toString(16).slice(2);
        const json = async (browserPage,url,status,method='get',data=null,csrf=null) => {
            const response = await browserPage.request[method](url,{
                ...(data===null?{}:{data}),...(csrf?{headers:{'X-CSRF-Token':csrf}}:{}),
            });
            assert.equal(response.status(),status,await response.text());
            return response.json();
        };
        await visit('workspaces');
        const workspace = page.locator('[data-workspaces]');
        const form = workspace.locator('[data-workspace-link-form]');
        const link = workspace.locator('[data-workspace-link-items]').getByRole('link',{name:'Визуальная доска: '+title});
        const create = workspace.locator('[data-workspace-create]');
        const workspaceTitle = 'Пространство %_ <тест> & '+stamp;
        await create.locator('[name="name"]').fill(workspaceTitle);
        await create.getByRole('button',{name:'Создать'}).click();
        await form.waitFor();
        const workspaceUid = await workspace.locator('[data-workspace-uid]').textContent();
        const workspaceApi = base+'/api/workspaces/'+workspaceUid;
        const openInput = workspace.locator('[data-workspace-open] [name="uid"]');
        const openButton = workspace.locator('[data-workspace-open] button[type="submit"]');
        const sidebar = page.locator('.sidebar__menu [data-nav-key="boards"]');
        const showApi = url => url.pathname.replace(/\/$/, '') === new URL(workspaceApi).pathname;
        const busy = state => workspace.locator('xpath=self::*[@aria-busy="' + state + '"]').waitFor();
        for (const [width, moveFocus] of [[390, false], [1280, true]]) {
            await page.setViewportSize({width,height:844});
            let release;
            const gate = new Promise(resolve => { release = resolve; });
            await page.route(showApi, async route => {
                await gate;
                await route.fulfill({status:503, contentType:'application/json', body:'{}'});
            }, {times:1});
            assert.equal(await openInput.inputValue(), workspaceUid);
            await openButton.focus();
            await openButton.press('Enter');
            try {
                await busy('true');
                assert.equal(await openButton.isDisabled(), true);
                if (moveFocus) await sidebar.focus();
            } finally { release(); }
            await busy('false');
            assert.match(await workspace.locator('[data-workspace-feedback]').textContent(), /не подтвердил/);
            const expected = moveFocus ? sidebar : openButton;
            assert.equal(await expected.evaluate(el => el === document.activeElement), true,
                'Workspaces: submit lost focus or application stole manually moved focus');
            await openButton.focus();
            await openButton.press('Enter');
            await busy('false');
            await form.waitFor();
            assert.equal(await openButton.evaluate(el => el === document.activeElement), true);
            assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker);
        }
        await form.locator('[name="type"]').selectOption('visual_board');
        await form.locator('[name="target"]').fill(focus);
        await form.getByRole('button',{name:'Связать'}).click();
        await link.waitFor();
        assert.equal(await link.getAttribute('href'),new URL(focus).pathname+'?board='+boardUid);
        await link.click();
        await page.waitForFunction(title=>document.querySelector('[data-board-title]')?.textContent===title,title);
        assert.equal(await page.evaluate(()=>window.ajaxDocumentMarker),marker);

        const guestContext = await browser.newContext({viewport:{width:1280,height:800}});
        const guest = await guestContext.newPage();
        await guest.goto(base+'/auth/login/');
        await guest.locator('#login').fill(process.env.E2E_BOARDS_GUEST);
        await guest.locator('#password').fill(process.env.E2E_BOARDS_GUEST_PASSWORD);
        await Promise.all([guest.waitForURL(u=>!u.pathname.includes('/auth/login/')),guest.getByRole('button',{name:'Войти',exact:true}).click()]);
        await guest.locator('.sidebar__menu [data-nav-key="boards"]').click();
        const guestBoard = guest.locator('[data-visual-boards]');
        const guestCsrf = await cookieCsrf(guestBoard);
        const guestId = Number(await guestBoard.getAttribute('data-viewer-id'));
        const keyPage = await guest.context().newPage();
        await keyPage.goto(base+'/tasks/api-tokens/manage/');
        const keyForm = keyPage.locator('[data-token-create]');
        await keyPage.getByText('Список подключений обновлён',{exact:true}).waitFor();
        await keyForm.locator('[name="name"]').fill('Стенд: название визуальной доски');
        await keyForm.locator('[name="scope"]').selectOption('boards.metadata.read');
        const issued = keyPage.waitForResponse(resp => resp.request().method()==='POST'
            && new URL(resp.url()).pathname.replace(/\/$/,'').endsWith('/tasks/api-tokens'));
        await keyForm.locator('button[type="submit"]').click();
        const keyResponse = await issued;
        assert.equal(keyResponse.status(),201);
        const {created} = await keyResponse.json();
        assert.equal(created.scope,'boards.metadata.read');
        const boardExternal = base+'/api/v1/boards/'+boardUid;
        const auth = {headers:{Authorization:'Bearer '+created.token}};
        const read = async (status, url=boardExternal) => {
            const response = await fetch(url,auth);
            assert.equal(response.status,status);
            assert.match(response.headers.get('cache-control') || '',/no-store/);
            return response.json();
        };
        assert.equal((await guest.request.get(boardExternal)).status(),401,'Сессия не должна заменять ключ');
        assert.equal((await read(404)).error,'not_found');
        const links = async()=>json(guest,workspaceApi+'/links/',200);
        const membership = async role => {
            const {version} = await json(page,workspaceApi+'/',200);
            return json(page,workspaceApi+'/members/'+guestId+'/',200,'patch',
                {role,expected_version:version,command_id:command()},ownerCsrf);
        };
        const boardAction = async (action,subject,role) => {
            const {version} = await json(page,boardApi+'/',200);
            return json(page,boardApi+'/',200,'post',
                {action,subject,...(role?{role}:{}),expected_version:version,command_id:command()},ownerCsrf);
        };
        const grantBoard = async () => {
            const {version} = await boardAction('invite',guestId,'viewer');
            const {items} = await json(guest,base+'/api/boards/invitations/list/',200);
            const offer = items.find(row=>row.uid===boardUid);
            assert.ok(offer);
            await json(guest,boardApi+'/',200,'post',
                {action:'accept',invitation:offer.invite_uid,expected_version:version,command_id:command()},guestCsrf);
        };
        const searchSelector = '[data-workspace-search]';
        const guestMarker = await guest.evaluate(() => (window.ajaxDocumentMarker = crypto.randomUUID()));
        const searchForBoard = async (browserPage, visible) => {
            const menu = browserPage.locator(':is(.workspace-mobile-nav__more,.navbar__menu-button):visible');
            if (await menu.count() && (await menu.getAttribute('aria-expanded')) !== 'true') await menu.click();
            await browserPage.locator('.sidebar__menu [data-nav-key="search"]').click();
            const search = browserPage.locator(searchSelector);
            await search.waitFor();
            await search.getByRole('searchbox').fill(title);
            await search.locator('[name="module"]').selectOption('boards');
            await search.locator('[name="sort"]').selectOption('title');
            const pending = browserPage.waitForResponse(resp => new URL(resp.url()).searchParams.get('q') === title
                && resp.request().resourceType() === 'fetch');
            await search.getByRole('button',{name:'Найти'}).click();
            const response = await pending;
            assert.equal(response.status(),200);
            assert.match(response.headers()['cache-control'] || '',/no-store/);
            if (visible) {
                const found = search.locator('[data-search-result]').filter({hasText:title});
                await found.waitFor();
                assert.equal(await found.getAttribute('href'),new URL(focus).pathname+'?board='+boardUid);
                await found.click();
                await browserPage.waitForFunction(title=>document.querySelector('[data-board-title]')?.textContent===title,title);
            } else {
                await search.locator('[data-search-empty]').waitFor();
                assert.equal(await search.locator('[data-search-result]').count(),0);
            }
            assert.equal(await browserPage.evaluate(()=>window.ajaxDocumentMarker),browserPage===page?marker:guestMarker);
        };
        const searchWorkspace = async (browserPage, visible) => {
            const url = base+'/search/?'+new URLSearchParams({q:workspaceTitle,module:'workspaces'});
            await browserPage.evaluate(href=>window.wspace.navigation.visit(href),url);
            const search = browserPage.locator(searchSelector);
            await search.waitFor();
            if (visible) {
                const found = search.locator('[data-search-result]').filter({hasText:workspaceTitle});
                await found.waitFor();
                const target = new URL(await found.getAttribute('href'),base);
                assert.equal(target.pathname,new URL(base+'/workspaces/').pathname);
                assert.equal(target.searchParams.get('workspace'),workspaceUid);
                await found.click();
                await browserPage.waitForFunction(title=>document.querySelector('[data-workspace-name]')?.textContent===title,workspaceTitle);
            } else {
                await search.locator('[data-search-empty]').waitFor();
                assert.equal(await search.locator('[data-search-result]').count(),0);
            }
            assert.equal(await browserPage.evaluate(()=>window.ajaxDocumentMarker),browserPage===page?marker:guestMarker);
        };
        const anon = await browser.newContext();
        const privateSearch = await anon.request.get(base+'/search/?q='+encodeURIComponent(title),{maxRedirects:0});
        assert.ok([302,303].includes(privateSearch.status()));
        assert.ok(!(await privateSearch.text()).includes(boardUid));
        await anon.close();
        for (const suffix of ['q%5B%5D=bad', 'q=sample&sort=title%20order', 'page=21', 'q=%FF']) {
            const invalidSearch = await guest.request.get(base+'/search/?'+suffix);
            assert.equal(invalidSearch.status(),422, 'Поиск должен отклонить неверные параметры');
            assert.match(invalidSearch.headers()['cache-control'] || '', /\bno-store\b/i);
            assert.ok((await invalidSearch.text()).includes('Некорректные параметры поиска'));
            await invalidSearch.dispose();
        }
        await page.setViewportSize({width:390,height:844});
        await page.waitForFunction(() => document.querySelector('.workspace-mobile-nav__more')?.getAttribute('aria-expanded') === 'false');
        await searchForBoard(page,true);

        await searchWorkspace(page,true);
        await searchWorkspace(guest,false);
        await membership('viewer');
        await searchWorkspace(guest,true);
        assert.deepEqual((await links()).items,[]);
        await json(guest,boardApi+'/',404);
        await searchForBoard(guest,false);
        await grantBoard();
        assert.deepEqual((await links()).items.map(r=>[r.type,r.uid,r.href]),[['visual_board',boardUid,'/boards/?board='+boardUid]]);
        assert.deepEqual(await read(200),{api_version:'v1',uid:boardUid,title},'API должен отдать только название и UID');
        assert.equal((await read(401,base+'/api/v1/tasks/')).error,'invalid_token');
        await searchForBoard(guest,true);
        await boardAction('revoke_member',guestId);
        assert.equal((await read(404)).error,'not_found','Отзыв права должен действовать на уже выданный ключ');
        assert.deepEqual((await links()).items,[]);
        await json(guest,boardApi+'/',404);
        await searchForBoard(guest,false);
        await grantBoard();
        assert.equal((await links()).items[0].uid,boardUid);
        await membership(null);
        await searchWorkspace(guest,false);
        await guest.evaluate(href=>window.wspace.navigation.visit(href),base+'/workspaces/?workspace='+workspaceUid);
        await guest.locator('[data-workspace-feedback]').getByText('Пространство не найдено или недоступно.',{exact:true}).waitFor();
        assert.equal(await guest.locator('[data-workspace-detail]').isVisible(),false);
        await json(guest,workspaceApi+'/links/',404);
        assert.equal((await json(guest,boardApi+'/',200)).title,title,'Отзыв пространства не должен менять членство Boards');
        assert.deepEqual(await read(200),{api_version:'v1',uid:boardUid,title});
        const audit = await json(guest,base+'/tasks/api-tokens/history/',200);
        assert.ok(audit.items.some(item=>item.action==='boards.metadata.read' && Number(item.status_code)===200));
        const revoked = await guest.request.post(base+'/tasks/api-tokens/'+created.id+'/revoke/',{
            headers:{'X-CSRF-Token':guestCsrf},
        });
        assert.equal(revoked.status(),200);
        assert.equal((await read(401)).error,'invalid_token');
        await keyPage.close();
        assert.deepEqual(errors,[]);
        console.log('Workspaces visual boards: AJAX deep link, search before/after invite and revoke, independent rights, source restore, workspace revoke; Chromium '+browser.version());
    } else if (process.env.E2E_WORKSPACE_RESOURCE_LINKS === '1') {
        const noteUid = process.env.E2E_LINK_NOTE_UID;
        const fileUid = process.env.E2E_LINK_FILE_UID;
        const expectedFile = process.env.E2E_LINK_FILE_CONTENT;
        assert.ok(noteUid && fileUid && expectedFile, 'Нет локальных фикстур заметки и файла');
        await visit('workspaces');
        const workspace = page.locator('[data-workspaces]');
        const feedback = workspace.locator('[data-workspace-feedback]');
        const create = workspace.locator('[data-workspace-create]');
        await create.locator('[name="name"]').fill('Связи AJAX ' + stamp);
        await create.getByRole('button', {name:'Создать'}).click();
        await page.waitForFunction(() => document.querySelector('[data-workspace-feedback]').textContent === 'Пространство создано.');
        const workspaceUid = await workspace.locator('[data-workspace-uid]').textContent();
        const form = workspace.locator('[data-workspace-link-form]');
        const list = workspace.locator('[data-workspace-link-items]');
        let writes = 0;
        page.on('request', request => {
            if (request.method() === 'PATCH' && /\/links\/?$/.test(new URL(request.url()).pathname)) ++writes;
        });
        await form.locator('[name="type"]').selectOption('note');
        await form.locator('[name="target"]').fill('https://unrelated.invalid/notes/' + noteUid + '/edit');
        await form.getByRole('button', {name:'Связать'}).click();
        assert.match(await feedback.textContent(), /Введите UID/);
        assert.equal(writes, 0, 'Чужой URL не должен отправляться в команду');
        await form.locator('[name="target"]').fill(base + '/notes/' + noteUid + '/edit');
        await form.locator('[name="target"]').press('Enter');
        await list.getByRole('link', {name:/Заметка:/}).waitFor();
        assert.equal(await list.getByRole('link', {name:/Заметка:/}).getAttribute('href'),
            new URL(base).pathname + '/notes/' + noteUid + '/edit');
        await form.locator('[name="type"]').selectOption('file');
        await form.locator('[name="target"]').fill(fileUid);
        await form.getByRole('button', {name:'Связать'}).click();
        const file = list.getByRole('link', {name:/Файл:/});
        await file.waitFor();
        const href = await file.getAttribute('href');
        assert.match(href, /^\/[^/]+\/files\/get\/\d+\/$/);
        const downloaded = await page.evaluate(async url => {
            const response = await fetch(url);
            return {status: response.status, text: await response.text(),
                noStore: /\bno-store\b/i.test(response.headers.get('Cache-Control') || '')};
        }, href);
        assert.deepEqual(downloaded, {status:200,text:expectedFile,noStore:true}, 'Связь открывает точный защищённый файл');
        await visit('notes');
        await visit('workspaces');
        await workspace.locator('[data-workspace-open] [name="uid"]').fill(workspaceUid);
        await workspace.getByRole('button', {name:'Открыть',exact:true}).click();
        await list.getByRole('link', {name:/Заметка:/}).waitFor();
        await list.locator('li').filter({has: page.getByRole('link', {name:/Файл:/})})
            .getByRole('button', {name:/Снять связь:/}).click();
        await file.waitFor({state:'hidden'});
        await page.waitForFunction(() => document.querySelector('[data-workspace-feedback]').textContent.includes('Связь снята'));
        assert.equal(writes, 3, 'Повторное открытие раздела не дублирует обработчики');
        assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker, 'Работа со связями не должна перезагружать документ');
        assert.deepEqual(errors, []);
        console.log('Workspaces resource links AJAX OK; Chromium ' + browser.version());
    } else {
    await visit('search');
    const search = page.locator('[data-workspace-search]');
    await search.getByRole('searchbox').fill('Нет такой доски ' + stamp);
    await action(() => search.getByRole('button',{name:'Найти'}).click());
    await search.locator('[data-search-empty]').waitFor();
    assert.equal(await search.locator('[data-search-result]').count(),0);
    await visit('tasks');
    await page.locator('#open-create-task').click();
    await page.locator('#title').fill(`AJAX task ${stamp}`);
    await action(() => page.locator('#create-task-modal button[type="submit"]').click());
    const offlineTaskItem = page.locator('.task-item').filter({ hasText: `AJAX task ${stamp}` });
    await offlineTaskItem.waitFor();
    const offlineTaskUid = await offlineTaskItem.getAttribute('data-task-id');
    assert.match(offlineTaskUid, /^[a-f0-9]{32}$/);
    // К10.6: выбор личной задачи, локальная запись из штатного редактора и явная синхронизация.
    const uiVault = page.locator('#workspaceOffline');
    const uiPass = 'Локальная фраза интерфейса 2026';
    const waitVaultIdle = () => page.waitForFunction(() => !document.getElementById('workspaceOffline').hasAttribute('aria-busy'));
    const openVault = () => page.locator('[data-offline-open]').click();
    const closeVault = async () => { await waitVaultIdle(); await uiVault.locator('[data-offline-close]').click(); await uiVault.waitFor({state:'hidden'}); };
    const enableFromEditor = async (trigger) => {
        await trigger.click();
        await uiVault.waitFor();
        await waitVaultIdle();
        const phrase = uiVault.locator('input[name="passphrase"]');
        await phrase.fill(uiPass);
        // Возврат фокуса не должен сбрасывать ввод в заблокированном диалоге.
        await page.evaluate(async () => {
            window.dispatchEvent(new Event('focus'));
            await wspace.offlineVault.status();
        });
        assert.equal(await phrase.inputValue(),uiPass);
        await uiVault.locator('[data-offline-key-submit]').click();
        try { await uiVault.locator('[data-offline-editor] form').waitFor(); }
        catch (error) {
            throw new Error('Автономная копия не открылась: ' +
                await uiVault.locator('[data-offline-status]').textContent() + '; ' +
                await uiVault.locator('[data-offline-message]').textContent(), {cause:error});
        }
        await closeVault();
    };
    const clearVaultUI = async () => {
        await waitVaultIdle();
        page.once('dialog',dialog=>dialog.accept());
        await uiVault.locator('[data-offline-clear]').click();
        await page.waitForFunction(()=>document.querySelector('[data-offline-status]')?.textContent.includes('Хранилище выключено.'));
        await closeVault();
    };
    await offlineTaskItem.locator('.edit-task').click();
    const uiTaskForm = offlineTaskItem.locator('.task-edit-form');
    await enableFromEditor(uiTaskForm.locator('[data-offline-select]'));
    await uiTaskForm.locator('textarea[name="description"]').fill('Локальное описание из штатного редактора');
    await uiTaskForm.locator('[data-offline-save]').click();
    await page.waitForFunction(()=>[...document.querySelectorAll('[data-offline-editor-status]')].some(node=>node.textContent.includes('Ожидает отправки')));
    const queuedUiTask=await page.evaluate(()=>wspace.offlineVault.listCommands());
    assert.equal(queuedUiTask.length,1);assert.equal(queuedUiTask[0].command.changes.description,'Локальное описание из штатного редактора');
    await openVault();await uiVault.locator('[data-offline-sync]').click();
    await page.waitForFunction(()=>[...document.querySelectorAll('[data-offline-editor-status]')].some(node=>node.textContent.includes('Подтверждено сервером')));
    await clearVaultUI();
    await visit('notes');
    const noteCreationForm = process.env.E2E_NOTE_WRITE_PROBE === '1'
        ? await page.locator('form.notes__create').evaluate(form=>({url:form.action,form:Object.fromEntries(new FormData(form))})) : null;
    await page.locator('.notes__create input[name="notename"]').fill(`AJAX note ${stamp}`);
    await action(() => page.locator('.notes__create button[type="submit"]').click());
    const editor = page.locator('form.note__edit');
    await editor.waitFor();
    await editor.locator('textarea[name="content"]').fill(`AJAX saved content ${stamp}`);
    await page.waitForFunction(() => document.querySelector('.note-draft-status')?.textContent.includes('только в открытом редакторе'));
    await page.waitForTimeout(800);
    assert.equal(await page.evaluate(() => Object.keys(localStorage).some(key => key.startsWith('workspace.note.draft:'))), false,
        'Несохранённая заметка записана в localStorage');
    await editor.getByRole('button', { name: 'Сохранить текст', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.note-draft-status')?.textContent === 'Все изменения сохранены на сервере');
    assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker);
    let noteWriteProbe = null;
    if (process.env.E2E_NOTE_WRITE_PROBE === '1') {
        assert.equal(process.env.CI, 'true');
        assert.equal(process.env.DBHOST, '127.0.0.1');
        assert.equal(process.env.DBNAME, 'ajax_browser_lifecycle');
        const noteUrl = new URL(await editor.getAttribute('action'), base).href;
        const noteUid = new URL(noteUrl).pathname.match(/\/notes\/([a-f0-9]{32})\/edit\/?$/)?.[1];
        assert.match(noteUid, /^[a-f0-9]{32}$/);
        const sql = (code, ...args) => execFileSync('php', ['-r',
            '$p = getenv("DBPREFIX"); if (!preg_match("/^[a-zA-Z0-9_]*$/D", $p)) throw new RuntimeException("DBPREFIX");'
            + '$db = new PDO("mysql:host=127.0.0.1;dbname=" . getenv("DBNAME") . ";charset=utf8mb4", getenv("DBUSER"), getenv("DBPASS"), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);'
            + code, ...args], {encoding:'utf8',timeout:30000}).trim();
        const snapshot = () => JSON.parse(sql(
            '$q=$db->prepare("SELECT n.user_id,n.notename,n.content,n.updated_note,n.content_type,n.is_encrypted FROM `{$p}notes` n WHERE n.uid=?");'
            + '$q->execute([$argv[1]]); $r=$q->fetch(PDO::FETCH_ASSOC); if (!$r) throw new RuntimeException("Notes fixture missing"); $r["note_digest"]=hash("sha256",serialize(array_intersect_key($r,array_flip(["notename","content","updated_note","content_type","is_encrypted"])))); unset($r["content"]); echo json_encode($r,JSON_THROW_ON_ERROR);', noteUid));
        const revisionInput = editor.locator('input[name="revision"]');
        const save = async (name, body) => {
            const previous = await revisionInput.inputValue();
            await editor.locator('input[name="notename"]').fill(name);
            await editor.locator('textarea[name="content"]').fill(body);
            await editor.getByRole('button', {name:'Сохранить текст',exact:true}).click();
            await page.waitForFunction(old => document.querySelector('form.note__edit input[name="revision"]')?.value !== old
                && document.querySelector('.note-draft-status')?.textContent === 'Все изменения сохранены на сервере', previous);
        };
        const original = snapshot();
        const body = 'Проверка изменения текста ' + stamp;
        await save(original.notename, body);
        const bodyOnly = snapshot();
        assert.notEqual(bodyOnly.note_digest, original.note_digest);
        const oldForm = await editor.evaluate(form=>Object.fromEntries(new FormData(form)));
        const renamed = 'Search revision ' + stamp;
        await save(renamed, body);
        const committed = snapshot();
        assert.equal(committed.notename, renamed);
        const headers = {Accept:'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-Token':await page.evaluate(()=>wspace.security.getCSRFToken())};
        const conflict = await page.request.post(noteUrl,{headers,form:{...oldForm,notename:'Устаревшая версия'}});
        assert.equal(conflict.status(),409);
        assert.equal((await conflict.json()).code,'version_conflict');
        assert.deepEqual(snapshot(),committed);
        const trigger = 'note_source_rollback_' + stamp;
        const owner = Number(committed.user_id);
        assert.ok(Number.isSafeInteger(owner) && owner > 0);
        const withSourceFailure = async (operation, mode = 'UPDATE') => {
            assert.ok(['INSERT', 'UPDATE'].includes(mode));
            sql('$mode=$argv[3]; if (!in_array($mode,["INSERT","UPDATE"],true)) throw new RuntimeException("trigger mode");'
                + '$db->exec("CREATE TRIGGER `".$argv[1]."` BEFORE ".$mode." ON `{$p}notes` FOR EACH ROW BEGIN IF NEW.user_id=".(int)$argv[2]." THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT=\'note source rollback probe\'; END IF; END");',trigger,String(owner),mode);
            try {
                await operation();
            } finally {
                sql('$db->exec("DROP TRIGGER `".$argv[1]."`");',trigger);
            }
        };
        await withSourceFailure(async () => {
            const form = await editor.evaluate(form=>Object.fromEntries(new FormData(form)));
            const failure = await page.request.post(noteUrl,{headers,form:{...form,notename:'Не должно сохраниться',content:'Не должно сохраниться'}});
            assert.equal(failure.status(),500);
            assert.equal((await failure.json()).success,false);
            assert.deepEqual(snapshot(),committed,'Откат должен сохранить заметку');
        });
        noteWriteProbe = {snapshot, sql, withSourceFailure};
        const search = await page.request.get(base+'/search/?'+new URLSearchParams({q:renamed,module:'notes'}));
        assert.equal(search.status(),200);
        assert.ok((await search.text()).includes(renamed),'Штатный поиск не увидел новый заголовок');
        console.log('Notes: штатное сохранение, конфликт и откат подтверждены');
        const creationTitle = 'Search create revision ' + stamp;
        const creationBody = 'Закрытый текст новой заметки ' + stamp;
        const createdRows = (title = creationTitle, body = creationBody) => JSON.parse(sql(
            '$q=$db->prepare("SELECT uid,content_type,is_encrypted,is_deleted,deleted_at,(content <> ?) AS encrypted FROM `{$p}notes` WHERE user_id=? AND notename=?");'
            + '$q->execute([$argv[1],(int)$argv[2],$argv[3]]); echo json_encode($q->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);',body,String(owner),title));
        const create = () => page.request.post(noteCreationForm.url,{form:{...noteCreationForm.form,notename:creationTitle,content:creationBody},maxRedirects:0});
        assert.deepEqual(createdRows(),[]);
        await withSourceFailure(async () => {
            const failure = await create();
            assert.equal(failure.status(),500);
            assert.deepEqual(createdRows(),[],'Неудачное создание не должно оставлять заметку');
            assert.deepEqual(snapshot(),committed,'Неудачное создание не должно менять исходную заметку');
        }, 'INSERT');
        const created = await create();
        assert.equal(created.status(),302);
        const rows = createdRows();
        assert.equal(rows.length,1);
        assert.match(rows[0].uid,/^[a-f0-9]{32}$/);
        assert.ok((created.headers().location || '').includes('/notes/'+rows[0].uid+'/edit'));
        assert.equal(rows[0].content_type,'text');
        assert.equal(Number(rows[0].is_encrypted),1);
        assert.equal(Number(rows[0].encrypted),1);
        assert.equal(Number(rows[0].is_deleted),0);
        assert.equal(rows[0].deleted_at,null);
        const afterCreate = snapshot();
        assert.deepEqual(afterCreate,committed);
        const createdSearch = await page.request.get(base+'/search/?'+new URLSearchParams({q:creationTitle,module:'notes'}));
        assert.equal(createdSearch.status(),200);
        assert.ok((await createdSearch.text()).includes(creationTitle));
        console.log('Notes: создание, шифрование и откат подтверждены');
        const workspaceTitle = 'Workspace search revision ' + stamp;
        const workspaceBody = 'Закрытый текст межмодульной заметки ' + stamp;
        const workspaceRows = () => createdRows(workspaceTitle, workspaceBody);
        const createWorkspace = () => page.request.post(base+'/messenger/workspace/note',{
            headers,form:{csrf_token:noteCreationForm.form.csrf_token,title:workspaceTitle,content:workspaceBody}});
        assert.deepEqual(workspaceRows(),[]);
        await withSourceFailure(async () => {
            const failure = await createWorkspace();
            assert.equal(failure.status(),500);
            assert.equal((await failure.json()).success,false);
            assert.deepEqual(workspaceRows(),[]);
            assert.deepEqual(snapshot(),afterCreate);
        }, 'INSERT');
        const workspaceCreated = await createWorkspace();
        assert.equal(workspaceCreated.status(),200);
        const workspaceResult = await workspaceCreated.json();
        assert.equal(workspaceResult.success,true);
        assert.equal(workspaceResult.kind,'note');
        const workspaceSaved = workspaceRows();
        assert.equal(workspaceSaved.length,1);
        assert.match(workspaceSaved[0].uid,/^[a-f0-9]{32}$/);
        assert.deepEqual(workspaceResult.entity,{uid:workspaceSaved[0].uid,title:workspaceTitle});
        assert.ok(workspaceResult.open_url.includes('/notes/'+workspaceSaved[0].uid+'/edit'));
        assert.equal(workspaceSaved[0].content_type,'text');
        assert.equal(Number(workspaceSaved[0].is_encrypted),1);
        assert.equal(Number(workspaceSaved[0].encrypted),1);
        assert.equal(Number(workspaceSaved[0].is_deleted),0);
        assert.equal(workspaceSaved[0].deleted_at,null);
        const afterWorkspace = snapshot();
        assert.deepEqual(afterWorkspace,afterCreate);
        const workspaceSearch = await page.request.get(base+'/search/?'+new URLSearchParams({q:workspaceTitle,module:'notes'}));
        assert.equal(workspaceSearch.status(),200);
        assert.ok((await workspaceSearch.text()).includes(workspaceTitle));
        console.log('Notes: межмодульное создание и откат подтверждены');
        const deleteUid = workspaceSaved[0].uid;
        const deleteNote = uid => page.request.post(base+'/notes/'+uid+'/delete',{
            headers,form:{csrf_token:noteCreationForm.form.csrf_token},maxRedirects:0});
        const attachment = await page.request.post(base+'/notes/upload/'+deleteUid,{
            headers,multipart:{csrf_token:noteCreationForm.form.csrf_token,
                attachment:{name:'delete-probe.txt',mimeType:'text/plain',buffer:Buffer.from('Приватное вложение для проверки удаления')}}});
        assert.equal(attachment.status(),200);
        assert.equal((await attachment.json()).success,true);
        const shared = await page.request.post(base+'/notes/share/'+deleteUid,{
            headers,form:{csrf_token:noteCreationForm.form.csrf_token,access_type:'view',expires_in:'0'}});
        assert.equal(shared.status(),200);
        assert.equal((await shared.json()).success,true);
        const deletionSnapshot = () => JSON.parse(sql(
            '$q=$db->prepare("SELECT n.is_deleted,n.deleted_at,a.is_deleted AS attachment_deleted,a.deleted_at AS attachment_deleted_at,s.is_active AS share_active FROM `{$p}notes` n JOIN `{$p}note_attachments` a ON a.note_id=n.id JOIN `{$p}shared_notes` s ON s.note_id=n.id WHERE n.uid=?");'
            + '$q->execute([$argv[1]]); echo json_encode($q->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);',deleteUid));
        const active = deletionSnapshot();
        assert.equal(active.length,1);
        assert.equal(Number(active[0].is_deleted),0);
        assert.equal(Number(active[0].attachment_deleted),0);
        assert.equal(Number(active[0].share_active),1);
        const beforeDelete = snapshot();
        await withSourceFailure(async () => {
            assert.equal((await deleteNote(deleteUid)).status(),500);
            assert.deepEqual(deletionSnapshot(),active,'Откат заметки, вложения и ссылки');
            assert.deepEqual(snapshot(),beforeDelete,'Откат удаления не должен менять другую заметку');
        });
        assert.equal((await deleteNote(deleteUid)).status(),302);
        const deleted = deletionSnapshot();
        assert.equal(deleted.length,1);
        assert.equal(Number(deleted[0].is_deleted),1);
        assert.ok(deleted[0].deleted_at);
        assert.equal(Number(deleted[0].attachment_deleted),1);
        assert.ok(deleted[0].attachment_deleted_at);
        assert.equal(Number(deleted[0].share_active),0);
        const afterDelete = snapshot();
        assert.deepEqual(afterDelete,beforeDelete);
        assert.equal((await deleteNote(deleteUid)).status(),302);
        assert.deepEqual(deletionSnapshot(),deleted);
        assert.deepEqual(snapshot(),afterDelete);
        const foreignUid = sql('$uid=bin2hex(random_bytes(16)); $q=$db->prepare("INSERT INTO `{$p}notes` (uid,user_id,notename,content,is_encrypted) SELECT ?,id,?,NULL,0 FROM `{$p}users` WHERE username=? AND id<>?"); $q->execute([$uid,"Foreign deletion probe",getenv("E2E_TARGET_USER"),(int)$argv[1]]); if ($q->rowCount()!==1) throw new RuntimeException("Нет второго пользователя"); echo $uid;',String(owner));
        try {
            const foreignSnapshot = () => JSON.parse(sql('$q=$db->prepare("SELECT user_id,is_deleted,deleted_at FROM `{$p}notes` WHERE uid=?"); $q->execute([$argv[1]]); echo json_encode($q->fetch(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);',foreignUid));
            const foreign = foreignSnapshot();
            assert.notEqual(Number(foreign.user_id),owner);
            assert.equal(Number(foreign.is_deleted),0);
            assert.equal((await deleteNote(foreignUid)).status(),302);
            assert.deepEqual(foreignSnapshot(),foreign);
            assert.deepEqual(snapshot(),afterDelete);
        } finally {
            sql('$q=$db->prepare("DELETE FROM `{$p}notes` WHERE uid=? AND user_id<>?"); $q->execute([$argv[1],(int)$argv[2]]);',foreignUid,String(owner));
        }
        const deletedSearch = await page.request.get(base+'/search/?'+new URLSearchParams({q:workspaceTitle,module:'notes'}));
        assert.equal(deletedSearch.status(),200);
        assert.ok(!(await deletedSearch.text()).includes('/notes/'+deleteUid+'/edit'));
        console.log('Notes: мягкое удаление, повтор, чужой UID и откат подтверждены');
    }
    // Штатный редактор Notes отличает локальное сохранение от серверного.
    await enableFromEditor(editor.locator('[data-offline-select]'));
    await editor.locator('textarea[name="content"]').fill('Локальный текст из штатного редактора ' + stamp);
    await editor.locator('[data-offline-save]').click();
    await page.waitForFunction(()=>document.querySelector('.note-draft-status')?.textContent.includes('Ожидает отправки'));
    const queuedUiNote=await page.evaluate(()=>wspace.offlineVault.listCommands());
    assert.equal(queuedUiNote.length,1);assert.equal(queuedUiNote[0].command.changes.content,'Локальный текст из штатного редактора ' + stamp);
    await openVault();await uiVault.locator('[data-offline-sync]').click();
    await page.waitForFunction(()=>document.querySelector('.note-draft-status')?.textContent === 'Все изменения сохранены на сервере');
    await clearVaultUI();
    // К10.4: настоящий сервер, сессионная область/CSRF, квитанции Tasks и Notes,
    // атомарное подтверждение и явный конфликт через существующий браузерный профиль.
    const offlineNoteUid = new URL(await editor.getAttribute('action'),base).pathname.match(/\/notes\/([a-f0-9]{32})\/edit\/?$/)?.[1];
    assert.match(offlineNoteUid, /^[a-f0-9]{32}$/);
    const offlineSession = await page.request.get(base+'/api/offline/session');
    assert.equal(offlineSession.status(),200);
    const offlineScope = (await offlineSession.json()).scope;
    assert.match(offlineScope,/^[a-f0-9]{64}$/);
    const offlineHeaders = {'X-Offline-Scope':offlineScope,'X-CSRF-Token':await page.evaluate(()=>wspace.security.getCSRFToken()),Accept:'application/json'};
    const offlineTaskUrl=base+'/api/offline/tasks/'+offlineTaskUid,offlineNoteUrl=base+'/api/offline/notes/'+offlineNoteUid;
    const badScope=await page.request.get(offlineTaskUrl,{headers:{...offlineHeaders,'X-Offline-Scope':'0'.repeat(64)}});
    assert.equal(badScope.status(),401);assert.equal((await badScope.json()).code,'authentication_required');
    const missingOffline=await page.request.get(base+'/api/offline/tasks/'+'0'.repeat(32),{headers:offlineHeaders});
    assert.equal(missingOffline.status(),404);assert.equal((await missingOffline.json()).code,'offline_unavailable');
    const offlinePass='Проверочная фраза синхронизации 2026';
    try {
        const queued = await page.evaluate(async ({taskUid,noteUid,pass})=>{
            const vault=wspace.offlineVault;
            await vault.enable(pass);
            const task=await vault.select('tasks',taskUid),note=await vault.select('notes',noteUid);
            const taskCommand={schema_version:1,module:'tasks',entity_type:'task',uid:taskUid,
                command_id:vault.newCommandId(),expected_version:task.version,changes:{title:'Локальная правка задачи'}};
            const noteCommand={schema_version:1,module:'notes',entity_type:'note',uid:noteUid,
                command_id:vault.newCommandId(),revision:note.revision,changes:{content:'Локальная правка заметки'}};
            await vault.enqueue(taskCommand);await vault.enqueue({...taskCommand,command_id:vault.newCommandId(),changes:{status:'in_progress'}});
            await vault.enqueue(noteCommand);
            return {task,note,taskCommand,noteCommand,external:{...taskCommand,command_id:vault.newCommandId(),changes:{priority:'urgent'}}};
        },{taskUid:offlineTaskUid,noteUid:offlineNoteUid,pass:offlinePass});
        const rejectedCsrf=await page.request.post(offlineTaskUrl,{headers:{'X-Offline-Scope':offlineScope,Accept:'application/json'},data:queued.external});
        assert.equal(rejectedCsrf.status(),403);
        const externalWrite=await page.request.post(offlineTaskUrl,{headers:offlineHeaders,data:queued.external});
        assert.equal(externalWrite.status(),200);assert.match(externalWrite.headers()['cache-control']||'',/no-store/);
        const externalResult=await externalWrite.json();
        assert.equal(externalResult.applied_version,queued.task.version+1);
        const initialSync=await page.evaluate(()=>wspace.offlineVault.sync());
        assert.deepEqual(initialSync,[{kind:'tasks',uid:offlineTaskUid,state:'conflict'},{kind:'notes',uid:offlineNoteUid,state:'applied'}]);
        const conflict=await page.evaluate(async()=>{const records=await wspace.offlineVault.listCommands();return records[0];});
        assert.equal(conflict.state,'conflict');assert.equal(conflict.current.priority,'urgent');
        assert.equal(conflict.base.version,queued.task.version);assert.equal(conflict.local.title,'Локальная правка задачи');
        const noteReceipt=await page.request.post(offlineNoteUrl,{headers:offlineHeaders,data:queued.noteCommand});
        assert.equal(noteReceipt.status(),200);
        const noteResult=await noteReceipt.json();
        assert.notEqual(noteResult.applied_revision,queued.note.revision);
        assert.equal(noteResult.current.content,'Локальная правка заметки');
        assert.equal(noteResult.current.revision,noteResult.applied_revision);
        // Тот же конфликт разрешается через интерфейс: сравнение трёх версий и явное объединение.
        await openVault();
        const conflictRow=uiVault.locator('.workspace-offline__record').filter({hasText:'Локальная правка задачи'});
        await conflictRow.getByRole('button',{name:'Открыть',exact:true}).click();
        await uiVault.locator('.workspace-offline__compare').waitFor();
        await waitVaultIdle();
        assert.equal(await uiVault.locator('.workspace-offline__compare section').count(),3);
        await uiVault.locator('[data-offline-editor] select[name="priority"]').selectOption('urgent');
        await uiVault.getByRole('button',{name:'Сохранить объединённую',exact:true}).click();
        // Дожидаемся завершения операции интерфейса, а не промежуточного чтения очереди.
        await waitVaultIdle();
        await uiVault.locator('[data-offline-message]').filter({hasText:'Решение сохранено локально. Ожидает отправки.'}).waitFor();
        const mergedCommands=await page.evaluate(()=>wspace.offlineVault.listCommands());
        assert.equal(mergedCommands.length,1);
        const merged=mergedCommands[0];
        assert.equal(merged.state,'pending');
        assert.equal(merged.command.expected_version,externalResult.applied_version);
        assert.notEqual(merged.command.command_id,queued.taskCommand.command_id);
        await closeVault();
        assert.deepEqual(await page.evaluate(()=>wspace.offlineVault.sync()),[
            {kind:'tasks',uid:offlineTaskUid,state:'applied'},{kind:'notes',uid:offlineNoteUid,state:'refreshed'}]);
        assert.deepEqual(await page.evaluate(()=>wspace.offlineVault.listCommands()),[]);
        const replay=await page.request.post(offlineTaskUrl,{headers:offlineHeaders,data:queued.external});
        assert.equal(replay.status(),200);const replayed=await replay.json();
        assert.equal(replayed.applied_version,externalResult.applied_version);
        assert.equal(replayed.current.version,externalResult.applied_version+1);
        assert.equal(replayed.current.title,'Локальная правка задачи');assert.equal(replayed.current.priority,'urgent');
        assert.equal(replayed.current.status,'in_progress');
        assert.deepEqual(await page.evaluate(uid=>wspace.offlineVault.get('tasks',uid),offlineTaskUid),replayed.current);
        // Локальный редактор доступен из оболочки при отсутствии сети, без AJAX-перехода.
        await openVault();
        await uiVault.locator('.workspace-offline__record').filter({hasText:'Локальная правка задачи'}).getByRole('button',{name:'Открыть',exact:true}).click();
        await uiVault.locator('[data-offline-editor] form').waitFor();
        await waitVaultIdle();
        await context.setOffline(true);
        try {
            await uiVault.locator('[data-offline-editor] textarea[name="description"]').fill('Правка при разрыве сети');
            await uiVault.locator('[data-offline-editor] button[type="submit"]').click();
            // Сначала завершение локальной транзакции и подтверждение интерфейса.
            // Чтение во время смены версии хранилища закономерно возвращает changed.
            await waitVaultIdle();
            await uiVault.locator('[data-offline-message]').filter({hasText:'Сохранено локально. Ожидает отправки.'}).waitFor();
            await waitForOfflineState(page, async()=>{
                try { return (await wspace.offlineVault.listCommands())[0]?.command.changes.description==='Правка при разрыве сети'; }
                catch (error) { if (error.code === 'changed') return false; throw error; }
            });
            await uiVault.locator('[data-offline-lock]').click();
            await page.waitForFunction(()=>document.querySelector('[data-offline-status]')?.textContent.includes('заблокировано'));
            assert.equal(await uiVault.locator('[data-offline-editor] textarea').count(),0);
            assert.equal(await uiVault.locator('.workspace-offline__record').count(),0);
        } finally { await context.setOffline(false); }
        await waitVaultIdle();
        await page.waitForFunction(()=>!document.querySelector('[data-offline-key-submit]').disabled);
        await uiVault.locator('input[name="passphrase"]').fill(offlinePass);
        await uiVault.locator('[data-offline-key-submit]').click();
        await page.waitForFunction(()=>document.querySelector('[data-offline-status]')?.textContent.includes('Хранилище открыто'));
        await waitVaultIdle();
        await uiVault.locator('[data-offline-rotate]').click();
        await uiVault.locator('input[name="passphrase"]').fill('Новая локальная фраза 2026');
        await uiVault.locator('[data-offline-key-submit]').click();
        await page.waitForFunction(()=>document.querySelector('[data-offline-message]')?.textContent.includes('Локальная фраза изменена'));
        await closeVault();
        console.log('Offline sync and UI: session, CSRF, explicit merge, local editors, offline save, lock and key rotation OK.');
    } finally { await page.evaluate(()=>wspace.offlineVault.clear()); }
    if (noteWriteProbe) {
        const {snapshot, sql, withSourceFailure} = noteWriteProbe;
        const before = snapshot();
        const get = await page.request.get(offlineNoteUrl,{headers:offlineHeaders});
        assert.equal(get.status(),200);
        const initial = (await get.json()).current;
        assert.deepEqual(snapshot(),before,'Чтение не изменяет заметку');
        const command = (suffix,revision,changes) => ({schema_version:1,module:'notes',entity_type:'note',
            uid:offlineNoteUid,command_id:'offline:search-revision:'+stamp+':'+suffix,revision,changes});
        const send = async (data,status) => {
            const response = await page.request.post(offlineNoteUrl,{headers:offlineHeaders,data});
            assert.equal(response.status(),status);
            return await response.json();
        };
        const rename = command('rename',initial.revision,{notename:'Offline search revision '+stamp});
        const applied = await send(rename,200);
        const renamed = snapshot();
        assert.equal(applied.current.notename,rename.changes.notename);
        assert.equal(applied.applied_revision,applied.current.revision);
        assert.equal(renamed.notename,rename.changes.notename);
        const replay = await send(rename,200);
        assert.equal(replay.replayed,true);
        assert.equal(replay.applied_revision,applied.applied_revision);
        assert.deepEqual(snapshot(),renamed);
        const stale = command('conflict',initial.revision,{notename:'Устаревший заголовок'});
        assert.equal((await send(stale,409)).code,'version_conflict');
        assert.equal((await send(stale,409)).replayed,true);
        assert.deepEqual(snapshot(),renamed);
        const body = await send(command('body',applied.applied_revision,{content:'Автономная правка текста '+stamp}),200);
        const bodyOnly = snapshot();
        assert.notEqual(bodyOnly.note_digest,renamed.note_digest);
        const retry = command('retry',body.applied_revision,{notename:'Offline retry '+stamp});
        const receiptCount = () => Number(sql('$q=$db->prepare("SELECT COUNT(*) FROM `{$p}mutation_commands` WHERE actor_key=? AND command_id=?"); $q->execute([$argv[1],$argv[2]]); echo $q->fetchColumn();','user:'+before.user_id,retry.command_id));
        await withSourceFailure(async () => {
            assert.equal((await send(retry,500)).code,'temporary_failure');
            assert.deepEqual(snapshot(),bodyOnly,'Откат автономной заметки');
            assert.equal(receiptCount(),0,'Квитанция должна откатиться вместе с заметкой');
        });
        const retried = await send(retry,200);
        const committed = snapshot();
        assert.equal(retried.current.notename,retry.changes.notename);
        assert.equal(committed.notename,retry.changes.notename);
        assert.equal(receiptCount(),1);
        assert.equal((await send(retry,200)).replayed,true);
        assert.deepEqual(snapshot(),committed);
        const search = await page.request.get(base+'/search/?'+new URLSearchParams({q:retry.changes.notename,module:'notes'}));
        assert.equal(search.status(),200);
        assert.ok((await search.text()).includes(retry.changes.notename));
        console.log('Notes: автономная правка, повтор, конфликт и откат квитанции подтверждены');
    }
    await visit('calendar');
    await page.locator('[data-calendar-create]').click();
    const calendarEditor = page.locator('[data-calendar-editor]');
    await calendarEditor.waitFor();
    await calendarEditor.locator('[data-field="title"]').fill(`AJAX event ${stamp}`);
    await calendarEditor.locator('[data-calendar-save]').click();
    await calendarEditor.waitFor({ state: 'hidden' });
    await visit('files');
    const uploadButton = page.locator('#btn-upload-file');
    await uploadButton.waitFor();
    assert.equal(await uploadButton.evaluate(button => getComputedStyle(button).filter), 'none');
    await uploadButton.hover();
    assert.equal(await uploadButton.evaluate(button => getComputedStyle(button).filter), 'brightness(0.96)',
        'Светлая кнопка загрузки должна показывать состояние наведения');
    await page.locator('#btn-create-folder').click();
    await page.locator('#folder-name-input').fill(`AJAX folder ${stamp}`);
    await page.locator('#modal-create-folder .modal-ok').click();
    await page.locator('.file-manager__item').filter({ hasText: `AJAX folder ${stamp}` }).waitFor();
    const fileName = `ajax-${stamp}.txt`;
    const fileContent = `Проверка содержимого ${stamp}`;
    // Выбор существующего файла, а не только синтетического объекта из буфера.
    const fileDir = await mkdtemp(join(tmpdir(), 'notes-ajax-file-'));
    const fileItem = page.locator('.file-manager__item').filter({ has: page.getByText(fileName, { exact: true }) });
    try {
        const path = join(fileDir, fileName);
        await writeFile(path, fileContent, 'utf8');
        await page.locator('#file-input').setInputFiles(path);
        await fileItem.waitFor();
        // Карточка может появиться раньше завершения анимации окна загрузки.
        await page.locator('#modal-upload-progress').waitFor({ state: 'hidden' });
    } finally {
        await rm(fileDir, { recursive: true, force: true });
    }
    const fileId = await fileItem.getAttribute('data-id');
    assert.ok(fileId, 'У загруженного файла отсутствует идентификатор');
    const fileUrl = base + '/files/get/' + encodeURIComponent(fileId) + '/';
    async function verifyMobileFilePreview(fileId, secondId, secondName, secondContent) {
        const mobile = await browser.newContext({
            storageState: await context.storageState(),
            viewport: {width:390,height:844}, isMobile:true, hasTouch:true, reducedMotion:'reduce',
        });
        const mobilePage = await mobile.newPage();
        const cdp = await mobile.newCDPSession(mobilePage);
        await cdp.send('Network.enable');
        await cdp.send('Network.emulateNetworkConditions', {
            offline:false, latency:180, downloadThroughput:40000, uploadThroughput:12000,
        });
        mobilePage.on('pageerror', error => errors.push(error.message));
        const getUrl = id => base + '/files/get/' + encodeURIComponent(id) + '/';
        const firstEndpoint = getUrl(fileId);
        const secondEndpoint = getUrl(secondId);
        const card = id => mobilePage.locator('.file-manager__item[data-id="' + id + '"]');
        const preview = mobilePage.locator('#text-preview-modal');
        const title = preview.locator('#text-preview-title');
        const content = mobilePage.locator('#text-preview-content');
        const close = preview.getByRole('button', {name:'Закрыть'});
        const waitText = expected => mobilePage.waitForFunction(value =>
            document.getElementById('text-preview-content')?.textContent === value, expected);
        const confirmSecond = async () => {
            await waitText(secondContent);
            assert.equal(await title.innerText(), 'Просмотр: ' + secondName);
        };
        const interruptFirst = async trigger => {
            let release;
            const held = new Promise(resolve => { release = resolve; });
            const pauseFirst = async route => {
                await held;
                await route.continue().catch(() => {});
            };
            await mobilePage.route(firstEndpoint, pauseFirst, {times:1});
            try {
                const [first] = await Promise.all([
                    mobilePage.waitForRequest(request => request.url() === firstEndpoint),
                    card(fileId).tap(),
                ]);
                await preview.waitFor();
                assert.equal(await content.innerText(), 'Загрузка…');
                const [aborted] = await Promise.all([
                    mobilePage.waitForEvent('requestfailed', {predicate: request => request === first, timeout:10000}),
                    trigger(),
                ]);
                assert.match(aborted.failure()?.errorText || '', /ABORTED/i);
            } finally {
                release();
                await mobilePage.unroute(firstEndpoint, pauseFirst);
            }
        };
        try {
            const pageResponse = await mobilePage.goto(base + '/files/');
            assert.equal(pageResponse.status(), 200);
            // Проверяем смену выбранного файла, пока старый ответ удерживается
            // сетевой фикстурой и указатель закрыт модальным окном.
            await interruptFirst(() => card(secondId).evaluate(item => item.click()));
            await confirmSecond();
            await close.tap();
            await preview.waitFor({state:'hidden'});

            await interruptFirst(() => close.tap());
            await preview.waitFor({state:'hidden'});
            await mobilePage.route(secondEndpoint, route => route.abort('connectionreset'), {times:1});
            await card(secondId).tap();
            await waitText('Не удалось загрузить содержимое файла.');
            await close.tap();
            await preview.waitFor({state:'hidden'});
            const [response] = await Promise.all([
                mobilePage.waitForResponse(itemResponse => itemResponse.url() === secondEndpoint && itemResponse.status() === 200),
                card(secondId).tap(),
            ]);
            assert.match(response.headers()['cache-control'] || '', /no-store/i);
            await confirmSecond();
            await close.tap();
            await preview.waitFor({state:'hidden'});

            await interruptFirst(() => mobilePage.evaluate(() => {
                const link = document.querySelector('.sidebar__menu [data-nav-key="calendar"]');
                return wspace.navigation.visit(link.href);
            }));
            await mobilePage.locator('.file-manager').waitFor({state:'detached'});
            console.log('Files 390px/180ms: два разных файла, закрытие/переход отменяют чтение, повтор после обрыва 200');
        } finally {
            await mobile.close();
        }
    }
    if (process.env.E2E_S08_MOBILE_FILE_PREVIEW === '1') {
        const secondName = 's08-preview-' + stamp + '.txt';
        const secondContent = 'Отдельное содержимое для проверки второго текстового файла';
        await page.locator('#file-input').setInputFiles({
            name:secondName, mimeType:'text/plain', buffer:Buffer.from(secondContent, 'utf8'),
        });
        const secondItem = page.locator('.file-manager__item').filter({has:page.getByText(secondName,{exact:true})});
        await secondItem.waitFor();
        await page.locator('#modal-upload-progress').waitFor({state:'hidden'});
        const secondId = await secondItem.getAttribute('data-id');
        assert.ok(secondId && secondId !== fileId);
        await verifyMobileFilePreview(fileId, secondId, secondName, secondContent);
    }
    const fileUid = await fileItem.getAttribute('data-uid');
    assert.ok(fileUid, 'У загруженного файла отсутствует UID');
    const renameInput = page.locator('#rename-input');
    await fileItem.locator('.btn-rename').press('Enter');
    await page.waitForFunction(() => document.activeElement?.id === 'rename-input');
    const renamedStem = `ajax-${stamp}-renamed`;
    await renameInput.fill(renamedStem);
    await renameInput.press('Enter');
    const renamedName = renamedStem + '.txt';
    const renamedItem = page.locator('.file-manager__item').filter({ has: page.getByText(renamedName, { exact: true }) });
    await renamedItem.waitFor();
    await page.locator('#modal-rename').waitFor({ state: 'hidden' });
    assert.equal(await renamedItem.locator('.btn-rename').evaluate(button => document.activeElement === button), true,
        'После переименования фокус не вернулся в карточку файла');
    assert.equal(await renamedItem.getAttribute('data-id'), fileId);
    assert.equal(await renamedItem.getAttribute('data-uid'), fileUid);
    assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker);
    // Внешний ключ читает только метаданные личного файла, без сессии и скачивания.
    const fileKeyContext = await browser.newContext({storageState: await page.context().storageState()});
    const fileKeyPage = await fileKeyContext.newPage();
    await fileKeyPage.goto(base + '/tasks/api-tokens/manage/');
    const fileKeyForm = fileKeyPage.locator('[data-token-create]');
    await fileKeyPage.getByText('Список подключений обновлён', {exact:true}).waitFor();
    await fileKeyForm.locator('[name="name"]').fill('Стенд: название личного файла');
    await fileKeyForm.locator('[name="scope"]').selectOption('files.metadata.read');
    const fileKeyCsrf = await fileKeyForm.locator('input[name="csrf_token"]').inputValue();
    const issuedFileKey = fileKeyPage.waitForResponse(resp => resp.request().method()==='POST'
        && new URL(resp.url()).pathname.replace(/\/$/,'').endsWith('/tasks/api-tokens'));
    await fileKeyForm.locator('button[type="submit"]').click();
    const fileKeyResponse = await issuedFileKey;
    assert.equal(fileKeyResponse.status(), 201);
    const {created: fileKey} = await fileKeyResponse.json();
    assert.equal(fileKey.scope, 'files.metadata.read');
    const fileExternal = base + '/api/v1/files/' + encodeURIComponent(fileUid);
    const fileAuth = {headers:{Authorization:'Bearer ' + fileKey.token}};
    const readFileExternal = async (status, url=fileExternal) => {
        const response = await fetch(url, fileAuth);
        assert.equal(response.status, status);
        assert.match(response.headers.get('cache-control') || '', /no-store/);
        return response.json();
    };
    assert.equal((await page.request.get(fileExternal)).status(), 401, 'Сессия не заменяет Bearer');
    assert.deepEqual(await readFileExternal(200), {api_version:'v1', uid:fileUid, title:renamedName});
    assert.deepEqual(await readFileExternal(404, base + '/api/v1/files/absent-' + stamp), {error:'not_found'});
    assert.equal((await readFileExternal(401, base + '/api/v1/notes/absent-' + stamp)).error, 'invalid_token');
    const fileAudit = await fileKeyPage.request.get(base + '/tasks/api-tokens/history/');
    assert.equal(fileAudit.status(),200);
    assert.ok((await fileAudit.json()).items.some(item => item.action==='files.metadata.read' && Number(item.status_code)===200));
    const revokeFileKey = await fileKeyPage.request.post(base + '/tasks/api-tokens/' + fileKey.id + '/revoke/', {
        headers:{'X-CSRF-Token':fileKeyCsrf},
    });
    assert.equal(revokeFileKey.status(),200);
    assert.equal((await readFileExternal(401)).error,'invalid_token');
    await fileKeyContext.close();

    await visit('search');
    await search.getByRole('searchbox').fill(`ajax-${stamp}`);
    await search.locator('[name="module"]').selectOption('files');
    await action(() => search.getByRole('button',{name:'Найти'}).click());
    const ownFile = search.locator('[data-search-result]').filter({hasText:renamedName});
    await ownFile.waitFor();
    const cardUrl = base + '/files/?file=' + encodeURIComponent(fileUid);
    assert.equal(new URL(await ownFile.getAttribute('href'),base).href,cardUrl);
    const autoFetch = [];
    const record = request => { if (request.url() === fileUrl) autoFetch.push(request.url()); };
    page.on('request', record);
    try {
        await action(() => ownFile.click());
        await page.waitForURL(cardUrl);
        await renamedItem.waitFor();
        assert.equal(await page.locator('.file-manager__item').count(),1);
        assert.deepEqual(autoFetch,[], 'Переход из поиска автоматически прочитал содержимое файла');
    } finally { page.off('request', record); }
    const downloaded = await page.evaluate(async url => {
        const response = await fetch(url, { credentials: 'same-origin' });
        return { status: response.status, text: await response.text(),
            noStore: /\bno-store\b/i.test(response.headers.get('Cache-Control') || '') };
    }, fileUrl);
    assert.deepEqual(downloaded, { status: 200, text: fileContent, noStore: true }, 'Файл не совпадает или допускает кэширование');
    assert.equal(await page.evaluate(() => window.ajaxDocumentMarker), marker);
    await visit('profile');
    const journalTrigger = page.getByRole('button', { name: 'Журнал автоматизации', exact: true });
    const journalLoads = await page.evaluate(() => window.ajaxLoads);
    const [journalResponse] = await Promise.all([
        page.waitForResponse(r => r.url() === base + '/api/automation/rules'),
        journalTrigger.press('Enter'),
    ]);
    assert.equal(journalResponse.status(), 200);
    const journal = page.getByRole('dialog', { name: 'Журнал автоматизации' });
    const checkRule = journal.getByRole('button', { name: 'Проверить правило', exact: true });
    const priorRules = (await journalResponse.json()).rules;
    const journalSelector = journal.getByLabel('Личное правило');
    if (priorRules.length === 0) {
        await journal.getByText('У вас пока нет личных правил.', { exact: true }).waitFor();
        assert.equal(await journalSelector.isDisabled(), true);
    } else {
        // A previous browser may have left its disabled test rule in this database.
        await journalSelector.locator('option').nth(priorRules.length).waitFor({ state: 'attached' });
        assert.equal(await journalSelector.locator('option').count(), priorRules.length + 1);
    }
    assert.equal(await journalSelector.inputValue(), '');
    assert.equal(await checkRule.isDisabled(), true);
    await page.keyboard.press('Escape');
    // During the closing animation the inert dialog is already absent from
    // role selectors, but the close handler has not yet restored focus.
    await page.locator('dialog.profile-automation-journal').waitFor({ state: 'detached' });
    assert.equal(await journalTrigger.evaluate(el => el === document.activeElement), true);
    assert.deepEqual(await page.evaluate(() => [window.ajaxDocumentMarker, window.ajaxLoads]), [marker, journalLoads],
        'Журнал личных операций не должен заменять страницу');
    const rulesUrl = base + '/api/automation/rules';
    const headers = { 'X-CSRF-Token': await page.locator('form[name="changeProfile"] input[name="csrf_token"]').inputValue() };
    const newRule = await page.request.post(rulesUrl, { headers, data: {
        event: 'calendar.reminder_due', action: 'tasks.complete_personal',
    } });
    assert.equal(newRule.status(), 201);
    const ruleId = String((await newRule.json()).rule.id);
    const checkUrl = rulesUrl + '/' + ruleId;
    try {
        await journalTrigger.press('Enter');
        await journal.getByLabel('Личное правило').selectOption(ruleId);
        const [checked] = await Promise.all([
            page.waitForResponse(r => r.url() === checkUrl && r.request().method() === 'GET'),
            checkRule.press('Enter'),
        ]);
        assert.equal(checked.status(), 200);
        assert.equal(checked.headers()['cache-control'], 'no-store');
        await journal.getByText('Компоненты правила доступны. Действие не запускалось.', { exact: true }).waitFor();
        assert.equal(await checkRule.evaluate(el => el === document.activeElement), true);
    } finally {
        const disabled = await page.request.post(checkUrl + '/disable', { headers });
        assert.equal(disabled.status(), 200);
    }
    await checkRule.press('Enter');
    await journal.getByText('Правило отключено.', { exact: true }).waitFor();
    const liveHistory = await page.request.get(checkUrl + '/history');
    assert.equal(liveHistory.status(), 200);
    assert.deepEqual((await liveHistory.json()).history.map(item => item.change), ['disabled', 'created']);
    await page.keyboard.press('Escape');
    await page.locator('dialog.profile-automation-journal').waitFor({ state: 'detached' });
    assert.equal(await journalTrigger.evaluate(el => el === document.activeElement), true);
    assert.deepEqual(await page.evaluate(() => [window.ajaxDocumentMarker, window.ajaxLoads]), [marker, journalLoads],
        'Проверка правила не должна заменять страницу');
    console.log('Profile rule check: live GET, updated status after disable, no navigation.');
    // Проверяем представление причин в существующем диалоге, без изменения реальных правил.
    const journalRules = '**/api/automation/rules';
    const journalOperations = '**/api/automation/rules/987/operations';
    const journalPreview = '**/api/automation/rules/987/preview';
    const journalHistory = '**/api/automation/rules/987/history*';
    let historyReads = 0;
    await page.route(journalHistory, route => {
      assert.equal(route.request().method(), 'GET');
      const before = new URL(route.request().url()).searchParams.get('before');
      historyReads++;
      assert.equal(before, historyReads === 1 ? null : '52');
      return route.fulfill({ json: { status: 'ok', next_before: before === null ? '52' : null, history: [
        { id: before === null ? '52' : '51', change: before === null ? 'disabled' : 'created',
          occurred_at: '2026-12-14 12:00:00.123456' },
      ] } });
    });
    let previewCount = 0;
    await page.route(journalPreview, route => {
      assert.equal(route.request().method(), 'GET');
      previewCount++;
      return route.fulfill({ json: { status: 'ok', preview: {
        would_execute: previewCount === 1, reason_code: previewCount === 1 ? null : 'version_conflict',
        event_id: '412', occurred_at_utc: '2026-12-14T12:00:00Z',
      } } });
    });
    await page.route(journalRules, route => route.fulfill({ json: {
      status: 'ok', rules: [{ id: 987, enabled: true, event: 'calendar.reminder_due', action: 'tasks.complete_personal' }],
      next_before: null,
    } }));
    await page.route(journalOperations, route => route.fulfill({ json: {
      status: 'ok', next_before: null, operations: [
        { id: '1', state: 'cancelled', attempts: 1, retry_at_utc: null, reason_code: 'access_revoked' },
        { id: '2', state: 'cancelled', attempts: 1, retry_at_utc: null, reason_code: 'version_conflict' },
        { id: '3', state: 'cancelled', attempts: 1, retry_at_utc: null, reason_code: 'rule_disabled' },
        { id: '4', state: 'cancelled', attempts: 1, retry_at_utc: null, reason_code: 'target_unavailable' },
        { id: '5', state: 'failed', attempts: 5, retry_at_utc: null, reason_code: 'retry_exhausted' },
        { id: '6', state: 'retry', attempts: 2, retry_at_utc: '2026-12-14T12:00:00Z', reason_code: 'temporary_failure' },
        { id: '7', state: 'cancelled', attempts: 1, retry_at_utc: null, reason_code: null },
        { id: '8', state: 'failed', attempts: 1, retry_at_utc: null, reason_code: 'private-sql-marker' },
        { id: '9', state: 'completed', attempts: 1, retry_at_utc: null, reason_code: 'version_conflict' },
      ],
    } }));
    try {
      await page.locator('[data-automation-journal]').click();
      const reasonJournal = page.getByRole('dialog', { name: 'Журнал автоматизации' });
      await reasonJournal.locator('select option[value="987"]').waitFor({ state: 'attached' });
      await reasonJournal.getByLabel('Личное правило').selectOption('987');
      const operations = reasonJournal.locator('[data-journal-operations] li');
      await operations.nth(8).waitFor({ state: 'visible', timeout: 5000 });
      for (const [index, label] of [
        [0, 'Необходимые полномочия отозваны'], [1, 'Версия задачи изменилась'],
        [2, 'Правило отключено'], [3, 'Личная задача недоступна'],
        [4, 'Исчерпано допустимое число попыток'], [5, 'Временный сбой'],
        [6, 'Причина не сохранена'], [7, 'Причина не сохранена'],
      ]) {
        if (!(await operations.nth(index).innerText()).includes(label)) throw new Error('Причина не отображена: ' + label);
      }
      const allText = await reasonJournal.innerText();
      if (allText.includes('private-sql-marker') || (await operations.nth(8).innerText()).includes('причина:')) {
        throw new Error('Неизвестный код или устаревшая причина успешной операции раскрыты');
      }
      const previewButton = reasonJournal.getByRole('button', { name: 'Тестовый прогон', exact: true });
      const previewStatus = reasonJournal.locator('[data-journal-preview-status]');
      await previewButton.click();
      await previewStatus.filter({ hasText: 'Проверка пройдена: задача может быть завершена.' }).waitFor();
      assert.match(await previewStatus.innerText(), /напоминание №412/);
      await previewButton.click();
      await previewStatus.filter({ hasText: 'Версия задачи изменилась' }).waitFor();
      assert.match(await previewStatus.innerText(), /Данные не изменены/);
      assert.equal(previewCount, 2);
      assert.equal(await operations.count(), 9);
      const history = reasonJournal.locator('[data-journal-history] li');
      await reasonJournal.getByRole('button', { name: 'Показать историю', exact: true }).click();
      await history.filter({ hasText: 'Правило отключено' }).waitFor();
      assert.match(await history.first().innerText(), /2026-12-14 12:00:00/);
      await reasonJournal.getByRole('button', { name: 'Более ранние изменения', exact: true }).click();
      await history.filter({ hasText: 'Правило создано' }).waitFor();
      assert.equal(await history.count(), 2);
      assert.equal(historyReads, 2);
      await reasonJournal.getByLabel('Личное правило').selectOption('');
      assert.equal(await history.count(), 0);
      assert.equal(await reasonJournal.getByRole('button', { name: 'Показать историю', exact: true }).isDisabled(), true);
      assert.equal(await previewButton.isDisabled(), true);
      assert.equal(await previewStatus.innerText(), '');
      await reasonJournal.getByRole('button', { name: 'Закрыть' }).click();
      await page.locator('dialog.profile-automation-journal').waitFor({ state: 'detached' });
      assert.deepEqual(await page.evaluate(() => [window.ajaxDocumentMarker, window.ajaxLoads]), [marker, journalLoads]);
    } finally {
      await page.unroute(journalRules);
      await page.unroute(journalOperations);
      await page.unroute(journalPreview);
      await page.unroute(journalHistory);
    }

    // Реальный маршрут использует проверку владельца, а не только подменённый ответ UI.
    {
    // Все семь пар проверяются в штатном диалоге, включая зависимый подбор.
    const builderRoute = /\/api\/automation\/rules(?:[/?].*)?$/;
    const eventId = '12345678-1234-1234-1234-123456789abc';
    const taskId = 'a'.repeat(32), folderId = 'b'.repeat(64), vehicleId = 'c'.repeat(32);
    const sharedTaskId = 'd'.repeat(32), visualBoardId = 'e'.repeat(32), visualCardId = 'f'.repeat(32);
    const builderChoices = {
        events:[{id:eventId,title:'Календарь'}],tasks:[{id:taskId,title:'Личная задача',status:'pending',version:3}],
        shared_tasks:[{id:sharedTaskId,title:'Общая задача',board_name:'Доска'}],
        recipients:[{id:'42',title:'Участник'}],folders:[{id:folderId,title:'Папка'}],
        vehicles:[{id:vehicleId,title:'Автомобиль'}],boards:[{id:visualBoardId,title:'Доска'}],
        cards:[{id:visualCardId,title:'Личная задача',task_uid:taskId,version:3,color:'yellow'}],
    };
    const template = {title:'Новая задача',description:'Описание',priority:'high'};
    const builderCases = [
        ['calendar.reminder_due','tasks.complete_personal','events',{calendar_event_uid:eventId,task_uid:taskId,expected_version:3}],
        ['calendar.reminder_due','tasks.create_personal','events',{calendar_event_uid:eventId,task_template:template}],
        ['tasks.personal_completed','tasks.create_personal','tasks',{source_task_uid:taskId,task_template:template}],
        ['tasks.board_completed','tasks.notify_board_member','shared_tasks',{source_task_uid:sharedTaskId,recipient_user_id:42}],
        ['files.personal_uploaded','tasks.create_personal','folders',{source_folder_uid:folderId,task_template:template}],
        ['auto.maintenance_due','tasks.create_personal','vehicles',{source_vehicle_uid:vehicleId,task_template:template}],
        ['boards.task_card_color_changed','tasks.complete_personal','boards',{source_board_uid:visualBoardId,
            source_object_uid:visualCardId,task_uid:taskId,color:'green',expected_version:3}],
    ];
    const savedBuilderRules = [];
    let builderWrites = 0, builderDisables = 0;
    await page.route(builderRoute, async route => {
        const url = new URL(route.request().url()), method = route.request().method();
        const kind = url.searchParams.get('choices');
        if (kind) {
            assert.equal(method,'GET');
            if(kind==='recipients')assert.equal(url.searchParams.get('parent'),sharedTaskId);
            if(kind==='cards')assert.equal(url.searchParams.get('parent'),visualBoardId);
            return route.fulfill({json:{status:'ok',items:builderChoices[kind],next_offset:null}});
        }
        if(url.pathname.endsWith('/disable')){
            assert.equal(method,'POST');
            builderDisables++;
            const item=savedBuilderRules.find(r=>url.pathname.endsWith('/'+r.id+'/disable'));
            item.enabled=false;item.valid=false;
            return route.fulfill({json:{status:'ok',rule:item}});
        }
        if(url.pathname.endsWith('/operations'))return route.fulfill({json:{status:'ok',operations:[],next_before:null}});
        if(method==='POST'){
            const input=route.request().postDataJSON();
            assert.deepEqual(input,{event:builderCases[builderWrites][0],action:builderCases[builderWrites][1],scenario:builderCases[builderWrites][3]});
            assert.ok(route.request().headers()['x-csrf-token']);
            const item={id:9000+builderWrites++,enabled:true,valid:true,...input};
            savedBuilderRules.push(item);
            return route.fulfill({status:201,json:{status:'ok',rule:item}});
        }
        return route.fulfill({json:{status:'ok',catalog:{events:[...new Set(builderCases.map(c=>c[0]))],
            actions:[...new Set(builderCases.map(c=>c[1]))],conditions:[]},rules:savedBuilderRules,next_before:null}});
    });
    try {
        await journalTrigger.press('Enter');
        await journal.getByText('Создать правило автоматизации',{exact:true}).click();
        const form=journal.locator('[data-builder-form]');
        for(const [event,action,kind,scenario] of builderCases){
            await form.locator('[data-builder-event]').selectOption(event);
            await form.locator('[data-builder-action]').selectOption(action);
            await form.locator('[name="source"]').selectOption(builderChoices[kind][0].id);
            if(scenario.task_template){
                await form.locator('[name="title"]').fill(template.title);
                await form.locator('[name="description"]').fill(template.description);
                await form.locator('[name="priority"]').selectOption(template.priority);
            }else if(kind==='shared_tasks')await form.locator('[name="recipient"]').selectOption('42');
            else if(kind==='boards')await form.locator('[name="card"]').selectOption(visualCardId);
            else await form.locator('[name="target"]').selectOption(taskId);
            await form.locator('[data-builder-save]').click();
            await form.getByText('Правило создано.',{exact:true}).waitFor();
            assert.equal(await journal.getByLabel('Личное правило').inputValue(),String(savedBuilderRules.at(-1).id));
            await journal.locator('[data-journal-disable]').click();
            await journal.locator('[data-journal-mutation-status]').filter({hasText:'Правило отключено.'}).waitFor();
        }
        assert.equal(builderWrites,7);assert.equal(builderDisables,7);
        await page.keyboard.press('Escape');
        await page.locator('dialog.profile-automation-journal').waitFor({state:'detached'});
        assert.deepEqual(await page.evaluate(()=>[window.ajaxDocumentMarker,window.ajaxLoads]),[marker,journalLoads]);
    } finally { await page.unroute(builderRoute); }
    console.log('Profile automation builder: seven scenario payloads, AJAX creation and disable.');

    }
    const unavailablePreview = await page.request.get(base + '/api/automation/rules/2147483647/preview');
    assert.equal(unavailablePreview.status(), 404);
    assert.match(unavailablePreview.headers()['cache-control'] || '', /no-store/);
    const unavailableHistory = await page.request.get(base + '/api/automation/rules/2147483647/history');
    assert.equal(unavailableHistory.status(), 404);
    assert.match(unavailableHistory.headers()['cache-control'] || '', /no-store/);
    const invalidHistory = await page.request.get(base + '/api/automation/rules/1/history?before=0');
    assert.equal(invalidHistory.status(), 422);
    const invalidPreview = await page.request.get(base + '/api/automation/rules/1/preview?event_id=0');
    assert.equal(invalidPreview.status(), 422);
    await page.locator('.profile__edit_user-info').click();
    const profileName = 'AjaxUpdated' + stamp;
    await page.locator('#user-name').fill(profileName);
    await action(() => page.locator('form[name="changeProfile"] button[type="submit"]').click());
    await page.getByText(profileName, { exact: false }).first().waitFor();
    await visit('admin');
    await action(() => page.locator('.sidebar__utility[href*="/admin/settings"]').click());
    await page.locator('#max_upload_mb').fill('12');
    await action(() => page.getByRole('button', { name: 'Сохранить лимит загрузки', exact: true }).click());
    assert.equal(await page.locator('#max_upload_mb').inputValue(), '12');
    for (const key of ['messenger', 'tasks', 'messenger', 'notes', 'home', 'calendar', 'profile']) await visit(key);
    assert.equal(await page.evaluate(() => Object.keys(sessionStorage).some(key =>
        key.startsWith('wspace:messenger-dialogs:v1:') || key.startsWith('wspace:messenger-active:v1:'))), false,
        'Приватный кэш Messenger сохранён повторно');
    // К10.2: настоящие IndexedDB и Web Crypto, без подключения предметных редакторов.
    const vaultPass = 'Проверочная локальная фраза 2026';
    const vaultTaskUid = 'a'.repeat(32), vaultNoteUid = 'b'.repeat(32);
    const vaultTask = {version:1,title:'PRIVATE_TASK_VAULT',description:null,priority:'medium',due_date:null,status:'pending'};
    const vaultNote = {revision:'c'.repeat(64),notename:'PRIVATE_NOTE_VAULT',content:'PRIVATE_BODY_VAULT'};
    const vaultScopeRoute = '**/api/offline/session';
    await page.waitForFunction(() => !!window.wspace?.offlineVault);
    assert.deepEqual(await page.evaluate(() => wspace.offlineVault.status()),{enabled:false,unlocked:false});
    await page.evaluate(async ({pass,taskUid,noteUid,task,note}) => {
        await wspace.offlineVault.enable(pass);
        await wspace.offlineVault.put('tasks',taskUid,task);
        await wspace.offlineVault.put('notes',noteUid,note);
    },{pass:vaultPass,taskUid:vaultTaskUid,noteUid:vaultNoteUid,task:vaultTask,note:vaultNote});
    assert.deepEqual(await page.evaluate(uid=>wspace.offlineVault.get('notes',uid),vaultNoteUid),vaultNote);
    const rawVault = await page.evaluate(path => new Promise((resolve,reject) => {
        const open = indexedDB.open('notes-offline-v1:' + path);
        open.onerror = () => reject(open.error);
        open.onsuccess = () => {
            const db=open.result, query=db.transaction('vault').objectStore('vault').get('head');
            query.onerror=()=>{db.close();reject(query.error);};
            query.onsuccess=()=>{
                const head=query.result;
                resolve({fields:Object.keys(head).sort(),raw:new TextDecoder().decode(head.ciphertext),
                    salt:head.salt.length,iv:head.iv.length});
                db.close();
            };
        };
    }),new URL(base).pathname.replace(/\/+$/,''));
    assert.deepEqual(rawVault.fields,['ciphertext','generation','iv','salt','scope','version']);
    assert.equal(rawVault.salt,16);assert.equal(rawVault.iv,12);
    assert.ok(!rawVault.raw.includes('PRIVATE_')&&!rawVault.raw.includes(vaultNoteUid));
    const vaultFailures = await page.evaluate(async ({taskUid,noteUid,task,note}) => {
        const attempt=async fn=>{try{await fn();return 'unexpected';}catch(error){return error.code;}};
        return [
            await attempt(()=>wspace.offlineVault.put('files',taskUid,task)),
            await attempt(()=>wspace.offlineVault.put('tasks',taskUid,{...task,owner:123})),
            await attempt(()=>wspace.offlineVault.put('notes',noteUid,{...note,content:'x'.repeat(10*1024*1024)})),
        ];
    },{taskUid:vaultTaskUid,noteUid:vaultNoteUid,task:vaultTask,note:vaultNote});
    assert.deepEqual(vaultFailures,['record','record','quota']);
    assert.deepEqual(await page.evaluate(uid=>wspace.offlineVault.get('notes',uid),vaultNoteUid),vaultNote);
    await page.evaluate(async ({task})=>{
        for(let i=0;i<48;i++)await wspace.offlineVault.put('tasks',i.toString(16).padStart(32,'0'),task);
    },{task:vaultTask});
    assert.equal(await page.evaluate(async task=>{try{await wspace.offlineVault.put('tasks','f'.repeat(32),task);return false;}catch(e){return e.code==='quota';}},vaultTask),true);
    // Синтетические снимки К10.2: после перезапуска требуется свежий предметный допуск.
    const vaultSnapshotRoute = '**/api/offline/{tasks,notes}/*';
    await context.route(vaultSnapshotRoute,route=>route.fulfill({json:{success:true,
        scope:route.request().headers()['x-offline-scope'],
        current:route.request().url().includes('/tasks/')?vaultTask:vaultNote}}));
    await page.reload();
    await page.waitForFunction(()=>!!window.wspace?.offlineVault);
    assert.deepEqual(await page.evaluate(()=>wspace.offlineVault.status()),{enabled:true,unlocked:false});
    await page.route(vaultScopeRoute,route=>route.abort('connectionreset'));
    try {
        assert.equal(await page.evaluate(async pass=>{try{await wspace.offlineVault.unlock(pass);return false;}catch(_){return true;}},vaultPass),true);
        assert.deepEqual(await page.evaluate(()=>wspace.offlineVault.status()),{enabled:true,unlocked:false});
    } finally { await page.unroute(vaultScopeRoute); }
    assert.equal(await page.evaluate(async()=>{try{await wspace.offlineVault.unlock('Неверная локальная фраза');return false;}catch(e){return e.code==='decrypt';}}),true);
    await page.evaluate(pass=>wspace.offlineVault.unlock(pass),vaultPass);
    assert.deepEqual(await page.evaluate(uid=>wspace.offlineVault.get('tasks',uid),vaultTaskUid),vaultTask);
    await page.route(vaultScopeRoute,route=>route.abort('connectionreset'));
    try {
        await page.evaluate(({uid,task})=>wspace.offlineVault.put('tasks',uid,{...task,status:'completed'}),{uid:vaultTaskUid,task:vaultTask});
        assert.equal(await page.evaluate(async uid=>(await wspace.offlineVault.get('tasks',uid)).status,vaultTaskUid),'completed');
    } finally { await page.unroute(vaultScopeRoute); }
    assert.deepEqual(await page.evaluate(async()=>{
        const original=Date.now, now=original();
        try {Date.now=()=>now+3600001;return await wspace.offlineVault.status();}
        finally{Date.now=original;}
    }),{enabled:true,unlocked:false});
    await page.evaluate(pass=>wspace.offlineVault.unlock(pass),vaultPass);
    const vaultTab=await context.newPage();
    try {
        await vaultTab.goto(base+'/');
        await vaultTab.waitForFunction(()=>!!window.wspace?.offlineVault);
        await vaultTab.evaluate(pass=>wspace.offlineVault.unlock(pass),vaultPass);
        assert.deepEqual(await vaultTab.evaluate(uid=>wspace.offlineVault.get('notes',uid),vaultNoteUid),vaultNote);
        await page.evaluate(()=>wspace.offlineVault.clear());
        await waitForOfflineState(vaultTab, async()=>{const state=await wspace.offlineVault.status();return !state.enabled&&!state.unlocked;});
    } finally {await vaultTab.close();await context.unroute(vaultSnapshotRoute);}
    await page.bringToFront();
    // Имитируем подтверждённую смену области без изменения серверного аккаунта.
    await page.route(vaultScopeRoute,route=>route.fulfill({json:{status:'ok',scope:'e'.repeat(64)}}));
    try {
        await page.evaluate(async ({pass,uid,note})=>{
            await wspace.offlineVault.enable(pass);
            await wspace.offlineVault.put('notes',uid,note);
        },{pass:vaultPass,uid:vaultNoteUid,note:vaultNote});
    } finally {await page.unroute(vaultScopeRoute);}
    assert.equal(await page.evaluate(()=>wspace.offlineVault.verifySession()),false);
    assert.deepEqual(await page.evaluate(()=>wspace.offlineVault.status()),{enabled:false,unlocked:false});
    // Следующий штатный выход должен удалить и новую локальную копию.
    await page.evaluate(async ({pass,uid,note})=>{
        await wspace.offlineVault.enable(pass);
        await wspace.offlineVault.put('notes',uid,note);
    },{pass:vaultPass,uid:vaultNoteUid,note:vaultNote});
    page.once('dialog',dialog=>dialog.accept());
    console.log('Offline vault: encryption, allowlist, limits, reload, lock, cross-tab and session isolation OK.');
    // Старые копии могли остаться от предыдущей версии в этом же браузере.
    // Проверяем очистку именно при штатном выходе, не очищая весь origin.
    await page.evaluate(path => {
        localStorage.setItem('workspace.note.draft:' + path, 'Старый приватный черновик');
        sessionStorage.setItem('wspace:messenger-dialogs:v1:legacy', 'Старый приватный список');
        sessionStorage.setItem('wspace:messenger-active:v1:legacy', 'Старый приватный диалог');
    }, legacyDraft);
    await Promise.all([
        page.waitForURL(url => url.pathname.includes('/auth/login')),
        page.locator('.navbar__logout-form button[type="submit"]').click(),
    ]);
    await page.locator('#login').waitFor();
    await waitForOfflineState(page, async()=>{const state=await wspace.offlineVault.status();return !state.enabled&&!state.unlocked;});
    assert.deepEqual(await page.evaluate(path => [
        localStorage.getItem('workspace.note.draft:' + path),
        sessionStorage.getItem('wspace:messenger-dialogs:v1:legacy'),
        sessionStorage.getItem('wspace:messenger-active:v1:legacy'),
        localStorage.getItem('unrelated-fixture-preference')
    ], legacyDraft), [null,null,null,'keep'], 'Выход оставил приватные копии или удалил посторонние настройки');
    const revoked = await page.evaluate(async ({ url, expected }) => {
        const response = await fetch(url, { credentials: 'same-origin' });
        const text = await response.text();
        return { denied: [401,403,404].includes(response.status) || (response.redirected && new URL(response.url).pathname.includes('/auth/login')),
            leaked: text.includes(expected), cacheEmpty: (await caches.keys()).length === 0 };
    }, { url: fileUrl, expected: fileContent });
    assert.deepEqual(revoked, { denied: true, leaked: false, cacheEmpty: true }, 'Приватный файл доступен после выхода или остался в CacheStorage');
    assert.deepEqual(errors, []);
    console.log('PWA storage/logout: ' + (channel || executablePath || 'chromium') + ' — OK');
    console.log('AJAX lifecycle OK: ' + (channel || executablePath || 'chromium') + ' ' + browser.version() + '; ' + process.platform);
    }
} finally {
    await browser.close();
}
