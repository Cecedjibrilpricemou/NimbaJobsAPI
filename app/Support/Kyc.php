<?php

namespace App\Support;

use App\Models\Entreprise;

/**
 * Règles du KYC des entreprises, valables dans tous les pays d'Afrique :
 * registre du commerce (RCCM ou équivalent) et identifiant fiscal (NIF, IFU, NINEA, TIN…).
 */
class Kyc
{
    public const FORMES = [
        'sarl' => 'SARL', 'sa' => 'SA', 'sas' => 'SAS', 'suarl' => 'SUARL',
        'ei' => 'Entreprise individuelle', 'ong' => 'ONG / association', 'public' => 'Établissement public',
        // Petits métiers et commerces sans RCCM ni NIF (couture, menuiserie, boutique…)
        'informel' => 'Activité informelle (atelier, boutique, artisan)',
    ];

    /** Formes juridiques sans registre du commerce ni identifiant fiscal obligatoires */
    public const SANS_RCCM_NIF = ['ong', 'public', 'informel'];

    public const TYPES_DOCUMENTS = [
        'rccm'     => 'Registre du commerce (RCCM ou équivalent) / attestation d\'immatriculation',
        'nif'      => 'Attestation d\'identifiant fiscal (NIF, IFU, NINEA ou équivalent)',
        'agrement' => 'Récépissé ou agrément (ONG / association)',
        'identite' => 'Pièce d\'identité du responsable (CNI ou passeport)',
        'mandat'   => 'Mandat ou attestation d\'emploi du responsable',
        'statuts'  => 'Statuts de l\'entreprise',
        'atelier'  => 'Photo de l\'atelier, de la boutique ou du lieu d\'activité',
    ];

    /** Statuts où l'entreprise peut modifier son dossier */
    public const STATUTS_MODIFIABLES = ['brouillon', 'a_completer', 'annuler'];

    /** Pièces obligatoires selon la forme juridique et le rôle du responsable. */
    public static function piecesObligatoires(Entreprise $e): array
    {
        $pieces = match ($e->forme_juridique) {
            'ong'    => ['agrement', 'identite'],
            'public' => ['identite', 'mandat'],
            'informel' => ['identite', 'atelier'],
            default  => ['rccm', 'nif', 'identite'],
        };
        // Le déclarant n'est pas le représentant légal : il doit justifier son mandat
        if (!$e->resp_representant_legal && !in_array('mandat', $pieces, true)) {
            $pieces[] = 'mandat';
        }
        return $pieces;
    }

    /** Champs obligatoires manquants (pour soumettre le dossier). */
    public static function champsManquants(Entreprise $e): array
    {
        $requis = ['nom_entreprise', 'forme_juridique', 'secteur_activite', 'localisation', 'pays', 'adresse_siege', 'contact',
                   'resp_prenom', 'resp_nom', 'resp_fonction', 'resp_email', 'resp_telephone'];
        if ($e->forme_juridique === 'ong') {
            $requis[] = 'numero_agrement';
        } elseif (!in_array($e->forme_juridique, self::SANS_RCCM_NIF, true)) {
            array_push($requis, 'rccm', 'nif');
        }
        return array_values(array_filter($requis, fn ($champ) => blank($e->{$champ})));
    }

    /** Domaines de messagerie grand public (alerte pour l'admin, pas un blocage). */
    public static function emailPersonnel(?string $email): bool
    {
        $domaine = strtolower(substr(strrchr((string) $email, '@') ?: '', 1));
        return in_array($domaine, ['gmail.com', 'yahoo.com', 'yahoo.fr', 'hotmail.com', 'hotmail.fr', 'outlook.com',
                                    'outlook.fr', 'live.com', 'icloud.com', 'aol.com', 'gmx.com', 'proton.me', 'protonmail.com'], true);
    }

    /** RCCM / NIF : contrôle de forme léger (lettres, chiffres, séparateurs), la vraie vérification est faite par l'admin. */
    public const REGLE_IDENTIFIANT = 'regex:/^[A-Za-z0-9][A-Za-z0-9.\/\- ]{3,58}$/';
}
