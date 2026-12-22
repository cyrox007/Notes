<?php

declare(strict_types=1);

// Проверяем весь исторический цикл, в том числе разрешения и инструктажи.
require __DIR__ . '/work_permits_safety_authorizations_mysql_12.php';

use Core\DatabaseManager;
use Modules\WorkPermits\Services\WorkPermitDraftEditService;
use Modules\WorkPermits\Services\WorkPermitDraftService;
use Modules\WorkPermits\Services\WorkPermitIssuanceService;

DatabaseManager::resetInstance();
$db = DatabaseManager::getInstance();
$drafts = new WorkPermitDraftService($db);
$editing = new WorkPermitDraftEditService($db);
$issuing = new WorkPermitIssuanceService($db);

// Старый наряд хранит именно неизвестное значение изоляции, а не выдуманное действие.
$legacy = $drafts->detail($doc, $userA);
wpAssert(($legacy['lifecycle']['periods'][0]['workplace'] ?? null) === null,
    'У исторического допуска не должно появляться вымышленное рабочее место');
wpAssert(($legacy['lifecycle']['measures'][0]['isolated_parts'] ?? null) === null,
    'Миграция не должна заполнять исторические сведения без оснований');
checkPdfWithPoppler($renderer->renderForm($legacy), [
    'ЛИЦЕВАЯ СТОРОНА', 'ОБОРОТНАЯ СТОРОНА',
    'Не указано в исходной записи', 'Целевые инструктажи',
    'Разрешено', 'Смирнов', 'КРУН-10', 'radio',
    'Передал', 'Получил', 'Провёл', 'Допускающий',
    'Производитель', 'При выдаче',
], 2);


// Проверяем самостоятельные пустые графы: учётные подтверждения не заполняют их.
$sample = tempnam(sys_get_temp_dir(), 'naryad-signatures-');
if (!is_string($sample)) throw new RuntimeException('Не удалось подготовить тест подписей');
try {
    file_put_contents($sample, $renderer->renderForm($legacy));
    $extracted = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($sample)
        . ' - 2>&1', $extracted, $status);
    wpAssert($status === 0, 'Печатные графы должны читаться в PDF');
    $plain = implode("\n", $extracted);
    wpAssert(substr_count($plain, '__________') >= 12,
        'Участники разрешений, инструктажей и допусков имеют отдельные пустые графы');
    $sides = explode('ОБОРОТНАЯ СТОРОНА', $plain, 2);
    $front = preg_replace('/\s+/u', ' ', $sides[0]) ?? '';
    $back = preg_replace('/\s+/u', ' ', $sides[1] ?? '') ?? '';
    $issuerStart = strpos($front, 'Целевой инструктаж при выдаче');
    $permissionsStart = strpos($front, 'Разрешения на подготовку рабочего места и допуск');
    wpAssert($issuerStart !== false && $permissionsStart !== false && $issuerStart < $permissionsStart,
        'Инструктаж выдающего печатается на лицевой стороне перед разрешениями');
    foreach ([
        'Целевой инструктаж при выдаче' => 'Этап / тема',
        'Разрешения на подготовку рабочего места и допуск' => 'Место / связь',
    ] as $title => $column) {
        $titlePage = '';
        foreach (explode("\f", $sides[0]) as $page) {
            if (str_contains($page, $title)) {
                $titlePage = $page;
                break;
            }
        }
        wpAssert(str_contains($titlePage, $column),
            'Заголовок не отрывается от таблицы на границе листа: ' . $title);
    }
    // -layout подтверждает стороны и положение заголовков. Для содержимого строки нужен
    // порядок рисования: при переносе ФИО -layout вставляет текст из соседних колонок.
    $rawLines = [];
    exec('pdftotext -raw -enc UTF-8 ' . escapeshellarg($sample)
        . ' - 2>&1', $rawLines, $rawStatus);
    wpAssert($rawStatus === 0, 'Содержимое лицевой графы доступно в порядке рисования PDF');
    $rawText = preg_replace('/\s+/u', ' ', implode("\n", $rawLines)) ?? '';
    $issueText = explode('Разрешения на подготовку рабочего места и допуск',
        explode('Целевой инструктаж при выдаче', $rawText, 2)[1] ?? '', 2)[0];
    $issuerEntry = $legacy['lifecycle']['target_briefings'][0];
    $zone = $legacy['lifecycle']['issuance']['time_zone'];
    $briefedAt = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint($issuerEntry['briefed_at'], $zone);
    $recipientGroup = trim((string) $issuerEntry['recipient_group']);
    $expectedIssuerRow = $briefedAt . ' При выдаче ' . $issuerEntry['topic'] . ' '
        . $issuerEntry['instructor_name'] . ' __________ ' . $issuerEntry['recipient_name']
        . ($recipientGroup !== '' ? ' (гр. ' . $recipientGroup . ')' : '') . ' __________';
    wpAssert($issuerEntry['stage'] === 'issuer' && str_contains($issueText, $expectedIssuerRow)
        && substr_count($issueText, '__________') === 2,
        'В лицевой графе только сохранённый инструктаж с двумя отдельными бумажными подписями');
    $rawBack = explode('ОБОРОТНАЯ СТОРОНА', $rawText, 2)[1] ?? '';
    $primaryFact = $legacy['lifecycle']['first_admission'] ?? [];
    $primaryBlock = explode('Ежедневные допуски и окончание работ',
        explode('Целевой инструктаж при первичном допуске', $rawBack, 2)[1] ?? '', 2)[0];
    $primaryRow = ($primaryFact['briefed_by_name'] ?? '') . ' __________ '
        . ($primaryFact['briefing_recipient_name'] ?? '') . ' __________';
    wpAssert(!empty($primaryFact['briefing_confirmed'])
        && str_contains($primaryBlock, $primaryRow)
        && substr_count($primaryBlock, '__________') === 6
        && preg_match('/Ответственный руководитель работ\s+__________\s+__________/u', $primaryBlock) === 1
        && preg_match('/Члены бригады\s+__________\s+__________/u', $primaryBlock) === 1
        && !str_contains($primaryBlock, 'UTC')
        && !str_contains($primaryBlock, 'Границы рабочего места'),
        'Сохранённые участники первичного инструктажа печатаются без подмены отдельной записью, датой допуска или подписью');
    $filledTeamBriefing = explode('Целевой инструктаж при первичном допуске',
        explode('Целевые инструктажи', $rawBack, 2)[1] ?? '', 2)[0];
    wpAssert(!str_contains($filledTeamBriefing, 'Руководитель работ __________')
        && !str_contains($filledTeamBriefing, 'Производитель или наблюдающий __________')
        && substr_count($filledTeamBriefing, '__________') === 6,
        'Сохранённые отдельные записи инструктажа не дополняются пустыми дубликатами');
    wpAssert(!str_contains($rawBack, $briefedAt)
        && !str_contains($back, 'При выдаче')
        && !str_contains($front, 'Ответственным')
        && str_contains($back, 'Ответственным') && str_contains($back, 'руководителем')
        && str_contains($back, 'Производителем') && str_contains($back, 'Допускающим'),
        'Инструктаж не дублируется, остальные этапы остаются на обороте');
} finally {
    @unlink($sample);
}

