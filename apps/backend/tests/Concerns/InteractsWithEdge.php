<?php

namespace Tests\Concerns;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Edge\Support\Protocol;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Qr\QrCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Plays the local server and the POS devices against the real Edge API: P-256 keys and CSRs,
 * enrollment, and payment records signed exactly like the Dart implementation does.
 */
trait InteractsWithEdge
{
    /** @var array{token: string, uuid: string, key: \OpenSSLAsymmetricKey, seq: int, prev: string, ca: string, certificate: string} */
    protected array $server;

    /** @var array{uuid: string, terminal: string, key: \OpenSSLAsymmetricKey, seq: int, prev: string} */
    protected array $device;

    /** @var array{uuid: string, secret: string} */
    protected array $qr;

    /** Cashier the local server signed in on the device (Sprint 7); recorded as `staff` when set. */
    protected ?string $cashier = null;

    protected static function p256(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        assert($key !== false);

        return $key;
    }

    protected static function csr(\OpenSSLAsymmetricKey $key, string $cn = 'eventos-test'): string
    {
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['digest_alg' => 'sha256']);
        openssl_csr_export($csr, $pem);

        return $pem;
    }

    protected function edge(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        return $this->json($method, self::API.'/edge/'.$path, $data, ['Authorization' => 'Bearer '.($token ?? $this->server['token'])]);
    }

    /** Organizer registers a local server; the server enrolls itself. */
    protected function enrollServer(?Event $event = null, string $name = 'LS-1'): array
    {
        $event ??= $this->liveEvent;
        $admin = $this->member(Organization::query()->findOrFail($event->organization_id));
        $code = $this->asUser($admin, 'POST', $this->eventUrl('edge/servers', $event), ['name' => $name])->assertCreated()->json('data.enrollment_code');
        $key = self::p256();
        $data = $this->postJson(self::API.'/edge/enroll', ['code' => $code, 'csr' => self::csr($key), 'hostnames' => ['127.0.0.1', 'eventos-ls.local'], 'software_version' => 'test'])
            ->assertCreated()->json('data');

        return $this->server = ['token' => $data['token'], 'uuid' => $data['server'], 'key' => $key, 'seq' => 0, 'prev' => Protocol::GENESIS, 'ca' => $data['ca_certificate'], 'certificate' => $data['certificate']];
    }

    /** Organizer registers a POS device for a terminal; it enrolls through the local server. */
    protected function enrollDevice(?Terminal $terminal = null, ?array $server = null): array
    {
        $terminal ??= $this->terminal();
        $code = $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/devices'), ['terminal' => $terminal->uuid, 'name' => 'Kassa '.Str::random(4)])
            ->assertCreated()->json('data.enrollment_code');
        $key = self::p256();
        $data = $this->edge('POST', 'devices/enroll', ['code' => $code, 'csr' => self::csr($key)], ($server ?? $this->server)['token'])->assertCreated()->json('data');

        return $this->device = ['uuid' => $data['device'], 'terminal' => $data['terminal'], 'key' => $key, 'seq' => 0, 'prev' => Protocol::GENESIS];
    }

    /** The visitor creates a rotating QR code (its secret is what the local server receives). */
    protected function createQr(): array
    {
        $qr = $this->asVisitor($this->visitorToken, 'POST', self::API.'/visitor/wallets/'.$this->wallet->uuid.'/qr')->assertCreated()->json('data');

        return $this->qr = ['uuid' => $qr['id'], 'secret' => $qr['secret']];
    }

    /** @return list<array<string, mixed>> decoded allocation grants */
    protected function allocate(?string $key = null): array
    {
        $grants = $this->edge('POST', 'allocations', ['idempotency_key' => $key ?? 'alloc-'.Str::random(12)])->assertOk()->json('data.allocations');

        return array_map(fn (array $g) => json_decode($g['data'], true), $grants);
    }

    /**
     * A record as the local server would sync it: the device signs the payment request, the
     * server signs its authorization. Chains advance unless $advance is false.
     *
     * @param  list<array{product: Product, qty: int}>  $lines
     * @param  array<string, mixed>  $deviceOverrides
     * @param  array<string, mixed>  $serverOverrides
     */
    protected function record(string $allocation, array $lines, array $deviceOverrides = [], array $serverOverrides = [], ?int $at = null, ?string $qr = null): array
    {
        $at ??= time();
        $time = Protocol::time(Carbon::createFromTimestamp($at));
        $payloadLines = [];
        $amount = 0;
        foreach ($lines as $line) {
            $price = ProductPrice::acrossTenants()->where('product_id', $line['product']->id)->whereNull('valid_until')->firstOrFail();
            $payloadLines[] = ['product' => $line['product']->uuid, 'price' => $price->uuid, 'qty' => $line['qty'], 'unit' => $price->amount, 'vat' => $line['product']->vat_rate, 'deposit' => $line['product']->deposit_amount];
            $amount += $line['qty'] * ($price->amount + $line['product']->deposit_amount);
        }
        $tx = (string) Str::uuid7();
        $device = array_merge([
            'v' => 2, 'type' => 'payment', 'tx' => $tx, 'event' => $this->liveEvent->uuid, 'device' => $this->device['uuid'], 'terminal' => $this->device['terminal'],
            'seq' => $this->device['seq'] + 1, 'prev' => $this->device['prev'], 'at' => $time,
            'qr' => $qr ?? QrCode::generate($this->qr['uuid'], $this->qr['secret'], QrCode::step($at)),
            'lines' => $payloadLines, 'amount' => $amount, 'currency' => 'EUR',
        ] + ($this->cashier !== null ? ['staff' => $this->cashier] : []), $deviceOverrides);
        $devicePayload = json_encode($device, JSON_UNESCAPED_SLASHES);
        $server = array_merge([
            'v' => 2, 'type' => 'authorization', 'tx' => $device['tx'], 'event' => $this->liveEvent->uuid, 'server' => $this->server['uuid'],
            'seq' => $this->server['seq'] + 1, 'prev' => $this->server['prev'], 'request' => hash('sha256', $devicePayload),
            'allocation' => $allocation, 'wallet' => $this->wallet->uuid, 'amount' => $device['amount'], 'remaining' => 0, 'at' => $time,
        ], $serverOverrides);
        $serverPayload = json_encode($server, JSON_UNESCAPED_SLASHES);

        $this->device['seq'] = $device['seq'];
        $this->device['prev'] = hash('sha256', $devicePayload);
        $this->server['seq'] = $server['seq'];
        $this->server['prev'] = hash('sha256', $serverPayload);

        return [
            'device_payload' => $devicePayload,
            'device_signature' => Es256::sign($devicePayload, $this->device['key']),
            'server_payload' => $serverPayload,
            'server_signature' => Es256::sign($serverPayload, $this->server['key']),
        ];
    }

    protected function sync(array $records, ?string $batch = null): TestResponse
    {
        return $this->edge('POST', 'sync/batches', ['batch_uuid' => $batch ?? (string) Str::uuid7(), 'records' => $records]);
    }
}
