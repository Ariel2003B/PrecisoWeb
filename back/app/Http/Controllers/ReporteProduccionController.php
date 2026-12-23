<?php
namespace App\Http\Controllers;

use App\Jobs\ConsultarPasajerosWialon;
use Illuminate\Http\Request;
use App\Models\HojaTrabajo;
use App\Models\ProduccionUsuario;
use App\Models\Ruta;
use App\Models\TicketTipo;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
class ReporteProduccionController extends Controller
{
    public function index(Request $request)
    {

        $user = auth()->user();

        $query = HojaTrabajo::with('unidad', 'ruta')
            ->whereHas('ruta', function ($q) use ($user) {
                $q->where('EMP_ID', $user->EMP_ID);
            });

        //  $query = HojaTrabajo::with('unidad', 'ruta');

        if ($request->filled('fecha')) {
            $query->where('fecha', $request->fecha);
        }

        if ($request->filled('ruta')) {
            $query->whereHas('ruta', function ($q) use ($request) {
                $q->where('descripcion', 'like', '%' . $request->ruta . '%');
            });
        }

        if ($request->filled('unidad')) {
            $query->whereHas('unidad', function ($q) use ($request) {
                $q->where('placa', 'like', '%' . $request->unidad . '%')
                    ->orWhere('numero_habilitacion', 'like', '%' . $request->unidad . '%');
            });
        }

        // Ordenar por fecha descendente y por número de habilitación ascendente
        $hojas = $query->get()->sortBy([
            ['fecha', 'desc'],
            [
                function ($hoja) {
                    if ($hoja->unidad && $hoja->unidad->numero_habilitacion) {
                        preg_match('/^(\d+)/', $hoja->unidad->numero_habilitacion, $matches);
                        return intval($matches[1] ?? PHP_INT_MAX);
                    }
                    return PHP_INT_MAX;
                }
            ]
        ]);

        $rutas = Ruta::where('EMP_ID', $user->EMP_ID)->get();

        return view('reportes.index', compact('hojas', 'rutas'));
    }



    public function create($id)
    {

        $user = Auth::user();
        $permisoLectura = $user->permisos()->where('DESCRIPCION', 'LECTURA')->exists();

        $hoja = HojaTrabajo::with('unidad', 'ruta')->findOrFail($id);

        // Obtener vueltas que ya registró este usuario para esta hoja
        $registros = ProduccionUsuario::where('id_hoja', $id)
            ->where('usu_id', Auth::user()->USU_ID)
            ->orderBy('nro_vuelta')
            ->get();

        // Si hay registros, obtener el último número de vuelta registrado, sino inicia desde 1
        $ultimoNumeroVuelta = $registros->max('nro_vuelta') ?? 0;
        $contador = $ultimoNumeroVuelta + 1; // Este es el próximo número de vuelta disponible

        return view('reportes.create', compact('hoja', 'registros', 'contador', 'permisoLectura'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'id_hoja' => 'required|exists:hojas_trabajo,id_hoja',
            'reportes' => 'required|array|min:1',
            'reportes.*.nro_vuelta' => 'required|integer|min:1',
            'reportes.*.pasaje_completo' => 'required|integer|min:0',
            'reportes.*.pasaje_medio' => 'required|integer|min:0',
        ]);

        foreach ($request->reportes as $reporte) {
            $valor = ($reporte['pasaje_completo'] * 0.35) + ($reporte['pasaje_medio'] * 0.17);

            ProduccionUsuario::updateOrCreate(
                [
                    'id_hoja' => $request->id_hoja,
                    'nro_vuelta' => $reporte['nro_vuelta'],
                    'usu_id' => Auth::user()->USU_ID
                ],
                [
                    'pasaje_completo' => $reporte['pasaje_completo'],
                    'pasaje_medio' => $reporte['pasaje_medio'],
                    'valor_vuelta' => $valor
                ]
            );
        }


        return redirect()->route('reportes.index')->with('success', 'Reporte guardado con éxito.');
    }

    // public function generarReporteGlobal(Request $request)
    // {
    //     $user = auth()->user();

    //     $fecha = $request->input('fecha');
    //     $rutaId = $request->input('ruta');