// Историческая строка с именами, но без подтверждения, не становится фактом;
 // длинные подтверждённые имена сохраняются при переносе в своей графе.
$primaryProbe = $legacy;
$primaryProbe['lifecycle']['first_admission']['briefed_by_name'] = 'Контрольный Проводивший ' . str_repeat('Длинная фамилия ', 6) . 'КОНЕЦПРОВЁЛ';
$primaryProbe['lifecycle']['first_admission']['briefing_recipient_name'] = 'Контрольный Получатель ' . str_repeat('Длинное отчество ', 6) . 'КОНЕЦПОЛУЧИЛ';
$primaryProbeFile = tempnam(sys_get_temp_dir(), 'naryad-primary-long-');
if ($primaryProbeFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    foreach ([true, false] as $confirmed) {
        $primaryProbe['lifecycle']['first_admission']['briefing_confirmed'] = $confirmed;
        file_put_contents($primaryProbeFile, $renderer->renderForm($primaryProbe));
        $probeLines = [];
        exec('pdftotext -raw -enc UTF-8 ' . escapeshellarg($primaryProbeFile) . ' - 2>&1', $probeLines, $probeStatus);
        $probeText = preg_replace('/\s+/u', ' ', implode("\n", $probeLines)) ?? '';
        $probeBlock = explode('Ежедневные допуски и окончание работ',
            explode('Целевой инструктаж при первичном допуске', $probeText, 2)[1] ?? '', 2)[0];
        wpAssert($probeStatus === 0 && $probeBlock !== ''
            && str_contains($probeBlock, 'Ответственный руководитель работ')
            && str_contains($probeBlock, 'Члены бригады')
            && substr_count($probeBlock, '__________') === ($confirmed ? 6 : 8),
            'Длинная строка и отсутствие подтверждения не уничтожают бумажные графы');
        foreach (['КОНЕЦПРОВЁЛ', 'КОНЕЦПОЛУЧИЛ'] as $nameEnd) {
            wpAssert(substr_count($probeBlock, $nameEnd) === ($confirmed ? 1 : 0),
                'Печатается только полный подтверждённый снимок имени, а неподтверждённое имя не подставляется');
        }
    }
} finally {
    @unlink($primaryProbeFile);
}

$new = $drafts->create($userA, [
    'kind' => 'permit', 'organization_id' => $org1['id'],
    'department_id' => $dept['id'], 'facility_id' => $facility['id'],
    'work_description' => 'Проверка выключателя и ограждения',
    'command_id' => sprintf('%032x', 41001),
]);
$editing->save($new['id'], $userA, [
    'version' => 1, 'command_id' => sprintf('%032x', 41002),
    'organization_id' => $org1['id'], 'department_id' => $dept['id'],
    'facility_id' => $facility['id'],
    'work_description' => 'Проверка выключателя и ограждения',
    'roles' => [
        'issuer' => $person['id'],
        'responsible_manager' => $person['id'],
        'producer' => $safetyProducer['id'],
        'admitter' => $person['id'],
    ],
    'member_ids' => [$person['id'], $safetyProducer['id']],
]);
$issue = [
    'version' => 2, 'command_id' => sprintf('%032x', 41003),
    'planned_start' => '2026-12-15 08:00:00',
    'planned_finish' => '2026-12-16 18:00:00',
    'special_instructions' => 'Подтвердить положение аппаратов перед началом.',
    'work_conditions' => 'Рабочее место подготовить до допуска бригады.',
    'measures' => [
        [
            'equipment' => 'КРУН-10 кВ, ячейка №4',
            'isolation' => 'Отключить выключатель, установить заземление.',
            'isolated_parts' => 'Оградить соседнюю ячейку и кабельный отсек.',
            'remaining_live' => 'Соседние ячейки остаются под напряжением.',
        ],
        [
            'equipment' => 'ОПУ, панель РЗА',
            'isolation' => 'Не требуется',
            'isolated_parts' => 'Не требуется',
            'remaining_live' => 'Не выполняются переключения в первичных цепях.',
        ],
    ],
];
wpAssert($issuing->issue($new['id'], $userB, $issue)['version'] === 3,
    'Сервер записывает выдачу с третьей графой мероприятий');
wpAssert($issuing->issue($new['id'], $userB, $issue)['replayed'] === true,
    'Повтор команды со всеми графами не создаёт второй наряд');
try {
    $issuing->issue($new['id'], $userB, [
        ...$issue,
        'measures' => [
            [...$issue['measures'][0], 'isolated_parts' => 'Совсем иное ограждение'],
            $issue['measures'][1],
        ],
    ]);
    throw new RuntimeException('Изменение изоляции той же команды должно быть запрещено');
} catch (DomainException $error) {
    wpAssert($error->getCode() === 409,
        'Различное содержимое третьей графы должно менять отпечаток команды');
}
$read = $drafts->detail($new['id'], $userA);
wpAssert(($read['lifecycle']['measures'][0]['isolated_parts'] ?? null)
    === 'Оградить соседнюю ячейку и кабельный отсек.',
    'Отдельная графа изоляции прочитана из базы без подмены оставшимся напряжением');
wpAssert(($read['lifecycle']['measures'][1]['isolated_parts'] ?? null) === 'Не требуется',
    'Случай без изоляции фиксируется явной записью');
wpAssert(($read['lifecycle']['measures'][0]['remaining_live'] ?? null)
    === 'Соседние ячейки остаются под напряжением.',
    'Ранее существовавшая графа осталась самостоятельной');

