<?php
declare(strict_types=1);

namespace ZonePilot\View;

/** Render only application-owned templates, never a request-supplied path. */
function render(string $name, array $view = []): void
{
    $file = match ($name) {
        'layout', 'navigation', 'login', 'zones', 'zone', 'unavailable',
        'alert', 'panel', 'field', 'table' => $name,
        default => throw new \InvalidArgumentException('Unknown view.'),
    };
    require __DIR__.'/views/'.$file.'.php';
}

function csrfField(): void
{
    hidden('csrf', \csrf());
}

function hidden(string $name, mixed $value): void
{
    echo '<input type="hidden" name="'.\h($name).'" value="'.\h($value).'">';
}

function field(
    string $name, string $label, string $type = 'text', mixed $value = '',
    array $attributes = [], array $options = [],
): void {
    if (!in_array($type, ['text', 'email', 'password', 'number', 'select', 'textarea'], true)) {
        throw new \InvalidArgumentException('Unsupported form field type.');
    }
    // Only these static attributes may be rendered; no inline handlers or styles.
    foreach (array_keys($attributes) as $key) {
        if (!in_array($key, ['required', 'placeholder', 'autocomplete', 'min', 'max', 'rows'], true)) {
            throw new \InvalidArgumentException('Unsupported form field attribute.');
        }
    }
    render('field', compact('name', 'label', 'type', 'value', 'attributes', 'options'));
}

function panel(string $title, callable $body): void
{
    render('panel', compact('title', 'body'));
}

function table(string $caption, array $headings, callable $body): void
{
    render('table', compact('caption', 'headings', 'body'));
}
