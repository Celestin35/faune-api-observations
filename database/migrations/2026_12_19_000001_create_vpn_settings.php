<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vpn_settings', function (Blueprint $table): void {
            $table->string('name')->primary();
            $table->json('value')->nullable();
            $table->timestamp('next_check_at')->nullable();
        });

        DB::table('vpn_settings')->insert(['name' => 'probe']);
    }

    public function down(): void
    {
        Schema::dropIfExists('vpn_settings');
    }
};
