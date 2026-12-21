<?php

declare(strict_types=1);

use Peoplelogy\XeroBridge\Support\Setting;

/*
| Every new setting reads the RAW env value through Setting, so a missing key,
| a blank line and a mistyped value all end on the documented default and
| none of them throws.
*/

it('reads a switch the way people write one, and falls back on anything else', function (mixed $raw, bool $expected) {
    expect(Setting::bool($raw, false))->toBe($expected);
})->with([
    'true' => ['true', true],
    'TRUE with spaces' => ['  TRUE ', true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    '1' => ['1', true],
    'int 1' => [1, true],
    'bool true' => [true, true],
    'false' => ['false', false],
    'off' => ['off', false],
    '0' => ['0', false],
]);

it('gives the default for a switch that is missing, blank or not a switch', function (mixed $raw) {
    expect(Setting::bool($raw, true))->toBeTrue()
        ->and(Setting::bool($raw, false))->toBeFalse();
})->with([
    'missing' => [null],
    'blank' => [''],
    'spaces' => ['   '],
    'a word' => ['enabled please'],
    'another number' => [7],
    'an array' => [[]],
]);

it('keeps a number inside its limits and falls back on anything that is not a whole number', function () {
    expect(Setting::int('12', 9, 2, 50))->toBe(12)
        ->and(Setting::int(' 12 ', 9, 2, 50))->toBe(12)
        ->and(Setting::int('500', 9, 2, 50))->toBe(50)
        ->and(Setting::int('-3', 9, 2, 50))->toBe(2)
        ->and(Setting::int(null, 9, 2, 50))->toBe(9)
        ->and(Setting::int('', 9, 2, 50))->toBe(9)
        ->and(Setting::int('twelve', 9, 2, 50))->toBe(9)
        ->and(Setting::int('1.5', 9, 2, 50))->toBe(9);
});

it('accepts a choice in any case and falls back on one it does not know', function () {
    expect(Setting::choice('Number', ['email', 'number'], 'email'))->toBe('number')
        ->and(Setting::choice(' EMAIL ', ['email', 'number'], 'number'))->toBe('email')
        ->and(Setting::choice('emial', ['email', 'number'], 'email'))->toBe('email')
        ->and(Setting::choice(null, ['email', 'number'], 'email'))->toBe('email')
        ->and(Setting::choice('', ['email', 'number'], 'email'))->toBe('email');
});

it('treats a blank string as missing', function () {
    expect(Setting::string('  ', 'fallback'))->toBe('fallback')
        ->and(Setting::string(null, null))->toBeNull()
        ->and(Setting::string(' AccountNumber ', null))->toBe('AccountNumber');
});

/*
| "Understood" must mean exactly "read by the reader": a status line calling a
| value understood while the reader ignored it would hide the very typo it
| exists to show. So each check is held to its reader on the same values.
*/

dataset('raw setting values', [
    'true' => ['true'], 'FALSE' => ['FALSE'], 'on' => ['on'], 'no' => [' no '], '1' => ['1'], '0' => ['0'],
    'int 0' => [0], 'int 1' => [1], 'int 2' => [2], 'int -3' => [-3], 'bool' => [false], 'digits' => ['30'],
    'negative' => ['-5'], 'decimal' => ['1.5'], 'word' => ['maybe'], 'email' => ['Email'], 'number' => [' number '],
    'float' => [1.0], 'array' => [['true']], 'object' => [new stdClass],
]);

it('calls a switch understood exactly when bool() reads it', function (mixed $raw) {
    expect(Setting::readsAsBool($raw))->toBe(Setting::bool($raw, true) === Setting::bool($raw, false));
})->with('raw setting values');

it('calls a number understood exactly when int() reads it', function (mixed $raw) {
    expect(Setting::readsAsInt($raw))
        ->toBe(Setting::int($raw, 1, PHP_INT_MIN, PHP_INT_MAX) === Setting::int($raw, 2, PHP_INT_MIN, PHP_INT_MAX));
})->with('raw setting values');

it('calls a choice understood exactly when choice() reads it', function (mixed $raw) {
    expect(Setting::readsAsChoice($raw, ['email', 'number']))
        ->toBe(Setting::choice($raw, ['email', 'number'], 'unset') !== 'unset');
})->with('raw setting values');

it('describes a setting as on its default, set, or not understood', function (mixed $raw, bool $understood, string $state) {
    expect(Setting::row('X_SETTING', $raw, $understood, 'in use', 'fallback', 'a or b')['state'])->toBe($state);
})->with([
    'missing' => [null, false, Setting::DEFAULT],
    'blank' => ['  ', false, Setting::DEFAULT],
    'read' => ['a', true, Setting::SET],
    'not read' => ['c', false, Setting::NOT_UNDERSTOOD],
]);

it('warns only about a setting it did not understand, and never repeats its value', function () {
    $typo = Setting::row('X_SETTING', 'sk_live_typed_into_the_wrong_line', false, false, false, 'true or false');

    expect(Setting::warning($typo))
        ->toBe('X_SETTING is set to something this package does not recognise, so its default (false) is in use. '
            .'It takes true or false.')
        ->not->toContain('sk_live')
        ->and(Setting::warning(Setting::row('X_SETTING', 'true', true, true, false, 'true or false')))->toBeNull()
        ->and(Setting::warning(Setting::row('X_SETTING', null, false, false, false, 'true or false')))->toBeNull();
});

it('shows a value in words', function () {
    expect(Setting::show(null))->toBe('none')
        ->and(Setting::show(true))->toBe('true')
        ->and(Setting::show(false))->toBe('false')
        ->and(Setting::show(9))->toBe('9')
        ->and(Setting::show('POBOX'))->toBe('POBOX');
});
