<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Notify-only LEEN Facebook webhook.
 * Stores latest event marker so Muse can wake, read inbox via page
 * token connector, and reply professionally. No auto-reply here.
 */
class FbWebhookNotifyController extends Controller
{
    private const PAGE_ID = '108617614939058';
    private const CACHE_KEY = 'fb_webhook_last_leen';

    public function verify(Request $request)
    {
        $expected = env('FB_VERIFY_TOKEN');
        $provided = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        abort_unless(is_string($expected) && $expected !== '' && is_string($provided)
            && hash_equals($expected, $provided) && $mode === 'subscribe'
            && is_string($challenge) && strlen($challenge) <= 512, 403);

        return response($challenge)->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
    }

    public function receive(Request $request)
    {
        $raw = $request->getContent();
        abort_if(strlen($raw) > 2097152, 413);
        $secret = env('FB_APP_SECRET');
        if (is_string($secret) && $secret !== '') {
            $signature = $request->header('X-Hub-Signature-256');
            abort_unless(is_string($signature)
                && hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), $signature), 403);
        }
        try {
            $body = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400);
        }
        if (!is_array($body) || ($body['object'] ?? '') !== 'page') {
            return response()->json(['received' => true]);
        }
        foreach ((is_array($body['entry'] ?? null) ? $body['entry'] : []) as $entry) {
            if (!is_array($entry) || (string) ($entry['id'] ?? '') !== self::PAGE_ID) {
                continue;
            }
            foreach ((is_array($entry['messaging'] ?? null) ? $entry['messaging'] : []) as $item) {
                if (!is_array($item) || !empty($item['message']['is_echo'])
                    || (string) ($item['sender']['id'] ?? '') === self::PAGE_ID) {
                    continue;
                }
                $this->mark('message', (string) ($item['sender']['id'] ?? ''));
            }
            foreach ((is_array($entry['changes'] ?? null) ? $entry['changes'] : []) as $change) {
                $v = is_array($change) && is_array($change['value'] ?? null) ? $change['value'] : null;
                if (!$v || ($change['field'] ?? '') !== 'feed' || ($v['item'] ?? '') !== 'comment'
                    || ($v['verb'] ?? '') !== 'add' || (string) ($v['from']['id'] ?? '') === self::PAGE_ID) {
                    continue;
                }
                $this->mark('comment', (string) ($v['from']['id'] ?? ''));
            }
        }

        return response()->json(['received' => true]);
    }

    public function events()
    {
        $last = Cache::get(self::CACHE_KEY);

        return response()->json([
            'last_event_at' => is_array($last) ? ($last['at'] ?? null) : null,
            'count' => is_array($last) ? (int) ($last['count'] ?? 0) : 0,
            'last_type' => is_array($last) ? ($last['type'] ?? null) : null,
        ])->header('Cache-Control', 'no-store');
    }

    private function mark(string $type, string $sender): void
    {
        $prev = Cache::get(self::CACHE_KEY);
        Cache::forever(self::CACHE_KEY, [
            'type' => $type,
            'sender' => $sender,
            'at' => now()->toIso8601String(),
            'count' => (is_array($prev) ? (int) ($prev['count'] ?? 0) : 0) + 1,
        ]);
    }
}
