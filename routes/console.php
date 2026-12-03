<?php

use App\Services\PayableDueNotifier;
use App\Services\ItemLoanDueNotifier;
use App\Services\ReceivableDueNotifier;
use App\Services\TaskAlertService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');



//schedule task alert setiap jam 8 pagi
Schedule::call(function () {
    app(TaskAlertService::class)->sendAlerts();
})->dailyAt('08:00')->name('send-task-alerts')->withoutOverlapping();

// Pengingat WhatsApp hutang & piutang (aktif/nonaktif, jam kirim, tujuan diatur di
// Master Data -> Notifikasi Finance). Dicek tiap 5 menit; send() hanya mengirim sekali
// per hari pada / setelah jam kirim.
Schedule::call(function () {
    app(PayableDueNotifier::class)->send();
})->everyFiveMinutes()->name('send-payable-due-reminders')->withoutOverlapping();

Schedule::call(function () {
    app(ReceivableDueNotifier::class)->send();
})->everyFiveMinutes()->name('send-receivable-due-reminders')->withoutOverlapping();

// Pengingat WhatsApp jatuh tempo peminjaman barang (Item Loan): pengaturan di halaman Item Loan.
Schedule::call(function () {
    app(ItemLoanDueNotifier::class)->send();
})->everyFiveMinutes()->name('send-item-loan-reminders')->withoutOverlapping();

// Outbox WhatsApp (docs/whatsapp-queue.md): pemantauan worker & sesi gateway,
// lalu pembersihan riwayat > 90 hari dan job gagal > 30 hari.
Schedule::command('whatsapp:monitor')->everyFiveMinutes()->name('whatsapp-outbox-monitor')->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [\App\Models\WhatsAppMessage::class]])->dailyAt('02:30')->name('whatsapp-outbox-prune');
Schedule::command('queue:prune-failed', ['--hours' => 720])->dailyAt('02:40')->name('queue-prune-failed');
