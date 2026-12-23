<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_alert_control', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('generation')->default(0);
        });

        DB::table('registration_alert_control')->insert(['id' => 1]);

        Schema::create('registration_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamp('occurred_at');
            $table->string('status', 16)->default('pending')->index();
            $table->uuid('reservation_id')->nullable();
            $table->unsignedBigInteger('generation')->nullable();
            $table->timestamp('reserved_until')->nullable();
            $table->timestamp('sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_alerts');
        Schema::dropIfExists('registration_alert_control');
    }
};
