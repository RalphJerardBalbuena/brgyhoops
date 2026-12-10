<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entry fee per tournament and one proof-of-payment record per team (S4.3).
     *
     * Existing tournaments get a ₱0 fee (free), so nothing already approved
     * is affected. Proof images live on the private "local" disk; only the
     * relative path is stored here.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->decimal('entry_fee', 10, 2)->default(0)->after('prize_pool');
        });

        Schema::create('team_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tournament_id')->constrained()->cascadeOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();

            $table->decimal('amount', 10, 2);
            $table->string('proof_path');
            $table->string('proof_mime', 64);

            $table->string('status', 16)->default('pending')->index();
            $table->text('admin_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->timestamps();

            // One payment submission per team (a team belongs to one tournament).
            $table->unique('team_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_payments');

        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('entry_fee');
        });
    }
};
