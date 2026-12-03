<?php

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Telegram webhook receiver (public deployment only). This VM has no
 * public ports, so the webhook is NOT registered here — polling is the
 * working path. The endpoint exists so a public deployment can switch
 * from polling to webhook by registering it with setWebhook and
 * TELEGRAM_WEBHOOK_SECRET. Telegram sends the app-generated secret in
 * X-Telegram-Bot-Api-Secret-Token; a missing or wrong secret is refused.
 * Excluded from CSRF in bootstrap/app.php (Telegram cannot send a token).
 */
class TelegramWebhookController extends Controller
{
    public function __construct(private readonly TelegramService $telegram) {}

    public function store(Request $request): JsonResponse
    {
        $secret = (string) config('telegram.webhook_secret', '');

        if ($secret === '') {
            abort(404, 'Webhook Telegram belum dikonfigurasi.');
        }

        $provided = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (! hash_equals($secret, $provided)) {
            Log::warning('telegram.webhook_bad_secret');

            abort(403, 'Secret webhook tidak cocok.');
        }

        $update = $request->json()->all();

        if (! is_array($update) || ! isset($update['update_id'])) {
            return response()->json(['ok' => false, 'message' => 'Update tidak valid.'], 422);
        }

        $this->telegram->handleUpdate($update);

        return response()->json(['ok' => true]);
    }
}
