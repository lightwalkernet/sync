<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->syncable();
            $table->string('user_id')->nullable()->index();
            $table->string('title');
            $table->boolean('flagged')->default(false);
            $table->text('body')->nullable();
            $table->unsignedInteger('plays')->default(0);
            $table->timestamps();
        });

        Schema::create('library_items', function (Blueprint $table) {
            $table->syncable();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->syncable();
            $table->string('name');
            $table->timestamps();
        });
    }
};
