<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Links the cash withdrawal that paid for an envelope investment to the portfolio buy it
        // funded, so deleting either leg removes both (see the models' deleting hooks). Rows
        // created before this migration stay unlinked and behave as before.
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->foreignId('investment_transaction_id')->nullable()->after('linked_transaction_id')
                ->constrained('transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_transactions', function (Blueprint $table) {
            $table->dropForeign(['investment_transaction_id']);
            $table->dropColumn('investment_transaction_id');
        });
    }
};
