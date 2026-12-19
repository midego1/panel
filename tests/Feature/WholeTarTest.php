<?php

use App\Support\Updates\WholeTar;

/** A tar header for $name, with $size as its raw 12-byte size field. */
function tarHeader(string $name, string $type, string $size): string
{
    $header = str_pad($name, 100, "\0").str_pad('0000644', 8, "\0").str_repeat(str_pad('0000000', 8, "\0"), 2)
        .$size.str_pad('00000000000', 12, "\0").str_repeat(' ', 8).$type.str_repeat("\0", 100)."ustar\x0000".str_repeat("\0", 247);

    return substr_replace($header, sprintf("%06o\0 ", array_sum(array_map('ord', str_split($header)))), 148, 8);
}

function tarEntry(string $name, string $type, string $data, ?string $size = null): string
{
    return tarHeader($name, $type, $size ?? sprintf("%011o\0", strlen($data))).str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
}

function paxRecord(string $key, string $value): string
{
    $rest = " {$key}={$value}\n";
    for ($length = strlen($rest) + 1; strlen($length.$rest) !== $length; $length++);

    return $length.$rest;
}

function isWholeTar(string $bytes): bool
{
    $tar = new WholeTar;
    array_map($tar->add(...), str_split($bytes, 700));

    return $tar->whole();
}

// Empty blocks inside the file: if its size were misread, they'd end the tar early.
dataset('file', fn () => [random_bytes(512).str_repeat("\0", 1024).random_bytes(512)]);

test('a pax header gives the size of the file after it, as for one of 8 GiB or more', function (string $data) {
    $end = str_repeat("\0", 1024);
    $pax = fn (string $size) => tarEntry('PaxHeader/database.dump', 'x', paxRecord('path', 'database.dump').paxRecord('size', $size));
    // A size too big for the header leaves 0 there; the pax header has the real one.
    $file = tarHeader('database.dump', '0', sprintf("%011o\0", 0));

    expect(isWholeTar($pax('2048').$file.$data.$end))->toBeTrue()
        ->and(isWholeTar($pax('2048').$file.substr($data, 0, 1536).$end))->toBeFalse()
        ->and(isWholeTar($pax((string) (8 * 1024 ** 3)).$file.$data.$end))->toBeFalse()
        // A pax header taken back by an empty size: the header's own size counts again.
        ->and(isWholeTar(tarEntry('PaxHeader/x', 'x', paxRecord('size', '2048').paxRecord('size', '')).tarEntry('database.dump', '0', $data).$end))->toBeTrue()
        ->and(isWholeTar(tarEntry('PaxHeader/x', 'x', '12 size=20').$file.$data.$end))->toBeFalse();
})->with('file');

test('a base-256 size, as GNU tar writes for 8 GiB or more, is read', function (string $data) {
    $end = str_repeat("\0", 1024);
    $base256 = fn (int $size) => tarHeader('database.dump', '0', "\x80\0\0\0".pack('J', $size));

    expect(isWholeTar($base256(2048).$data.$end))->toBeTrue()
        ->and(isWholeTar($base256(2048).substr($data, 0, 1536).$end))->toBeFalse()
        ->and(isWholeTar($base256(8 * 1024 ** 3).$data.$end))->toBeFalse();
})->with('file');

test('a size too big to add the padding to is turned down, not overflowed', function () {
    $end = str_repeat("\0", 1024);
    $base256 = fn (int $size) => tarHeader('database.dump', '0', "\x80\0\0\0".pack('J', $size));
    $pax = fn (string $size) => tarEntry('PaxHeader/database.dump', 'x', paxRecord('size', $size)).tarHeader('database.dump', '0', sprintf("%011o\0", 0));

    foreach ([$base256(PHP_INT_MAX), $base256(PHP_INT_MAX - 510), $base256(PHP_INT_MAX - 511), $pax((string) PHP_INT_MAX), $pax('99999999999999999999'), $pax((string) (PHP_INT_MAX - 511))] as $header) {
        expect(isWholeTar($header.random_bytes(512).$end))->toBeFalse();
    }
});

test('GNU long names and pax headers aren’t counted as files', function (string $data) {
    $end = str_repeat("\0", 1024);
    $longName = tarEntry('././@LongLink', 'L', str_repeat('a/', 80)."database.dump\0");
    $pax = tarEntry('PaxHeader/database.dump', 'x', paxRecord('path', 'database.dump'));
    $global = tarEntry('pax_global_header', 'g', paxRecord('comment', 'made by a test'));
    $file = tarEntry('database.dump', '0', $data);

    expect(isWholeTar($longName.$end))->toBeFalse()
        ->and(isWholeTar($pax.$end))->toBeFalse()
        ->and(isWholeTar($global.$end))->toBeFalse()
        ->and(isWholeTar($longName.$file.$end))->toBeTrue()
        ->and(isWholeTar($global.$pax.$file.$end))->toBeTrue()
        // A long name with its file cut off after a whole file is still cut short.
        ->and(isWholeTar($file.$longName.$end))->toBeFalse();
})->with('file');
