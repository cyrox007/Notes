<?php
declare(strict_types=1);
/** @var \Core\NativeViewRenderer $view */
ob_start();
?>
<section class="ui-form" data-visual-boards data-viewer-id="<?= (int) $viewer_id ?>"
         data-invitations-url="<?= $view->e($view->route('boards_invitations')) ?>"
         data-file-targets-url="<?= $view->e($view->route('boards_file_targets')) ?>"
         data-resource-targets-url="<?= $view->e($view->route('boards_resource_targets')) ?>"
         data-list-url="<?= $view->e($view->route('boards_list')) ?>"
         data-discussions-url="<?= $view->e($view->route('boards_discussions', ['uid'=>'BOARD_UID'])) ?>"
         data-history-url="<?= $view->e($view->route('boards_history', ['uid'=>'BOARD_UID'])) ?>"
         data-export-url="<?= $view->e($view->route('boards_export', ['uid'=>'BOARD_UID'])) ?>"
         data-import-preview-url="<?= $view->e($view->route('boards_import_preview')) ?>"
         data-show-url="<?= $view->e($view->route('boards_show', ['uid'=>'BOARD_UID'])) ?>"
         data-sync-url="<?= $view->e($view->route('boards_sync', ['uid'=>'BOARD_UID'])) ?>"
         data-command-url="<?= $view->e($view->route('boards_command', ['uid'=>'BOARD_UID'])) ?>">
    <?= $view->csrfInput() ?>
    <noscript>Для работы с досками включите JavaScript.</noscript>
    <progress class="board-activity" aria-hidden="true"></progress>
    <p role="status" aria-live="polite" data-board-feedback></p>
    <div class="board-library" data-board-library>
    <header class="module-page-header"><h1 tabindex="-1" data-board-library-heading>Визуальные доски</h1></header>
    <form data-board-create>
        <fieldset disabled>
            <legend>Новая личная доска</legend>
            <label>Название <input name="title" maxlength="160" required autocomplete="off"></label>
            <button type="submit" class="ui-button ui-button--primary">Создать</button>
        </fieldset>
    </form>
    <details>
        <summary>Импорт копии доски</summary>
        <form data-board-import>
            <fieldset disabled>
                <label>Файл копии <input name="file" type="file" accept=".json,application/json" required></label>
                <button type="submit" class="ui-button ui-button--secondary">Проверить копию</button>
                <p data-board-import-summary role="status" aria-live="polite"></p>
                <button type="button" class="ui-button ui-button--primary" data-board-import-apply hidden>Создать личную доску из копии</button>
            </fieldset>
        </form>
    </details>
    <form data-board-filter>
        <fieldset disabled>
            <legend>Личные и общие доски</legend>
            <label>Состояние
                <select name="state">
                    <option value="active">Активные</option>
                    <option value="archived">Архив</option>
                    <option value="deleted">Корзина</option>
                </select>
            </label>
            <label>Поиск по названию <input name="q" maxlength="100" type="search" autocomplete="off"></label>
            <button type="submit" class="ui-button ui-button--secondary">Найти</button>
        </fieldset>
    </form>
    <p class="board-collection-status" data-board-list-status role="status" hidden></p>
    <button type="button" class="ui-button ui-button--secondary" data-board-list-retry hidden>Повторить загрузку списка</button>
    <ul class="board-collection" data-board-list></ul>
    <button type="button" class="ui-button ui-button--secondary" data-board-previous hidden>Предыдущие</button>
    <button type="button" class="ui-button ui-button--secondary" data-board-next hidden>Следующие</button>
    <details class="board-library__invitations" aria-label="Приглашения на доски" open>
        <summary>Входящие приглашения</summary>
        <p>Ваш ID для приглашений: <?= (int) $viewer_id ?></p>
        <p class="board-collection-status" data-board-inbox-status role="status" hidden></p>
        <button type="button" class="ui-button ui-button--secondary" data-board-inbox-retry hidden>Повторить загрузку приглашений</button>
        <ul class="board-collection" data-board-inbox></ul>
        <button type="button" class="ui-button ui-button--secondary" data-board-inbox-prev hidden>Предыдущие приглашения</button>
        <button type="button" class="ui-button ui-button--secondary" data-board-inbox-next hidden>Ещё приглашения</button>
    </details>
    </div>
    <section class="board-workspace" data-board-detail hidden aria-labelledby="visualBoardTitle">
        <header class="board-workspace__heading">
            <button type="button" class="ui-button ui-button--secondary" data-board-back>К доскам</button>
            <h1 id="visualBoardTitle" data-board-title tabindex="-1"></h1>
            <p data-board-state></p>
        </header>
        <section class="board-viewport" data-board-viewport hidden aria-labelledby="visualBoardViewportTitle">
            <h3 id="visualBoardViewportTitle" class="visually-hidden">Холст</h3>
            <div class="board-workspace__bottom">
            <div class="board-viewport__toolbar board-workspace__zoom" role="group" aria-label="Масштаб и направляющие">
                <button type="button" class="ui-button ui-button--secondary" data-board-zoom-out aria-label="Уменьшить масштаб">−</button>
                <output data-board-zoom-level aria-live="off">100%</output>
                <button type="button" class="ui-button ui-button--secondary" data-board-zoom-in aria-label="Увеличить масштаб">+</button>
                <button type="button" class="ui-button ui-button--secondary" data-board-fit aria-label="Показать всё">Всё</button>
                <label><input type="checkbox" data-board-grid checked> Сетка</label>
                <label><input type="checkbox" data-board-guides checked> Оси</label>
            </div>
            <div class="board-viewport__toolbar" data-board-saving hidden>
                <button class="ui-button ui-button--secondary" type="button" data-board-undo aria-label="Отменить действие" title="Отменить действие">↶</button>
                <button class="ui-button ui-button--secondary" type="button" data-board-redo aria-label="Повторить действие" title="Повторить действие">↷</button>
                <button class="ui-button ui-button--secondary" type="button" data-board-save-retry hidden>Повторить сохранение</button>
                <output data-board-save-state role="status" aria-live="polite"></output>
            </div>
            </div>
            <p data-board-presence hidden></p>
            <details data-board-conflict hidden>
                <summary>Несохранённый вариант конфликтующего изменения</summary>
                <label>Копия для ручного восстановления <textarea readonly rows="3" data-board-conflict-copy></textarea></label>
                <button class="ui-button ui-button--secondary" type="button" data-board-conflict-dismiss>Убрать копию</button>
            </details>
            <div class="board-viewport__toolbar board-viewport__regions" data-board-region-nav hidden>
                <label>Фрейм или область <select data-board-region-choice></select></label>
                <button type="button" class="ui-button ui-button--secondary" data-board-region-jump>Перейти</button>
                <button type="button" class="ui-button ui-button--primary" data-board-presentation-open hidden>Режим презентации</button>
            </div>
            <details class="board-workspace__tools" data-board-tools hidden>
                <summary class="ui-button ui-button--secondary">Инструменты</summary>
            <form class="board-viewport__objects" data-board-object-form hidden>
                <fieldset disabled>
                    <legend>Объекты холста</legend>
                    <div class="board-viewport__diagram-tools">
                        <label>Набор фигур
                            <select name="shape_set">
                                <option value="">Выберите фигуру</option>
                                <optgroup label="Блок-схема">
                                    <option value="terminator">Начало / конец</option><option value="rectangle">Процесс</option>
                                    <option value="diamond">Решение</option><option value="data">Ввод / вывод</option>
                                </optgroup>
                                <optgroup label="Интеллект-карта"><option value="topic">Тема</option></optgroup>
                            </select>
                        </label>
                        <label>Библиотека шаблонов <select name="diagram_template"></select></label>
                        <button class="ui-button ui-button--secondary" type="button" data-board-template-insert>Вставить шаблон</button>
                        <span data-board-template-description></span>
                    </div>
                    <label>Объект
                        <select name="existing"><option value="">Новый объект</option></select>
                    </label>
                    <label>Тип
                        <select name="kind">
                            <option value="sticky">Стикер</option><option value="text">Текст</option>
                            <option value="rectangle">Прямоугольник</option><option value="ellipse">Овал</option>
                            <option value="diamond">Ромб</option><option value="line">Линия</option>
                            <option value="terminator">Начало / конец</option><option value="data">Ввод / вывод</option><option value="topic">Тема карты</option>
                            <option value="arrow">Стрелка</option><option value="image">Изображение из Files</option><option value="file">Вложение из Files</option><option value="link">Ссылка на файл</option>
                            <option value="resource">Карточка ресурса</option>
                            <option value="frame">Фрейм</option><option value="area">Область</option><option value="stroke">Карандаш</option><option value="connector">Соединитель</option>
                        </select>
                    </label>
                    <label>Цвет
                        <select name="color">
                            <option value="yellow">Жёлтый</option><option value="blue">Синий</option>
                            <option value="green">Зелёный</option><option value="pink">Розовый</option>
                            <option value="white">Белый</option><option value="ink">Чёрный</option>
                        </select>
                    </label>
                    <span data-board-object-style>
                        <label>Текст <textarea name="label" maxlength="500" rows="2"></textarea></label>
                        <label><input type="checkbox" name="bold"> Полужирный</label>
                        <label><input type="checkbox" name="italic"> Курсив</label>
                    </span>
                    <div data-board-object-files hidden>
                        <label>Найти в личных файлах <input name="file_query" type="search" maxlength="190"></label>
                        <button type="button" class="ui-button ui-button--secondary" data-board-file-search>Найти файлы</button>
                        <label>Результаты <select name="file_choice"><option value="">Выберите файл</option></select></label>
                        <label>Или ссылка на скачивание в общих Files
                            <input name="file_reference" type="text" maxlength="240" autocomplete="off">
                        </label>
                        <p>Права файлов сохраняются. Доступ к доске сам по себе не открывает вложения.</p>
                    </div>
                    <div data-board-object-resource hidden>
                        <label>Модуль <select name="resource_kind">
                            <option value="note">Заметки</option><option value="task">Задачи</option>
                            <option value="file">Файлы</option><option value="event">Календарь</option>
                        </select></label>
                        <label>Название <input name="resource_query" type="search" maxlength="190"></label>
                        <button type="button" class="ui-button ui-button--secondary" data-board-resource-search>Найти ресурс</button>
                        <label>Результаты <select name="resource_choice"><option value="">Выберите ресурс</option></select></label>
                        <p>Карточку видят участники доски. Название и ссылка доступны только тем, у кого есть права на исходный объект.</p>
                    </div>
                    <label data-board-object-region-name hidden>Название <input name="region_name" maxlength="160" type="text"></label>
                    <span data-board-object-anchors hidden>
                        <label>Из <select name="from"></select></label>
                        <label>В <select name="to"></select></label>
                        <label>Подпись связи <input type="text" name="connector_caption" maxlength="80"></label>
                    </span>
                    <span data-board-object-geometry hidden>
                        <label>Ширина <input type="number" name="width" min="24" max="1600" step="1"></label>
                        <label>Высота <input type="number" name="height" min="24" max="1600" step="1"></label>
                        <label>Поворот, ° <input type="number" name="rotation" min="-180" max="180" step="1"></label>
                    </span>
                    <button class="ui-button ui-button--primary" type="submit" data-board-object-save>Добавить в центр</button>
                    <button class="ui-button ui-button--secondary" type="button" data-board-object-place>Поставить на холсте</button>
                    <button class="ui-button ui-button--danger" type="button" data-board-object-remove hidden>Удалить объект</button>
                    <div class="board-viewport__diagram-tools" data-board-topic-tools hidden>
                        <label>Дочерняя тема <input type="text" name="child_topic" maxlength="160" autocomplete="off"></label>
                        <button class="ui-button ui-button--secondary" type="button" data-board-topic-add>Добавить ветвь</button>
                    </div>
                    <div data-board-object-tools hidden>
                        <label>Добавить к выделению <select name="additional" aria-label="Добавить к выделению"></select></label>
                        <button class="ui-button ui-button--secondary" type="button" data-board-object-select-add>Добавить</button>
                        <label>Действие <select name="operation">
                            <option value="duplicate">Копировать</option><option value="group">Группировать</option><option value="ungroup">Разгруппировать</option>
                            <option value="lock">Заблокировать</option><option value="unlock">Разблокировать</option>
                            <option value="grow">Увеличить на 20%</option><option value="shrink">Уменьшить на 20%</option>
                            <option value="turnLeft">Повернуть влево на 15°</option><option value="turnRight">Повернуть вправо на 15°</option>
                            <option value="front">На передний план</option><option value="back">На задний план</option>
                            <option value="left">По левому краю</option><option value="centerX">По центру (горизонталь)</option><option value="right">По правому краю</option>
                            <option value="top">По верхнему краю</option><option value="centerY">По центру (вертикаль)</option><option value="bottom">По нижнему краю</option>
                            <option value="spreadX">Распределить по горизонтали</option><option value="spreadY">Распределить по вертикали</option>
                        </select></label>
                        <button class="ui-button ui-button--secondary" type="button" data-board-object-operate>Применить к выделению</button>
                        <output data-board-object-selection aria-live="polite"></output>
                    </div>
                    <p role="status" data-board-object-hint></p>
                </fieldset>
            </form>
            </details>
            <p id="visualBoardViewportHelp" class="visually-hidden">Перетащите холст или используйте стрелки. Прокрутка перемещает холст. Для масштаба используйте Ctrl и колесо, щипок на тачпаде или экране либо кнопки. По объекту: щелчок выделяет, Shift + щелчок добавляет или убирает из выделения, перетаскивание перемещает. Нажмите Esc, чтобы выйти к кнопкам.</p>
            <div data-board-surface-home>
                <div class="board-viewport__surface" data-board-surface tabindex="0" role="region"
                     aria-label="Бесконечный холст" aria-describedby="visualBoardViewportHelp">
                    <svg class="board-viewport__world" aria-hidden="true">
                        <g data-board-guide-lines><line data-board-axis-x/><line data-board-axis-y/></g>
                        <defs><clipPath id="visualBoardPresentationClip"><rect data-board-presentation-clip/></clipPath></defs>
                        <g data-board-world></g>
                        <g data-board-presence-layer pointer-events="none"></g>
                    </svg>
                    <p class="board-viewport__empty" data-board-canvas-empty hidden></p>
                </div>
            </div>
            <div popover="auto" data-board-camera-menu role="group" aria-label="Действия с холстом">
                <button type="button" class="ui-button ui-button--secondary" data-camera-action="zoom-in">Увеличить масштаб</button>
                <button type="button" class="ui-button ui-button--secondary" data-camera-action="zoom-out">Уменьшить масштаб</button>
                <button type="button" class="ui-button ui-button--secondary" data-camera-action="fit">Показать всё</button>
            </div>
            <dialog class="board-viewport__presentation" data-board-presentation aria-labelledby="visualBoardPresentationTitle">
                <div class="board-viewport__toolbar">
                    <h3 id="visualBoardPresentationTitle">Презентация доски</h3>
                    <button type="button" class="ui-button ui-button--secondary" data-board-presentation-prev>Назад</button>
                    <button type="button" class="ui-button ui-button--secondary" data-board-presentation-next>Далее</button>
                    <button type="button" class="ui-button ui-button--secondary" data-board-presentation-close>Выйти</button>
                    <output data-board-presentation-position aria-live="polite"></output>
                </div>
                <div data-board-presentation-stage></div>
            </dialog>
            <button type="button" class="board-viewport__map ui-button ui-button--secondary" data-board-minimap
                    aria-label="Мини-карта: щёлкните для перехода или нажмите Enter, чтобы показать всё">
                <svg viewBox="0 0 128 80" aria-hidden="true">
                    <rect data-board-map-content/>
                    <path data-board-map-origin/>
                    <rect data-board-map-window/>
                </svg>
            </button>
        </section>
        <details class="board-workspace__settings" data-board-settings>
            <summary class="ui-button ui-button--secondary">Управление</summary>
            <div class="board-workspace__settings-body">
        <details data-board-discussions hidden>
            <summary>Обсуждения на доске</summary>
            <p data-board-discussion-status role="status" aria-live="polite"></p>
            <button type="button" class="ui-button ui-button--secondary" data-board-discussion-retry hidden>Повторить загрузку обсуждений</button>
            <form data-board-thread-create hidden>
                <fieldset disabled>
                    <legend>Новое обсуждение</legend>
                    <label>Объект или область <select name="anchor" required></select></label>
                    <label>Комментарий <textarea name="body" required maxlength="2000" rows="3"></textarea></label>
                    <button class="ui-button ui-button--primary" type="submit">Начать обсуждение</button>
                </fieldset>
            </form>
            <ul data-board-thread-list></ul>
            <button type="button" class="ui-button ui-button--secondary" data-board-thread-prev hidden>Предыдущие обсуждения</button>
            <button type="button" class="ui-button ui-button--secondary" data-board-thread-next hidden>Следующие обсуждения</button>
            <section data-board-thread-detail hidden aria-label="Выбранное обсуждение">
                <h3 data-board-thread-anchor></h3>
                <p data-board-thread-state></p>
                <p data-board-thread-author></p>
                <p class="board-discussion__text" data-board-thread-body></p>
                <ol data-board-thread-replies></ol>
                <button type="button" class="ui-button ui-button--secondary" data-board-reply-prev hidden>Более новые ответы</button>
                <button type="button" class="ui-button ui-button--secondary" data-board-reply-next hidden>Более ранние ответы</button>
                <button type="button" class="ui-button ui-button--secondary" data-board-thread-toggle hidden>Закрыть обсуждение</button>
                <form data-board-thread-reply hidden>
                    <fieldset disabled>
                        <legend>Ответить</legend>
                        <label>Ответ <textarea name="body" required maxlength="2000" rows="3"></textarea></label>
                        <button class="ui-button ui-button--primary" type="submit">Отправить ответ</button>
                    </fieldset>
                </form>
            </section>
        </details>
        <details data-board-export hidden>
            <summary>Экспорт доски</summary>
            <form data-board-export-form>
                <fieldset disabled>
                    <label>Область <select name="frame"><option value="">Вся доска</option></select></label>
                    <label>Формат
                        <select name="format">
                            <option value="png">PNG</option><option value="svg">SVG</option><option value="pdf">PDF</option>
                            <option value="backup" data-board-backup-option>Копия Notes (JSON)</option>
                        </select>
                    </label>
                    <button class="ui-button ui-button--secondary" type="submit">Скачать</button>
                </fieldset>
            </form>
        </details>
        <details data-board-versions hidden>
            <summary>История изменений</summary>
            <p data-board-versions-status role="status" aria-live="polite"></p>
            <section aria-label="Точки восстановления" data-board-checkpoints hidden>
                <h3>Точки восстановления</h3>
                <p>Хранятся десять последних точек. Восстановление открывает личную копию холста без изменения оригинала.</p>
                <button type="button" class="ui-button ui-button--secondary" data-board-checkpoint-create>Сохранить точку восстановления</button>
                <ul data-board-checkpoint-list></ul>
            </section>
            <ol data-board-version-list></ol>
            <button type="button" class="ui-button ui-button--secondary" data-board-versions-more hidden>Более ранние изменения</button>
        </details>
        <form data-board-edit>
            <fieldset disabled>
                <legend>Действия с доской</legend>
                <label data-board-rename>Новое название <input name="title" maxlength="160" autocomplete="off"></label>
                <button type="submit" name="action" value="rename" class="ui-button ui-button--primary">Переименовать</button>
                <button type="submit" name="action" value="duplicate" class="ui-button ui-button--secondary">Дублировать</button>
                <button type="submit" name="action" value="archive" class="ui-button ui-button--secondary">Архивировать</button>
                <button type="submit" name="action" value="restore" class="ui-button ui-button--primary">Восстановить</button>
                <button type="submit" name="action" value="delete" class="ui-button ui-button--danger">Переместить в корзину</button>
            </fieldset>
        </form>
        <section data-board-access hidden aria-label="Доступ к доске">
            <h3>Доступ к доске</h3>
            <form data-board-invite>
                <fieldset disabled>
                    <legend>Пригласить участника</legend>
                    <label>ID аккаунта <input type="number" name="subject" min="1" max="2147483647" required></label>
                    <label>Права
                        <select name="role">
                            <option value="viewer">Просмотр</option>
                            <option value="commenter">Просмотр и комментарии</option>
                            <option value="editor">Просмотр, комментарии и редактирование</option>
                        </select>
                    </label>
                    <button type="submit" class="ui-button ui-button--primary">Пригласить</button>
                </fieldset>
            </form>
            <h4>Участники</h4>
            <ul data-board-members></ul>
            <h4>Ожидают ответа</h4>
            <ul data-board-outgoing></ul>
        </section>
            </div>
        </details>
    </section>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title'=>'Визуальные доски',
    'module_styles'=>[$view->moduleAsset('boards', 'viewport.css')],
    'module_scripts'=>[$view->moduleAsset('boards', 'boards.js')],
], $content);