    //     $query = HojaTrabajo::with(['unidad', 'producciones', 'ruta'])
    //         ->whereDate('fecha', $fecha);
    //     $query->whereHas('ruta', function ($q) use ($user) {
    //         $q->where('EMP_ID', $user->EMP_ID);
    //     });

    //     if ($rutaId) {
    //         $query->where('id_ruta', $rutaId);
    //     }

    //     $hojas = $query->get();

    //     $produccionPorUnidad = [];
    //     $totalGlobal = 0;
    //     $totalVueltasGlobal = 0;

    //     foreach ($hojas as $hoja) {
    //         $unidadKey = $hoja->unidad->placa . ' (' . $hoja->unidad->numero_habilitacion . ')';

    //         $totalUnidad = 0;
    //         $totalVueltas = 0;
    //         $ultimaVuelta = 0;

    //         foreach ($hoja->producciones as $produccion) {
    //             $totalUnidad += $produccion->valor_vuelta;
    //             $totalVueltas++;
    //             $totalVueltasGlobal++;

    //             if ($produccion->nro_vuelta > $ultimaVuelta) {
    //                 $ultimaVuelta = $produccion->nro_vuelta;
    //             }
    //         }

    //         if (!isset($produccionPorUnidad[$unidadKey])) {
    //             $produccionPorUnidad[$unidadKey] = [
    //                 'total_produccion' => 0,
    //                 'total_vueltas' => 0,
    //                 'ultima_vuelta' => 0
    //             ];
    //         }

    //         $produccionPorUnidad[$unidadKey]['total_produccion'] += $totalUnidad;
    //         $produccionPorUnidad[$unidadKey]['total_vueltas'] += $totalVueltas;
    //         $produccionPorUnidad[$unidadKey]['ultima_vuelta'] = $ultimaVuelta;

    //         $totalGlobal += $totalUnidad;
    //     }
    //     // Guardar la consulta en sesión para generar PDF o Excel posteriormente
    //     session(['reporte_global_data' => $hojas]);

    //     $result = view('partials.reporte_global', compact('produccionPorUnidad', 'totalGlobal', 'totalVueltasGlobal'))->render();

