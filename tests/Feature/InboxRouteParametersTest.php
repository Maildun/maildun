<?php

use App\Models\Email;
use App\Models\EmailDelivery;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL rejects a malformed uuid with an error instead of returning no
 * row, so the value must never reach a query. SQLite, which the suite runs
 * on, answers 404 either way: the query bindings are what tell them apart.
 */
test('a malformed id in an inbox link answers 404 without reaching the database', function (string $method, string $path) {
    $boundValues = [];
    DB::listen(function (QueryExecuted $query) use (&$boundValues): void {
        array_push($boundValues, ...$query->bindings);
    });

    $response = $this->call($method, $path);

    $response->assertNotFound();
    expect($boundValues)->not->toContain('not-a-uuid');
})->with([
    'open pixel' => ['GET', '/track/emails/not-a-uuid/open.gif'],
    'click redirect' => ['GET', '/track/emails/not-a-uuid/links/not-a-uuid'],
    'unsubscribe page' => ['GET', '/unsubscribe/not-a-uuid'],
    'one-click unsubscribe' => ['POST', '/unsubscribe/not-a-uuid'],
    'campaign web view' => ['GET', '/view/not-a-uuid'],
    'transactional web view' => ['GET', '/view/t/not-a-uuid'],
    'automation web view' => ['GET', '/view/a/not-a-uuid'],
    'confirmation page' => ['GET', '/confirm/not-a-uuid'],
    'confirmation submit' => ['POST', '/confirm/not-a-uuid'],
    'hosted form' => ['GET', '/forms/not-a-uuid'],
    'hosted form signup' => ['POST', '/forms/not-a-uuid/subscribe'],
]);

test('a malformed link id in a click redirect answers 404 without reaching the database', function () {
    $delivery = EmailDelivery::factory()->for(Email::factory())->create();
    $boundValues = [];
    DB::listen(function (QueryExecuted $query) use (&$boundValues): void {
        array_push($boundValues, ...$query->bindings);
    });

    $response = $this->get("/track/emails/{$delivery->uuid}/links/not-a-uuid");

    $response->assertNotFound();
    expect($boundValues)->not->toContain('not-a-uuid');
});
