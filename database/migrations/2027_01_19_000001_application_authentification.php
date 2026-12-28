<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Application d'authentification des administrateurs (voir
 * App\Services\ApplicationAuthentification) :
 *  - secret chiffré (et secret en attente pendant la configuration) ;
 *  - dernier pas de 30 s accepté (un code ne sert qu'une fois) ;
 *  - codes de secours, seulement leur empreinte ;
 *  - mode du code de connexion en attente : email ou application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable();
            $table->text('totp_secret_attente')->nullable();
            $table->timestamp('totp_active_le')->nullable();
            $table->bigInteger('totp_dernier_pas')->nullable();
            $table->text('codes_secours')->nullable();
        });

        Schema::table('otp_connexions', function (Blueprint $table) {
            $table->string('mode', 20)->default('email');
        });
    }

    public function down(): void
    {
        Schema::table('otp_connexions', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['totp_secret', 'totp_secret_attente', 'totp_active_le', 'totp_dernier_pas', 'codes_secours']);
        });
    }
};
