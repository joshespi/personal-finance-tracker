<?php

namespace App\Support;

use App\Models\CashAccount;
use App\Models\Envelope;

/** What pays for a buy: the envelope it is budgeted from and the account the cash leaves. */
final readonly class EnvelopeFunding
{
    public function __construct(
        public Envelope $envelope,
        public CashAccount $account,
    ) {}
}
