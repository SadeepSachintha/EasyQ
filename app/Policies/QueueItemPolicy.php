<?php

namespace App\Policies;

use App\Models\QueueItem;
use App\Models\User;

class QueueItemPolicy
{
    /**
     * Determine whether the authenticated tenant user can manage queue items.
     */
    public function manage(User $user, ?QueueItem $queueItem = null): bool
    {
        return tenancy()->initialized && $user->exists;
    }
}