$printed = $renderer->renderForm($read);
$blankBriefingFile = tempnam(sys_get_temp_dir(), 'naryad-blank-briefing-');
if ($blankBriefingFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($blankBriefingFile, $printed);
    $blankLines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($blankBriefingFile) . ' - 2>&1', $blankLines, $status);
    wpAssert($status === 0, 'Лицевая графа без учётного инструктажа извлекается из PDF');
    $blankText = preg_replace('/\s+/u', ' ', implode("\n", $blankLines)) ?? '';
    $initialFinish = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint(
        $issue['planned_finish'], $read['lifecycle']['issuance']['time_zone']
    );
    wpAssert(str_contains($blankText, 'Закончить работу ' . $initialFinish),
        'Без продления лицевая графа содержит срок выданного наряда');
    $front = explode('ОБОРОТНАЯ СТОРОНА', $blankText, 2)[0];
    $emptyExtension = explode('Целевой инструктаж при выдаче',
        explode('Наряд продлён по', $front, 2)[1] ?? '', 2)[0];
    wpAssert(($read['lifecycle']['extensions'] ?? []) === []
        && str_contains($emptyExtension, 'Дата и время подписания')
        && str_contains($emptyExtension, 'Фамилия и инициалы') && str_contains($emptyExtension, 'Подпись на бумаге')
        && preg_match_all('/Дата _{10,}/u', $emptyExtension) === 2
        && preg_match_all('/Время _{10,}/u', $emptyExtension) === 2
        && preg_match_all('/_{10,}/u', $emptyExtension) === 6
        && !str_contains($emptyExtension, 'UTC') && !str_contains($emptyExtension, 'Не заполнено')
        && !str_contains($blankText, 'Продление не зарегистрировано.'),
        'На лицевой стороне остаются ручные графы нового срока, времени подписания, имени и подписи');
    $emptySection = explode('Разрешения на подготовку рабочего места и допуск',
        explode('Целевой инструктаж при выдаче', $blankText, 2)[1] ?? '', 2)[0];
    wpAssert(($read['lifecycle']['target_briefings'] ?? []) === []
        && substr_count($emptySection, '__________') === 4
        && !str_contains($emptySection, 'Не заполнено') && !str_contains($emptySection, 'Нет записей'),
        'Без факта сохранены бумажные места для двух ФИО и двух подписей, дата не придумана');
    $emptyPermissions = explode('ОБОРОТНАЯ СТОРОНА',
        explode('Разрешения на подготовку рабочего места и допуск', $blankText, 2)[1] ?? '', 2)[0];
    wpAssert(($read['lifecycle']['preparation_permissions'] ?? []) === []
        && str_contains($emptyPermissions, 'Передал') && str_contains($emptyPermissions, 'Получил')
        && substr_count($emptyPermissions, '__________') === 2
        && !str_contains($emptyPermissions, 'Нет записей')
        && !str_contains($emptyPermissions, 'Место не указано')
        && !str_contains($emptyPermissions, 'Способ связи:'),
        'Без электронной записи лицевой бланк сохраняет пустые графы сведений и две бумажные подписи');
    $teamBack = explode('ОБОРОТНАЯ СТОРОНА', $blankText, 2)[1] ?? '';
    $emptyTeamBriefing = explode('Целевой инструктаж при первичном допуске',
        explode('Целевые инструктажи', $teamBack, 2)[1] ?? '', 2)[0];
    wpAssert(str_contains($emptyTeamBriefing, 'Руководитель работ')
        && str_contains($emptyTeamBriefing, 'Производитель или')
        && str_contains($emptyTeamBriefing, 'наблюдающий')
        && substr_count($emptyTeamBriefing, '__________') === 8
        && !str_contains($emptyTeamBriefing, 'Нет записей') && !str_contains($emptyTeamBriefing, 'UTC'),
        'Для инструктажей бригады без электронной записи остаются отдельные строки для ФИО и подписей');
    // Как и у заполненного бланка, проверяем строки в порядке рисования:
    // -layout вставляет подпись соседней колонки внутрь перенесённого названия роли.
    $blankRawLines = [];
    exec('pdftotext -raw -enc UTF-8 ' . escapeshellarg($blankBriefingFile) . ' - 2>&1', $blankRawLines, $blankRawStatus);
    wpAssert($blankRawStatus === 0, 'Пустые графы инструктажа извлекаются в порядке рисования PDF');
    $blankRawText = preg_replace('/\s+/u', ' ', implode("\n", $blankRawLines)) ?? '';
    $emptyFirstBriefing = explode('Ежедневные допуски и окончание работ',
        explode('Целевой инструктаж при первичном допуске', $blankRawText, 2)[1] ?? '', 2)[0];
    wpAssert(empty($read['lifecycle']['first_admission'])
        && str_contains($emptyFirstBriefing, 'Кто провёл') && str_contains($emptyFirstBriefing, 'Кто получил')
        && substr_count($emptyFirstBriefing, '__________') === 8
        && preg_match('/Ответственный руководитель работ\s+__________\s+__________/u', $emptyFirstBriefing) === 1
        && preg_match('/Члены бригады\s+__________\s+__________/u', $emptyFirstBriefing) === 1
        && !str_contains($emptyFirstBriefing, 'Нет записей') && !str_contains($emptyFirstBriefing, 'UTC'),
        'Без электронной записи сохраняются отдельные рукописные графы участников и подписей');
    $emptyAdmissions = explode('Изменения состава бригады',
        explode('Ежедневные допуски и окончание работ', $blankText, 2)[1] ?? '', 2)[0];
    wpAssert(($read['lifecycle']['periods'] ?? []) === []
        && str_contains($emptyAdmissions, 'Рабочее место')
        && str_contains($emptyAdmissions, 'Начало работ') && str_contains($emptyAdmissions, 'Окончание работ')
        && substr_count($emptyAdmissions, '__________') === 3
        && !str_contains($emptyAdmissions, 'Нет записей')
        && !str_contains($emptyAdmissions, 'Первичный допуск')
        && !str_contains($emptyAdmissions, 'UTC'),
        'До первого допуска доступны три бумажные подписи, даты и факты не подставляются');
    $emptyCrewChange = explode('Оформление полного окончания',
        explode('Изменения состава бригады', $blankText, 2)[1] ?? '', 2)[0];
    wpAssert(($read['lifecycle']['crew_revisions'] ?? []) === []
        && str_contains($emptyCrewChange, 'Введены в состав')
        && str_contains($emptyCrewChange, 'Выведены из состава')
        && str_contains($emptyCrewChange, 'Дата и время')
        && substr_count($emptyCrewChange, '__________') === 2
        && !str_contains($emptyCrewChange, 'Нет записей')
        && !str_contains($emptyCrewChange, 'Нет снимка для сравнения')
        && !str_contains($emptyCrewChange, 'UTC'),
        'Без записей об изменении состава остаются бумажная строка и места для ФИО и подписи разрешившего');
} finally {
    @unlink($blankBriefingFile);
}
checkPdfWithPoppler($printed, [
    'ЛИЦЕВАЯ СТОРОНА',
    'Мероприятия по подготовке рабочих мест',
    // Poppler may interleave adjacent table columns when this cell wraps.
    'Оградить', 'соседнюю', 'кабельный', 'отсек',
    'изолировано',
    'ОБОРОТНАЯ СТОРОНА',
    'Подпись', 'Передал', 'Получил',
    'Подтвердить положение аппаратов',
    'Наряд продлён по',
], 2);
// Печатный бланк, а не только общий отчёт, сохраняет обе записи о напряжении.
$stateFile = tempnam(sys_get_temp_dir(), 'naryad-remaining-live-');
if ($stateFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    $missing = $read;
    unset($missing['lifecycle']['measures'][0]['remaining_live']);
    foreach ([$read, $missing] as $variant) {
        file_put_contents($stateFile, $renderer->renderForm($variant));
        $stateLines = [];
        exec('pdftotext -raw -enc UTF-8 ' . escapeshellarg($stateFile) . ' - 2>&1', $stateLines, $stateStatus);
        wpAssert($stateStatus === 0, 'Сведения из записи выдачи читаются в PDF');
        $normalized = preg_replace('/\s+/u', ' ', implode("\n", $stateLines)) ?? '';
        [$frontState, $backState] = array_pad(explode('ОБОРОТНАЯ СТОРОНА', $normalized, 2), 2, '');
        $heading = 'Оставшееся под напряжением по записи выдачи';
        $tableState = explode('Целевые инструктажи', explode($heading, $backState, 2)[1] ?? '', 2)[0];
        $first = $variant['lifecycle']['measures'][0]['remaining_live'] ?? 'Не указано в записи выдачи';
        wpAssert(str_contains($tableState, 'КРУН-10 кВ, ячейка №4 ' . $first)
            && str_contains($tableState, 'ОПУ, панель РЗА Не выполняются переключения в первичных цепях.')
            && !str_contains($frontState, $heading)
            && !str_contains($tableState, 'Оградить соседнюю ячейку')
            && !str_contains($tableState, 'Рабочее место подготовить'),
            'Оборот печатает только сохранённые сведения о напряжении для каждой ячейки, без догадок о допуске');
        $paperHeading = 'Подписи о подготовке рабочих мест при первичном допуске';
        $observedHeading = 'Под напряжением при первичном допуске (вписать от руки)';
        $observed = explode($paperHeading, explode($observedHeading, $tableState, 2)[1] ?? '', 2)[0];
        wpAssert(!str_contains($frontState, $observedHeading)
            && preg_match('/^\s*_{54}\s+_{54}\s*$/D', $observed) === 1,
            'Состояние при первичном допуске заполняется от руки, не копируется из записи выдачи');
        $paperState = explode($paperHeading, $tableState, 2)[1] ?? '';
        wpAssert(!str_contains($frontState, $paperHeading)
            && str_contains($paperState, 'Допускающий')
            && str_contains($paperState, 'Ответственный руководитель')
            && str_contains($paperState, 'производитель или наблюдающий')
            && substr_count($paperState, '______________________') === 2
            && !str_contains($paperState, 'Подтверждён') && !str_contains($paperState, 'UTC'),
            'Оборот содержит две пустые рукописные подписи подготовки, без автоматического подтверждения');
    }
} finally {
    @unlink($stateFile);
}
checkPdfWithPoppler($renderer->render($read), [
    'Подготовка рабочего места',
    'Соседние ячейки', 'под напряжением',
], 2);

