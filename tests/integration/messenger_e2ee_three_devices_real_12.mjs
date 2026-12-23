import test from 'node:test';
import assert from 'node:assert/strict';
import { webcrypto, createHash } from 'node:crypto';
import * as sdk from '@matrix-org/matrix-sdk-crypto-wasm';
import { createE2eeConversation } from '../../modules/messenger/crypto/matrix-conversation.mjs';
import {
    deviceComparisonCode, confirmIndependentDevice
} from '../../modules/messenger/crypto/matrix-device-pairing.mjs';
import {
    notesMatrixUserId, notesMatrixRoomId, publishInitialKeys
} from '../../modules/messenger/crypto/matrix-device-bootstrap.mjs';

globalThis.crypto ??= webcrypto;
const first = '11111111-1111-4111-8111-111111111111';
const second = '22222222-2222-4222-8222-222222222222';
const roomUid = '77777777-7777-4777-8777-777777777777';
const pcId = 'DEVICE_PC_ALICE';
const phoneId = 'DEVICE_PHONE_ALICE';
const peerId = 'DEVICE_PEER_BOB';

test('Matrix Rust Crypto: второй аппарат того же пользователя получает новый шифротекст только после проверки кода',async()=>{
    await sdk.initAsync();
    const devices = new Map([[first,[]],[second,[]]]);
    const availableKeys = new Map();
    const mailboxes = new Map();
    const events = [];
    const opened = [];
    const members = [first,second];
    const fingerprint = createHash('sha256').update(members.join('\n')).digest('hex');
    let nextPacket=0;
    let epoch=1;

    const getDevices = async uid => ({devices:(devices.get(uid)||[]).map(row=>({...row}))});
    const claim = async (uid,id) => {
        const item=(availableKeys.get(uid+':'+id)||[]).shift();
        return {prekey:item||null};
    };
    const trustStore = () => {
        const confirmed = new Map();
        return {
            pin:async (uid,id,key,confirm)=>{
                if(await confirm({fingerprint:key})!==true) throw Error('Не подтверждено');
                confirmed.set(uid+':'+id,key);
                return true;
            },
            isTrusted:async(uid,id,key)=>confirmed.get(uid+':'+id)===key,
        };
    };
    const register = async (uid,deviceId,route,body) => {
        if(route==='/e2ee/devices'){
            const identity=body.identity;
            devices.get(uid).push({
                device_id:deviceId,
                signing_key:identity.signing_key,
                agreement_key:identity.agreement_key,
                identity,
                verified:false,
            });
            return {registered:true};
        }
        if(route==='/e2ee/prekeys'){
            const key=uid+':'+deviceId;
            const list=availableKeys.get(key)||[];
            for(const [key_id,value] of Object.entries(body.keys)) {
                list.push({device_id:deviceId,key_id,key:value});
            }
            availableKeys.set(key,list);
            return {published:Object.keys(body.keys).length};
        }
        throw Error('Неизвестная операция');
    };
    const transport = (senderUid,senderDevice) => ({
        participants: async()=>({members,fingerprint,membership_version:epoch}),
        getDevices,
        claimPrekey:claim,
        sendDevicePacket:async packet=>{
            if (packet.membership_version !== epoch
                || !devices.get(senderUid)?.some(row=>row.device_id===senderDevice)
                || !devices.get(packet.recipient_user_uid)?.some(
                    row=>row.device_id===packet.recipient_device_id
                )) {
                throw new Error('Ключевой пакет отклонён: отозванное устройство или старая эпоха');
            }
            const name=packet.recipient_user_uid+':'+packet.recipient_device_id;
            const list=mailboxes.get(name)||[];
            list.push({
                id:++nextPacket,
                sender_user_uid:senderUid,
                sender_device_id:senderDevice,
                recipient_device_id:packet.recipient_device_id,
                envelope:packet.envelope,
            });
            mailboxes.set(name,list);
            return {queued:true};
        },
        inbox:async id=>{
            if (!devices.get(senderUid)?.some(row=>row.device_id===id)) {
                throw new Error('Устройство отозвано и не получает ключи');
            }
            return {messages:mailboxes.get(senderUid+':'+id)||[]};
        },
        acknowledge:async (id,ids)=>{
            const name=senderUid+':'+id;
            mailboxes.set(name,(mailboxes.get(name)||[]).filter(row=>!ids.includes(row.id)));
            return {acknowledged:true};
        },
        sendRoomEvent:async packet=>{
            if (packet.membership_version !== epoch
                || !devices.get(senderUid)?.some(row=>row.device_id===senderDevice)) {
                throw new Error('Сервер отклонил публикацию старой эпохи');
            }
            events.push({
                id:events.length+1,
                sender_uid:senderUid,
                sender_device_id:senderDevice,
                encrypted:packet.encrypted,
                created_at:'2026-11-07 21:00:00',
            });
            return {stored:true};
        },
        roomEvents:async (uid,after)=>({events:events.filter(row=>row.id>after)}),
    });
    const createDevice = async(uid,deviceId)=>{
        const machine=await sdk.OlmMachine.initialize(
            new sdk.UserId(notesMatrixUserId(uid)),new sdk.DeviceId(deviceId)
        );
        opened.push(machine);
        await publishInitialKeys(machine,uid,deviceId,
            (route,body)=>register(uid,deviceId,route,body));
        const trust=trustStore();
        return {
            uid,deviceId,machine,trust,
            conversation:createE2eeConversation({
                sdk,machine,trust,transport:transport(uid,deviceId),userUid:uid,deviceId
            }),
        };
    };
    const pin = async(target,uid,id)=>{
        const row=(devices.get(uid)||[]).find(row=>row.device_id===id);
        assert.ok(row);
        await target.trust.pin(uid,id,row.signing_key,async()=>true);
    };

    try {
        const pc=await createDevice(first,pcId);
        const peer=await createDevice(second,peerId);
        const phone=await createDevice(first,phoneId);

        // Исходные устройства уже сравнили ключи друг друга.
        for(const client of [pc,peer,phone]) {
            await pin(client,client.uid,client.deviceId);
            await pin(client,first,pcId);
            await pin(client,second,peerId);
        }
        // Но ключ нового телефона ещё не подтверждён на компьютере.
        await assert.rejects(
            pc.conversation.send(roomUid,'Нельзя отправлять до подтверждения телефона'),
            /Отпечаток устройства не подтверждён|неподтверждённое устройство/
        );
        assert.equal(events.length,0);
        assert.equal((mailboxes.get(first+':'+phoneId)||[]).length,0);

        const phoneKeys=phone.machine.identityKeys;
        const code=await deviceComparisonCode({
            userUid:first,deviceId:phoneId,
            signingKey:phoneKeys.ed25519.toBase64(),
            agreementKey:phoneKeys.curve25519.toBase64(),
        });
        const serverRow=devices.get(first).find(x=>x.device_id===phoneId);
        await assert.rejects(confirmIndependentDevice({
            userUid:first,device:serverRow,input:'0000 '.repeat(7)+'0000',
            fetchDevices:getDevices,localTrust:pc.trust,
        }),/Код не совпал/);
        assert.equal(await pc.trust.isTrusted(first,phoneId,serverRow.signing_key),false);

        await confirmIndependentDevice({
            userUid:first,device:serverRow,input:code,
            fetchDevices:getDevices,localTrust:pc.trust,
        });
        await pin(phone,first,phoneId);
        const plaintext='Теперь сообщение получают компьютер, телефон и собеседник';
        await pc.conversation.send(roomUid,plaintext);
        assert.equal(events.length,1);
        assert.equal(JSON.stringify(events).includes(plaintext),false);
        assert.ok((mailboxes.get(first+':'+phoneId)||[]).length>0,
            'Ключ отправлен новому устройству того же владельца');
        assert.ok((mailboxes.get(second+':'+peerId)||[]).length>0,
            'Ключ отправлен второму участнику');

        const onPhone=await phone.conversation.receive(roomUid,0);
        const onPeer=await peer.conversation.receive(roomUid,0);
        assert.deepEqual(onPhone.messages.map(item=>item.text),[plaintext]);
        assert.deepEqual(onPeer.messages.map(item=>item.text),[plaintext]);
        assert.equal((mailboxes.get(first+':'+phoneId)||[]).length,0,
            'Устройство подтверждает получение обработанных ключей');

        // Теперь телефон — самостоятельный отправитель. Собеседник должен
        // сверить его код, иначе будущие отправки останутся заблокированными.
        await confirmIndependentDevice({
            userUid:first,device:serverRow,input:code,
            fetchDevices:getDevices,localTrust:peer.trust,
        });
        const answer='Ответ отправлен с нового телефона без участия компьютера';
        await phone.conversation.send(roomUid,answer);
        assert.equal(events.length,2);
        assert.equal(JSON.stringify(events).includes(answer),false);
        const onPc=await pc.conversation.receive(roomUid,1);
        const onPeerAgain=await peer.conversation.receive(roomUid,1);
        assert.deepEqual(onPc.messages.map(item=>item.text),[answer]);
        assert.deepEqual(onPeerAgain.messages.map(item=>item.text),[answer]);

        // Пользователь на компьютере отзывает свой старый телефон. Список
        // участников НЕ изменяется, но сервер увеличивает эпоху безопасности.
        devices.set(first,devices.get(first).filter(row=>row.device_id!==phoneId));
        mailboxes.delete(first+':'+phoneId);
        epoch++;
        const afterRevoke='Сообщение после отзыва телефона';
        await pc.conversation.send(roomUid,afterRevoke);
        assert.equal(events.length,3);
        assert.equal(JSON.stringify(events).includes(afterRevoke),false);
        const receivedAfterRevoke=await peer.conversation.receive(roomUid,2);
        assert.deepEqual(receivedAfterRevoke.messages.map(item=>item.text),[afterRevoke]);
        assert.equal((mailboxes.get(first+':'+phoneId)||[]).length,0,
            'отозванный аппарат не получил новую Megolm-сессию');
        await assert.rejects(phone.conversation.receive(roomUid,2),
            /отозвано/);
        await assert.rejects(phone.conversation.send(roomUid,'Попытка с отозванного устройства'),
            /отклонён|отозван|не подтвержден/);
        assert.equal(events.length,3,'после отзыва телефон не публикует события');

        // Изолированная проверка самой криптобиблиотеки без маршрутов Notes:
        // старые ключи Megolm не расшифровывают событие новой эпохи.
        const latest=events[2];
        const encryptedEvent={
            event_id:'$notes-'+latest.id+':notes.local',
            origin_server_ts:Date.parse('2026-11-07T21:00:00Z'),
            room_id:notesMatrixRoomId(roomUid),
            sender:notesMatrixUserId(first),
            type:'m.room.encrypted',
            content:latest.encrypted,
        };
        await assert.rejects(phone.machine.decryptRoomEvent(
            JSON.stringify(encryptedEvent),
            new sdk.RoomId(notesMatrixRoomId(roomUid)),
            new sdk.DecryptionSettings(sdk.TrustRequirement.Untrusted)
        ),'отозванный телефон не должен расшифровать новый комнатный ключ');
        // Отозванная идентичность не нужна новому устройству для новой переписки.
        const replacement=await createDevice(first,'DEVICE_PHONE_REPLACEMENT');
        const replacementRow=devices.get(first).find(row=>row.device_id===replacement.deviceId);
        assert.notEqual(replacementRow.signing_key,serverRow.signing_key);
        await pin(replacement,first,replacement.deviceId);
        await pin(replacement,first,pcId);
        await pin(replacement,second,peerId);
        await assert.rejects(pc.conversation.send(roomUid,'До новой сверки'),/Отпечаток устройства не подтверждён/);
        assert.equal(events.length,3);
        await pin(pc,first,replacement.deviceId);
        await pin(peer,first,replacement.deviceId);
        const newText='Новое сообщение после замены телефона';
        await pc.conversation.send(roomUid,newText);
        const freshHistory=await replacement.conversation.receive(roomUid,0);
        assert.equal(freshHistory.next_cursor,4);
        assert.deepEqual(freshHistory.messages.slice(0,3),[1,2,3].map(id=>({id,type:'unavailable',verified:false,restored:false})));
        assert.equal(freshHistory.messages[3].text,newText);
        assert.equal(freshHistory.messages[3].verified,true);
        assert.deepEqual((await replacement.conversation.receive(roomUid,4)).messages,[]);
        assert.equal((mailboxes.get(first+':'+phoneId)||[]).length,0);
        assert.equal(JSON.stringify(events).includes(newText),false);
        await replacement.conversation.send(roomUid,'Ответ с нового телефона');
        assert.deepEqual((await pc.conversation.receive(roomUid,4)).messages.map(row=>row.text),['Ответ с нового телефона']);
    }finally{
        for(const machine of opened)await machine.close();
    }
});
