<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function nativeNotesAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
}

function nativeNotesMethodBody(string $source, string $start, string $end, string $message): string
{
    $startPosition = strpos($source, $start);
    $endPosition = $startPosition === false ? false : strpos($source, $end, $startPosition + strlen($start));
    nativeNotesAssert($startPosition !== false && $endPosition !== false, $message);
    return substr($source, (int) $startPosition, (int) $endPosition - (int) $startPosition);
}

function nativeNotesAssertOrder(string $source, array $needles, string $message): void
{
    $positions = array_map(static fn (string $needle): int|false => strpos($source, $needle), $needles);
    $sortedPositions = $positions;
    sort($sortedPositions);
    nativeNotesAssert(!in_array(false, $positions, true) && $positions === $sortedPositions, $message);
}

$moduleRoot = $root . '/modules/notes';
$views = [
    'modules/notes/views/index.php',
    'modules/notes/views/edit_view.php',
    'modules/notes/views/editor-013.php',
    'modules/notes/views/shared_view.php',
    'modules/notes/views/note_item/index.php',
];

foreach ($views as $relative) {
    $path = $root . '/' . $relative;
    nativeNotesAssert(is_file($path), "missing isolated Notes view: {$relative}");
    $source = file_get_contents($path);
    nativeNotesAssert(is_string($source), "cannot read isolated Notes view: {$relative}");
    nativeNotesAssert(!str_contains($source, '{extends'), "{$relative} still contains Smarty extends syntax");
    nativeNotesAssert(!str_contains($source, '{include'), "{$relative} still contains Smarty include syntax");
    nativeNotesAssert(!str_contains($source, '{foreach'), "{$relative} still contains Smarty foreach syntax");
    nativeNotesAssert(!str_contains($source, '{if'), "{$relative} still contains Smarty conditional syntax");
    nativeNotesAssert(!str_contains($source, '$smarty'), "{$relative} still depends on Smarty runtime state");
}

foreach ([
    'app/views/notes_page/index.php',
    'app/views/notes_page/edit_view.php',
    'app/views/notes_page/editor-013.php',
    'app/views/notes_page/shared_view.php',
    'app/views/notes_page/index.tpl',
    'app/views/notes_page/edit_view.tpl',
    'app/views/notes_page/editor-013.tpl',
    'app/views/notes_page/shared_view.tpl',
    'app/views/^elements/note_item/index.php',
    'app/views/^elements/note_item/index.tpl',
    'assets/js/notes-list.js',
    'assets/js/notes-editor-013.js',
    'assets/js/notes-draft.js',
    'app/controllers/NoteController.php',
    'app/controllers/NoteAttachmentController.php',
    'app/controllers/NoteShareController.php',
    'app/models/NoteModel.php',
    'app/middlewares/RequireNotesUse.php',
] as $legacyPath) {
    nativeNotesAssert(!file_exists($root . '/' . $legacyPath), "legacy Notes runtime artifact remains: {$legacyPath}");
}

foreach ([
    'modules/notes/runtime.php',
    'modules/notes/NotesRuntimeProvider.php',
    'modules/notes/controllers/NoteController.php',
    'modules/notes/controllers/NoteAttachmentController.php',
    'modules/notes/controllers/NoteShareController.php',
    'modules/notes/models/NoteModel.php',
    'modules/notes/middlewares/RequireNotesUse.php',
    'modules/notes/assets/style.css',
    'modules/notes/assets/editor-013.css',
    'modules/notes/assets/notes-list.js',
    'modules/notes/assets/notes-editor-013.js',
    'modules/notes/assets/notes-draft.js',
] as $ownedPath) {
    nativeNotesAssert(is_file($root . '/' . $ownedPath), "isolated Notes owned file is missing: {$ownedPath}");
}

$manifest = json_decode((string) file_get_contents($moduleRoot . '/module.json'), true);
nativeNotesAssert(is_array($manifest), 'Notes module manifest is invalid JSON');
nativeNotesAssert(($manifest['runtime']['mode'] ?? null) === 'isolated', 'Notes manifest is not isolated');
nativeNotesAssert(($manifest['runtime']['entrypoint'] ?? null) === 'runtime.php', 'Notes runtime entrypoint drifted');
nativeNotesAssert(in_array('workspace.notes', (array) ($manifest['capabilities'] ?? []), true), 'Notes capability declaration is missing');

