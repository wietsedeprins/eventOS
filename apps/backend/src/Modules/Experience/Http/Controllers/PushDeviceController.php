<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Events\Http\Controllers\PublicEventController;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\PushDevice;
use EventOS\Modules\Experience\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Anonymous push registration of a visitor app installation (no account needed):
 *  POST   push-devices                               → {id, secret} (secret shown once)
 *  PATCH  push-devices/{id}                           token / locale / app version
 *  PUT    push-devices/{id}/subscriptions/{event}     follow an event: news, program changes, favorites
 *  DELETE push-devices/{id}/subscriptions/{event}
 *  DELETE push-devices/{id}                           forget the installation
 * Every call but the first carries X-Device-Secret. A wrong secret and an unknown device
 * both answer 404, so device ids cannot be probed.
 */
final class PushDeviceController
{
    public function store(Request $request): JsonResponse
    {
        $data = $this->validateDevice($request, true);
        $secret = Str::random(48);
        $device = DB::transaction(function () use ($data, $secret) {
            $device = new PushDevice(['secret_hash' => hash('sha256', $secret), 'platform' => $data['platform'], 'locale' => $data['locale'] ?? 'nl', 'app_version' => $data['app_version'] ?? null, 'last_seen_at' => now()]);
            $this->applyToken($device, $data['token'] ?? null);
            $device->save();

            return $device;
        });

        return response()->json(['data' => ['id' => $device->uuid, 'secret' => $secret]], 201);
    }

    public function update(Request $request, string $pushDevice): JsonResponse
    {
        $device = $this->device($request, $pushDevice);
        $data = $this->validateDevice($request, false);
        DB::transaction(function () use ($device, $data): void {
            if (array_key_exists('token', $data)) {
                $this->applyToken($device, $data['token']);
            }
            $device->fill(array_intersect_key($data, array_flip(['platform', 'locale', 'app_version'])) + ['last_seen_at' => now()])->save();
        });

        return response()->json(['data' => $this->present($device)]);
    }

    public function destroy(Request $request, string $pushDevice): Response
    {
        $this->device($request, $pushDevice)->delete();

        return response()->noContent();
    }

    public function subscribe(Request $request, string $pushDevice, string $event): JsonResponse
    {
        $device = $this->device($request, $pushDevice);
        $model = PublicEventController::findVisible($event);
        $data = $request->validate([
            'news' => ['sometimes', 'boolean'],
            'program_changes' => ['sometimes', 'boolean'],
            'favorites' => ['sometimes', 'array', 'max:500'],
            'favorites.*' => ['uuid', 'distinct'],
        ]);

        // Only performances of this event are kept (unknown ids are dropped silently: the app
        // may still hold favorites of a performance that was removed).
        if (array_key_exists('favorites', $data)) {
            $data['favorites'] = Performance::acrossTenants()->where('event_id', $model->id)
                ->whereIn('uuid', array_map('strtolower', $data['favorites']))->pluck('uuid')->values()->all();
        }

        $subscription = PushSubscription::acrossTenants()->firstOrNew(['push_device_id' => $device->id, 'event_id' => $model->id]);
        $subscription->forceFill(['organization_id' => $model->organization_id] + $data)->save();
        $device->forceFill(['last_seen_at' => now()])->save();

        return response()->json(['data' => $this->present($device->refresh())]);
    }

    public function unsubscribe(Request $request, string $pushDevice, string $event): Response
    {
        $device = $this->device($request, $pushDevice);
        PushSubscription::acrossTenants()->where('push_device_id', $device->id)
            ->whereIn('event_id', fn ($q) => $q->select('id')->from('events')->where('uuid', $event))->delete();

        return response()->noContent();
    }

    private function device(Request $request, string $uuid): PushDevice
    {
        $secret = (string) $request->header('X-Device-Secret');
        $device = PushDevice::query()->where('uuid', $uuid)->first();
        if ($device === null || $secret === '' || ! hash_equals($device->secret_hash, hash('sha256', $secret))) {
            throw new NotFoundHttpException;
        }

        return $device;
    }

    /** A token moves with the app: a reinstall registers it again, so it is cleared elsewhere. */
    private function applyToken(PushDevice $device, ?string $token): void
    {
        $hash = $token !== null ? hash('sha256', $token) : null;
        if ($hash !== null && $hash !== $device->token_hash) {
            PushDevice::query()->where('token_hash', $hash)->when($device->exists, fn ($q) => $q->whereKeyNot($device->id))
                ->update(['token' => null, 'token_hash' => null]);
        }
        $device->forceFill(['token' => $token, 'token_hash' => $hash, 'token_invalid_at' => null]);
    }

    /** @return array<string, mixed> */
    private function validateDevice(Request $request, bool $creating): array
    {
        return $request->validate([
            'platform' => [$creating ? 'required' : 'sometimes', Rule::in(['android', 'ios'])],
            'token' => ['sometimes', 'nullable', 'string', 'min:20', 'max:4096'],
            'locale' => ['sometimes', Rule::in(EventExperience::SUPPORTED_LOCALES)],
            'app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(PushDevice $device): array
    {
        $subscriptions = PushSubscription::acrossTenants()->where('push_device_id', $device->id)
            ->join('events', 'events.id', '=', 'push_subscriptions.event_id')
            ->get(['events.uuid as event_uuid', 'push_subscriptions.news', 'push_subscriptions.program_changes', 'push_subscriptions.favorites']);

        return [
            'id' => $device->uuid,
            'platform' => $device->platform,
            'locale' => $device->locale,
            'push_enabled' => $device->canReceive(),
            'subscriptions' => $subscriptions->map(fn ($s) => [
                'event' => $s->event_uuid,
                'news' => (bool) $s->news,
                'program_changes' => (bool) $s->program_changes,
                'favorites' => $s->favorites ?? [],
            ])->values(),
        ];
    }
}
