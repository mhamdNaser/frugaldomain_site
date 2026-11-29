<?php

use App\Modules\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function toolFan(): User
{
    $n = Str::random(8);

    return User::create([
        'first_name' => 'Tool', 'last_name' => 'Fan', 'name' => $n,
        'email' => "{$n}@test.com", 'password' => 'x', 'status' => 1,
    ]);
}

it('saves, lists and removes a tool, idempotently', function () {
    $user = toolFan();

    $this->actingAs($user)->putJson('/api/account/favorites/spin-wheel')->assertOk()->assertJsonPath('saved', true);
    $this->actingAs($user)->putJson('/api/account/favorites/spin-wheel')->assertOk();
    $this->actingAs($user)->putJson('/api/account/favorites/json-toolkit')->assertOk();

    $slugs = collect($this->actingAs($user)->getJson('/api/account/favorites')->assertOk()->json('data'))->pluck('slug');
    expect($slugs->sort()->values()->all())->toBe(['json-toolkit', 'spin-wheel']);

    $this->actingAs($user)->deleteJson('/api/account/favorites/spin-wheel')->assertOk()->assertJsonPath('saved', false);
    $this->actingAs($user)->deleteJson('/api/account/favorites/spin-wheel')->assertOk();
    expect($this->actingAs($user)->getJson('/api/account/favorites')->json('data'))->toHaveCount(1);
});

it('rejects unknown slugs', function () {
    $this->actingAs(toolFan())->putJson('/api/account/favorites/not-a-tool')->assertNotFound();
});

it('keeps each user to their own list', function () {
    $a = toolFan();
    $this->actingAs($a)->putJson('/api/account/favorites/cron-builder')->assertOk();

    expect($this->actingAs(toolFan())->getJson('/api/account/favorites')->json('data'))->toHaveCount(0);
});

it('rejects guests', function () {
    $this->getJson('/api/account/favorites')->assertUnauthorized();
    $this->putJson('/api/account/favorites/spin-wheel')->assertUnauthorized();
});
