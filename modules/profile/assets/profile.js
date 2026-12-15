window.wspace.page.register('modules/profile/assets/profile.js', (pageScope) => {
pageScope.onInit( () => {
    const editButtons = Array.from(document.querySelectorAll('.profile__edit_user-info, [data-profile-edit]'));
    const cardInfo = document.querySelector('.profile__card-info--data');
    const cardEdit = document.querySelector('.profile__card-info--edit');
    const closeEdit = document.getElementById('close');
    let editTrigger = null;

    if (cardEdit && !cardEdit.id) {
        cardEdit.id = 'profile-account-settings';
    }

    const setEditButtonsState = (expanded) => {
        editButtons.forEach((button) => {
            button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            button.classList.toggle('invisible-btn', expanded);
            button.disabled = expanded;
        });
    };

    const showEdit = (trigger) => {
        if (!cardInfo || !cardEdit) return;
        editTrigger = trigger;
        setEditButtonsState(true);
        cardInfo.classList.add('hidden');
        cardInfo.classList.remove('visible');
        cardEdit.classList.add('visible');
        closeEdit?.focus({ preventScroll: true });
        cardEdit.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const hideEdit = () => {
        if (!cardInfo || !cardEdit) return;
        setEditButtonsState(false);
        cardInfo.classList.remove('hidden');
        cardInfo.classList.add('visible');
        cardEdit.classList.remove('visible');
        editTrigger?.focus();
        editTrigger = null;
    };

    editButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            showEdit(button);
        });
    });

    closeEdit?.addEventListener('click', (event) => {
        event.preventDefault();
        hideEdit();
    });

    const fieldNewPassword = document.getElementById('new-password');
    const fieldRepeatPassword = document.getElementById('repeat-new-password');
    const errorRepeatMsg = document.getElementById('error-repeat');
    const changePasswordBtn = document.getElementById('change-password-btn');

    const validatePasswordConfirmation = () => {
        if (!fieldNewPassword || !fieldRepeatPassword || !errorRepeatMsg || !changePasswordBtn) return;
        const hasValues = fieldNewPassword.value.length > 0 && fieldRepeatPassword.value.length > 0;
        const matches = hasValues && fieldNewPassword.value === fieldRepeatPassword.value;
        errorRepeatMsg.innerText = hasValues && !matches ? 'Пароли не совпадают' : '';
        changePasswordBtn.disabled = !matches;
    };

    fieldNewPassword?.addEventListener('input', validatePasswordConfirmation);
    fieldRepeatPassword?.addEventListener('input', validatePasswordConfirmation);
    validatePasswordConfirmation();
});