$provider = (string) file_get_contents($moduleRoot . '/NotesRuntimeProvider.php');
nativeNotesAssert(str_contains($provider, "return 'notes';"), 'Notes runtime provider id drifted');
nativeNotesAssert(str_contains($provider, "'workspace.notes'"), 'Notes runtime provider does not export workspace.notes');
nativeNotesAssert(str_contains($provider, "\$router->group('/notes')"), 'Notes provider does not own /notes routes');

$coreRoutes = (string) file_get_contents($root . '/core/routerConfig.php');
nativeNotesAssert(!str_contains($coreRoutes, "\$router->group('/notes')"), 'core router still owns Notes routes');
nativeNotesAssert(!str_contains($coreRoutes, 'NoteController'), 'core router still imports a Notes controller');

$index = (string) file_get_contents($moduleRoot . '/views/index.php');
nativeNotesAssert(str_contains($index, '$view->layout(\'core/base\''), 'notes index does not use native application shell');
nativeNotesAssert(str_contains($index, "route('note_create')"), 'note create route is missing');
nativeNotesAssert(str_contains($index, '$view->csrfInput()'), 'note create form lost CSRF input');
nativeNotesAssert(str_contains($index, "partial('@notes/note_item/index'"), 'isolated note item partial is not used');
nativeNotesAssert(str_contains($index, 'id="personal"'), 'personal notes list hook is missing');
nativeNotesAssert(str_contains($index, 'id="all-user"'), 'admin notes list hook is missing');
nativeNotesAssert(str_contains($index, "moduleAsset('notes', 'style.css')"), 'Notes list style is not module-owned');
nativeNotesAssert(str_contains($index, "moduleAsset('notes', 'notes-list.js')"), 'Notes list behavior is not module-owned');
nativeNotesAssert(!str_contains($index, '/assets/js/notes-list.js'), 'Notes list still references the legacy global asset path');

$item = (string) file_get_contents($moduleRoot . '/views/note_item/index.php');
nativeNotesAssert(str_contains($item, "route('edit_page'"), 'note edit route is missing');
nativeNotesAssert(str_contains($item, "route('delete_note'"), 'note delete route is missing');
nativeNotesAssert(str_contains($item, '$view->csrfInput()'), 'note delete form lost CSRF input');
nativeNotesAssert(str_contains($item, '$readOnly'), 'read-only admin metadata contract is missing');


$noteController = (string) file_get_contents($moduleRoot . '/controllers/NoteController.php');

$createMethod = nativeNotesMethodBody($noteController, 'public function create(', 'public function edit(', 'NoteController create method is missing');
nativeNotesAssertOrder($createMethod, [
    '$db->beginTransaction()',
    "WorkspaceSearchDraftStorage::lockState(\$db, \$actor, 'notes');",
    "ORM::insertRow(\$db, 'notes', [",
    "WorkspaceSearchDraftStorage::advanceRevision(\$db, \$actor, 'notes');",
    '$db->endTransaction();',
    '$db->endTransaction(false);',
], 'NoteController create must lock the owner before inserting and advance revision in the same transaction');
nativeNotesAssert(substr_count($createMethod, 'WorkspaceSearchDraftStorage::advanceRevision(') === 1,
    'NoteController create must advance the Notes revision exactly once');

$offlineUpdateMethod = nativeNotesMethodBody($noteController, 'public function offlineUpdate(', 'private function applyOfflineNote(', 'NoteController offline update method is missing');
nativeNotesAssert(str_contains($offlineUpdateMethod, 'new OfflineAccess($db))->run(')
    && str_contains($offlineUpdateMethod, 'exclusiveAccount: true'),
    'Offline Notes update must use the shared exclusive account transaction');
$applyOfflineMethod = nativeNotesMethodBody($noteController, 'private function applyOfflineNote(', 'public function update(', 'Offline Notes mutation method is missing');
nativeNotesAssertOrder($applyOfflineMethod, [
    "WorkspaceSearchDraftStorage::lockState(\$db, \$actor, 'notes');",
    '$this->admittedOfflineNote(',
    '$store->acquire(',
    '$query->updateMatchingRows($updated)',
    "if (\$name !== \$current['notename']) {",
    "WorkspaceSearchDraftStorage::advanceRevision(\$db, \$actor, 'notes');",
    '$store->complete(',
], 'Offline Notes update must serialize the owner, source row and command receipt before conditional revision advance');
nativeNotesAssert(substr_count($applyOfflineMethod, 'WorkspaceSearchDraftStorage::advanceRevision(') === 1,
    'Offline Notes update must have one conditional revision advance');