// Раздельные графы начала и окончания используют факты, а не план выдачи.
$admissionForm = $read;
$admissionForm['lifecycle']['issuance']['time_zone'] = 'Europe/Amsterdam';
$admissionForm['lifecycle']['periods'] = [
    [
        'start_kind' => 'daily_admission',
        'workplace' => 'Участок № 17',
        'started_at' => '2026-10-25 00:30:00',
        'ended_at' => '2026-10-25 01:30:00',
        'admitter_name' => 'Тестов А.В.',
        'recipient_name' => 'Сменов И.К.',
    ],
    [
        'start_kind' => 'resume',
        'workplace' => 'Участок № 28',
        'started_at' => '2026-10-25 01:45:00',
        'ended_at' => null,
        'admitter_name' => 'Тестов А.В.',
        'recipient_name' => 'Сменов И.К.',
    ],
];
$originalAdmissionForm = $admissionForm;
$dailyPdf = $renderer->renderForm($admissionForm);
wpAssert($admissionForm === $originalAdmissionForm
    && $dailyPdf === $renderer->renderForm($admissionForm),
    'Печать не меняет снимок, повтор даёт тот же PDF');
wpAssert(str_contains($dailyPdf, '/MediaBox [0 0 595.28 841.89]'), 'Формат печати A4');
checkPdfWithPoppler($dailyPdf, [
    'Рабочее место', 'Начало работ', 'Окончание работ', 'Подпись при',
    'Участок № 17', 'Участок № 28', '25.10.2026 02:30',
    '(UTC+02:00)', '(UTC+01:00)', '25.10.2026 02:45', 'После перерыва',
], 2);
$admissionFile = tempnam(sys_get_temp_dir(), 'naryad-admissions-');
if ($admissionFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($admissionFile, $dailyPdf);
    $lines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($admissionFile) . ' - 2>&1', $lines, $status);
    wpAssert($status === 0, 'Не удалось прочитать графы допуска');
    $plain = implode("\n", $lines);
    wpAssert(preg_match('/\(UTC\+02:00\) +\(UTC\+01:00\)/u', $plain) === 1,
        'Одинаковое местное время начала и окончания находится в соседних колонках с разными смещениями');
    $startOfOpenRow = strpos($plain, 'Участок № 28');
    $endOfOpenRow = strpos($plain, 'Изменения состава бригады', $startOfOpenRow ?: 0);
    wpAssert($startOfOpenRow !== false && $endOfOpenRow !== false
        && substr_count(substr($plain, $startOfOpenRow, $endOfOpenRow - $startOfOpenRow), '25.10.2026') === 1,
        'Незаконченная строка не печатает плановое или вымышленное окончание');
} finally {
    @unlink($admissionFile);
}
$longAdmissions = $admissionForm;
$longAdmissions['lifecycle']['periods'] = array_fill(0, 30, [
    ...$admissionForm['lifecycle']['periods'][0],
    'workplace' => str_repeat('Длинное обозначение учебного рабочего места. ', 6) . 'Конец описания.',
]);
checkPdfWithPoppler($renderer->renderForm($longAdmissions), [
    'Начало работ', 'Окончание работ', 'Конец', 'описания.',
    'Оформление полного окончания и закрытия',
], 4);

// Длинный оборотный инструктаж оставляет место для заголовка допуска, но не для таблицы.
$boundaryForm = $admissionForm;
$boundaryForm['lifecycle']['measures'] = [];
$boundaryForm['lifecycle']['target_briefings'] = array_fill(0, 27, [
    'stage' => 'producer',
    'topic' => 'Тема инструктажа на объекте',
    'instructor_name' => 'Сотрудник Стенда',
    'recipient_name' => 'Сотрудник Бригады',
    'briefed_at' => '2026-10-25 00:10:00',
]);
$boundaryForm['lifecycle']['periods'][0]['workplace'] = 'МЕТКАПЕРВОГОУЧАСТКА';
$boundaryFile = tempnam(sys_get_temp_dir(), 'naryad-admissions-boundary-');
if ($boundaryFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($boundaryFile, $renderer->renderForm($boundaryForm));
    $lines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($boundaryFile) . ' - 2>&1', $lines, $status);
    wpAssert($status === 0, 'Не удалось прочитать страницу на границе таблицы допуска');
    $pages = explode("\f", implode("\n", $lines));
    $dailyPages = array_values(array_filter($pages,
        fn (string $page): bool => str_contains($page, 'Ежедневные допуски и окончание работ')));
    wpAssert(count($dailyPages) === 1
        && preg_match('/Ежедневные допуски и окончание работ.*Рабочее место.*МЕТКАПЕРВОГО/su', $dailyPages[0]) === 1,
        'Заголовок ежедневных допусков, шапка и начало первой строки находятся на одной странице');
} finally {
    @unlink($boundaryFile);
}

