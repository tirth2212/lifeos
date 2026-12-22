<?php

use Illuminate\Support\Facades\Route;
use LifeOS\Http\Controllers\ApiController;
use LifeOS\Http\Controllers\ApiTokenController;
use LifeOS\Http\Controllers\AssistantChatController;
use LifeOS\Http\Controllers\AssetController;
use LifeOS\Http\Controllers\AttachmentsController;
use LifeOS\Http\Controllers\AuthController;
use LifeOS\Http\Controllers\CredentialsController;
use LifeOS\Http\Controllers\HabitsController;
use LifeOS\Http\Controllers\HouseholdController;
use LifeOS\Http\Controllers\JoinController;
use LifeOS\Http\Controllers\KanbanController;
use LifeOS\Http\Controllers\FinanceAnalysisController;
use LifeOS\Http\Controllers\MailController;
use LifeOS\Http\Controllers\NotepadHistoryController;
use LifeOS\Http\Controllers\ObligationsController;
use LifeOS\Http\Controllers\StateController;
use LifeOS\Http\Controllers\TimeLogsController;
use LifeOS\Http\Controllers\UsersController;
use LifeOS\Http\Controllers\WeatherController;
use LifeOS\Http\Middleware\BearerAccount;
use LifeOS\Http\Middleware\BrowserAccount;

Route::any('/api/v1/{path?}', ApiController::class)->where('path', '.*')->withoutMiddleware('web')->middleware(BearerAccount::class);
// Only the standalone sign-in module is needed before authentication.
Route::get('/assets/vue/login.mjs', [AssetController::class, 'loginBundle'])->withoutMiddleware('web');
Route::match(['get', 'post'], '/login.php', [AuthController::class, 'login']);
Route::any('/logout.php', [AuthController::class, 'logout']);
// An invite link lands here before anyone is signed in; the token is the only credential and is single use.
Route::get('/join/{token}', [JoinController::class, 'show'])->where('token', '[A-Za-z0-9_-]{1,128}');
Route::post('/join/{token}', [JoinController::class, 'join'])->where('token', '[A-Za-z0-9_-]{1,128}');
Route::middleware(BrowserAccount::class)->group(function (): void {
    Route::any('/state.php', StateController::class);
    Route::post('/assistant-chat.php/{action}', AssistantChatController::class)->whereIn('action', ['message', 'apply', 'cancel']);
    Route::get('/time-logs.php', TimeLogsController::class);
    Route::post('/time-logs.php/{action}', TimeLogsController::class)->whereIn('action', ['start', 'switch', 'stop']);
    Route::match(['PATCH', 'DELETE'], '/time-logs.php/{entry}', TimeLogsController::class)->whereUuid('entry');
    Route::any('/api-token.php', ApiTokenController::class);
    Route::any('/attachments.php', AttachmentsController::class);
    Route::any('/credentials.php', CredentialsController::class);
    Route::any('/finance-obligations.php', ObligationsController::class);
    Route::any('/habittify/api.php', HabitsController::class);
    Route::any('/household.php', HouseholdController::class);
    Route::any('/kanban.php', KanbanController::class);
    Route::any('/finance-analysis.php', FinanceAnalysisController::class);
    Route::any('/mail.php', MailController::class);
    Route::any('/notepad-history.php', NotepadHistoryController::class);
    Route::any('/users.php', UsersController::class);
    Route::any('/weather.php', WeatherController::class);
    Route::get('/{path?}', AssetController::class)->where('path', '.*');
});
