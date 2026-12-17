<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The seeding mark, on a phone's table only.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->syncableSeedingMark();
        });
    }
};
