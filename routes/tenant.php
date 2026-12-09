<?php

declare(strict_types=1);

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Tenant\QueueController;
use App\Models\Service;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
*/

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])
    ->domain('{tenant}.localhost')
    ->group(function () {
        // Tenant-scoped broadcast authentication endpoint
        Broadcast::routes(['middleware' => ['web']]);

        // Customer-Facing Widget (Walk-in check-in & Queue monitoring)
        Route::get('/', function () {
            $services = Service::all();
            $controller = new QueueController;
            $queueData = $controller->getPublicQueueData();

            return Inertia::render('Tenant/QueueWidget', [
                'services' => $services,
                'initialQueue' => $queueData,
                'tenant' => ['id' => tenant('id')],
            ]);
        })->name('tenant.home');

        // Lobby TV Display Screen
        Route::get('/display', [QueueController::class, 'display'])->name('tenant.display');

        // Customer Actions
        Route::post('/queue/join', [QueueController::class, 'join'])
            ->middleware('throttle:checkin')
            ->name('tenant.queue.join');
        Route::get('/queue/status', [QueueController::class, 'status'])
            ->middleware('throttle:queue-status')
            ->name('tenant.queue.status');

        // Scoped Auth & Admin Dashboard inside the Tenant Database
        Route::middleware(['auth', 'verified'])->group(function () {

            Route::get('/dashboard', function () {
                $services = Service::all();
                $controller = new QueueController;
                $queueData = $controller->getAdminQueueData();

                return Inertia::render('Tenant/Dashboard', [
                    'services' => $services,
                    'initialQueue' => $queueData,
                    'tenant' => ['id' => tenant('id')],
                ]);
            })->name('dashboard');

            // Admin Queue Actions
            Route::get('/admin/queue/status', [QueueController::class, 'adminStatus'])
                ->middleware('throttle:admin-actions')
                ->name('tenant.admin.queue.status');
            Route::post('/admin/queue/call', [QueueController::class, 'callNext'])
                ->middleware('throttle:admin-actions')
                ->name('tenant.queue.call');
            Route::post('/admin/queue/complete/{id}', [QueueController::class, 'complete'])
                ->whereNumber('id')
                ->middleware('throttle:admin-actions')
                ->name('tenant.queue.complete');
            Route::post('/admin/queue/noshow/{id}', [QueueController::class, 'noshow'])
                ->whereNumber('id')
                ->middleware('throttle:admin-actions')
                ->name('tenant.queue.noshow');
            Route::delete('/admin/queue/remove/{id}', [QueueController::class, 'remove'])
                ->whereNumber('id')
                ->middleware('throttle:admin-actions')
                ->name('tenant.queue.remove');

            // User Profile Management
            Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
            Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
        });

        // Load Breeze Auth routes under Tenant Context
        require __DIR__.'/tenant_auth.php';
    });
