<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Module;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\UserAccessControl;
use App\Observers\ActivityObserver;
use App\Observers\TaskActivityObserver;
use App\Observers\TaskObserver;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Force https hanya bila request sudah masuk via https (produksi di
        // belakang TLS). Di dev (http) scheme dibiarkan sesuai request, agar
        // seluruh route()/url() — termasuk ajax DataTables & $.get — tidak
        // menghasilkan URL https yang gagal pada server lokal tanpa TLS.
        if (env('FORCE_HTTPS', false) && request()->secure()) {
            URL::forceScheme('https');
        }

        Task::observe(TaskObserver::class);
        TaskActivity::observe(TaskActivityObserver::class);
        Activity::observe(ActivityObserver::class);

        // Detak worker antrian WhatsApp (halaman WhatsApp Outbox & pemantauan):
        // dicatat paling sering sekali per menit per proses worker.
        Event::listen(function (Looping $event) {
            static $last = 0;
            if (time() - $last < 60 || ! str_contains($event->queue, (string) config('services.wabaileys.queue_high', 'wa-high'))) {
                return;
            }
            $last = time();
            Cache::put('whatsapp:worker-heartbeat', $last, now()->addDay());
        });

        View::composer('*', function ($view) {
            if (! Auth::check()) {
                return;
            }

            $routeName = request()->route()?->getName();
            $baseName = null;

            if ($routeName) {
                // Modul = segmen PERTAMA route name (sama dengan middleware
                // CheckAccessControl). Split di titik pertama, bukan terakhir —
                // route bertingkat seperti water-configuration.template-edit
                // harus dipetakan ke modul water-configuration, bukan ke
                // "water-configuration.template" yang tidak ada di tabel modules.
                $firstDot = strpos($routeName, '.');
                $baseName = $firstDot !== false ? substr($routeName, 0, $firstDot) : $routeName;
            }

            $isAdmin = Auth::user()->role === 'Admin';

            $access = null;
            if ($baseName) {
                $module = Module::where('route_name', $baseName)->first();
                if ($module) {
                    $access = UserAccessControl::where('user_id', Auth::id())
                        ->where('module_id', $module->id)
                        ->first();
                }
            }

            $view->with('canCreate', $isAdmin || ($access->can_create ?? false));
            $view->with('canRead', $isAdmin || ($access->can_read ?? false));
            $view->with('canUpdate', $isAdmin || ($access->can_update ?? false));
            $view->with('canDelete', $isAdmin || ($access->can_delete ?? false));
            $view->with('canApprove', $isAdmin || ($access->can_approve ?? false));
            // Kolom harga beli master product: Admin, atau IMS (nilai hanya produk divisinya) (User::canViewProductPrice).
            $view->with('canViewPrice', Auth::user()->canViewProductPrice());
            // Input/edit harga master product: hanya role Admin atau divisi Admin (User::canManageProductPrice).
            $view->with('canManagePrice', Auth::user()->canManageProductPrice());
            // Field harga beli & currency di form produk: Admin, atau IMS untuk produk divisinya (User::canInputProductPrice).
            $view->with('canInputPrice', Auth::user()->canInputProductPrice());
            // Harga jual master product: hanya role Admin atau divisi Admin (User::canViewSellingPrice).
            $view->with('canViewSellingPrice', Auth::user()->canViewSellingPrice());
        });
    }
}
