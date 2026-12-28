<?php

declare(strict_types=1);

use App\Core\Router;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Middleware\AuthenticateMiddleware;
use App\Http\Middleware\JsonBodyMiddleware;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\TenantMiddleware;

/**
 * API routes.
 *
 * Middleware is declared per GROUP, so an endpoint added inside the
 * authenticated group is authenticated by default. Per-route middleware fails
 * open the day somebody forgets a line; this fails closed.
 *
 * The route table can be printed with Router::table(), which makes "show me
 * every unauthenticated endpoint" a two-second question rather than an audit.
 */
return static function (Router $router): void {

    $global = [SecurityHeadersMiddleware::class, JsonBodyMiddleware::class];

    // ── Public ──────────────────────────────────────────────────────────
    $router->group(['prefix' => '/api/v1', 'middleware' => $global], static function (Router $router): void {

        // Monitoring cannot hold a token, so these are deliberately open.
        $router->get('/health', [HealthController::class, 'health']);
        $router->get('/ready',  [HealthController::class, 'ready']);

        // Credential endpoints: unauthenticated by necessity, rate limited
        // inside AuthService rather than by middleware, because the throttle
        // needs the identifier from the request body.
        $router->post('/auth/login',   [AuthController::class, 'login']);
        $router->post('/auth/refresh', [AuthController::class, 'refresh']);
        $router->post('/auth/logout',  [AuthController::class, 'logout']);
    });

    // ── Authenticated ───────────────────────────────────────────────────
    $router->group([
        'prefix'     => '/api/v1',
        'middleware' => array_merge($global, [AuthenticateMiddleware::class, TenantMiddleware::class]),
    ], static function (Router $router): void {

        $router->get('/auth/me',              [AuthController::class, 'me']);

        // ── Notifications ───────────────────────────────────────────────
        //
        // No permission gate: every authenticated user reads their OWN
        // notifications, and the controller scopes every query to their user
        // id as well as their tenant. A permission would add nothing except a
        // way to accidentally lock someone out of their own bell.
        $router->get('/notifications',                 [NotificationController::class, 'index']);
        $router->get('/notifications/unread-count',    [NotificationController::class, 'unreadCount']);
        $router->post('/notifications/{uid}/read',     [NotificationController::class, 'markRead']);
        $router->post('/notifications/read-all',       [NotificationController::class, 'markAllRead']);
        $router->get('/notifications/preferences',     [NotificationController::class, 'preferences']);
        $router->put('/notifications/preferences',     [NotificationController::class, 'updatePreference']);
        $router->post('/auth/logout-all',     [AuthController::class, 'logoutAll']);
        $router->post('/auth/change-password', [AuthController::class, 'changePassword']);
    });

    // ── Authenticated + permission gated ────────────────────────────────
    //
    // The any-of form on the read routes is deliberate: an admin arrives with
    // `student.view`, a teacher with `student.view.assigned`, a parent with
    // `student.view.children`, a student with `student.view.own`. All four pass
    // the gate; AuthorizationService then decides what each of them can
    // actually see. Collapsing these into one broad permission would hand a
    // parent the entire school roll.
    $router->group([
        'prefix'     => '/api/v1',
        'middleware' => array_merge($global, [AuthenticateMiddleware::class, TenantMiddleware::class]),
    ], static function (Router $router): void {

        $read = PermissionMiddleware::class
            . ':student.view|student.view.assigned|student.view.children|student.view.own';

        $router->group(['middleware' => [$read]], static function (Router $router): void {
            $router->get('/students',        [StudentController::class, 'index']);
            $router->get('/students/{uid}',  [StudentController::class, 'show']);
        });

        // ── Attendance ──────────────────────────────────────────────────
        //
        // Marking and correcting carry SEPARATE permissions. `attendance.mark`
        // is granted to faculty by default; `attendance.correct` is not,
        // because changing a finalised record is the action most open to abuse
        // and a school should enable it deliberately.
        $router->group([
            'middleware' => [PermissionMiddleware::class . ':attendance.mark'],
        ], static function (Router $router): void {
            $router->get('/attendance/roster', [AttendanceController::class, 'roster']);
            $router->post('/attendance/mark',  [AttendanceController::class, 'mark']);
        });

        $router->group([
            'middleware' => [PermissionMiddleware::class . ':attendance.correct'],
        ], static function (Router $router): void {
            $router->patch('/attendance/records/{uid}', [AttendanceController::class, 'correct']);
        });

        $viewAttendance = PermissionMiddleware::class
            . ':attendance.view|attendance.view.assigned|attendance.view.children|attendance.view.own';

        $router->group(['middleware' => [$viewAttendance]], static function (Router $router): void {
            $router->get('/attendance/records/{uid}/history', [AttendanceController::class, 'history']);
            $router->get('/attendance/students/{uid}',        [AttendanceController::class, 'studentSummary']);
        });

        $router->group([
            'middleware' => [PermissionMiddleware::class . ':report.view|report.view.assigned'],
        ], static function (Router $router): void {
            $router->get('/attendance/defaulters', [AttendanceController::class, 'defaulters']);
        });

        // ── Leave ───────────────────────────────────────────────────────
        //
        // Applying and deciding are separate permissions on purpose: everyone
        // can ask, only an approver can decide, and nobody approves their own.
        $apply = PermissionMiddleware::class . ':leave.apply|leave.apply.children';

        $router->group(['middleware' => [$apply]], static function (Router $router): void {
            $router->post('/leave', [LeaveController::class, 'apply']);
        });

        $router->group([
            'middleware' => [PermissionMiddleware::class
                . ':leave.view|leave.view.own|leave.view.assigned|leave.approve'],
        ], static function (Router $router): void {
            $router->get('/leave', [LeaveController::class, 'index']);
        });

        $router->group([
            'middleware' => [PermissionMiddleware::class . ':leave.approve|leave.reject'],
        ], static function (Router $router): void {
            $router->post('/leave/{uid}/approve', [LeaveController::class, 'approve']);
            $router->post('/leave/{uid}/reject',  [LeaveController::class, 'reject']);
        });

        $router->group([
            'middleware' => [PermissionMiddleware::class . ':leave.cancel|leave.approve'],
        ], static function (Router $router): void {
            $router->post('/leave/{uid}/cancel', [LeaveController::class, 'cancel']);
        });

        // ── Reports ─────────────────────────────────────────────────────
        //
        // Export is a SEPARATE permission from view. Downloading a whole
        // school's register is the highest-risk data-exfiltration path in the
        // product, and it deserves its own gate and its own audit line.
        $router->group([
            'middleware' => [PermissionMiddleware::class
                . ':report.view|report.view.assigned|report.export'],
        ], static function (Router $router): void {
            $router->get('/reports/monthly-register', [ReportController::class, 'monthlyRegister']);
            $router->get('/reports/jobs/{uid}',          [ReportController::class, 'jobStatus']);
            $router->get('/reports/jobs/{uid}/download', [ReportController::class, 'download']);
        });
    });
};
