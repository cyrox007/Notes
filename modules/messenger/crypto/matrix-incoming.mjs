import { notesMatrixRoomId, notesMatrixUserId } from './matrix-device-bootstrap.mjs';

/**
 * Обработка шифрованных сообщений исключительно в локальном криптодвижке.
 * Ни один расшифрованный текст не передаётся обратно серверу Notes.
 */
function positiveId(value) {
    if (!Number.isSafeInteger(value) || value <= 0) {
        throw new TypeError('Некорректный курсор зашифрованного сообщения');
    }
    return value;
}

function checkedMailbox(messages, targetDevice) {
    if (!Array.isArray(messages) || messages.length > 50) {
        throw new TypeError('Некорректная порция зашифрованных пакетов');
    }
    return messages.map((row) => {
        positiveId(row?.id);
        if (row?.recipient_device_id && row.recipient_device_id !== targetDevice) {
            throw new Error('Пакет получен не для текущего устройства');
        }
        const content = row?.envelope;
        if (!content || content.algorithm !== 'm.olm.v1.curve25519-aes-sha2'
            || typeof content.sender_key !== 'string' || !content.ciphertext
            || typeof row.sender_device_id !== 'string') {
            throw new Error('Некорректный зашифрованный пакет для устройства');
        }
        const sender = notesMatrixUserId(row.sender_user_uid);
        return {
            type: 'm.room.encrypted',
            sender,
            content,
        };
    });
}

function checkedRoomEvents(events, dialogUid) {
    if (!Array.isArray(events) || events.length > 100) {
        throw new TypeError('Некорректная страница зашифрованных событий');
    }
    return events.map((row) => {
        positiveId(row?.id);
        const content = row?.encrypted;
        if (!content || content.algorithm !== 'm.megolm.v1.aes-sha2'
            || typeof content.ciphertext !== 'string' || !content.sender_key) {
            throw new Error('Обнаружено незашифрованное сообщение');
        }
        const sender = notesMatrixUserId(row.sender_uid);
        const created = String(row.created_at || '').replace(' ', 'T');
        const timestamp = Date.parse(created.endsWith('Z') ? created : created + 'Z');
        if (!Number.isFinite(timestamp)) {
            throw new Error('Неверная дата зашифрованного сообщения');
        }
        return {
            event_id: '$notes-' + row.id + ':notes.local',
            origin_server_ts: timestamp,
            room_id: notesMatrixRoomId(dialogUid),
            sender,
            type: 'm.room.encrypted',
            content,
        };
    });
}

/**
 * Подтверждаем получение лишь после успешной записи ключей криптодвижком.
 * Не подтверждаем незнакомые пакеты или неразбираемые ответы.
 */
export async function receiveDevicePackages(sdk, machine, deviceId, fetchInbox, acknowledge) {
    if (!sdk?.DeviceLists || !machine?.receiveSyncChangesMsc4186
        || typeof fetchInbox !== 'function' || typeof acknowledge !== 'function') {
        throw new Error('Защищённый приёмник устройства не подготовлен');
    }
    const response = await fetchInbox(deviceId);
    const messages = response?.messages;
    const converted = checkedMailbox(messages, deviceId);
    if (converted.length === 0) {
        return { received: 0, acknowledged: 0 };
    }
    // Модифицированная семантика /sync: отсутствующие счётчики ключей
    // не обнуляют состояние локального криптодвижка.
    const result = await machine.receiveSyncChangesMsc4186(
        JSON.stringify(converted), new sdk.DeviceLists(), new Map()
    );
    if (!Array.isArray(result) || result.length !== converted.length) {
        throw new Error('Криптодвижок не обработал всю порцию ключевых пакетов');
    }
    // Для неизвестного формата библиотека возвращает необработанное событие.
    // Такая порция остаётся на сервере и должна пройти диагностику.
    if (result.some((event) => event?.error || event?.kind === 'invalid')) {
        throw new Error('Неподдерживаемое ключевое событие, подтверждение запрещено');
    }
    const ids = messages.map((row) => row.id);
    const confirmation = await acknowledge(deviceId, ids);
    if (confirmation?.acknowledged !== true) {
        throw new Error('Подтверждение серверу не завершено');
    }
    return { received: messages.length, acknowledged: ids.length };
}

/**
 * Для показа текста требуется подтверждённая идентичность отправителя.
 * Отказ одного события не превращается в пустое сообщение.
 */
