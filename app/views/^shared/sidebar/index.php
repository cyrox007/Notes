<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$currentUser = isset($user) && is_array($user) ? $user : [];
$access = isset($workspaceAccess) && is_array($workspaceAccess) ? $workspaceAccess : [];
$workspaceVersion = isset($version) ? trim((string) $version) : '';
$activeRouteName = (string) ($workspace_route_name ?? '');
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
?>
<aside class="sidebar" id="workspaceSidebar" aria-label="Основная навигация">
    <div class="sidebar__top">
        <a href="<?= $view->e($view->route('main')) ?>" class="sidebar__brand" title="Workspace Organizer">
            <img class="sidebar__brand-mark" src="<?= $view->e($baseUrl) ?>/assets/img/workspace-brand-mark.svg" alt="" aria-hidden="true">
            <span class="sidebar__brand-copy">
                <strong>Workspace</strong>
                <small>Organizer <?= $view->e($workspaceVersion !== '' ? $workspaceVersion : '1.0') ?></small>
            </span>
        </a>
    </div>

    <nav class="sidebar__menu" aria-label="Разделы Workspace Organizer">
        <a href="<?= $view->e($view->route('main')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'main' ? ' aria-current="page"' : '' ?> data-nav-key="home" title="Главная">
            <span class="sidebar__menu-icon"><i class="fa fa-home" aria-hidden="true"></i></span>
            <span class="sidebar__menu-label">Главная</span>
        </a>

        <a href="<?= $view->e($view->route('workspace_search')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'workspace_search' ? ' aria-current="page"' : '' ?> data-nav-key="search" title="Поиск">
            <span class="sidebar__menu-icon"><i class="fa fa-search" aria-hidden="true"></i></span>
            <span class="sidebar__menu-label">Поиск</span>
        </a>

        <?php if (!empty($access['notes'])): ?>
            <a href="<?= $view->e($view->route('notes')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'notes' ? ' aria-current="page"' : '' ?> data-nav-key="notes" title="Заметки">
                <span class="sidebar__menu-icon"><i class="fa fa-sticky-note-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Заметки</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['tasks'])): ?>
            <a href="<?= $view->e($view->route('tasks')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'tasks' ? ' aria-current="page"' : '' ?> data-nav-key="tasks" title="Задачи">
                <span class="sidebar__menu-icon"><i class="fa fa-check-square-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Задачи</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['boards'])): ?>
            <a href="<?= $view->e($view->route('boards')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'boards' ? ' aria-current="page"' : '' ?> data-nav-key="boards" title="Визуальные доски">
                <span class="sidebar__menu-icon"><i class="fa fa-columns" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Визуальные доски</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['workspaces'])): ?>
            <a href="<?= $view->e($view->route('workspaces')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'workspaces' ? ' aria-current="page"' : '' ?> data-nav-key="workspaces" title="Рабочие пространства">
                <span class="sidebar__menu-icon"><i class="fa fa-th-large" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Рабочие пространства</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['auto'])): ?>
            <a href="<?= $view->e($view->route('auto_vehicles_page')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'auto_vehicles_page' ? ' aria-current="page"' : '' ?> data-nav-key="auto" title="Авто">
                <span class="sidebar__menu-icon"><i class="fa fa-car" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Авто</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['calendar'])): ?>
            <a href="<?= $view->e($view->route('calendar')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'calendar' ? ' aria-current="page"' : '' ?> data-nav-key="calendar" title="Календарь">
                <span class="sidebar__menu-icon"><i class="fa fa-calendar-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Календарь</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['defects'])): ?>
            <a href="<?= $view->e($view->route('defects')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'defects' ? ' aria-current="page"' : '' ?> data-nav-key="defects" title="Дефекты">
                <span class="sidebar__menu-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Дефекты</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['work_permits'])): ?>
            <a href="<?= $view->e($view->route('work_permits')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'work_permits' ? ' aria-current="page"' : '' ?> data-nav-key="work_permits" title="Наряды и допуски">
                <span class="sidebar__menu-icon"><i class="fa fa-clipboard" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Наряды и допуски</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['files'])): ?>
            <a href="<?= $view->e($view->route('files')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'files' ? ' aria-current="page"' : '' ?> data-nav-key="files" title="Файлы">
                <span class="sidebar__menu-icon"><i class="fa fa-folder-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Файлы</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['messenger'])): ?>
            <a href="<?= $view->e($view->route('messenger')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'messenger' ? ' aria-current="page"' : '' ?> data-nav-key="messenger" title="Мессенджер">
                <span class="sidebar__menu-icon"><i class="fa fa-comment-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Мессенджер</span>
                <span class="sidebar__menu-badge" id="messenger-unread-badge" hidden aria-live="polite" aria-label="Непрочитанных сообщений: 0">0</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['profile'])): ?>
            <a href="<?= $view->e($view->route('profile')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'profile' ? ' aria-current="page"' : '' ?> data-nav-key="profile" title="Профиль">
                <span class="sidebar__menu-icon"><i class="fa fa-user-o" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Профиль</span>
            </a>
        <?php endif; ?>

        <?php if (!empty($access['admin'])): ?>
            <a href="<?= $view->e($view->route('adminpanel')) ?>" class="sidebar__menu-link"<?= $activeRouteName === 'adminpanel' ? ' aria-current="page"' : '' ?> data-nav-key="admin" title="Админ">
                <span class="sidebar__menu-icon"><i class="fa fa-users" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Админ</span>
            </a>
        <?php endif; ?>
    </nav>

    <div class="sidebar__bottom">
        <div class="sidebar__theme" data-theme-picker aria-label="Цветовая тема">
            <button type="button" data-theme-option="light" aria-label="Светлая тема" title="Светлая тема">
                <i class="fa fa-sun-o" aria-hidden="true"></i>
            </button>
            <button type="button" data-theme-option="system" aria-label="Системная тема" title="Системная тема">
                <i class="fa fa-desktop" aria-hidden="true"></i>
            </button>
            <button type="button" data-theme-option="dark" aria-label="Тёмная тема" title="Тёмная тема">
                <i class="fa fa-moon-o" aria-hidden="true"></i>
            </button>
        </div>

        <?php if (!empty($access['license_manage']) && !empty($access['admin'])): ?>
            <a href="<?= $view->e($view->route('admin_settings')) ?>" class="sidebar__utility"<?= $activeRouteName === 'admin_settings' ? ' aria-current="page"' : '' ?> data-nav-key="admin" title="Системные настройки">
                <span class="sidebar__menu-icon"><i class="fa fa-cog" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Настройки</span>
            </a>
        <?php elseif (!empty($access['license_manage'])): ?>
            <a href="<?= $view->e($view->route('system_license')) ?>" class="sidebar__utility"<?= $activeRouteName === 'system_license' ? ' aria-current="page"' : '' ?> data-nav-key="license" title="Лицензия">
                <span class="sidebar__menu-icon"><i class="fa fa-key" aria-hidden="true"></i></span>
                <span class="sidebar__menu-label">Лицензия</span>
            </a>
        <?php endif; ?>

        <button type="button" class="sidebar__utility sidebar__collapse" data-sidebar-toggle aria-controls="workspaceSidebar" aria-expanded="true" title="Свернуть меню">
            <span class="sidebar__menu-icon"><i class="fa fa-angle-double-left" aria-hidden="true"></i></span>
            <span class="sidebar__menu-label">Свернуть</span>
        </button>
    </div>
</aside>
<!-- Контролы разделов добавляются из уже разрешённых ссылок сайдбара.
     Без JS сохраняется штатное меню в шапке. -->
<nav class="workspace-mobile-nav" data-mobile-bottom-nav aria-label="Основные разделы">
    <button type="button" class="workspace-mobile-nav__item workspace-mobile-nav__more" data-sidebar-toggle
            aria-controls="workspaceSidebar" aria-expanded="false" aria-label="Ещё" title="Ещё">
        <span class="workspace-mobile-nav__icon"><i class="fa fa-ellipsis-h" aria-hidden="true"></i></span>
        <span class="workspace-mobile-nav__label">Ещё</span>
        <span class="workspace-mobile-nav__badge" data-mobile-nav-unread hidden aria-hidden="true"></span>
    </button>
</nav>
