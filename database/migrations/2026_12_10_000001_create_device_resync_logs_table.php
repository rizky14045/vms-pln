<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Log proses "kirim ulang data & foto ke perangkat" dari daftar karyawan / visitor.
     * Satu baris per percobaan per user; user yang sudah punya baris status
     * 'success' tidak akan diproses lagi.
     */
    public function up(): void
    {
        Schema::create('device_resync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('registered_person_id')->nullable();
            $table->string('card_no')->nullable();
            $table->string('photo_source')->nullable();
            $table->text('old_person_image')->nullable();
            $table->string('new_person_image')->nullable();
            $table->string('status', 20)->index(); // success | failed
            $table->string('step', 50)->nullable();
            $table->text('message')->nullable();
            $table->json('responses')->nullable();
            $table->unsignedBigInteger('processed_by')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_resync_logs');
    }
};
