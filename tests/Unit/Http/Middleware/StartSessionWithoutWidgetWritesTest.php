<?php

declare(strict_types=1);

use App\Http\Middleware\StartSessionWithoutWidgetWrites;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Intent: StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate(Request) decides whether a request may
 * skip saving the session. It is true only for a Livewire update (route name ending in
 * `livewire.update`, never the X-Livewire header) whose every component is one of the read-only card
 * widgets `card-api-widget` or `card-output-widget`, read from `memo.name` of each component's
 * snapshot (a JSON string). Anything else, including a malformed body, is false so the session is
 * saved as usual. The trigger widget is not listed: it has a Run action.
 */
function livewireUpdateRequest(mixed $components, string $routeName = 'livewire.update'): Request
{
    $request = Request::create('/livewire/update', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['components' => $components], JSON_THROW_ON_ERROR));
    $request->setRouteResolver(fn () => (new Route(['POST'], '/livewire/update', fn () => null))->name($routeName));

    return $request;
}

/**
 * @return array<string, mixed>
 */
function widgetComponent(string $name): array
{
    return ['snapshot' => json_encode(['data' => [], 'memo' => ['id' => 'abc', 'name' => $name]]), 'updates' => [], 'calls' => []];
}

it('is true for a single read-only widget update', function (string $name) {
    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate(livewireUpdateRequest([widgetComponent($name)])))->toBeTrue();
})->with(['card-api-widget', 'card-output-widget']);

it('is true for a bundle of read-only widgets', function () {
    $request = livewireUpdateRequest([widgetComponent('card-api-widget'), widgetComponent('card-output-widget')]);

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeTrue();
});

it('is true on a route with a prefixed livewire.update name', function () {
    $request = livewireUpdateRequest([widgetComponent('card-output-widget')], 'default-livewire.update');

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeTrue();
});

it('is false when any component is not a read-only widget', function (string $other) {
    $request = livewireUpdateRequest([widgetComponent('card-output-widget'), widgetComponent($other)]);

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeFalse();
})->with(['passkey-manager', 'card-trigger-widget', 'login', 'confirm-password', 'dashboard']);

it('is false for the trigger widget alone', function () {
    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate(livewireUpdateRequest([widgetComponent('card-trigger-widget')])))->toBeFalse();
});

it('is false off the Livewire update route, whatever the body says', function () {
    $request = livewireUpdateRequest([widgetComponent('card-output-widget')], 'security');

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeFalse();
});

it('is false for a request without a matched route', function () {
    $request = Request::create('/livewire/update', 'POST');

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeFalse();
});

it('is false for a spoofed X-Livewire header on another route', function () {
    $request = livewireUpdateRequest([widgetComponent('card-output-widget')], 'home');
    $request->headers->set('X-Livewire', 'true');

    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate($request))->toBeFalse();
});

it('is false for a malformed body', function (mixed $components) {
    expect(StartSessionWithoutWidgetWrites::isWidgetOnlyUpdate(livewireUpdateRequest($components)))->toBeFalse();
})->with([
    'no components' => [[]],
    'null' => [null],
    'a string' => ['card-output-widget'],
    'a component that is not an array' => [['card-output-widget']],
    'missing snapshot' => [[['updates' => []]]],
    'snapshot that is not a string' => [[['snapshot' => ['memo' => ['name' => 'card-output-widget']]]]],
    'snapshot that is not JSON' => [[['snapshot' => 'not json']]],
    'snapshot without memo' => [[['snapshot' => '{"data":[]}']]],
    'memo name that is not a string' => [[['snapshot' => '{"memo":{"name":["card-output-widget"]}}']]],
    'memo name in a different case' => [[['snapshot' => '{"memo":{"name":"Card-Output-Widget"}}']]],
]);
