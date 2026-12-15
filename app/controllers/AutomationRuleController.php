<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AutomationRuleService;
use Core\Controller;
use Core\DatabaseManager;
use Core\ModuleRuntimeLoader;
use Core\Request;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class AutomationRuleController extends Controller
{
    public function index(Request $request): void
    {
        $this->handle($request, static function (AutomationRuleService $service, int $actor) use ($request): array {
            $kind = $request->get('choices');
            if ($kind !== null) {
                $query = $request->get('q') ?? '';
                $offset = $request->get('offset') ?? '0';
                $parent = $request->get('parent');
                if (!is_string($kind) || !is_string($query) || !is_string($offset)
                    || !ctype_digit($offset) || strlen($offset)>6 || ($parent !== null && !is_string($parent))) {
                    throw new InvalidArgumentException('Некорректный запрос подбора');
                }
                return $service->choices($actor,$kind,trim($query),(int)$offset,$parent);
            }
            $before = $request->get('before');
            if ($before !== null && (!is_string($before) || !ctype_digit($before)
                || strlen($before) > 10 || (int) $before < 1 || (int) $before > 4294967295)) {
                throw new InvalidArgumentException('Некорректный курсор списка');
            }
            return $service->listing($actor, $before === null ? null : (int) $before);
        });
    }

    public function create(Request $request): void
    {
        $this->handle($request, static function (AutomationRuleService $service, int $actor) use ($request): array {
            $input = $request->json();
            if (!is_array($input) || array_is_list($input)) {
                throw new InvalidArgumentException('Ожидается JSON-объект правила');
            }
            return ['rule' => $service->create($actor, $input)];
        }, 201);
    }

    public function check(Request $request, int $ruleId): void
    {
        $this->handle($request, static fn (AutomationRuleService $service, int $actor): array =>
            ['rule' => $service->check($actor, $ruleId)]);
    }

    public function preview(Request $request, int $ruleId): void
    {
        $this->handle($request, static function (AutomationRuleService $service, int $actor) use ($request, $ruleId): array {
            $raw = $request->get('event_id');
            $eventId = $raw === null ? null : (is_string($raw) && ctype_digit($raw)
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
            if ($eventId === false) {
                throw new InvalidArgumentException('Некорректный ID напоминания');
            }
            return ['preview' => $service->preview($actor, $ruleId, $eventId)];
        });
    }

    public function history(Request $request, int $ruleId): void
    {
        $this->handle($request, fn (AutomationRuleService $service, int $actor): array =>
            $service->history($actor, $ruleId, $this->journalCursor($request)));
    }

    private function journalCursor(Request $request): ?int
    {
        $before = $request->get('before');
        $cursor = $before === null ? null : (is_string($before) && ctype_digit($before)
            ? filter_var($before, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false);
        if ($cursor === false) {
            throw new InvalidArgumentException('Некорректный курсор журнала');
        }
        return $cursor;
    }

    public function operations(Request $request, int $ruleId): void
    {
        $this->handle($request, fn (AutomationRuleService $service, int $actor): array =>
            $service->operations($actor, $ruleId, $this->journalCursor($request)));
    }

    public function disable(Request $request, int $ruleId): void
    {
        $this->handle($request, static fn (AutomationRuleService $service, int $actor): array =>
            ['rule' => $service->disable($actor, $ruleId)]);
    }

    private function handle(Request $request, callable $operation, int $status = 200): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $service = new AutomationRuleService(DatabaseManager::getInstance(), ModuleRuntimeLoader::getInstance());
            $result = $operation($service, (int) $request->session('user_id', 0));
            http_response_code($status);
            $this->responseJson(['status' => 'ok', ...$result]);
        } catch (DomainException $error) {
            http_response_code($error->getCode());
            $this->responseJson(['status' => 'error', 'message' => $error->getMessage()]);
        } catch (InvalidArgumentException $error) {
            http_response_code($request->jsonError() === 'json_body_too_large' ? 413 : 422);
            $this->responseJson(['status' => 'error', 'message' => $error->getMessage()]);
        } catch (Throwable $error) {
            error_log('Ошибка API правил автоматизации: ' . $error::class);
            http_response_code(500);
            $this->responseJson(['status' => 'error', 'message' => 'Не удалось обработать правило автоматизации']);
        }
    }
}
