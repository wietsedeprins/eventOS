<?php

namespace Tests\Feature\Visitor;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithVisitors;
use Tests\TestCase;

/** Visitor tokens and organizer/admin credentials can never cross into each other's boundary. */
class VisitorBoundaryTest extends TestCase
{
    use InteractsWithVisitors;

    public function test_a_visitor_token_is_refused_on_user_organizer_and_admin_routes(): void
    {
        $org = $this->organization();
        $auth = $this->visitorSession()['auth'];

        foreach (['/me', '/me/organizations', '/organizations/'.$org->uuid, '/organizations/'.$org->uuid.'/events', '/admin/organizations', '/admin/stats'] as $path) {
            $this->asVisitor($auth['access_token'], 'GET', self::API.$path)->assertUnauthorized();
        }
        $this->asVisitor($auth['access_token'], 'POST', self::API.'/organizations', ['name' => 'Kaping'])->assertUnauthorized();
    }

    public function test_an_organizer_token_is_refused_on_visitor_routes(): void
    {
        $org = $this->organization();
        $user = $this->member($org, SystemRoles::ORGANIZATION_ADMIN);
        $token = $user->createToken('api')->plainTextToken;

        foreach (['/visitor/me', '/visitor/wallets', '/visitor/me/devices'] as $path) {
            $this->asVisitor($token, 'GET', self::API.$path)->assertUnauthorized();
        }
    }

    public function test_a_platform_admin_session_cannot_use_visitor_routes(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $this->actingAsUser($admin);

        $this->getJson(self::API.'/visitor/wallets')->assertUnauthorized();
    }

    public function test_a_visitor_token_without_device_binding_is_refused(): void
    {
        $visitor = Visitor::factory()->create();
        $forged = $visitor->createToken('handmatig', ['visitor'])->plainTextToken;

        $this->asVisitor($forged, 'GET', self::API.'/visitor/me')->assertUnauthorized();
    }

    public function test_every_authenticated_visitor_route_uses_the_visitor_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/visitor/') && in_array('auth:sanctum', $r->gatherMiddleware(), true));

        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertContains('visitor', $route->gatherMiddleware(), $route->uri().' misses the visitor middleware');
        }
    }
}
