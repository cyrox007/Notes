<?php
declare(strict_types=1);

namespace Modules\Boards\Controllers;

use Core\Request;
use Core\ScopedApiRead;
use Core\ScopedApiTokenProvider;
use Core\UserActionLog;
use DomainException;
use InvalidArgumentException;
use Modules\Boards\Services\BoardMetadataService;

final class BoardApiController
{
    public function index(Request $request): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request): array {
            $state = $request->get('state', 'active');
            $query = $request->get('q', '');
            $page = filter_var($request->get('page', '1'), FILTER_VALIDATE_INT);
            if (!is_string($state) || !is_string($query) || $page === false) throw new InvalidArgumentException('Некорректный фильтр');
            return $service->listing($actor, $state, $query, $page);
        });
    }

    public function invitations(Request $request): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request): array {
            $page = filter_var($request->get('page', '1'), FILTER_VALIDATE_INT);
            if ($page === false) throw new InvalidArgumentException('Некорректная страница');
            return $service->invitations($actor, $page);
        });
    }

    public function fileTargets(Request $request): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request): array {
            $query = $request->get('q','');
            if (!is_string($query)) throw new InvalidArgumentException('Некорректный поиск файла');
            return $service->fileTargets($actor,$query);
        });
    }

    public function show(Request $request, string $uid): void
    {
        $this->respond($request, static fn (BoardMetadataService $service, int $actor): array => $service->show($actor, $uid));
    }

    public function readExternal(Request $request, string $uid): void
    {
        ScopedApiRead::run($request, ScopedApiTokenProvider::SCOPE_BOARDS_METADATA_READ, static function (int $actor) use ($uid): array {
            $board = (new BoardMetadataService())->resolveCalendarLinkTarget($actor, $uid);
            return ['uid' => $board['uid'], 'title' => $board['title']];
        });
    }

    public function resourceTargets(Request $request): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request): array {
            $kind = $request->get('kind',null);
            $query = $request->get('q','');
            if (!is_string($kind) || !is_string($query)) throw new InvalidArgumentException('Некорректный поиск ресурса');
            return $service->resourceTargets($actor,$kind,$query);
        });
    }

    public function sync(Request $request, string $uid): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request,$uid): array {
            $body = $request->rawJson();
            if (!is_array($body) || count($body) !== 2 || !array_key_exists('cursor',$body)
                || ($body['cursor'] !== null && !is_array($body['cursor'])) || !is_array($body['selection'] ?? null)) {
                throw new InvalidArgumentException('Некорректное состояние присутствия');
            }
            return $service->sync($actor,$uid,$body['cursor'],$body['selection']);
        });
    }

    public function discussions(Request $request, string $uid): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request,$uid): array {
            $thread = $request->get('thread',null);
            $page = filter_var($request->get('page','1'),FILTER_VALIDATE_INT);
            if (($thread !== null && !is_string($thread)) || $page === false) throw new InvalidArgumentException('Некорректный фильтр обсуждений');
            return $service->discussions($actor,$uid,$thread,$page);
        });
    }

    public function history(Request $request, string $uid): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request,$uid): array {
            $value = $request->get('before',null);
            $before = $value === null ? null : filter_var($value,FILTER_VALIDATE_INT);
            if ($before === false) throw new InvalidArgumentException('Некорректная страница истории');
            return $service->history($actor,$uid,$before);
        });
    }

    public function export(Request $request, string $uid): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request,$uid): array {
            $format = $request->get('format',null);
            if (!is_string($format)) throw new InvalidArgumentException('Требуется формат экспорта');
            $result = $service->forExport($actor,$uid,$format);
            UserActionLog::emit($actor,'boards.export.requested','boards','http','success',200,
                ['board_uid'=>$uid,'format'=>$format]);
            return $result;
        });
    }

    public function previewImport(Request $request): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request): array {
            $data = $request->rawJson();
            if (!is_array($data) || array_keys($data) !== ['backup'] || !is_array($data['backup'])) {
                throw new InvalidArgumentException('Требуется файл копии доски');
            }
            return $service->previewImport($actor,$data['backup']);
        });
    }

    public function command(Request $request, string $uid): void
    {
        $this->respond($request, static function (BoardMetadataService $service, int $actor) use ($request, $uid): array {
            $body = $request->rawJson();
            if (!is_array($body) || !is_string($body['action'] ?? null) || !is_string($body['command_id'] ?? null)) {
                throw new InvalidArgumentException('Некорректная команда');
            }
            $action = $body['action'];
            $expected = match ($action) {
                'create' => ['title'],
                'import_board' => ['backup','expected_hash'],
                'rename' => ['expected_version','title'],
                'object_save' => ['expected_version','object'],
                'object_batch' => ['expected_version','objects'],
                'object_patch' => ['expected_version','objects','remove_uids'],
                'object_remove' => ['expected_version','object_uid'],
                'duplicate' => ['expected_version','copy_uid'],
                'checkpoint_create' => ['expected_version'],
                'checkpoint_copy' => ['expected_version','copy_uid','checkpoint_version'],
                'archive','restore','delete' => ['expected_version'],
                'invite' => ['expected_version','subject','role'],
                'accept' => ['expected_version','invitation'],
                'revoke_invitation','revoke_member' => ['expected_version','subject'],
                'thread_open' => ['expected_version','thread_uid','anchor_uid','comment'],
                'thread_reply' => ['expected_version','thread_uid','comment'],
                'thread_resolve','thread_reopen' => ['expected_version','thread_uid'],
                default => throw new InvalidArgumentException('Неизвестная команда'),
            };
            $keys = ['action','command_id',...$expected];
            if (count($body) !== count($keys) || array_diff($keys, array_keys($body))
                || (in_array('expected_version', $expected, true) && !is_int($body['expected_version']))
                || (in_array('title', $expected, true) && !is_string($body['title']))
                || (in_array('backup', $expected, true) && !is_array($body['backup']))
                || (in_array('expected_hash', $expected, true) && !is_string($body['expected_hash']))
                || (in_array('copy_uid', $expected, true) && !is_string($body['copy_uid']))
                || (in_array('checkpoint_version', $expected, true) && !is_int($body['checkpoint_version']))
                || (in_array('subject', $expected, true) && !is_int($body['subject']))
                || (in_array('role', $expected, true) && !is_string($body['role']))
                || (in_array('object', $expected, true) && !is_array($body['object']))
                || (in_array('objects', $expected, true) && !is_array($body['objects']))
                || (in_array('remove_uids', $expected, true) && !is_array($body['remove_uids']))
                || (in_array('object_uid', $expected, true) && !is_string($body['object_uid']))
                || (in_array('thread_uid', $expected, true) && !is_string($body['thread_uid']))
                || (in_array('anchor_uid', $expected, true) && !is_string($body['anchor_uid']))
                || (in_array('comment', $expected, true) && !is_string($body['comment']))
                || (in_array('invitation', $expected, true) && !is_string($body['invitation']))) {
                throw new InvalidArgumentException('Некорректные поля команды');
            }
            return $service->change($actor, $uid, $action, $body['command_id'],
                $body['expected_version'] ?? null, $body['title'] ?? null, $body['copy_uid'] ?? null,
                $body['subject'] ?? null, $body['role'] ?? null, $body['invitation'] ?? null,
                $body['object'] ?? null, $body['object_uid'] ?? null, $body['objects'] ?? null, $body['remove_uids'] ?? null,
                $body['thread_uid'] ?? null,$body['anchor_uid'] ?? null,$body['comment'] ?? null,$body['checkpoint_version'] ?? null,$body['backup'] ?? null,$body['expected_hash'] ?? null);
        });
    }

    private function respond(Request $request, callable $operation): void
    {
        try {
            $result = $operation(new BoardMetadataService(), (int) $request->session('user_id'));
            $status = ($result['error'] ?? '') === 'version_conflict' ? 409 : 200;
        } catch (InvalidArgumentException $e) {
            $status = 422;
            $result = ['error'=>'invalid_command','message'=>$e->getMessage()];
        } catch (DomainException $e) {
            $status = (int) $e->getCode();
            $result = ['error'=>match ($status) {
                401 => 'authentication_required', 403 => 'forbidden', 404 => 'not_found',
                409 => 'board_conflict', default => throw $e,
            }];
            if ($status === 409) $result['message'] = $e->getMessage();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
