<?php

declare(strict_types=1);

/** @var \Core\NativeViewRenderer $view */
$currentUser = isset($user) && is_array($user) ? $user : [];
$access = isset($workspaceAccess) && is_array($workspaceAccess) ? $workspaceAccess : [];
$state = isset($update_state) && is_array($update_state) ? $update_state : [];
$result = isset($update_result) && is_array($update_result) ? $update_result : null;
$flash = isset($updates_flash) && is_array($updates_flash) ? $updates_flash : null;
$supportGrant = isset($support_diagnostics_grant) && is_array($support_diagnostics_grant)
    ? $support_diagnostics_grant
    : null;
$siteName = isset($sitename) ? (string) $sitename : 'Workspace Organizer';
$workspaceVersion = isset($version) ? (string) $version : '';
$baseUrl = isset($base_url) ? rtrim((string) $base_url, '/') : '';
$issues = isset($state['issues']) && is_array($state['issues']) ? $state['issues'] : [];
$trustedKeys = isset($state['trusted_key_ids']) && is_array($state['trusted_key_ids']) ? $state['trusted_key_ids'] : [];
$canCheck = !empty($state['can_check']);
$canStage = !empty($state['can_stage']);
$canOfflineUpload = !empty($state['can_offline_upload']);
$offlineZipAvailable = !empty($state['offline_zip_available']);
$canManageStage = !empty($state['can_manage_stage']);
$canApply = !empty($state['can_apply']);
$operatorReady = !empty($state['operator_ready']);
$installMode = (string) ($state['install_mode'] ?? 'web');
$installModeLabel = $installMode === 'process'
    ? 'Ускоренный'
    : 'Совместимый с хостингом';
$updateAccessReady = !empty($state['update_access_ready']);
$updateAccessAutomatic = !empty($state['update_access_automatic']);
$updateAccessMode = (string) ($state['update_access_mode'] ?? 'auto');
$updateAccessLabel = $updateAccessReady
    ? 'Готов'
    : ($updateAccessAutomatic ? 'Настроится автоматически' : ($updateAccessMode === 'offline' ? 'Отключён' : 'Не готов'));
$operatorIssues = isset($state['operator_issues']) && is_array($state['operator_issues']) ? $state['operator_issues'] : [];
$checkedUpdateAvailable = $result !== null
    && ($result['kind'] ?? '') === 'check'
    && ($result['status'] ?? '') === 'update_available'
    && !empty($result['update_available']);
$installableResult = $result !== null && (
    $checkedUpdateAvailable
    || (($result['kind'] ?? '') === 'stage' && ($result['status'] ?? '') === 'staged')
);
$formatBytes = static function (mixed $bytes): string {
    $value = max(0, (int) $bytes);
    if ($value >= 1073741824) {
        return round($value / 1073741824, 2) . ' ГБ';
    }
    if ($value >= 1048576) {
        return round($value / 1048576, 2) . ' МБ';
    }
    if ($value >= 1024) {
        return round($value / 1024, 2) . ' КБ';
    }
    return $value . ' Б';
};
$statusLabels = [
    'update_available' => 'Доступно обновление',
    'up_to_date' => 'Актуальная версия',
    'ahead_of_feed' => 'Установка новее feed',
    'update_incompatible' => 'Обновление несовместимо',
    'staged' => 'Пакет подготовлен',
    'committed' => 'Обновление установлено',
];

