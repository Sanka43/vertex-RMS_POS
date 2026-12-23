<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10d d3 (docs/m10d-spec.md §d3): one image per menu item and the POS/QR channel flag.
 * `channels` replaces the unused M10b `qr_visible` flag (backfilled; the old column stays, unread).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $t) {
            $t->string('image_path')->nullable();
            $t->string('thumb_path')->nullable();
            $t->jsonb('channels')->default(DB::raw("'[\"pos\",\"qr\"]'::jsonb"));
        });
        DB::statement("UPDATE menu_items SET channels = '[\"pos\"]'::jsonb WHERE qr_visible = false");
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_channels_check CHECK (jsonb_typeof(channels) = 'array' AND jsonb_array_length(channels) > 0 AND channels <@ '[\"pos\",\"qr\"]'::jsonb)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT IF EXISTS menu_items_channels_check');
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn(['image_path', 'thumb_path', 'channels']));
    }
};