// Высокая шапка после длинного текста не может остаться одна внизу страницы.
$geometry = new \Modules\WorkPermits\Services\WorkPermitPdfDocument(new \Modules\WorkPermits\Services\WorkPermitPdfFont());
$geometry->paragraph('', implode("\n", array_fill(0, 54, 'Контрольная строка')));
$geometry->table(["КОНТРОЛЬНАЯШАПКА\nВторая строка\nТретья строка\nЧетвёртая строка"], [['ПЕРВАЯСТРОКАДАННЫХ']]);
$geometryFile = tempnam(sys_get_temp_dir(), 'naryad-header-boundary-');
if ($geometryFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($geometryFile, $geometry->build());
    $geometryLines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($geometryFile) . ' - 2>&1', $geometryLines, $geometryStatus);
    $headerPages = array_values(array_filter(explode("\f", implode("\n", $geometryLines)),
        fn (string $page): bool => str_contains($page, 'КОНТРОЛЬНАЯШАПКА')));
    wpAssert($geometryStatus === 0 && count($headerPages) === 1
        && str_contains($headerPages[0], 'ПЕРВАЯСТРОКАДАННЫХ'),
        'Высокая шапка таблицы и первая строка остаются вместе, нет пустого повтора шапки');
} finally {
    @unlink($geometryFile);
}

// Проверяем не только шапку, но и отложенный заголовок раздела на границе листа.
// Метки строк уникальны: в каждой странице с шапкой обязаны быть данные, в
// каждой странице с данными — шапка. Порядок и полнота проверяются по страницам.
$boundaryCases = [
    ['достаточно места', 48, 4, ['ROW001'], 1, 1],
    ['короткая шапка — без лишнего переноса', 51, 1, ['ROW001'], 1, 1],
    ['граница: один ряд помещается', 52, 1, ['ROW001'], 1, 1],
    ['граница: одного ряда не хватает', 53, 1, ['ROW001'], 2, 2],
    ['недостаточно места', 55, 1, ['ROW001'], 2, 2],
    ['высокая шапка', 49, 8, ['ROW001'], 2, 2],
    ['длинная первая строка', 52, 1, array_map(fn (int $i): string => sprintf('ROW%03d', $i), range(1, 90)), 1, 3],
    ['много отдельных строк', 52, 1, array_map(fn (int $i): string => sprintf('ROW%03d', $i), range(1, 100)), 1, 4],
];
$boundaryFile = tempnam(sys_get_temp_dir(), 'naryad-section-boundary-');
if ($boundaryFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    foreach ($boundaryCases as [$name, $fillerLines, $headerLines, $rowLabels, $firstPage, $pageCount]) {
        $boundaryPdf = new \Modules\WorkPermits\Services\WorkPermitPdfDocument(new \Modules\WorkPermits\Services\WorkPermitPdfFont());
        $boundaryPdf->paragraph('', implode("\n", array_fill(0, $fillerLines, 'Контрольная строка')));
        $boundaryPdf->section('SECTIONMARK', beforeTable: true);
        $header = implode("\n", array_merge(['HEADERMARK'], array_fill(0, $headerLines - 1, 'Строка шапки')));
        $rows = $name === 'длинная первая строка'
            ? [[implode("\n", $rowLabels)]]
            : array_map(fn (string $label): array => [$label], $rowLabels);
        $boundaryPdf->table([$header], $rows);
        file_put_contents($boundaryFile, $boundaryPdf->build());
        $boundaryLines = [];
        exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($boundaryFile) . ' - 2>&1', $boundaryLines, $boundaryStatus);
        $pages = array_values(array_filter(explode("\f", implode("\n", $boundaryLines)),
            fn (string $page): bool => trim($page) !== ''));
        wpAssert($boundaryStatus === 0 && count($pages) === $pageCount,
            'Количество листов, без лишних и пустых страниц: ' . $name);
        $printedLabels = [];
        foreach ($pages as $index => $page) {
            preg_match_all('/\bROW[0-9]{3}\b/', $page, $found);
            $hasHeader = str_contains($page, 'HEADERMARK');
            $hasSection = str_contains($page, 'SECTIONMARK');
            wpAssert($hasSection === ($index === $firstPage - 1)
                && $hasHeader === ($index >= $firstPage - 1)
                && $hasHeader === ($found[0] !== []),
                'Раздел, шапка, данные и повторные шапки на ожидаемых листах: ' . $name);
            wpAssert($hasHeader || str_contains($page, 'Контрольная строка'),
                'Не должно быть листа без содержимого: ' . $name);
            if ($index === $firstPage - 1) {
                wpAssert($found[0][0] === 'ROW001' && substr_count($page, 'SECTIONMARK') === 1,
                    'На первом листе таблицы присутствует начало первой строки: ' . $name);
            }
            if ($hasHeader) {
                wpAssert(substr_count($page, 'HEADERMARK') === 1
                    && substr_count($page, 'Строка шапки') === $headerLines - 1,
                    'Шапка полностью повторяется ровно один раз: ' . $name);
            }
            $printedLabels = array_merge($printedLabels, $found[0]);
        }
        wpAssert($printedLabels === $rowLabels, 'Данные не теряются и не повторяются: ' . $name);
    }
    // Заведомо невозможное размещение отклоняем, не создавая цикл пустых листов.
    $oversized = new \Modules\WorkPermits\Services\WorkPermitPdfDocument(new \Modules\WorkPermits\Services\WorkPermitPdfFont());
    $oversized->section('SECTIONMARK', beforeTable: true);
    try {
        $oversized->table([implode("\n", array_fill(0, 80, 'Строка шапки'))], [['ROW001']]);
        wpAssert(false, 'Шапка высотой больше страницы не может быть напечатана');
    } catch (RuntimeException $error) {
        wpAssert(str_contains($error->getMessage(), 'не помещаются на странице PDF'),
            'Невозможный блок отклоняется до переноса');
    }
} finally {
    @unlink($boundaryFile);
}