// Read-only published content. Render server values as text, never as HTML.
pageScope.listen(document, 'click', async (event) => {
    const trigger = event.target.closest('[data-public-view]');
    if (!trigger) return;
    const dialog = document.createElement('dialog');
    dialog.className = 'profile-public-view';
    dialog.setAttribute('aria-labelledby', 'public-view-title');
    const header = document.createElement('div');header.className = 'profile-public-view__header';
    const title = document.createElement('h2');title.id = 'public-view-title';title.textContent = 'Загрузка…';
    const close = document.createElement('button');close.type = 'button';close.className = 'profile-public__file-open';close.textContent = 'Закрыть';
    header.append(title, close);
    const body = document.createElement('div');body.className = 'profile-public-view__body';body.setAttribute('aria-busy', 'true');body.textContent = 'Загружаем опубликованный материал…';
    dialog.append(header, body);pageScope.append(dialog);
    const controller = new AbortController();
    const dismiss = () => window.wspace.modalMotion.closeDialog(dialog);
    close.addEventListener('click', dismiss);
    dialog.addEventListener('cancel', e => {e.preventDefault();dismiss();});
    dialog.addEventListener('click', e => {if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)dismiss();}});
    dialog.addEventListener('close', () => {controller.abort();dialog.remove();trigger.focus();});
    window.wspace.modalMotion.openDialog(dialog);
    try {
        const response = await pageScope.fetch(trigger.dataset.publicView, {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}, signal:controller.signal});
        if(response.redirected) throw new Error('Сессия завершена. Войдите в систему заново.');
        const data = await response.json();
        if(!response.ok) throw new Error(data.error || 'Материал недоступен');
        title.textContent = data.title || 'Без названия';body.replaceChildren();
        const meta = document.createElement('p');meta.className = 'profile-public-view__meta';meta.textContent = ['Автор: @'+data.owner, data.status, data.priority, data.due_date ? 'Срок: '+data.due_date : null].filter(Boolean).join(' · ');
        const notice = document.createElement('p');notice.className = 'profile-public-view__meta';notice.textContent = 'Только просмотр. Владелец может снять публикацию в любой момент.';
        const content = document.createElement('div');content.className = 'profile-public-view__text';content.textContent = data.content || 'Текст отсутствует';body.append(meta, notice, content);
        for(const item of data.subtasks || []) {const row=document.createElement('p');row.textContent=(Number(item.is_completed)?'✓ ':'○ ')+item.title;body.append(row);}
        if(data.attachments?.length){const heading=document.createElement('h3');heading.textContent='Вложения заметки';body.append(heading);for(const file of data.attachments){const url=new URL(file.url,location.href);if(url.origin!==location.origin)continue;const link=document.createElement('a');link.className='profile-public__file-open';link.href=url.href;link.download=file.file_name;link.textContent='Скачать: '+file.file_name;body.append(link);}}
    } catch(error) {if(error.name!=='AbortError'){title.textContent='Не удалось открыть';body.textContent=error.message || 'Попробуйте ещё раз';}}
    finally {body.removeAttribute('aria-busy');}
});

