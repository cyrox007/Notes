<?php

declare(strict_types=1);

namespace Modules\Auto\Controllers;

use App\Services\PermissionService;
use Core\Controller;
use Core\DatabaseManager;
use Core\Request;
use Core\ScopedApiRead;
use Core\ScopedApiTokenProvider;
use DomainException;
use InvalidArgumentException;
use Modules\Auto\Services\FuelJournalService;
use Modules\Auto\Services\MaintenanceJournalService;
use Modules\Auto\Services\JournalLinkService;
use Modules\Auto\Services\VehicleService;
use Modules\Auto\Services\VehicleReportService;
use Modules\Auto\Services\VehicleTransferService;
use Throwable;

final class VehicleController extends Controller
{
    public function page(Request $request): void
    {
        header('Cache-Control: no-store');
        if (!(new PermissionService())->hasPermission((int) $request->session('user_id'), 'auto.use')) {
            http_response_code(403);
            echo 'Нет доступа к автомобильному журналу';
            return;
        }
        $this->render_template('@auto/index', []);
    }

    public function listing(Request $request): void
    {
        $this->respond($request, function (VehicleService $service, int $actor) use ($request): array {
            $filter = $request->get('archived', '0');
            if (!in_array($filter, ['0','1'], true)) throw new InvalidArgumentException('Некорректный фильтр');
            return $service->listing($actor, $filter === '1', $this->cursor($request));
        });
    }

    public function show(Request $request, string $uid): void
    {
        $this->respond($request, fn (VehicleService $service, int $actor): array =>
            $service->show($actor, $uid, $this->cursor($request)));
    }

    public function readExternal(Request $request, string $uid): void
    {
        ScopedApiRead::run($request, ScopedApiTokenProvider::SCOPE_AUTO_METADATA_READ, static fn (int $actor): array =>
            (new VehicleService(DatabaseManager::getInstance()))->readVehicleMetadata($actor, $uid));
    }

    public function command(Request $request, string $uid): void
    {
        $this->respond($request, static function (VehicleService $service, int $actor) use ($request, $uid): array {
            $body = $request->rawJson();
            if (!is_array($body) || array_is_list($body)) throw new InvalidArgumentException('Нужна команда JSON');
            return in_array($body['action'] ?? null,['correct_refuel','correct_maintenance','replace_odometer'],true)
                ? $service->changeOdometer($actor,$uid,$body) : $service->command($actor,$uid,$body);
        });
    }

    public function odometerHistory(Request $request, string $uid): void
    {
        $this->respond($request, fn (VehicleService $service, int $actor): array =>
            $service->odometerHistory($actor,$uid,$this->cursor($request)));
    }

