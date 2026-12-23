<?php

namespace App\Jobs;

use App\Models\HojaTrabajo;
use App\Services\PasajerosService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ConsultarPasajerosWialon implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 30;

    // Se declara aparte para que los trabajos ya encolados conserven el valor por defecto
    public bool $soloPendientes = false;

    /**
     * @param bool $soloPendientes  Consultar solo las vueltas sin pasajeros (0 o vacías)
     */
    public function __construct(public readonly int $hojaId, bool $soloPendientes = false)
    {
        $this->soloPendientes = $soloPendientes;
    }

    public function handle(PasajerosService $pasajeros): void
    {
        $hoja = HojaTrabajo::with(['unidad', 'ruta.empresa', 'producciones'])->find($this->hojaId);

        if (!$hoja) {
            Log::warning('ConsultarPasajerosWialon: hoja no encontrada', ['hoja_id' => $this->hojaId]);
            return;
        }

        // El endpoint espera la placa sin guiones ni espacios (ej. PAE3370)
        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $hoja->unidad->placa ?? ''));
        if ($placa === '') {
            Log::info('ConsultarPasajerosWialon: unidad sin placa, se omite', ['hoja_id' => $this->hojaId]);
            return;
        }

        // Cada empresa (la dueña de la ruta) tiene su propio token
        $token = trim($hoja->ruta->empresa->TOKEN_PASAJEROS ?? '');
        if ($token === '') {
            Log::warning('ConsultarPasajerosWialon: empresa sin token de pasajeros, se omite', [
                'hoja_id' => $this->hojaId,
                'emp_id'  => $hoja->ruta->EMP_ID ?? null,
            ]);
            return;
        }

        $valorPasajero = (float)($hoja->ruta->valor_pasajero ?? 0);
        $fecha         = $hoja->fecha; // Y-m-d
        $tz            = new \DateTimeZone('America/Guayaquil');

        foreach ($hoja->producciones as $prod) {
            // No tocar las vueltas que ya tienen pasajeros (incluye correcciones a mano)
            if ($this->soloPendientes && (int) $prod->pasajeros_subida > 0) {
                continue;
            }

            // Saltar vueltas sin horas registradas
            if (empty($prod->hora_subida) || empty($prod->hora_bajada)) {
                Log::info('ConsultarPasajerosWialon: vuelta sin horas, se omite', [
                    'hoja_id'    => $this->hojaId,
                    'nro_vuelta' => $prod->nro_vuelta,
                ]);
                continue;
            }

            try {
                // Normalizar a HH:MM sin importar si la BD guarda HH:MM:SS
                $horaSubida = substr($prod->hora_subida, 0, 5);
                $horaBajada = substr($prod->hora_bajada, 0, 5);

                $inicio = Carbon::createFromFormat('Y-m-d H:i', "{$fecha} {$horaSubida}", $tz);
                $fin    = Carbon::createFromFormat('Y-m-d H:i', "{$fecha} {$horaBajada}", $tz);

                // Si la bajada cae al día siguiente (ruta de madrugada)
                if ($fin->lessThanOrEqualTo($inicio)) {
                    $fin->addDay();
                }

                // Una vuelta sin terminar daría un conteo parcial que ya no se volvería a consultar
                if ($this->soloPendientes && $fin->isFuture()) {
                    continue;
                }

                $resultado = $pasajeros->contarPasajeros($token, $placa, $inicio, $fin);

                // Sin datos del contador: no sobrescribir lo que ya tenga la vuelta
                if (!$resultado['has_data']) {
                    Log::info('ConsultarPasajerosWialon: sin datos de pasajeros, se omite', [
                        'hoja_id'    => $this->hojaId,
                        'nro_vuelta' => $prod->nro_vuelta,
                    ]);
                    continue;
                }

                $prod->update([
                    'pasajeros_subida' => $resultado['upp'],
                    'pasajeros_bajada' => $resultado['downp'],
                    'valor_pasajeros'  => round($resultado['upp'] * $valorPasajero, 2),
                ]);

                Log::info('Pasajeros vuelta actualizados', [
                    'hoja_id'    => $this->hojaId,
                    'prod_id'    => $prod->id_produccion,
                    'nro_vuelta' => $prod->nro_vuelta,
                    'upp'        => $resultado['upp'],
                    'downp'      => $resultado['downp'],
                    'valor'      => round($resultado['upp'] * $valorPasajero, 2),
                ]);
            } catch (\Throwable $e) {
                Log::error('ConsultarPasajerosWialon: error en vuelta', [
                    'hoja_id'    => $this->hojaId,
                    'prod_id'    => $prod->id_produccion ?? null,
                    'nro_vuelta' => $prod->nro_vuelta ?? null,
                    'mensaje'    => $e->getMessage(),
                ]);
                // Continúa con las demás vueltas si una falla
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('ConsultarPasajerosWialon: job fallido definitivamente', [
            'hoja_id' => $this->hojaId,
            'mensaje' => $e->getMessage(),
        ]);
    }
}
