<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dependency_lifecycles', function (Blueprint $table) {
            $table->string('product', 32);
            $table->string('provider', 32);
            $table->primary(['product', 'provider']);
            $table->json('releases');
            $table->timestamp('synced_at');
            $table->timestamp('failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dependency_lifecycles');
    }
};
