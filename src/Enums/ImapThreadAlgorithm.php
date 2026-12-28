<?php

namespace DirectoryTree\Imap\Enums;

enum ImapThreadAlgorithm: string
{
    case References = 'REFERENCES';
    case OrderedSubject = 'ORDEREDSUBJECT';
}
