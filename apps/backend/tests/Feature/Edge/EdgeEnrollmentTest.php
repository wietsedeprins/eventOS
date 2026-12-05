<?php

namespace Tests\Feature\Edge;

use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Support\Es256;
use EventOS\Modules\Wallet\SnapshotSigner;
use Tests\Concerns\InteractsWithEdge;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

class EdgeEnrollmentTest extends TestCase
{
    use InteractsWithEdge, InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    public function test_a_local_server_enrolls_once_with_a_csr_and_gets_a_ca_signed_server_certificate(): void
    {
        $admin = $this->member($this->org);
        $created = $this->asUser($admin, 'POST', $this->eventUrl('edge/servers'), ['name' => 'Hoofdpodium'])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->json('data');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $created['enrollment_code']);
        $this->assertNotSame($created['enrollment_code'], LocalServer::acrossTenants()->value('enrollment_code_hash'), 'only a hash is stored');

        $key = self::p256();
        $enroll = fn (array $extra = []) => $this->postJson(self::API.'/edge/enroll', $extra + ['code' => $created['enrollment_code'], 'csr' => self::csr($key), 'hostnames' => ['192.168.1.10', 'eventos-ls.local']]);

        $enroll(['hostnames' => ['8.8.8.8']])->assertUnprocessable()->assertJsonPath('code', 'invalid_hostname');
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $enroll(['csr' => self::csr($rsa)])->assertUnprocessable()->assertJsonPath('code', 'invalid_csr');

        $data = $enroll()->assertCreated()->json('data');
        $this->assertStringStartsWith('eosls_', $data['token']);
        $this->assertSame(1, openssl_x509_verify($data['certificate'], openssl_pkey_get_public($data['ca_certificate'])), 'signed by the site CA');
        $parsed = openssl_x509_parse($data['certificate']);
        $this->assertStringContainsString('IP Address:192.168.1.10', $parsed['extensions']['subjectAltName']);
        $this->assertStringContainsString('TLS Web Server Authentication', $parsed['extensions']['extendedKeyUsage']);
        $this->assertSame(base64_encode(app(SnapshotSigner::class)->publicKey()), $data['platform_public_key']);
        $this->assertSame(10000, $data['policy']['max_transaction_amount']);

        $enroll()->assertUnprocessable()->assertJsonPath('code', 'invalid_enrollment_code'); // single use
        $this->json('GET', self::API.'/edge/config', [], ['Authorization' => 'Bearer '.$data['token']])->assertOk();

        $this->asUser($admin, 'GET', $this->eventUrl('edge/servers'))->assertOk()
            ->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.hostnames', ['192.168.1.10', 'eventos-ls.local'])
            ->assertJsonPath('data.0.certificate_fingerprint', Es256::certificateFingerprint($data['certificate']));
    }

    public function test_an_enrollment_code_expires_after_15_minutes(): void
    {
        $code = $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/servers'), ['name' => 'LS'])->json('data.enrollment_code');
        $this->travel(16)->minutes();
        $this->postJson(self::API.'/edge/enroll', ['code' => $code, 'csr' => self::csr(self::p256()), 'hostnames' => ['10.0.0.2']])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_enrollment_code');
    }

    public function test_a_revoked_or_unknown_server_is_refused(): void
    {
        $this->enrollServer();
        $this->edge('GET', 'config', [], 'eosls_'.str_repeat('x', 48))->assertUnauthorized()->assertJsonPath('code', 'edge_unauthenticated');
        $this->edge('GET', 'config', [], 'not-a-token')->assertUnauthorized();

        $uuid = $this->server['uuid'];
        $this->asUser($this->member($this->org), 'POST', $this->eventUrl('edge/servers/'.$uuid.'/revoke'))->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->edge('GET', 'config')->assertUnauthorized();
    }

    public function test_pos_devices_enroll_through_their_local_server_with_a_client_certificate(): void
    {
        $this->enrollServer();
        $admin = $this->member($this->org);
        $created = $this->asUser($admin, 'POST', $this->eventUrl('edge/devices'), ['terminal' => $this->terminal()->uuid, 'name' => 'Kassa 1'])
            ->assertCreated()->json('data');
        $this->assertSame($this->server['ca'], $created['ca_certificate']);

        $key = self::p256();
        $data = $this->edge('POST', 'devices/enroll', ['code' => $created['enrollment_code'], 'csr' => self::csr($key)])->assertCreated()->json('data');
        $this->assertSame($this->terminal()->uuid, $data['terminal']);
        $this->assertSame(1, openssl_x509_verify($data['certificate'], openssl_pkey_get_public($this->server['ca'])));
        $this->assertStringContainsString('TLS Web Client Authentication', openssl_x509_parse($data['certificate'])['extensions']['extendedKeyUsage']);
        $this->edge('POST', 'devices/enroll', ['code' => $created['enrollment_code'], 'csr' => self::csr($key)])->assertUnprocessable();

        // The signed config lists the device with its fingerprint and public key.
        $config = $this->edge('GET', 'config')->assertOk()->json('data');
        $this->assertTrue(app(SnapshotSigner::class)->verify($config['data'], $config['signature']));
        $body = json_decode($config['data'], true);
        $this->assertSame('edge_config', $body['type']);
        $this->assertSame($data['certificate_fingerprint'], $body['devices'][0]['fingerprint']);
        $this->assertSame('active', $body['devices'][0]['status']);
        $this->edge('GET', 'config?version='.$config['version'])->assertOk()->assertJsonPath('data.unchanged', true);

        $this->asUser($admin, 'POST', $this->eventUrl('edge/devices/'.$data['device'].'/revoke'))->assertOk()->assertJsonPath('data.status', 'revoked');
        $after = json_decode($this->edge('GET', 'config')->json('data.data'), true);
        $this->assertSame('revoked', $after['devices'][0]['status']);
        $this->assertNotNull($after['devices'][0]['revoked_at']);
    }

    public function test_the_config_carries_the_catalog_with_effective_prices_and_the_policy(): void
    {
        $this->enrollServer();
        $beer = $this->product(350, '21', 100, 'Pils');
        $this->asUser($this->member($this->org), 'PUT', $this->eventUrl('edge/policy'), ['max_transaction_amount' => 5000, 'max_offline_minutes' => 30])
            ->assertOk()->assertJsonPath('data.max_transaction_amount', 5000);

        $body = json_decode($this->edge('GET', 'config')->json('data.data'), true);
        $this->assertSame(5000, $body['policy']['max_transaction_amount']);
        $this->assertSame(30, $body['policy']['max_offline_minutes']);
        $item = $body['points_of_sale'][0]['catalog'][0];
        $this->assertSame(['product' => $beer->uuid, 'name' => 'Pils', 'category' => null, 'unit' => 350, 'vat' => '21', 'deposit' => 100], array_diff_key($item, ['price' => 1]));
        $this->assertSame($this->terminal()->uuid, $body['points_of_sale'][0]['terminals'][0]['uuid']);
    }
}
