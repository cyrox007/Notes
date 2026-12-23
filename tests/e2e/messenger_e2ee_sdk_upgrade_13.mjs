import test from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {readFile} from 'node:fs/promises';
import {join,dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {chromium,firefox} from 'playwright';

const root=dirname(dirname(dirname(fileURLToPath(import.meta.url))));
const cryptoRoot=join(root,'modules','messenger','crypto');
const fixture=process.env.E2EE_SDK_UPGRADE_FIXTURE;
if(!fixture)throw Error('Требуется проверенный официальный комплект двух версий E2EE_SDK_UPGRADE_FIXTURE');
const versions=['18.9.0','19.3.1'];
const sdkFiles=['index.mjs','pkg/matrix_sdk_crypto_wasm_bg.js','pkg/matrix_sdk_crypto_wasm_bg.wasm'];
const clients=['matrix-device-bootstrap.mjs','matrix-device-trust.mjs','matrix-device-session.mjs',
    'matrix-device-pairing.mjs','matrix-conversation.mjs','matrix-room-keys.mjs','matrix-sdk-trust.mjs',
    'matrix-transport-bridge.mjs','matrix-room-messages.mjs','e2ee-file-crypto.mjs',
    'matrix-incoming.mjs','matrix-room-key-archive.mjs'];
const uidA='11111111-1111-4111-8111-111111111111';
const uidB='22222222-2222-4222-8222-222222222222';
const room='77777777-7777-4777-8777-777777777777';
const devices=['DEVICE_UPGRADE_A','DEVICE_UPGRADE_B'];

async function scenario(page,stage,prior){
    return page.evaluate(async({stage,prior,uidA,uidB,room,devices})=>{
        const importClient=name=>import('/client/'+name+'.mjs');
        const bootstrap=await importClient('matrix-device-bootstrap');
        const {createLocalDeviceTrust,openTrustDatabase}=await importClient('matrix-device-trust');
        const {createE2eeConversation}=await importClient('matrix-conversation');
        const {createEncryptedRoomKeyArchive,restoreEncryptedRoomKeyArchive}=await importClient('matrix-room-key-archive');
        const {deviceComparisonCode,confirmIndependentDevice}=await importClient('matrix-device-pairing');
        const secret='Пароль-синтетического-стенда-16-символов';
        const bytes=[0,1,2,127,128,255,42];
        const state=prior||{devices:{},prekeys:{},messages:[],mailboxes:{},files:{},packet:0,epoch:1};
        const users=[uidA,uidB], opened=[];
        const must=(condition,message)=>{if(!condition)throw Error(message);};
        const fingerprint=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(users.join('\n')))),v=>v.toString(16).padStart(2,'0')).join('');
        const getDevices=async uid=>({devices:state.devices[uid]||[]});
        const peerKey=(uid,id)=>uid+':'+id;
        const register=async(uid,id,route,body)=>{
            if(route==='/e2ee/devices'){
                state.devices[uid]??=[];
                const identity=body.identity;
                must(!state.devices[uid].some(r=>r.device_id===id),'Повторная регистрация');
                state.devices[uid].push({device_id:id,identity,signing_key:identity.signing_key,agreement_key:identity.agreement_key});
                return {registered:true};
            }
            if(route==='/e2ee/prekeys'){
                const key=peerKey(uid,id);
                state.prekeys[key]??=[];
                for(const [key_id,keyValue] of Object.entries(body.keys))state.prekeys[key].push({device_id:id,key_id,key:keyValue});
                return {published:Object.keys(body.keys).length};
            }
            throw Error('Неизвестный маршрут фикстуры');
        };
        const transport=(uid,id)=>({
            participants:async()=>({members:users,fingerprint,membership_version:state.epoch}),
            getDevices,
            claimPrekey:async(user,device)=>({prekey:(state.prekeys[peerKey(user,device)]||[]).shift()||null}),
            sendDevicePacket:async packet=>{
                must(packet.membership_version===state.epoch,'Не совпадает эпоха');
                const key=peerKey(packet.recipient_user_uid,packet.recipient_device_id);
                state.mailboxes[key]??=[];
                state.mailboxes[key].push({id:++state.packet,sender_user_uid:uid,sender_device_id:id,
                    recipient_device_id:packet.recipient_device_id,envelope:packet.envelope});
                return {queued:true};
            },
            inbox:async device=>({messages:state.mailboxes[peerKey(uid,device)]||[]}),
            acknowledge:async(device,ids)=>{
                const key=peerKey(uid,device);
                state.mailboxes[key]=(state.mailboxes[key]||[]).filter(row=>!ids.includes(row.id));
                return {acknowledged:true};
            },
            sendRoomEvent:async packet=>{
                must(packet.membership_version===state.epoch,'Не совпадает эпоха события');
                state.messages.push({id:state.messages.length+1,sender_uid:uid,sender_device_id:id,
                    encrypted:packet.encrypted,created_at:'2026-12-01 12:00:00'});
                return {stored:true};
            },
            roomEvents:async(_,after)=>({events:state.messages.filter(row=>row.id>after)}),
            uploadCiphertext:async(_,id,data)=>{state.files[id]=Array.from(new Uint8Array(data));},
            downloadCiphertext:async id=>Uint8Array.from(state.files[id])
        });
        async function open(uid,id,version,initial){
            const sdk=await import('/sdk/'+version+'/index.mjs');
            const {machine}=await bootstrap.openClientMachine(sdk,uid,id,secret);
            const db=await openTrustDatabase(uid);
            opened.push({machine,db});
            const trust=createLocalDeviceTrust(db);
            if(initial)await bootstrap.publishInitialKeys(machine,uid,id,(route,body)=>register(uid,id,route,body));
            const identity={signing:machine.identityKeys.ed25519.toBase64(),agreement:machine.identityKeys.curve25519.toBase64(),id:machine.deviceId.toString()};
            return {sdk,machine,trust,identity,conversation:createE2eeConversation({sdk,machine,trust,transport:transport(uid,id),userUid:uid,deviceId:id})};
        }
        async function pin(client,uid,id){
            const row=state.devices[uid].find(r=>r.device_id===id);
            const code=await deviceComparisonCode({userUid:uid,deviceId:id,signingKey:row.signing_key,agreementKey:row.agreement_key});
            await confirmIndependentDevice({userUid:uid,device:row,input:code,fetchDevices:getDevices,localTrust:client.trust});
        }
        const same=(left,right)=>JSON.stringify(left)===JSON.stringify(right);
        const verifyBytes=async(client,message)=>{
            must(message?.attachment?.name==='С10-фикстура.bin','Утрачено имя файла');
            must(same(Array.from(await client.conversation.receiveFile(room,message.attachment)),bytes),'Утрачены исходные байты файла');
        };
        try{
            if(stage==='archive'){
                const fresh=await open(uidB,'DEVICE_UPGRADE_ARCHIVE','19.3.1',true);
                await pin(fresh,uidA,devices[0]);
                const restored=await restoreEncryptedRoomKeyArchive({sdk:fresh.sdk,machine:fresh.machine,userUid:uidB,archive:state.archive,passphrase:secret});
                await fresh.trust.recordRestoredRoomKeys(restored.sessions);
                must(restored.importedCount>0,'Старый архив не импортирован');
                const history=await fresh.conversation.receive(room,0);
                must(history.messages[0].text==='Сообщение до обновления','Старый архив не восстановил сообщение');
                await verifyBytes(fresh,history.messages[1]);
                return {archiveRestored:true,marked:history.messages[0].restored===true&&!history.messages[0].verified};
            }
            const a=await open(uidA,devices[0],stage==='old'?'18.9.0':'19.3.1',stage==='old');
            const b=await open(uidB,devices[1],stage==='new'?'19.3.1':'18.9.0',stage==='old');
            if(stage==='old'){
                for(const client of [a,b])for(const [i,uid] of users.entries())await pin(client,uid,devices[i]);
                state.identities=[a.identity,b.identity];
                await a.conversation.send(room,'Сообщение до обновления');
                await a.conversation.sendFile(room,Uint8Array.from(bytes),'С10-фикстура.bin');
                const history=await b.conversation.receive(room,0);
                must(history.messages[0].text==='Сообщение до обновления','Нет исходного сообщения');
                await verifyBytes(b,history.messages[1]);
                const archive=await createEncryptedRoomKeyArchive({sdk:b.sdk,machine:b.machine,userUid:uidB,passphrase:secret});
                state.archive=archive.archive;
            }else{
                must(same([a.identity,b.identity],state.identities),'После обновления изменились ключи или device_id');
                for(const client of [a,b])for(const [i,uid] of users.entries()){
                    must(await client.trust.isTrusted(uid,devices[i],state.devices[uid][0].signing_key),'Потеряно установленное доверие');
                }
                const history=await b.conversation.receive(room,0);
                must(history.messages[0].text==='Сообщение до обновления','Утрачено прежнее сообщение');
                await verifyBytes(b,history.messages[1]);
                const cursor=state.messages.length;
                state.epoch++;
                await a.conversation.send(room,'Новое сообщение '+stage);
                must((await b.conversation.receive(room,cursor)).messages[0].text==='Новое сообщение '+stage,'Сбой обмена в новой эпохе');
                await b.conversation.send(room,'Ответ '+stage);
                must((await a.conversation.receive(room,cursor+1)).messages[0].text==='Ответ '+stage,'Сбой обратной отправки');
            }
            return state;
        }finally{
            for(const {machine,db} of opened){await machine.close();db.close();}
        }
    },{stage,prior,uidA,uidB,room,devices});
}

