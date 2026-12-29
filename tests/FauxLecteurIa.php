<?php

namespace Tests;

use App\Services\Ia\LecteurIa;

/** Fausse IA : garde les demandes reçues et rend les réponses préparées par le test */
class FauxLecteurIa implements LecteurIa
{
    public bool $cle = true;
    /** @var array<string, array> lot => demandes */
    public array $envois = [];
    /** @var array<string, array> demande => [statut, donnees] */
    public array $reponses = [];
    public bool $pret = true;

    public function disponible(): bool
    {
        return $this->cle;
    }

    public function envoyer(string $modele, array $demandes): string
    {
        $lot = 'lot_' . (count($this->envois) + 1);
        $this->envois[$lot] = $demandes;

        return $lot;
    }

    public function resultats(string $lot): ?array
    {
        if (!$this->pret) {
            return null;
        }

        return array_map(fn ($id) => [
            'demande' => $id, 'statut' => $this->reponses[$id][0] ?? 'erreur', 'donnees' => $this->reponses[$id][1] ?? null,
            'entree' => 1000, 'sortie' => 200,
        ], array_keys($this->envois[$lot]));
    }
}
