<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class PasajerosService
{
    /**
     * Consulta los pasajeros de una unidad dentro del rango dado.
     * El token es propio de cada empresa.
     * Las fechas se envían en hora de Ecuador (America/Guayaquil).
     *
     * @return array{has_data: bool, upp: int, downp: int}
     */
    public function contarPasajeros(string $token, string $placa, Carbon $inicio, Carbon $fin): array
    {
        $resp = Http::withToken($token)
            ->acceptJson()
            ->timeout(60)
            ->get(rtrim(config('services.precisogps.url'), '/') . '/passengers', [
                'placa' => $placa,
                'from'  => $inicio->format('Y-m-d H:i'),
                'to'    => $fin->format('Y-m-d H:i'),
            ])
            ->throw();

        $data = $resp->json();

        if (!isset($data['has_data'])) {
            throw new \RuntimeException('Respuesta inesperada del servicio de pasajeros: ' . $resp->body());
        }

        return [
            'has_data' => (bool) $data['has_data'],
            'upp'      => (int) ($data['boarded'] ?? 0),
            'downp'    => (int) ($data['alighted'] ?? 0),
        ];
    }
}