for(const [name,engine] of [['Chromium',chromium],['Firefox',firefox]]){
    test(name+': штатное локальное хранилище, архив и смешанный обмен SDK 18.9.0 → 19.3.1',async()=>{
        const allowed=new Map(clients.map(file=>['/client/'+file,join(cryptoRoot,file)]));
        for(const v of versions)for(const file of sdkFiles)allowed.set('/sdk/'+v+'/'+file,join(fixture,v,'package',file));
        const server=createServer(async(req,res)=>{
            const path=new URL(req.url,'http://localhost').pathname;
            if(path==='/'){res.writeHead(200,{'content-type':'text/html; charset=utf-8','cache-control':'no-store',
                'content-security-policy':"default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; connect-src 'self'; object-src 'none'"});
                res.end('<!doctype html><meta charset="utf-8"><title>SDK upgrade</title>');return;}
            if(!allowed.has(path)){res.writeHead(404);res.end();return;}
            try{
                const data=await readFile(allowed.get(path));
                res.writeHead(200,{'content-type':path.endsWith('.wasm')?'application/wasm':'text/javascript; charset=utf-8',
                    'cache-control':'no-store','x-content-type-options':'nosniff','cross-origin-resource-policy':'same-origin'});
                res.end(data);
            }catch{res.writeHead(404);res.end();}
        });
        await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
        const origin='http://127.0.0.1:'+server.address().port;
        let browser;
        try{
            browser=await engine.launch({headless:true});
            const context=await browser.newContext();
            const page=await context.newPage();
            await page.goto(origin);
            const previous=await scenario(page,'old',null);
            assert.equal(previous.messages.length,2);
            await page.reload();
            const mixed=await scenario(page,'mixed',previous);
            assert.equal(mixed.messages.length,4);
            await page.reload();
            const updated=await scenario(page,'new',mixed);
            assert.equal(updated.messages.length,6);
            const freshContext=await browser.newContext();
            const freshPage=await freshContext.newPage();
            await freshPage.goto(origin);
            assert.deepEqual(await scenario(freshPage,'archive',updated),{archiveRestored:true,marked:true});
            await freshContext.close();
            await context.close();
        }finally{
            await browser?.close();
            await new Promise(resolve=>server.close(resolve));
        }
    });
}