$updateMethod = nativeNotesMethodBody($noteController, 'public function update(', 'public function delete(', 'NoteController update method is missing');
nativeNotesAssertOrder($updateMethod, [
    '$db->beginTransaction()',
    "WorkspaceSearchDraftStorage::lockState(\$db, (int) \$user->id, 'notes');",
    '$noteQuery->firstRowForUpdate()',
    '$noteQuery->updateMatchingRows($updated)',
    "if (\$name !== (string) \$note['notename']) {",
    "WorkspaceSearchDraftStorage::advanceRevision(\$db, (int) \$user->id, 'notes');",
    '$db->endTransaction();',
], 'NoteController update must lock the owner before the source row and advance only after a successful write');
nativeNotesAssert(
    strpos($updateMethod, 'finally {') !== false
    && strrpos($updateMethod, '$db->endTransaction(false);') > strpos($updateMethod, 'finally {'),
    'NoteController update must retain rollback in its transaction finally block'
);
nativeNotesAssert(substr_count($updateMethod, 'WorkspaceSearchDraftStorage::advanceRevision(') === 1,
    'NoteController update must have one conditional revision advance');

$deleteMethod = nativeNotesMethodBody($noteController, 'public function delete(', 'private function currentUser(', 'NoteController delete method is missing');
nativeNotesAssertOrder($deleteMethod, [
    '$db->beginTransaction()',
    "WorkspaceSearchDraftStorage::lockState(\$db, \$userId, 'notes');",
    '$query->firstRowForUpdate()',
    'UPDATE note_attachments',
    'UPDATE shared_notes',
    "'is_deleted' => 1",
    "WorkspaceSearchDraftStorage::advanceRevision(\$db, \$userId, 'notes');",
    '$db->endTransaction();',
    '$db->endTransaction(false);',
], 'NoteController delete lost transaction, owner barrier, related updates, revision or rollback order');
$deleteBranchStart = strpos($deleteMethod, 'if ($note !== null) {');
$deleteBranchEnd = strpos($deleteMethod, "\n            }\n            \$db->endTransaction();", $deleteBranchStart === false ? 0 : $deleteBranchStart);
$revisionPosition = strpos($deleteMethod, "WorkspaceSearchDraftStorage::advanceRevision(\$db, \$userId, 'notes');");
nativeNotesAssert(
    str_contains($deleteMethod, "->where('n.user_id', '=', \$userId)")
    && str_contains($deleteMethod, "->where('n.is_deleted', '=', 0)")
    && $deleteBranchStart !== false && $deleteBranchEnd !== false
    && $revisionPosition !== false && $revisionPosition > $deleteBranchStart && $revisionPosition < $deleteBranchEnd
    && substr_count($deleteMethod, 'WorkspaceSearchDraftStorage::advanceRevision(') === 1,
    'NoteController delete must be owner-scoped, active-only and advance revision only for a real deletion'
);

foreach (["'offline_notes_update'", "'note_create'", "'update_note'", "'delete_note'"] as $route) {
    nativeNotesAssert(str_contains($provider, $route), "active Notes writer route {$route} is not registered");
}

$edit = (string) file_get_contents($moduleRoot . '/views/edit_view.php');
nativeNotesAssert(str_contains($edit, "partial('@notes/editor-013'"), 'isolated native editor partial is not used');
nativeNotesAssert(str_contains($edit, "moduleAsset('notes', 'notes-editor-013.js')"), 'Notes editor behavior is not module-owned');
nativeNotesAssert(str_contains($edit, "moduleAsset('notes', 'notes-draft.js')"), 'Notes draft behavior is not module-owned');
nativeNotesAssert(!str_contains($edit, '/assets/js/notes-editor-013.js'), 'Notes editor still references the deleted global asset');
nativeNotesAssert(!str_contains($edit, '<script'), 'Notes editor injects a duplicate direct script tag');
nativeNotesAssert(str_contains($edit, '$view->layout(\'core/base\''), 'note editor wrapper does not use native shell');

$editor = (string) file_get_contents($moduleRoot . '/views/editor-013.php');
foreach (['note_attachment_upload', 'note_share', 'note_unshare', 'update_note', 'note_attachment_download', 'note_attachment_delete'] as $route) {
    nativeNotesAssert(str_contains($editor, "route('{$route}'"), "notes editor route {$route} is missing");
}
foreach (['data-note-editor-013', 'id="recordVoiceBtn"', 'id="voiceRecorder"', 'id="uploadForm"', 'id="shareForm"', 'id="attachmentsList"'] as $hook) {
    nativeNotesAssert(str_contains($editor, $hook), "notes editor DOM hook {$hook} is missing");
}
nativeNotesAssert(str_contains($editor, '$view->csrfInput()'), 'note update form lost CSRF input');
nativeNotesAssert(str_contains($editor, '$view->e($noteRow[\'content\'] ?? \'\')'), 'note content is not escaped in editor');

