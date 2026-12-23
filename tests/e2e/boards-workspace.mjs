import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium, firefox } = createRequire(import.meta.url)('playwright');
const engine = process.env.E2E_BOARDS_BROWSER || 'chromium';
assert.ok(['chromium','firefox'].includes(engine));
const root = fileURLToPath(new URL('../../', import.meta.url));
const template = execFileSync(process.env.E2E_PHP || 'php', [join(root,'tests/e2e/fixtures/boards-workspace.php')]);
const css = [
    '/assets/css/workspace.css',
    '/app/views/core/common.css',
    '/app/views/footer.css',
    '/modules/boards/assets/viewport.css',
];
const assets = new Map(await Promise.all(css.map(async path => [
    path, await readFile(join(root,path === '/app/views/footer.css' ? 'app/views/^shared/footer/style.css' : path.slice(1))),
])));
const program = await readFile(join(root,'modules/boards/assets/boards.js'), 'utf8');
const server = createServer((request,response) => {
    const path = new URL(request.url,'http://127.0.0.1').pathname;
    if (path === '/boards/') {
        response.writeHead(200,{'Content-Type':'text/html; charset=utf-8'}).end(template);
    } else if (assets.has(path)) {
        response.writeHead(200,{'Content-Type':'text/css'}).end(assets.get(path));
    } else {
        response.writeHead(404).end();
    }
});
await new Promise((resolve,reject) => server.once('error',reject).listen(0,'127.0.0.1',resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
const boardId = 'a'.repeat(32);
const objects = [{uid:'b'.repeat(32),type:'sticky',x:110,y:95,width:170,height:90,rotation:0,color:'yellow',text:'Исходный стикер'}];
const paletteFixture = {uid:boardId,title:'Тестовая доска',state:'active',version:1,access_role:'owner',objects,members:[],invitations:[]};
let browser;
try {
    browser = await (engine === 'firefox' ? firefox : chromium).launch(engine === 'firefox' ? {} : {executablePath:process.env.E2E_CHROMIUM_PATH});
    for (const [width, height] of [[320,600],[390,844],[844,390],[768,1024],[1366,768],[1440,900]]) {
        const page = await browser.newPage({viewport:{width,height},reducedMotion:width===390?'reduce':'no-preference'});
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror',error=>errors.push(error.message));
        const board = structuredClone(paletteFixture);
        let release, releaseSave, rejectOpen = false, writes = 0;
        let saveGate = new Promise(resolve=>{ releaseSave = resolve; });
        let gate = new Promise(resolve=>{ release = resolve; });
        await page.route('**/api/**',async route=>{
            const name = new URL(route.request().url()).pathname.split('/').at(-1);
            let result;
            if (name==='boards_list') result={items:[board],page:1,has_more:false};
            else if (name==='boards_invitations') result={items:[],page:1,has_more:false};
            else if (name==='boards_show') {
                await gate;
                if (rejectOpen) return route.fulfill({status:503,json:{message:'Доска пока недоступна.'}});
                result=board;
            } else if (name==='boards_command') {
                assert.equal(route.request().method(),'POST');
                writes++;
                await saveGate;
                const payload=route.request().postDataJSON();
                assert.equal(payload.action,'object_save');
                board.objects.push({...payload.object,type:payload.object.type ?? 'sticky'});
                result={uid:boardId,version:++board.version,object_uid:payload.object.uid};
            } else throw Error('Unexpected request: '+name);
            await route.fulfill({json:result});
        });
        await page.goto(origin+'/boards/');
        await page.evaluate(() => {
            window.wspace = {
                path: value=>value,
                page: {register:(_path,init)=>init({
                    disposed:false,
                    fetch:(url,options)=>fetch(url,options),
                    listen:(target,...params)=>target.addEventListener(...params),
                    observer:(Observer,callback)=>new Observer(callback),
                    onDispose(){},
                    setInterval:(callback,delay)=>setInterval(callback,delay),
                    setTimeout:(callback,delay)=>setTimeout(callback,delay),
                })},
            };
        });
        await page.addScriptTag({content:program});
        const list=page.locator('[data-board-library]'), item=list.getByRole('button',{name:board.title});
        const pending=page.locator('.board-activity');
        await item.waitFor();
        await item.press('Enter');
        await page.waitForFunction(()=>document.querySelector('[data-board-feedback]').textContent==='Открываем доску…');
        assert.equal(await pending.isVisible(),width!==390);
        rejectOpen=true;
        release();
        await page.waitForFunction(()=>document.querySelector('[data-board-feedback]').textContent==='Доска пока недоступна.');
        assert.equal(await list.isVisible(),true);
        assert.equal(await pending.isVisible(),false);
        rejectOpen=false;
        gate=Promise.resolve();
        await item.press('Enter');

        const title=page.locator('[data-board-title]'), surface=page.locator('[data-board-surface-home] [data-board-surface]');
        await surface.waitFor();
        assert.equal(await list.isVisible(),false);
        assert.equal(await title.evaluate(node=>document.activeElement===node),true);
        const box=await surface.boundingBox();
        const mainBox=await page.locator('#main-content').boundingBox();
        for (const key of ['x','y','width','height']) assert.ok(Math.abs(box[key]-mainBox[key]) <= 2,key);
        assert.ok(box.height >= height-100,'Холст должен занимать доступную высоту');
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth),true);
        assert.equal(await page.evaluate(()=>document.documentElement.scrollHeight <= innerHeight+1),true);
        const world=page.locator('[data-board-world]');
        const initialCamera=await world.getAttribute('transform');
        const toggles=['tools','settings'].map(name=>page.locator('[data-board-'+name+'] > summary'));
        for (const toggle of toggles) {
            await toggle.press('Enter');
            assert.deepEqual(await surface.boundingBox(),box,'Панель не должна сдвигать холст');
            assert.equal(await world.getAttribute('transform'),initialCamera,'Панель не перемещает камеру');
            await toggle.press('Enter');
        }
        if (width <= 720) {
            const panel=name=>page.locator('[data-board-'+name+']');
            await toggles[1].click();
            assert.ok(await toggles[0].evaluate(el=>{
                const r=el.getBoundingClientRect();
                return el.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2));
            }),'Открытая панель управления не должна перекрывать переключатель инструментов');
            await toggles[0].click();
            assert.notEqual(await panel('tools').getAttribute('open'),null);
            assert.equal(await panel('settings').getAttribute('open'),null,'Инструменты доступны при открытом управлении');
            await toggles[1].click();
            assert.notEqual(await panel('settings').getAttribute('open'),null);
            assert.equal(await panel('tools').getAttribute('open'),null,'Управление доступно при открытых инструментах');
            assert.deepEqual(await surface.boundingBox(),box);
            assert.equal(await world.getAttribute('transform'),initialCamera);
            await toggles[1].click();
        }
        await toggles[0].press('Enter');
        const form=page.locator('[data-board-object-form]');
        await form.locator('[name="kind"]').selectOption('line');
        await page.locator('[data-board-object-place]').click();
        await surface.click({position:{x:Math.floor(box.width/2),y:Math.floor(box.height/2)}});
        await page.getByText('Укажите конец линии.',{exact:true}).waitFor({state:'attached'});
        await page.locator('[data-board-back]').press('Enter');
        assert.equal(await surface.isVisible(),true,'Незавершённая линия не должна теряться при возврате');
        assert.equal(writes,0,'Незавершённая линия не отправляется');
        if (width === 390) {
            await toggles[0].press('Enter');
            await page.getByRole('button',{name:'Отменить размещение',exact:true}).click();
        } else {
            await surface.press('Escape');
            await toggles[0].press('Enter');
        }
        assert.equal(await surface.getAttribute('data-placing'),null);
        await form.locator('[name="kind"]').selectOption('stroke');
        await page.locator('[data-board-object-place]').click();
        await page.mouse.move(box.x+box.width/2-20,box.y+box.height/2);
        await page.mouse.down();
        try {
            await page.mouse.move(box.x+box.width/2+20,box.y+box.height/2+16,{steps:5});
            await page.locator('[data-board-back]').press('Enter');
            assert.equal(await surface.isVisible(),true,'Незавершённый штрих не должен теряться при возврате');
            assert.equal(writes,0,'Штрих до отпускания указателя не отправляется');
        } finally { await page.mouse.up(); }
        await page.locator('[data-board-save-state][data-state="saving"]').waitFor();
        releaseSave();
        await page.locator('[data-board-save-state][data-state="saved"]').waitFor();
        assert.equal(writes,1);
        assert.equal(board.objects.at(-1).type,'stroke');
        saveGate = new Promise(resolve=>{ releaseSave = resolve; });
        await toggles[0].press('Enter');
        await form.locator('[name="existing"]').selectOption('');
        await form.locator('[name="kind"]').selectOption('sticky');
        await form.locator('textarea[name="label"]').fill('Новый стикер');
        await page.locator('[data-board-back]').press('Enter');
        assert.equal(await surface.isVisible(),true,'Введённый новый объект не должен исчезать при возврате');
        assert.equal(await form.locator('textarea[name="label"]').inputValue(),'Новый стикер');
        assert.equal(writes,1);
        await page.locator('[data-board-object-save]').click();
        await page.locator('[data-board-save-state][data-state="saving"]').waitFor();
        assert.equal(await pending.isVisible(),width!==390);
        await page.locator('[data-board-object-save]').evaluate(button=>button.click());
        releaseSave();
        await page.getByText('Новый стикер',{exact:true}).waitFor();
        await page.locator('[data-board-save-state][data-state="saved"]').waitFor();
        assert.equal(await pending.isVisible(),false);
        assert.equal(writes,2);
        await toggles[0].press('Enter');
        await page.locator('[data-board-zoom-in]').click();
        await page.waitForFunction(()=>document.querySelector('[data-board-zoom-level]').value==='125%');
        await surface.focus();
        const before=await world.getAttribute('transform');
        await surface.press('ArrowRight');
        await page.waitForFunction(previous=>document.querySelector('[data-board-world]').getAttribute('transform')!==previous,before);
        const cameraMenu=page.locator('[data-board-camera-menu]');
        await page.locator('[data-board-fit]').click();
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        const fittedZoom=await page.locator('[data-board-zoom-level]').evaluate(el=>el.value);
        await page.locator('[data-board-zoom-in]').click();
        await page.waitForFunction(value=>document.querySelector('[data-board-zoom-level]').value!==value,fittedZoom);
        await surface.click({button:'right',position:{x:4,y:4}});
        await cameraMenu.waitFor({timeout:5000});
        await cameraMenu.locator('[data-camera-action="fit"]').click();
        await page.waitForFunction(value=>document.querySelector('[data-board-zoom-level]').value===value,fittedZoom);
        assert.equal(await surface.evaluate(el=>document.activeElement===el),true);
        await surface.press('Shift+F10');
        await cameraMenu.waitFor({timeout:5000});
        await cameraMenu.locator('button').first().press('Escape');
        await cameraMenu.waitFor({state:'hidden',timeout:5000});
        assert.equal(await surface.evaluate(el=>document.activeElement===el),true);
        await surface.click({button:'right',position:{x:4,y:4}});
        await cameraMenu.waitFor({timeout:5000});
        const outside=await surface.evaluate(el=>{
            const r=el.getBoundingClientRect();
            for (const [fx,fy] of [[.5,.5],[.75,.65],[.25,.75],[.7,.3]]) {
                const x=r.width*fx,y=r.height*fy;
                if (el.contains(document.elementFromPoint(r.left+x,r.top+y))) return {x,y};
            }
            return null;
        });
        assert.ok(outside,'Для штатного light-dismiss нужен доступный участок холста вне popover');
        await surface.click({position:outside});
        await cameraMenu.waitFor({state:'hidden',timeout:5000});
        if (process.env.E2E_SCREENSHOTS) await page.screenshot({path:join(process.env.E2E_SCREENSHOTS,'boards-'+engine+'-'+width+'x'+height+'.png')});
        await page.locator('[data-board-back]').press('Enter');
        await list.waitFor();
        assert.equal(await item.evaluate(node=>document.activeElement===node),true);
        assert.equal(await page.locator('.main-footer').isVisible(),true);
        assert.deepEqual(errors,[]);
        await page.close();
        console.log('Доски: AJAX/полноэкранный холст/наложения/защита черновика/сохранение/клавиатура — '+engine+' '+width+'×'+height);
    }
} finally {
    await browser?.close();
    await new Promise(resolve=>server.close(resolve));
}
