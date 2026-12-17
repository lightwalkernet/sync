<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entries, on the server and the phones alike.
     */
    public function up(): void
    {
        Schema::create('entries', function (Blueprint $table) {
            $table->syncable('uuid');
            $table->string('user_id')->nullable()->index();
            $table->string('title');
            $table->boolean('done')->default(false);
            $table->text('body')->nullable();
            $table->timestamps();
        });
    }
};
