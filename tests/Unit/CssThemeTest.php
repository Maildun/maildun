<?php

test('theme uses the brand paper and ink background colors', function () {
    $root = dirname(__DIR__, 2);
    $css = file_get_contents($root.'/resources/css/app.css');
    $appView = file_get_contents($root.'/resources/views/app.blade.php');

    expect($css)->toBeString();
    expect($appView)->toBeString();

    preg_match('/:root\s*\{([^}]+)\}/', $css, $root);
    preg_match('/\.dark\s*\{([^}]+)\}/', $css, $dark);

    expect($root[1] ?? '')
        ->toContain('--background: #faf9f8')
        ->toContain('--foreground: #0a0a0c')
        ->toContain('--primary: #0a0a0c')
        ->toContain('--muted: #f2efed')
        ->toContain('--border: #e6e1de');
    expect($dark[1] ?? '')
        ->toContain('--background: #131215')
        ->toContain('--foreground: #f4f2f0')
        ->toContain('--primary: #f4f2f0')
        ->toContain('--muted: #232126');
    expect($appView)
        ->toContain('background-color: #faf9f8;')
        ->toContain('background-color: #131215;');
});

test('titles use the Inter Display cut as the heading font', function () {
    $root = dirname(__DIR__, 2);
    $css = file_get_contents($root.'/resources/css/app.css');
    $heading = file_get_contents($root.'/resources/js/components/heading.tsx');
    $card = file_get_contents($root.'/resources/js/components/ui/card.tsx');

    expect($css)->toBeString()
        ->toContain("@import '@fontsource-variable/inter/opsz.css'")
        ->toContain("--font-heading: 'Inter Variable', sans-serif")
        ->toContain("--font-sans: 'Inter Variable', sans-serif")
        ->toContain("font-variation-settings: 'opsz' 32")
        ->toContain("font-feature-settings: 'cv11'")
        ->not->toContain('familjen-grotesk');

    expect($heading)->toBeString()
        ->toContain('font-heading text-xl font-semibold tracking-tight');

    expect($card)->toBeString()
        ->toContain('font-heading text-base leading-snug font-semibold');
});
