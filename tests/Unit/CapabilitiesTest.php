<?php

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Capability;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;

test('it creates readonly capabilities through a factory', function () {
    $capability = Capability::make('qresync', enabled: true);

    expect($capability->name())->toBe('QRESYNC');
    expect($capability->enabled())->toBeTrue();
    expect((new ReflectionClass($capability))->isReadOnly())->toBeTrue();
    expect((new ReflectionMethod(Capability::class, '__construct'))->isProtected())->toBeTrue();
});

test('it determines supported capabilities', function () {
    $capabilities = Capabilities::from(
        Capability::make('IMAP4rev1'),
        Capability::make('STARTTLS'),
        Capability::make('starttls'),
        Capability::make('AUTH=PLAIN'),
    );

    expect($capabilities->all())->toBe([
        'IMAP4REV1',
        'STARTTLS',
        'AUTH=PLAIN',
    ]);
    expect($capabilities->supports('imap4rev1'))->toBeTrue();
    expect($capabilities->supports('AUTH'))->toBeTrue();
    expect($capabilities->supports('AUTH=PLAIN'))->toBeTrue();
    expect($capabilities->supports('AUTH=LOGIN'))->toBeFalse();
    expect($capabilities->supports('START'))->toBeFalse();
    expect($capabilities->has('auth'))->toBeFalse();
    expect($capabilities->has('auth=plain'))->toBeTrue();
    expect($capabilities->has('START'))->toBeFalse();
});

test('rev2 supports built-in capabilities without advertising or enabling them separately', function (string $name) {
    $capabilities = Capabilities::from(Capability::make('IMAP4rev2'));

    expect($capabilities->supports($name))->toBeTrue();
    expect($capabilities->has($name))->toBeFalse();
    expect($capabilities->enabled($name))->toBeFalse();
    expect($capabilities->all())->toBe(['IMAP4REV2']);
})->with([
    'ENABLE', 'ESEARCH', 'IDLE', 'LIST-STATUS', 'LITERAL-', 'move',
    'NAMESPACE', 'SASL-IR', 'SEARCHRES', 'STATUS=SIZE', 'UIDPLUS', 'UNSELECT',
]);

test('rev2 requires partially incorporated extensions to be advertised separately', function (string $name) {
    $capabilities = Capabilities::from(Capability::make('IMAP4rev2'));

    expect($capabilities->supports($name))->toBeFalse();

    $capabilities = Capabilities::from(Capability::make('IMAP4rev2'), Capability::make($name));

    expect($capabilities->supports($name))->toBeTrue();
})->with(['BINARY', 'LIST-EXTENDED', 'SPECIAL-USE']);

test('it determines whether the session uses UTF-8', function (bool $expected, Capability ...$capabilities): void {
    expect(Capabilities::from(...$capabilities)->usesUtf8())->toBe($expected);
})->with([
    'rev1' => [false, Capability::make('IMAP4rev1')],
    'UTF-8 advertised' => [false, Capability::make('IMAP4rev1'), Capability::make('UTF8=ACCEPT')],
    'UTF-8 enabled' => [true, Capability::make('IMAP4rev1'), Capability::make('UTF8=ACCEPT', enabled: true)],
    'rev2 only' => [true, Capability::make('IMAP4rev2')],
    'dual-version server' => [false, Capability::make('IMAP4rev1'), Capability::make('IMAP4rev2')],
    'rev2 enabled' => [true, Capability::make('IMAP4rev1'), Capability::make('IMAP4rev2', enabled: true)],
]);

test('qresync implies condstore support without advertising or enabling it separately', function (): void {
    $capabilities = Capabilities::from(Capability::make('QRESYNC'));

    expect($capabilities->supports('condstore'))->toBeTrue();
    expect($capabilities->has('CONDSTORE'))->toBeFalse();
    expect($capabilities->enabled('CONDSTORE'))->toBeFalse();
});

test('it determines enabled capabilities', function () {
    $capabilities = Capabilities::from(
        Capability::make('QRESYNC'),
        Capability::make('AUTH=PLAIN'),
        Capability::make('auth=xoauth2', enabled: true),
    );

    expect($capabilities->enabled('QRESYNC'))->toBeFalse();
    expect($capabilities->enabled('AUTH'))->toBeFalse();
    expect($capabilities->enabled('AUTH=PLAIN'))->toBeFalse();
    expect($capabilities->enabled('AUTH=XOAUTH2'))->toBeTrue();
    expect((new ReflectionClass($capabilities))->isReadOnly())->toBeTrue();

    $items = $capabilities->items();
    $items['QRESYNC'] = Capability::make('QRESYNC', enabled: true);

    expect($capabilities->enabled('QRESYNC'))->toBeFalse();
});

test('it returns only distinct capabilities that still need enabling in request order', function (): void {
    $capabilities = Capabilities::from(
        Capability::make('QRESYNC'),
        Capability::make('UTF8=ACCEPT'),
        Capability::make('CONDSTORE', enabled: true),
    );

    expect($capabilities->toEnable('condstore', 'utf8=accept', 'qresync', 'UTF8=ACCEPT'))
        ->toBe(['UTF8=ACCEPT', 'QRESYNC']);
    expect($capabilities->enabled('QRESYNC'))->toBeFalse();
    expect($capabilities->toEnable('CONDSTORE'))->toBe([]);
    expect($capabilities->toEnable())->toBe([]);
});

test('it requires an exact advertisement even when support is implied', function (): void {
    $capabilities = Capabilities::from(Capability::make('QRESYNC'));

    expect(fn (): array => $capabilities->toEnable('qresync', 'condstore'))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capability [CONDSTORE]. IMAP server does not support it.',
    );
});

test('it accepts only capability instances', function () {
    expect(fn () => Capabilities::from('QRESYNC'))->toThrow(TypeError::class);
});
