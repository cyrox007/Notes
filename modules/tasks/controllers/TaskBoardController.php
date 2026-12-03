<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserModel;
use App\Services\TaskBoardService;
use App\Services\ListQuery;
use Core\Controller;
use Core\Request;
use Core\Router;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class TaskBoardController extends Controller
{
    public function index(Request $request): void
    {
        $userId = (int) $request->session('user_id', 0);
        $user = $userId > 0 ? UserModel::select()->where('id', '=', $userId)->first() : null;
        if (!$user) {
            http_response_code(401);
            return;
        }

        $service = new TaskBoardService();
        $selected = null;
        $tasks = [];
        $members = [];
        $activeUsers = [];
        $candidates = [];
        $pickerMore = ['create'=>false, 'members'=>false, 'assignees'=>false];
        $taskMore = [];
        $taskPages = [];
        foreach (['pending','studying','in_progress','review','completed','archive'] as $column) {
            $taskPages[$column] = ListQuery::pageNumber($request->get('task_page_' . $column, 1), TaskBoardService::TASK_PAGE_SIZE);
        }
        $stats = ['pending' => 0, 'in_progress' => 0, 'studying' => 0, 'review' => 0, 'completed' => 0];
        $operational = null;
        $page = filter_var($request->get('page', 1), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, TaskBoardService::BOARD_PAGE_SIZE)],
        ]) ?: 1;
        $boardUid = trim((string) $request->get('board', ''));
        $focusedTask = $request->get('task', '');
        if (!is_string($focusedTask) || ($focusedTask !== '' && ($boardUid === ''
            || preg_match('/^[a-f0-9]{32}$/D', $focusedTask) !== 1))) {
            http_response_code(404);
            echo 'Задача не найдена';
            return;
        }
        $flash = $request->session('task_boards_flash');
        $request->unsetSession('task_boards_flash');

        try {
            $boards = $service->listBoards($userId, $page);
            $hasNextPage = count($boards) > TaskBoardService::BOARD_PAGE_SIZE;
            if ($hasNextPage) {
                array_pop($boards);
            }
            $policies = $service->policySnapshot($userId);
            $canEditMembers = false;
            if ($boardUid !== '') {
                $selected = $service->boardForUser($userId, $boardUid);
                if ($focusedTask !== '') {
                    $tasks = $service->listTasks($userId, $boardUid, $focusedTask);
                    if ($tasks === []) {
                        throw new DomainException('Задача не найдена или недоступна', 404);
                    }
                    $taskPages = [];
                    $status = (string) ($tasks[0]['status'] ?? '');
                    if (empty($tasks[0]['archived_at']) && array_key_exists($status, $stats)) {
                        $stats[$status]++;
                    }
                } else {
                    $taskPageData = $service->listTaskPages($userId, $boardUid, $taskPages);
                    $tasks = $taskPageData['items'];
                    $stats = $taskPageData['counts'];
                    $taskMore = $taskPageData['has_more'];
                }
                $canEditMembers = !empty($selected['can_manage']) && ($selected['audience'] ?? null) === 'members';
                if ($canEditMembers) {
                    $candidates = $this->pickerPage($service->memberCandidates($userId, $boardUid, 1), $pickerMore['members']);
                }
                if (!empty($selected['can_write']) && !empty($policies['can_assign_tasks'])) {
                    $members = $this->pickerPage($service->members($userId, $boardUid, 1), $pickerMore['assignees']);
                }
                if (!empty($selected['can_manage'])) {
                    $operational = (new \Modules\Tasks\TaskBoardOperationalSummary(
                        \Core\DatabaseManager::getInstance()
                    ))->forBoard($userId, $boardUid);
                }
            }
            if (!empty($policies['can_create_shared_boards'])) {
                $activeUsers = $this->pickerPage($service->activeUsers(1, $userId), $pickerMore['create']);
            }
        } catch (DomainException $e) {
            if ($focusedTask !== '' && (int) $e->getCode() === 404) {
                http_response_code(404);
                echo 'Задача не найдена или недоступна';
                return;
            }
            if ((int) $e->getCode() === 404 && $boardUid !== '') {
                $request->setSession('task_boards_flash', ['type' => 'error', 'message' => $e->getMessage()]);
                Router::getInstance()->redirect('task_boards', 'name');
                return;
            }
            http_response_code($this->status($e, 403));
            echo $e->getMessage();
            return;
        } catch (Throwable $e) {
            error_log('Task boards page failed: ' . $e->getMessage());
            http_response_code(500);
            echo 'Не удалось открыть общие доски';
            return;
        }

        $this->render_template('@tasks/boards', [
            'user' => $user,
            'boards' => $boards,
            'boardsPage' => $page,
            'boardsHasNextPage' => $hasNextPage,
            'selectedBoard' => $selected,
            'boardTasks' => $tasks,
            'focusedTask' => $focusedTask,
            'boardMembers' => $members,
            'activeUsers' => $activeUsers,
            'boardCandidates' => $candidates,
            'pickerMore' => $pickerMore,
            'taskPages' => $taskPages,
            'taskMore' => $taskMore,
            'boardPolicies' => $policies,
            'boardStats' => $stats,
            'boardOperational' => $operational,
            'task_boards_flash' => is_array($flash) ? $flash : null,
        ]);
    }

    /** Страницы справочников; доступ проверяется при каждой дозагрузке. */
    public function picker(Request $request): void
    {
        try {
            $userId = $this->userId($request);
            $service = new TaskBoardService();
            $kind = (string) $request->get('kind', '');
            $uid = trim((string) $request->get('board', ''));
            $page = ListQuery::pageNumber($request->get('page', 1), TaskBoardService::PEOPLE_PAGE_SIZE);
            $policies = $service->policySnapshot($userId);
            if ($kind === 'create' && !empty($policies['can_create_shared_boards'])) {
                $rows = $service->activeUsers($page, $userId);
            } elseif ($kind === 'members' && $uid !== '') {
                $rows = $service->memberCandidates($userId, $uid, $page);
            } elseif ($kind === 'assignees' && $uid !== '' && !empty($policies['can_assign_tasks'])) {
                $board = $service->boardForUser($userId, $uid);
                if (empty($board['can_write'])) {
                    throw new DomainException('Назначение исполнителей недоступно', 403);
                }
                $rows = $service->members($userId, $uid, $page);
            } else {
                throw new DomainException('Справочник недоступен', 403);
            }
            $hasMore = false;
            $items = $this->pickerPage($rows, $hasMore);
            $this->responseJson(['success'=>true, 'items'=>$items, 'has_more'=>$hasMore,
                'next_page'=>$hasMore ? $page + 1 : null]);
        } catch (DomainException|InvalidArgumentException $e) {
            http_response_code($this->status($e, 422));
            $this->responseJson(['success'=>false, 'message'=>$e->getMessage()]);
        } catch (Throwable $e) {
            error_log('Не удалось загрузить справочник доски: ' . $e->getMessage());
            http_response_code(500);
            $this->responseJson(['success'=>false, 'message'=>'Не удалось загрузить справочник']);
        }
    }

    private function pickerPage(array $rows, bool &$hasMore): array
    {
        $hasMore = count($rows) > TaskBoardService::PEOPLE_PAGE_SIZE;
        if ($hasMore) array_pop($rows);
        return $rows;
    }

    public function createBoard(Request $request): void
    {
        try {
            $userId = $this->userId($request);
            $members = $request->post('member_ids', []);
            $uid = (new TaskBoardService())->createBoard(
                $userId,
                (string) $request->post('name', ''),
                (string) $request->post('audience', 'members'),
                is_array($members) ? $members : []
            );
            $this->flash($request, 'success', 'Общая доска создана');
            $this->redirectBoard($uid);
        } catch (InvalidArgumentException|DomainException $e) {
            $this->fail($request, $e, 'Не удалось создать доску');
        } catch (Throwable $e) {
            error_log('Task board creation failed: ' . $e->getMessage());
            $this->failMessage($request, 'Не удалось создать доску', 500);
        }
    }

    public function saveMembers(Request $request, string $uid): void
    {
        try {
            $members = $request->post('member_ids', []);
            $visible = $request->post('visible_member_ids', null);
            if ($request->post('paged_members', '') === '1') {
                if ($request->post('paged_members_complete', '') !== '1') {
                    throw new InvalidArgumentException('Получен неполный состав участников. Изменения не сохранены.');
                }
                $packed = $request->rawPost('member_selection', null);
                if ($packed !== null) {
                    $selection = is_string($packed) && strlen($packed) <= 1048576 ? json_decode($packed, true) : null;
                    if (!is_array($selection) || !is_array($selection['members'] ?? null) || !is_array($selection['visible'] ?? null)
                        || !array_is_list($selection['members']) || !array_is_list($selection['visible'])) {
                        throw new InvalidArgumentException('Некорректный состав участников');
                    }
                    $members = $selection['members'];
                    $visible = $selection['visible'];
                }
                $visible = is_array($visible) ? $visible : [];
            } else {
                $visible = null;
            }
            (new TaskBoardService())->replaceMembers(
                $this->userId($request),
                $uid,
                is_array($members) ? $members : [],
                $visible
            );
            $this->flash($request, 'success', 'Состав доски обновлён');
            $this->redirectBoard($uid);
        } catch (InvalidArgumentException|DomainException $e) {
            $this->fail($request, $e, 'Не удалось изменить состав доски', $uid);
        } catch (Throwable $e) {
            error_log('Task board members update failed: ' . $e->getMessage());
            $this->failMessage($request, 'Не удалось изменить состав доски', 500, $uid);
        }
    }

    public function createTask(Request $request, string $uid): void
    {
        try {
            $assignees = $request->post('assignee_ids', []);
            (new TaskBoardService())->createTask(
                $this->userId($request),
                $uid,
                (string) $request->post('title', ''),
                (string) $request->post('description', ''),
                (string) $request->post('status', 'pending'),
                (string) $request->post('priority', 'medium'),
                trim((string) $request->post('due_date', '')) ?: null,
                is_array($assignees) ? $assignees : []
            );
            $this->flash($request, 'success', 'Задача добавлена на доску');
            $this->redirectBoard($uid);
        } catch (InvalidArgumentException|DomainException $e) {
            $this->fail($request, $e, 'Не удалось создать задачу', $uid);
        } catch (Throwable $e) {
            error_log('Shared task creation failed: ' . $e->getMessage());
            $this->failMessage($request, 'Не удалось создать задачу', 500, $uid);
        }
    }

    public function updateTask(Request $request, string $uid): void
    {
        try {
            [$version, $commandId] = $this->commandIdentity($request);
            $post = $request->post();
            if (!is_array($post)) {
                throw new InvalidArgumentException('Некорректные данные задачи');
            }
            $changes = [];
            foreach (['title', 'description', 'status', 'priority', 'due_date', 'archived'] as $field) {
                if (array_key_exists($field, $post)) {
                    $changes[$field] = $post[$field];
                }
            }
            if (array_key_exists('assignee_ids', $post)) {
                if (!is_array($post['assignee_ids'])) {
                    throw new InvalidArgumentException('Некорректный список исполнителей');
                }
                $changes['assignee_ids'] = $post['assignee_ids'];
            }
            $action = array_key_exists('archived', $changes)
                ? ((string) $changes['archived'] === '1' ? 'board.task.archive' : 'board.task.restore')
                : (array_keys($changes) === ['status'] ? 'board.task.status' : 'board.task.update');
            $result = (new \App\Services\Tasks\TaskBoardVersionMutationService(
                \Core\DatabaseManager::getInstance()
            ))->mutate($this->userId($request), $uid, $version, $commandId, $action, $changes);
            $this->respondBoardMutation($request, $result);
        } catch (InvalidArgumentException|DomainException $error) {
            $this->fail($request, $error, 'Не удалось обновить задачу');
        } catch (Throwable $error) {
            error_log('Не удалось обновить общую задачу: ' . $error->getMessage());
            $this->failMessage($request, 'Не удалось обновить задачу', 500);
        }
    }

    public function deleteTask(Request $request, string $uid): void
    {
        $boardUid = trim((string) $request->post('board_uid', ''));
        try {
            [$version, $commandId] = $this->commandIdentity($request);
            $result = (new \App\Services\Tasks\TaskBoardVersionMutationService(
                \Core\DatabaseManager::getInstance()
            ))->mutate(
                $this->userId($request), $uid, $version, $commandId,
                'board.task.delete', ['delete' => '1']
            );
            $this->respondBoardMutation($request, $result);
        } catch (InvalidArgumentException|DomainException $error) {
            $this->fail($request, $error, 'Не удалось удалить задачу', $boardUid ?: null);
        } catch (Throwable $error) {
            error_log('Не удалось удалить общую задачу: ' . $error->getMessage());
            $this->failMessage($request, 'Не удалось удалить задачу', 500, $boardUid ?: null);
        }
    }

    /** @return array{0:int,1:string} */
    private function commandIdentity(Request $request): array
    {
        $version = trim((string) $request->post('expected_version', ''));
        $commandId = trim((string) $request->post('command_id', ''));
        if (preg_match('/^[1-9][0-9]*$/D', $version) !== 1 || $commandId === '') {
            throw new InvalidArgumentException('Требуются expected_version и command_id');
        }
        return [(int) $version, $commandId];
    }

    /** @param array<string,mixed> $result */
    private function respondBoardMutation(Request $request, array $result): void
    {
        if (($result['error'] ?? '') === 'version_conflict') {
            http_response_code(409);
            if ($this->expectsJson($request)) {
                $this->responseJson($result);
                return;
            }
            header('Content-Type: text/plain; charset=utf-8');
            echo (string) $result['message'];
            return;
        }
        if (($result['success'] ?? false) !== true) {
            throw new \RuntimeException('Непредусмотренный результат изменения задачи');
        }
        if ($this->expectsJson($request)) {
            $this->responseJson($result);
            return;
        }
        $this->flash($request, 'success', 'Задача обновлена');
        $this->redirectBoard((string) $result['board_uid']);
    }

    private function userId(Request $request): int
    {
        $userId = (int) $request->session('user_id', 0);
        if ($userId <= 0) {
            throw new DomainException('Требуется авторизация', 401);
        }
        return $userId;
    }

    private function expectsJson(Request $request): bool
    {
        return strtolower((string) $request->server('HTTP_X_REQUESTED_WITH', '')) === 'xmlhttprequest'
            || str_contains(strtolower((string) $request->server('HTTP_ACCEPT', '')), 'application/json');
    }

    private function status(Throwable $e, int $fallback): int
    {
        $code = (int) $e->getCode();
        return $code >= 400 && $code <= 599 ? $code : $fallback;
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $request->setSession('task_boards_flash', ['type' => $type, 'message' => $message]);
    }

    private function fail(Request $request, Throwable $e, string $fallback, ?string $boardUid = null): void
    {
        $message = trim($e->getMessage()) !== '' ? $e->getMessage() : $fallback;
        $this->failMessage($request, $message, $this->status($e, 422), $boardUid);
    }

    private function failMessage(Request $request, string $message, int $status, ?string $boardUid = null): void
    {
        if ($this->expectsJson($request)) {
            http_response_code($status);
            $this->responseJson(['success' => false, 'message' => $message]);
            return;
        }
        $this->flash($request, 'error', $message);
        $this->redirectBoard($boardUid);
    }

    private function redirectBoard(?string $boardUid): never
    {
        $router = Router::getInstance();
        $url = $router->getRoute('task_boards');
        if ($boardUid !== null && trim($boardUid) !== '') {
            $url .= '?board=' . rawurlencode($boardUid);
        }
        $router->redirect($url, 'url');
    }
}