// Личный журнал и тестовый прогон только читают данные, не запускают правила.
pageScope.listen(document, 'click', (event) => {
    const trigger = event.target.closest('[data-automation-journal]');
    if (!trigger || document.getElementById('profile-automation-journal-title')) return;
    const template = document.getElementById('profile-automation-journal');
    const dialog = template.content.firstElementChild.cloneNode(true);
    const close = dialog.querySelector('[data-journal-close]');
    const rule = dialog.querySelector('#profile-automation-rule');
    const rulesStatus = dialog.querySelector('[data-journal-rules-status]');
    const rulesMore = dialog.querySelector('[data-journal-rules-more]');
    const check = dialog.querySelector('[data-journal-check]');
    const checkStatus = dialog.querySelector('[data-journal-check-status]');
    const status = dialog.querySelector('[data-journal-status]');
    const operations = dialog.querySelector('[data-journal-operations]');
    const preview = dialog.querySelector('[data-journal-preview]');
    const previewStatus = dialog.querySelector('[data-journal-preview-status]');
    const historyMore = dialog.querySelector('[data-journal-history-more]');
    const historyStatus = dialog.querySelector('[data-journal-history-status]');
    const history = dialog.querySelector('[data-journal-history]');
    const more = dialog.querySelector('[data-journal-more]');
    const life = new AbortController();
    const api = '/api/automation/rules';
    const states = {
        pending: 'Ожидает подготовки', retry: 'Ожидает повтора',
        ready: 'Подготовлена', completed: 'Завершена', cancelled: 'Отменена', failed: 'Не выполнена',
    };
    const reasons = {
        rule_disabled: 'Правило отключено',
        rule_unavailable: 'Правило больше недоступно',
        access_revoked: 'Необходимые полномочия отозваны или аккаунт недоступен',
        module_unavailable: 'Необходимый модуль отключён или недоступен',
        event_unavailable: 'Событие больше недоступно в реестре',
        action_unavailable: 'Действие больше недоступно в реестре',
        condition_unavailable: 'Условие больше недоступно в реестре',
        scenario_invalid: 'Настройки сценария недействительны',
        source_unavailable: 'Исходное событие недоступно или уже неактуально',
        source_mismatch: 'Событие относится к другому источнику',
        invalid_event: 'Некорректное исходное событие',
        cycle_blocked: 'Производное событие не может запустить следующее правило',
        target_unavailable: 'Личная задача недоступна или уже неактивна',
        version_conflict: 'Версия задачи изменилась после настройки правила',
        target_quota_exceeded: 'Достигнут лимит личных задач',
        action_rejected: 'Действие отклонено',
        temporary_failure: 'Временный сбой, назначен повтор',
        retry_exhausted: 'Исчерпано допустимое число попыток',
        event_before_rule: 'Событие опубликовано до включения правила',
        already_processed: 'Операция по этому событию уже завершена или отменена',
        quota_deferred: 'Свободного места в очереди пока нет',
        retry_deferred: 'Время следующей попытки ещё не наступило',
    };
    const utc = new Intl.DateTimeFormat('ru', { dateStyle: 'short', timeStyle: 'short', timeZone: 'UTC' });
    let ruleCursor = null;
    let operationCursor = null;
    let operationRequest = null;
    let checkRequest = null;
    let previewRequest = null;
    let historyRequest = null;
    let historyCursor = null;
    let rulesLoading = false;
    const eventSelect = dialog.querySelector('[data-builder-event]');
    const actionSelect = dialog.querySelector('[data-builder-action]');
    const builder = dialog.querySelector('[data-builder-form]');
    const fields = dialog.querySelector('[data-builder-fields]');
    const builderStatus = dialog.querySelector('[data-builder-status]');
    const description = dialog.querySelector('[data-builder-description]');
    const save = dialog.querySelector('[data-builder-save]');
    const disable = dialog.querySelector('[data-journal-disable]');
    const summary = dialog.querySelector('[data-journal-summary]');
    const mutationStatus = dialog.querySelector('[data-journal-mutation-status]');
    const entries = new Map();
    const scenarios = [
        ['calendar.reminder_due','tasks.complete_personal','Напоминание календаря','Завершить личную задачу','events','calendar_event_uid'],
        ['calendar.reminder_due','tasks.create_personal','Напоминание календаря','Создать личную задачу','events','calendar_event_uid'],
        ['tasks.personal_completed','tasks.create_personal','Завершение личной задачи','Создать следующую задачу','tasks','source_task_uid'],
        ['tasks.board_completed','tasks.notify_board_member','Завершение общей задачи','Уведомить участника','shared_tasks','source_task_uid'],
        ['files.personal_uploaded','tasks.create_personal','Загрузка файла','Создать личную задачу','folders','source_folder_uid'],
        ['auto.maintenance_due','tasks.create_personal','Наступление срока ТО','Создать личную задачу','vehicles','source_vehicle_uid'],
        ['boards.task_card_color_changed','tasks.complete_personal','Изменение цвета карточки','Завершить связанную задачу','boards','source_board_uid'],
    ];
    const sourceLabels = {events:'Событие календаря',tasks:'Личная задача',shared_tasks:'Общая задача',
        folders:'Личная папка',vehicles:'Личный автомобиль',boards:'Визуальная доска',cards:'Карточка задачи',recipients:'Получатель'};
    const colors = {yellow:'Жёлтый',blue:'Синий',green:'Зелёный',pink:'Розовый',white:'Белый',ink:'Тёмный'};
    let available = [], generation = 0, writing = false, values = {}, fieldRequests = [];
    function scenarioName(item) {
        const match = scenarios.find(s => s[0] === item.event && s[1] === item.action);
        return match ? match[2] + ' → ' + match[3] : item.event + ' → ' + item.action;
    }
    function remember(item) {
        entries.set(String(item.id), item);
        const label = '№' + item.id + ' · ' + scenarioName(item) + (item.enabled ? '' : ' · отключено');
        const option = Array.from(rule.options).find(o => o.value === String(item.id));
        if (option) option.textContent = label;
        else rule.add(new Option(label,item.id));
        rule.disabled = false;
    }
    function resetFields() {
        generation++;
        fieldRequests.forEach(r => r.abort());
        fieldRequests = [];
        fields.replaceChildren();
        values = {};
        save.disabled = true;
        description.textContent = '';
        builderStatus.textContent = '';
    }
    function updateCatalog(catalog) {
        available = scenarios.filter(s => catalog?.events?.includes(s[0]) && catalog?.actions?.includes(s[1]));
        const current = eventSelect.value;
        eventSelect.replaceChildren(new Option('Выберите событие',''));
        for (const [id,label] of new Map(available.map(s => [s[0],s[2]]))) eventSelect.add(new Option(label,id));
        eventSelect.disabled = available.length === 0;
        if (!available.length) builderStatus.textContent = 'Нет доступных сценариев. Проверьте подключённые модули и права.';
        if (available.some(s => s[0] === current)) eventSelect.value = current;
        if (current && !selectedScenario()) updateActions();
    }
    function updateActions() {
        resetFields();
        actionSelect.replaceChildren(new Option('Выберите действие',''));
        for (const s of available.filter(s => s[0] === eventSelect.value)) actionSelect.add(new Option(s[3],s[1]));
        actionSelect.disabled = actionSelect.options.length === 1;
    }
    function selectedScenario() {
        return available.find(s => s[0] === eventSelect.value && s[1] === actionSelect.value);
    }
    function field(tag,label,key,container=fields) {
        const wrap=document.createElement('label');
        const control=document.createElement(tag);
        control.name=key;
        wrap.append(document.createTextNode(label),control);
        container.append(wrap);
        return control;
    }
    function picker(kind,key,container,onChange,parent=null,filter=()=>true) {
        const section=document.createElement('div');
        section.className='profile-automation-picker';
        container.append(section);
        const search=kind==='cards'?null:field('input','Поиск: '+sourceLabels[kind],key+'_search',section);
        if(search){search.type='search';search.maxLength=100;}
        const select=field('select',sourceLabels[kind],key,section);
        select.required=true;select.disabled=true;
        const button=document.createElement('button');
        button.type='button';button.textContent='Найти';
        const next=document.createElement('button');
        next.type='button';next.textContent='Ещё';next.hidden=true;
        const message=document.createElement('p');
        message.className='profile-public-view__meta';message.setAttribute('role','status');
        if(search)section.append(button);
        section.append(next,message);
        const ownGeneration=generation;
        let items=new Map(),offset=0,request=null,queryText='';
        const change=()=>{
            values[key]=items.get(select.value)||null;
            onChange?.();
            validateBuilder();
        };
        async function load(append=false) {
            request?.abort();
            const r=new AbortController();request=r;fieldRequests.push(r);
            select.disabled=true;button.disabled=true;next.disabled=true;
            message.textContent='Загрузка…';
            if(!append){offset=0;queryText=search?.value.trim()||'';items=new Map();next.hidden=true;select.replaceChildren(new Option('Выберите ресурс',''));change();}
            try {
                const params=new URLSearchParams({choices:kind,q:queryText,offset:String(offset)});
                if(parent!==null)params.set('parent',parent);
                const data=await read(api+'?'+params,null,r.signal);
                if(r.signal.aborted||ownGeneration!==generation||!section.isConnected)return;
                for(const item of data.items.filter(filter)){
                    items.set(item.id,item);
                    const taskStatuses={pending:'Ожидает',studying:'Изучается',in_progress:'В работе',review:'На проверке',completed:'Завершена',cancelled:'Отменена'};
                    const extra=[item.board_name,taskStatuses[item.status],colors[item.color]].filter(Boolean).join(' · ');
                    select.add(new Option(item.title+(extra?' · '+extra:''),item.id));
                }
                offset=data.next_offset;
                next.hidden=offset===null;
                message.textContent=items.size?'':'Нет подходящих ресурсов. Измените поиск или откройте следующую страницу.';
            }catch(error){
                if(!r.signal.aborted&&section.isConnected)message.textContent=error.message;
            }finally{
                fieldRequests=fieldRequests.filter(item=>item!==r);
                if(request===r&&section.isConnected){select.disabled=items.size===0;button.disabled=false;next.disabled=false;validateBuilder();}
            }
        }
        select.addEventListener('change',change);
        button.addEventListener('click',()=>void load());
        next.addEventListener('click',()=>void load(true));
        search?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();void load();}});
        void load();
    }
    function renderBuilder() {
        resetFields();
        const s=selectedScenario();
        if(!s)return;
        description.textContent='Правило применяется к новым событиям после создания. Прогноз доступен в журнале.';
        const dependent=document.createElement('div');
        const sourceChanged=()=>{
            dependent.replaceChildren();
            delete values.recipient;
            delete values.card;
            if(s[4]==='shared_tasks'&&values.source)picker('recipients','recipient',dependent,null,values.source.id);
            if(s[4]==='boards'&&values.source)picker('cards','card',dependent,null,values.source.id);
        };
        picker(s[4],'source',fields,sourceChanged);
        fields.append(dependent);
        if(s[0]==='calendar.reminder_due'&&s[1]==='tasks.complete_personal')
            picker('tasks','target',fields,null,null,item=>['pending','studying','in_progress','review'].includes(item.status));
        if(s[1]==='tasks.create_personal'){
            const title=field('input','Название новой задачи','title');title.required=true;title.maxLength=255;
            const detail=field('textarea','Описание (необязательно)','description');detail.maxLength=10000;
            const priority=field('select','Приоритет','priority');
            for(const [id,label] of [['low','Низкий'],['medium','Обычный'],['high','Высокий'],['urgent','Срочный']])priority.add(new Option(label,id));
            priority.value='medium';
        }
        if(s[4]==='boards'){
            const color=field('select','Цвет для завершения','color');
            for(const [id,label] of Object.entries(colors))color.add(new Option(label,id));
            color.value='green';
        }
        validateBuilder();
    }
    function payload() {
        const s=selectedScenario(),source=values.source;
        if(!s||!source)return null;
        const scenario={[s[5]]:source.id};
        if(s[1]==='tasks.create_personal'){
            const title=builder.elements.namedItem('title')?.value.trim();
            if(!title)return null;
            scenario.task_template={title,description:builder.elements.namedItem('description').value,priority:builder.elements.namedItem('priority').value};
        }else if(s[4]==='shared_tasks'){
            if(!values.recipient)return null;
            scenario.recipient_user_id=Number(values.recipient.id);
        }else if(s[4]==='boards'){
            if(!values.card)return null;
            Object.assign(scenario,{source_object_uid:values.card.id,task_uid:values.card.task_uid,
                color:builder.elements.namedItem('color').value,expected_version:values.card.version});
        }else{
            if(!values.target)return null;
            Object.assign(scenario,{task_uid:values.target.id,expected_version:values.target.version});
        }
        return {event:s[0],action:s[1],scenario};
    }
    function validateBuilder(){save.disabled=writing||!payload()||!builder.checkValidity();}
    async function write(path,input) {
        const csrf=document.querySelector('form[name="changeProfile"] input[name="csrf_token"]')?.value;
        const response=await pageScope.fetch(path,{method:'POST',cache:'no-store',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-Token':csrf||''},
            body:JSON.stringify(input),signal:life.signal});
        const data=await response.json().catch(()=>null);
        if(!response.ok||data?.status!=='ok')throw new Error(data?.message||'Не удалось сохранить правило. Повторите попытку.');
        return data.rule;
    }
    function showSelected(){
        const item=entries.get(rule.value);
        disable.disabled=writing||!item?.enabled;
        const params=item?.scenario;
        summary.textContent=item ? scenarioName(item)+(item.enabled?' · включено':' · отключено')
            +(params?.task_template?.title?' · '+params.task_template.title:'')
            +(params?.color?' · цвет: '+(colors[params.color]||'—'):'')
            +(params?.expected_version?' · версия задачи: '+params.expected_version:'') : '';
    }
    eventSelect.addEventListener('change',updateActions);
    actionSelect.addEventListener('change',renderBuilder);
    builder.addEventListener('input',validateBuilder);
    builder.addEventListener('submit',async e=>{
        e.preventDefault();
        const input=payload();if(writing||!input||!builder.reportValidity())return;
        writing=true;validateBuilder();showSelected();builderStatus.textContent='Сохранение…';
        try{
            const item=await write(api,input);if(life.signal.aborted)return;
            remember(item);rule.value=String(item.id);rule.dispatchEvent(new Event('change'));
            eventSelect.value='';updateActions();builderStatus.textContent='Правило создано.';
        }catch(error){if(!life.signal.aborted)builderStatus.textContent=error.message;}
        finally{writing=false;validateBuilder();showSelected();}
    });
    disable.addEventListener('click',async ()=>{
        const id=rule.value;if(writing||!entries.get(id)?.enabled)return;
        writing=true;showSelected();validateBuilder();mutationStatus.textContent='Отключение…';
        try{
            const item=await write(api+'/'+encodeURIComponent(id)+'/disable',{});if(life.signal.aborted)return;
            remember(item);if(rule.value===id){rule.dispatchEvent(new Event('change'));mutationStatus.textContent='Правило отключено.';}
        }catch(error){if(!life.signal.aborted)mutationStatus.textContent=error.message;}
        finally{writing=false;showSelected();validateBuilder();}
    });

    async function read(path, cursor, signal) {
        const query = cursor === null ? '' : '?before=' + encodeURIComponent(cursor);
        const unavailable = 'Не удалось загрузить. Попробуйте ещё раз.';
        const response = await pageScope.fetch(path + query, {
            cache: 'no-store', headers: { Accept: 'application/json' }, signal,
        }).catch(() => { throw new Error(unavailable); });
        if (response.status === 401 || response.redirected) throw new Error('Войдите в систему заново.');
        if (!response.ok) throw new Error(unavailable);
        const data = await response.json().catch(() => { throw new Error(unavailable); });
        if (data?.status !== 'ok') throw new Error(unavailable);
        return data;
    }

    async function loadRules() {
        if (rulesLoading) return;
        rulesLoading = true;
        rulesMore.setAttribute('aria-disabled', 'true');
        rulesStatus.textContent = 'Загрузка правил…';
        try {
            const data = await read(api, ruleCursor, life.signal);
            updateCatalog(data.catalog);
            for (const item of data.rules) remember(item);
            ruleCursor = data.next_before;
            rule.disabled = rule.options.length === 1;
            rulesStatus.textContent = rule.disabled ? 'У вас пока нет личных правил.' : '';
            if (ruleCursor === null && document.activeElement === rulesMore) (rule.disabled ? close : rule).focus();
            rulesMore.hidden = ruleCursor === null;
            rulesMore.textContent = 'Ещё правила';
        } catch (error) {
            if (life.signal.aborted) return;
            rulesStatus.textContent = error.message;
            rulesMore.hidden = false;
            rulesMore.textContent = 'Повторить загрузку правил';
        } finally {
            rulesLoading = false;
            rulesMore.removeAttribute('aria-disabled');
        }
    }

    async function loadOperations() {
        if (!rule.value || operationRequest) return;
        const request = new AbortController();
        operationRequest = request;
        more.setAttribute('aria-disabled', 'true');
        status.textContent = 'Загрузка операций…';
        try {
            const data = await read(api + '/' + encodeURIComponent(rule.value) + '/operations', operationCursor, request.signal);
            if (request.signal.aborted) return;
            for (const item of data.operations) {
                const row = document.createElement('li');
                const next = item.retry_at_utc ? new Date(item.retry_at_utc) : null;
                const retry = next && Number.isFinite(next.getTime()) ? ' · повтор: ' + utc.format(next) + ' UTC' : '';
                const label = Object.hasOwn(states, item.state) ? states[item.state] : 'Неизвестное состояние';
                const hasReason = ['retry', 'cancelled', 'failed'].includes(item.state);
                const reason = hasReason ? ' · причина: ' + (Object.hasOwn(reasons, item.reason_code)
                    ? reasons[item.reason_code] : 'Причина не сохранена') : '';
                row.textContent = '№' + item.id + ' · ' + label + ' · попыток: ' + item.attempts + retry + reason;
                operations.append(row);
            }
            operationCursor = data.next_before;
            status.textContent = operations.children.length ? 'Показано операций: ' + operations.children.length : 'Операций пока нет.';
            if (operationCursor === null && document.activeElement === more) rule.focus();
            more.hidden = operationCursor === null;
            more.textContent = 'Более ранние операции';
        } catch (error) {
            if (request.signal.aborted) return;
            status.textContent = error.message;
            more.hidden = false;
            more.textContent = 'Повторить загрузку операций';
        } finally {
            if (operationRequest === request) {
                operationRequest = null;
                more.removeAttribute('aria-disabled');
            }
        }
    }

    async function checkRule() {
        const selected = rule.value;
        if (!selected || checkRequest) return;
        const request = new AbortController();
        checkRequest = request;
        check.setAttribute('aria-disabled', 'true');
        checkStatus.textContent = 'Проверяем правило…';
        try {
            const data = await read(api + '/' + encodeURIComponent(selected), null, request.signal);
            if (request.signal.aborted) return;
            const result = data.rule;
            if (String(result?.id) !== selected || typeof result.valid !== 'boolean') {
                throw new Error('Не удалось проверить правило. Попробуйте ещё раз.');
            }
            remember(result);showSelected();
            checkStatus.textContent = result.valid ? 'Компоненты правила доступны. Действие не запускалось.'
                : (result.invalid_reason === 'disabled' ? 'Правило отключено.'
                    : Object.hasOwn(reasons, result.invalid_reason) ? reasons[result.invalid_reason] + '.' : 'Правило недоступно.');
        } catch (error) {
            if (!request.signal.aborted) checkStatus.textContent = error.message;
        } finally {
            if (checkRequest === request) {
                checkRequest = null;
                check.removeAttribute('aria-disabled');
            }
        }
    }

    async function loadHistory() {
        if (!rule.value || historyRequest) return;
        const request = new AbortController();
        historyRequest = request;
        historyMore.setAttribute('aria-disabled', 'true');
        historyStatus.textContent = 'Загрузка истории…';
        try {
            const data = await read(api + '/' + encodeURIComponent(rule.value) + '/history', historyCursor, request.signal);
            if (request.signal.aborted) return;
            for (const item of data.history) {
                const label = item.change === 'created' ? 'Правило создано'
                    : item.change === 'disabled' ? 'Правило отключено' : null;
                if (label === null) continue;
                const row = document.createElement('li');
                // Аудит хранит время сервера, не присваиваем ему неизвестный часовой пояс.
                const stamp = typeof item.occurred_at === 'string'
                    && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/.test(item.occurred_at)
                    ? item.occurred_at.slice(0, 19) + ' (время сервера)' : 'Время не указано';
                row.textContent = label + ' · ' + stamp;
                history.append(row);
            }
            historyCursor = data.next_before;
            historyStatus.textContent = history.children.length
                ? 'Показано изменений: ' + history.children.length : 'Сохранённых изменений нет.';
            if (historyCursor === null && document.activeElement === historyMore) rule.focus();
            historyMore.hidden = historyCursor === null;
            historyMore.textContent = 'Более ранние изменения';
        } catch (error) {
            if (request.signal.aborted) return;
            historyStatus.textContent = error.message;
            historyMore.hidden = false;
            historyMore.textContent = 'Повторить загрузку истории';
        } finally {
            if (historyRequest === request) {
                historyRequest = null;
                historyMore.removeAttribute('aria-disabled');
            }
        }
    }

    async function runPreview() {
        if (!rule.value || previewRequest) return;
        const request = new AbortController();
        previewRequest = request;
        preview.disabled = true;
        previewStatus.textContent = 'Проверка сценария…';
        try {
            const data = await read(api + '/' + encodeURIComponent(rule.value) + '/preview', null, request.signal);
            if (request.signal.aborted) return;
            const result = data.preview;
            if (typeof result?.would_execute !== 'boolean') throw new Error('Не удалось проверить сценарий.');
            const reason = Object.hasOwn(reasons, result.reason_code) ? reasons[result.reason_code] : 'Причина не определена';
            const date = result.occurred_at_utc ? new Date(result.occurred_at_utc) : null;
            const source = result.event_id && date && Number.isFinite(date.getTime())
                ? ' · ' + (entries.get(rule.value)?.event === 'calendar.reminder_due' ? 'напоминание' : 'событие') + ' №' + result.event_id + ', ' + utc.format(date) + ' UTC' : '';
            const action = entries.get(rule.value)?.action;
            const success = action === 'tasks.create_personal' ? 'Проверка пройдена: задача может быть создана.'
                : action === 'tasks.notify_board_member' ? 'Проверка пройдена: уведомление может быть отправлено.'
                : 'Проверка пройдена: задача может быть завершена.';
            previewStatus.textContent = (result.would_execute ? success
                : 'Действие не будет выполнено: ' + reason + '.') + source + ' Данные не изменены.';
        } catch (error) {
            if (!request.signal.aborted) previewStatus.textContent = error.message;
        } finally {
            if (previewRequest === request) {
                previewRequest = null;
                preview.disabled = !rule.value;
            }
        }
    }

    const dismiss = () => window.wspace.modalMotion.closeDialog(dialog);
    const abort = () => { life.abort(); fieldRequests.forEach(r=>r.abort()); operationRequest?.abort(); previewRequest?.abort(); historyRequest?.abort(); checkRequest?.abort(); };
    pageScope.onDispose(abort);
    close.addEventListener('click', dismiss);
    dialog.addEventListener('close', () => { abort(); dialog.remove(); trigger.focus(); });
    rulesMore.addEventListener('click', loadRules);
    more.addEventListener('click', loadOperations);
    check.addEventListener('click', checkRule);
    preview.addEventListener('click', runPreview);
    historyMore.addEventListener('click', loadHistory);
    rule.addEventListener('change', () => {
        showSelected();mutationStatus.textContent='';
        checkRequest?.abort();
        checkRequest = null;
        check.disabled = !rule.value;
        check.removeAttribute('aria-disabled');
        checkStatus.textContent = '';
        operationRequest?.abort();
        previewRequest?.abort();
        previewRequest = null;
        historyRequest?.abort();
        historyRequest = null;
        historyCursor = null;
        history.replaceChildren();
        historyStatus.textContent = '';
        historyMore.textContent = 'Показать историю';
        historyMore.hidden = false;
        historyMore.removeAttribute('aria-disabled');
        historyMore.disabled = !rule.value;
        preview.disabled = !rule.value;
        previewStatus.textContent = '';
        operationRequest = null;
        operationCursor = null;
        operations.replaceChildren();
        more.hidden = true;
        more.removeAttribute('aria-disabled');
        status.textContent = '';
        void loadOperations();
    });
    pageScope.append(dialog);
    window.wspace.modalMotion.openDialog(dialog);
    void loadRules();
});

});
