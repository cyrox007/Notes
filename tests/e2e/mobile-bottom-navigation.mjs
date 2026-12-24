import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFileSync, mkdirSync } from 'node:fs';
import path from 'node:path';

const { chromium } = createRequire(import.meta.url)('playwright');
const php = process.env.E2E_PHP_BINARY || 'php';
const base = '/workspace';
const routes = {
    '': ['main', 'home'], 'notes': ['notes', 'notes'], 'tasks': ['tasks', 'tasks'],
    'calendar': ['calendar', 'calendar'], 'search': ['workspace_search', 'search'],
    'boards': ['boards', 'boards'], 'workspaces': ['workspaces', 'workspaces'], 'auto': ['auto_vehicles_page', 'auto'],
    'files': ['files', 'files'], 'messenger': ['messenger', 'messenger'], 'profile': ['profile', 'profile'],
    'admin': ['adminpanel', 'admin'],
};
const styles = [
    'app/views/core/common.css', 'app/views/^shared/sidebar/style.css',
    'app/views/^shared/header/style.css', 'app/views/^shared/footer/style.css', 'assets/css/workspace.css',
    'assets/font-awesome/css/font-awesome.min.css'
];
const messengerStyles = ['modules/messenger/views/style.css', 'modules/messenger/views/visual-refresh.css', 'modules/messenger/views/e2ee.css'];
const scripts = ['assets/js/page-runtime.js', 'assets/js/common.js', 'assets/js/feedback.js', 'assets/js/navigation.js'];
const allowed = new Set([...styles, ...messengerStyles, ...scripts]);
const e2eePanel=readFileSync('modules/messenger/views/index.php','utf8').match(/<section class="messenger-e2ee-panel"[\s\S]*?<\/section>/)[0];
const shell = (route, limited) => execFileSync(php, ['tests/fixtures/mobile-bottom-navigation.php', route, limited?'limited':'full'], {encoding:'utf8'});
const templates = new Map();
for (const [route] of Object.values(routes)) for (const limited of [false,true]) templates.set(route+limited, shell(route,limited));
let restricted = false, documents = 0, requests = 0;
const server = createServer((req,res) => {
    const url = new URL(req.url,'http://localhost');
    const file = decodeURIComponent(url.pathname.slice(base.length+1));
    if (allowed.has(file)) {
        res.setHeader('Content-Type', file.endsWith('.js')?'application/javascript':'text/css');
        res.end(readFileSync(file)); return;
    }
    if (/^assets\/font-awesome\/fonts\/fontawesome-webfont\.(woff2?|ttf)$/.test(file)) {
        res.setHeader('Content-Type','font/'+file.split('.').pop());res.end(readFileSync(file));return;
    }
    if (file==='assets/img/workspace-brand-mark.svg') {
        res.setHeader('Content-Type','image/svg+xml');res.end(readFileSync(file));return;
    }
    if (!url.pathname.startsWith(base+'/')) {res.writeHead(404);res.end();return;}
    const key = file.split('/')[0];
    const route = routes[key];
    if (!route) {res.writeHead(404);res.end();return;}
    const [routeName,section] = route;
    if (restricted && ['notes','boards','auto','messenger','admin'].includes(section)) {res.writeHead(403);res.end();return;}
    requests++;
    if (req.headers['sec-fetch-dest']==='document') documents++;
    const messenger = section==='messenger';
    const protectedChat=messenger&&url.searchParams.has('protected');
    const nonce='mobile-nav-fixture-nonce';
    // Не воспроизводим приложение: server-rendered sidebar, реальные CSS и
    // runtime, тестовые маршруты/контент; сохранность ACL проверяет installed CI.
    res.writeHead(200,{'Content-Type':'text/html; charset=utf-8',
        'Content-Security-Policy':`default-src 'self'; script-src 'self' 'nonce-${nonce}'${messenger?" 'wasm-unsafe-eval'":''}; style-src 'self'; img-src 'self'; connect-src 'self'`});
    res.end(`<!doctype html><html lang="ru"><head><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>${section}</title>
      ${styles.map(f=>`<link rel="stylesheet" href="${base}/${f}">`).join('')}
      ${messenger?messengerStyles.map(f=>`<link rel="stylesheet" href="${base}/${f}" data-workspace-module-style>`).join(''):''}
      <script nonce="${nonce}" data-workspace-runtime>window.wspaceRuntime={basePath:'/workspace'};window.fixtureDocument=window.fixtureDocument||crypto.randomUUID();</script>
      ${scripts.map(f=>`<script defer src="${base}/${f}"></script>`).join('')}</head>
      <body data-workspace-section="${section}"${messenger?' class="workspace-viewport workspace-viewport--messenger"':''}>
      <div class="wrapper">${templates.get(routeName+restricted)}
        <div class="wrapper__content"><header class="navbar"><button class="navbar__menu-button" data-sidebar-toggle aria-controls="workspaceSidebar" aria-expanded="false">Меню</button><span>Workspace Organizer</span></header>
          <main id="main-content" class="content-wrapper" tabindex="-1">
          ${messenger?`<div class="messenger-app messenger-app--chat-open" id="messenger-app"${protectedChat?' data-e2ee-active="true"':''}><aside class="messenger-list">Диалоги</aside><section class="messenger-chat"><div class="messenger-chat__active"><header class="messenger-chat__header">Тестовый диалог</header>${protectedChat?e2eePanel:''}<div class="messenger-messages"></div><form class="messenger-composer"><textarea id="fixture-composer" aria-label="Сообщение">Черновик</textarea><button type="button" id="fixture-send">Отправить</button></form></div></section></div>`:
          `<section><h1>${section}</h1><form><label>Тестовый текст <textarea id="fixture-field">Содержимое</textarea></label><p>Форма и текущий контекст</p><button type="button" id="fixture-save">Сохранить</button></form></section>`}
          </main><footer class="main-footer">Последний элемент</footer></div></div>
          <template id="csrf-token-template"><input name="csrf_token" value="synthetic"></template></body></html>`);
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin=`http://127.0.0.1:${server.address().port}${base}`;
const browser=await chromium.launch({headless:true,...(process.env.E2E_CHROMIUM_PATH?{executablePath:process.env.E2E_CHROMIUM_PATH}:{})});
const navSelector='[data-mobile-bottom-nav]';
const primary=['home','notes','tasks','calendar'];
const metrics=[];
async function active(page,key) {
    await page.waitForFunction(key=>{
        const nav=document.querySelector('[data-mobile-bottom-nav]');
        const active=nav?.querySelectorAll('[aria-current]');
        return active?.length===1&&(active[0].dataset.mobileNavKey===key||key==='more'&&active[0].classList.contains('workspace-mobile-nav__more'));
    },key);
}
async function layout(page,width){
    const data=await page.evaluate(()=>{
        const nav=document.querySelector('[data-mobile-bottom-nav]'),box=nav.getBoundingClientRect();
        return {viewport:innerWidth,scroll:document.documentElement.scrollWidth,clientWidth:document.documentElement.clientWidth,visualWidth:visualViewport.width,navWidth:box.width,
            navTop:box.top,navBottom:box.bottom,windowHeight:innerHeight,
            items:[...nav.children].map(el=>({height:el.getBoundingClientRect().height,width:el.getBoundingClientRect().width,
                text:el.querySelector('.workspace-mobile-nav__label')?.scrollWidth||0})),
            reserve:parseFloat(getComputedStyle(document.querySelector('.wrapper__content')).paddingBottom)||0};
    });
    assert.ok(data.scroll<=width,JSON.stringify(data));
    assert.equal(data.viewport,width,JSON.stringify(data));
    assert.ok(data.visualWidth<=width,JSON.stringify(data));
    if(width<=900) {
        assert.equal(Math.round(data.navWidth),width);
        assert.ok(Math.abs(data.navBottom-data.windowHeight)<=1,JSON.stringify(data));
        assert.ok(data.items.every(i=>i.height>=44&&i.text<=i.width),JSON.stringify(data));
        assert.ok(data.reserve>=60,JSON.stringify(data));
    } else {assert.equal(data.navWidth,0);assert.equal(data.reserve,0);}
    return data;
}
try {
    for(const theme of ['light','dark']) for(const width of [320,360,390,1440]){
        restricted=false;
        const reduced=!(theme==='light'&&width===390);
        const context=await browser.newContext({viewport:{width,height:width<900?820:900},reducedMotion:reduced?'reduce':'no-preference',hasTouch:width<900,isMobile:width<900});
        const page=await context.newPage();
        const errors=[];
        page.on('pageerror',error=>errors.push(error.message));
        await page.goto(origin+'/');
        await page.waitForFunction(()=>document.documentElement.classList.contains('workspace-mobile-nav-ready')&&!!window.wspace?.navigation);
        await page.evaluate(theme=>document.documentElement.dataset.theme=theme,theme);
        await page.evaluate(()=>document.fonts.ready);
        const nav=page.locator(navSelector), more=nav.locator('.workspace-mobile-nav__more');
        const sidebar=page.locator('#workspaceSidebar');
        const data=await layout(page,width);
        assert.equal(await nav.isVisible(),width<900);
        for(const key of primary) assert.equal(await sidebar.locator(`[data-nav-key="${key}"]`).count(),1);
        if(width<900){
            assert.deepEqual(await nav.locator('[data-mobile-nav-key]').evaluateAll(links=>links.map(l=>l.dataset.mobileNavKey)),primary);
            assert.equal(await page.locator('.navbar__menu-button').isVisible(),false);
            const duration=await sidebar.evaluate(el=>parseFloat(getComputedStyle(el).transitionDuration));
            assert.ok(reduced?duration<0.001:duration>=0.15,JSON.stringify({reduced,duration}));
            await active(page,'home');
            const contrast=await page.evaluate(()=>{
                const current=document.querySelector('[data-mobile-nav-key="home"]');
                const style=getComputedStyle(current);
                const luminance=color=>{
                    const c=color.match(/[\d.]+/g).slice(0,3).map(value=>Number(value)/255)
                        .map(v=>v<=.04045?v/12.92:Math.pow((v+.055)/1.055,2.4));
                    return .2126*c[0]+.7152*c[1]+.0722*c[2];
                };
                const fg=luminance(style.color),bg=luminance(style.backgroundColor);
                return (Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05);
            });
            assert.ok(contrast>=4.5, 'Контраст активного пункта: '+contrast);
            const marker=await page.evaluate(()=>window.fixtureDocument);
            await nav.locator('[data-mobile-nav-key="notes"]').click();
            await page.waitForURL(origin+'/notes/');
            await active(page,'notes');
            assert.equal(await page.evaluate(()=>window.fixtureDocument),marker);
            await nav.locator('[data-mobile-nav-key="calendar"]').click();
            await page.waitForURL(origin+'/calendar/');
            await active(page,'calendar');
            await page.goBack();await active(page,'notes');
            await page.goForward();await active(page,'calendar');
            assert.equal(await page.evaluate(()=>window.fixtureDocument),marker);
            const before=page.url(),length=await page.evaluate(()=>history.length);
            await more.focus();await page.keyboard.press('Enter');
            await sidebar.waitFor({state:'visible'});
            await page.waitForFunction(()=>document.querySelector('#workspaceSidebar').getAttribute('aria-modal')==='true');
            assert.equal(page.url(),before);
            assert.equal(await page.evaluate(()=>history.length),length);
            assert.equal(await sidebar.locator('[data-nav-key="tasks"]').isVisible(),false);
            assert.equal(await sidebar.locator('[data-nav-key="files"]').isVisible(),true);
            const focused=await page.evaluate(()=>document.getElementById('workspaceSidebar').contains(document.activeElement));
            assert.equal(focused,true);
            await sidebar.locator('.sidebar__collapse').focus();await page.keyboard.press('Tab');
            assert.equal(await page.evaluate(()=>document.activeElement.className), 'sidebar__brand');
            await page.keyboard.press('Shift+Tab');
            assert.ok(await sidebar.locator('.sidebar__collapse').evaluate(el=>el===document.activeElement));
            await page.keyboard.press('Escape');
            assert.equal(await more.getAttribute('aria-expanded'),'false');
            assert.ok(await more.evaluate(el=>el===document.activeElement));
            assert.equal(await sidebar.evaluate(el=>el.inert),true);
            // Одно обновление действующего источника unread, никаких новых fetch.
            const prior=requests;
            await page.evaluate(()=>{const badge=document.getElementById('messenger-unread-badge');badge.textContent='3';badge.setAttribute('aria-label','Непрочитанных сообщений: 3');badge.hidden=false;});
            await page.waitForFunction(()=>document.querySelector('[data-mobile-nav-unread]').textContent==='3');
            assert.match(await more.getAttribute('aria-label'),/3/);
            assert.equal(requests,prior);
            // Никакой отдельной записи истории для открытой панели.
            await more.click();await page.goBack();await active(page,'notes');
            assert.equal(await more.getAttribute('aria-expanded'),'false');
            await page.goForward();await active(page,'calendar');
            await more.click();
            await sidebar.locator('[data-nav-key="workspaces"]').click();
            await page.waitForURL(origin+'/workspaces/');
            await active(page,'more');
            assert.equal(await page.evaluate(()=>window.fixtureDocument),marker);
            assert.equal(await more.getAttribute('aria-expanded'),'false');
            await page.evaluate(url=>wspace.navigation.visit(url),origin+'/workspaces/synthetic/');
            await page.waitForURL(origin+'/workspaces/synthetic/');await active(page,'more');
            await more.click();
            await sidebar.locator('[data-nav-key="messenger"]').click();
            await page.waitForURL(origin+'/messenger/');
            await page.waitForFunction(()=>!!window.wspace?.navigation);
            await active(page,'more');
            assert.notEqual(await page.evaluate(()=>window.fixtureDocument),marker);
            const messengerDoc=await page.evaluate(()=>window.fixtureDocument);
            const composer=page.locator('.messenger-composer');
            const composerRect=await composer.boundingBox(), dock=await nav.boundingBox();
            assert.ok(composerRect&&dock&&composerRect.y+composerRect.height<=dock.y+1,JSON.stringify({composerRect,dock}));
            await page.locator('#fixture-composer').focus();
            await page.setViewportSize({width,height:520});
            await page.waitForFunction(()=>document.documentElement.classList.contains('workspace-mobile-keyboard'));
            assert.equal(await nav.isVisible(),false);
            assert.equal(await page.locator('#fixture-composer').inputValue(),'Черновик');
            const keyboardComposer=await composer.boundingBox();
            assert.ok(keyboardComposer&&keyboardComposer.y+keyboardComposer.height<=521,JSON.stringify(keyboardComposer));
            await page.setViewportSize({width,height:820});
            await page.locator('#fixture-composer').blur();
            await nav.waitFor({state:'visible'});
            await nav.locator('[data-mobile-nav-key="home"]').click();
            await page.waitForURL(origin+'/');
            await page.waitForFunction(()=>!!window.wspace?.navigation);
            await active(page,'home');
            assert.notEqual(await page.evaluate(()=>window.fixtureDocument),messengerDoc);
            // Та же реальная E2EE-разметка, что проверяет #863, в пределах
            // зарезервированного viewport. Ключи и сообщения синтетические.
            await page.goto(origin+'/messenger/?protected=1');
            await page.waitForFunction(()=>!!window.wspace?.navigation);
            await page.evaluate(()=>{
                const $=id=>document.getElementById(id);
                $('messenger-e2ee-panel').hidden=false;
                $('messenger-e2ee-setup').hidden=true;
                $('messenger-e2ee-keys').hidden=false;
                $('messenger-e2ee-keys').open=false;
                $('messenger-e2ee-keys-state').textContent='Сверено локально';
                $('messenger-e2ee-status').textContent='Тестовое устройство подготовлено';
                $('messenger-e2ee-input').disabled=false;
                $('messenger-e2ee-send').disabled=false;
                $('messenger-e2ee-input').value='Синтетический черновик';
            });
            const e2eeInput=page.locator('#messenger-e2ee-input');
            await e2eeInput.scrollIntoViewIfNeeded();
            const inputRect=await e2eeInput.boundingBox(), e2eeDock=await nav.boundingBox();
            assert.ok(inputRect&&e2eeDock&&inputRect.y+inputRect.height<=e2eeDock.y+1,JSON.stringify({inputRect,e2eeDock}));
            assert.equal(await page.locator('.messenger-composer').isVisible(),false);
            await e2eeInput.focus();await page.setViewportSize({width,height:520});
            await page.waitForFunction(()=>document.documentElement.classList.contains('workspace-mobile-keyboard'));
            assert.equal(await nav.isVisible(),false);
            await e2eeInput.scrollIntoViewIfNeeded();
            const encryptedKeyboard=await e2eeInput.boundingBox();
            assert.ok(encryptedKeyboard&&encryptedKeyboard.y+encryptedKeyboard.height<=521,JSON.stringify(encryptedKeyboard));
            assert.equal(await e2eeInput.inputValue(),'Синтетический черновик');
            await page.setViewportSize({width,height:820});await e2eeInput.blur();
            await nav.waitFor({state:'visible'});
            await nav.locator('[data-mobile-nav-key="home"]').click();await page.waitForURL(origin+'/');await active(page,'home');
            if(process.env.E2E_LAYOUT_ARTIFACTS) {
                mkdirSync(process.env.E2E_LAYOUT_ARTIFACTS,{recursive:true});
                await page.evaluate(theme=>document.documentElement.dataset.theme=theme,theme);
                await page.screenshot({path:path.join(process.env.E2E_LAYOUT_ARTIFACTS,`bottom-nav-${theme}-${width}.png`)});
                await more.click();await page.waitForFunction(()=>document.getElementById('workspaceSidebar').getBoundingClientRect().x>=-0.5);await page.screenshot({path:path.join(process.env.E2E_LAYOUT_ARTIFACTS,`more-${theme}-${width}.png`)});
                await page.keyboard.press('Escape');
            }
            // Следующий HTTP ответ изменил список разрешённых модулей.
            if(width===390 && theme==='light'){
                restricted=true;const old=await page.evaluate(()=>window.fixtureDocument);
                await nav.locator('[data-mobile-nav-key="tasks"]').click();
                await page.waitForURL(origin+'/tasks/');
                await page.waitForFunction(()=>!!window.wspace?.navigation);
                await active(page,'tasks');
                assert.notEqual(await page.evaluate(()=>window.fixtureDocument),old);
                assert.equal(await nav.locator('[data-mobile-nav-key="notes"]').count(),0);
                for(const key of ['notes','boards','auto','messenger','admin']) assert.equal(await sidebar.locator(`[data-nav-key="${key}"]`).count(),0);
                assert.equal(await nav.locator('[data-mobile-nav-unread]').isVisible(),false);
                await more.click();assert.equal(await sidebar.locator('[data-nav-key="profile"]').isVisible(),true);
                await page.keyboard.press('Escape');
            }
        } else {
            assert.equal(await sidebar.locator('[data-nav-key="notes"]').isVisible(),true);
            assert.equal(await sidebar.evaluate(el=>el.inert),false);
            await sidebar.locator('[data-sidebar-toggle]').click();
            assert.ok(await sidebar.evaluate(el=>el.classList.contains('sidebar--collapsed')));
            await sidebar.locator('[data-sidebar-toggle]').click();
            assert.equal(await sidebar.evaluate(el=>el.classList.contains('sidebar--collapsed')),false);
            if(process.env.E2E_LAYOUT_ARTIFACTS)await page.screenshot({path:path.join(process.env.E2E_LAYOUT_ARTIFACTS,`desktop-${theme}-${width}.png`)});
        }
        assert.deepEqual(errors,[]);
        metrics.push({theme,width,...data});
        console.log('Mobile bottom navigation PASS',theme,width,JSON.stringify(data));
        await context.close();
    }
    assert.ok(documents>0);
    if(process.env.E2E_LAYOUT_ARTIFACTS)mkdirSync(process.env.E2E_LAYOUT_ARTIFACTS,{recursive:true});
}finally{await browser.close();await new Promise(resolve=>server.close(resolve));}
