<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_domains', function (Blueprint $table) {
            $table->id();
            $table->string('domain', 253)->unique();
            $table->string('customer_id', 128)->index();
            $table->string('status', 16)->default('pending'); // pending, active, failed
            $table->string('job_id', 64)->nullable()->index();
            $table->string('health', 16)->nullable();
            $table->timestamps();
        });

        Schema::create('processed_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_events');
        Schema::dropIfExists('custom_domains');
    }
};
