<?php

namespace DirectoryTree\Imap\Enums;

enum ImapAuthMechanism: string
{
    case XOAuth2 = 'XOAUTH2';
    case External = 'EXTERNAL';
    case Plain = 'PLAIN';
}
