<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Each table's key follows its type's `key` in `sync.models`, so the
     * scenarios can run over ULID and UUID keys alike.
     */
    public function up(): void
    {
        Schema::create('notes', function (Blueprint $table) {
            $table->syncable(config('sync.models.notes.key', 'ulid'));
            $table->string('user_id')->nullable()->index();
            $table->string('title');
            $table->boolean('flagged')->default(false);
            $table->text('body')->nullable();
            $table->unsignedInteger('plays')->default(0);
            $table->timestamps();
        });

        Schema::create('library_items', function (Blueprint $table) {
            $table->syncable(config('sync.models.library.key', 'ulid'));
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
