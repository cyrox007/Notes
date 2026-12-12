<?php

declare(strict_types=1);

namespace Core;

/** Проверяет ключ на явно запрошенную область, но не заменяет проверку объекта, квоту и аудит. */
interface ScopedApiTokenProvider
{
    public const CAPABILITY = 'platform.api-token-authentication';
    public const SCOPE_WORKSPACES_READ = 'workspaces.read';
    public const SCOPE_WORKSPACES_ARCHIVE = 'workspaces.archive';
    public const SCOPE_WORKSPACES_RESTORE_ARCHIVE = 'workspaces.restore_archive';
    public const SCOPE_WORKSPACES_CREATE = 'workspaces.create';
    public const SCOPE_WORKSPACES_MEMBERS_WRITE = 'workspaces.members.write';
    public const SCOPE_NOTES_METADATA_READ = 'notes.metadata.read';
    public const SCOPE_BOARDS_METADATA_READ = 'boards.metadata.read';
    public const SCOPE_CALENDAR_METADATA_READ = 'calendar.metadata.read';
    public const SCOPE_AUTO_METADATA_READ = 'auto.metadata.read';
    public const SCOPE_FILES_METADATA_READ = 'files.metadata.read';

    /** @return array{user_id:int,scope:string,token_id:int}|null */
    public function authenticate(string $authorization, string $neededScope): ?array;
}
