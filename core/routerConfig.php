<?php

declare(strict_types=1);

use App\Controllers\MainController;
use App\Controllers\AuthController;
use App\Controllers\AutomationRuleController;
use App\Controllers\LicenseRecoveryController;
use App\Controllers\NotificationController;
use App\Controllers\NotificationPushController;
use App\Middlewares\LoginRequared;
use App\Middlewares\ApiLoginRequired;
use App\Middlewares\RequireLicenseManage;
use App\Middlewares\AuthRateLimit;
use App\Middlewares\CSRFMiddleware;
use App\Middlewares\TwoFactorRateLimit;
use App\Middlewares\EnforceLicenseMutation;
use App\Middlewares\EnforceTwoFactorPolicy;
use Core\Router;

$router = Router::getInstance();
$router->addGlobalMiddleware(EnforceLicenseMutation::class);
$router->addGlobalMiddleware(EnforceTwoFactorPolicy::class);

$router->add('GET', '/', [MainController::class, 'index'], [LoginRequared::class], 'main');
$router->add('GET', '/search', [MainController::class, 'search'], [LoginRequared::class], 'workspace_search');
$router->add('GET', '/api/offline/session', [AuthController::class, 'offlineSession'], [ApiLoginRequired::class], 'offline_session');

$router->group('/api/automation/rules')
    ->add('GET', '/', [AutomationRuleController::class, 'index'], [ApiLoginRequired::class], 'automation_rules')
    ->add('POST', '/', [AutomationRuleController::class, 'create'], [ApiLoginRequired::class, CSRFMiddleware::class], 'automation_rule_create')
    ->add('GET', '/{int:ruleId}', [AutomationRuleController::class, 'check'], [ApiLoginRequired::class], 'automation_rule_check')
    ->add('GET', '/{int:ruleId}/operations', [AutomationRuleController::class, 'operations'], [ApiLoginRequired::class], 'automation_rule_operations')
    ->add('GET', '/{int:ruleId}/preview', [AutomationRuleController::class, 'preview'], [ApiLoginRequired::class], 'automation_rule_preview')
    ->add('GET', '/{int:ruleId}/history', [AutomationRuleController::class, 'history'], [ApiLoginRequired::class], 'automation_rule_history')
    ->add('POST', '/{int:ruleId}/disable', [AutomationRuleController::class, 'disable'], [ApiLoginRequired::class, CSRFMiddleware::class], 'automation_rule_disable')
    ->endGroup();

$router->group('/api/notifications')
    ->add('GET', '/', [NotificationController::class, 'index'], [ApiLoginRequired::class], 'notifications_index')
    ->add('GET', '/unread-count', [NotificationController::class, 'unreadCount'], [ApiLoginRequired::class], 'notifications_unread_count')
    ->add('GET', '/push/key', [NotificationPushController::class, 'publicKey'], [ApiLoginRequired::class], 'notifications_push_key')
    ->add('GET', '/push/status', [NotificationPushController::class, 'status'], [ApiLoginRequired::class], 'notifications_push_status')
    ->add('POST', '/push/subscribe', [NotificationPushController::class, 'subscribe'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_push_subscribe')
    ->add('POST', '/push/unsubscribe', [NotificationPushController::class, 'unsubscribe'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_push_unsubscribe')
    ->add('GET', '/preferences', [NotificationController::class, 'preferences'], [ApiLoginRequired::class], 'notifications_preferences')
    ->add('PATCH', '/preferences', [NotificationController::class, 'updatePreferences'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_preferences_update')
    ->add('POST', '/{int:notificationId}/read', [NotificationController::class, 'markRead'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_mark_read')
    ->add('POST', '/{int:notificationId}/unread', [NotificationController::class, 'markUnread'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_mark_unread')
    ->add('POST', '/read-all', [NotificationController::class, 'markAllRead'], [ApiLoginRequired::class, CSRFMiddleware::class], 'notifications_mark_all_read')
    ->endGroup();

$router->group('/system')
    ->add('GET', '/license', [LicenseRecoveryController::class, 'index'], [LoginRequared::class, RequireLicenseManage::class], 'system_license')
    ->add('POST', '/license/activate', [LicenseRecoveryController::class, 'activate'], [LoginRequared::class, RequireLicenseManage::class, CSRFMiddleware::class], 'system_license_activate')
    ->add('POST', '/license/clear', [LicenseRecoveryController::class, 'clear'], [LoginRequared::class, RequireLicenseManage::class, CSRFMiddleware::class], 'system_license_clear')
    ->endGroup();

$router->group('/auth')
    ->add('GET', '/login', [AuthController::class, 'login'], [], 'authpage')
    ->add('POST', '/login', [AuthController::class, 'sigin'], [AuthRateLimit::class])
    ->add('GET', '/two-factor', [AuthController::class, 'twoFactor'], [], 'auth_two_factor')
    ->add('POST', '/two-factor', [AuthController::class, 'verifyTwoFactor'], [TwoFactorRateLimit::class, CSRFMiddleware::class], 'auth_two_factor_verify')
    ->add('GET', '/two-factor/setup', [AuthController::class, 'requiredTwoFactorSetup'], [], 'auth_two_factor_setup')
    ->add('POST', '/two-factor/setup', [AuthController::class, 'confirmRequiredTwoFactorSetup'], [TwoFactorRateLimit::class, CSRFMiddleware::class], 'auth_two_factor_setup_confirm')
    ->add('GET', '/two-factor/recovery-codes', [AuthController::class, 'recoveryCodes'], [LoginRequared::class], 'auth_two_factor_recovery')
    ->add('POST', '/logout', [AuthController::class, 'logout'], [LoginRequared::class], 'logout')
    ->add('GET', '/registration', [AuthController::class, 'registration'], [], 'registration')
    ->add('GET', '/registration/{str:invite_code}', [AuthController::class, 'registration'], [], 'registration_invite')
    ->add('POST', '/registration', [AuthController::class, 'registration'], [AuthRateLimit::class, CSRFMiddleware::class], 'register_submit')
    ->endGroup();
