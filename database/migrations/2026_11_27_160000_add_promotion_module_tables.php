<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('manage promotion');

        foreach (['admin', 'super_admin', 'company', 'editor'] as $roleName) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->givePermissionTo('manage promotion');
            }
        }

        Schema::create('promotion_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('proposer_token_id')->nullable()->index();
            $table->string('target_type', 64);
            $table->unsignedBigInteger('target_id');
            $table->string('locale', 16)->nullable();
            $table->string('action', 64);
            $table->json('payload')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['target_type', 'target_id']);
        });

        Schema::create('search_insights', function (Blueprint $table) {
            $table->id();
            $table->string('page_url', 2048);
            $table->string('query', 512)->nullable();
            $table->string('locale', 16)->nullable()->index();
            $table->unsignedInteger('clicks')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->decimal('ctr', 8, 4)->nullable();
            $table->decimal('position', 8, 2)->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->string('content_type', 64)->nullable();
            $table->unsignedBigInteger('content_id')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->timestamps();

            $table->index(['content_type', 'content_id']);
            $table->index(['window_start', 'window_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_insights');
        Schema::dropIfExists('promotion_proposals');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $perm = Permission::where('name', 'manage promotion')->first();
        if ($perm) {
            $perm->roles()->detach();
            $perm->delete();
        }
    }
};
