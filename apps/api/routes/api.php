<?php

use App\Http\Controllers\AlertChannelController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MaintenanceWindowController;
use App\Http\Controllers\MonitorController;
use App\Http\Controllers\ProbeController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\StatusSubscriptionController;
use App\Http\Controllers\WorkspaceMemberController;
use App\Http\Middleware\AuthenticateProbe;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health/live', [HealthController::class, 'live']);
    Route::get('health/ready', [HealthController::class, 'ready']);

    Route::get('setup', [AuthController::class, 'setupStatus']);
    Route::post('setup', [AuthController::class, 'setup'])->middleware('throttle:5,1,setup');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1,forgot');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1,reset');
    Route::post('invitations/accept', [InvitationController::class, 'accept'])->middleware('throttle:5,1,accept');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');

    Route::get('status/{workspace}', [StatusController::class, 'show'])->middleware('throttle:60,1,status');
    Route::get('status/{workspace}/feed', [StatusController::class, 'feed'])->middleware('throttle:60,1,status');
    Route::post('status/{workspace}/subscribers', [StatusSubscriptionController::class, 'store'])->middleware('throttle:5,1,subscribe');
    Route::post('status-subscriptions/confirm', [StatusSubscriptionController::class, 'confirm'])->middleware('throttle:10,1,subscribe-confirm');
    Route::post('status-subscriptions/unsubscribe', [StatusSubscriptionController::class, 'unsubscribe'])->middleware('throttle:10,1,subscribe-confirm');

    Route::middleware(AuthenticateProbe::class)->prefix('probes')->group(function () {
        Route::get('jobs', [ProbeController::class, 'jobs']);
        Route::post('results', [ProbeController::class, 'results']);
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('user', [AuthController::class, 'me']);

        Route::scopeBindings()->prefix('workspaces/{workspace}/invitations')->group(function () {
            Route::get('/', [InvitationController::class, 'index']);
            Route::post('/', [InvitationController::class, 'store']);
            Route::delete('{invitation}', [InvitationController::class, 'destroy']);
        });

        Route::scopeBindings()->prefix('workspaces/{workspace}/monitors')->group(function () {
            Route::get('/', [MonitorController::class, 'index']);
            Route::post('/', [MonitorController::class, 'store']);
            Route::get('{monitor}', [MonitorController::class, 'show']);
            Route::patch('{monitor}', [MonitorController::class, 'update']);
            Route::delete('{monitor}', [MonitorController::class, 'destroy']);
            Route::post('{monitor}/pause', [MonitorController::class, 'pause']);
            Route::post('{monitor}/resume', [MonitorController::class, 'resume']);
            Route::get('{monitor}/checks', [MonitorController::class, 'checks']);
            Route::get('{monitor}/rollups', [MonitorController::class, 'rollups']);
            Route::get('{monitor}/maintenance-windows', [MaintenanceWindowController::class, 'index']);
            Route::post('{monitor}/maintenance-windows', [MaintenanceWindowController::class, 'store']);
            Route::post('{monitor}/maintenance-windows/{maintenanceWindow}/end', [MaintenanceWindowController::class, 'end']);
            Route::delete('{monitor}/maintenance-windows/{maintenanceWindow}', [MaintenanceWindowController::class, 'destroy']);
        });

        Route::scopeBindings()->prefix('workspaces/{workspace}/incidents')->group(function () {
            Route::get('/', [IncidentController::class, 'index']);
            Route::get('{incident}', [IncidentController::class, 'show']);
            Route::post('{incident}/acknowledge', [IncidentController::class, 'acknowledge']);
            Route::post('{incident}/resolve', [IncidentController::class, 'resolve']);
        });

        Route::scopeBindings()->prefix('workspaces/{workspace}/alert-channels')->group(function () {
            Route::get('/', [AlertChannelController::class, 'index']);
            Route::post('/', [AlertChannelController::class, 'store']);
            Route::delete('{alertChannel}', [AlertChannelController::class, 'destroy']);
            Route::post('{alertChannel}/test', [AlertChannelController::class, 'test'])->middleware('throttle:10,1');
        });

        Route::scopeBindings()->prefix('workspaces/{workspace}/members')->group(function () {
            Route::get('/', [WorkspaceMemberController::class, 'index']);
            Route::patch('{member}', [WorkspaceMemberController::class, 'update']);
            Route::delete('{member}', [WorkspaceMemberController::class, 'destroy']);
        });
    });
});