ob_start();
?>
<section class="admin-page">
    <header class="admin-page__hero">
        <div>
            <span class="admin-page__eyebrow">Обновления</span>
            <h1>Обновления Workspace</h1>
            <p>Проверка подписанного канала и безопасная подготовка обновления. Доступ к серверу обновлений настраивается автоматически по действующей лицензии.</p>
        </div>
    </header>

    <?php if ($flash !== null): ?>
        <?php $flashType = in_array(($flash['type'] ?? ''), ['success', 'error'], true) ? (string) $flash['type'] : 'error'; ?>
        <div class="admin-page__flash admin-page__flash--<?= $view->e($flashType) ?>" role="status">
            <?= $view->e($flash['message'] ?? '') ?>
        </div>
    <?php endif; ?>

    <section class="admin-panel-card" aria-labelledby="updates-local-state-title">
        <div class="admin-panel-card__header">
            <div>
                <span class="admin-panel-card__kicker">Локальное состояние</span>
                <h2 id="updates-local-state-title">Установка и канал</h2>
                <p>Основные параметры определяются автоматически. Сеть используется только после запуска проверки обновлений.</p>
            </div>
            <?php if ($canCheck): ?>
                <a class="admin-action admin-action--primary" href="<?= $view->e($view->route('admin_updates_check')) ?>">
                    <i class="fa fa-refresh" aria-hidden="true"></i> Проверить обновления
                </a>
            <?php else: ?>
                <button class="admin-action admin-action--primary" type="button" disabled>Проверка недоступна</button>
            <?php endif; ?>
        </div>

        <div class="admin-status-grid">
            <div class="admin-status-card"><label>Установленная версия</label><strong><?= $view->e($state['installed_version'] ?? '—') ?> (<?= $view->e($state['installed_version_code'] ?? '—') ?>)</strong></div>
            <div class="admin-status-card"><label>Канал</label><strong><?= $view->e($state['channel'] ?? '—') ?></strong></div>
            <div class="admin-status-card"><label>Канал обновлений</label><strong><?= $view->e(($state['feed_label'] ?? '') !== '' ? $state['feed_label'] : 'Не настроен') ?></strong></div>
            <div class="admin-status-card"><label>Доступ к обновлениям</label><strong><?= $view->e($updateAccessLabel) ?></strong></div>
            <div class="admin-status-card"><label>Проверка подписи</label><strong><?= !empty($state['trust_configured']) ? 'Настроена' : 'Не настроена' ?></strong></div>
            <div class="admin-status-card"><label>HTTPS</label><strong><?= !empty($state['openssl_available']) ? 'Доступен' : 'Недоступен' ?></strong></div>
            <div class="admin-status-card"><label>Подготовка пакета</label><strong><?= !empty($state['stage_configured']) ? 'Готова' : 'Не настроена' ?></strong></div>
            <div class="admin-status-card"><label>Установка</label><strong><?= $operatorReady ? 'Готова' : 'Требует настройки' ?></strong></div>
            <div class="admin-status-card"><label>Режим установки</label><strong><?= $view->e($installModeLabel) ?></strong></div>
        </div>

        <?php if ($trustedKeys !== []): ?>
            <p class="admin-update-keys"><strong>Доверенные ключи обновлений:</strong> <?= $view->e(implode(', ', array_map('strval', $trustedKeys))) ?></p>
        <?php endif; ?>

        <?php if ($issues !== []): ?>
            <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                <strong>Обновлятор пока не готов:</strong>
                <ul>
                    <?php foreach ($issues as $issue): ?>
                        <li><?= $view->e((string) $issue) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($canManageStage): ?>
        <section class="admin-panel-card" aria-labelledby="updates-offline-title">
            <div class="admin-panel-card__header">
                <div>
                    <span class="admin-panel-card__kicker">Резервный способ</span>
                    <h2 id="updates-offline-title">Установить обновление из архива</h2>
                    <p>Если сервер обновлений недоступен, загрузите единый подписанный offline-пакет. Он проходит ту же проверку production-подписи, версии, SHA-256 и ZIP, что и обычное обновление.</p>
                </div>
            </div>

            <?php if ($canOfflineUpload): ?>
                <form action="<?= $view->e($view->route('admin_updates_offline_upload')) ?>" method="post" enctype="multipart/form-data" class="custom-fields-form">
                    <?= $view->csrfInput() ?>
                    <div class="custom-field__control">
                        <label for="offline_update_bundle">Offline-пакет (.zip)</label>
                        <input id="offline_update_bundle" name="offline_update_bundle" type="file" accept=".zip,application/zip" required>
                        <small>Архив должен содержать ровно <code>manifest.json</code>, <code>manifest.sig</code> и подписанный ZIP релиза. Произвольный архив приложения не устанавливается.</small>
                    </div>
                    <div class="custom-fields-form__footer">
                        <small>После проверки пакет будет только подготовлен. Установка начнётся отдельной кнопкой «Установить обновление» с резервной копией и rollback.</small>
                        <button class="admin-action admin-action--secondary" type="submit"><i class="fa fa-upload" aria-hidden="true"></i> Загрузить и проверить</button>
                    </div>
                </form>
            <?php elseif (!$offlineZipAvailable): ?>
                <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                    Ручной offline-пакет недоступен: на сервере отсутствует PHP extension <code>zip</code>.
                </div>
            <?php else: ?>
                <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                    Ручной пакет станет доступен после настройки доверенного ключа обновлений и внешнего staging.
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($result !== null): ?>
        <?php $resultStatus = (string) ($result['status'] ?? 'unknown'); ?>
        <section class="admin-panel-card" aria-labelledby="updates-result-title">
            <div class="admin-panel-card__header">
                <div>
                    <span class="admin-panel-card__kicker"><?= ($result['kind'] ?? '') === 'apply'
                        ? 'Установка завершена'
                        : (($result['kind'] ?? '') === 'stage'
                            ? (($result['source'] ?? '') === 'offline_bundle' ? 'Проверенный offline-пакет' : 'Проверенный пакет')
                            : 'Результат проверки канала') ?></span>
                    <h2 id="updates-result-title"><?= $view->e($statusLabels[$resultStatus] ?? $resultStatus) ?></h2>
                    <p>Результат подтверждён подписью манифеста. Сам канал используется только для доставки указателей.</p>
                </div>
            </div>

            <div class="admin-status-grid">
                <div class="admin-status-card"><label>Целевая версия</label><strong><?= $view->e($result['target_version'] ?? '—') ?> (<?= $view->e($result['target_version_code'] ?? '—') ?>)</strong></div>
                <div class="admin-status-card"><label>Канал</label><strong><?= $view->e($result['channel'] ?? '—') ?></strong></div>
                <div class="admin-status-card"><label>Ключ подписи</label><strong><?= $view->e($result['key_id'] ?? '—') ?></strong></div>
                <div class="admin-status-card"><label>Исходный commit</label><strong><code><?= $view->e($result['source_commit'] ?? '—') ?></code></strong></div>
                <?php if (($result['kind'] ?? '') === 'check'): ?>
                    <div class="admin-status-card"><label>Пакет</label><strong><?= $view->e($result['package_filename'] ?? '—') ?></strong></div>
                    <div class="admin-status-card"><label>Размер</label><strong><?= $view->e($formatBytes($result['package_size'] ?? 0)) ?></strong></div>
                    <div class="admin-status-card"><label>Требуемый PHP</label><strong><?= $view->e($result['requires_php'] ?? '—') ?>+</strong></div>
                    <div class="admin-status-card"><label>Минимальная исходная версия</label><strong><?= $view->e($result['min_source_version_code'] ?? '—') ?></strong></div>
                <?php elseif (($result['kind'] ?? '') === 'stage'): ?>
                    <div class="admin-status-card"><label>Записей в ZIP</label><strong><?= $view->e($result['archive_entries'] ?? 0) ?></strong></div>
                    <div class="admin-status-card"><label>Файлов в ZIP</label><strong><?= $view->e($result['archive_files'] ?? 0) ?></strong></div>
                <?php else: ?>
                    <div class="admin-status-card"><label>Установленная версия</label><strong><?= $view->e($result['installed_version'] ?? ($result['target_version'] ?? '—')) ?></strong></div>
                    <div class="admin-status-card"><label>Состояние</label><strong>Установка завершена</strong></div>
                <?php endif; ?>
            </div>

            <?php if (($result['package_sha256'] ?? '') !== ''): ?>
                <p class="admin-update-detail"><strong>SHA-256</strong><code><?= $view->e($result['package_sha256']) ?></code></p>
            <?php endif; ?>

            <?php if (($result['notes'] ?? null) !== null && trim((string) $result['notes']) !== ''): ?>
                <div class="admin-update-detail"><strong>Release notes</strong><div><?= nl2br($view->e((string) $result['notes'])) ?></div></div>
            <?php endif; ?>

            <?php if (($result['compatibility_message'] ?? null) !== null && trim((string) $result['compatibility_message']) !== ''): ?>
                <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                    <?= $view->e((string) $result['compatibility_message']) ?>
                </div>
            <?php endif; ?>

            <?php if (($result['kind'] ?? '') === 'stage'): ?>
                <div class="admin-page__flash admin-page__flash--success admin-update-alert" role="status">
                    Пакет прошёл проверку подписи, размера, SHA-256 и структуры ZIP и сохранён во внешнем неизменяемом staging. Рабочие файлы не менялись.
                </div>
            <?php endif; ?>

            <?php if ($installableResult && $canApply): ?>
                <div class="admin-update-progress" data-update-progress hidden role="status" aria-live="polite">
                    <strong data-update-progress-title>Установка выполняется</strong>
                    <p data-update-progress-message>Обновлятор последовательно проверит пакет, создаст резервную точку, заменит файлы, выполнит миграции и проверит результат. При ошибке восстановление запускается автоматически.</p>
                    <progress data-update-progress-bar max="100" value="0"></progress>
                    <ol>
                        <li>Повторная проверка подписи и SHA-256</li>
                        <li>Проверенная резервная копия кода и базы</li>
                        <li>Пофайловое обновление рабочей версии</li>
                        <li>Миграции базы данных</li>
                        <li>Проверка версии и работоспособности</li>
                    </ol>
                    <small>Страница обновится после подтверждённого результата. Повторно запускать установку не нужно.</small>
                    <p data-update-review hidden>
                        <a class="admin-action admin-action--secondary" href="<?= $view->e($view->route('admin_updates')) ?>">
                            Проверить состояние установки
                        </a>
                    </p>
                </div>
                <?php if ($installMode === 'web'): ?>
                    <form
                        action="<?= $view->e($view->route('admin_updates_apply')) ?>"
                        method="post"
                        class="custom-fields-form"
                        data-update-install-form
                        data-update-web-mode="true"
                        data-update-start-url="<?= $view->e($view->route('admin_updates_web_start')) ?>"
                        data-update-step-url="<?= $view->e($view->route('admin_updates_web_step')) ?>"
                        data-update-web-confirm="Установить подтверждённое обновление? Система сама выполнит все шаги и автоматически восстановит предыдущую версию при ошибке."
                    >
                <?php else: ?>
                    <form action="<?= $view->e($view->route('admin_updates_apply')) ?>" method="post" class="custom-fields-form" data-update-install-form data-confirm-message="Установить подтверждённое обновление? Система временно включит режим обслуживания, создаст проверенную резервную копию и выполнит миграции." data-confirm-title="Установка обновления" data-confirm-danger="true" data-confirm-text="Установить">
                <?php endif; ?>
                    <?= $view->csrfInput() ?>
                    <div class="custom-fields-form__footer">
                        <small>
                            <?php if ($installMode === 'web'): ?>
                                Используется совместимый режим без запуска дочерних процессов и PHP CLI. Дополнительные действия не требуются.
                            <?php else: ?>
                                Перед изменением рабочих файлов обновлятор повторно сверит версию и SHA-256 с тем релизом, который показан выше.
                            <?php endif; ?>
                        </small>
                        <button class="admin-action admin-action--primary" type="submit"><i class="fa fa-arrow-circle-up" aria-hidden="true"></i> Установить обновление</button>
                    </div>
                </form>
            <?php elseif ($installableResult && $canManageStage): ?>
                <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                    Установка из интерфейса пока недоступна: устраните ошибки локальной готовности, указанные выше.
                </div>
            <?php endif; ?>

            <?php if ($checkedUpdateAvailable && $canStage): ?>
                <form action="<?= $view->e($view->route('admin_updates_stage')) ?>" method="post" class="custom-fields-form" data-confirm-message="Скачать подписанный пакет и поместить его во внешний staging без установки?" data-confirm-title="Подготовка обновления" data-confirm-danger="false" data-confirm-text="Подготовить">
                    <?= $view->csrfInput() ?>
                    <div class="custom-fields-form__footer">
                        <small>Необязательный диагностический шаг: рабочая версия приложения не меняется.</small>
                        <button class="admin-action admin-action--secondary" type="submit"><i class="fa fa-download" aria-hidden="true"></i> Только подготовить пакет</button>
                    </div>
                </form>
            <?php elseif ($checkedUpdateAvailable && !$canManageStage): ?>
                <p class="admin-update-detail">Установка и общий staging доступны только суперадминистратору.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($canManageStage): ?>
        <section class="admin-panel-card admin-update-operator" aria-labelledby="updates-recovery-title">
            <div class="admin-panel-card__header">
                <div>
                    <span class="admin-panel-card__kicker">Самовосстановление</span>
                    <h2 id="updates-recovery-title">Ручные команды не требуются</h2>
                    <p>Неудачное или оборванное обновление восстанавливается тем же транзакционным контуром автоматически.</p>
                </div>
            </div>

            <div class="admin-update-operator__body">
                <?php if (!$operatorReady): ?>
                    <div class="admin-page__flash admin-page__flash--error admin-update-alert" role="status">
                        <strong>Установка пока не готова:</strong>
                        <ul>
                            <?php foreach ($operatorIssues as $issue): ?>
                                <li><?= $view->e((string) $issue) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <p class="admin-update-recovery">
                    При ошибке после изменения рабочих файлов система сама возвращает проверенную предыдущую версию.
                    Если процесс обновления аварийно завершился, следующий запрос автоматически продолжит recovery по журналу.
                    Состояние обслуживания и резервные файлы вручную удалять не нужно.
                </p>
            </div>
        </section>
    <?php endif; ?>

    <section class="admin-panel-card" aria-labelledby="support-diagnostics-title">
        <div class="admin-panel-card__header">
            <div>
                <span class="admin-panel-card__kicker">Диагностика поддержки</span>
                <h2 id="support-diagnostics-title">Одноразовый сервисный пакет</h2>
                <p>Создаёт обезличенный ZIP-снимок состояния, профиля хостинга, сервисных событий и updater-журналов. Пользовательские данные, .env, пароли, лицензия и ключи в архив не включаются.</p>
            </div>
        </div>

        <?php if ($supportGrant !== null): ?>
            <div class="admin-page__flash admin-page__flash--success admin-update-alert" role="status">
                <strong>Одноразовая ссылка готова.</strong>
                <p>Действует до <?= $view->e(date('Y-m-d H:i:s', (int) ($supportGrant['expires_at'] ?? 0))) ?> и перестанет работать после первого скачивания.</p>
                <p><code><?= $view->e((string) ($supportGrant['url'] ?? '')) ?></code></p>
                <small>Передавайте эту ссылку только специалисту поддержки, которому вы разрешаете получить диагностический снимок.</small>
            </div>
        <?php endif; ?>

        <form action="<?= $view->e($view->route('admin_support_diagnostics_create')) ?>" method="post" class="custom-fields-form">
            <?= $view->csrfInput() ?>
            <div class="custom-fields-form__footer">
                <small>ZIP фиксируется в момент создания. Удалённая сторона получает только этот снимок и не получает постоянный доступ к журналам или новым событиям.</small>
                <button class="admin-action admin-action--secondary" type="submit">
                    <i class="fa fa-life-ring" aria-hidden="true"></i> Создать ZIP для поддержки
                </button>
            </div>
        </form>

        <form action="<?= $view->e($view->route('admin_support_diagnostics_send')) ?>" method="post" class="custom-fields-form" data-confirm-message="Отправить обезличенный диагностический ZIP разработчику через активированный сервер обновлений?" data-confirm-title="Отправить диагностику" data-confirm-danger="false" data-confirm-text="Отправить">
            <?= $view->csrfInput() ?>
            <div class="custom-fields-form__footer">
                <small>Пакет отправляется только на уже активированный Notes control plane. В него не входят пользовательские документы, .env, пароли, лицензия или приватные ключи.</small>
                <button class="admin-action admin-action--primary" type="submit">
                    <i class="fa fa-paper-plane" aria-hidden="true"></i> Отправить диагностику разработчику
                </button>
            </div>
        </form>
    </section>

    <section class="admin-panel-card admin-update-safety">
        <div class="admin-panel-card__header">
            <div>
                <span class="admin-panel-card__kicker">Границы безопасности</span>
                <h2>Как выполняется установка</h2>
                <p>Админ-панель использует один транзакционный updater с жёсткой привязкой к подтверждённому релизу. На ограниченном хостинге он автоматически выполняется пошагово через PHP без shell и дочерних процессов.</p>
            </div>
        </div>
        <ul class="admin-safety-list">
            <li>перед установкой повторно проверяются подписанный manifest, версия и SHA-256 пакета;</li>
            <li>режим обслуживания включается только после успешной проверки и подготовки пакета;</li>
            <li>до изменения рабочих файлов создаются и проверяются rollback backup и журнал транзакции;</li>
            <li>переключение кода и миграции выполняет один транзакционный контур независимо от режима хостинга;</li>
            <li><code>proc_open</code> и PHP CLI используются только как необязательное ускорение и не требуются для установки из админ-панели;</li>
            <li>при ошибке выполняется автоматический rollback, а после аварийного обрыва recovery автоматически продолжается по журналу.</li>
        </ul>
    </section>
</section>
<?php
$content = (string) ob_get_clean();
echo $view->layout('core/base', [
    'title' => 'Обновления Workspace',
    'sitename' => $siteName,
    'version' => $workspaceVersion,
    'base_url' => $baseUrl,
    'base_path' => $base_path ?? '',
    'user' => $currentUser,
    'workspaceAccess' => $access,
    'socket_ticket' => $socket_ticket ?? '',
    'socket_url' => $socket_url ?? '',
    'module_styles' => [
        $view->moduleAsset('admin', 'style.css'),
    ],
    'module_scripts' => [
        $view->moduleAsset('admin', 'admin-settings-nav.js'),
        $view->moduleAsset('admin', 'admin-updates.js'),
    ],
], $content);
