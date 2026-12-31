<?php

use App\Models\SubscribeForm;

test('every response refuses content sniffing and limits the referrer', function (string $path) {
    $this->get($path)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security');
})->with([
    'a page' => 'http://localhost/login',
    'a missing page' => 'http://localhost/no-such-page/at-all',
    'the health check' => 'http://localhost/up',
]);

test('https responses tell browsers to keep using https', function () {
    $this->get('https://localhost/login')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

test('an embeddable subscribe form still refuses content sniffing', function () {
    $form = SubscribeForm::factory()->published()->create();

    $this->get(route('public.subscribe_forms.show', [$form, 'embed' => 1]))
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('session cookies are secure when APP_URL is https unless overridden', function (string $url, ?string $override, ?bool $secure) {
    $previous = [$_ENV['APP_URL'] ?? null, $_SERVER['APP_URL'] ?? null, $_ENV['SESSION_SECURE_COOKIE'] ?? null];
    $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $url;

    if ($override !== null) {
        $_ENV['SESSION_SECURE_COOKIE'] = $override;
    }

    try {
        expect((require config_path('session.php'))['secure'])->toBe($secure);
    } finally {
        [$_ENV['APP_URL'], $_SERVER['APP_URL']] = [$previous[0], $previous[1]];
        unset($_ENV['SESSION_SECURE_COOKIE']);
    }
})->with([
    'https' => ['https://mail.example.com', null, true],
    'http' => ['http://localhost', null, null],
    'https with the flag off' => ['https://mail.example.com', 'false', false],
]);
