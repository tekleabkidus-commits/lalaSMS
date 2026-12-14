<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class Deliver implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $id) {}

    public static function permitted(int $tenant, string $url): bool
    {
        return str_starts_with($url, 'https://') && ! parse_url($url, PHP_URL_USER) && in_array($url, config('lala.destinations')[$tenant] ?? [], true);
    }

    public static function record(object $message): void
    {
        $hooks = DB::table('hooks')->where(['tenant_id' => $message->tenant_id, 'active' => true])->pluck('id');
        foreach ($hooks as $hook) {
            DB::table('deliveries')->insertOrIgnore(['tenant_id' => $message->tenant_id, 'hook_id' => $hook, 'message_id' => $message->id, 'state' => $message->status]);
        }
    }

    public function handle(): void
    {
        $delivery = DB::transaction(function () {
            $q = DB::table('deliveries')->where('id', $this->id)->whereNull('sent_at')->where('tries', '<', 6)->whereRaw('next_try <= CURRENT_TIMESTAMP');
            $d = $q->lockForUpdate()->first();
            if (! $d) {
                return null;
            }
            $q->update(['tries' => $d->tries + 1, 'next_try' => now()->addSeconds(30 * (2 ** $d->tries))]);

            return $d;
        });
        if (! $delivery) {
            return;
        }
        $hook = DB::table('hooks')->find($delivery->hook_id);
        if (! $hook->active || ! self::permitted($hook->tenant_id, $hook->url) || ! DB::table('tenants')->where('id', $hook->tenant_id)->value('active')) {
            return;
        }
        $body = json_encode(['event_id' => $this->id, 'message_id' => $delivery->message_id, 'status' => $delivery->state, 'simulation' => ! DB::table('messages')->where('id', $delivery->message_id)->value('pilot')], JSON_THROW_ON_ERROR);
        $time = (string) time();
        $signature = hash_hmac('sha256', $time.'.'.$body, decrypt($hook->secret));
        $response = Http::withoutRedirecting()->timeout(8)->withHeaders(['X-Lala-Time' => $time, 'X-Lala-Signature' => $signature])->withBody($body, 'application/json')->post($hook->url);
        DB::table('deliveries')->where('id', $this->id)->update(['last_code' => $response->status(), 'sent_at' => $response->successful() ? now() : null]);
    }
}