// Разрешения печатаются на лицевой стороне, включая продолжение длинной таблицы.
$permissionFixture = [
    'granted_at' => '2026-10-25 01:45:00',
    'workplace' => 'Участок ПЕРВОЕРАЗРЕШЕНИЕ',
    'grantor_name' => 'Тестов А.В.',
    'receiver_name' => 'Сменов И.К.',
    'communication_method' => 'radio',
];
$shortPermissions = $read;
$shortPermissions['lifecycle']['preparation_permissions'] = [$permissionFixture];
$longPermissions = $shortPermissions;
$longPermissions['lifecycle']['preparation_permissions'] = [
    $permissionFixture,
    ...array_fill(0, 29, [
        ...$permissionFixture,
        'workplace' => str_repeat('Длинное обозначение учебного рабочего места. ', 6),
    ]),
    [...$permissionFixture, 'workplace' => 'УЧАСТОК31'],
];
foreach ([[$shortPermissions, false], [$longPermissions, true]] as [$form, $long]) {
    $bytes = $renderer->renderForm($form);
    wpAssert($bytes === $renderer->renderForm($form)
        && str_contains($bytes, '/MediaBox [0 0 595.28 841.89]'),
        'Повторная печать того же снимка идентична, формат страницы A4');
    $sample = tempnam(sys_get_temp_dir(), 'naryad-permissions-side-');
    if ($sample === false) throw new RuntimeException('Не удалось создать временный PDF');
    try {
        file_put_contents($sample, $bytes);
        $lines = [];
        exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($sample) . ' - 2>&1', $lines, $status);
        wpAssert($status === 0, 'Не удалось прочитать расположение таблицы разрешений');
        $pages = explode("\f", implode("\n", $lines));
        $reverseIndex = null;
        foreach ($pages as $index => $page) {
            if (str_contains($page, 'ОБОРОТНАЯ СТОРОНА')) {
                $reverseIndex = $index;
                break;
            }
        }
        wpAssert($reverseIndex !== null && $reverseIndex >= ($long ? 2 : 1)
            && str_contains($pages[0], 'ЛИЦЕВАЯ СТОРОНА'),
            'Оборот идёт отдельным листом после лицевой части');
        $frontText = implode("\n", array_slice($pages, 0, $reverseIndex));
        $backText = implode("\n", array_slice($pages, $reverseIndex));
        $frontWords = preg_replace('/\s+/u', ' ', $frontText);
        wpAssert(str_contains($frontWords, 'Разрешения на подготовку рабочего места и допуск')
            && str_contains($frontWords, 'ПЕРВОЕРАЗРЕШЕНИЕ')
            && substr_count($frontText, '__________') >= 2
            && !str_contains($backText, 'ПЕРВОЕРАЗРЕШЕНИЕ')
            && str_contains($backText, 'Целевые инструктажи'),
            'Разрешение и пустые подписи на лицевой стороне, инструктажи на обороте');
        if ($long) {
            wpAssert(str_contains($frontWords, 'УЧАСТОК31')
                && !str_contains($backText, 'УЧАСТОК31')
                && substr_count($frontWords, 'Место / связь') >= 2,
                'Последнее разрешение остаётся на лицевой стороне, заголовок повторяется на продолжениях');
        }
    } finally {
        @unlink($sample);
    }
}

// Разницу выводим только между соседними полными архивными снимками, по ID работника.
$crewForm = $read;
unset($crewForm['lifecycle']['issued_crew']); // История старого наряда без исходного снимка.
$crewRoles = [
    ['role' => 'issuer', 'employee_id' => 101, 'employee_name' => 'ВЫДАЮЩИЙ101'],
    ['role' => 'producer', 'employee_id' => 102, 'employee_name' => 'ПРОИЗВОДИТЕЛЬ102'],
];
$oldMember = ['role' => 'member', 'employee_id' => '201', 'employee_name' => 'ВЫВЕДЕН201', 'electrical_group' => 'III'];
$retained = ['role' => 'member', 'employee_id' => 202, 'employee_name' => 'СОХРАНЕН202', 'electrical_group' => 'IV'];
$newMember = ['role' => 'member', 'employee_id' => 203, 'employee_name' => 'ВВЕДЕН203', 'electrical_group' => 'II'];
$unknownMember = ['role' => 'member', 'employee_id' => 204, 'employee_name' => 'ПОСЛЕПРОБЕЛА204'];
$revision = static fn (string $reason, array $members): array =>
    ['reason' => $reason, 'changed_at' => '2026-10-25 01:45:00', 'actor_user_id' => 909, 'members' => $members];
$crewForm['lifecycle']['crew_revisions'] = [
    $revision('ПЕРВАЯЗАПИСЬ', [...$crewRoles, $oldMember, $retained]),
    $revision('ЗАМЕНАБРИГАДЫ', [...$crewRoles, [...$retained, 'employee_id' => '202', 'employee_name' => 'ПЕРЕИМЕНОВАН202'], $newMember]),
    $revision('ТОЛЬКОИМЯ', [...$crewRoles, $retained, [...$newMember, 'employee_name' => 'НОВОЕИМЯ203']]),
    $revision('ПРОБЕЛ', []),
    $revision('ПОСЛЕПРОБЕЛА', [...$crewRoles, $unknownMember]),
];
$crewPdf = $renderer->renderForm($crewForm);
wpAssert($crewPdf === $renderer->renderForm($crewForm), 'Повторная печать снимков состава идентична');
$crewFile = tempnam(sys_get_temp_dir(), 'naryad-crew-');
if ($crewFile === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($crewFile, $crewPdf);
    $lines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($crewFile) . ' - 2>&1', $lines, $status);
    wpAssert($status === 0, 'Таблица состава извлекается из PDF');
    $crewText = explode('Оформление полного окончания', explode('Изменения состава бригады', implode("\n", $lines), 2)[1] ?? '', 2)[0];
    wpAssert(preg_match('/ВВЕДЕН203 \(гр\. II\) +ВЫВЕДЕН201 \(гр\. III\)[^\n]*ЗАМЕНАБРИГАДЫ/u', $crewText) === 1,
        'Новый и выведенный работники находятся в разных колонках с историческими группами');
    wpAssert(preg_match('/— +— +[^\n]*ТОЛЬКОИМЯ/u', $crewText) === 1
        && !str_contains($crewText, 'СОХРАНЕН202') && !str_contains($crewText, 'ПЕРЕИМЕНОВАН202')
        && !str_contains($crewText, 'НОВОЕИМЯ203'), 'Переименование не является заменой работника');
    wpAssert(substr_count($crewText, 'Нет снимка для') === 6 && !str_contains($crewText, 'ПОСЛЕПРОБЕЛА204')
        && !str_contains($crewText, 'ВЫДАЮЩИЙ101') && !str_contains($crewText, '909')
        && substr_count($crewText, '__________') === 10,
        'Первое изменение и пробелы не домысливаются; по две отдельные графы ФИО и подписи на каждую запись');
} finally {
    @unlink($crewFile);
}

