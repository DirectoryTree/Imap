<?php

namespace DirectoryTree\Imap\Enums;

enum ImapAuthMechanism: string
{
    case Plain = 'PLAIN';
    case XOAuth2 = 'XOAUTH2';
    case External = 'EXTERNAL';
}
