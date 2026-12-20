<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** M8 platform operator tokens (docs/m8-spec.md "Control migrations"): same shape as tenant personal_access_tokens. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->uuidMorphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampTz('expires_at')->nullable()->index();
            $t->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_access_tokens');
    }
};
