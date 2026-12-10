<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Age category, eligible age range and rules (S4.1, S4.4).
     *
     * All nullable: existing tournaments keep working with no age limit.
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->string('age_category', 16)->nullable()->after('finals_format');
            $table->unsignedTinyInteger('min_age')->nullable()->after('age_category');
            $table->unsignedTinyInteger('max_age')->nullable()->after('min_age');
            $table->text('rules')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn(['age_category', 'min_age', 'max_age', 'rules']);
        });
    }
};
