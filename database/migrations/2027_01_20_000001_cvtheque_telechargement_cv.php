<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CVthèque : le candidat autorise (ou non) les entreprises abonnées à télécharger
 * son CV ; chaque téléchargement est noté (le candidat voit qui, l'entreprise a un plafond par jour).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('cvtheque_cv')->default(false);
        });

        Schema::create('cvtheque_telechargements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entreprise_id')->constrained('entreprises')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recherche', 80)->nullable();
            $table->timestamps();
            $table->index(['entreprise_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cvtheque_telechargements');
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('cvtheque_cv');
        });
    }
};
