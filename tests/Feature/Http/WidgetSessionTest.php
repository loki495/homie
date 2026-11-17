<?php

declare(strict_types=1);

use App\Enums\CardType;
use App\Models\Card;
use App\Models\CardOutput;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\TestCase;

/**
 * Intent: lazy and polling card widgets (card-api-widget, card-output-widget) must not save the
 * session. The database session driver does not lock, so a widget request that started before a
 * password confirmation or a passkey challenge and finished after it saved its older payload over
 * it ("Passkey registration session expired", lost url.intended and auth.password_confirmed_at).
 * The web group therefore uses StartSessionWithoutWidgetWrites instead of Laravel's StartSession.
 *
 * Contract: a Livewire update made only of those widgets leaves the stored session payload exactly
 * as it was when the request ended (a change another request wrote meanwhile survives) but still
 * moves last_activity forward, so a dashboard left open keeps the session alive. An update that includes any other component, and any other request,
 * saves the session as before.
 *
 * The concurrent request is simulated by a faked Process callback that rewrites the sessions row
 * while the widget runs, which is the same stale write the browser check hit.
 */
beforeEach(function (): void {
    /** @var TestCase $this */
    config(['session.driver' => 'database', 'homie.passkeys_enabled' => true, 'homie.demo_mode' => false]);
    $this->withoutVite();
});

function startedSessionId(TestCase $test, User $user): string
{
    $test->actingAs($user)->get('/security')->assertOk();

    return (string) DB::table('sessions')->value('id');
}

/**
 * @param  array<string, mixed>  $payload
 */
function writeSession(string $id, array $payload, ?int $lastActivity = null): void
{
    DB::table('sessions')->where('id', $id)->update([
        'payload' => base64_encode((string) json_encode($payload)),
        'last_activity' => $lastActivity ?? time(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function storedSession(string $id): array
{
    return json_decode(base64_decode((string) DB::table('sessions')->where('id', $id)->value('payload')), true);
}

/**
 * @return array{snapshot: string, updates: array<mixed>, calls: list<array<string, mixed>>}
 */
function outputWidgetComponent(): array
{
    $card = Card::factory()->create(['type' => CardType::Output]);
    CardOutput::factory()->create(['card_id' => $card->id, 'command' => 'uptime']);

    Process::fake(['*' => Process::result(output: 'up', exitCode: 0)]);

    return [
        'snapshot' => (string) json_encode(Livewire::test('card-output-widget', ['card' => $card])->snapshot),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'refreshOutput', 'params' => []]],
    ];
}

/**
 * @return array{snapshot: string, updates: array<mixed>, calls: list<array<string, mixed>>}
 */
function passkeyManagerComponent(): array
{
    return [
        'snapshot' => (string) json_encode(Livewire::test('passkey-manager')->snapshot),
        'updates' => [],
        'calls' => [],
    ];
}

/**
 * @param  list<array<string, mixed>>  $components
 */
function postLivewireUpdate(TestCase $test, string $sessionId, array $components): void
{
    $test->withCookie((string) config('session.cookie'), $sessionId)
        ->withCredentials()
        ->postJson(app(HandleRequests::class)->getUpdateUri(), ['components' => $components], ['X-Livewire' => 'true'])
        ->assertOk();
}

/**
 * While the faked command runs, "another request" writes url.intended into the session row.
 */
function fakeConcurrentSessionWrite(string $sessionId): void
{
    Process::fake(['*' => function () use ($sessionId) {
        writeSession($sessionId, ['url.intended' => 'https://homie.test/security', 'auth.password_confirmed_at' => 123]);

        return Process::result(output: 'up', exitCode: 0);
    }]);
}

it('keeps a session change that another request wrote while a widget update ran', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create();
    $id = startedSessionId($this, $user);
    $widget = outputWidgetComponent();

    fakeConcurrentSessionWrite($id);
    postLivewireUpdate($this, $id, [$widget]);

    expect(storedSession($id))
        ->toHaveKey('url.intended', 'https://homie.test/security')
        ->toHaveKey('auth.password_confirmed_at', 123);
});

it('still moves last_activity forward on a widget update', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create();
    $id = startedSessionId($this, $user);
    $widget = outputWidgetComponent();
    $before = ['marker' => 'untouched'];
    writeSession($id, $before, lastActivity: time() - 3600);

    postLivewireUpdate($this, $id, [$widget]);

    expect((int) DB::table('sessions')->where('id', $id)->value('last_activity'))->toBeGreaterThanOrEqual(time() - 5)
        ->and(storedSession($id))->toBe($before);
});

it('saves the session as usual when the update includes another component', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create();
    $id = startedSessionId($this, $user);
    $widget = outputWidgetComponent();
    $manager = passkeyManagerComponent();

    fakeConcurrentSessionWrite($id);
    postLivewireUpdate($this, $id, [$widget, $manager]);

    expect(storedSession($id))->not->toHaveKey('url.intended');
});

it('saves the session as usual on a page request', function (): void {
    /** @var TestCase $this */
    $user = User::factory()->create();
    $id = startedSessionId($this, $user);
    writeSession($id, ['marker' => 'stale'], lastActivity: time() - 3600);

    $this->withCookie((string) config('session.cookie'), $id)->actingAs($user)->get('/security')->assertOk();

    expect(storedSession($id))->toHaveKey('marker', 'stale')->toHaveKey('_token')->toHaveKey('_previous')
        ->and((int) DB::table('sessions')->where('id', $id)->value('last_activity'))->toBeGreaterThanOrEqual(time() - 5);
});
