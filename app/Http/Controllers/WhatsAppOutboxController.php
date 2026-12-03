<?php

namespace App\Http\Controllers;

use App\Models\Log;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppOutbox;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * WhatsApp Outbox: riwayat pesan WA aplikasi, status gateway & worker,
 * kirim ulang / batalkan, jeda & lanjutkan pengiriman, pesan uji.
 */
class WhatsAppOutboxController extends Controller
{
    /** Label modul pengirim untuk tampilan & filter. */
    public const MODULE_LABELS = [
        'task' => 'Task Planner',
        'quote_configuration' => 'Quote Configuration',
        'quotation' => 'Quotation',
        'project' => 'Project',
        'purchase_request' => 'Purchase Request',
        'material_request' => 'Material Request',
        'finance' => 'Finance Reminder',
        'item_loan' => 'Item Loan',
        'outbox_test' => 'Test Message',
    ];

    public function index()
    {
        return view('whatsapp-outbox.index', [
            'moduleLabels' => self::MODULE_LABELS,
            'configured' => app(WhatsAppService::class)->isConfigured(),
            'queues' => [WhatsAppOutbox::queueName(WhatsAppMessage::PRIORITY_HIGH), WhatsAppOutbox::queueName(WhatsAppMessage::PRIORITY_LOW)],
        ]);
    }

    /** Ringkasan kartu atas: gateway, worker, rem, jumlah hari ini. */
    public function status(WhatsAppService $whatsapp): JsonResponse
    {
        $settings = WhatsAppOutbox::settings();
        $heartbeat = Cache::get('whatsapp:worker-heartbeat');
        $today = WhatsAppMessage::where('created_at', '>=', today())
            ->toBase()->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $waiting = WhatsAppMessage::whereIn('status', [WhatsAppMessage::STATUS_QUEUED, WhatsAppMessage::STATUS_SENDING])->count();
        $oldest = WhatsAppMessage::where('status', WhatsAppMessage::STATUS_QUEUED)->min('created_at');

        return response()->json([
            'configured' => $whatsapp->isConfigured(),
            'session' => $whatsapp->sessionConnected(), // true | false | null (tidak terjangkau)
            'worker_seen' => $heartbeat ? now()->setTimestamp((int) $heartbeat)->diffForHumans() : null,
            'worker_alive' => $heartbeat && (time() - (int) $heartbeat) < 180,
            'paused' => (bool) $settings['paused'],
            'paused_reason' => $settings['paused_reason'],
            'paused_at' => $settings['paused_at'],
            'paused_by' => $settings['paused_by'],
            'waiting' => $waiting,
            'oldest_waiting' => $oldest ? Carbon::parse($oldest)->diffForHumans() : null,
            'held' => WhatsAppMessage::where('status', WhatsAppMessage::STATUS_HELD)->count(),
            'today' => [
                'sent' => (int) ($today[WhatsAppMessage::STATUS_SENT] ?? 0),
                'failed' => (int) ($today[WhatsAppMessage::STATUS_FAILED] ?? 0) + (int) ($today[WhatsAppMessage::STATUS_UNKNOWN] ?? 0),
                'total' => (int) $today->sum(),
            ],
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $query = WhatsAppMessage::with(['recipient:id,full_name,username', 'creator:id,full_name,username']);
        $recordsTotal = (clone $query)->count();

        $query
            ->when($request->input('module'), fn ($q, $m) => $q->where('module', $m))
            ->when($request->input('channel'), fn ($q, $c) => $q->where('channel', $c))
            ->when($request->input('date_from'), fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->input('date_to'), fn ($q, $d) => $q->whereDate('created_at', '<=', $d));

        $search = trim((string) $request->input('search.value', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('target', 'like', "%{$search}%")
                ->orWhere('recipient_name', 'like', "%{$search}%")
                ->orWhere('message', 'like', "%{$search}%")
                ->orWhere('event', 'like', "%{$search}%")
                ->orWhereHas('recipient', fn ($u) => $u->where('full_name', 'like', "%{$search}%")->orWhere('username', 'like', "%{$search}%")));
        }

        $statusCounts = (clone $query)->reorder()->toBase()
            ->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $status = $request->input('status');
        if ($status && array_key_exists($status, WhatsAppMessage::STATUS_LABELS)) {
            $query->where('status', $status);
        }

        $recordsFiltered = (clone $query)->count();
        $start = (int) $request->input('start', 0);
        $length = min(100, max(1, (int) $request->input('length', 25)));

        // Yang perlu perhatian lebih dulu: perlu dicek / gagal / ditahan, lalu terbaru.
        $rows = $query
            ->orderByRaw('CASE status WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END', [
                WhatsAppMessage::STATUS_UNKNOWN, WhatsAppMessage::STATUS_FAILED, WhatsAppMessage::STATUS_HELD,
            ])
            ->orderByDesc('id')
            ->offset($start)->limit($length)->get();

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'status_counts' => collect(WhatsAppMessage::STATUS_LABELS)->map(fn ($l, $k) => (int) ($statusCounts[$k] ?? 0)),
            'data' => $rows->map(fn (WhatsAppMessage $m) => $this->row($m)),
        ]);
    }

