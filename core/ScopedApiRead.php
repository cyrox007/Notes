<?php

declare(strict_types=1);

namespace Core;

use DomainException;
use InvalidArgumentException;
use PDOException;

/** Bearer, квота и журнал общие; переданный модуль сам проверяет доступ к своему объекту. */
final class ScopedApiRead
{
    /** @param callable(int):array<string,mixed> $read */
    public static function run(Request $request, string $scope, callable $read): void
    {
        self::runScoped($request, $scope, $read, false);
    }

    /** @param callable(int):array<string,mixed> $command */
    public static function runCommand(Request $request, string $scope, callable $command, int $successStatus = 200): void
    {
        self::runScoped($request, $scope, $command, true, $successStatus);
    }

    private static function runScoped(Request $request, string $scope, callable $operation, bool $command, int $successStatus = 200): void
    {
        try {
            self::runWithProviders($request, $scope, $operation, $command, $successStatus);
        } catch (PDOException) {
            ServiceLog::emit($command ? 'api.scoped_command.database_unavailable' : 'api.scoped_read.database_unavailable',
                'error', $command ? 'scoped-api-command' : 'scoped-api-read', ['scope' => $scope]);
            self::respond(['error' => 'service_unavailable'], 503);
        }
    }

    /** @param callable(int):array<string,mixed> $operation */
    private static function runWithProviders(Request $request, string $scope, callable $operation, bool $command, int $successStatus = 200): void
    {
        $authorization = $request->server('HTTP_AUTHORIZATION', '');
        $authorization = is_string($authorization) ? trim($authorization) : '';
        if ($authorization === '') {
            self::respond(['error' => 'unauthorized'], 401);
            return;
        }

        $registry = ModuleRuntimeLoader::isBooted() ? ModuleRuntimeLoader::getInstance()->capabilities() : null;
        if ($registry === null || !$registry->has(ScopedApiTokenProvider::CAPABILITY)
            || !$registry->has(ApiTokenTrafficProvider::CAPABILITY)) {
            self::respond(['error' => 'service_unavailable'], 503);
            return;
        }

        $tokens = $registry->require(ScopedApiTokenProvider::CAPABILITY, ScopedApiTokenProvider::class);
        $principal = $tokens->authenticate($authorization, $scope);
        if ($principal === null) {
            self::respond(['error' => 'invalid_token'], 401);
            return;
        }

        $traffic = $registry->require(ApiTokenTrafficProvider::CAPABILITY, ApiTokenTrafficProvider::class);
        $tokenId = $principal['token_id'];
        $actor = $principal['user_id'];
        $quota = $traffic->consume($tokenId, $scope);
        if (!$quota['allowed']) {
            $traffic->record($tokenId, $actor, $scope, 429);
            header('Retry-After: ' . $quota['retry_after']);
            self::respond(['error' => 'rate_limited', 'message' => 'Превышен лимит обращений'], 429);
            return;
        }

        try {
            $result = ['api_version' => 'v1'] + $operation($actor);
            $status = match (true) {
                $command && ($result['error'] ?? null) === 'version_conflict' => 409,
                $command && ($result['replayed'] ?? false) === true => 200,
                default => $successStatus,
            };
        } catch (InvalidArgumentException $error) {
            $status = 422;
            $result = ['error' => $command ? 'invalid_command' : 'invalid_parameter', 'message' => $error->getMessage()];
        } catch (DomainException $error) {
            $status = $error->getCode();
            $result = ['error' => match ($status) {
                401 => 'unauthorized',
                403 => 'forbidden',
                404 => 'not_found',
                409 => $command ? 'state_conflict' : throw $error,
                default => throw $error,
            }];
        }

        $traffic->record($tokenId, $actor, $scope, $status);
        self::respond($result, $status);
    }

    /** @param array<string,mixed> $result */
    private static function respond(array $result, int $status): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
