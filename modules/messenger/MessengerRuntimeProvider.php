<?php

declare(strict_types=1);

namespace Modules\Messenger;

use App\Controllers\MessagerController;
use App\Controllers\MessengerRealtimeController;
use App\Controllers\MessengerE2eeRelayController;
use App\Controllers\MessengerE2eeMediaController;
use App\Controllers\MessengerE2eeAssetsController;
use App\Services\MessengerE2eeSdkPolicy;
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
            ->add('POST', '/e2ee/dialogs', [MessengerE2eeRelayController::class, 'createDialog'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_create_dialog')
            ->add('POST', '/e2ee/groups', [MessengerE2eeRelayController::class, 'createGroup'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_create_group')
            ->add('GET', '/e2ee/participants', [MessengerE2eeRelayController::class, 'participants'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_participants')
            ->add('GET', '/e2ee/client/{str:filename}.mjs', [MessengerE2eeAssetsController::class, 'client'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_client_asset')
            ->add('GET', '/e2ee/sdk/' . MessengerE2eeSdkPolicy::VERSION . '/index.mjs', [MessengerE2eeAssetsController::class, 'sdk'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_sdk_asset')
            ->add('GET', '/e2ee/sdk/' . MessengerE2eeSdkPolicy::VERSION . '/pkg/matrix_sdk_crypto_wasm_bg.{str:extension}', [MessengerE2eeAssetsController::class, 'sdkPackage'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_sdk_package_asset')
            ->add('GET', '/e2ee/devices', [MessengerE2eeRelayController::class, 'devices'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_devices')
            ->add('POST', '/e2ee/devices', [MessengerE2eeRelayController::class, 'register'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_register')
            ->add('POST', '/e2ee/prekeys', [MessengerE2eeRelayController::class, 'prekeys'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_prekeys')
            ->add('POST', '/e2ee/claim', [MessengerE2eeRelayController::class, 'claim'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_claim')
            ->add('POST', '/e2ee/send', [MessengerE2eeRelayController::class, 'send'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_send')
            ->add('POST', '/e2ee/room-events', [MessengerE2eeRelayController::class, 'sendRoomEvent'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_room_send')
            ->add('GET', '/e2ee/room-events', [MessengerE2eeRelayController::class, 'roomEvents'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_room_events')
            ->add('POST', '/e2ee/upload', [MessengerE2eeMediaController::class, 'upload'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class, UploadRateLimit::class, EnforceMessengerUploadPolicy::class], 'messenger_e2ee_upload')
            ->add('GET', '/e2ee/media/{str:uid}', [MessengerE2eeMediaController::class, 'download'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_media')
            ->add('GET', '/e2ee/inbox', [MessengerE2eeRelayController::class, 'inbox'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_e2ee_inbox')
            ->add('POST', '/e2ee/ack', [MessengerE2eeRelayController::class, 'acknowledge'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_ack')
            ->add('POST', '/e2ee/revoke', [MessengerE2eeRelayController::class, 'revoke'], [LoginRequared::class, RequireMessengerUse::class, CSRFMiddleware::class], 'messenger_e2ee_revoke')
            ->add('GET', '/media/{str:uid}', [MessagerController::class, 'media'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_media')
            ->add('GET', '/group-avatar/{str:uid}', [MessengerGroupController::class, 'avatar'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_group_avatar')
            ->add('POST', '/group-avatar/{str:uid}', [MessengerGroupController::class, 'uploadAvatar'], [LoginRequared::class, RequireMessengerUse::class, UploadRateLimit::class], 'messenger_group_avatar_upload')
            ->add('POST', '/group-avatar/{str:uid}/delete', [MessengerGroupController::class, 'removeAvatar'], [LoginRequared::class, RequireMessengerUse::class], 'messenger_group_avatar_delete')
            ->endGroup();
    }
}
