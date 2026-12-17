<?php

arch('interfaces use the interface suffix')
    ->expect('DirectoryTree\Imap')
    ->interfaces()
    ->toHaveSuffix('Interface');

arch('all package methods have docblocks')
    ->expect('DirectoryTree\Imap')
    ->toHaveMethodsDocumented();

arch('the protocol client is independent of ImapEngine, Carbon and MIME parsers')
    ->expect('DirectoryTree\Imap')
    ->not->toUse([
        'DirectoryTree\ImapEngine',
        'Carbon',
        'Symfony\Component\Mime',
        'ZBateson\MailMimeParser',
    ]);
