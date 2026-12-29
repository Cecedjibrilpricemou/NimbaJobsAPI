<?php

namespace App\Services\Ia;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Lecteur IA avec la bibliothèque officielle d'Anthropic (Message Batches :
 * moitié prix, réponses en quelques minutes, au plus 24 h).
 * La clé vient seulement de l'environnement (ANTHROPIC_API_KEY dans Dokploy).
 */
class AnthropicLecteurIa implements LecteurIa
{
    private ?Client $client = null;

    public function disponible(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    public function envoyer(string $modele, array $demandes): string
    {
        $requetes = [];
        foreach ($demandes as $id => $d) {
            $requetes[] = [
                'customID' => $id,
                'params' => [
                    'model' => $modele,
                    'maxTokens' => $d['max'],
                    // Extraction simple : peu de réflexion suffit
                    'outputConfig' => [
                        'effort' => 'low',
                        'format' => ['type' => 'json_schema', 'schema' => $d['schema']],
                    ],
                    'system' => $d['consigne'],
                    'messages' => [['role' => 'user', 'content' => $d['texte']]],
                ],
            ];
        }

        return $this->client()->messages->batches->create(requests: $requetes)->id;
    }

    public function resultats(string $lot): ?array
    {
        $etat = $this->client()->messages->batches->retrieve($lot);
        if ($etat->processingStatus !== 'ended') {
            return null;
        }

        $reponses = [];
        foreach ($this->client()->messages->batches->resultsStream($lot) as $entree) {
            $r = ['demande' => $entree->customID, 'statut' => 'erreur', 'donnees' => null, 'entree' => 0, 'sortie' => 0];
            if ($entree->result->type === 'succeeded') {
                $message = $entree->result->message;
                $r['entree'] = (int) $message->usage->inputTokens;
                $r['sortie'] = (int) $message->usage->outputTokens;
                $r['statut'] = match ($message->stopReason) {
                    'end_turn' => 'ok',
                    'refusal' => 'refus',
                    'max_tokens' => 'coupee',
                    default => 'schema', // schema_enforcement_failed : réponse écartée
                };
                if ($r['statut'] === 'ok') {
                    $texte = null;
                    foreach (array_reverse($message->content) as $bloc) {
                        if ($bloc->type === 'text') {
                            $texte = $bloc->text;
                            break;
                        }
                    }
                    $donnees = is_string($texte) ? json_decode($texte, true) : null;
                    $r['donnees'] = is_array($donnees) ? $donnees : null;
                    $r['statut'] = is_array($donnees) ? 'ok' : 'schema';
                }
            }
            $reponses[] = $r;
        }

        return $reponses;
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: ['transporter' => new GuzzleClient(['timeout' => 60.0]), 'maxRetries' => 2],
            openTelemetry: false,
        );
    }
}
