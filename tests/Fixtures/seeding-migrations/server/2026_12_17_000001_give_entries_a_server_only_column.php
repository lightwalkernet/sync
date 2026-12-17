<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A column the phones do not have, as a newer server's might be.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->string('reviewed_by')->nullable();
        });
    }
};
