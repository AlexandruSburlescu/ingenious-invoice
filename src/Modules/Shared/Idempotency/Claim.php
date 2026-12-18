<?php

declare(strict_types=1);

namespace Modules\Shared\Idempotency;

/**
 * What happened when a request tried to take an idempotency key.
 */
enum Claim
{
    /** The key is ours: run the request. */
    case Acquired;

    /** The same request already finished: replay its response. */
    case Completed;

    /** The same request is still running elsewhere. */
    case InProgress;

    /** The key was already used for a different request. */
    case Mismatch;
}
