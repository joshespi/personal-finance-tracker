<?php

namespace App\Enums;

use App\Models\User;

/**
 * Tabs of the Planning page, in display order (the first enabled one is the landing tab).
 * Each tab belongs to one module, so a tab disappears (404s) when its module is off.
 */
enum PlanningTab: string
{
    case DebtPayoff    = 'debt-payoff';
    case Allocator     = 'allocator';
    case EmergencyFund = 'emergency-fund';
    case Retirement    = 'retirement';

    public function label(): string
    {
        return match ($this) {
            self::DebtPayoff    => 'Debt Payoff',
            self::Allocator     => 'Allocator',
            self::EmergencyFund => 'Emergency Fund',
            self::Retirement    => 'Retirement',
        };
    }

    public function feature(): Feature
    {
        return match ($this) {
            self::DebtPayoff, self::EmergencyFund => Feature::Cash,
            self::Allocator                       => Feature::Investing,
            self::Retirement                      => Feature::Retirement,
        };
    }

    /** @return list<self> Tabs the user's enabled features allow, in display order. */
    public static function availableFor(User $user): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $user->hasFeature($t->feature())));
    }
}
