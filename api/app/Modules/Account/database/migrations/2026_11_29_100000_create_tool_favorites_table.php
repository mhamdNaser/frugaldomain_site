<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tools a user has starred. The tools are front-end pages, so a slug, not a
 * foreign key; ToolFavorite::SLUGS is the list a slug is checked against.
 * No soft deletes, for the same reason as saved_components.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool_slug', 64);
            $table->timestamps();

            $table->unique(['user_id', 'tool_slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_favorites');
    }
};
