{{-- "Paid from envelope" fields for Buy transactions. Must sit inside a form whose Alpine scope has `txType`.
     Expects $envelopes and $cashAccounts (hidden unless both are non-empty: an envelope needs an account to pay from); optional $transaction (edit). Uses x-show (not x-if) so the values
     always submit: on update an empty envelope_id clears the tag, and the server ignores it for non-Buy types. --}}
@if ($envelopes->isNotEmpty() && $cashAccounts->isNotEmpty())
    @php
        $selectedEnvelope = old('envelope_id', isset($transaction) ? $transaction->envelope_id : null);
        $selectedAccount  = old('cash_account_id',
            isset($transaction) ? $transaction->fundingWithdrawal?->cash_account_id : null)
            ?? $envelopes->firstWhere('id', (int) $selectedEnvelope)?->cash_account_id;
    @endphp
    <div x-show="txType === 'buy'" x-cloak
         x-data="{
             envelopeId: {{ Js::from((string) $selectedEnvelope) }},
             accountId: {{ Js::from((string) $selectedAccount) }},
             accountByEnvelope: {{ Js::from($envelopes->mapWithKeys(fn ($e) => [$e->id => $e->cash_account_id])) }},
             pick() {
                 const acct = this.accountByEnvelope[this.envelopeId];
                 if (acct) this.accountId = String(acct);
             },
         }"
         class="space-y-4">
        <div>
            <x-input-label for="envelope_id" value="Paid from envelope" />
            <x-select-input id="envelope_id" name="envelope_id" x-model="envelopeId" @change="pick()">
                <option value="">— None —</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}" @selected((int) $selectedEnvelope === $envelope->id)>{{ $envelope->name }}</option>
                @endforeach
            </x-select-input>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                Records a matching withdrawal charged to this envelope, so the envelope and cash drop together.
            </p>
            <x-input-error :messages="$errors->get('envelope_id')" class="mt-2" />
        </div>

        <div x-show="envelopeId" x-cloak>
            <x-input-label for="cash_account_id" value="Paid from account" />
            <x-select-input id="cash_account_id" name="cash_account_id" x-model="accountId">
                @foreach ($cashAccounts as $account)
                    <option value="{{ $account->id }}" @selected((int) $selectedAccount === $account->id)>{{ $account->name }}</option>
                @endforeach
            </x-select-input>
            <x-input-error :messages="$errors->get('cash_account_id')" class="mt-2" />
        </div>
    </div>
@endif
