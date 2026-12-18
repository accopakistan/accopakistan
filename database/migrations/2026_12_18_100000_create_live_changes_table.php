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
        Schema::create('live_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->string('summary', 500);
            $table->string('reason', 500)->nullable();
            $table->string('status')->default('pending');
            $table->json('payload');
            $table->longText('before')->nullable();
            $table->longText('after')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // Added here rather than by re-running the seeder, which would reset any
        // role permissions customised in production. Only Super Admin gets them.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = collect(['live_editor.use', 'live_editor.approve'])
            ->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        Role::where('name', 'Super Admin')->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
    }

    public function down(): void
    {
        Schema::dropIfExists('live_changes');
        Permission::whereIn('name', ['live_editor.use', 'live_editor.approve'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
