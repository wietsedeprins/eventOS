<?php

namespace Tests\Feature\WhiteLabel;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Domains\CustomDomains;
use EventOS\Modules\WhiteLabel\Models\Domain;
use Illuminate\Support\Facades\Cache;

/** Custom domains: DNS proof, no squatting, platform hosts protected, host bound to one customer. */
class CustomDomainTest extends WhiteLabelTestCase
{
    private function addDomain(Organization $org, string $hostname, string $purpose = 'portal'): array
    {
        return $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => $hostname, 'purpose' => $purpose])->assertCreated()->json('data');
    }

    private function verified(Organization $org, string $hostname, string $purpose = 'portal'): array
    {
        $domain = $this->addDomain($org, $hostname, $purpose);
        $this->dns[$domain['verification']['name']] = [$domain['verification']['value']];

        return $this->postJson($this->orgUrl($org, "domains/{$domain['id']}/verify"))->assertOk()->assertJsonPath('data.status', 'verified')->json('data');
    }

    public function test_a_domain_is_normalised_and_verified_with_a_txt_record(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));

        $domain = $this->addDomain($org, '  Tickets.Rockfest.BE. ');
        $this->assertSame('tickets.rockfest.be', $domain['hostname']);
        $this->assertSame('pending', $domain['status']);
        $this->assertSame('_eventos-challenge.tickets.rockfest.be', $domain['verification']['name']);
        $this->assertStringStartsWith('eventos-verify=', $domain['verification']['value']);

        $verify = $this->orgUrl($org, "domains/{$domain['id']}/verify");
        $this->postJson($verify)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.verified_at', null);

        $this->dns['_eventos-challenge.tickets.rockfest.be'] = ['something-else', $domain['verification']['value']];
        $this->postJson($verify)->assertOk()->assertJsonPath('data.status', 'verified')->assertJsonPath('data.last_error', null);
        $this->assertSame(1, AuditLog::query()->where('action', 'white_label.domain_verified')->count());
    }

    public function test_platform_hosts_ips_and_reserved_names_are_refused(): void
    {
        config(['eventos.white_label.platform_hosts' => 'eventos.app']);
        $org = $this->organization();
        $this->actingAsUser($this->member($org));

        foreach (['eventos.app', 'admin.eventos.app', 'other-customer.eventos.app', '127.0.0.1', 'localhost', 'intranet', 'foo.local', 'bad_host.be', '-x.be', 'a..b.be'] as $host) {
            $response = $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => $host, 'purpose' => 'portal']);
            $this->assertSame(422, $response->status(), $host);
        }
        $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => 'app.rockfest.be', 'purpose' => 'admin'])->assertUnprocessable();
    }

    public function test_a_claim_never_blocks_the_real_owner_and_only_the_dns_owner_wins(): void
    {
        $squatter = $this->organization();
        $owner = $this->organization();
        $squatterAdmin = $this->member($squatter);
        $ownerAdmin = $this->member($owner);

        // The squatter claims first, but cannot prove DNS control.
        $this->actingAsUser($squatterAdmin);
        $claim = $this->addDomain($squatter, 'app.rockfest.be');

        // The real owner can still add the same hostname and verify it.
        $this->actingAsUser($ownerAdmin);
        $this->verified($owner, 'app.rockfest.be');

        // Even if the squatter now finds a TXT value, the hostname is taken.
        $this->dns[$claim['verification']['name']][] = $claim['verification']['value'];
        $this->actingAsUser($squatterAdmin)->postJson($this->orgUrl($squatter, "domains/{$claim['id']}/verify"))
            ->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.last_error', 'Deze domeinnaam is al in gebruik.');
        $this->assertSame(1, Domain::acrossTenants()->where('hostname', 'app.rockfest.be')->where('status', 'verified')->count());
    }

    public function test_domains_need_the_module_and_are_limited_per_customer(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $this->withModules($org, []);
        $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => 'a.rockfest.be', 'purpose' => 'portal'])->assertForbidden()->assertJsonPath('module', 'white_label');

        $this->withModules($org, ['white_label']);
        foreach (range(1, Domain::MAX_PER_ORGANIZATION) as $i) {
            $this->addDomain($org, "d{$i}.rockfest.be");
        }
        $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => 'd9.rockfest.be', 'purpose' => 'portal'])->assertForbidden()->assertJsonPath('code', 'domain_limit_reached');
        $this->postJson($this->orgUrl($org, 'domains'), ['hostname' => 'd1.rockfest.be', 'purpose' => 'portal'])->assertConflict();
    }

    public function test_on_a_customer_portal_domain_only_that_customer_is_reachable(): void
    {
        $rockfest = $this->organization(attributes: ['name' => 'Rockfest']);
        $jazz = $this->organization(attributes: ['name' => 'Jazz']);
        $user = $this->member($rockfest);
        $this->member($jazz, user: $user);

        $this->actingAsUser($user);
        $this->verified($rockfest, 'portal.rockfest.be');

        $on = fn (string $method, string $url) => $this->json($method, 'https://portal.rockfest.be'.$url);

        $on('GET', $this->orgUrl($rockfest))->assertOk();
        $on('GET', $this->orgUrl($jazz))->assertNotFound();
        $on('PATCH', $this->orgUrl($jazz, 'branding'))->assertNotFound();
        $on('GET', $this->orgUrl($jazz, 'events'))->assertNotFound();
        $this->assertSame(['Rockfest'], collect($on('GET', '/api/v1/me/organizations')->assertOk()->json('data'))->pluck('organization.name')->all());

        // On the platform host both organizations remain available. (Full URL: the test client
        // would otherwise reuse the host of the previous request.)
        $this->getJson('http://localhost'.$this->orgUrl($jazz))->assertOk();
        $this->assertCount(2, $this->getJson('http://localhost/api/v1/me/organizations')->json('data'));
    }

    public function test_an_unverified_or_visitor_domain_binds_nothing(): void
    {
        $rockfest = $this->organization();
        $jazz = $this->organization();
        $user = $this->member($rockfest);
        $this->member($jazz, user: $user);
        $this->actingAsUser($user);
        $this->addDomain($rockfest, 'pending.rockfest.be');
        $this->verified($rockfest, 'www.rockfest.be', 'visitor_web');

        $this->json('GET', 'https://pending.rockfest.be'.$this->orgUrl($jazz))->assertOk();
        $this->json('GET', 'https://www.rockfest.be'.$this->orgUrl($jazz))->assertOk();
    }

    public function test_ip_addresses_and_single_labels_never_reach_the_domain_cache(): void
    {
        // Requests on an IP or a container name (CI, health checks, a Local Server) must not
        // depend on the cache store being reachable.
        Cache::shouldReceive('remember')->never();

        foreach (['127.0.0.1', '10.0.2.2', '::1', 'localhost', 'backend', ''] as $host) {
            $this->assertNull(CustomDomains::find($host), $host);
        }
    }

    public function test_public_app_config_by_host_shows_public_branding_only(): void
    {
        $org = $this->organization(attributes: ['name' => 'Rockfest']);
        $this->actingAsUser($this->member($org));
        $this->patchJson($this->orgUrl($org, 'branding'), ['display_name' => 'Rockfest', 'email_reply_to' => 'secret@rockfest.example'])->assertOk();
        $this->verified($org, 'www.rockfest.be', 'visitor_web');

        $response = $this->getJson('/api/v1/public/app-config?host=WWW.rockfest.be')->assertOk()
            ->assertJsonPath('data.mode', 'organization')
            ->assertJsonPath('data.purpose', 'visitor_web')
            ->assertJsonPath('data.organization.id', $org->uuid)
            ->assertJsonPath('data.branding.display_name', 'Rockfest');
        $this->assertStringNotContainsString('secret@rockfest.example', $response->getContent());

        $this->getJson('/api/v1/public/app-config?host=unknown.example.org')->assertOk()->assertJsonPath('data.mode', 'central');
    }

    public function test_tls_is_only_allowed_for_verified_domains_with_the_proxy_token(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));
        $this->verified($org, 'portal.rockfest.be');
        $this->addDomain($org, 'pending.rockfest.be');

        // No token configured: refuse everything.
        config(['eventos.white_label.tls_ask_token' => '']);
        $this->get('/api/v1/public/tls-allowed?domain=portal.rockfest.be')->assertNotFound();

        config(['eventos.white_label.tls_ask_token' => 'proxy-secret']);
        $this->get('/api/v1/public/tls-allowed?domain=portal.rockfest.be&token=proxy-secret')->assertOk();
        $this->get('/api/v1/public/tls-allowed?domain=portal.rockfest.be&token=wrong')->assertNotFound();
        $this->get('/api/v1/public/tls-allowed?domain=pending.rockfest.be&token=proxy-secret')->assertNotFound();
        $this->get('/api/v1/public/tls-allowed?domain=random.example.org&token=proxy-secret')->assertNotFound();
    }

    public function test_the_platform_admin_disables_a_domain_and_it_stops_serving_immediately(): void
    {
        config(['eventos.white_label.tls_ask_token' => 'proxy-secret']);
        $org = $this->organization();
        $jazz = $this->organization();
        $admin = $this->member($org);
        $this->member($jazz, user: $admin);
        $this->actingAsUser($admin);
        $domain = $this->verified($org, 'portal.rockfest.be');
        $this->json('GET', 'https://portal.rockfest.be'.$this->orgUrl($jazz))->assertNotFound();

        $this->actingAsUser($admin)->postJson("http://localhost/api/v1/admin/domains/{$domain['id']}/disable", ['reason' => 'Phishing'])->assertNotFound();

        // The admin boundary is never reachable through a customer's domain.
        $platformAdmin = $this->platformAdmin();
        $this->actingAsUser($platformAdmin)->getJson('https://portal.rockfest.be/api/v1/admin/domains')->assertNotFound();

        $this->postJson("http://localhost/api/v1/admin/domains/{$domain['id']}/disable", [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/domains/{$domain['id']}/disable", ['reason' => 'Phishing'])->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->get('/api/v1/public/tls-allowed?domain=portal.rockfest.be&token=proxy-secret')->assertNotFound();
        $this->getJson('/api/v1/admin/domains?status=disabled')->assertOk()->assertJsonPath('data.0.organization.id', $org->uuid);

        $this->actingAsUser($admin)->postJson($this->orgUrl($org, "domains/{$domain['id']}/verify"))->assertConflict()->assertJsonPath('code', 'domain_disabled');
        $this->json('GET', 'https://portal.rockfest.be'.$this->orgUrl($jazz))->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'white_label.domain_disabled')->where('organization_id', $org->id)->count());
    }
}
