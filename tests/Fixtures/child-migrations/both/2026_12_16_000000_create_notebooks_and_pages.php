<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations, on the server and the phones alike. A page's place in its notebook is
     * unique, so a row can clash with another under a different id.
     */
    public function up(): void
    {
        Schema::create('notebooks', function (Blueprint $table) {
            $table->syncable(config('sync.models.notebooks.key', 'ulid'));
            $table->string('user_id')->nullable()->index();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('pages', function (Blueprint $table) {
            $table->syncable(config('sync.models.pages.key', 'ulid'));
            $table->string('notebook_id')->index();
            $table->unsignedInteger('position');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->unique(['notebook_id', 'position']);
        });
    }
};
