window.wspace.page.register('modules/boards/assets/boards.js', (scope) => {
    'use strict';
    const root = document.querySelector('[data-visual-boards]');
    if (!root) return;
    const find = (key) => root.querySelector('[data-board-' + key + ']');
    const create = find('create');
    const filter = find('filter');
    const edit = find('edit');
    const detail = find('detail');
    const list = find('list');
    const library = find('library');
    const back = find('back');
    const tools = find('tools');
    const settings = find('settings');

    // В мобильной оболочке нижняя навигация резервирует высоту холста.
    // Сам toolbar доски может переноситься на несколько строк. Ограничиваем
    // прокручиваемое содержимое details по действительной границе toolbar,
    // не меняя размеры холста, камеру, состояние полей или порядок действий.
    const mobileShell = window.matchMedia('(max-width: 900px)');
    const bottomControls = detail.querySelector('.board-workspace__bottom');
    const overlayPanels = [
        [tools, tools.querySelector('.board-viewport__objects')],
        [settings, settings.querySelector('.board-workspace__settings-body')],
    ];
    function syncOverlayRoom() {
        const mobile = mobileShell.matches && document.documentElement.classList.contains('workspace-mobile-nav-ready');
        const bottom = bottomControls.getBoundingClientRect();
        for (const [panel, content] of overlayPanels) {
            if (!mobile || detail.hidden || !panel.open || content.hidden || !bottom.height) {
                content.style.removeProperty('--board-panel-available-height');
                continue;
            }
            const room = Math.max(0, Math.floor(bottom.top - content.getBoundingClientRect().top - 8));
            content.style.setProperty('--board-panel-available-height',room + 'px');
        }
    }
    const overlayResize = scope.observer(ResizeObserver,syncOverlayRoom);
    overlayResize.observe(detail);
    overlayResize.observe(bottomControls);
    for (const [panel] of overlayPanels) {
        overlayResize.observe(panel.querySelector(':scope > summary'));
        scope.listen(panel,'toggle',syncOverlayRoom);
    }
    scope.listen(mobileShell,'change',syncOverlayRoom);

    // На узком экране открытая панель не должна перекрывать переключатель соседней.
    // Состояние полей при закрытии details сохраняется.
    const compactPanels = window.matchMedia('(max-width: 720px)');
    function keepPanelAccessible(panel, other) {
        if (compactPanels.matches && panel.open && other.open) other.open = false;
    }
    for (const [panel, other] of [[tools,settings],[settings,tools]]) {
        scope.listen(panel.querySelector(':scope > summary'),'click',()=>{
            if (compactPanels.matches && !panel.open) other.open = false;
        });
    }
    scope.listen(tools,'toggle',()=>keepPanelAccessible(tools,settings));
    scope.listen(settings,'toggle',()=>keepPanelAccessible(settings,tools));
    scope.listen(compactPanels,'change',()=>{
        if (settings.contains(document.activeElement)) keepPanelAccessible(settings,tools);
        else keepPanelAccessible(tools,settings);
    });

    function setBoardWorkspace(open) {
        detail.hidden = !open;
        library.hidden = open;
        root.toggleAttribute('data-workspace-viewport',open);
        if (!open) {
            tools.open = false;
            settings.open = false;
        }
    }

    function showLibrary(focusUid, clearDeepLink = false) {
        setBoardWorkspace(false);
        if (!clearDeepLink) return;
        const url = new URL(location.href);
        if (url.searchParams.has('board') || url.searchParams.has('thread')) {
            url.searchParams.delete('board');
            url.searchParams.delete('thread');
            window.history.replaceState(window.history.state,'',url);
        }
        const previous = [...list.querySelectorAll('button[data-uid]')].find(button=>button.dataset.uid===focusUid);
        (previous ?? find('library-heading')).focus({preventScroll:true});
    }
    const inviteForm = find('invite');
    const inbox = find('inbox');
    const access = find('access');
    const roles = {owner:'Владелец',viewer:'Просмотр',commenter:'Комментарии',editor:'Редактирование'};
    let inboxPage = 1;
    let retryListPage = 1, retryInboxPage = 1;
    const feedback = find('feedback');
    const csrf = root.querySelector('[name="csrf_token"]').value;
    const fieldsets = root.querySelectorAll('fieldset');
    const labels = {active:'Активна',archived:'В архиве',deleted:'В корзине'};
    const missingCardReference = o => o?.type === 'resource' ? !o.resource_uid
        : o && ['image','file','link'].includes(o.type) && !o.file_ref;
    let selected = null;
    let query = {state:'active',q:''};
    let page = 1;
    let pending = null;
    let canvasPending = null;
    let canvasDraft = null;
    const history = {board:null,version:null,undo:[],redo:[]};
    let busy = false;
    let conflict = null;
    const viewBoard = setupViewport();

    const id = () => Array.from(crypto.getRandomValues(new Uint8Array(16)),
        (byte) => byte.toString(16).padStart(2, '0')).join('');

    async function request(url, payload = null, workspaceReadOnly = false) {
        const headers = {Accept:'application/json'};
        if (payload) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = csrf;
        }
        const response = await scope.fetch(url, {method:payload ? 'POST' : 'GET',headers,credentials:'same-origin',workspaceReadOnly,
            body:payload ? JSON.stringify(payload) : undefined});
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) {
            const error = new Error(data?.message || ({
                401:'Сессия истекла.',403:'Операция недоступна.',404:'Доска не найдена или недоступна.',
                409:'Доска изменилась. Проверьте текущее состояние.',
            })[response.status] || 'Сервер не подтвердил операцию.');
            error.status = response.status;
            error.code = data?.error;
            throw error;
        }
        return data;
    }

    async function run(operation, progress = 'Загрузка…') {
        if (busy) return;
        busy = true;
        root.setAttribute('aria-busy','true');
        fieldsets.forEach((fieldset) => { fieldset.disabled = true; });
        feedback.textContent = progress;
        try { feedback.textContent = await operation() || ''; }
        catch (error) {
            if (error.name !== 'AbortError') feedback.textContent = error.status ? error.message : 'Нет связи. Повторите действие.';
        } finally {
            busy = false;
            root.setAttribute('aria-busy','false');
            fieldsets.forEach((fieldset) => { fieldset.disabled = false; });
            updateCanvasControls();
        }
    }

    function setupViewport() {
        const panel = find('viewport');
        const surface = find('surface');
        const world = find('world');
        const presenceLayer = find('presence-layer');
        let cursor = null;
        let peers = [];
        const peerColors = ['#9d174d','#0e7490','#4f46e5','#a16207','#047857','#9333ea'];
        const grid = find('grid');
        const guides = find('guides');
        const minimap = find('minimap');
        const regionNav = find('region-nav');
        const regionChoice = find('region-choice');
        const dialog = find('presentation');
        const stage = find('presentation-stage');
        const clip = find('presentation-clip');
        let presentation = null;
        const pointers = new Map();
        const minZoom = .1;
        const maxZoom = 8;
        const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
        const fresh = () => ({x:0,y:0,zoom:1,grid:true,guides:true});
        let camera = fresh();
        let uid = null;
        let mapBox = null;
        let frame = 0;
        let saveTimer = 0;
        const key = () => 'notes.boards.viewport.v1:' + root.dataset.viewerId + ':' + uid;

        function save() {
            clearTimeout(saveTimer);
            saveTimer = 0;
            if (uid && !presentation) {
                try { localStorage.setItem(key(), JSON.stringify(camera)); } catch (_) { /* Optional preference. */ }
            }
        }

        function read() {
            try {
                const state = JSON.parse(localStorage.getItem(key()));
                if (state && [state.x,state.y,state.zoom].every(Number.isFinite) && state.zoom > 0) {
                    return {x:state.x,y:state.y,zoom:Math.min(state.zoom,maxZoom),
                        grid:state.grid !== false,guides:state.guides !== false};
                }
            } catch (_) { /* Invalid or unavailable local storage. */ }
            return fresh();
        }

        function contentBounds() {
            if (!world.childElementCount) return null;
            const box = world.getBBox();
            return box.width || box.height ? box : null;
        }

        function attrs(node, values) {
            for (const [name,value] of Object.entries(values)) node.setAttribute(name, value);
        }

        function render() {
            frame = 0;
            const w = surface.clientWidth;
            const h = surface.clientHeight;
            if (panel.hidden || !w || !h) return;
            const {x,y,zoom} = camera;
            const rw = w / zoom;
            const rh = h / zoom;
            const tx = w / 2 - x * zoom;
            const ty = h / 2 - y * zoom;
            const gridSize = 32 * zoom * 2 ** Math.max(0, Math.ceil(Math.log2(16 / (32 * zoom))));
            const pixelRemainder = (v) => ((v % gridSize) + gridSize) % gridSize + 'px';
            surface.toggleAttribute('data-grid',camera.grid);
            surface.style.setProperty('--board-grid-size',gridSize + 'px');
            surface.style.setProperty('--board-grid-x',pixelRemainder(tx));
            surface.style.setProperty('--board-grid-y',pixelRemainder(ty));
            const transform = 'translate(' + tx + ' ' + ty + ') scale(' + zoom + ')';
            world.setAttribute('transform',transform);
            presenceLayer.setAttribute('transform',transform);
            drawCursors();
            find('guide-lines').setAttribute('visibility',camera.guides ? 'visible' : 'hidden');
            attrs(find('axis-x'),{x1:0,y1:ty,x2:w,y2:ty});
            attrs(find('axis-y'),{x1:tx,y1:0,x2:tx,y2:h});
            find('zoom-level').value = (zoom < .01 ? '<1' : Math.round(zoom * 100)) + '%';
            find('zoom-in').disabled = zoom === maxZoom;
            find('zoom-out').disabled = zoom <= minZoom;

            const content = contentBounds();
            const mx0 = Math.min(0,x - rw,content?.x ?? 0);
            const my0 = Math.min(0,y - rh,content?.y ?? 0);
            const mx1 = Math.max(0,x + rw,content ? content.x + content.width : 0);
            const my1 = Math.max(0,y + rh,content ? content.y + content.height : 0);
            const scale = Math.min(116 / (mx1 - mx0),68 / (my1 - my0));
            const ox = (128 - (mx1 - mx0) * scale) / 2 - mx0 * scale;
            const oy = (80 - (my1 - my0) * scale) / 2 - my0 * scale;
            mapBox = {scale,ox,oy};
            attrs(find('map-window'),{x:ox + (x - rw / 2) * scale,y:oy + (y - rh / 2) * scale,
                width:rw * scale,height:rh * scale});
            attrs(find('map-content'),{x:ox + (content?.x ?? 0) * scale,y:oy + (content?.y ?? 0) * scale,
                width:(content?.width ?? 0) * scale,height:(content?.height ?? 0) * scale});
            find('map-origin').setAttribute('d','M ' + (ox - 3) + ' ' + oy + ' h 6 M ' + ox + ' ' + (oy - 3) + ' v 6');
        }

        function refresh() {
            if (!frame) frame = requestAnimationFrame(render);
        }

        function changed() {
            refresh();
            clearTimeout(saveTimer);
            if (!presentation) saveTimer = setTimeout(save,180);
        }

        function focusBox(box) {
            if (box) {
                camera.x = box.x + box.width / 2;
                camera.y = box.y + box.height / 2;
                camera.zoom = Math.min(maxZoom,
                    Math.max(1,surface.clientWidth - 48) / Math.max(1,box.width),
                    Math.max(1,surface.clientHeight - 48) / Math.max(1,box.height)
                );
            } else {
                Object.assign(camera,{x:0,y:0,zoom:1});
            }
            changed();
        }

        function fit() { focusBox(contentBounds()); }

        function zoomTo(zoom, fromX = 0, fromY = 0, toX = fromX, toY = fromY) {
            zoom = clamp(zoom,Math.min(camera.zoom,minZoom),maxZoom);
            camera.x += fromX / camera.zoom - toX / zoom;
            camera.y += fromY / camera.zoom - toY / zoom;
            camera.zoom = zoom;
            changed();
        }

        function pan(dx,dy) {
            camera.x += dx / camera.zoom;
            camera.y += dy / camera.zoom;
            changed();
        }

        function offset(x,y) {
            const rect = surface.getBoundingClientRect();
            return [x - rect.left - surface.clientLeft - surface.clientWidth / 2,
                y - rect.top - surface.clientTop - surface.clientHeight / 2];
        }

        const form = find('object-form');
        const fields = form.elements;
        const palette = {yellow:'#fef08a',blue:'#93c5fd',green:'#86efac',pink:'#f9a8d4',white:'#ffffff',ink:'#302c35'};
        const strokes = {yellow:'#785716',blue:'#1e40af',green:'#166534',pink:'#9d174d',white:'#64748b',ink:'#302c35'};
        const labels = {sticky:'Стикер',text:'Текст',rectangle:'Прямоугольник',ellipse:'Овал',diamond:'Ромб',
            line:'Линия',arrow:'Стрелка',stroke:'Штрих',connector:'Соединитель',image:'Изображение',file:'Вложение',link:'Ссылка на файл',resource:'Карточка ресурса',frame:'Фрейм',area:'Область',terminator:'Начало / конец',data:'Ввод / вывод',topic:'Тема карты'};
        const regionType = type => type === 'frame' || type === 'area';
        const diagramShapes = {
            terminator:['Начало','green',152,70],rectangle:['Процесс','blue',160,88],
            diamond:['Решение?','yellow',160,104],data:['Ввод / вывод','white',176,84],
            topic:['Новая тема','blue',176,76]
        };
        // Предустановки описывают только обычные редактируемые объекты доски.
        const templates = {
            flow: {
                title:'Блок-схема: процесс',description:'Начало, входные данные, шаг и конец.',
                nodes:[['terminator',0,0,'Начало'],['data',0,132,'Входные данные'],['rectangle',0,264,'Обработка'],['terminator',0,396,'Конец']],
                edges:[[0,1],[1,2],[2,3]]
            },
            decision: {
                title:'Блок-схема: развилка',description:'Решение с подписанными ветвями «Да» и «Нет».',
                nodes:[['terminator',0,0,'Начало'],['diamond',0,138,'Условие?'],['rectangle',-154,296,'Выполнить'],['rectangle',154,296,'Уточнить'],
                    ['terminator',0,441,'Конец']],
                edges:[[0,1],[1,2,'Да'],[1,3,'Нет'],[2,4],[3,4]]
            },
            mind: {
                title:'Интеллект-карта',description:'Центральная тема, четыре ветви и место для деталей.',
                nodes:[['topic',0,0,'Главная тема','yellow'],['topic',-240,-90,'Цели'],['topic',-240,90,'Ресурсы','green'],
                    ['topic',240,-90,'Вопросы','pink'],['topic',240,90,'Дальше']],
                edges:[[0,1],[0,2],[0,3],[0,4]]
            },
            brainstorm: {
                title:'Мозговой штурм',description:'Три стикера: идеи, вопросы, следующие шаги.',
                nodes:[['sticky',-216,0,'Идеи','yellow'],['sticky',0,0,'Вопросы','pink'],['sticky',216,0,'Следующие шаги','green']],
                edges:[]
            },
        };
        const isRegion = o => regionType(o.type);
        const fileType = type => ['image','file','link'].includes(type);
        const cardType = type => type === 'resource' || fileType(type);
        const hasBox = o => 'width' in o;
        const isBlock = o => hasBox(o) && !isRegion(o) && !cardType(o.type);
        const boxRotation = o => o.rotation ? `rotate(${o.rotation} ${o.x+o.width/2} ${o.y+o.height/2})` : '';
        const spanType = (type) => type === 'line' || type === 'arrow';
        const svg = (tag, values = {}, text = null) => {
            const node = document.createElementNS('http://www.w3.org/2000/svg',tag);
            attrs(node,values);
            if (text !== null) node.textContent = text;
            return node;
        };
        let items = [];
        let activeObject = null;
        let selection = new Set();
        let gesture = null;
        let skipClick = false;
        let editable = false;
        let placing = null;

        function rotated(point, center, degrees) {
            const a = degrees * Math.PI / 180;
            const x = point[0]-center[0], y = point[1]-center[1];
            return [center[0]+x*Math.cos(a)-y*Math.sin(a),center[1]+x*Math.sin(a)+y*Math.cos(a)];
        }

        function shapeEdge(o, point) {
            const center = [o.x + o.width/2,o.y + o.height/2];
            point = rotated(point,center,-(o.rotation ?? 0));
            const dx = (point[0] - center[0]) / (o.width / 2);
            const dy = (point[1] - center[1]) / (o.height / 2);
            let dataFactor = null;
            if (o.type === 'data') {
                // In normalized local coordinates the slanted sides are x + .2y = ±.8.
                dataFactor = Math.max(Math.abs(dy),Math.abs(dx+.2*dy)/.8);
            }
            const extent = dataFactor ?? (o.type === 'ellipse' ? Math.hypot(dx,dy)
                : o.type === 'diamond' ? Math.abs(dx) + Math.abs(dy) : Math.max(Math.abs(dx),Math.abs(dy)));
            if (!extent) return center;
            return rotated([center[0] + dx * (o.width/2) / extent,center[1] + dy * (o.height/2) / extent],center,o.rotation ?? 0);
        }

        const layer = (o) => o.layer ?? (hasBox(o) ? 0 : -1);
        const ordered = (objects) => [...objects].sort((a,b) => layer(a)-layer(b));
        const polyline = (points) => points.map(p=>p.join(',')).join(' ');

        function fileUrl(href) {
            if (typeof href !== 'string' || !/^\/files\/(?:get\/[1-9][0-9]*\/|spaces\/global\/download\/[1-9][0-9]*\/(?:\?preview=1)?)$/.test(href)) {
                return null;
            }
            const [path,query] = href.split('?');
            return window.wspace.path(path) + (query ? '?' + query : '');
        }
        function resourceUrl(href) {
            if (typeof href !== 'string' || !/^\/(?:notes\/[A-Za-z0-9._-]{1,64}\/edit|tasks\/\?task=[A-Za-z0-9._-]{1,64}|calendar\/\?event=[A-Za-z0-9._-]{1,64})$/.test(href)) return null;
            const [path,query] = href.split('?');
            return window.wspace.path(path) + (query ? '?' + query : '');
        }
        function renderCard(group,o,stroke) {
            const {x,y,width,height} = o;
            const isResource = o.type === 'resource';
            const data = isResource ? o.resource : o.file;
            const href = isResource && o.resource_kind !== 'file' ? resourceUrl(data?.href) : fileUrl(data?.href);
            const preview = fileUrl(o.file?.preview_href);
            group.append(svg('rect',{x,y,width,height,rx:4,fill:'#f8fafc',stroke,
                'stroke-width':1.5,class:'board-object__outline'}));
            const inner = svg('foreignObject',{x,y,width,height,'pointer-events':'none'});
            const card = document.createElement('div');
            card.className = 'board-file-card';
            if (o.type === 'image' && href && preview) {
                const img = document.createElement('img');
                img.className = 'board-file-card__preview';
                img.alt = o.file.title;
                img.loading = 'lazy';
                img.referrerPolicy = 'no-referrer';
                img.src = preview;
                card.append(img);
            }
            if (href) {
                const link = document.createElement('a');
                link.className = 'board-file-card__link';
                link.style.pointerEvents = 'auto';
                link.href = href;
                if (!isResource) {
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                } else if (o.resource_kind === 'file') link.setAttribute('download','');
                link.textContent = data.title;
                card.append(link);
                if ((o.type === 'file' || isResource) && data.subtitle) {
                    const detail = document.createElement('small');
                    detail.textContent = data.subtitle;
                    card.append(detail);
                }
            } else {
                card.textContent = isResource ? 'Ресурс недоступен' : 'Файл недоступен';
            }
            group.append(inner);
            inner.append(card);
        }

        function drawCursors() {
            presenceLayer.replaceChildren(...(presentation ? [] : peers.flatMap(peer => {
                if (!peer.cursor) return [];
                const [x,y] = peer.cursor;
                const mark = svg('g',{'data-board-peer-id':peer.user_id,transform:'translate('+x+' '+y+') scale('+(1/camera.zoom)+')'});
                mark.append(svg('path',{d:'M0 0 L6 18 L9 10 L18 9 Z',fill:peerColors[peer.user_id%peerColors.length],
                    stroke:'white','stroke-width':1.2}),svg('text',{x:11,y:24,class:'board-peer__label'},'ID '+peer.user_id));
                return [mark];
            })));
        }

        function markPeers() {
            const colors = new Map();
            if (!presentation) for (const peer of peers) for (const key of peer.selection) {
                if (!colors.has(key)) colors.set(key,peerColors[peer.user_id%peerColors.length]);
            }
            for (const node of world.children) {
                const color = colors.get(node.dataset.boardObjectUid);
                node.toggleAttribute('data-board-peer-selected',Boolean(color));
                if (color) node.style.setProperty('--board-peer-color',color);
                else node.style.removeProperty('--board-peer-color');
            }
        }

        function showPeers(value) {
            peers = value;
            const state = find('presence');
            state.hidden = !uid || !peers.length;
            state.textContent = peers.length ? 'На доске сейчас: ' + peers.map(peer => 'ID '+peer.user_id).join(', ') : '';
            markPeers();
            drawCursors();
        }

        // The export renderer shares shape geometry but emits only inert SVG elements.
        function exportLabel(x,y,width,height,content,options={}) {
            const node = svg('svg',{x,y,width,height,overflow:'hidden'});
            const {color='#172033',bold=false,italic=false} = options;
            const size = 14, lineHeight = 17, pad = 5;
            const text = svg('text',{fill:color,'font-size':size,'font-family':'sans-serif',
                'font-weight':bold ? 'bold' : 'normal','font-style':italic ? 'italic' : 'normal'});
            const measure = document.createElement('canvas').getContext('2d');
            measure.font = (italic ? 'italic ' : '') + (bold ? 'bold ' : '') + size + 'px sans-serif';
            let count = 0;
            const add = line => text.append(svg('tspan',{x:pad,y:size+pad+lineHeight*count++},line.trimEnd()));
            for (const paragraph of String(content).split('\n')) {
                if (lineHeight*count+size+pad > height) break;
                let pending = '';
                for (const ch of paragraph) {
                    if (pending && measure.measureText(pending+ch).width > width-2*pad) {
                        add(pending);
                        pending = '';
                        if (lineHeight*count+size+pad > height) break;
                    }
                    pending += ch;
                }
                if (lineHeight*count+size+pad <= height) add(pending);
            }
            node.append(text);
            return node;
        }

        function renderObjects(objects = items, output = null, images = new Map()) {
            const exporting = output !== null;
            const indexed = new Map(objects.map(o => [o.uid,o]));
            const nodes = [];
            for (const o of ordered(objects).sort((a,b)=>Number(isRegion(b))-Number(isRegion(a)))) {
                if (!exporting && presentation && isRegion(o)) continue;
                const group = svg('g',exporting ? {} : {'data-board-object-uid':o.uid});
                if (!exporting) {
                    group.toggleAttribute('data-board-object-selected',!presentation && selection.has(o.uid));
                    group.toggleAttribute('data-board-object-locked',o.locked === true);
                }
                const title = o.text || o.caption || o.file?.title || o.resource?.title;
                group.append(svg('title',{},labels[o.type] + (title ? ': ' + title : '')));
                const stroke = strokes[o.color];
                if (hasBox(o) && o.rotation) group.setAttribute('transform',boxRotation(o));
                if (isRegion(o)) {
                    const {x,y,width,height} = o;
                    if (!exporting) group.setAttribute('data-board-region-kind',o.type);
                    group.append(svg('rect',{x,y,width,height,rx:4,fill:'none',stroke,
                        'stroke-width':o.type==='frame' ? 3 : 2,'stroke-dasharray':o.type==='area' ? '8 6' : 'none',
                        'pointer-events':'stroke',class:'board-object__outline'}));
                    group.append(svg('text',{x:x+6,y:y-8,fill:exporting ? '#172033' : 'currentColor',class:'board-region__label'},o.text));
                } else if (cardType(o.type)) {
                    if (!exporting) renderCard(group,o,stroke);
                    else {
                        const {x,y,width,height} = o, data = images.get(o.uid);
                        group.append(svg('rect',{x,y,width,height,rx:4,fill:'#f8fafc',stroke,'stroke-width':1.5}));
                        if (data) group.append(svg('image',{x,y,width,height,href:data}));
                        else group.append(exportLabel(x,y,width,height,o.type==='resource' ? o.resource?.title || 'Ресурс недоступен' : o.file?.title || 'Файл недоступен'));
                    }
                } else if (isBlock(o)) {
                    const {x,y,width:w,height:h} = o;
                    const props = {class:'board-object__outline',fill:o.type === 'text' ? 'transparent' : palette[o.color],
                        stroke:o.type === 'text' && (exporting || presentation || !selection.has(o.uid)) ? 'transparent' : stroke,'stroke-width':1.5};
                    if (o.type === 'ellipse') group.append(svg('ellipse',{...props,cx:x+w/2,cy:y+h/2,rx:w/2,ry:h/2}));
                    else if (o.type === 'diamond') group.append(svg('polygon',{...props,points:[[x+w/2,y],[x+w,y+h/2],[x+w/2,y+h],[x,y+h/2]].map(p=>p.join(',')).join(' ')}));
                    else if (o.type === 'data') group.append(svg('polygon',{...props,points:polyline([[x+w*.2,y],[x+w,y],[x+w*.8,y+h],[x,y+h]])}));
                    else group.append(svg('rect',{...props,x,y,width:w,height:h,
                        rx:o.type === 'terminator' || o.type === 'topic' ? Math.min(h/2,w/2) : o.type === 'sticky' ? 5 : 2}));
                    if (o.text) {
                        const narrow = ['diamond','ellipse','data','terminator','topic'].includes(o.type);
                        const text = svg('foreignObject',{x:x+(narrow?w/5:0),y:y+(narrow?h/5:0),
                            width:narrow?w*.6:w,height:narrow?h*.6:h,'pointer-events':'none'});
                        const color = o.type === 'text' ? stroke : o.color === 'ink' ? '#fff' : '#172033';
                        if (exporting) {
                            group.append(exportLabel(x+(narrow?w/5:0),y+(narrow?h/5:0),narrow?w*.6:w,narrow?h*.6:h,
                                o.text,{color,bold:o.bold,italic:o.italic}));
                            nodes.push(group);
                            continue;
                        }
                        const label = document.createElement('div');
                        label.className = 'board-object__label';
                        label.style.color = color;
                        label.style.fontWeight = o.bold ? 'bold' : 'normal';
                        label.style.fontStyle = o.italic ? 'italic' : 'normal';
                        label.textContent = o.text;
                        text.append(label);
                        group.append(text);
                    }
                } else if (o.type === 'stroke') {
                    const path = {points:polyline(o.points),fill:'none','stroke-linecap':'round','stroke-linejoin':'round'};
                    group.append(svg('polyline',{...path,stroke:'transparent','stroke-width':14}),
                        svg('polyline',{...path,class:'board-object__outline',stroke,'stroke-width':3}));
                } else {
                    let {x,y,x2,y2} = o;
                    if (o.type === 'connector') {
                        const a = indexed.get(o.from), b = indexed.get(o.to);
                        if (!a || !b) continue;
                        [x,y] = shapeEdge(a,[b.x+b.width/2,b.y+b.height/2]);
                        [x2,y2] = shapeEdge(b,[a.x+a.width/2,a.y+a.height/2]);
                    }
                    const line = {x1:x,y1:y,x2,y2,stroke};
                    group.append(svg('line',{...line,stroke:'transparent','stroke-width':14}),
                        svg('line',{...line,class:'board-object__outline','stroke-width':2.5}));
                    if (o.type === 'arrow' || o.type === 'connector') {
                        const angle = Math.atan2(y2-y,x2-x);
                        group.append(svg('path',{fill:'none',stroke,'stroke-width':2.5,
                            d:'M '+(x2-13*Math.cos(angle-.45))+' '+(y2-13*Math.sin(angle-.45))+' L '+x2+' '+y2+
                            ' L '+(x2-13*Math.cos(angle+.45))+' '+(y2-13*Math.sin(angle+.45))}));
                    }
                    if (o.type === 'connector' && o.caption) {
                        group.append(svg('text',{x:(x+x2)/2,y:(y+y2)/2-8,'text-anchor':'middle',class:'board-connector__caption'},o.caption));
                    }
                }
                nodes.push(group);
            }
            if (exporting) { output.replaceChildren(...nodes); return; }
            world.replaceChildren(...nodes);
            markPeers();
            if (presentation) world.setAttribute('clip-path','url(#visualBoardPresentationClip)');
            else world.removeAttribute('clip-path');
            refresh();
        }

        function option(caption,value) {
            return new Option(caption,value);
        }

        function cancelPlacement() {
            placing = null;
            surface.removeAttribute('data-placing');
            find('object-place').textContent = fields.kind.value === 'stroke' ? 'Рисовать на холсте' : 'Поставить на холсте';
            find('object-hint').textContent = '';
        }

        function members(uid) {
            const object = items.find(o => o.uid === uid);
            return object?.group ? items.filter(o => o.group === object.group).map(o=>o.uid) : object ? [uid] : [];
        }

        function showEditor(requested = null, multiple = null) {
            if (canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            selection = new Set(multiple === null ? members(requested) : multiple.filter(uid=>items.some(o=>o.uid===uid)));
            const selectedObject = items.find(o => o.uid === requested)
                ?? items.find(o => selection.has(o.uid));
            activeObject = selectedObject?.uid ?? null;
            cancelPlacement();
            const indexes = items.map((o,i) => {
                const title = o.text || o.caption || o.file?.title || o.resource?.title;
                return [o,labels[o.type] + ' ' + (i+1) + (title ? ': ' + title.slice(0,40) : '')];
            });
            fields.existing.replaceChildren(option('Новый объект',''),...indexes.map(([o,name])=>option(name,o.uid)));
            fields.existing.value = activeObject ?? '';
            fields.additional.replaceChildren(option('Выберите объект',''),...indexes.filter(([o])=>!selection.has(o.uid)).map(([o,name])=>option(name,o.uid)));
            for (const key of ['width','height','rotation']) fields[key].value = selectedObject?.[key] ?? (key === 'rotation' ? 0 : '');
            find('object-selection').textContent = selection.size ? `Выбрано: ${selection.size}` : '';
            find('object-tools').hidden = !selection.size;
            for (const key of ['from','to']) {
                fields[key].replaceChildren(option('Выберите объект',''),...indexes.filter(([o])=>isBlock(o)).map(([o,name])=>option(name,o.uid)));
                fields[key].value = selectedObject?.[key] ?? '';
            }
            fields.kind.disabled = Boolean(selectedObject);
            fields.kind.value = selectedObject?.type ?? 'sticky';
            fields.color.value = selectedObject?.color ?? 'yellow';
            fields.label.value = selectedObject?.text ?? '';
            fields.bold.checked = selectedObject?.bold ?? false;
            fields.italic.checked = selectedObject?.italic ?? false;
            fields.region_name.value = selectedObject && isRegion(selectedObject) ? selectedObject.text : '';
            fields.file_reference.value = selectedObject?.file_ref ?? '';
            fields.file_query.value = '';
            fields.resource_kind.value = selectedObject?.resource_kind ?? 'note';
            fields.resource_query.value = '';
            fields.resource_choice.replaceChildren(option('Выберите ресурс',''));
            if (selectedObject?.resource_uid && selectedObject.resource) {
                fields.resource_choice.append(option(selectedObject.resource.title,selectedObject.resource_uid));
                fields.resource_choice.value = selectedObject.resource_uid;
            }
            fields.connector_caption.value = selectedObject?.caption ?? '';
            fields.child_topic.value = '';
            fields.shape_set.value = '';
            fields.file_choice.replaceChildren(option('Выберите файл',''));
            form.hidden = !editable;
            tools.hidden = !editable;
            surface.toggleAttribute('data-editable',editable);
            updateEditorType();
            renderRegionNav(selectedObject?.uid);
            renderObjects();
        }

        function updateEditorType() {
            const kind = fields.kind.value;
            const object = items.find(o=>o.uid===activeObject);
            const region = regionType(kind);
            const attachment = fileType(kind);
            find('object-files').hidden = !attachment;
            find('object-resource').hidden = kind !== 'resource';
            find('object-style').hidden = cardType(kind) || region || kind === 'connector' || kind === 'stroke' || spanType(kind);
            find('object-region-name').hidden = !region;
            fields.region_name.required = region;
            find('object-geometry').hidden = !object || !hasBox(object);
            fields.width.max = fields.height.max = region ? '10000' : '1600';
            find('object-remove').disabled = Boolean(object?.locked);
            find('object-save').disabled = Boolean(object?.locked) || (kind === 'stroke' && !object);
            find('object-anchors').hidden = kind !== 'connector';
            find('topic-tools').hidden = object?.type !== 'topic' || Boolean(object.locked);
            find('object-remove').hidden = !activeObject;
            find('object-place').hidden = Boolean(activeObject) || kind === 'connector';
            find('object-place').textContent = kind === 'stroke' ? 'Рисовать на холсте' : 'Поставить на холсте';
            find('object-save').textContent = activeObject ? 'Сохранить оформление' : kind === 'connector' ? 'Соединить' : 'Добавить в центр';
        }

        let draftTimer = 0;
        function flushDraft() {
            if (!canvasDraft || canvasPending || busy) return;
            clearTimeout(draftTimer);
            saveObject();
        }
        scope.onDispose(() => clearTimeout(draftTimer));

        function saveObject(point = null, end = null) {
            if (!editable || !selected || busy || canvasPending) return;
            const prev = items.find(o => o.uid === activeObject);
            const type = fields.kind.value;
            if (prev?.locked || (type === 'stroke' && !prev)) return;
            const o = prev ? {...prev} : {uid:id(),type};
            delete o.file;
            delete o.resource;
            o.color = fields.color.value;
            if (type === 'connector') {
                if (!fields.from.value || !fields.to.value || fields.from.value === fields.to.value) {
                    find('object-hint').textContent = 'Выберите два разных объекта.';
                    return;
                }
                Object.assign(o,{from:fields.from.value,to:fields.to.value});
                const caption = fields.connector_caption.value.trim();
                if (caption) o.caption = caption;
                else delete o.caption;
            } else if (spanType(type)) {
                if (!prev) {
                    const [x,y] = point ?? [Math.round(camera.x)-75,Math.round(camera.y)];
                    const [x2,y2] = end ?? [x+150,y];
                    Object.assign(o,{x,y,x2,y2});
                }
            } else if (type !== 'stroke') {
                if (prev) {
                    if (!['width','height','rotation'].every(key=>fields[key].value !== '' && fields[key].checkValidity())) {
                        find('object-hint').textContent = 'Укажите допустимые ширину, высоту и поворот.';
                        return;
                    }
                    Object.assign(o,{width:Number(fields.width.value),height:Number(fields.height.value),rotation:Number(fields.rotation.value)});
                }
                if (!prev) {
                    const [width,height] = regionType(type) ? [480,300] :
                        type === 'image' ? [320,200] : ['file','resource'].includes(type) ? [240,76] : type === 'link' ? [220,52] :
                        (['terminator','data','topic'].includes(type) || fields.shape_set.value===type ? diagramShapes[type]?.slice(2) : null) ?? [160,96];
                    const [x,y] = point ?? [Math.round(camera.x)-width/2,Math.round(camera.y)-height/2];
                    Object.assign(o,{x,y,width,height});
                }
                if (fileType(type)) {
                    const ref = attachmentRef(fields.file_reference.value.trim());
                    if (!ref) { hint('Выберите файл или вставьте ссылку на скачивание из Notes Files.'); return; }
                    o.file_ref = ref;
                } else if (type === 'resource') {
                    if (!fields.resource_choice.value) { hint('Найдите и выберите доступный ресурс.'); return; }
                    o.resource_kind = fields.resource_kind.value;
                    o.resource_uid = fields.resource_choice.value;
                } else if (regionType(type)) {
                    o.text = fields.region_name.value.trim();
                    if (!o.text) { hint('Укажите название фрейма или области.'); return; }
                } else Object.assign(o,{text:fields.label.value.replace(/\r\n?/g,'\n'),bold:fields.bold.checked,italic:fields.italic.checked});
            }
            clearTimeout(draftTimer);
            canvasDraft = null;
            cancelPlacement();
            mutate('object_save',selected,null,{object:o});
        }

        function pointAt(event) {
            const [px,py] = offset(event.clientX,event.clientY);
            return [Math.round(camera.x+px/camera.zoom),Math.round(camera.y+py/camera.zoom)];
        }
        const samePoint = (a,b) => a[0]===b[0] && a[1]===b[1];
        const movable = (o) => o.type !== 'connector';
        const coordinate = (n) => Math.round(n);
        const roundPoint = (point) => point.map(coordinate);
        function geometry(o) {
            if (hasBox(o)) {
                const {x,y,width:w,height:h} = o, c = [x+w/2,y+h/2];
                return [[x,y],[x+w,y],[x+w,y+h],[x,y+h]].map(p=>rotated(p,c,o.rotation??0));
            }
            return o.type === 'stroke' ? o.points : [[o.x,o.y],[o.x2,o.y2]];
        }
        function bounds(objects) {
            let left = Infinity, right = -Infinity, top = Infinity, bottom = -Infinity;
            for (const o of objects) for (const [x,y] of geometry(o)) {
                left = Math.min(left,x); right = Math.max(right,x);
                top = Math.min(top,y); bottom = Math.max(bottom,y);
            }
            return {left,right,top,bottom,centerX:(left+right)/2,centerY:(top+bottom)/2};
        }
        function transform(o, fn, factor=1, angle=0) {
            if (hasBox(o)) {
                const [cx,cy] = fn([o.x+o.width/2,o.y+o.height/2]);
                const width = Math.round(o.width*factor), height = Math.round(o.height*factor);
                const rotation = ((o.rotation??0)+angle+540)%360-180;
                return {...o,x:coordinate(cx-width/2),y:coordinate(cy-height/2),width,height,
                    ...(angle ? {rotation} : {})};
            }
            if (o.type === 'stroke') return {...o,points:o.points.map(p=>roundPoint(fn(p)))};
            const [x,y] = roundPoint(fn([o.x,o.y])), [x2,y2] = roundPoint(fn([o.x2,o.y2]));
            return {...o,x,y,x2,y2};
        }
        const translate = (o,dx,dy) => transform(o,([x,y])=>[x+dx,y+dy]);
        const hint = (text) => { find('object-hint').textContent = text; };
        function submitBatch(objects, retained = null) {
            if (!objects.length || !editable || !selected || busy || canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            if (objects.some(missingCardReference)) return hint('В выделении есть недоступный ресурс.');
            mutate('object_batch',selected,null,{objects:objects.map(plainObject)},retained);
        }
        function selectObject(uid, additive = false) {
            if (!additive) { showEditor(uid); return; }
            const group = members(uid);
            const next = new Set(selection);
            const toggle = group.every(id=>next.has(id));
            for (const id of group) toggle ? next.delete(id) : next.add(id);
            showEditor(toggle ? null : uid,[...next]);
        }
        function operate() {
            if (!editable || busy) return;
            const objects = ordered(items.filter(o=>selection.has(o.uid)));
            if (!objects.length) return;
            const operation = fields.operation.value;
            const ids = [...selection];
            if (['lock','unlock'].includes(operation)) {
                const locked = operation === 'lock';
                submitBatch(objects.filter(o=>Boolean(o.locked)!==locked).map(o=>({...o,locked})),ids);
                return;
            }
            if (operation === 'duplicate') {
                const originals = objects.filter(movable);
                if (!originals.length) return hint('Чтобы скопировать соединитель, выделите обе его фигуры.');
                const newIds = new Map(originals.map(o=>[o.uid,id()]));
                const groups = new Map();
                const copies = originals.map(o=>{
                    if (o.group && !groups.has(o.group)) groups.set(o.group,id());
                    return {...translate(o,24,24),uid:newIds.get(o.uid),locked:false,group:groups.get(o.group)??null};
                });
                for (const o of items) {
                    if (o.type==='connector' && newIds.has(o.from) && newIds.has(o.to)) {
                        copies.push({...o,uid:id(),from:newIds.get(o.from),to:newIds.get(o.to),
                            group:groups.get(o.group)??null,locked:false});
                    }
                }
                submitBatch(copies);
                return;
            }
            if (objects.some(o=>o.locked)) return hint('Сначала разблокируйте выделенные объекты.');
            if (operation==='group' || operation==='ungroup') {
                if (operation==='group' && objects.length<2) return hint('Выберите два или больше объектов.');
                const group = operation==='group' ? id() : null;
                submitBatch(objects.map(o=>({...o,group})),ids);
                return;
            }
            if (operation==='front' || operation==='back') {
                const layers = items.map(layer);
                const start = operation==='front' ? Math.max(...layers)+1 : Math.min(...layers)-objects.length;
                if (start < -1000000 || start+objects.length-1 > 1000000) return hint('Достигнут предел порядка слоёв.');
                submitBatch(objects.map((o,i)=>({...o,layer:start+i})),ids);
                return;
            }
            const units = new Map();
            for (const o of objects.filter(movable)) {
                const key = o.group ?? o.uid;
                if (!units.has(key)) units.set(key,[]);
                units.get(key).push(o);
            }
            const boxes = [...units.values()].map(parts=>({parts,...bounds(parts)}));
            if (!boxes.length) return hint('Положение соединителя определяется его фигурами.');
            const all = bounds(boxes.flatMap(box=>box.parts));
            if (['grow','shrink','turnLeft','turnRight'].includes(operation)) {
                const factor = operation==='grow' ? 1.2 : operation==='shrink' ? .8 : 1;
                const angle = operation==='turnLeft' ? -15 : operation==='turnRight' ? 15 : 0;
                const center = [all.centerX,all.centerY];
                const fn = ([x,y])=>rotated([center[0]+(x-center[0])*factor,center[1]+(y-center[1])*factor],center,angle);
                submitBatch(boxes.flatMap(box=>box.parts.map(o=>transform(o,fn,factor,angle))),ids);
                return;
            }
            const distribute = operation.startsWith('spread');
            const horizontal = ['left','right','centerX','spreadX'].includes(operation);
            if (boxes.length < (distribute ? 3 : 2)) return hint(distribute ? 'Выберите хотя бы три объекта или группы.' : 'Выберите хотя бы два объекта или группы.');
            const min = horizontal ? 'left' : 'top', max = horizontal ? 'right' : 'bottom';
            let cursor = all[min], space = 0;
            if (distribute) {
                boxes.sort((a,b)=>a[min]-b[min]);
                space = (all[max]-all[min]-boxes.reduce((result,box)=>result+box[max]-box[min],0))/(boxes.length-1);
            }
            submitBatch(boxes.flatMap(box=>{
                const delta = distribute ? cursor-box[min] : all[operation]-box[operation];
                cursor += box[max]-box[min]+space;
                return box.parts.map(o=>translate(o,horizontal?delta:0,horizontal?0:delta));
            }),ids);
        }

        const regions = () => ordered(items.filter(isRegion));
        const frames = () => regions().filter(o=>o.type==='frame');
        function renderRegionNav(prefer) {
            const list = regions();
            const wanted = list.some(o=>o.uid===prefer) ? prefer : regionChoice.value;
            regionNav.hidden = !list.length;
            find('presentation-open').hidden = !list.some(o=>o.type==='frame');
            regionChoice.replaceChildren(...list.map(o=>option(labels[o.type]+': '+o.text,o.uid)));
            if (list.some(o=>o.uid===wanted)) regionChoice.value = wanted;
        }
        function focusRegion(region) {
            if (!region) return;
            const rect = bounds([region]);
            focusBox({x:rect.left,y:rect.top,width:rect.right-rect.left,height:rect.bottom-rect.top});
        }
        function presentFrame(index) {
            if (!presentation || index<0 || index>=presentation.frames.length) return;
            presentation.index = index;
            const region = presentation.frames[index];
            attrs(clip,{x:region.x,y:region.y,width:region.width,height:region.height,transform:boxRotation(region)});
            find('presentation-position').textContent = `${index+1} / ${presentation.frames.length}: ${region.text}`;
            const prev = find('presentation-prev'), next = find('presentation-next');
            const focused = document.activeElement;
            prev.disabled = index===0;
            next.disabled = index===presentation.frames.length-1;
            if ((focused===prev && prev.disabled) || (focused===next && next.disabled)) {
                surface.focus({preventScroll:true});
            }
            renderObjects();
            focusRegion(region);
        }
        function restorePresentation(focus = true) {
            if (!presentation) return;
            const {before,previousDescription,trigger} = presentation;
            presentation = null;
            find('surface-home').append(surface);
            surface.setAttribute('aria-describedby',previousDescription);
            camera = before;
            renderObjects();
            changed();
            if (focus && root.isConnected && !panel.hidden) trigger.focus({preventScroll:true});
        }
        function openPresentation() {
            if (presentation || busy || gesture || pointers.size || canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            const list = frames();
            if (!list.length) return;
            cancelPlacement();
            save();
            const trigger = find('presentation-open');
            presentation = {frames:list,index:0,before:{...camera},trigger,previousDescription:surface.getAttribute('aria-describedby')};
            camera.grid = camera.guides = false;
            surface.setAttribute('aria-describedby','visualBoardPresentationTitle');
            stage.append(surface);
            window.wspace.modalMotion.openDialog(dialog);
            presentFrame(Math.max(0,list.findIndex(o=>o.uid===regionChoice.value)));
            surface.focus({preventScroll:true});
        }
        scope.listen(find('region-jump'),'click',() => {
            if (busy) return;
            focusRegion(regions().find(o=>o.uid===regionChoice.value));
            surface.focus({preventScroll:true});
        });
        scope.listen(find('presentation-open'),'click',openPresentation);
        scope.listen(find('presentation-close'),'click',()=>window.wspace.modalMotion.closeDialog(dialog));
        scope.listen(find('presentation-prev'),'click',()=>presentFrame(presentation?.index-1));
        scope.listen(find('presentation-next'),'click',()=>presentFrame(presentation?.index+1));
        scope.listen(dialog,'close',()=>restorePresentation());
        scope.listen(dialog,'keydown',(event)=>{
            if (!presentation || event.ctrlKey || event.metaKey || event.altKey) return;
            if (['ArrowLeft','PageUp'].includes(event.key)) presentFrame(presentation.index-1);
            else if (['ArrowRight','PageDown'].includes(event.key)) presentFrame(presentation.index+1);
            else return;
            event.preventDefault();
        });

        function diagramObject(type,cx,cy,text,choice) {
            const [,color,width,height] = diagramShapes[type] ?? ['', 'yellow',160,96];
            return {uid:id(),type,color:choice??color,x:Math.round(cx-width/2),y:Math.round(cy-height/2),width,height,
                text,bold:type==='topic',italic:false};
        }
        const wireBetween = (from,to,caption='') => ({uid:id(),type:'connector',color:'ink',from,to,...(caption?{caption}:{})});
        function chooseTemplate() {
            const preset = templates[fields.diagram_template.value];
            find('template-description').textContent = preset?.description ?? '';
        }
        function insertTemplate() {
            const preset = templates[fields.diagram_template.value];
            if (!preset || !editable || busy) return;
            const objects = preset.nodes.map(([type,x,y,text,color])=>diagramObject(type,x,y,text,color));
            const box = bounds(objects);
            const centered = objects.map(o=>translate(o,camera.x-box.centerX,camera.y-box.centerY));
            const wires = preset.edges.map(([from,to,caption])=>wireBetween(centered[from].uid,centered[to].uid,caption));
            cancelPlacement();
            submitBatch([...centered,...wires],centered.map(o=>o.uid));
        }
        function addTopic() {
            const parent = items.find(o=>o.uid===activeObject);
            const text = fields.child_topic.value.trim();
            if (!editable || busy || parent?.type!=='topic' || parent.locked) return;
            if (!text) { hint('Введите название дочерней темы.'); return; }
            const nearby = items.filter(o=>hasBox(o) && !isRegion(o)).map(o=>bounds([o]));
            const anchor = bounds([parent]);
            const child = diagramObject('topic',anchor.right+152,anchor.centerY,text,parent.color);
            for (let step=0; step<48; step++) {
                const offset = step === 0 ? 0 : (step%2 ? 1 : -1)*Math.ceil(step/2)*108;
                const candidate = translate(child,0,offset);
                const box = bounds([candidate]);
                if (nearby.every(p=>box.right+16<=p.left || p.right+16<=box.left || box.bottom+16<=p.top || p.bottom+16<=box.top)) {
                    submitBatch([candidate,wireBetween(parent.uid,candidate.uid)],[candidate.uid]);
                    return;
                }
            }
            hint('Справа нет свободного места для новой темы.');
        }
        fields.diagram_template.replaceChildren(...Object.entries(templates).map(([key,preset])=>option(preset.title,key)));
        chooseTemplate();
        scope.listen(fields.diagram_template,'change',chooseTemplate);
        scope.listen(find('template-insert'),'click',insertTemplate);
        scope.listen(fields.shape_set,'change',()=>{
            const type = fields.shape_set.value, preset = diagramShapes[type];
            if (!preset || !editable || busy) return;
            showEditor();
            fields.shape_set.value = type;
            fields.kind.value = type;
            [fields.label.value,fields.color.value] = preset;
            updateEditorType();
        });
        scope.listen(find('topic-add'),'click',addTopic);
        scope.listen(fields.child_topic,'keydown',(event)=>{
            if (event.key !== 'Enter') return;
            event.preventDefault();
            addTopic();
        });

        function attachmentRef(value) {
            if (/^(?:[a-zA-Z0-9._-]{1,64}|global:[1-9][0-9]{0,17})$/.test(value)) return value;
            if (!value.startsWith('/') && !/^https?:\/\//i.test(value)) return null;
            try {
                const url = new URL(value,location.origin);
                if (url.origin !== location.origin || url.username || url.password || url.search || url.hash) return null;
                const prefix = window.wspace.path('/files/spaces/global/download/');
                if (!url.pathname.startsWith(prefix)) return null;
                const uid = /^([1-9][0-9]{0,17})\/?$/.exec(url.pathname.slice(prefix.length))?.[1];
                return uid ? 'global:' + uid : null;
            } catch { return null; }
        }
        scope.listen(find('file-search'),'click',()=>run(async ()=>{
            const url = new URL(root.dataset.fileTargetsUrl,location.href);
            url.searchParams.set('q',fields.file_query.value.trim());
            const {items} = await request(url.href);
            fields.file_choice.replaceChildren(option('Выберите файл',''),...items.map(file=>option(file.title,file.uid)));
            hint(items.length ? 'Выберите найденный файл.' : 'Подходящих личных файлов не найдено.');
        }));
        scope.listen(fields.file_choice,'change',()=>{
            if (fields.file_choice.value) fields.file_reference.value = fields.file_choice.value;
        });
        scope.listen(fields.file_query,'keydown',(event)=>{
            if (event.key !== 'Enter') return;
            event.preventDefault();
            find('file-search').click();
        });
        scope.listen(fields.resource_kind,'change',()=>{
            fields.resource_choice.replaceChildren(option('Выберите ресурс',''));
        });
        scope.listen(find('resource-search'),'click',()=>run(async ()=>{
            const kind = fields.resource_kind.value, board = selected?.uid, object = activeObject;
            const query = fields.resource_query.value.trim();
            const url = new URL(root.dataset.resourceTargetsUrl,location.href);
            url.search = new URLSearchParams({kind,q:query});
            const {items} = await request(url.href);
            if (selected?.uid !== board || activeObject !== object || fields.kind.value !== 'resource'
                || fields.resource_kind.value !== kind || fields.resource_query.value.trim() !== query) return;
            fields.resource_choice.replaceChildren(option('Выберите ресурс',''),...items.map(item=>option(item.title,item.uid)));
            hint(items.length ? 'Выберите найденный ресурс.' : 'Доступных ресурсов не найдено.');
        }));
        scope.listen(fields.resource_query,'keydown',(event)=>{
            if (event.key !== 'Enter') return;
            event.preventDefault();
            find('resource-search').click();
        });

        scope.listen(form,'input',(event)=>{
            const o = items.find(item=>item.uid===activeObject);
            if (!editable || busy || canvasPending || !o || o.locked ||
                !['label','bold','italic','color','width','height','rotation','region_name','connector_caption'].includes(event.target.name)) return;
            canvasDraft = {uid:selected.uid,flush:flushDraft};
            setCanvasStatus('Есть несохранённые изменения','unsaved');
            clearTimeout(draftTimer);
            draftTimer = setTimeout(flushDraft,650);
        });
        scope.listen(fields.existing,'change',() => {
            if (canvasDraft) { fields.existing.value = activeObject; flushDraft(); return; }
            showEditor(fields.existing.value);
        });
        scope.listen(fields.kind,'change',() => { fields.shape_set.value = ''; cancelPlacement(); updateEditorType(); });
        scope.listen(find('object-select-add'),'click',() => {
            if (fields.additional.value) selectObject(fields.additional.value,true);
        });
        scope.listen(find('object-operate'),'click',operate);
        scope.listen(find('object-place'),'click',() => {
            if (!editable || busy || canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            if (placing) { cancelPlacement(); return; }
            placing = {};
            find('object-place').textContent = 'Отменить размещение';
            tools.open = false;
            surface.toggleAttribute('data-placing',true);
            hint(fields.kind.value === 'stroke' ? 'Проведите по холсту, чтобы нарисовать штрих.' :
                spanType(fields.kind.value) ? 'Укажите начало и конец линии.' : 'Укажите место на холсте.');
            surface.focus({preventScroll:true});
        });
        scope.listen(form,'submit',(event) => { event.preventDefault(); saveObject(); });
        scope.listen(find('object-remove'),'click',() => {
            if (canvasDraft) { flushDraft(); return; }
            if (editable && selected && activeObject && !canvasPending && !find('object-remove').disabled) {
                mutate('object_remove',selected,null,{object_uid:activeObject});
            }
        });
        scope.listen(surface,'click',(event) => {
            if (skipClick) { skipClick = false; return; }
            if (event.target.closest('.board-file-card__link') || presentation || !editable || busy || canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            if (!placing) {
                const hit = event.target.closest('[data-board-object-uid]');
                if (hit) selectObject(hit.dataset.boardObjectUid,event.shiftKey);
                else showEditor();
                return;
            }
            if (fields.kind.value === 'stroke') return;
            const point = pointAt(event);
            if (!spanType(fields.kind.value)) saveObject(point);
            else if (!placing.start) {
                placing.start = point;
                hint('Укажите конец линии.');
            } else if (!samePoint(point,placing.start)) saveObject(placing.start,point);
        });

        scope.listen(surface,'pointerdown',(event) => {
            if (event.target.closest('.board-file-card__link') || presentation || event.button !== 0 || gesture || canvasPending) return;
            if (canvasDraft) { flushDraft(); return; }
            skipClick = false;
            const hit = event.target.closest('[data-board-object-uid]');
            const drawing = placing && fields.kind.value === 'stroke';
            if (!busy && editable && !pointers.size && (drawing || (!placing && hit && !event.shiftKey))) {
                gesture = {id:event.pointerId,client:[event.clientX,event.clientY],hit:hit?.dataset.boardObjectUid,
                    points:drawing ? [pointAt(event)] : null,changes:null};
                if (drawing) surface.setPointerCapture(event.pointerId);
                surface.focus({preventScroll:true});
                return;
            }
            if (placing || pointers.size >= 2 || hit) return;
            pointers.set(event.pointerId,[event.clientX,event.clientY]);
            surface.setPointerCapture(event.pointerId);
            surface.toggleAttribute('data-panning',true);
            if (event.pointerType === 'mouse') surface.focus({preventScroll:true});
        });
        scope.listen(surface,'pointerleave',()=>{ cursor = null; });
        scope.listen(surface,'pointermove',(event) => {
            if (!presentation) {
                const point = pointAt(event);
                cursor = point.every(value=>Math.abs(value)<=1000000) ? point : null;
            }
            if (gesture?.id === event.pointerId) {
                const point = pointAt(event);
                if (gesture.points) {
                    if (!samePoint(point,gesture.points.at(-1))) {
                        gesture.points.push(point);
                        if (gesture.points.length > 1024) gesture.points = gesture.points.filter((_,i,a)=>i%2===0||i===a.length-1);
                        renderObjects([...items,{uid:'draft-stroke',type:'stroke',color:fields.color.value,points:gesture.points,layer:1000001}]);
                    }
                    return;
                }
                if (!gesture.changes && Math.hypot(event.clientX-gesture.client[0],event.clientY-gesture.client[1])<4) return;
                if (!surface.hasPointerCapture(event.pointerId)) surface.setPointerCapture(event.pointerId);
                if (!selection.has(gesture.hit)) selectObject(gesture.hit);
                const objects = items.filter(o=>selection.has(o.uid));
                if (objects.some(o=>o.locked)) { hint('Сначала разблокируйте выделенные объекты.'); return; }
                const [dx,dy] = dragDelta(event,gesture);
                gesture.changes = objects.filter(movable).map(o=>translate(o,dx,dy));
                const updates = new Map(gesture.changes.map(o=>[o.uid,o]));
                renderObjects(items.map(o=>updates.get(o.uid)??o));
                return;
            }
            const last = pointers.get(event.pointerId);
            if (!last) return;
            const next = [event.clientX,event.clientY];
            const other = [...pointers.entries()].find(([id]) => id !== event.pointerId)?.[1];
            pointers.set(event.pointerId,next);
            if (!other) {
                if (Math.hypot(next[0]-last[0],next[1]-last[1])>1) skipClick = true;
                pan(last[0] - next[0],last[1] - next[1]);
                return;
            }
            skipClick = true;
            const mid = ([x,y]) => offset((x + other[0]) / 2,(y + other[1]) / 2);
            const distance = ([x,y]) => Math.max(1,Math.hypot(x - other[0],y - other[1]));
            zoomTo(camera.zoom * distance(next) / distance(last),...mid(last),...mid(next));
        });
        const dragDelta = (event,current) => roundPoint([(event.clientX-current.client[0])/camera.zoom,(event.clientY-current.client[1])/camera.zoom]);
        const endPointer = (event) => {
            if (gesture?.id === event.pointerId) {
                const current = gesture;
                gesture = null;
                if (current.points || current.changes) renderObjects();
                if (event.type !== 'pointerup') return;
                if (current.points) {
                    skipClick = true;
                    const point = pointAt(event);
                    if (!samePoint(point,current.points.at(-1))) current.points.push(point);
                    const points = current.points.length <= 128 ? current.points :
                        Array.from({length:128},(_,i)=>current.points[Math.round(i*(current.points.length-1)/127)]);
                    if (points.length > 1 && points.some(p=>!samePoint(p,points[0]))) {
                        const object = {uid:id(),type:'stroke',color:fields.color.value,points};
                        cancelPlacement();
                        mutate('object_save',selected,null,{object});
                    }
                } else if (current.changes) {
                    skipClick = true;
                    const [dx,dy] = dragDelta(event,current);
                    if (dx || dy) submitBatch(items.filter(o=>selection.has(o.uid) && movable(o)).map(o=>translate(o,dx,dy)),[...selection]);
                }
                return;
            }
            pointers.delete(event.pointerId);
            surface.toggleAttribute('data-panning',pointers.size > 0);
        };
        for (const name of ['pointerup','pointercancel','lostpointercapture']) scope.listen(surface,name,endPointer);
        scope.listen(surface,'wheel',(event) => {
            event.preventDefault();
            if (gesture || presentation) return;
            const unit = event.deltaMode === 1 ? 16 : event.deltaMode === 2 ? surface.clientHeight : 1;
            if (event.ctrlKey || event.metaKey) {
                zoomTo(camera.zoom * Math.exp(-clamp(event.deltaY * unit,-200,200) * .003),...offset(event.clientX,event.clientY));
            } else {
                pan((event.shiftKey && !event.deltaX ? event.deltaY : event.deltaX) * unit,
                    event.shiftKey && !event.deltaX ? 0 : event.deltaY * unit);
            }
        },{passive:false});

        const cameraMenu = find('camera-menu');
        let rightPress = false, pendingCameraMenu = null;
        function showCameraMenu(x,y) {
            if (!cameraMenu?.showPopover || presentation || gesture || !surface.isConnected || detail.hidden) return;
            surface.focus({preventScroll:true});
            cameraMenu.showPopover();
            cameraMenu.style.left = Math.max(0, Math.min(x, document.documentElement.clientWidth - cameraMenu.offsetWidth)) + 'px';
            cameraMenu.style.top = Math.max(0, Math.min(y, document.documentElement.clientHeight - cameraMenu.offsetHeight)) + 'px';
            cameraMenu.querySelector('button').focus();
        }
        function openCameraMenu(event, keyboard) {
            if (!cameraMenu?.showPopover || presentation || gesture || event.target.closest('a')) return;
            event.preventDefault();
            const rect = surface.getBoundingClientRect();
            const point = [keyboard ? rect.left : event.clientX,keyboard ? rect.top : event.clientY];
            // Contextmenu может прийти до pointerup. Не открываем auto-popover
            // посреди этого же жеста: его штатный light-dismiss тут же закроет меню.
            if (!keyboard && (rightPress || (event.buttons & 2))) {
                pendingCameraMenu = point;
                return;
            }
            pendingCameraMenu = null;
            showCameraMenu(...point);
        }
        function cancelCameraPress() { rightPress = false; pendingCameraMenu = null; }
        scope.listen(surface,'pointerdown',event=>{ if (event.button === 2) rightPress = true; });
        scope.listen(window,'pointerup',event=>{
            if (event.button !== 2) return;
            const point = pendingCameraMenu;
            cancelCameraPress();
            if (point && event.target instanceof Node && surface.contains(event.target)) scope.setTimeout(()=>showCameraMenu(...point),0);
        });
        scope.listen(window,'pointercancel',cancelCameraPress);
        scope.listen(window,'blur',cancelCameraPress);
        scope.listen(surface,'contextmenu',event => openCameraMenu(event, false));
        scope.listen(cameraMenu,'click',event => {
            const action = event.target.closest('[data-camera-action]');
            if (!action) return;
            cameraMenu.hidePopover();
            find(action.dataset.cameraAction).click();
            surface.focus({preventScroll:true});
        });
        scope.listen(surface,'keydown',(event) => {
            if (event.target !== surface || event.altKey) return;
            if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
                openCameraMenu(event, true);
                return;
            }
            if (event.ctrlKey || event.metaKey) {
                if (!presentation && ['z','y','я','н'].includes(event.key.toLowerCase())) {
                    event.preventDefault();
                    applyHistory(event.shiftKey || ['y','н'].includes(event.key.toLowerCase()) ? 'redo' : 'undo');
                }
                return;
            }
            const arrows = {ArrowLeft:[-64,0],ArrowRight:[64,0],ArrowUp:[0,-64],ArrowDown:[0,64]};
            if (gesture || presentation) return;
            if (arrows[event.key]) pan(...arrows[event.key]);
            else if (event.key === '+' || event.key === '=') zoomTo(camera.zoom * 1.25);
            else if (event.key === '-') zoomTo(camera.zoom / 1.25);
            else if (event.key === '0' || event.key === 'Home') fit();
            else if (event.key === 'Escape') { cancelPlacement(); find('fit').focus(); }
            else return;
            event.preventDefault();
        });
        scope.listen(find('zoom-out'),'click',() => zoomTo(camera.zoom / 1.25));
        scope.listen(find('zoom-in'),'click',() => zoomTo(camera.zoom * 1.25));
        scope.listen(find('fit'),'click',fit);
        scope.listen(grid,'change',() => { camera.grid = grid.checked; changed(); });
        scope.listen(guides,'change',() => { camera.guides = guides.checked; changed(); });
        scope.listen(minimap,'click',(event) => {
            if (!event.detail) { fit(); return; }
            const rect = minimap.querySelector('svg').getBoundingClientRect();
            if (!mapBox || !rect.width || !rect.height) return;
            camera.x = ((event.clientX - rect.left) * 128 / rect.width - mapBox.ox) / mapBox.scale;
            camera.y = ((event.clientY - rect.top) * 80 / rect.height - mapBox.oy) / mapBox.scale;
            changed();
        });
        const resize = scope.observer(ResizeObserver,()=>{
            if (presentation) focusRegion(presentation.frames[presentation.index]);
            else refresh();
        });
        resize.observe(surface);
        scope.listen(window,'pagehide',save);
        scope.onDispose(() => {
            if (presentation) {
                dialog.close();
                restorePresentation(false);
                save();
            }
            cancelAnimationFrame(frame);
        });

        const view = (board = null, objectUid = null) => {
            const next = board?.state !== 'deleted' ? board?.uid ?? null : null;
            if (next !== uid) {
                if (presentation) { dialog.close(); restorePresentation(false); }
                save();
                for (const id of pointers.keys()) if (surface.hasPointerCapture(id)) surface.releasePointerCapture(id);
                pointers.clear();
                gesture = null;
                selection.clear();
                surface.removeAttribute('data-panning');
                uid = next;
                cursor = null;
                showPeers([]);
                camera = next ? read() : fresh();
                mapBox = null;
            }
            grid.checked = camera.grid;
            guides.checked = camera.guides;
            panel.hidden = !uid;
            items = next ? board.objects ?? [] : [];
            editable = Boolean(next && board.state === 'active' && ['owner','editor'].includes(board.access_role));
            const empty = find('canvas-empty');
            empty.hidden = !next || items.length > 0;
            empty.textContent = editable ? 'Холст пуст. Добавьте первый объект.' : 'На холсте пока нет объектов.';
            showEditor(Array.isArray(objectUid) ? null : objectUid,Array.isArray(objectUid) ? objectUid : null);
        };
        view.presence = () => ({cursor:presentation ? null : cursor,selection:presentation ? [] : [...selection].slice(0,20)});
        view.selection = () => [...selection];
        // Незавершённое размещение и введённые данные нового объекта ещё не являются canvasPending.
        // Не теряем их при выходе или фоновой замене проекции.
        view.hasUnfinishedPlacement = () => Boolean(placing || gesture?.points || gesture?.changes);
        view.hasNewObjectDraft = () => {
            if (!editable || activeObject || form.hidden) return false;
            const kind = fields.kind.value;
            if (regionType(kind)) return Boolean(fields.region_name.value);
            if (fileType(kind)) return Boolean(fields.file_reference.value);
            if (kind === 'resource') return Boolean(fields.resource_choice.value);
            if (kind === 'connector') return Boolean(fields.from.value || fields.to.value || fields.connector_caption.value);
            return kind !== 'stroke' && !spanType(kind) && Boolean(fields.label.value);
        };
        view.safeToRefresh = () => !presentation && !gesture && !placing && !pointers.size && !view.hasNewObjectDraft()
            && !form.contains(document.activeElement) && !edit.contains(document.activeElement);
        view.exportSvg = async (objects,frameUid = '') => {
            const frame = frameUid && objects.find(o=>o.uid===frameUid && o.type==='frame');
            if (frameUid && !frame) throw new Error('Фрейм больше не найден.');
            const drawable = objects.filter(o=>o.type!=='connector');
            const extent = bounds(frame ? [frame] : drawable);
            const left = drawable.length ? Math.floor(extent.left)-(frame ? 0 : 32) : 0;
            const top = drawable.length ? Math.floor(extent.top)-(frame ? 0 : 32) : 0;
            const w = drawable.length ? Math.max(1,Math.ceil(extent.right)-left+(frame ? 0 : 32)) : 640;
            const h = drawable.length ? Math.max(1,Math.ceil(extent.bottom)-top+(frame ? 0 : 32)) : 400;
            const scale = Math.min(1,4096/w,4096/h,Math.sqrt(8_000_000/(w*h)));
            const width = Math.max(1,Math.floor(w*scale)), height = Math.max(1,Math.floor(h*scale));
            const picture = svg('svg',{width,height,viewBox:[left,top,w,h].join(' ')});
            picture.append(svg('rect',{x:left,y:top,width:w,height:h,fill:'#fff'}));
            const layer = svg('g');
            if (frame) {
                const clip = svg('clipPath',{id:'notes-export-frame'});
                const rect = svg('rect',{x:frame.x,y:frame.y,width:frame.width,height:frame.height});
                if (frame.rotation) rect.setAttribute('transform',boxRotation(frame));
                clip.append(rect);
                picture.append(clip);
                layer.setAttribute('clip-path','url(#notes-export-frame)');
            }
            const images = new Map();
            let budget = 8_000_000;
            const previews = objects.filter(o=>{
                if (o.type!=='image' || !fileUrl(o.file?.preview_href)) return false;
                if (!frame) return true;
                const box = bounds([o]);
                return box.right>=left && box.left<=left+w && box.bottom>=top && box.top<=top+h;
            });
            // Keep each render bounded. Oversized/unavailable previews fall back to their file cards.
            const deadline = Date.now()+12000;
            for (const o of previews.slice(0,20)) {
                const remaining = deadline-Date.now();
                if (budget<=0 || remaining<=0 || scope.disposed) break;
                let bitmap;
                const signal = AbortSignal.timeout(Math.min(5000,remaining));
                try {
                    const response = await scope.fetch(fileUrl(o.file.preview_href),
                        {method:'GET',credentials:'same-origin',redirect:'error',signal});
                    const type = (response.headers.get('content-type') || '').split(';')[0];
                    const size = Number(response.headers.get('content-length'));
                    if (!response.ok || !/^image\/(?:png|jpeg|gif|webp)$/.test(type)
                        || !Number.isSafeInteger(size) || size<=0 || size>8_000_000) {
                        await response.body?.cancel();
                        continue;
                    }
                    const bytes = await response.blob();
                    if (bytes.size>8_000_000) continue;
                    bitmap = await createImageBitmap(bytes);
                    const raster = document.createElement('canvas');
                    const resize = Math.min(1,1024/bitmap.width,1024/bitmap.height);
                    raster.width = Math.max(1,Math.round(bitmap.width*resize));
                    raster.height = Math.max(1,Math.round(bitmap.height*resize));
                    raster.getContext('2d').drawImage(bitmap,0,0,raster.width,raster.height);
                    const data = raster.toDataURL('image/png');
                    if (data.length<=budget) { images.set(o.uid,data); budget-=data.length; }
                } catch { /* Do not replace authorization failures with external requests. */ }
                finally { bitmap?.close(); }
            }
            renderObjects(objects,layer,images);
            picture.append(layer);
            return {markup:new XMLSerializer().serializeToString(picture),width,height};
        };
        view.showPeers = showPeers;
        return view;
    }

    function collectionStatus(key, state, message = '') {
        const status = find(key+'-status');
        status.hidden = !message;
        status.dataset.state = state;
        status.textContent = message;
        find(key+'-retry').hidden = state !== 'error';
    }

    async function loadList(nextPage = 1) {
        retryListPage = nextPage;
        list.replaceChildren();
        collectionStatus('list','loading','Загрузка списка…');
        find('previous').hidden = true;
        find('next').hidden = true;
        const params = new URLSearchParams({...query,page:nextPage});
        let result;
        try { result = await request(root.dataset.listUrl + '?' + params); }
        catch (error) {
            if (error.name !== 'AbortError') collectionStatus('list','error','Не удалось загрузить список досок.');
            return;
        }
        page = result.page;
        const empty = query.q ? 'Досок не найдено.' : {
            active:'Активных досок пока нет. Создайте личную доску или примите приглашение.',
            archived:'В архиве пока нет досок.',
            deleted:'Корзина пуста.',
        }[query.state];
        collectionStatus('list',result.items.length ? 'ready' : 'empty',result.items.length ? '' : empty);
        find('previous').hidden = page <= 1;
        find('next').hidden = !result.has_more;
        for (const board of result.items) {
            const entry = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ui-button ui-button--secondary';
            button.dataset.uid = board.uid;
            button.textContent = board.title;
            if (board.access_role !== 'owner') entry.append(document.createTextNode('Общая · ' + roles[board.access_role] + ' '));
            entry.append(button);
            list.append(entry);
        }
    }

    async function show(uid, objectUid = null, keepCurrent = false) {
        const changing = !keepCurrent && selected?.uid !== uid;
        const board = await request(root.dataset.showUrl.replace('BOARD_UID', uid));
        if (changing) {
            clearConflict();
            syncAt = 0;
            if (detail.hidden) {
                tools.open = false;
                settings.open = false;
            }
        }
        const opening = detail.hidden;
        applyBoard(board,objectUid,keepCurrent);
        if (opening) find('title').focus({preventScroll:true});
        return board;
    }

    function applyBoard(board, objectUid = null, keepCurrent = false) {
        selected = board;
        projectionAt = Date.now();
        find('title').textContent = board.title;
        find('state').textContent = (labels[board.state] || '') + ' · версия ' + board.version;
        find('state').append(document.createTextNode(' · ' + roles[board.access_role]));
        const owner = board.access_role === 'owner';
        const rename = board.state === 'active' && (owner || board.access_role === 'editor');
        edit.elements.title.value = board.title;
        find('rename').hidden = !rename;
        for (const action of edit.querySelectorAll('button[name="action"]')) {
            action.hidden = !owner ? action.value !== 'rename' || !rename : !({active:['rename','duplicate','archive','delete'], archived:['restore','delete'], deleted:['restore']}[board.state] || []).includes(action.value);
        }
        access.hidden = !owner || board.state === 'deleted';
        inviteForm.hidden = board.state !== 'active';
        if (!access.hidden) {
            renderRoster(find('members'), board.members, 'revoke_member', 'Отозвать доступ');
            renderRoster(find('outgoing'), board.invitations, 'revoke_invitation', 'Отозвать приглашение');
        }
        setBoardWorkspace(true);
        viewBoard(board, objectUid);
        setDiscussionControls();
        setVersionControls();
        setExportControls();
        if (!keepCurrent) {
            if (history.board !== board.uid || history.version !== board.version) resetHistory(board);
            setCanvasStatus('Все изменения сохранены','saved');
        }
        updateCanvasControls();
        return board;
    }

    function clearConflict() {
        conflict = null;
        find('conflict-copy').value = '';
        find('conflict').hidden = true;
        find('conflict').open = false;
        updateCanvasControls();
    }

    function rememberConflict(payload) {
        const {action,object,objects,object_uid,remove_uids} = payload;
        conflict = {action,object,objects,object_uid,remove_uids};
        const copy = [object,...(objects ?? [])].filter(Boolean).map(({text,caption})=>text || caption).filter(Boolean).join('\n');
        find('conflict-copy').value = copy || JSON.stringify(conflict,null,2);
        find('conflict').hidden = false;
        find('conflict').open = true;
    }

    function removeBoardAccess(error) {
        selected = null;
        canvasPending = null;
        canvasDraft = null;
        clearConflict();
        wipeDiscussions();
        wipeVersions();
        resetHistory(null);
        showLibrary(null,true);
        viewBoard();
        feedback.textContent = error.message;
    }

    let syncRunning = false, syncAt = 0, projectionAt = 0, syncErrors = 0;
    async function syncBoard() {
        const board = selected;
        const now = Date.now();
        if (document.hidden || scope.disposed || syncRunning || board?.state !== 'active' || now < syncAt) return;
        const shared = board.access_role !== 'owner' || board.members?.length || board.invitations?.length;
        const refreshDue = now - projectionAt >= 30000;
        if (!shared && (!refreshDue || !board.objects?.some(o=>o.type==='resource'))) return;
        syncRunning = true;
        try {
            const status = shared ? await request(root.dataset.syncUrl.replace('BOARD_UID',board.uid),viewBoard.presence(),true) : null;
            if (document.hidden || scope.disposed || selected !== board) return;
            syncErrors = 0;
            syncAt = Date.now() + (status?.peers.length ? 1100 : 2800);
            if (status) viewBoard.showPeers(status.peers);
            const changed = status !== null && (status.version !== board.version || status.state !== board.state);
            if (!(changed || refreshDue) || busy || canvasPending || canvasDraft || !viewBoard.safeToRefresh()) return;
            const newer = await request(root.dataset.showUrl.replace('BOARD_UID',board.uid));
            if (document.hidden || scope.disposed || selected !== board || busy || canvasPending || canvasDraft || !viewBoard.safeToRefresh()) return;
            projectionAt = Date.now();
            if (changed || JSON.stringify(board) !== JSON.stringify(newer)) {
                applyBoard(newer,viewBoard.selection(),true);
                if (newer.version !== board.version) {
                    if (discussions.open) readDiscussions();
                    if (versions.open) readVersions();
                    if (history.board===board.uid && history.version===board.version && newer.access_role===board.access_role &&
                        newer.state===board.state && JSON.stringify(newer.objects)===JSON.stringify(board.objects)) {
                        history.version = newer.version;
                        updateCanvasControls();
                    } else resetHistory(newer);
                    setCanvasStatus('Показана новая сохранённая версия доски','saved');
                }
            }
        } catch (error) {
            if (document.hidden || scope.disposed || selected !== board) return;
            if ([401,404].includes(error.status) || error.code === 'forbidden') removeBoardAccess(error);
            else {
                syncAt = Date.now() + Math.min(12000,1800 * 2 ** Math.min(++syncErrors,3));
                viewBoard.showPeers([]);
            }
        } finally { syncRunning = false; }
    }

    scope.setInterval(syncBoard,500);
    scope.listen(find('conflict-dismiss'),'click',clearConflict);
    scope.listen(document,'visibilitychange',()=>{
        if (document.hidden) viewBoard.showPeers([]);
        else { syncAt = 0; syncBoard(); }
    });

    const discussions = find('discussions');
    const threadList = find('thread-list');
    const threadCreate = find('thread-create');
    const threadReply = find('thread-reply');
    const threadStatus = find('discussion-status');
    const threadRetry = find('discussion-retry');
    const threadDetail = find('thread-detail');
    const threadToggle = find('thread-toggle');
    const boardUidPattern = /^[a-f0-9]{32}$/;
    let discussionBoard = null, threadListPage = 1, replyPage = 1, activeThread = null, threadEpoch = 0;
    let pendingDiscussion = null, ignoreDiscussionToggle = false, retryDiscussionRead = null;

    function canDiscuss() {
        return selected?.state === 'active' && ['owner','commenter','editor'].includes(selected.access_role);
    }

    function hasDiscussionDraft() {
        return Boolean(threadCreate.elements.body.value.trim() || threadReply.elements.body.value.trim());
    }

    function discussionLabel(anchor) {
        const object = selected?.objects?.find(o=>o.uid===anchor);
        if (!object) return 'Объект удалён или недоступен';
        const kinds = {frame:'Фрейм',area:'Область',sticky:'Стикер',text:'Текст',connector:'Соединитель',
            link:'Ссылка',image:'Изображение',file:'Вложение',resource:'Карточка ресурса'};
        return (kinds[object.type] ?? 'Объект') + ' · ' + (object.text || object.caption || object.uid.slice(0,8)).slice(0,80);
    }

    function threadAuthor(author) {
        return author ? 'ID ' + author : 'Удалённый пользователь';
    }

    function wipeDiscussions() {
        ++threadEpoch;
        discussionBoard = null;
        pendingDiscussion = null;
        activeThread = null;
        threadListPage = replyPage = 1;
        discussions.open = false;
        discussions.hidden = true;
        threadDetail.hidden = true;
        threadList.replaceChildren();
        find('thread-replies').replaceChildren();
        find('thread-body').textContent = '';
        find('thread-author').textContent = '';
        find('thread-anchor').textContent = '';
        find('thread-state').textContent = '';
        threadStatus.textContent = '';
        retryDiscussionRead = null;
        threadRetry.hidden = true;
        threadRetry.removeAttribute('aria-disabled');
        threadCreate.reset();
        threadReply.reset();
    }

    function setDiscussionControls() {
        if (!selected || selected.state === 'deleted') { wipeDiscussions(); return; }
        if (discussionBoard !== selected.uid) {
            wipeDiscussions();
            discussionBoard = selected.uid;
        }
        discussions.hidden = false;
        threadCreate.hidden = !canDiscuss() || !selected.objects.length;
        const chosen = threadCreate.elements.anchor.value || viewBoard.selection()[0];
        const ids = selected.objects.map(o=>o.uid);
        threadCreate.elements.anchor.replaceChildren(new Option('Выберите объект',''),
            ...ids.map(uid=>new Option(discussionLabel(uid),uid)));
        if (ids.includes(chosen)) threadCreate.elements.anchor.value = chosen;
        if (activeThread) {
            const allowed = canDiscuss();
            threadReply.hidden = !allowed || Boolean(activeThread.resolved_at);
            threadToggle.hidden = !allowed || (selected.access_role==='commenter'
                && Number(activeThread.author_id)!==Number(root.dataset.viewerId));
            find('thread-anchor').textContent = discussionLabel(activeThread.anchor_uid);
        }
    }

    function threadUrl(uid, page, thread = null) {
        const params = new URLSearchParams({page});
        if (thread) params.set('thread',thread);
        return root.dataset.discussionsUrl.replace('BOARD_UID',uid) + '?' + params;
    }

    async function readDiscussions(page = threadListPage, thread = activeThread?.uid, replies = replyPage) {
        const board = selected;
        if (!board || !discussions.open) return;
        const epoch = ++threadEpoch;
        retryDiscussionRead = null;
        threadRetry.hidden = document.activeElement !== threadRetry;
        threadRetry.setAttribute('aria-disabled','true');
        threadStatus.textContent = 'Загрузка обсуждений…';
        const showReadError = error => {
            if (error.name === 'AbortError') { threadStatus.textContent = ''; return; }
            threadStatus.textContent = error.status ? error.message : 'Нет связи. Повторите загрузку обсуждений.';
            retryDiscussionRead = () => readDiscussions(page,thread,replies);
        };
        try {
            const [listing, result] = await Promise.all([request(threadUrl(board.uid,page)),
                thread ? request(threadUrl(board.uid,replies,thread)) : null]);
            if (epoch !== threadEpoch || scope.disposed || selected?.uid !== board.uid || !discussions.open) return;
            threadListPage = listing.page;
            threadList.replaceChildren(...listing.items.map(entry=>{
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'ui-button ui-button--secondary';
                button.dataset.thread = entry.uid;
                button.textContent = (entry.resolved_at ? 'Закрыто: ' : '') + entry.body.slice(0,100);
                item.append(button,document.createTextNode(' ' + discussionLabel(entry.anchor_uid)));
                return item;
            }));
            find('thread-prev').hidden = listing.page <= 1;
            find('thread-next').hidden = !listing.has_more;
            threadStatus.textContent = listing.items.length ? '' : 'Обсуждений пока нет.';
            if (!result) return;
            activeThread = result.thread;
            replyPage = result.page;
            threadDetail.hidden = false;
            find('thread-body').textContent = activeThread.body;
            find('thread-author').textContent = threadAuthor(activeThread.author_id);
            find('thread-state').textContent = activeThread.resolved_at ? 'Обсуждение закрыто' : 'Обсуждение открыто';
            threadToggle.textContent = activeThread.resolved_at ? 'Открыть обсуждение снова' : 'Закрыть обсуждение';
            find('thread-replies').replaceChildren(...result.replies.map(entry=>{
                const node = document.createElement('li');
                const name = document.createElement('strong');
                const text = document.createElement('p');
                name.textContent = threadAuthor(entry.author_id);
                text.className = 'board-discussion__text';
                text.textContent = entry.body;
                node.append(name,text);
                return node;
            }));
            find('reply-prev').hidden = replyPage <= 1;
            find('reply-next').hidden = !result.has_more;
            setDiscussionControls();
        } catch (error) {
            if (scope.disposed || epoch !== threadEpoch || selected?.uid !== board.uid) return;
            if ([401,403].includes(error.status)) removeBoardAccess(error);
            else if (error.status === 404) {
                try { await request(root.dataset.showUrl.replace('BOARD_UID',board.uid)); }
                catch (accessError) {
                    if (scope.disposed || epoch !== threadEpoch || selected?.uid !== board.uid) return;
                    if ([401,403,404].includes(accessError.status)) removeBoardAccess(accessError);
                    else showReadError(accessError);
                    return;
                }
                if (epoch === threadEpoch && selected?.uid===board.uid) threadStatus.textContent = 'Обсуждение не найдено или недоступно.';
            } else showReadError(error);
        } finally {
            if (epoch === threadEpoch) {
                if (!retryDiscussionRead && document.activeElement === threadRetry) discussions.querySelector('summary').focus();
                threadRetry.hidden = !retryDiscussionRead;
                threadRetry.removeAttribute('aria-disabled');
            }
        }
    }

    function sendDiscussion(action, form = null) {
        if (!canDiscuss() || busy || !canLeaveCanvas()) return;
        const board = selected;
        const comment = form?.elements.body.value.trim();
        const anchor = action==='thread_open' ? form.elements.anchor.value : null;
        const target = action==='thread_open' ? null : activeThread?.uid;
        if (action==='thread_open' ? !boardUidPattern.test(anchor) : !target) return;
        run(async ()=>{
            // A confirmed-but-lost response must still retry the original ID, even after sync sees a newer version.
            const key = JSON.stringify([board.uid,action,target,anchor,comment]);
            if (pendingDiscussion?.key !== key) {
                pendingDiscussion = {key,body:{action,command_id:id(),expected_version:board.version,thread_uid:target ?? id(),
                    ...(anchor ? {anchor_uid:anchor} : {}),...(comment===undefined ? {} : {comment})}};
            }
            const operation = pendingDiscussion.body;
            try {
                const result = await request(root.dataset.commandUrl.replace('BOARD_UID',board.uid),operation);
                pendingDiscussion = null;
                if (form) form.elements.body.value = '';
                await show(board.uid,viewBoard.selection(),true);
                if (history.board===board.uid && history.version===board.version && selected.version===result.version) {
                    history.version = result.version; // A discussion does not modify canvas objects.
                    updateCanvasControls();
                } else resetHistory(selected);
                await readDiscussions(1,result.thread_uid,1);
                return ({thread_open:'Обсуждение создано.',thread_reply:'Ответ отправлен.',
                    thread_resolve:'Обсуждение закрыто.',thread_reopen:'Обсуждение снова открыто.'})[action];
            } catch (error) {
                if ([401,403,404,409,422].includes(error.status)) pendingDiscussion = null;
                if ([401,404].includes(error.status)) {
                    try { await request(root.dataset.showUrl.replace('BOARD_UID',board.uid)); }
                    catch (accessError) { if ([401,403,404].includes(accessError.status)) removeBoardAccess(accessError); }
                }
                if (error.status === 409) {
                    await show(board.uid,viewBoard.selection(),true);
                    resetHistory(selected);
                    await readDiscussions();
                }
                threadStatus.textContent = error.status ? error.message : 'Нет связи. Текст сохранён в открытой вкладке, повторите отправку.';
                return threadStatus.textContent;
            }
        });
    }

    scope.listen(discussions,'toggle',()=>{
        if (ignoreDiscussionToggle) { ignoreDiscussionToggle = false; return; }
        if (discussions.open) readDiscussions();
        else ++threadEpoch;
    });
    scope.listen(threadList,'click',event=>{
        const target = event.target.closest('button[data-thread]')?.dataset.thread;
        if (!target) return;
        if (threadReply.elements.body.value.trim() && activeThread?.uid !== target) {
            threadStatus.textContent = 'Отправьте или очистите черновик ответа перед сменой обсуждения.';
            return;
        }
        readDiscussions(threadListPage,target,1);
    });
    scope.listen(threadRetry,'click',()=>retryDiscussionRead?.());
    scope.listen(find('thread-prev'),'click',()=>readDiscussions(threadListPage-1));
    scope.listen(find('thread-next'),'click',()=>readDiscussions(threadListPage+1));
    scope.listen(find('reply-prev'),'click',()=>readDiscussions(threadListPage,activeThread?.uid,replyPage-1));
    scope.listen(find('reply-next'),'click',()=>readDiscussions(threadListPage,activeThread?.uid,replyPage+1));
    scope.listen(threadCreate,'submit',event=>{event.preventDefault(); sendDiscussion('thread_open',threadCreate);});
    scope.listen(threadReply,'submit',event=>{event.preventDefault(); sendDiscussion('thread_reply',threadReply);});
    scope.listen(threadToggle,'click',()=>sendDiscussion(activeThread?.resolved_at ? 'thread_reopen' : 'thread_resolve'));

    function actionButton(caption, operation) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ui-button ui-button--secondary';
        button.textContent = caption;
        scope.listen(button,'click',operation);
        return button;
    }

    function renderRoster(target, entries, action, caption) {
        target.replaceChildren();
        for (const entry of entries) {
            const row = document.createElement('li');
            const subject = Number(entry.user_id);
            row.append(document.createTextNode('ID ' + subject + ' · ' + roles[entry.role] + ' '),
                actionButton(caption, () => mutate(action, selected, null, {subject})));
            target.append(row);
        }
    }

    async function loadInbox(next = 1) {
        retryInboxPage = next;
        inbox.replaceChildren();
        collectionStatus('inbox','loading','Загрузка приглашений…');
        find('inbox-next').hidden = true;
        find('inbox-prev').hidden = true;
        let result;
        try { result = await request(root.dataset.invitationsUrl + '?' + new URLSearchParams({page:next})); }
        catch (error) {
            if (error.name !== 'AbortError') collectionStatus('inbox','error','Не удалось загрузить приглашения.');
            return;
        }
        inboxPage = next;
        collectionStatus('inbox',result.items.length ? 'ready' : 'empty',result.items.length ? '' : 'Новых приглашений нет.');
        for (const invite of result.items) {
            const row = document.createElement('li');
            row.append(document.createTextNode(invite.title + ' · ' + roles[invite.role] + ' '),
                actionButton('Принять приглашение', () => mutate('accept',
                    {uid:invite.uid,version:Number(invite.version)}, null, {invitation:invite.invite_uid})));
            inbox.append(row);
        }
        find('inbox-next').hidden = !result.has_more;
        find('inbox-prev').hidden = next <= 1;
    }

    function setCanvasStatus(message, state) {
        const node = find('save-state');
        if (node.textContent !== message) node.textContent = message;
        node.dataset.state = state;
    }

    function canEditCanvas(board = selected) {
        return board?.state === 'active' && ['owner','editor'].includes(board.access_role);
    }

    function updateCanvasControls() {
        const editable = canEditCanvas();
        find('saving').hidden = !editable;
        const stalled = Boolean(canvasPending || conflict);
        find('save-retry').hidden = !canvasPending;
        find('save-retry').disabled = busy || !editable;
        find('undo').disabled = busy || !editable || stalled || !history.undo.length;
        find('redo').disabled = busy || !editable || stalled || !history.redo.length;
        find('object-form').querySelector('fieldset').disabled = busy || stalled;
    }

    function resetHistory(board) {
        history.board = board?.uid ?? null;
        history.version = board?.version ?? null;
        history.undo = [];
        history.redo = [];
    }

    function plainObject(object) {
        const {file,resource,...plain} = object;
        return plain;
    }

    function readPatch(previous, next) {
        const before = new Map((previous.objects ?? []).map(o=>[o.uid,plainObject(o)]));
        const after = new Map((next.objects ?? []).map(o=>[o.uid,plainObject(o)]));
        const backward = {objects:[],remove_uids:[]}, forward = {objects:[],remove_uids:[]};
        for (const uid of new Set([...before.keys(),...after.keys()])) {
            const a = before.get(uid), b = after.get(uid);
            if (JSON.stringify(a) === JSON.stringify(b)) continue;
            if ([a,b].some(missingCardReference)) return null;
            if (a) backward.objects.push(a); else backward.remove_uids.push(uid);
            if (b) forward.objects.push(b); else forward.remove_uids.push(uid);
        }
        return backward.objects.length || backward.remove_uids.length ? {backward,forward} : null;
    }

    function settleHistory(operation, board) {
        const {previous,mode} = operation;
        if (history.board !== previous.uid || history.version !== previous.version) resetHistory(previous);
        if (operation.confirmed.version !== board.version) { resetHistory(board); return; }
        if (mode === 'undo' || mode === 'redo') {
            const record = history[mode].pop();
            if (record) history[mode==='undo' ? 'redo' : 'undo'].push(record);
        } else {
            const record = readPatch(previous,board);
            if (record) {
                history.undo.push(record);
                if (history.undo.length > 30) history.undo.shift();
                history.redo = [];
            } else {
                // A missing private Files reference cannot be safely resurrected.
                resetHistory(board);
            }
        }
        history.version = board.version;
    }

    function canvasActionMessage(action, mode) {
        if (mode === 'undo') return 'Действие отменено.';
        if (mode === 'redo') return 'Действие повторено.';
        if (action === 'object_batch') return 'Изменения холста сохранены.';
        return action === 'object_save' ? 'Объект сохранён.' : 'Объект удалён.';
    }

    function retryCanvas() {
        if (!canvasPending || busy) return;
        const operation = canvasPending;
        run(async () => {
            setCanvasStatus('Сохраняем изменения…','saving');
            updateCanvasControls();
            try {
                operation.confirmed ??= await request(root.dataset.commandUrl.replace('BOARD_UID',operation.previous.uid),operation.payload);
                const {action} = operation.payload;
                const visibleSelection = action === 'object_batch' ? operation.retained ?? operation.confirmed.object_uids
                    : action==='object_save' ? operation.confirmed.object_uid : null;
                // Keep the command until both acknowledgement and authoritative refresh succeed.
                canvasPending = null;
                let board;
                try { board = await show(operation.confirmed.uid,visibleSelection,true); }
                catch (error) { canvasPending = operation; throw error; }
                settleHistory(operation,board);
                setCanvasStatus('Все изменения сохранены','saved');
                return canvasActionMessage(action,operation.mode);
            } catch (error) {
                if ([401,403,404,409,422].includes(error.status)) {
                    canvasPending = null;
                    if (error.status !== 422) resetHistory(null);
                    if (error.status === 409) {
                        try {
                            await show(operation.previous.uid,viewBoard.selection(),true);
                            if (selected?.state === 'active' && canEditCanvas()) rememberConflict(operation.payload);
                            setCanvasStatus('На сервере есть новая версия. Ваше изменение не применено.','error');
                        } catch (refreshError) {
                            if ([401,403,404].includes(refreshError.status)) removeBoardAccess(refreshError);
                            else {
                                canvasPending = operation;
                                setCanvasStatus('Конфликт сохранения. Повторите, чтобы получить текущую версию.','unsaved');
                            }
                            throw refreshError;
                        }
                    } else if (error.status !== 422) removeBoardAccess(error);
                    else setCanvasStatus('Изменения не сохранены','error');
                    return error.message;
                }
                canvasPending = operation;
                setCanvasStatus('Связь прервана. Сохранение не подтверждено; изменения в открытой вкладке.','unsaved');
                return 'Нет связи. Сохранение можно повторить.';
            }
        });
    }

    function queueCanvas(action, board, fields, retained, mode = null) {
        if (!canEditCanvas(board) || busy || canvasPending || conflict) return;
        canvasPending = {previous:board,payload:{action,command_id:id(),expected_version:board.version,...fields},retained,mode};
        retryCanvas();
    }

    function applyHistory(mode) {
        if (canvasDraft) { canvasDraft.flush(); return; }
        if (!canEditCanvas() || busy || canvasPending || history.board !== selected.uid || history.version !== selected.version) return;
        const entry = history[mode].at(-1);
        if (entry) queueCanvas('object_patch',selected,mode==='undo' ? entry.backward : entry.forward,null,mode);
    }

    function canLeaveCanvas() {
        if (canvasPending) { setCanvasStatus('Сначала подтвердите сохранение изменений','unsaved'); return false; }
        if (canvasDraft) { canvasDraft.flush(); return false; }
        if (viewBoard.hasUnfinishedPlacement()) {
            feedback.textContent = 'Завершите размещение или отмените его в инструментах (Escape на холсте).';
            return false;
        }
        if (viewBoard.hasNewObjectDraft()) {
            tools.open = true;
            feedback.textContent = 'Добавьте объект или очистите его введённые данные перед выходом.';
            return false;
        }
        return true;
    }

    scope.listen(find('undo'),'click',()=>applyHistory('undo'));
    scope.listen(find('redo'),'click',()=>applyHistory('redo'));
    scope.listen(find('save-retry'),'click',retryCanvas);
    scope.listen(window,'online',retryCanvas);
    scope.listen(window,'beforeunload',event=>{
        if (!canvasPending && !canvasDraft && !conflict && !hasDiscussionDraft()
            && !viewBoard.hasUnfinishedPlacement() && !viewBoard.hasNewObjectDraft()) return;
        event.preventDefault();
        event.returnValue = '';
    });

    const versions = find('versions');
    const versionStatus = find('versions-status');
    const versionMore = find('versions-more');
    const versionList = find('version-list');
    const pointList = find('checkpoint-list');
    const eventNames = {
        create:'Создание доски',rename:'Переименование',duplicate:'Создание копии',archive:'В архив',
        restore:'Восстановление доски',delete:'В корзину',invite:'Приглашение',accept:'Принятие приглашения',
        revoke_invitation:'Отзыв приглашения',revoke_member:'Отзыв доступа',
        object_save:'Сохранение объекта',object_remove:'Удаление объекта',object_batch:'Добавление объектов',
        object_patch:'Изменение объектов',thread_open:'Новое обсуждение',thread_reply:'Ответ в обсуждении',
        thread_resolve:'Закрытие обсуждения',thread_reopen:'Открытие обсуждения',
        checkpoint_create:'Точка восстановления',checkpoint_copy:'Восстановление в личную копию',
    };
    const olderVersionsLabel = versionMore.textContent;
    let versionBoard = null, versionEpoch = 0, versionBefore = null;
    let retryOlderVersions = null;
    function wipeVersions() {
        ++versionEpoch;
        versionBoard = null;
        versionBefore = null;
        retryOlderVersions = null;
        versionMore.textContent = olderVersionsLabel;
        versionMore.removeAttribute('aria-disabled');
        versions.open = false;
        versions.hidden = true;
        versionMore.hidden = true;
        versionStatus.textContent = '';
        versionList.replaceChildren();
        pointList.replaceChildren();
    }
    function setVersionControls() {
        if (!selected || selected.state === 'deleted') { wipeVersions(); return; }
        if (versionBoard !== selected.uid) { wipeVersions(); versionBoard = selected.uid; }
        versions.hidden = false;
        find('checkpoints').hidden = selected.access_role !== 'owner';
        find('checkpoint-create').hidden = selected.state !== 'active';
    }
    function versionLabel(row) {
        return 'Версия ' + row.version + ' · ' + threadAuthor(row.author_id) + ' · ' + row.created_at;
    }
    async function readVersions(more = false) {
        const board = selected;
        if (!board || !versions.open || versionBoard !== board.uid) return;
        const epoch = ++versionEpoch;
        const before = more ? versionBefore : null;
        versionMore.hidden = document.activeElement !== versionMore;
        versionMore.setAttribute('aria-disabled','true');
        versionStatus.textContent = 'Загрузка истории…';
        try {
            const url = root.dataset.historyUrl.replace('BOARD_UID',board.uid);
            const data = await request(url + (before ? '?before=' + before : ''));
            if (epoch !== versionEpoch || scope.disposed || selected?.uid !== board.uid || !versions.open) return;
            if (!before) {
                versionList.replaceChildren();
                pointList.replaceChildren();
                for (const point of data.checkpoints) {
                    const item = document.createElement('li');
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'ui-button ui-button--secondary';
                    button.dataset.checkpoint = String(point.version);
                    button.textContent = 'Открыть личную копию';
                    item.append(document.createTextNode(versionLabel(point) + ' '),button);
                    pointList.append(item);
                }
            }
            for (const event of data.items) {
                const item = document.createElement('li');
                item.textContent = versionLabel(event) + ' · ' + (eventNames[event.action] || 'Изменение');
                versionList.append(item);
            }
            versionBefore = data.next_before;
            retryOlderVersions = null;
            versionMore.textContent = olderVersionsLabel;
            if (versionBefore === null && document.activeElement === versionMore) versions.querySelector('summary').focus();
            versionMore.hidden = versionBefore === null;
            versionStatus.textContent = versionList.childElementCount ? '' : 'Записей пока нет.';
        } catch (error) {
            if (epoch !== versionEpoch || scope.disposed || selected?.uid !== board.uid) return;
            if ([401,403,404].includes(error.status)) removeBoardAccess(error);
            else if (error.name !== 'AbortError') {
                versionStatus.textContent = error.status ? error.message : 'Нет связи. Повторите загрузку истории.';
                retryOlderVersions = more;
                versionMore.textContent = 'Повторить загрузку истории';
                versionMore.hidden = false;
            }
        } finally {
            if (epoch === versionEpoch) versionMore.removeAttribute('aria-disabled');
        }
    }
    scope.listen(versions,'toggle',()=>{ if (versions.open) readVersions(); else ++versionEpoch; });
    scope.listen(versionMore,'click',()=>{
        if (versionMore.getAttribute('aria-disabled') !== 'true') readVersions(retryOlderVersions ?? true);
    });
    scope.listen(find('checkpoint-create'),'click',()=>{ if (selected) mutate('checkpoint_create',selected); });
    scope.listen(pointList,'click',event=>{
        const checkpoint = event.target.closest('button[data-checkpoint]');
        if (selected && checkpoint) mutate('checkpoint_copy',selected,null,{checkpoint_version:Number(checkpoint.dataset.checkpoint)});
    });

    const exportForm = find('export-form');
    const importForm = find('import');
    const importApply = find('import-apply');
    const importSummary = find('import-summary');
    let readyImport = null;

    function setExportControls() {
        const owner = selected.access_role === 'owner';
        find('export').hidden = selected.state === 'deleted';
        find('backup-option').disabled = !owner;
        if (!owner && exportForm.elements.format.value==='backup') exportForm.elements.format.value='png';
        const frame = exportForm.elements.frame, picked = frame.value;
        frame.replaceChildren(new Option('Вся доска',''),...(selected.objects || [])
            .filter(o=>o.type==='frame').map(o=>new Option(o.text,o.uid)));
        frame.value = Array.from(frame.options).some(option=>option.value===picked) ? picked : '';
        frame.closest('label').hidden = exportForm.elements.format.value==='backup';
    }

    function downloadBoard(blob, extension) {
        if (scope.disposed) return;
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'notes-board.' + extension;
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(()=>URL.revokeObjectURL(url),2000);
    }

    async function renderRaster(markup,width,height,type) {
        const image = new Image();
        const url = URL.createObjectURL(new Blob([markup],{type:'image/svg+xml'}));
        try {
            image.src = url;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext('2d',{alpha:false});
            context.fillStyle = '#fff';
            context.fillRect(0,0,width,height);
            context.drawImage(image,0,0,width,height);
            return await new Promise((resolve,reject)=>canvas.toBlob(
                blob=>blob ? resolve(blob) : reject(new Error('Не удалось создать изображение.')),type,.9));
        } finally { URL.revokeObjectURL(url); }
    }

    // One static PDF page containing only our own JPEG raster, no imported PDF syntax or user-provided strings.
    function rasterPdf(jpeg,width,height) {
        const header = '%PDF-1.4\n';
        const operations = `q ${width} 0 0 ${height} 0 0 cm /Im0 Do Q\n`;
        const objects = [
            ['<< /Type /Catalog /Pages 2 0 R >>'],
            ['<< /Type /Pages /Kids [3 0 R] /Count 1 >>'],
            [`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${width} ${height}] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>`],
            [`<< /Type /XObject /Subtype /Image /Width ${width} /Height ${height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${jpeg.size} >>\nstream\n`,jpeg,'\nendstream'],
            [`<< /Length ${operations.length} >>\nstream\n`,operations,'endstream'],
        ];
        const parts = [header];
        const positions = ['0000000000 65535 f \n'];
        let offset = header.length;
        objects.forEach((value,i)=>{
            positions.push(String(offset).padStart(10,'0')+' 00000 n \n');
            const body = [String(i+1)+' 0 obj\n',...value,'\nendobj\n'];
            for (const part of body) { parts.push(part); offset += typeof part==='string' ? part.length : part.size; }
        });
        parts.push('xref\n0 6\n',...positions,'trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n'+offset+'\n%%EOF\n');
        return new Blob(parts,{type:'application/pdf'});
    }

    scope.listen(exportForm.elements.format,'change',setExportControls);
    scope.listen(exportForm,'submit',event=>{
        event.preventDefault();
        if (!selected || selected.state==='deleted') return;
        const board = selected;
        const format = exportForm.elements.format.value;
        const frameUid = exportForm.elements.frame.value;
        run(async ()=>{
            const data = await request(root.dataset.exportUrl.replace('BOARD_UID',board.uid)+'?format='+format);
            if (format==='backup') downloadBoard(new Blob([JSON.stringify(data)],{type:'application/json'}),'json');
            else {
                const {markup,width,height} = await viewBoard.exportSvg(data.objects,frameUid);
                if (format==='svg') downloadBoard(new Blob([markup],{type:'image/svg+xml'}),'svg');
                else {
                    const image = await renderRaster(markup,width,height,format==='png' ? 'image/png' : 'image/jpeg');
                    downloadBoard(format==='pdf' ? rasterPdf(image,width,height) : image,format);
                }
            }
            return 'Файл экспорта подготовлен.';
        });
    });

    function clearImport() {
        readyImport = null;
        importApply.hidden = true;
        importSummary.textContent = '';
    }
    scope.listen(importForm.elements.file,'change',clearImport);
    scope.listen(importForm,'submit',event=>{
        event.preventDefault();
        clearImport();
        const file = importForm.elements.file.files[0];
        if (!file) return;
        run(async ()=>{
            if (file.size>900000) return 'Копия доски превышает допустимый размер.';
            let backup;
            try { backup = JSON.parse(await file.text()); } catch { return 'Файл не является копией Notes в формате JSON.'; }
            const result = await request(root.dataset.importPreviewUrl,{backup},true);
            if (importForm.elements.file.files[0] !== file || scope.disposed) return;
            readyImport = {backup,expected_hash:result.expected_hash};
            importSummary.textContent = result.title+' · объектов: '+result.object_count+' · вложений: '+result.file_count+
                ' · карточек ресурсов: '+result.resource_count;
            importApply.hidden = false;
            return 'Копия проверена. Исходная доска не изменится.';
        });
    });
    scope.listen(importApply,'click',()=>{ if (readyImport) mutate('import_board',null,null,readyImport); });

    function mutate(action, board, title = null, fields = {}, retained = null) {
        if (action.startsWith('object_')) { queueCanvas(action,board,fields,retained); return; }
        if (!canLeaveCanvas()) return;
        if (hasDiscussionDraft() && (['create','import_board','duplicate','checkpoint_copy','accept','archive','delete'].includes(action) || board?.uid !== selected?.uid)) {
            threadStatus.textContent = 'Отправьте или очистите черновик комментария перед этим действием.';
            return;
        }
        if (conflict && (['create','import_board','duplicate','checkpoint_copy','accept','archive','delete'].includes(action) || board?.uid !== selected?.uid)) {
            setCanvasStatus('Скопируйте или уберите черновик конфликтующего изменения','unsaved');
            return;
        }
        run(async () => {
            // Повтор копирования той же точки не создаёт вторую копию,
            // даже если синхронизация уже показала версию после первого запроса.
            const intentVersion = action === 'checkpoint_copy' ? null : board?.version;
            const key = JSON.stringify([action,board?.uid,intentVersion,title,fields]);
            if (pending?.key !== key) {
                const payload = {action,command_id:id(),...fields};
                if (board) payload.expected_version = board.version;
                if (title !== null) payload.title = title;
                if (['duplicate','checkpoint_copy'].includes(action)) payload.copy_uid = id();
                pending = {key,uid:board?.uid || id(),payload};
            }
            let result;
            try {
                result = await request(root.dataset.commandUrl.replace('BOARD_UID', pending.uid), pending.payload);
            } catch (error) {
                if (![403,404,409,422].includes(error.status)) throw error;
                pending = null;
                if (error.status !== 422) {
                    selected = null;
                    showLibrary(null);
                    viewBoard();
                    await loadList();
                    await loadInbox();
                    if (board && action !== 'accept' && error.status === 409) await show(board.uid);
                }
                return error.message;
            }
            pending = null;
            if (action === 'create') create.reset();
            if (action === 'import_board') { importForm.reset(); clearImport(); }
            if (action === 'invite') inviteForm.reset();
            if (action === 'checkpoint_create') {
                if (history.board === board.uid && history.version === board.version) history.version = result.version;
                await show(board.uid,viewBoard.selection(),true);
                await readVersions();
                return 'Точка восстановления сохранена.';
            }
            await loadInbox();
            filter.elements.state.value = result.state;
            query = {state:result.state,q:''};
            filter.elements.q.value = '';
            await loadList();
            await show(result.uid);
            return ({create:'Доска создана.',import_board:'Личная доска создана из копии.',rename:'Название сохранено.',duplicate:'Копия создана.',checkpoint_copy:'Личная копия открыта. Оригинал не изменён.',
                invite:'Приглашение создано.',accept:'Приглашение принято.',revoke_member:'Доступ отозван.',
                revoke_invitation:'Приглашение отозвано.',archive:'Доска в архиве.',restore:'Доска восстановлена.',delete:'Доска в корзине.'})[action];
        });
    }

    scope.listen(create,'submit',(event) => {
        event.preventDefault();
        mutate('create',null,create.elements.title.value.trim());
    });
    scope.listen(back,'click',() => {
        if (busy || !canLeaveCanvas()) return;
        if (hasDiscussionDraft()) {
            settings.open = true;
            discussions.open = true;
            threadStatus.textContent = 'Отправьте или очистите черновик комментария перед выходом.';
            return;
        }
        if (conflict) {
            setCanvasStatus('Скопируйте или уберите черновик конфликтующего изменения перед выходом','unsaved');
            return;
        }
        const uid = selected?.uid;
        selected = null;
        wipeDiscussions();
        wipeVersions();
        resetHistory(null);
        showLibrary(uid,true);
        viewBoard();
        feedback.textContent = '';
    });
    scope.listen(filter,'submit',(event) => {
        event.preventDefault();
        if (!canLeaveCanvas()) return;
        selected = null;
        showLibrary(null);
        viewBoard();
        query = {state:filter.elements.state.value,q:filter.elements.q.value.trim()};
        run(async () => {
            await loadList();
            await loadInbox();
        });
    });
    scope.listen(list,'click',(event) => {
        const button = event.target.closest('button[data-uid]');
        if (!button || !canLeaveCanvas()) return;
        if (hasDiscussionDraft() && selected?.uid !== button.dataset.uid) {
            threadStatus.textContent = 'Отправьте или очистите черновик комментария перед сменой доски.';
            return;
        }
        if (conflict && selected?.uid !== button.dataset.uid) {
            setCanvasStatus('Скопируйте или уберите черновик конфликтующего изменения перед сменой доски','unsaved');
            return;
        }
        run(() => show(button.dataset.uid), 'Открываем доску…');
    });
    scope.listen(edit,'submit',(event) => {
        event.preventDefault();
        const action = event.submitter?.value;
        if (selected && action) mutate(action,selected,action === 'rename' ? edit.elements.title.value.trim() : null);
    });
    scope.listen(find('previous'),'click',() => run(() => loadList(page - 1)));
    scope.listen(find('next'),'click',() => run(() => loadList(page + 1)));
    scope.listen(find('list-retry'),'click',() => run(() => loadList(retryListPage)));
    scope.listen(inviteForm,'submit',(event) => {
        event.preventDefault();
        if (selected) mutate('invite', selected, null, {
            subject:Number(inviteForm.elements.subject.value),role:inviteForm.elements.role.value,
        });
    });
    scope.listen(find('inbox-prev'),'click',() => run(() => loadInbox(inboxPage - 1)));
    scope.listen(find('inbox-next'),'click',() => run(() => loadInbox(inboxPage + 1)));
    scope.listen(find('inbox-retry'),'click',() => run(() => loadInbox(retryInboxPage)));
    run(async () => {
        await Promise.all([loadList(),loadInbox()]);
        const params = new URLSearchParams(location.search);
        const board = params.get('board');
        const thread = params.get('thread');
        if (board && boardUidPattern.test(board)) {
            await show(board);
            if (thread && boardUidPattern.test(thread) && !discussions.hidden) {
                ignoreDiscussionToggle = true;
                settings.open = true;
                discussions.open = true;
                await readDiscussions(1,thread,1);
                if (!threadDetail.hidden) threadDetail.scrollIntoView({block:'nearest'});
            }
        }
    });
});
