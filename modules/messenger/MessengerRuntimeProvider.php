<?php

declare(strict_types=1);

namespace Modules\Messenger;

use App\Controllers\MessagerController;
use App\Controllers\MessengerRealtimeController;
use App\Controllers\MessengerGroupController;
use App\Controllers\MessengerVoiceController;
use App\Controllers\MessengerCallController;
use App\Controllers\MessengerWorkspaceController;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\EnforceMessengerUploadPolicy;
use App\Middlewares\LoginRequared;
use App\Middlewares\RequireMessengerUse;
use App\Middlewares\UploadRateLimit;
use Core\ModuleRuntimeLoader;
use Core\ModuleRuntimeProvider;
use Core\Router;

final class MessengerRuntimeProvider implements ModuleRuntimeProvider
{
    private MessengerCapability $capability;

    public function __construct()
    {
        $this->capability = new MessengerCapability();
    }

    public function moduleId(): string
    {
        return 'messenger';
    }

    public function boot(): void
    {
        // Module-owned HTTP and WebSocket classes are loaded explicitly by runtime.php.
    }

    /** @return array<string,object> */
    public function capabilities(): array
    {
        return ['workspace.messenger' => $this->capability];
    }

    public function registerRoutes(Router $router): void
    {
        $capabilities = ModuleRuntimeLoader::getInstance()->capabilities();

        $router->group('/messenger')
            ->add('GET', '/', [MessagerController::class, 'index'], [LoginRequared::class, RequireMessengerUse::class], 'messenger')
            ->add('GET', '/contacts', [MessagerController::class, 'contacts'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_contacts')
            ->add('POST', '/socket-ticket', [MessagerController::class, 'socketTicket'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_socket_ticket')
            ->add('GET', '/realtime/poll', [MessengerRealtimeController::class, 'poll'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_realtime_poll')
            ->add('POST', '/realtime/action', [MessengerRealtimeController::class, 'action'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_realtime_action')
            ->add('POST', '/upload', [MessagerController::class, 'uploadFile'], [LoginRequared::class, RequireMessengerUse::class, UploadRateLimit::class, EnforceMessengerUploadPolicy::class], 'messenger_upload')
            ->add('POST', '/recorded/{str:uid}/send', [MessengerVoiceController::class, 'sendRecorded'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_recorded_send')
            ->add('GET', '/calls', [MessengerCallController::class, 'poll'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_calls')
            ->add('POST', '/calls', [MessengerCallController::class, 'signal'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_call_signal')
            ->add('POST', '/voice-upload', [MessengerVoiceController::class, 'upload'], [LoginRequared::class, RequireMessengerUse::class, UploadRateLimit::class, EnforceMessengerUploadPolicy::class], 'messenger_voice_upload');

        if ($capabilities->has('workspace.notes')) {
            $router->add('POST', '/workspace/note', [MessengerWorkspaceController::class, 'createNote'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_workspace_note');
        }

        if ($capabilities->has('workspace.tasks')) {
            $router->add('POST', '/workspace/task', [MessengerWorkspaceController::class, 'createTask'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_workspace_task');
        }

        if ($capabilities->has('workspace.files')) {
            $router
                ->add('GET', '/workspace/files', [MessengerWorkspaceController::class, 'files'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_workspace_files')
                ->add('POST', '/workspace/file-attachment', [MessengerWorkspaceController::class, 'attachFile'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_workspace_file_attachment')
                ->add('POST', '/workspace/file-link', [MessengerWorkspaceController::class, 'shareFile'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_workspace_file_link');
        }

        $router
            ->add('GET', '/media/{str:uid}', [MessagerController::class, 'media'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_media')
            ->add('GET', '/group-avatar/{str:uid}', [MessengerGroupController::class, 'avatar'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_group_avatar')
            ->add('POST', '/group-avatar/{str:uid}', [MessengerGroupController::class, 'uploadAvatar'], [LoginRequared::class, RequireMessengerUse::class, UploadRateLimit::class], 'messenger_group_avatar_upload')
            ->add('POST', '/group-avatar/{str:uid}/delete', [MessengerGroupController::class, 'removeAvatar'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_group_avatar_delete')
            ->endGroup();
    }
}
