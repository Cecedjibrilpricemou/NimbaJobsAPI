<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Messagerie de contact : statut des messages de l'accueil, réponses de
 * l'équipe et du visiteur (conversation par lien sécurisé, sans compte).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('profil', 20)->nullable()->after('email');
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->string('statut', 20)->default('nouveau')->index()->after('message');
            $table->timestamp('lu_le')->nullable();
            $table->string('jeton_hash', 64)->nullable()->unique();
            $table->timestamp('jeton_expire_le')->nullable();
            $table->timestamp('derniere_activite_le')->nullable()->index();
        });
        DB::table('messages')->update(['statut' => 'lu', 'derniere_activite_le' => DB::raw('created_at')]);

        Schema::create('message_reponses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->string('auteur', 10); // equipe | visiteur
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('contenu');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_reponses');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['profil', 'statut', 'lu_le', 'jeton_hash', 'jeton_expire_le', 'derniere_activite_le']);
        });
    }
};
