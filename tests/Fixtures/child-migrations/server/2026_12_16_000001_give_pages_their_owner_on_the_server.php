<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations, on the server only: the owner column the phones' pages do not have.
     */
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->string('user_id')->nullable();
            $table->index(['user_id', 'sync_seq']);
        });
    }
};
