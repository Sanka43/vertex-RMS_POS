<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** M9 platform 2FA (docs/m9-2fa.md). */
return new class extends Migration
{
    public function up(): void
    {
        // A row exists only once enrolment is confirmed.
        Schema::create('platform_two_factor', function (Blueprint $t) {
            $t->foreignUuid('user_id')->primary()->constrained('platform_users')->cascadeOnDelete();
            $t->text('secret_encrypted');
            $t->unsignedBigInteger('last_used_step'); // RFC 6238 time step; only a later one is accepted
            $t->timestampTz('enabled_at');
        });

        Schema::create('platform_recovery_codes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('user_id')->constrained('platform_users')->cascadeOnDelete();
            $t->char('code_hash', 64);
            $t->timestampTz('used_at')->nullable();
            $t->timestampTz('created_at');
            $t->unique(['user_id', 'code_hash']);
        });

        Schema::create('platform_login_challenges', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('user_id')->constrained('platform_users')->cascadeOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->string('next', 10); // verify | enroll
            $t->text('secret_encrypted')->nullable(); // enroll: the key waiting for its first code
            $t->unsignedSmallInteger('failures')->default(0);
            $t->timestampTz('expires_at')->index();
            $t->timestampTz('created_at');
        });

        // Null for tokens issued before 2FA: the guard refuses them.
        Schema::table('platform_access_tokens', fn (Blueprint $t) => $t->timestampTz('two_factor_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('platform_access_tokens', fn (Blueprint $t) => $t->dropColumn('two_factor_at'));
        foreach (['platform_login_challenges', 'platform_recovery_codes', 'platform_two_factor'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