$shared = (string) file_get_contents($moduleRoot . '/views/shared_view.php');
nativeNotesAssert(str_contains($shared, '$view->layout(\'core/base\''), 'shared note does not use native shell');
nativeNotesAssert(str_contains($shared, '$attachment[\'file_url\']'), 'shared note does not consume controller-provided protected attachment URL');
nativeNotesAssert(!str_contains($shared, "route('update_note'"), 'shared note unexpectedly exposes update route');
nativeNotesAssert(!str_contains($shared, "route('delete_note'"), 'shared note unexpectedly exposes delete route');
nativeNotesAssert(str_contains($shared, '$view->e($noteRow[\'content\'])'), 'shared note content is not escaped');
nativeNotesAssert(str_contains($shared, "moduleAsset('notes', 'style.css')"), 'shared note style is not module-owned');

$listJs = (string) file_get_contents($moduleRoot . '/assets/notes-list.js');
nativeNotesAssert(!str_contains($listJs, '{literal}'), 'notes-list.js still contains Smarty literal markers');
nativeNotesAssert(str_contains($listJs, "classList.toggle('visible'"), 'notes admin list toggle behavior is missing');

$draftJs = (string) file_get_contents($moduleRoot . '/assets/notes-draft.js');
nativeNotesAssert(!str_contains($draftJs, 'localStorage') && !str_contains($draftJs, 'sessionStorage'),
    'Черновик заметки не должен сохраняться в открытом виде в браузерном хранилище');
nativeNotesAssert(
    str_contains($draftJs, "submit.insertAdjacentElement('afterend', status)"),
    'draft status is still injected inside the save-button container'
);

$editorCss = (string) file_get_contents($moduleRoot . '/assets/editor-013.css');
nativeNotesAssert(
    str_contains($editorCss, 'grid-template-columns:auto minmax(160px,1fr) auto'),
    'note save row does not reserve independent space for button, status and hint'
);
nativeNotesAssert(
    str_contains($editorCss, '.note-editor-013 .share-form{display:grid;gap:10px}'),
    'note share form spacing regression is not protected'
);

$capability = (string) file_get_contents($moduleRoot . '/NotesCapability.php');
nativeNotesAssert(str_contains($capability, 'WorkspaceNoteCreator'), 'Notes capability does not expose the shared workspace creation boundary');
nativeNotesAssert(str_contains($capability, 'createWorkspaceNote('), 'Notes capability cannot create notes for cross-module actions');
nativeNotesAssert(str_contains($capability, "requirePermission(\$userId, 'notes.use')"), 'cross-module note creation bypasses Notes RBAC');
nativeNotesAssert(str_contains($capability, "'notes', 'max_notes'"), 'cross-module note creation bypasses the role note limit');
nativeNotesAssert(str_contains($capability, 'CryptMethods::encrypt'), 'cross-module note creation bypasses note encryption');

$workspaceCreate = nativeNotesMethodBody($capability, 'public function createWorkspaceNote(', 'private function db(', 'Notes workspace creation method is missing');
nativeNotesAssertOrder($workspaceCreate, [
    '$db->beginTransaction()',
    "WorkspaceSearchDraftStorage::lockState(\$db, \$userId, 'notes', requireIndexAccess: true);",
    "ORM::insertRow(\$db, 'notes', [",
    "WorkspaceSearchDraftStorage::advanceRevision(\$db, \$userId, 'notes');",
    '$db->endTransaction();',
    '$db->endTransaction(false);',
], 'Cross-module Notes creation must use the owner barrier and the same transaction as the source write');
nativeNotesAssert(substr_count($workspaceCreate, 'WorkspaceSearchDraftStorage::advanceRevision(') === 1,
    'Cross-module Notes creation must advance the revision exactly once');

$messengerController = (string) file_get_contents($root . '/modules/messenger/controllers/MessengerWorkspaceController.php');
$messengerCreate = nativeNotesMethodBody($messengerController, 'public function createNote(', 'public function createTask(', 'Messenger Notes creation route is missing');
nativeNotesAssert(str_contains($messengerCreate, "require('workspace.notes', WorkspaceNoteCreator::class)")
    && str_contains($messengerCreate, 'createWorkspaceNote('),
    'Messenger must create Notes through the module capability, not direct SQL');
