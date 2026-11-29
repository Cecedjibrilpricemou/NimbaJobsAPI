<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2 — corrections du schéma.
 *
 * 1. profiles.telephone : integer -> string(20)
 *    Un numéro n'est pas un nombre : en integer, le "+224" et les zéros
 *    de tête étaient perdus (ex. "+224 620 00 00 00" impossible à stocker).
 *
 * 2. candidatures.lettre_motivation : string(255) -> text
 *    255 caractères, c'est deux phrases : trop court pour une lettre.
 *
 * 3. candidatures.cv : reste un string, mais contient désormais le CHEMIN
 *    du fichier PDF stocké dans storage/app/private/cvs (jamais public).
 *
 * 4. Index unique (user_id, offre_id) : un étudiant ne peut postuler
 *    qu'une seule fois à une même offre, garanti par la base elle-même
 *    (le contrôle PHP seul ne protège pas contre deux clics simultanés).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('telephone', 20)->nullable()->change();
        });

        Schema::table('candidatures', function (Blueprint $table) {
            $table->text('lettre_motivation')->nullable()->change();
            $table->unique(['user_id', 'offre_id'], 'candidatures_user_offre_unique');
        });
    }

    public function down(): void
    {
        Schema::table('candidatures', function (Blueprint $table) {
            $table->dropUnique('candidatures_user_offre_unique');
            $table->string('lettre_motivation')->nullable()->change();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->integer('telephone')->nullable()->change();
        });
    }
};
