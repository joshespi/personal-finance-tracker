<?php

namespace App\Enums\Concerns;

use App\Models\User;

/** For enums that expose `feature(): ?Feature` — one definition of "is this case's module on for the user". */
trait GatedByFeature
{
    /** Whether this case's module is on for the user (a feature-less case is always eligible). */
    public function isVisibleFor(User $user): bool
    {
        $feature = $this->feature();

        return $feature === null || $user->hasFeature($feature);
    }
}
