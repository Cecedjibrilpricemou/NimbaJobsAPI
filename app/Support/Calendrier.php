<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Lot 6.2 : fichier calendrier (.ics, RFC 5545) pour ajouter un entretien
 * à l'agenda du téléphone ou de l'ordinateur.
 */
class Calendrier
{
    /**
     * @param array{uid: string, debut: CarbonInterface, minutes: int, titre: string, lieu?: ?string,
     *              description?: ?string, url?: ?string, sequence?: int} $e
     */
    public static function evenement(array $e): string
    {
        $fin = $e['debut']->copy()->addMinutes($e['minutes']);
        $lignes = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//NimbaJobs//Entretiens//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $e['uid'],
            'DTSTAMP:' . now()->utc()->format('Ymd\THis\Z'),
            'DTSTART:' . $e['debut']->copy()->utc()->format('Ymd\THis\Z'),
            'DTEND:' . $fin->utc()->format('Ymd\THis\Z'),
            'SEQUENCE:' . (int) ($e['sequence'] ?? 0),
            'SUMMARY:' . self::texte($e['titre']),
        ];
        if (!empty($e['lieu'])) $lignes[] = 'LOCATION:' . self::texte($e['lieu']);
        if (!empty($e['description'])) $lignes[] = 'DESCRIPTION:' . self::texte($e['description']);
        if (!empty($e['url'])) $lignes[] = 'URL:' . $e['url'];
        // Rappel 1 heure avant dans l'agenda
        array_push($lignes, 'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' . self::texte($e['titre']), 'TRIGGER:-PT1H', 'END:VALARM');
        array_push($lignes, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map([self::class, 'plier'], $lignes)) . "\r\n";
    }

    /** Échappement des textes (antislash, point-virgule, virgule, retours à la ligne) */
    private static function texte(string $t): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', ''], trim($t));
    }

    /** Lignes de 75 octets au plus, sans couper un caractère UTF-8 */
    private static function plier(string $ligne): string
    {
        if (strlen($ligne) <= 75) return $ligne;
        $morceaux = [];
        $courant = '';
        foreach (mb_str_split($ligne) as $car) {
            $limite = $morceaux ? 74 : 75; // les lignes suivantes commencent par une espace
            if (strlen($courant . $car) > $limite) {
                $morceaux[] = $courant;
                $courant = '';
            }
            $courant .= $car;
        }
        $morceaux[] = $courant;
        return implode("\r\n ", $morceaux);
    }
}