    public function fuel(Request $request, string $uid): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid): array {
            $system = $request->get('system');
            $before = $request->get('before');
            if ($system !== null && !is_string($system) || $before !== null && !is_string($before)) {
                throw new InvalidArgumentException('Некорректный фильтр заправок');
            }
            return (new FuelJournalService(DatabaseManager::getInstance()))->listing($actor,$uid,$system,$before);
        });
    }

    public function fuelCommand(Request $request, string $uid): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid): array {
            $body = $request->rawJson();
            if (!is_array($body) || array_is_list($body)) throw new InvalidArgumentException('Нужна команда JSON');
            return (new FuelJournalService(DatabaseManager::getInstance()))->change($actor,$uid,$body);
        });
    }

    public function maintenance(Request $request, string $uid): void
    {
        $this->respond($request, fn (VehicleService $unused, int $actor): array =>
            (new MaintenanceJournalService(DatabaseManager::getInstance()))->listing($actor, $uid, $this->cursor($request)));
    }

    public function maintenanceCommand(Request $request, string $uid): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid): array {
            $body = $request->rawJson();
            if (!is_array($body) || array_is_list($body)) throw new InvalidArgumentException('Нужна команда JSON');
            return (new MaintenanceJournalService(DatabaseManager::getInstance()))->record($actor, $uid, $body);
        });
    }

    public function maintenanceLinks(Request $request, string $uid, string $entry): void
    {
        $this->journalLinks($request,$uid,$entry,false);
    }

    public function refuelLinks(Request $request, string $uid, string $entry): void
    {
        $this->journalLinks($request,$uid,$entry,true);
    }

    private function journalLinks(Request $request,string $uid,string $entry,bool $refuel): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid, $entry, $refuel): array {
            $kind = $request->get('kind');
            $query = $request->get('q', '');
            if (($kind !== null && !is_string($kind)) || !is_string($query)) {
                throw new InvalidArgumentException('Некорректный фильтр связей');
            }
            return (new JournalLinkService(DatabaseManager::getInstance(),refuel:$refuel))->listing($actor, $uid, $entry, $kind, $query);
        });
    }

    public function maintenanceLinkCommand(Request $request, string $uid, string $entry): void
    {
        $this->journalLinkCommand($request,$uid,$entry,false);
    }

    public function refuelLinkCommand(Request $request, string $uid, string $entry): void
    {
        $this->journalLinkCommand($request,$uid,$entry,true);
    }

    private function journalLinkCommand(Request $request,string $uid,string $entry,bool $refuel): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid, $entry, $refuel): array {
            $body = $request->rawJson();
            if (!is_array($body) || array_is_list($body)) throw new InvalidArgumentException('Нужна команда JSON');
            return (new JournalLinkService(DatabaseManager::getInstance(),refuel:$refuel))->change($actor, $uid, $entry, $body);
        });
    }

    public function report(Request $request, string $uid): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request, $uid): array {
            $from = $request->get('from');
            $to = $request->get('to');
            if (($from !== null && !is_string($from)) || ($to !== null && !is_string($to))) {
                throw new InvalidArgumentException('Некорректный диапазон отчёта');
            }
            return (new VehicleReportService(DatabaseManager::getInstance()))->listing($actor,$uid,$from,$to);
        });
    }

    public function transferExport(Request $request, string $uid): void
    {
        $this->respond($request, static fn (VehicleService $unused, int $actor): array =>
            ['bundle'=>(new VehicleTransferService(DatabaseManager::getInstance()))->export($actor,$uid)]);
    }

    public function transferImport(Request $request): void
    {
        $this->respond($request, static function (VehicleService $unused, int $actor) use ($request): array {
            $input = $request->rawJson();
            $mode = $input['mode'] ?? null;
            $contents = $input['contents'] ?? null;
            $hash = $input['sha256'] ?? null;
            if (!is_string($contents) || !in_array($mode, ['preview','apply'], true)
                || ($mode === 'apply' && !is_string($hash))) {
                throw new InvalidArgumentException('Укажите корректный файл или выполните его проверку');
            }
            $service = new VehicleTransferService(DatabaseManager::getInstance());
            return $mode === 'preview' ? $service->preview($actor,$contents) : $service->import($actor,$contents,$hash);
        });
    }

    private function cursor(Request $request): int
    {
        $cursor = filter_var($request->get('before', '0'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if ($cursor === false) throw new InvalidArgumentException('Некорректная страница');
        return $cursor;
    }

    private function respond(Request $request, callable $operation): void
    {
        $status = 200;
        try {
            $result = ['status'=>'ok'] + $operation(new VehicleService(DatabaseManager::getInstance()),
                (int) $request->session('user_id'));
        } catch (InvalidArgumentException $error) {
            $status = 422;
            $result = ['status'=>'error','message'=>$error->getMessage()];
        } catch (DomainException $error) {
            $status = in_array($error->getCode(), [401,403,404,409], true) ? $error->getCode() : 409;
            $result = ['status'=>'error','message'=>$error->getMessage()];
        } catch (Throwable $error) {
            $status = 500;
            error_log('Ошибка автомобильного журнала: ' . $error::class);
            $result = ['status'=>'error','message'=>'Не удалось выполнить операцию с машиной'];
        }
        http_response_code($status);
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
