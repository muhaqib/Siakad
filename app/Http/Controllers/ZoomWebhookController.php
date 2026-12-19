<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessZoomEvent;
use App\Models\ZoomEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZoomWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('zoom.webhook_secret');
        abort_unless($secret, 503);
        $timestamp = $request->header('x-zm-request-timestamp', '');
        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300, 401);
        $signature = 'v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$request->getContent(), $secret);
        abort_unless(hash_equals($signature, $request->header('x-zm-signature', '')), 401);
        if ($request->input('event') === 'endpoint.url_validation') {
            $plain = $request->input('payload.plainToken');
            abort_unless(is_string($plain), 422);

            return response()->json(['plainToken' => $plain, 'encryptedToken' => hash_hmac('sha256', $plain, $secret)]);
        }
        if (! in_array($request->input('event'), ['meeting.participant_joined', 'meeting.participant_left', 'meeting.ended'])) {
            return response()->json(['received' => true]);
        }
        $event = ZoomEvent::query()->firstOrCreate(['fingerprint' => hash('sha256', $request->getContent())], ['payload' => $request->json()->all(), 'meeting_id' => (string) $request->input('payload.object.id'), 'instance_uuid' => $request->input('payload.object.uuid')]);
        if (! $event->processed) {
            ProcessZoomEvent::dispatch($event->id);
        }

        return response()->json(['received' => true]);
    }
}