// Фактическое окончание, ручные сведения и закрытие печатаются раздельно.
$finishForm = $read;
$finishForm['lifecycle']['issuance']['time_zone'] = 'Europe/Amsterdam';
$finishForm['lifecycle']['issuance']['planned_finish'] = '2026-10-25 16:00:00';
$finishForm['lifecycle']['completion'] = null;
$finishForm['lifecycle']['closure'] = null;
$completeForm = $finishForm;
$completeForm['state'] = 'closed';
$completeForm['lifecycle']['completion'] = [
    'completed_at' => '2026-10-25 13:15:00',
    'producer_name' => 'ПРОИЗВОДИТЕЛЬ331',
    'crew_withdrawn' => true,
    'workplace_safe' => true,
];
$completeForm['lifecycle']['closure'] = [
    'closed_at' => '2026-10-25 15:30:00',
    'closer_name' => 'ЗАКРЫВАЮЩИЙ332',
];
foreach ([[$finishForm, false], [$completeForm, true]] as [$form, $closed]) {
    $finishedPdf = $renderer->renderForm($form);
    wpAssert($finishedPdf === $renderer->renderForm($form)
        && str_contains($finishedPdf, '/MediaBox [0 0 595.28 841.89]'), 'Окончание печатается повторяемо в A4');
    $sample = tempnam(sys_get_temp_dir(), 'naryad-completion-');
    if ($sample === false) throw new RuntimeException('Не удалось создать временный PDF');
    try {
        file_put_contents($sample, $finishedPdf);
        $lines = [];
        exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($sample) . ' - 2>&1', $lines, $status);
        wpAssert($status === 0, 'Заключительный блок извлекается из PDF');
        $ending = explode('Оформление полного окончания и закрытия', implode("\n", $lines), 2)[1] ?? '';
        $manual = explode('Наряд закрыт', explode('Рукописные графы окончания', $ending, 2)[1] ?? '', 2)[0];
        wpAssert(str_contains($manual, 'Снятие заземлений')
            && str_contains($manual, 'Кому сообщено: должность') && str_contains($manual, 'Кому сообщено: ФИО')
            && str_contains($manual, 'Производитель или наблюдающий:') && str_contains($manual, 'Ответственный руководитель')
            && substr_count($manual, '________________________________') === 5
            && !str_contains($manual, 'ПРОИЗВОДИТЕЛЬ331') && !str_contains($manual, 'ЗАКРЫВАЮЩИЙ332')
            && !str_contains($manual, '25.10.2026'),
            'Ручные графы остаются пустыми, снятие заземлений и адресат не выводятся из других фактов');
        if ($closed) {
            wpAssert(str_contains($ending, '25.10.2026 14:15') && str_contains($ending, 'ПРОИЗВОДИТЕЛЬ331')
                && preg_match('/Вывод бригады +Подтверждён/u', $ending) === 1
                && preg_match('/Наряд закрыт +25.10.2026 16:30 +ЗАКРЫВАЮЩИЙ332/u', $ending) === 1,
                'Фактическое окончание и отдельное закрытие печатаются в местном времени');
        } else {
            wpAssert(preg_match('/Вывод бригады +Не подтверждён/u', $ending) === 1
                && !str_contains($ending, '25.10.2026') && !str_contains($ending, 'ЗАКРЫВАЮЩИЙ332'),
                'Незаполненное окончание не печатает даты и имена плана');
        }
        wpAssert(!str_contains($ending, '25.10.2026 17:00'), 'Плановый срок не становится фактическим окончанием');
    } finally {
        @unlink($sample);
    }
}

// Сквозной путь: читаем факты, которые штатные сервисы записали в MySQL,
// не подставляя события или имена в печатный снимок.
$closedId = (int) $filled['id'];
$closedFromDb = $drafts->detail($closedId, $userA);
wpAssert($closedFromDb['state'] === 'closed'
    && $closedFromDb['lifecycle']['completion']['completed_at'] === '2026-11-01 16:10:00'
    && $closedFromDb['lifecycle']['closure']['closed_at'] === '2026-11-01 16:30:00',
    'События окончания и закрытия читаются из закрытого наряда');
$closedForm = $renderer->renderForm($closedFromDb);
wpAssert(str_contains($closedForm, '/MediaBox [0 0 595.28 841.89]'),
    'Печатная форма закрытого наряда сохраняет формат A4');
$closedSample = tempnam(sys_get_temp_dir(), 'naryad-persisted-completion-');
if ($closedSample === false) throw new RuntimeException('Не удалось создать временный PDF');
try {
    file_put_contents($closedSample, $closedForm);
    $lines = [];
    exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($closedSample) . ' - 2>&1', $lines, $status);
    wpAssert($status === 0, 'Печатная форма закрытого наряда читается');
    $plain = implode("\n", $lines);
    $zone = $closedFromDb['lifecycle']['issuance']['time_zone'];
    $ext = $closedFromDb['lifecycle']['extensions'][0] ?? [];
    wpAssert(($ext['extended_at'] ?? null) === '2026-10-31 16:20:00'
        && ($ext['previous_finish'] ?? null) === '2026-10-31 17:00:00'
        && ($ext['new_finish'] ?? null) === '2026-11-02 17:00:00'
        && $closedFromDb['lifecycle']['issuance']['planned_finish'] === $ext['new_finish'],
        'Основание сравнения: два разных сохранённых момента продления');
    $extensionBlock = explode('Наряд продлён по', $plain, 2)[1] ?? '';
    $extensionBlock = explode('Разрешения на подготовку', $extensionBlock, 2)[0];
    $extensionBlock = preg_replace('/\s+/u', ' ', $extensionBlock) ?? '';
    $deadline = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint($ext['new_finish'], $zone);
    $registered = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint($ext['extended_at'], $zone);
    $originalDeadline = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint($ext['previous_finish'], $zone);
    $frontDetails = preg_replace('/\s+/u', ' ', explode('Мероприятия по подготовке рабочих мест', $plain, 2)[0]) ?? '';
    wpAssert(str_contains($frontDetails, 'Закончить работу ' . $originalDeadline)
        && !str_contains($frontDetails, 'Закончить работу ' . $deadline),
        'Лицевая графа хранит исходный срок, продлённый срок показывается отдельно');
    wpAssert(str_contains($extensionBlock, 'Продление записано')
        && str_contains($extensionBlock, $deadline . ' ' . $registered)
        && str_contains($extensionBlock, explode(' ', $ext['issuer_name'], 2)[0])
        && substr_count($extensionBlock, '________________') === 1,
        'Срок и время записи продления разнесены; подпись остаётся пустой');

    $ending = explode('Оформление полного окончания и закрытия', $plain, 2)[1] ?? '';
    $ending = preg_replace('/\s+/u', ' ', $ending) ?? '';
    $finishTime = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint('2026-11-01 16:10:00', $zone);
    $closeTime = \Modules\WorkPermits\Services\WorkPermitLocalDay::forPrint('2026-11-01 16:30:00', $zone);
    wpAssert(str_contains($ending, 'Работа закончена ' . $finishTime)
        && str_contains($ending, 'Наряд закрыт ' . explode(' (UTC', $closeTime, 2)[0])
        && str_contains($ending, 'Вывод бригады Подтверждён'),
        'Печатная форма показывает два сохранённых факта и вывод бригады');
    $manual = explode('Наряд закрыт', explode('Рукописные графы окончания', $ending, 2)[1] ?? '', 2)[0];
    wpAssert(substr_count($manual, '________________________________') === 5
        && !str_contains($manual, $closedFromDb['lifecycle']['closure']['closer_name'])
        && !str_contains($manual, $finishTime) && !str_contains($manual, $closeTime),
        'Рукописные графы не заполняются сведениями из учётной записи');
    wpAssert($closedFromDb === $drafts->detail($closedId, $userA)
        && $closedForm === $renderer->renderForm($closedFromDb),
        'Печать не меняет закрытый наряд и даёт тот же документ при повторе');
} finally {
    @unlink($closedSample);
}

