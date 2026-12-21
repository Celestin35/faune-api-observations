<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OWNED_TABLES = [
        'data_collections', 'monitoring_rules', 'import_jobs', 'collection_coverages', 'source_sync_states', 'external_fetch_jobs',
    ];

    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username', 40)->unique();
            $table->string('password');
            $table->string('role', 20)->default('user');
            $table->timestampTz('approved_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('must_change_password')->default(false);
            $table->unsignedBigInteger('session_version')->default(0);
            $table->string('map_background', 20)->default('standard');
            $table->rememberToken();
            $table->timestampsTz();
        });

        Schema::create('account_settings', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('initialized_at')->nullable();
            $table->foreignId('inbound_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::table('account_settings')->insert(['id' => 1]);

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('account_rate_limits', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        foreach (self::OWNED_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                $table->index(['user_id', 'id']);
            });
        }
        Schema::table('collection_coverages', function (Blueprint $table): void {
            $table->index(['user_id', 'zone_hash', 'source', 'taxon_id'], 'coverages_owner_search_index');
        });

        Schema::create('user_observations', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('observation_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'observation_id']);
            $table->index('observation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_observations');
        Schema::table('collection_coverages', fn (Blueprint $table) => $table->dropIndex('coverages_owner_search_index'));
        foreach (self::OWNED_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['user_id', 'id']);
                $table->dropConstrainedForeignId('user_id');
            });
        }

        Schema::dropIfExists('account_rate_limits');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('account_settings');
        Schema::dropIfExists('users');
    }
};
