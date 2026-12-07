<?php

declare(strict_types=1);

namespace Modules\Workspaces;

use App\Services\PermissionService;
use Core\Controller;
use Core\DatabaseManager;
use Core\Request;

final class WorkspacePageController extends Controller
{
    public function index(Request $request): void
    {
        header('Cache-Control: no-store');
        $actor = (int) $request->session('user_id', 0);
        if (!(new PermissionService())->hasPermission($actor, 'workspaces.use')) {
            http_response_code(403);
            echo 'Недостаточно прав для работы с пространствами';
            return;
        }
        $user = DatabaseManager::getInstance()->fetchOne(
            'SELECT id, uid, username, firstname, lastname, avatar FROM users WHERE id=:id LIMIT 1', [':id' => $actor]
        );
        $uid = $request->get('workspace');
        $this->render_template('@workspaces/index', [
            'user' => $user ?? [],
            'initial_workspace_uid' => is_string($uid) && preg_match('/^[a-f0-9]{32}$/D', $uid) === 1 ? $uid : '',
        ]);
    }
}
