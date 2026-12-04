<?php

declare(strict_types=1);

namespace Core;

/** Квота и аудит после успешной проверки ключа; не заменяют права ресурса. */
interface ApiTokenTrafficProvider
{
    public const CAPABILITY = 'platform.api-token-traffic';

    /** @return array{allowed:bool,retry_after:int,limit:int} */
    public function consume(int $tokenId, string $action, ?int $timestamp = null): array;

    public function record(int $tokenId, int $userId, string $action, int $status): void;
}