    public function show(WhatsAppMessage $message): JsonResponse
    {
        $message->load(['recipient:id,full_name,username', 'creator:id,full_name,username']);

        return response()->json($this->row($message) + [
            'message' => $message->message,
            'last_error' => $message->last_error,
            'http_status' => $message->http_status,
            'wa_message_id' => $message->wa_message_id,
            'creator' => $message->creator?->display_name ?? 'System',
            'sent_at' => $message->sent_at?->format('d/m/Y H:i:s'),
            'available_at' => $message->available_at?->format('d/m/Y H:i:s'),
            'expires_at' => $message->expires_at?->format('d/m/Y H:i'),
            'reference' => $message->reference_type ? class_basename($message->reference_type).' #'.$message->reference_id : null,
        ]);
    }

    public function resend(WhatsAppMessage $message): JsonResponse
    {
        if (! in_array($message->status, WhatsAppMessage::RESENDABLE, true)) {
            return response()->json(['message' => 'Only failed, held, unchecked, cancelled or expired messages can be resent.'], 422);
        }

        WhatsAppOutbox::resend($message);
        Log::record('whatsapp_resend', 'Resend WhatsApp #'.$message->id.' to '.$message->targetLabel(), 'MOD_WHATSAPP_OUTBOX');

        return response()->json(['message' => WhatsAppOutbox::isPaused()
            ? 'Message is held: sending is paused. It will go out once sending is resumed.'
            : 'Message queued for sending.']);
    }

    public function cancel(WhatsAppMessage $message): JsonResponse
    {
        if (! in_array($message->status, WhatsAppMessage::CANCELLABLE, true)) {
            return response()->json(['message' => 'This message can no longer be cancelled.'], 422);
        }

        $message->update(['status' => WhatsAppMessage::STATUS_CANCELLED, 'available_at' => null]);
        Log::record('whatsapp_cancel', 'Cancel WhatsApp #'.$message->id.' to '.$message->targetLabel(), 'MOD_WHATSAPP_OUTBOX');

        return response()->json(['message' => 'Message cancelled.']);
    }

    public function pause(Request $request): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:255']);
        $user = Auth::user();
        WhatsAppOutbox::pause(trim((string) ($validated['reason'] ?? '')) ?: 'Paused manually.', $user);
        Log::record('whatsapp_pause', 'WhatsApp sending paused by '.$user->display_name, 'MOD_WHATSAPP_OUTBOX');

        return response()->json(['message' => 'Sending paused. New messages are held until sending is resumed.']);
    }

    public function resume(): JsonResponse
    {
        $user = Auth::user();
        $count = WhatsAppOutbox::resume($user);
        Log::record('whatsapp_resume', 'WhatsApp sending resumed by '.$user->display_name.' ('.$count.' held message(s) requeued)', 'MOD_WHATSAPP_OUTBOX');

        return response()->json(['message' => 'Sending resumed. '.$count.' held message(s) queued again.']);
    }

    public function test(Request $request, WhatsAppOutbox $outbox): JsonResponse
    {
        $validated = $request->validate(['phone' => 'required|string|max:30'], ['phone.required' => 'Enter a WhatsApp number.']);

        if (! $outbox->isConfigured()) {
            return response()->json(['message' => 'The WhatsApp gateway is not configured on the server.'], 422);
        }

        $user = Auth::user();
        $row = $outbox->toNumber($validated['phone'], implode("\n", [
            'PESAN UJI HAS ERP',
            '',
            'Pesan ini dikirim dari WhatsApp Outbox oleh '.$user->display_name.' pada '.now()->format('d M Y H:i').'.',
            'Bila pesan ini diterima, antrian WhatsApp berjalan normal.',
        ]), 'outbox_test', 'test');

        if (! $row) {
            return response()->json(['message' => 'The number is not valid.'], 422);
        }

        return response()->json(['message' => WhatsAppOutbox::isPaused()
            ? 'Test message is held because sending is paused.'
            : 'Test message queued. Check the list for its status.']);
    }

    private function row(WhatsAppMessage $m): array
    {
        return [
            'id' => $m->id,
            'created_at' => $m->created_at?->format('d/m/Y H:i'),
            'module' => $m->module,
            'module_label' => self::MODULE_LABELS[$m->module] ?? Str::headline($m->module),
            'event' => Str::headline($m->event),
            'channel' => $m->channel,
            'target' => $m->target,
            'target_label' => $m->targetLabel(),
            'priority' => $m->priority,
            'preview' => Str::limit(preg_replace('/\s+/', ' ', $m->message), 110),
            'status' => $m->status,
            'status_label' => $m->statusLabel(),
            'attempts' => $m->attempts,
            'error' => $m->last_error ? Str::limit($m->last_error, 140) : null,
            'can_resend' => in_array($m->status, WhatsAppMessage::RESENDABLE, true),
            'can_cancel' => in_array($m->status, WhatsAppMessage::CANCELLABLE, true),
        ];
    }
}
