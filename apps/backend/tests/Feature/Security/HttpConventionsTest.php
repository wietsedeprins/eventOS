<?php

namespace Tests\Feature\Security;

use EventOS\Modules\Identity\Authorization\RoleSynchronizer;
use EventOS\Modules\Identity\Models\Permission;
use EventOS\Modules\Identity\Models\Role;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HttpConventionsTest extends TestCase
{
    public function test_errors_are_problem_details_with_a_request_id(): void
    {
        $response = $this->getJson(self::API.'/does-not-exist')->assertNotFound();

        $response->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 404)
            ->assertJsonPath('code', 'not_found')
            ->assertJsonPath('type', 'https://docs.eventos.example/errors/not-found');
        $this->assertSame($response->headers->get('X-Request-Id'), $response->json('request_id'));
        $this->assertStringStartsWith('req_', $response->json('request_id'));
    }

    public function test_a_valid_incoming_request_id_is_propagated_and_an_invalid_one_replaced(): void
    {
        $this->getJson(self::API.'/me', ['X-Request-Id' => 'portal-abc12345'])->assertHeader('X-Request-Id', 'portal-abc12345');

        $replaced = $this->getJson(self::API.'/me', ['X-Request-Id' => "bad\nheader"])->headers->get('X-Request-Id');
        $this->assertStringStartsWith('req_', $replaced);
    }

    public function test_security_headers_are_set(): void
    {
        $this->getJson(self::API.'/me')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->getJson('https://localhost'.self::API.'/health')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_only_explicitly_public_responses_may_be_cached(): void
    {
        $this->getJson(self::API.'/public/app-config')->assertHeader('Cache-Control', 'max-age=60, public');
        $this->getJson(self::API.'/health')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_internal_errors_do_not_leak_details_outside_debug_mode(): void
    {
        config(['app.debug' => false]);
        Route::get('api/v1/__boom', fn () => throw new \RuntimeException('secret internals'));

        $this->getJson(self::API.'/__boom')
            ->assertStatus(500)->assertJsonPath('code', 'internal_error')->assertJsonMissingPath('detail')
            ->assertDontSee('secret internals');
    }

    public function test_role_synchronisation_is_idempotent(): void
    {
        $roles = Role::query()->count();
        $permissions = Permission::query()->count();

        app(RoleSynchronizer::class)->sync();
        app(RoleSynchronizer::class)->sync();

        $this->assertSame($roles, Role::query()->count());
        $this->assertSame($permissions, Permission::query()->count());
        $this->assertSame(5, $roles);
        $this->assertSame(31, $permissions);
    }
}