$messengerProvider = (string) file_get_contents($root . '/modules/messenger/MessengerRuntimeProvider.php');
nativeNotesAssert(str_contains($messengerProvider, "'messenger_workspace_note'")
    && str_contains($messengerProvider, "[MessengerWorkspaceController::class, 'createNote']"),
    'Messenger Notes creation route is not registered through the capability');

$searchProvider = (string) file_get_contents($moduleRoot . '/NotesCalendarLinkProvider.php');
$searchSource = nativeNotesMethodBody($searchProvider, 'private function searchMetadata(', 'private function requireAccess(', 'Notes search source query is missing');
nativeNotesAssert(str_contains($searchSource, "->where('n.user_id', '=', \$actor)")
    && str_contains($searchSource, "->where('n.is_deleted', '=', 0)")
    && !str_contains($searchSource, 'is_profile_public'),
    'Notes search source must remain owner-scoped and include only active notes, independent of profile visibility');
$draftRead = nativeNotesMethodBody($searchProvider, 'public function readSearchDraftPage(', 'public function saveSearchDraftPage(', 'Notes draft source reader is missing');
nativeNotesAssertOrder($draftRead, [
    "lockGrantsForUser(\$actor, 'notes.use')",
    "searchMetadata(\$actor, 'n.id', 'n.uid', 'n.notename')",
    '->rowsForUpdate()',
], 'Notes draft source must lock current ACL before reading locked source rows');

$visibilityMethod = nativeNotesMethodBody($capability, 'public function setProfileVisibility(', 'public function resolvePublishedNote(', 'Notes profile visibility method is missing');
nativeNotesAssert(str_contains($visibilityMethod, 'UPDATE notes SET is_profile_public')
    && !str_contains($visibilityMethod, 'advanceRevision'),
    'Profile visibility is outside the Notes search source and must not advance its revision');

$attachmentController = (string) file_get_contents($moduleRoot . '/controllers/NoteAttachmentController.php');
$attachmentUpload = nativeNotesMethodBody($attachmentController, 'public function upload(', 'public function delete(', 'Notes attachment upload method is missing');
$attachmentDelete = nativeNotesMethodBody($attachmentController, 'public function delete(', 'public function download(', 'Notes attachment delete method is missing');
nativeNotesAssert(str_contains($attachmentUpload, 'INSERT INTO note_attachments')
    && !str_contains($attachmentUpload, 'advanceRevision')
    && str_contains($attachmentDelete, 'UPDATE note_attachments')
    && !str_contains($attachmentDelete, 'advanceRevision'),
    'Attachment mutations must remain outside the title-only Notes search source');

$shareController = (string) file_get_contents($moduleRoot . '/controllers/NoteShareController.php');
$shareCreate = nativeNotesMethodBody($shareController, 'public function create(', 'public function unshare(', 'Notes share creation method is missing');
$shareUnshare = nativeNotesMethodBody($shareController, 'public function unshare(', 'public function view(', 'Notes unshare method is missing');
nativeNotesAssert(str_contains($shareCreate, 'INSERT INTO shared_notes')
    && str_contains($shareCreate, 'UPDATE shared_notes')
    && !str_contains($shareCreate, 'advanceRevision')
    && str_contains($shareUnshare, 'UPDATE shared_notes')
    && !str_contains($shareUnshare, 'advanceRevision'),
    'Share-link mutations must remain outside the Notes search source');

$retention = (string) file_get_contents($moduleRoot . '/services/NotesRetentionService.php');
nativeNotesAssert(str_contains($retention, 'DELETE FROM notes WHERE id = :id AND is_deleted = 1 AND deleted_at < :cutoff')
    && !str_contains($retention, 'advanceRevision'),
    'Notes retention may physically purge only rows already excluded by soft deletion');



$shareController = (string) file_get_contents($moduleRoot . '/controllers/NoteShareController.php');
nativeNotesAssert(str_contains($shareController, "header('Cache-Control: no-store, max-age=0')"), 'shared-note no-store header contract is missing');
nativeNotesAssert(str_contains($shareController, "header('Referrer-Policy: no-referrer')"), 'shared-note referrer protection is missing');
nativeNotesAssert(str_contains($shareController, "'file_url'"), 'shared attachment URL is not prepared server-side');
nativeNotesAssert(str_contains($shareController, "render_template('@notes/shared_view'"), 'shared note controller does not use isolated view namespace');

echo "[OK] isolated native Notes module contract\n";
