<?php
declare(strict_types=1);

namespace Modules\Boards\Controllers;

use App\Services\PermissionService;
use Core\Controller;
use Core\Request;

final class BoardPageController extends Controller
{
    public function index(Request $request): void
    {
        header('Cache-Control: no-store');
        if (!(new PermissionService())->hasPermission((int) $request->session('user_id'), 'boards.use')) {
            http_response_code(403);
            echo 'Недостаточно прав для работы с досками';
            return;
        }
        $this->render_template('@boards/index', ['viewer_id'=>(int) $request->session('user_id')]);
    }
}
