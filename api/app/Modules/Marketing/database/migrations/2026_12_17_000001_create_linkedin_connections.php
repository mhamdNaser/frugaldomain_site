<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('linkedin_connections', function (Blueprint $table) {
            $table->string('provider')->primary();
            $table->string('organization_id');
            $table->string('organization_name');
            $table->string('member');
            $table->text('token');
            $table->unsignedBigInteger('expires_at');
            $table->text('scopes');
            $table->string('status');
            $table->timestamp('connected_at');
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('linkedin_connections');
    }
};
