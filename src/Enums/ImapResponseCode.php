<?php

namespace DirectoryTree\Imap\Enums;

enum ImapResponseCode: string
{
    case Alert = 'ALERT';
    case AppendUid = 'APPENDUID';
    case AuthenticationFailed = 'AUTHENTICATIONFAILED';
    case BadCharset = 'BADCHARSET';
    case BadUrl = 'BADURL';
    case Capability = 'CAPABILITY';
    case Closed = 'CLOSED';
    case CopyUid = 'COPYUID';
    case HighestModSeq = 'HIGHESTMODSEQ';
    case MailboxId = 'MAILBOXID';
    case MessageLimit = 'MESSAGELIMIT';
    case Modified = 'MODIFIED';
    case NoModSeq = 'NOMODSEQ';
    case NotSaved = 'NOTSAVED';
    case PermanentFlags = 'PERMANENTFLAGS';
    case ReadOnly = 'READ-ONLY';
    case ReadWrite = 'READ-WRITE';
    case Referral = 'REFERRAL';
    case TryCreate = 'TRYCREATE';
    case UidNext = 'UIDNEXT';
    case UidRequired = 'UIDREQUIRED';
    case UidValidity = 'UIDVALIDITY';
    case Unseen = 'UNSEEN';
}