    //     return response()->json(['html' => $result]);
    // }
    public function generarReporteGlobal(Request $request)
    {
        $user = auth()->user();

        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');
        $rutaId = $request->input('ruta');

        if (!$fechaInicio || !$fechaFin) {
            return response()->json(['html' => '<div class="alert alert-warning">Selecciona el rango de fechas.</div>'], 422);
        }

        // Si vienen invertidas, las acomodamos (opcional pero útil)
        if ($fechaInicio > $fechaFin) {
            [$fechaInicio, $fechaFin] = [$fechaFin, $fechaInicio];
        }

        $query = HojaTrabajo::with(['unidad', 'producciones.tickets.ticketTipo', 'ruta'])
            ->whereBetween('fecha', [$fechaInicio, $fechaFin]);

        $query->whereHas('ruta', function ($q) use ($user) {
            $q->where('EMP_ID', $user->EMP_ID);
        });

        if ($rutaId) {
            $query->where('id_ruta', $rutaId);
        }

        $hojas = $query->get();

        // Tipos de ticket activos de la empresa
        $ticketTipos = TicketTipo::where('EMP_ID', $user->EMP_ID)
            ->where('activo', 1)
            ->orderBy('nombre')
            ->get();

        $produccionPorUnidad = [];
        $totalGlobal = 0;
        $totalVueltasGlobal = 0;

        foreach ($hojas as $hoja) {

            $placa = $hoja->unidad->placa ?? '-';
            $habil = $hoja->unidad->numero_habilitacion ?? '-';
            $unidadKey = $placa . ' (' . $habil . ')';

            $totalUnidad = 0;
            $totalVueltas = 0;
            $ultimaVuelta = 0;
            $pasajerosWialon = 0;

            if (!isset($produccionPorUnidad[$unidadKey])) {
                $produccionPorUnidad[$unidadKey] = [
                    'total_produccion' => 0,
                    'total_vueltas' => 0,
                    'ultima_vuelta' => 0,
                    'pasajeros_wialon' => 0,
                    'tickets_por_tipo' => [],
                ];
                foreach ($ticketTipos as $tt) {
                    $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tt->id] = [
                        'cantidad' => 0,
                        'valor' => 0,
                    ];
                }
            }

            foreach ($hoja->producciones as $produccion) {
                $totalUnidad += (float) $produccion->valor_vuelta;
                $totalVueltas++;
                $totalVueltasGlobal++;
                $pasajerosWialon += (int) ($produccion->pasajeros_subida ?? 0);

                if ((int) $produccion->nro_vuelta > $ultimaVuelta) {
                    $ultimaVuelta = (int) $produccion->nro_vuelta;
                }

                foreach ($produccion->tickets as $pt) {
                    $tipoId = $pt->id_ticket_tipo;
                    if (isset($produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId])) {
                        $cantidad = max(0, $pt->numero_fin - $pt->numero_inicio + 1);
                        $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId]['cantidad'] += $cantidad;
                        $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId]['valor'] += $cantidad * ($pt->ticketTipo->valor ?? 0);
                    }
                }
            }

            $produccionPorUnidad[$unidadKey]['total_produccion'] += $totalUnidad;
            $produccionPorUnidad[$unidadKey]['total_vueltas'] += $totalVueltas;
            $produccionPorUnidad[$unidadKey]['pasajeros_wialon'] += $pasajerosWialon;

            $produccionPorUnidad[$unidadKey]['ultima_vuelta'] = max(
                $produccionPorUnidad[$unidadKey]['ultima_vuelta'],
                $ultimaVuelta
            );

            $totalGlobal += $totalUnidad;
        }

        // Guardar solo filtros (no los datos) para evitar sesión pesada
        session([
            'reporte_global_filters' => [
                'fechaInicio' => $fechaInicio,
                'fechaFin'    => $fechaFin,
                'rutaId'      => $rutaId,
            ]
        ]);

        $result = view('partials.reporte_global', compact(
            'produccionPorUnidad',
            'totalGlobal',
            'totalVueltasGlobal',
            'ticketTipos'
        ))->render();

        return response()->json(['html' => $result]);
    }



    /**
     * Encola la consulta de pasajeros de las vueltas que siguen en 0,
     * con los mismos filtros de la pantalla de recaudo.
     */
    public function consultarPasajerosPendientes(Request $request)
    {
        $filtros = $request->validate([
            'fecha_inicio' => 'required|date',
            'fecha_fin'    => 'required|date',
            'ruta'         => 'nullable|integer',
        ]);

        $user = auth()->user();
        $volver = redirect()->route('recaudo.index', array_filter($filtros));

        if (trim($user->empresa->TOKEN_PASAJEROS ?? '') === '') {
            return $volver->with('error', 'La empresa no tiene configurado el token de pasajeros.');
        }

        [$desde, $hasta] = [$filtros['fecha_inicio'], $filtros['fecha_fin']];
        if ($desde > $hasta) {
            [$desde, $hasta] = [$hasta, $desde];
        }

        $hojas = HojaTrabajo::whereBetween('fecha', [$desde, $hasta])
            ->whereHas('ruta', fn($q) => $q->where('EMP_ID', $user->EMP_ID))
            ->when(!empty($filtros['ruta']), fn($q) => $q->where('id_ruta', $filtros['ruta']))
            ->whereHas('producciones', function ($q) {
                $q->where(fn($p) => $p->whereNull('pasajeros_subida')->orWhere('pasajeros_subida', 0))
                    ->whereNotNull('hora_subida')
                    ->whereNotNull('hora_bajada');
            })
            ->pluck('id_hoja');

        foreach ($hojas as $idHoja) {
            ConsultarPasajerosWialon::dispatch($idHoja, true);
        }

        if ($hojas->isEmpty()) {
            return $volver->with('success', 'No hay vueltas en 0 para consultar.');
        }

        return $volver->with('success', "Se envió a consultar {$hojas->count()} hoja(s) con vueltas en 0. Recarga en unos minutos.");
    }

    public function recaudoIndex(Request $request)
    {
        $user = auth()->user();
        $rutas = Ruta::where('EMP_ID', $user->EMP_ID)->get();

        if (!$request->filled('fecha_inicio') || !$request->filled('fecha_fin')) {
            return view('reportes.recaudo', compact('rutas'));
        }

        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin    = $request->input('fecha_fin');
        $rutaId      = $request->input('ruta');

        if ($fechaInicio > $fechaFin) {
            [$fechaInicio, $fechaFin] = [$fechaFin, $fechaInicio];
        }

        // Guardar solo los filtros (no los datos) para Export
        session(['reporte_global_filters' => compact('fechaInicio', 'fechaFin', 'rutaId')]);

        $ticketTipos = TicketTipo::where('EMP_ID', $user->EMP_ID)
            ->where('activo', 1)
            ->orderBy('nombre')
            ->get();

        // Indexar valores de ticket por id para evitar N+1
        $ticketValores = $ticketTipos->pluck('valor', 'id');

        $query = HojaTrabajo::with([
                'unidad:id_unidad,placa,numero_habilitacion',
                'producciones:id_produccion,id_hoja,nro_vuelta,valor_vuelta,pasajeros_subida',
                'producciones.tickets:id,id_produccion,id_ticket_tipo,numero_inicio,numero_fin',
            ])
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->whereHas('ruta', fn($q) => $q->where('EMP_ID', $user->EMP_ID));

        if ($rutaId) {
            $query->where('id_ruta', $rutaId);
        }

        $hojas = $query->get();

        $produccionPorUnidad = [];
        $totalGlobal         = 0;
        $totalVueltasGlobal  = 0;

        foreach ($hojas as $hoja) {
            $placa     = $hoja->unidad->placa ?? '-';
            $habil     = $hoja->unidad->numero_habilitacion ?? '-';
            $unidadKey = $placa . ' (' . $habil . ')';

            if (!isset($produccionPorUnidad[$unidadKey])) {
                $produccionPorUnidad[$unidadKey] = [
                    'total_produccion' => 0,
                    'total_vueltas'    => 0,
                    'pasajeros_wialon' => 0,
                    'tickets_por_tipo' => [],
                    'hojas_ids'        => [],
                ];
                foreach ($ticketTipos as $tt) {
                    $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tt->id] = ['cantidad' => 0, 'valor' => 0];
                }
            }

            $produccionPorUnidad[$unidadKey]['hojas_ids'][] = $hoja->id_hoja;

            foreach ($hoja->producciones as $produccion) {
                $produccionPorUnidad[$unidadKey]['total_produccion'] += (float) $produccion->valor_vuelta;
                $produccionPorUnidad[$unidadKey]['total_vueltas']++;
                $totalVueltasGlobal++;
                $produccionPorUnidad[$unidadKey]['pasajeros_wialon'] += (int) ($produccion->pasajeros_subida ?? 0);

                foreach ($produccion->tickets as $pt) {
                    $tipoId = $pt->id_ticket_tipo;
                    if (isset($produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId])) {
                        $cantidad = max(0, $pt->numero_fin - $pt->numero_inicio + 1);
                        $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId]['cantidad'] += $cantidad;
                        $produccionPorUnidad[$unidadKey]['tickets_por_tipo'][$tipoId]['valor']    += $cantidad * ($ticketValores[$tipoId] ?? 0);
                    }
                }
            }

            $totalGlobal += $produccionPorUnidad[$unidadKey]['total_produccion'];
        }

        return view('reportes.recaudo', compact(
            'rutas', 'produccionPorUnidad', 'totalGlobal', 'totalVueltasGlobal', 'ticketTipos'
        ));
    }

    public function generarExcel()
    {
        $filters = Session::get('reporte_global_filters');

        if (!$filters) {
            return redirect()->back()->with('error', 'No hay datos para exportar.');
        }

        $user        = auth()->user();
        $fechaInicio = $filters['fechaInicio'];
        $fechaFin    = $filters['fechaFin'];
        $rutaId      = $filters['rutaId'] ?? null;

        $query = HojaTrabajo::with([
                'unidad:id_unidad,placa,numero_habilitacion',
                'producciones:id_produccion,id_hoja,valor_vuelta',
                'ruta:id_ruta,descripcion',
            ])
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->whereHas('ruta', fn($q) => $q->where('EMP_ID', $user->EMP_ID));

        if ($rutaId) {
            $query->where('id_ruta', $rutaId);
        }

        $hojas = $query->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Reporte Global');

        // Encabezados
        $headers = ['Fecha', 'Unidad (Placa - Habilitación)', 'Ruta', 'Tipo Día', 'Vueltas', 'Producción ($)'];
        $sheet->fromArray($headers, null, 'A1');

        // Aplicar estilo a los encabezados
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->getStyle('A1:F1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFCCCCCC');
        $sheet->getStyle('A1:F1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row = 2;
        $totalGlobal = 0;

        foreach ($hojas as $hoja) {
            $produccionTotal = 0;
            $vueltas = 0;

            if ($hoja->producciones) {
                foreach ($hoja->producciones as $produccion) {
                    $produccionTotal += $produccion->valor_vuelta;
                    $vueltas++;
                }
            }

            // Concatenar Placa y Habilitación correctamente
            $unidad = ($hoja->unidad->placa ?? '-') . ' (' . ($hoja->unidad->numero_habilitacion ?? '-') . ')';

            $sheet->setCellValue('A' . $row, $hoja->fecha);
            $sheet->setCellValue('B' . $row, $unidad);
            $sheet->setCellValue('C' . $row, $hoja->ruta->descripcion ?? '-');
            $sheet->setCellValue('D' . $row, $hoja->tipo_dia ?? '-');
            $sheet->setCellValue('E' . $row, $vueltas);
            $sheet->setCellValue('F' . $row, $produccionTotal);

            $totalGlobal += $produccionTotal;
            $row++;
        }

        // Total de Producción en la última fila
        $sheet->setCellValue('E' . $row, 'Total');
        $sheet->setCellValue('F' . $row, $totalGlobal);

        // Estilo para el total
        $sheet->getStyle('E' . $row . ':F' . $row)->getFont()->setBold(true);
        $sheet->getStyle('E' . $row . ':F' . $row)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFCCFFCC');

        // Bordes para toda la tabla
        $sheet->getStyle('A1:F' . $row)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        // Alineación al centro para columnas específicas
        $sheet->getStyle('A1:F' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('F1:F' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        // Ajustar tamaño de columnas automáticamente
        foreach (range('A', 'F') as $columnID) {
            $sheet->getColumnDimension($columnID)->setAutoSize(true);
        }

        // Establecer el nombre del archivo
        $filename = 'reporte_recaudo.xlsx';

        // Configuración de cabeceras HTTP para la descarga
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }



    public function generarPDF()
    {
        $filters = Session::get('reporte_global_filters');

        if (!$filters) {
            return redirect()->back()->with('error', 'No hay datos para exportar.');
        }

        $user        = auth()->user();
        $fechaInicio = $filters['fechaInicio'];
        $fechaFin    = $filters['fechaFin'];
        $rutaId      = $filters['rutaId'] ?? null;

        $query = HojaTrabajo::with([
                'unidad:id_unidad,placa,numero_habilitacion',
                'producciones:id_produccion,id_hoja,valor_vuelta',
                'ruta:id_ruta,descripcion',
            ])
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->whereHas('ruta', fn($q) => $q->where('EMP_ID', $user->EMP_ID));

        if ($rutaId) {
            $query->where('id_ruta', $rutaId);
        }

        $hojas       = $query->get();
        $totalGlobal = 0;
        $datos       = [];

        foreach ($hojas as $hoja) {
            $produccionTotal = $hoja->producciones->sum('valor_vuelta');
            $vueltas         = $hoja->producciones->count();
            $unidad          = ($hoja->unidad->placa ?? '-') . ' (' . ($hoja->unidad->numero_habilitacion ?? '-') . ')';

            $datos[] = [
                'fecha'     => $hoja->fecha,
                'unidad'    => $unidad,
                'ruta'      => $hoja->ruta->descripcion ?? '-',
                'tipo_dia'  => $hoja->tipo_dia ?? '-',
                'vueltas'   => $vueltas,
                'produccion' => $produccionTotal,
            ];

            $totalGlobal += $produccionTotal;
        }

        $pdf = new Dompdf();
        $pdf->setPaper('A4', 'landscape');

        $view = View::make('pdf.reporte_global_pdf', compact('datos', 'totalGlobal'))->render();
        $pdf->loadHtml($view);

        $pdf->render();
        return $pdf->stream('reporte_recaudo.pdf');
    }

}
