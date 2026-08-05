<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\UserAdminController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AgentDocumentController;
use App\Http\Controllers\AiEmployeeController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\EmployeeActionController;
use App\Http\Controllers\EmployeeBrainController;
use App\Http\Controllers\EmployeeChatController;
use App\Http\Controllers\EmployeeReceiptController;
use App\Http\Controllers\EmployeeWorkspaceFileController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Middleware\EnsureHasApiKey;
use App\Http\Middleware\EnsureIsAdmin;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public
|--------------------------------------------------------------------------
*/

Route::redirect('/', '/employees')->name('landing');

/*
|--------------------------------------------------------------------------
| Authenticated — no LLM key required yet
|--------------------------------------------------------------------------
|
| Everything an authenticated user can reach BEFORE they have provisioned an
| LLM key. Keeping the key gate off these routes is what stops a new account
| from being locked out of the very page it needs in order to add the key.
|
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::redirect('/dashboard', '/employees')->name('dashboard');

    Route::prefix('api-keys')->name('api-keys.')->group(function () {
        Route::get('/', [ApiKeyController::class, 'index'])->name('index');
        Route::middleware('throttle:10,1')->group(function () {
            Route::post('/', [ApiKeyController::class, 'store'])->name('store');
            Route::delete('{provider}', [ApiKeyController::class, 'destroy'])->name('destroy');
            Route::get('models', [ApiKeyController::class, 'models'])->name('models');
        });
        Route::post('{provider}/revalidate', [ApiKeyController::class, 'revalidate'])
            ->middleware('throttle:20,1')
            ->name('revalidate');
    });

    // Polled by the UI against a freshly-created agent, so it must sit outside the
    // key gate — an agent still provisioning has no key yet by definition.
    Route::get('employees/{employee}/status', [EmployeeActionController::class, 'status'])->name('employees.status');

    // Short alias for receipt links pasted into a chat channel. Resolves the log's
    // owner, then redirects to the canonical agent-scoped URL. Outside the key gate
    // so previously-shared links keep resolving.
    Route::get('r/{receipt}', [EmployeeReceiptController::class, 'shortRedirect'])
        ->name('receipts.short');
});

/*
|--------------------------------------------------------------------------
| Authenticated + provisioned
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified', EnsureHasApiKey::class])->group(function () {
    Route::resource('employees', AiEmployeeController::class);

    // Model configuration: per-model thinking + agent-wide reasoning visibility.
    // Outside the agent sub-group because it operates on the agent row itself
    // rather than on a related resource.
    Route::get('employees/{employee}/model-config', [AiEmployeeController::class, 'editModelConfig'])
        ->name('employees.model-config.edit');
    Route::put('employees/{employee}/model-config', [AiEmployeeController::class, 'updateModelConfig'])
        ->middleware('throttle:20,1')->name('employees.model-config.update');

    Route::prefix('employees/{employee}')->name('employees.')->group(function () {
        Route::get('usage', [AiEmployeeController::class, 'usage'])->name('usage');

        // The agent's workspace files (soul / identity / user / memory) — the
        // editable head of its system prompt.
        Route::get('brain', [EmployeeBrainController::class, 'show'])->name('brain');
        Route::get('brain/{file}', [EmployeeBrainController::class, 'getFile'])->name('brain.file');
        Route::put('brain/{file}', [EmployeeBrainController::class, 'updateFile'])->name('brain.update');
        Route::get('workspace-files', [EmployeeWorkspaceFileController::class, 'index'])->name('workspace-files.index');
        Route::put('workspace-files/{name}', [EmployeeWorkspaceFileController::class, 'update'])->name('workspace-files.update');

        // Knowledge-base documents — the same store the kb_* tools read and write.
        Route::get('kb-documents', [AgentDocumentController::class, 'index'])->name('kb-documents.index');
        Route::post('kb-documents', [AgentDocumentController::class, 'store'])->name('kb-documents.store');
        Route::get('kb-documents/{document}', [AgentDocumentController::class, 'show'])->name('kb-documents.show');
        Route::put('kb-documents/{document}', [AgentDocumentController::class, 'update'])->name('kb-documents.update');
        Route::delete('kb-documents/{document}', [AgentDocumentController::class, 'destroy'])->name('kb-documents.destroy');

        /*
         * Chat. The routes below are one mechanism, not several features
         * (ADR-0019 — "turns survive the browser"):
         *
         *   stream  starts the turn and streams it over SSE;
         *   poll    reconciles transcript + status on a timer, so a dropped SSE
         *           connection still converges;
         *   tail    ATTACHES to a turn already being produced server-side and
         *           streams its growing timeline until it finalizes — this is what
         *           makes a reopened or refreshed conversation resume instead of
         *           appearing stuck;
         *   stop    requests cancellation of the in-flight turn;
         *   upload  attaches files to the next message.
         *
         * ⚠️ Removing `tail` does not break sending a message, so it reads as
         * optional. It is not: without it, a refresh mid-turn leaves the user in
         * front of a turn that is still running and completely invisible.
         */
        Route::get('chat', [EmployeeChatController::class, 'show'])->name('chat');
        Route::post('chat/stream', [EmployeeChatController::class, 'stream'])
            ->middleware('throttle:30,1')->name('chat.stream');
        Route::post('chat/stop', [EmployeeChatController::class, 'stop'])
            ->middleware('throttle:30,1')->name('chat.stop');
        Route::get('chat/poll', [EmployeeChatController::class, 'poll'])
            ->middleware('throttle:120,1')->name('chat.poll');
        Route::get('chat/tail', [EmployeeChatController::class, 'tail'])
            ->middleware('throttle:120,1')->name('chat.tail');
        Route::post('chat/upload', [EmployeeChatController::class, 'upload'])
            ->middleware('throttle:30,1')->name('chat.upload');
        Route::delete('chat/conversations/{conversation}', [EmployeeChatController::class, 'destroyConversation'])
            ->name('chat.conversations.destroy');
        Route::get('chat/file', [EmployeeChatController::class, 'downloadFile'])
            ->middleware('throttle:60,1')->name('chat.file');
        Route::post('chat/feedback', [EmployeeChatController::class, 'feedback'])
            ->middleware('throttle:60,1')->name('chat.feedback');

        // Scheduled turns (cron).
        Route::get('jobs', [AiEmployeeController::class, 'jobs'])->name('jobs');
        // {job} binds globally by id; AiEmployeeController::guardJob() enforces
        // that it belongs to {employee}.
        Route::patch('jobs/{job}', [AiEmployeeController::class, 'updateJob'])
            ->middleware('throttle:30,1')->name('jobs.update');
        Route::post('jobs/{job}/enable', [AiEmployeeController::class, 'enableJob'])
            ->middleware('throttle:30,1')->name('jobs.enable');
        Route::post('jobs/{job}/disable', [AiEmployeeController::class, 'disableJob'])
            ->middleware('throttle:30,1')->name('jobs.disable');
        Route::post('jobs/{job}/reset', [AiEmployeeController::class, 'resetJob'])
            ->middleware('throttle:30,1')->name('jobs.reset');

        // Receipt page — verifies a single tool call, resolved via
        // AgentToolLog.receipt_id.
        Route::get('receipts/{receipt}', [EmployeeReceiptController::class, 'show'])
            ->name('receipts.show');

        Route::prefix('integrations')->name('integrations.')->group(function () {
            Route::get('/', [IntegrationController::class, 'index'])->name('index');
            Route::post('/', [IntegrationController::class, 'store'])
                ->middleware('throttle:10,1')->name('store');
            Route::delete('{integration}', [IntegrationController::class, 'destroy'])
                ->middleware('throttle:10,1')->name('destroy');
            Route::get('{provider}/redirect', [IntegrationController::class, 'redirectToProvider'])
                ->name('redirect');
            Route::post('{integration}/refresh', [IntegrationController::class, 'refresh'])
                ->middleware('throttle:10,1')->name('refresh');
            // The two toggles that give actionPermissions() its teeth: per-action,
            // and "reads only" across the whole integration.
            Route::post('{integration}/actions/toggle', [IntegrationController::class, 'toggleAction'])
                ->middleware('throttle:30,1')->name('actions.toggle');
            Route::post('{integration}/actions/toggle-writes', [IntegrationController::class, 'toggleWriteActions'])
                ->middleware('throttle:30,1')->name('actions.toggle-writes');
        });
    });

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::put('/', [SettingsController::class, 'update'])->name('update');
    });
});

/*
|--------------------------------------------------------------------------
| OAuth callbacks — AUTHENTICATED
|--------------------------------------------------------------------------
| Provider callbacks land back on APP_URL with a valid session, so the standard
| auth+verified stack applies. Deliberately outside the LLM-key gate: a callback
| that redirects away loses the authorization code, and the user has to restart
| the whole flow with no indication why.
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('integrations/callback/{provider}', [IntegrationController::class, 'handleProviderCallback'])
        ->name('integrations.callback');
});

/*
|--------------------------------------------------------------------------
| Admin panel
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified', EnsureIsAdmin::class])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminController::class, 'index'])->name('dashboard');
    Route::post('agents/transfer', [AdminController::class, 'transferAgent'])
        ->middleware('throttle:10,1')->name('agents.transfer');
    Route::get('users', [UserAdminController::class, 'index'])->name('users');
});

/*
|--------------------------------------------------------------------------
| Profile (auth only — reachable before email verification)
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
});

require __DIR__.'/auth.php';