export async function decryptRoomTimeline(sdk, machine, dialogUid, fetchEvents, after = 0, verifySender, verifyRestoredSender, allowMissingRoomKeys = false) {
    if (!sdk?.RoomId || !sdk?.DecryptionSettings
        || sdk?.TrustRequirement?.Untrusted === undefined || !machine?.decryptRoomEvent
        || typeof verifySender !== 'function') {
        throw new Error('Криптодвижок с проверкой доверия недоступен');
    }
    if (!Number.isSafeInteger(after) || after < 0) {
        throw new TypeError('Некорректный курсор сообщений');
    }
    const rows = (await fetchEvents(dialogUid, after))?.events;
    const converted = checkedRoomEvents(rows, dialogUid);
    const room = new sdk.RoomId(notesMatrixRoomId(dialogUid));
    // В Notes подтверждение Ed25519 пока ручное, а не через cross-signing.
    // Разрешаем движку выполнить криптографическую расшифровку, но НЕ
    // отдаём результат интерфейсу до отдельной строгой проверки устройства.
    const settings = new sdk.DecryptionSettings(sdk.TrustRequirement.Untrusted);
    const messages = [];
    for (let index = 0; index < converted.length; index++) {
        let result;
        try {
            result = await machine.decryptRoomEvent(JSON.stringify(converted[index]), room, settings);
        } catch (error) {
            // Отсутствие старого ключа не подтверждает отправителя и не должно
            // скрывать следующие события, полученные уже новым устройством.
            if (!allowMissingRoomKeys || typeof sdk.MegolmDecryptionError !== 'function'
                || !(error instanceof sdk.MegolmDecryptionError)
                || sdk.DecryptionErrorCode?.MissingRoomKey === undefined
                || error.code !== sdk.DecryptionErrorCode.MissingRoomKey) throw error;
            messages.push({id:rows[index].id,type:'unavailable',verified:false,restored:false});
            continue;
        }
        const senderDeviceId = result?.senderDevice?.toString?.();
        const sender = result?.sender?.toString?.();
        let restored = false;
        if (!senderDeviceId) {
            // У старого импортированного сеанса бывает неизвестно исходное
            // устройство. Он доступен для чтения только по локальной метке,
            // записанной ПОСЛЕ успешного импорта. verified никогда не true.
            if ((sender && sender !== notesMatrixUserId(rows[index].sender_uid))
                || result?.senderCurve25519Key !== rows[index].encrypted.sender_key
                || typeof verifyRestoredSender !== 'function'
                || await verifyRestoredSender({
                    dialogUid,
                    sessionId:rows[index].encrypted.session_id,
                    senderKey:rows[index].encrypted.sender_key,
                    senderClaimedEd25519Key:result?.senderClaimedEd25519Key
                }) !== true) {
                throw new Error('Исторический ключ не подтверждён локальным архивом');
            }
            restored = true;
        } else {
            // Здесь запрещён любой запасной путь через серверное поле устройства:
            // обычный сеанс обязан иметь доказательство из криптодвижка.
            if (senderDeviceId !== rows[index]?.sender_device_id) {
                throw new Error('Криптодвижок не подтвердил устройство отправителя');
            }
            if (await verifySender({
                senderUid:rows[index].sender_uid,
                senderDeviceId,
                matrixSender:sender,
                senderEd25519:result?.senderClaimedEd25519Key,
                senderCurve25519:result?.senderCurve25519Key,
                encryptedSenderKey:rows[index].encrypted.sender_key,
            }) !== true) {
                throw new Error('Отпечаток устройства отправителя не подтверждён');
            }
        }
        const decrypted = JSON.parse(result?.event || '');
        if (decrypted.type !== 'm.room.message'
            || decrypted.sender !== converted[index].sender) {
            throw new Error('Содержимое расшифрованного события не соответствует отправителю');
        }
        const content = decrypted.content;
        const common = {
            id: rows[index].id,
            sender_uid: rows[index].sender_uid,
            created_at: rows[index].created_at,
            verified: !restored,
            restored,
        };
        if (content?.msgtype === 'm.text'
            && typeof content.body === 'string' && content.body.length <= 4096) {
            messages.push({ ...common, type: 'text', text: content.body });
            continue;
        }
        if (content?.msgtype === 'm.file'
            && typeof content.body === 'string' && content.body.length <= 255
            && /^notes-e2ee:\/\/[a-f0-9-]{36}$/i.test(content.file?.uri || '')
            && content.file?.secret?.version === 1
            && content.file?.secret?.algorithm === 'AES-256-GCM') {
            const uid = content.file.uri.slice('notes-e2ee://'.length);
            if (content.file.secret.attachment_uid !== uid) {
                throw new Error('Ключ расшифровки не соответствует вложению');
            }
            messages.push({
                ...common, type:'file', text:'Зашифрованный файл',
                attachment: { uid, name:content.body, secret:content.file.secret },
            });
            continue;
        }
        throw new Error('Неизвестный формат расшифрованного сообщения');
    }
    return { messages, next_cursor: rows.length ? rows[rows.length - 1].id : after };
}
