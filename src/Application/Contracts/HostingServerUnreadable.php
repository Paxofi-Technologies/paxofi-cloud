<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** The server gave no usable reading; the code is fixed and never the server's own text (HO-15). */
final class HostingServerUnreadable extends \RuntimeException
{
    public const string UNREACHABLE = 'unreachable';
    public const string REFUSED = 'refused';
    public const string BAD_ANSWER = 'bad_answer';
    /** No WHM token is saved for this server; nothing was sent. */
    public const string NO_TOKEN = 'no_token';
    /** Staff have not set the server's disk space for accounts, so no disk figure can be worked out; nothing was sent. */
    public const string NO_DISK_SIZE = 'no_disk_size';

    /** @param self::* $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Hosting server unreadable: ' . $reason);
    }
}
