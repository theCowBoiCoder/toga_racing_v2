<?php

namespace App\Enums;

/** Progress of creating something in Discord exactly once. */
enum PublishState: string
{
    case Queued = 'queued';
    case Sending = 'sending';
    case Published = 'published';
    case Failed = 'failed';
    // Discord may or may not have acted. A person has to check before anything is sent again.
    case Uncertain = 'uncertain';

    /** True while a message might exist that we do not yet know about. */
    public function isInFlight(): bool
    {
        return in_array($this, [self::Queued, self::Sending, self::Uncertain], true);
    }
}
