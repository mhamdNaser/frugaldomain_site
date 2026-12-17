<?php

use App\Modules\User\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->origin = 'https://api.frugaldomain.site';
    $this->base = $this->origin.'/api/integrations/linkedin/';
    config([
        'app.url' => $this->origin, 'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'linkedin.client' => 'client', 'linkedin.secret' => 'hidden', 'linkedin.version' => '202606',
        'linkedin.organization' => '42', 'linkedin.approved' => 'r_organization_admin,w_organization_social',
        'linkedin.device_hash' => hash('sha256', 'device'), 'linkedin.abilities' => 'read,verify,disconnect',
    ]);
    (require app_path('Modules/Marketing/database/migrations/2026_12_17_000001_create_linkedin_connections.php'))->up();
    $admin = new User;
    $admin->id = 1;
    $admin->setRelation('roles', collect([(new Role)->forceFill(['name' => 'admin'])]));
    $this->actingAs($admin)->withHeader('Sec-Fetch-Site', 'same-origin');
    Http::preventStrayRequests();
});

function linkedinFlow($test): string
{
    $response = $test->get($test->base.'connect')->assertRedirect();
    parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
    expect($params['redirect_uri'])->toBe($test->base.'callback')->and(strlen($params['state']))->toBe(64);

    return $test->base.'callback?state='.$params['state'];
}

it('protects setup and binds state', function () {
    $this->get($this->origin.'/admin/linkedin')->assertOk()->assertSee($this->base.'callback');
    $url = linkedinFlow($this);
    $this->get($url.'bad')->assertStatus(400);
    $this->get($url.'&error=access_denied')->assertJson(['error' => 'authorization_denied']);
    $this->get($url.'&code=x')->assertJson(['error' => 'invalid_state']);
    $this->get(linkedinFlow($this))->assertJson(['error' => 'invalid_callback']);
    config(['linkedin.approved' => '']);
    $this->get($this->base.'connect')->assertStatus(503);
    Http::assertNothingSent();
});

it('checks device credentials and HTTPS', function () {
    $this->getJson($this->base.'status')->assertUnauthorized();
    $this->withToken('device')->postJson($this->base.'publish')->assertForbidden();
    $this->getJson(str_replace('https:', 'http:', $this->base).'status')->assertForbidden();
});

it('validates the organization before storing or publishing', function ($scenario) {
    Http::fake([
        '*/accessToken' => match ($scenario) {
            'code_invalid_or_expired' => Http::response(['error' => 'invalid_grant'], 400),
            'oauth_failed' => Http::response([], 500),
            default => Http::response(['access_token' => 'private-token']),
        },
        '*/introspectToken' => Http::response(['active' => true, 'client_id' => 'client', 'expires_at' => time() + 3600,
            'scope' => $scenario === 'missing_scopes' ? 'r_organization_admin' : config('linkedin.approved')]),
        '*/organizationAcls*' => Http::response(['elements' => $scenario === 'approved_admin_required' ? [] : [[
            'role' => $scenario === 'wrong_role' ? 'ANALYST' : 'ADMINISTRATOR', 'state' => 'APPROVED', 'organization' => 'urn:li:organization:42', 'roleAssignee' => 'urn:li:person:abc',
        ]]]),
        '*/organizations/42' => Http::response(['id' => 42, 'localizedName' => $scenario === 'organization_mismatch' ? 'Other' : 'Frugal Domain']),
        '*/posts' => Http::response([], 201),
    ]);
    $response = $this->get(linkedinFlow($this).'&code=x');
    if ($scenario !== 'success') {
        $response->assertStatus(422)->assertJson(['error' => $scenario === 'wrong_role' ? 'approved_admin_required' : $scenario]);
        expect(DB::table('linkedin_connections')->count())->toBe(0);

        return;
    }
    $response->assertRedirect();
    Http::assertSent(fn ($req) => str_ends_with($req->url(), '/accessToken') && $req['redirect_uri'] === $this->base.'callback');
    $token = DB::table('linkedin_connections')->value('token');
    expect($token)->not->toContain('private-token')->and(Crypt::decryptString($token))->toBe('private-token');
    $this->withToken('device')->getJson($this->base.'status')->assertJson(['status' => 'connected'])->assertDontSee('private-token');
    $this->getJson($this->base.'organization')->assertJson(['organization_id' => '42']);
    $this->postJson($this->base.'verify')->assertOk();
    config(['linkedin.abilities' => 'publish,disconnect,read']);
    $post = ['text' => 'mock', 'request_id' => (string) Str::uuid()];
    $this->postJson($this->base.'publish', $post)->assertCreated();
    $this->postJson($this->base.'publish', $post)->assertStatus(409);
    $this->postJson($this->base.'disconnect')->assertJson(['status' => 'disconnected']);
    $this->getJson($this->base.'status')->assertJson(['status' => 'disconnected']);
})->with(['code_invalid_or_expired', 'oauth_failed', 'missing_scopes', 'approved_admin_required', 'organization_mismatch', 'wrong_role', 'success']);

it('rejects expired state and cross-site initiation', function () {
    $url = linkedinFlow($this);
    $flow = session('linkedin_flow');
    $flow[1] = time() - 1;
    $this->withSession(['linkedin_flow' => $flow])->get($url.'&code=x')->assertJson(['error' => 'invalid_state']);
    $this->withHeader('Sec-Fetch-Site', 'cross-site')->get($this->base.'connect')->assertForbidden();
    Http::assertNothingSent();
});

it('requires an admin session', function () {
    auth()->forgetGuards();
    $this->get($this->origin.'/admin/linkedin')->assertOk()->assertSee('name="password"', false);
    $this->get($this->base.'connect')->assertForbidden();
    $this->get($this->base.'callback')->assertForbidden();
});
