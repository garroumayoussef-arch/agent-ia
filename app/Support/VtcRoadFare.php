<?php

namespace App\Support;

final class VtcRoadFare
{
    /** Calcule le prix HT à partir de la distance routière en mètres. */
    public static function centsFromMeters(int $meters): int
    {
        if ($meters < 0) {
            throw new \InvalidArgumentException('La distance routière ne peut pas être négative.');
        }

        // 2 euros par kilomètre : un centime pour cinq mètres, arrondi au centime.
        return intdiv($meters + 2, 5);
    }
}