// Оборотная сторона должна начинаться с отдельного листа, без подмены лицевой.
$file = tempnam(sys_get_temp_dir(), 'naryad-side-');
if (!is_string($file)) throw new RuntimeException('Не удалось подготовить временный PDF');
try {
    file_put_contents($file, $printed);
    $first = [];
    exec('pdftotext -f 1 -l 1 -enc UTF-8 ' . escapeshellarg($file)
        . ' - 2>&1', $first, $status);
    wpAssert($status === 0 && !str_contains(implode("\n", $first), 'ОБОРОТНАЯ СТОРОНА'),
        'Оборотная сторона не должна попадать на первый лист');
} finally {
    @unlink($file);
}

try {
    $renderer->renderForm(['kind' => 'order', 'state' => 'issued']);
    throw new RuntimeException('Распоряжение нельзя распечатывать как наряд');
} catch (DomainException $error) {
    wpAssert($error->getCode() === 409, 'Печать распоряжения под видом наряда запрещена');
}
try {
    $renderer->renderForm(['kind' => 'permit', 'state' => 'draft']);
    throw new RuntimeException('Черновик не должен выдаваться за оформленный наряд');
} catch (DomainException $error) {
    wpAssert($error->getCode() === 409, 'Печать черновика под видом наряда запрещена');
}
$controller = file_get_contents($root . '/modules/work-permits/controllers/WorkPermitController.php');
wpAssert(is_string($controller)
    && str_contains($controller, "get('layout', 'report')")
    && str_contains($controller, 'renderForm($document)')
    && str_contains($controller, 'render($document)')
    && str_contains($controller, '(new WorkPermitsCapability())->draft($id, $actor)'),
    'Печатный макет отдельно выбирается при сохранении доступа и старого PDF');
// Проверяем реальные выдачу, смену бригады и перепечатку из сохранённых данных.
$crewRef = new \Modules\WorkPermits\Services\WorkPermitReferenceService($db);
$crewPerson = static fn (string $name, string $group) => $crewRef->create(
    'employees',
    ['name' => $name, 'organization_id' => $org1['id'],
     'department_id' => $dept['id'], 'electrical_group' => $group],
    $userB
);
$crewProbeOriginal = $crewPerson('Исходный', 'III');
$crewProbeNext = $crewPerson('Введённый', 'II');
$crewProbeId = $drafts->create($userA, [
    'kind' => 'permit', 'organization_id' => $org1['id'], 'department_id' => $dept['id'],
    'facility_id' => $facility['id'], 'work_description' => 'Тест состава при выдаче',
    'roles' => ['issuer' => $person['id'], 'producer' => $safetyProducer['id']],
    'member_ids' => [$crewProbeOriginal['id']], 'command_id' => sprintf('%032x', 41501),
])['id'];
$crewProbeIssue = [...$issue, 'version' => 1, 'command_id' => sprintf('%032x', 41502)];
$issuing->issue($crewProbeId, $userB, $crewProbeIssue);
$beforeCrewChange = $drafts->detail($crewProbeId, $userA);
wpAssert(($beforeCrewChange['lifecycle']['issued_crew'] ?? null) == $beforeCrewChange['crew'],
    'Снимок состава сохраняется в той же команде, что и выдача');
$crewProbeChange = [
    'version' => 2, 'command_id' => sprintf('%032x', 41503), 'changed_at' => '2026-12-15 09:00:00',
    'reason' => 'Тестовая замена', 'member_ids' => [$crewProbeNext['id']],
];
$crewChanges = new \Modules\WorkPermits\Services\WorkPermitChangeService($db);
wpAssert($crewChanges->changeCrew($crewProbeId, $userB, $crewProbeChange)['version'] === 3
    && $crewChanges->changeCrew($crewProbeId, $userB, $crewProbeChange)['replayed']
    && $issuing->issue($crewProbeId, $userB, $crewProbeIssue)['replayed'],
    'Повтор выдачи и замены не переписывает сохранённый состав');
$crewAfter = $drafts->detail($crewProbeId, $userA);
wpAssert($crewAfter['lifecycle']['issued_crew'] == $beforeCrewChange['crew']
    && $crewAfter['crew'] !== $beforeCrewChange['crew']
    && count($crewAfter['lifecycle']['crew_revisions']) === 1,
    'Текущий состав и первая замена хранятся отдельно от состава при выдаче');

$crewProofText = static function (string $contents): string {
    $file = tempnam(sys_get_temp_dir(), 'naryad-issued-crew-');
    if (!is_string($file)) throw new RuntimeException('Не удалось подготовить проверку состава');
    try {
        file_put_contents($file, $contents);
        $output = [];
        exec('pdftotext -layout -enc UTF-8 ' . escapeshellarg($file) . ' - 2>&1', $output, $status);
        wpAssert($status === 0, 'Состав бригады доступен в PDF');
        return preg_replace('/\s+/u', ' ', implode("\n", $output)) ?? '';
    } finally {
        @unlink($file);
    }
};
$issuedText = $crewProofText($renderer->renderForm($crewAfter));
[$issuedFront, $issuedBack] = array_pad(explode('ОБОРОТНАЯ СТОРОНА', $issuedText, 2), 2, '');
wpAssert(str_contains($issuedFront, 'Члены бригады Исходный (гр. III)')
    && !str_contains($issuedFront, 'Введённый')
    && str_contains($issuedBack, 'Введённый (гр. II) Исходный (гр. III)')
    && str_contains($crewProofText($renderer->render($crewAfter)), 'Члены бригады Введённый'),
    'На лице исходный состав, на обороте первая замена, в отчёте действующий состав');

// Миграция сохраняет NULL для исторической выдачи: в ней исходный состав не известен.
$db->execute('UPDATE work_permit_issuances SET issued_crew_json=NULL WHERE document_id=:id', [':id' => $crewProbeId]);
$withoutSnapshot = $drafts->detail($crewProbeId, $userA);
$historicText = $crewProofText($renderer->renderForm($withoutSnapshot));
$historicFront = explode('ОБОРОТНАЯ СТОРОНА', $historicText, 2)[0];
wpAssert(!isset($withoutSnapshot['lifecycle']['issued_crew'])
    && str_contains($historicFront, 'Состав при выдаче не сохранён')
    && !str_contains($historicFront, 'Введённый')
    && $renderer->render($crewAfter) === $renderer->render($withoutSnapshot),
    'Старому наряду не приписывается исходный состав, а учётный отчёт не меняется');

DatabaseManager::resetInstance();
echo "Печатный макет: три графы, снимки, старые команды, обе стороны и PDF проверены\n";
