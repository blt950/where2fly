<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('efbx_device_codes', function (Blueprint $table) {
            $table->id();
            $table->string('device_code', 64)->unique(); // sha256: the app holds the code itself
            $table->string('user_code', 8)->unique();
            $table->string('device', 64);
            // Set once someone approves it
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('efbx_device_codes');
    }
};
