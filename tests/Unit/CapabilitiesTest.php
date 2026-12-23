<?php

use DirectoryTree\Imap\Capabilities;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;

test('a response without a capability list leaves the advertised names unknown', function () {
    $greeting = new UntaggedResponse([new Atom('*'), new Atom('OK')]);

    $capabilities = Capabilities::fromResponse($greeting);

    expect($capabilities->isKnown())->toBeFalse();
    expect($capabilities->advertised())->toBe([]);
    expect($capabilities->enabled())->toBe([]);
});

test('advertised names can be read directly from a capability response', function () {
    $response = new UntaggedResponse([
        new Atom('*'), new Atom('CAPABILITY'), new Atom('IMAP4rev1'), new Atom('idle'),
    ]);

    $capabilities = Capabilities::fromResponse($response);

    expect($capabilities->isKnown())->toBeTrue();
    expect($capabilities->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    expect($capabilities->enabled())->toBe([]);
});

test('it determines supported capabilities', function () {
    $capabilities = Capabilities::from('IMAP4rev1', 'STARTTLS', 'starttls', 'AUTH=PLAIN');

    expect($capabilities->advertised())->toBe([
        'IMAP4REV1',
        'STARTTLS',
        'AUTH=PLAIN',
    ]);
    expect($capabilities->isSupported('imap4rev1'))->toBeTrue();
    expect($capabilities->isSupported('AUTH'))->toBeTrue();
    expect($capabilities->isSupported('AUTH=PLAIN'))->toBeTrue();
    expect($capabilities->isSupported('AUTH=LOGIN'))->toBeFalse();
    expect($capabilities->isSupported('START'))->toBeFalse();
    expect($capabilities->isAdvertised('auth'))->toBeFalse();
    expect($capabilities->isAdvertised('auth=plain'))->toBeTrue();
    expect($capabilities->isAdvertised('START'))->toBeFalse();
});

test('rev2 supports built-in capabilities without advertising or enabling them separately', function (string $name) {
    $capabilities = Capabilities::from('IMAP4rev2');

    expect($capabilities->isSupported($name))->toBeTrue();
    expect($capabilities->isAdvertised($name))->toBeFalse();
    expect($capabilities->isEnabled($name))->toBeFalse();
    expect($capabilities->advertised())->toBe(['IMAP4REV2']);
})->with([
    'ENABLE', 'ESEARCH', 'IDLE', 'LIST-STATUS', 'LITERAL-', 'move',
    'NAMESPACE', 'SASL-IR', 'SEARCHRES', 'STATUS=SIZE', 'UIDPLUS', 'UNSELECT',
]);

test('rev2 requires partially incorporated extensions to be advertised separately', function (string $name) {
    $capabilities = Capabilities::from('IMAP4rev2');

    expect($capabilities->isSupported($name))->toBeFalse();

    $capabilities = Capabilities::from('IMAP4rev2', $name);

    expect($capabilities->isSupported($name))->toBeTrue();
})->with(['BINARY', 'LIST-EXTENDED', 'SPECIAL-USE']);

test('it determines whether the session uses UTF-8', function (array $advertised, array $enabled, bool $expected) {
    $capabilities = Capabilities::from(...$advertised)->withEnabled(...$enabled);

    expect($capabilities->usesUtf8())->toBe($expected);
})->with([
    'rev1' => [['IMAP4rev1'], [], false],
    'UTF-8 advertised' => [['IMAP4rev1', 'UTF8=ACCEPT'], [], false],
    'UTF-8 enabled' => [['IMAP4rev1', 'UTF8=ACCEPT'], ['UTF8=ACCEPT'], true],
    'rev2 only' => [['IMAP4rev2'], [], true],
    'dual-version server' => [['IMAP4rev1', 'IMAP4rev2'], [], false],
    'rev2 enabled' => [['IMAP4rev1', 'IMAP4rev2'], ['IMAP4rev2'], true],
]);

test('UTF8=ONLY implies support for enabling UTF8=ACCEPT', function () {
    $capabilities = Capabilities::from('IMAP4rev1', 'ENABLE', 'utf8=only');

    expect($capabilities->isAdvertised('UTF8=ONLY'))->toBeTrue();
    expect($capabilities->isAdvertised('UTF8=ACCEPT'))->toBeFalse();
    expect($capabilities->isSupported('utf8=accept'))->toBeTrue();
    expect($capabilities->toEnable('utf8=accept', 'UTF8=ACCEPT'))->toBe(['UTF8=ACCEPT']);
    expect($capabilities->usesUtf8())->toBeFalse();
});

test('UTF8=ONLY cannot be requested as an ENABLE option', function () {
    $capabilities = Capabilities::from('IMAP4rev1', 'ENABLE', 'UTF8=ONLY');

    expect(fn () => $capabilities->toEnable('utf8=only'))
        ->toThrow(InvalidArgumentException::class, 'UTF8=ACCEPT');
});

test('qresync implies condstore support without advertising or enabling it separately', function (array $advertised, array $enabled) {
    $capabilities = Capabilities::from(...$advertised)->withEnabled(...$enabled);

    expect($capabilities->isSupported('condstore'))->toBeTrue();
    expect($capabilities->isAdvertised('CONDSTORE'))->toBeFalse();
    expect($capabilities->isEnabled('CONDSTORE'))->toBeFalse();
})->with([
    'advertised' => [['QRESYNC'], []],
    'enabled' => [[], ['QRESYNC']],
]);

test('enabled LITERAL+ still implies LITERAL- after a capability refresh', function () {
    $capabilities = Capabilities::from('IMAP4rev1', 'LITERAL+')
        ->withEnabled('LITERAL+')
        ->withAdvertised('IMAP4rev1');

    expect($capabilities->isSupported('LITERAL+'))->toBeTrue();
    expect($capabilities->isSupported('LITERAL-'))->toBeTrue();
});

test('enabled extensions leave the advertised capabilities and previous snapshot unchanged', function () {
    $advertised = Capabilities::from('QRESYNC', 'AUTH=PLAIN', 'AUTH=XOAUTH2');

    $capabilities = $advertised->withEnabled('auth=xoauth2');

    expect($advertised->isEnabled('AUTH=XOAUTH2'))->toBeFalse();
    expect($capabilities->advertised())->toBe($advertised->advertised());
    expect($capabilities->isEnabled('QRESYNC'))->toBeFalse();
    expect($capabilities->isEnabled('AUTH'))->toBeFalse();
    expect($capabilities->isEnabled('AUTH=PLAIN'))->toBeFalse();
    expect($capabilities->isEnabled('AUTH=XOAUTH2'))->toBeTrue();
    expect((new ReflectionClass($capabilities))->isReadOnly())->toBeTrue();
});

test('advertised names replace the previous list while enabled names accumulate', function () {
    $original = Capabilities::from('imap4rev1', 'IDLE')->withEnabled('utf8=accept');

    $updated = $original
        ->withAdvertised('IMAP4rev1', 'move', 'MOVE')
        ->withEnabled('QRESYNC', 'condstore', 'UTF8=ACCEPT', 'qresync');

    expect($original->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    expect($original->enabled())->toBe(['UTF8=ACCEPT']);
    expect($updated->advertised())->toBe(['IMAP4REV1', 'MOVE']);
    expect($updated->enabled())->toBe(['UTF8=ACCEPT', 'QRESYNC', 'CONDSTORE']);
    expect($updated->isEnabled('utf8=accept'))->toBeTrue();
});

test('forgetting the advertised list is distinct from receiving an empty list', function () {
    $capabilities = Capabilities::from('IMAP4rev1', 'UTF8=ACCEPT')->withEnabled('UTF8=ACCEPT');

    $unknown = $capabilities->withoutAdvertised();
    $empty = $capabilities->withAdvertised();

    expect($capabilities->isKnown())->toBeTrue();
    expect($unknown->isKnown())->toBeFalse();
    expect($unknown->advertised())->toBe([]);
    expect($unknown->usesUtf8())->toBeTrue();
    expect($empty->isKnown())->toBeTrue();
    expect($empty->advertised())->toBe([]);
    expect($empty->usesUtf8())->toBeTrue();
});

test('it returns only distinct capabilities that still need enabling in request order', function () {
    $capabilities = Capabilities::from('QRESYNC', 'UTF8=ACCEPT', 'CONDSTORE')->withEnabled('CONDSTORE');

    expect($capabilities->toEnable('condstore', 'utf8=accept', 'qresync', 'UTF8=ACCEPT'))
        ->toBe(['UTF8=ACCEPT', 'QRESYNC']);
    expect($capabilities->isEnabled('QRESYNC'))->toBeFalse();
    expect($capabilities->toEnable('CONDSTORE'))->toBe([]);
    expect($capabilities->toEnable())->toBe([]);
});

test('enabling condstore requires an exact advertisement even when qresync implies support', function () {
    $capabilities = Capabilities::from('QRESYNC');

    expect(fn (): array => $capabilities->toEnable('qresync', 'condstore'))->toThrow(
        ImapCapabilityException::class,
        'Unable to enable capability [CONDSTORE]. The IMAP server did not advertise it.',
    );
});

test('requiring a capability uses the same rules as checking support', function () {
    $capabilities = Capabilities::from('QRESYNC');

    $capabilities->require('condstore');

    expect(fn () => $capabilities->require('IDLE'))->toThrow(ImapCapabilityException::class, 'IDLE');
});

test('requiring an enabled capability needs confirmation from the server', function () {
    $capabilities = Capabilities::from('QRESYNC');

    $capabilities->require('QRESYNC');

    expect(fn () => $capabilities->require('QRESYNC', enabled: true))->toThrow(
        ImapCapabilityException::class,
        'The IMAP server has not enabled [QRESYNC] on this connection.',
    );

    $capabilities->withEnabled('QRESYNC')->require('qresync', enabled: true);
});
