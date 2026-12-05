<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserModel;
use App\Services\WorkspaceHomeSummary;
use Core\Controller;
use Core\ModuleRuntimeLoader;
use Core\Request;
use Core\WorkspaceSearchService;
use InvalidArgumentException;

class MainController extends Controller
{
    public function search(Request $request): void
    {
        header('Cache-Control: no-store');
        $query = $request->get('q', '');
        $module = $request->get('module', '');
        $sort = $request->get('sort', 'module');
        $page = $request->get('page', '1');
        $result = null;
        $error = false;

        // Request::get escapes HTML; restore literal input for matching. The view escapes all output.
        $query = is_string($query) ? trim(htmlspecialchars_decode($query, ENT_QUOTES)) : null;
        try {
            if ($query === null || !is_string($module) || !is_string($sort)
                || !is_string($page) || preg_match('/^[1-9][0-9]?$/D', $page) !== 1) {
                throw new InvalidArgumentException('Некорректные параметры поиска');
            }
            if ($query !== '') {
                $search = new WorkspaceSearchService(ModuleRuntimeLoader::getInstance()->capabilities());
                $result = $search->search(
                    (int) $request->session('user_id'),
                    $query,
                    $module === '' ? null : $module,
                    (int) $page,
                    sort: $sort,
                );
            }
        } catch (InvalidArgumentException) {
            http_response_code(422);
            $error = true;
        }

        $this->render_template('core/search', [
            'search_query' => $error ? '' : $query,
            'search_module' => is_string($module) ? $module : '',
            'search_sort' => is_string($sort) ? $sort : 'module',
            'search_page' => $error ? 1 : (int) $page,
            'search_result' => $result,
            'search_error' => $error,
        ]);
    }

    public function index(Request $request): ?string
    {
        $user = UserModel::select()
            ->where('id', '=', $request->session('user_id'))
            ->first();

        if (!$user) {
            return 'Пользователь не загружен';
        }

        $this->render_template('main_page/index', [
            'user' => get_object_vars($user),
            'home_summary' => (new WorkspaceHomeSummary())->forUser((int) $user->id),
        ]);

        return null;
    }
}
