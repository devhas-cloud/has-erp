<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Log;
use App\Models\WhatsAppGroup;
use App\Services\PayableDueNotifier;
use App\Services\ReceivableDueNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Notifikasi Finance (grup Master Data): satu tempat mengatur pengingat
 * WhatsApp hutang supplier dan piutang customer, terpisah dari laporan.
 * Lihat = can_read, simpan (PATCH finance-notification/{type}) = can_update,
 * kirim sekarang (POST finance-notification/{type}/send) = can_create.
 */
class FinanceNotificationController extends Controller
{
    /**
     * Jenis pengingat: notifier, label, penerima pribadi, tautan laporan.
     */
    private function types(): array
    {
        return [
            'payable' => [
                'notifier' => PayableDueNotifier::class,
                'title' => 'Supplier Payables Reminder',
                'description' => 'Supplier bills that are overdue, due today, or coming due.',
                'recipient_label' => 'Supplier Payment users',
                'report_route' => 'payable-report.index',
                'report_label' => 'Payables Report',
            ],
            'receivable' => [
                'notifier' => ReceivableDueNotifier::class,
                'title' => 'Customer Receivables Reminder',
                'description' => 'Customer invoices that are overdue, due today or coming due, and billing terms billed late.',
                'recipient_label' => 'Customer Receipt users',
                'report_route' => 'receivable-report.index',
                'report_label' => 'Receivables Report',
            ],
        ];
    }

    public function index()
    {
        $cards = collect($this->types())->map(function (array $type, string $key) {
            $notifier = app($type['notifier']);

            return $type + [
                'key' => $key,
                'settings' => $type['notifier']::settings(),
                'flag' => $type['notifier']::personalFlag(),
                'recipients' => $notifier->personalRecipients(),
                'preview' => $notifier->buildMessage(),
            ];
        });

        return view('finance-notification.index', [
            'cards' => $cards,
            'waGroups' => WhatsAppGroup::where('status', 'Active')->orderBy('group_name')->get(['id', 'group_name']),
        ]);
    }

    public function update(Request $request, string $type): JsonResponse
    {
        $config = $this->types()[$type];
        $notifier = $config['notifier'];
        $flag = $notifier::personalFlag();

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'days_ahead' => 'required|integer|min:0|max:30',
            'send_time' => 'required|date_format:H:i',
            'whatsapp_group_id' => [
                'nullable',
                'integer',
                Rule::exists('whatsapp_groups', 'id')->where('status', 'Active'),
            ],
            $flag => 'required|boolean',
        ], [
            'send_time.date_format' => 'Send time must be in HH:MM format, e.g. 08:05.',
        ]);

        if ($validated['enabled'] && ! $validated['whatsapp_group_id'] && ! $validated[$flag]) {
            return response()->json(['success' => false, 'message' => 'Select at least one recipient: a WhatsApp group or '.$config['recipient_label'].'.'], 422);
        }

        AppSetting::put($notifier::SETTING_KEY, array_merge($notifier::settings(), [
            'enabled' => (bool) $validated['enabled'],
            'days_ahead' => (int) $validated['days_ahead'],
            'send_time' => $validated['send_time'],
            'whatsapp_group_id' => $validated['whatsapp_group_id'] ?? null,
            $flag => (bool) $validated[$flag],
        ]));

        Log::record(
            'update_finance_notification',
            $config['title'].' diubah oleh '.Auth::user()->display_name.' ('.($validated['enabled'] ? 'aktif, jam '.$validated['send_time'] : 'nonaktif').')',
            'MOD_FINANCE_NOTIFICATION'
        );

        return response()->json([
            'success' => true,
            'message' => $config['title'].' saved.',
            'preview' => app($notifier)->buildMessage((int) $validated['days_ahead']),
        ]);
    }

    public function send(string $type): JsonResponse
    {
        $config = $this->types()[$type];
        $result = app($config['notifier'])->send(true);

        $message = match ($result['status']) {
            'sent' => 'Reminder queued for '.$result['sent'].' recipient(s). Delivery progress is shown in WhatsApp Outbox.',
            'partial' => 'Queued '.$result['sent'].', failed '.$result['failed'].'. See WhatsApp Outbox for details.',
            'nothing_due' => 'Nothing to remind at the moment — nothing was sent.',
            'not_configured' => 'The WhatsApp gateway is not configured on the server.',
            'no_recipient' => 'No recipients: select a WhatsApp group or make sure the '.$config['recipient_label'].' have WhatsApp numbers.',
            default => 'Not sent.',
        };

        return response()->json(
            ['success' => in_array($result['status'], ['sent', 'partial'], true), 'message' => $message],
            in_array($result['status'], ['sent', 'partial', 'nothing_due'], true) ? 200 : 422
        );
    }
}
