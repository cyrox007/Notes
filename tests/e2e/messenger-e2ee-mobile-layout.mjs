import assert from 'node:assert/strict';
import {readFileSync,mkdirSync} from 'node:fs';
import {createRequire} from 'node:module';
import path from 'node:path';
const {chromium}=createRequire(import.meta.url)('playwright');
// Только синтетическая визуальная фикстура реальной разметки и CSS.
// Криптографию, навигацию и сервер проверяют отдельные установочные сценарии.
const view=readFileSync('modules/messenger/views/index.php','utf8');
const panel=view.match(/<section class="messenger-e2ee-panel"[\s\S]*?<\/section>/)[0];
const css=['style.css','visual-refresh.css','e2ee.css'].map(name=>readFileSync('modules/messenger/views/'+name,'utf8')).join('\n');
const browser=await chromium.launch({executablePath:process.env.E2E_CHROMIUM_PATH||undefined});
try{
    for(const width of [320,360,390,1440]){
        const page=await browser.newPage({viewport:{width,height:width<700?740:900}});
        await page.setContent('<style>*{box-sizing:border-box}body{margin:0;font:14px Arial,sans-serif}.fixture{display:flex;flex-direction:column;height:calc(100dvh - 60px);padding:0 4px}'+css+'</style><div class="fixture workspace-viewport--messenger"><div id="messenger-app" class="messenger-app messenger-app--chat-open" data-e2ee-active="true"><aside class="messenger-list">Диалоги</aside><main class="messenger-chat"><div class="messenger-chat__active"><header class="messenger-chat__header">Защищённый диалог</header>'+panel+'</div></main></div></div>');
        await page.evaluate(()=>{
            const $=id=>document.getElementById(id);
            $('messenger-e2ee-panel').hidden=false;
            $('messenger-e2ee-setup').hidden=true;
            $('messenger-e2ee-keys').hidden=false;
            $('messenger-e2ee-own-device').hidden=false;
            $('messenger-e2ee-own-code').textContent='Синтетический код';
            $('messenger-e2ee-status').textContent='Устройство подготовлено. Сверьте ключи участников.';
            $('messenger-e2ee-info').open=false;
            $('messenger-e2ee-device-list').innerHTML=Array.from({length:5},(_,i)=>'<div class="messenger-e2ee-device"><div><strong>Тестовое устройство '+i+'</strong><p>Требуется сверка</p></div><button class="messenger-secondary-button">Сверить код другого устройства</button></div>').join('');
        });
        const keys=page.locator('#messenger-e2ee-keys'), archive=keys.locator('.messenger-e2ee-archive');
        // Поддерживаемые браузеры плавно изменяют высоту содержимого.
        // В режиме уменьшения движения раскрытие остаётся нативным без анимации.
        const animationSupported=await page.evaluate(()=>CSS.supports('selector(details::details-content)')&&CSS.supports('interpolate-size: allow-keywords'));
        if(animationSupported){
            const info=page.locator('#messenger-e2ee-info');
            const initial=await page.evaluate(()=>['#messenger-e2ee-info','#messenger-e2ee-keys','.messenger-e2ee-archive'].map(selector=>getComputedStyle(document.querySelector(selector),'::details-content').transitionDuration));
            assert.ok(initial.every(duration=>duration==='0.18s, 0.18s'),JSON.stringify(initial));
            const closed=(await info.boundingBox()).height;
            await info.locator('summary').focus();
            const prepareSampling=()=>info.evaluate(el=>{
                // Собираем реальные кадры с момента нативной смены open.
                window.__detailsSamplingDone=false;
                el.addEventListener('toggle',()=>{
                    window.__detailsHeights=[];
                    const start=performance.now();
                    const sample=()=>{
                        window.__detailsHeights.push(el.getBoundingClientRect().height);
                        if(performance.now()-start<300)requestAnimationFrame(sample);
                        else window.__detailsSamplingDone=true;
                    };
                    sample();
                },{once:true});
            });
            await prepareSampling();
            await page.keyboard.press('Enter');
            assert.equal(await info.getAttribute('open'),'');
            await page.waitForFunction(()=>window.__detailsSamplingDone===true);
            const heights=await page.evaluate(()=>window.__detailsHeights);
            const opened=heights.at(-1);
            assert.ok(opened>closed+10);
            assert.ok(heights.some(height=>height>closed+1&&height<opened-1),JSON.stringify({closed,opened,heights}));
            await prepareSampling();
            await page.keyboard.press('Enter');
            assert.equal(await info.getAttribute('open'),null);
            await page.waitForFunction(()=>window.__detailsSamplingDone===true);
            const closing=await page.evaluate(()=>window.__detailsHeights);
            assert.ok(Math.abs(closing.at(-1)-closed)<1);
            assert.ok(closing.some(height=>height>closed+1&&height<opened-1),JSON.stringify({closed,opened,closing}));
            await page.emulateMedia({reducedMotion:'reduce'});
            assert.equal(await info.evaluate(el=>getComputedStyle(el,'::details-content').transitionDuration),'0s');
            await page.emulateMedia({reducedMotion:'no-preference'});
        }
        assert.equal(await keys.getAttribute('open'),'');
        assert.ok(await page.locator('#messenger-e2ee-file-button').isDisabled());
        await page.locator('#messenger-e2ee-refresh-devices').scrollIntoViewIfNeeded();
        await archive.locator('summary').scrollIntoViewIfNeeded();
        await archive.locator('summary').focus();
        await page.keyboard.press('Enter');
        assert.equal(await archive.getAttribute('open'),'');
        await page.locator('#messenger-e2ee-archive-restore').scrollIntoViewIfNeeded();
        await keys.locator(':scope > summary').scrollIntoViewIfNeeded();
        await page.evaluate(()=>{
            const $=id=>document.getElementById(id);
            $('messenger-e2ee-keys').open=false;
            $('messenger-e2ee-keys').dataset.verification='confirmed';
            $('messenger-e2ee-keys-state').textContent='Сверено локально';
            $('messenger-e2ee-status').textContent='Устройство подготовлено. Ключи сверены.';
            for(const id of ['messenger-e2ee-file-button','messenger-e2ee-input','messenger-e2ee-send'])$(id).disabled=false;
            $('messenger-e2ee-messages').innerHTML=Array.from({length:8},(_,i)=>'<article class="messenger-e2ee-message" data-own="'+Boolean(i%2)+'"><strong>Участник</strong>Тестовое сообщение '+i+'</article>').join('');
            $('messenger-e2ee-panel').scrollTop=0;
        });
        if(animationSupported)await page.waitForTimeout(220);
        const metrics=await page.evaluate(()=>{
            const $=id=>document.getElementById(id), p=$('messenger-e2ee-panel'), b=$('messenger-e2ee-file-button'), m=$('messenger-e2ee-messages'), rect=b.getBoundingClientRect();
            const r=document.createRange(); r.selectNodeContents(b); const text=r.getBoundingClientRect();
            return {documentWidth:document.documentElement.scrollWidth,panelWidth:p.clientWidth,panelScroll:p.scrollWidth,messages:m.clientHeight,button:rect.height,center:Math.abs(rect.top+rect.height/2-text.top-text.height/2),banner:p.querySelector('.messenger-e2ee-banner').offsetHeight};
        });
        assert.ok(metrics.documentWidth<=width,JSON.stringify(metrics));
        assert.ok(metrics.panelScroll<=metrics.panelWidth+1,JSON.stringify(metrics));
        assert.ok(metrics.messages>=180&&metrics.messages>metrics.banner*2,JSON.stringify(metrics));
        assert.ok(metrics.center<=3,JSON.stringify(metrics));
        if(width<700)assert.ok(metrics.button>=44);
        if(process.env.E2E_LAYOUT_ARTIFACTS){
            mkdirSync(process.env.E2E_LAYOUT_ARTIFACTS,{recursive:true});
            await page.screenshot({path:path.join(process.env.E2E_LAYOUT_ARTIFACTS,'e2ee-'+width+'.png')});
        }
        console.log('E2EE layout '+width+': '+JSON.stringify({...metrics,animationSupported}));
        await page.close();
    }
}finally{await browser.close();}
