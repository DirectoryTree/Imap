<?php

namespace DirectoryTree\Imap\Enums;

enum ImapParseContext: string
{
    case ContinuationResponse = 'continuation response';
    case UntaggedResponse = 'untagged response';
    case TaggedResponse = 'tagged response';
    case List = 'list in response';
    case ResponseCode = 'bracket group in response';
    case FetchAttributes = 'FETCH attributes';
    case FetchSection = 'FETCH section';
}
