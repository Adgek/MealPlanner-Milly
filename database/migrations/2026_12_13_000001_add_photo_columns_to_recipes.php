<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A photo of the dish, one per recipe (MM-35).
 *
 *   - **`recipes.photo`**: the photo's key, a ULID. The files are on the machine at
 *     home, on the `photos` disk (storage/app/photos), as `<key>-large.jpg` for
 *     tonight's card and `<key>-small.jpg`, a square, for the round thumbnails. A new
 *     photo always gets a new key, so a file is never rewritten in place: a backup
 *     that holds a key holds the picture that key meant. Null means no photo.
 *   - **`recipes.photo_link`**: where a linked photo was downloaded from, so the
 *     household can see what they pasted. Null for an upload. It is only a note:
 *     the picture itself is the copy made when the recipe was saved, so the site
 *     going away changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->string('photo', 26)->nullable()->after('to_check');
            $table->string('photo_link', 2048)->nullable()->after('photo');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn(['photo', 'photo_link']);
        });
    }
};
