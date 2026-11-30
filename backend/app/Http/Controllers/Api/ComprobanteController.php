<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Comprobante;
use App\Models\ComprobanteDetalle;
use App\Models\ComprobanteCounter;
use App\Models\ReporteIngreso;
use App\Models\EstadoComprobante;
use App\Models\EstadoRopa;
use App\Models\MetodoPago;
use App\Models\Local;
use App\Models\CajaAperturaCierre;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;

class ComprobanteController extends Controller
{
    public function index(Request $request)
    {
        $query = Comprobante::with([
            'cliente',
            'estadoComprobante',
            'estadoRopa',
            'metodoPago',
            'usuario',
            'detalles.servicio',
            'ingresos.metodoPago'
        ]);

        if ($request->filled('preset')) {
            $preset = $request->preset;
            switch ($preset) {
                case 'activos':
                    // Todos los comprobantes (menos los recogidos o anulados)
                    $query->whereNotIn('estado_ropa_id', [4])
                          ->whereNotIn('estado_comprobante_id', [3]);
                    break;
                case 'no_cancelados':
                    // Comprobantes no cancelados (Debe o Abono)
                    $query->whereIn('estado_comprobante_id', [1, 2]);
                    break;
                case 'cancelados':
                    // Comprobantes ya cancelados
                    $query->where('estado_comprobante_id', 4);
                    break;
                case 'recogidos_cancelados':
                    // Recogidos y Cancelados
                    $query->where('estado_ropa_id', 4)
                          ->where('estado_comprobante_id', 4);
                    break;
                case 'todos':
                case 'historico':
                    // Histórico absoluto
                    break;
            }
        }

        if ($request->has('estado_comprobante_id') && !empty($request->estado_comprobante_id)) {
            $val = $request->estado_comprobante_id;
            if (is_array($val)) {
                $query->whereIn('estado_comprobante_id', array_filter($val));
            } elseif (str_contains((string)$val, ',')) {
                $query->whereIn('estado_comprobante_id', explode(',', (string)$val));
            } else {
                $query->where('estado_comprobante_id', (string)$val);
            }
        }

        if ($request->has('estado_ropa_id') && !empty($request->estado_ropa_id)) {
            $val = $request->estado_ropa_id;
            if (is_array($val)) {
                $query->whereIn('estado_ropa_id', array_filter($val));
            } elseif (str_contains((string)$val, ',')) {
                $query->whereIn('estado_ropa_id', explode(',', (string)$val));
            } else {
                $query->where('estado_ropa_id', (string)$val);
            }
        }

        if ($request->filled('fecha_desde') && $request->filled('fecha_hasta')) {
            $query->whereBetween(DB::raw('DATE(fecha)'), [$request->fecha_desde, $request->fecha_hasta]);
        } elseif ($request->filled('fecha_desde')) {
            $query->where(DB::raw('DATE(fecha)'), '>=', $request->fecha_desde);
        } elseif ($request->filled('fecha_hasta')) {
            $query->where(DB::raw('DATE(fecha)'), '<=', $request->fecha_hasta);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('cod_comprobante', 'like', "%{$search}%")
                  ->orWhereHas('cliente', function ($qc) use ($search) {
                      $qc->where('nombres', 'like', "%{$search}%")
                         ->orWhere('dni', 'like', "%{$search}%")
                         ->orWhere('telefono', 'like', "%{$search}%");
                  });
            });
        }

        $perPage = (int)$request->get('per_page', 50);
        return response()->json($query->orderBy('id', 'desc')->paginate($perPage));
    }

    /**
     * Retorna las estadísticas detalladas por fecha para el panel superior (idéntico a frmConsultarComprobantes de Java).
     */
    public function estadisticasFecha(Request $request)
    {
        $d1 = $request->query('fecha_desde');
        $d2 = $request->query('fecha_hasta');

        if (!$d1 && !$d2) {
            return response()->json([
                'success' => false,
                'stats' => null,
            ]);
        }

        $carbon1 = $d1 ? Carbon::parse($d1) : null;
        $carbon2 = $d2 ? Carbon::parse($d2) : null;
        $fechaStr = '';

        if ($carbon1 && $carbon2) {
            if ($carbon1->isSameDay($carbon2)) {
                $fechaStr = 'desde el ' . $carbon1->format('d/m/Y');
            } else {
                $fechaStr = 'del ' . $carbon1->format('d/m/Y') . ' al ' . $carbon2->format('d/m/Y');
            }
        } elseif ($carbon1) {
            $fechaStr = 'desde el ' . $carbon1->format('d/m/Y');
        } elseif ($carbon2) {
            $fechaStr = 'hasta el ' . $carbon2->format('d/m/Y');
        }

        $applyDate = function ($q, $col = 'fecha') use ($carbon1, $carbon2) {
            if ($carbon1 && $carbon2) {
                $q->whereBetween(DB::raw("DATE({$col})"), [$carbon1->format('Y-m-d'), $carbon2->format('Y-m-d')]);
            } elseif ($carbon1) {
                $q->where(DB::raw("DATE({$col})"), '>=', $carbon1->format('Y-m-d'));
            } elseif ($carbon2) {
                $q->where(DB::raw("DATE({$col})"), '<=', $carbon2->format('Y-m-d'));
            }
        };

        // 1. Comprobantes generados: cantidad, total abonos, costo total
        $compQuery = Comprobante::where('activado', 1);
        $applyDate($compQuery, 'fecha');
        $compStats = $compQuery->selectRaw('COUNT(*) as cantidad, COALESCE(SUM(monto_abonado), 0) as total_abonos, COALESCE(SUM(costo_total), 0) as suma_costo_total')->first();

        $cantidad = (int)($compStats->cantidad ?? 0);
        $totalAbonos = (float)($compStats->total_abonos ?? 0);
        $sumaCostoTotal = (float)($compStats->suma_costo_total ?? 0);

        // 2. Reporte ingresos query: total ingresos en rango
        $riQuery = ReporteIngreso::query();
        $applyDate($riQuery, 'fecha');
        $totalIngresos = (float)($riQuery->sum('monto_abonado') ?? 0);

        // 3. Reporte ingresos por método de pago (Efectivo vs Yape/Plin)
        $riMetodosQuery = ReporteIngreso::query();
        $applyDate($riMetodosQuery, 'fecha');
        $riMetodos = $riMetodosQuery->selectRaw("
            COALESCE(SUM(CASE WHEN metodo_pago_id = 4 THEN monto_abonado ELSE 0 END), 0) as total_efectivo,
            COALESCE(SUM(CASE WHEN metodo_pago_id IN (1, 2) THEN monto_abonado ELSE 0 END), 0) as total_yape_plin
        ")->first();

        $totalEfectivo = (float)($riMetodos->total_efectivo ?? 0);
        $totalYapePlin = (float)($riMetodos->total_yape_plin ?? 0);

        // 4. Comprobantes generados por método de pago inicial
        $compMetodosQuery = Comprobante::where('activado', 1);
        $applyDate($compMetodosQuery, 'fecha');
        $compMetodos = $compMetodosQuery->selectRaw("
            COALESCE(SUM(CASE WHEN metodo_pago_id = 4 THEN monto_abonado ELSE 0 END), 0) as comp_efectivo,
            COALESCE(SUM(CASE WHEN metodo_pago_id IN (1, 2) THEN monto_abonado ELSE 0 END), 0) as comp_yape_plin
        ")->first();

        $compEfectivo = (float)($compMetodos->comp_efectivo ?? 0);
        $compYapePlin = (float)($compMetodos->comp_yape_plin ?? 0);

        // 5. Caja logic: aperturada / cerrada
        $cajaAperturaTexto = null;
        $cajaCierreTexto = null;

        if ($carbon1 && $carbon2 && !$carbon1->isSameDay($carbon2)) {
            $cajaAperturaTexto = 'Caja: No aplicable por rango de fechas.';
        } else {
            $checkDate = $carbon1 ? $carbon1->format('Y-m-d') : ($carbon2 ? $carbon2->format('Y-m-d') : Carbon::today()->format('Y-m-d'));
            $caja = CajaAperturaCierre::whereDate('datetime_apertura', $checkDate)
                ->orderBy('datetime_apertura', 'desc')
                ->first();

            if ($caja) {
                $horaAp = $caja->datetime_apertura ? Carbon::parse($caja->datetime_apertura)->format('H:i:s') : 'N/A';
                $montoAp = number_format($caja->monto_apertura ?? 0, 2);
                $cajaAperturaTexto = "Caja aperturada el {$fechaStr} a las {$horaAp} con: S/. {$montoAp}";

                if ($caja->datetime_cierre) {
                    $horaCi = Carbon::parse($caja->datetime_cierre)->format('H:i:s');
                    $montoCi = number_format($caja->monto_cierre ?? 0, 2);
                    $cajaCierreTexto = "Caja cerrada el {$fechaStr} a las {$horaCi} con: S/. {$montoCi}";
                } else {
                    $cajaCierreTexto = "Caja aún no ha sido cerrada el {$fechaStr}";
                }
            } else {
                $cajaAperturaTexto = "No se ha aperturado caja el {$fechaStr}";
            }
        }

        // 6. Deuda Total: comprobantes con estado DEBE (1) o ABONO (2)
        $deudaQuery = Comprobante::where('activado', 1)->whereIn('estado_comprobante_id', [1, 2]);
        $applyDate($deudaQuery, 'fecha');
        $deudaTotal = (float)$deudaQuery->selectRaw('COALESCE(SUM(costo_total - IFNULL(monto_abonado, 0)), 0) as suma_deuda')->value('suma_deuda');

        return response()->json([
            'success' => true,
            'fechaStr' => $fechaStr,
            'cantidad' => $cantidad,
            'totalAbonos' => $totalAbonos,
            'totalIngresos' => $totalIngresos,
            'sumaCostoTotal' => $sumaCostoTotal,
            'totalEfectivo' => $totalEfectivo,
            'totalYapePlin' => $totalYapePlin,
            'compEfectivo' => $compEfectivo,
            'compYapePlin' => $compYapePlin,
            'cajaApertura' => $cajaAperturaTexto,
            'cajaCierre' => $cajaCierreTexto,
            'deudaTotal' => $deudaTotal,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'tipo_comprobante' => 'required|in:B,F,N',
            'cliente_id' => 'required|exists:clientes,id',
            'metodo_pago_id' => 'required|exists:metodo_pago,id',
            'descuento' => 'nullable|numeric|min:0',
            'monto_abonado' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string',
            'num_ruc' => 'nullable|numeric',
            'razon_social' => 'nullable|string|max:256',
            'fecha_operacion' => 'nullable|date',
            'detalles' => 'required|array|min:1',
            'detalles.*.servicio_id' => 'required|exists:servicios,id',
            'detalles.*.peso_kg' => 'required|numeric|min:0.01',
            'detalles.*.costo_kilo' => 'required|numeric|min:0',
        ]);

        $requestedDescuento = (float)($validated['descuento'] ?? 0);
        if ($requestedDescuento > 0 && !$request->user()->hasPermission('comprobantes_descuento')) {
            return response()->json([
                'message' => 'No tienes permiso para aplicar descuentos en comprobantes.',
            ], 403);
        }

        if (empty($validated['fecha_operacion'])) {
            $cajaAbierta = CajaAperturaCierre::whereNull('datetime_cierre')
                ->whereDate('datetime_apertura', now()->toDateString())
                ->first();
            if (!$cajaAbierta) {
                return response()->json([
                    'message' => 'No se ha aperturado la caja el día de hoy. Por favor ingrese el monto inicial antes de registrar comprobantes.',
                    'requiere_apertura' => true,
                ], 422);
            }
        }

        return DB::transaction(function () use ($request, $validated) {
            $tipo = $validated['tipo_comprobante'];
            $user = $request->user();
            $isAdmin = ($user->role_id === 1) || ($user->role && strcasecmp($user->role->nom_rol ?? $user->role->role_name ?? '', 'admin') === 0);
            $fechaOperacion = ($isAdmin && !empty($validated['fecha_operacion']))
                ? \Carbon\Carbon::parse($validated['fecha_operacion'])
                : now();

            // Generate code using comprobante_counter
            $counter = ComprobanteCounter::lockForUpdate()->find($tipo);
            if (!$counter) {
                $counter = ComprobanteCounter::create([
                    'tipo_comprobante' => $tipo,
                    'last_value' => 0
                ]);
            }

            $newValue = $counter->last_value + 1;
            $counter->last_value = $newValue;
            $counter->save();

            $prefix = match ($tipo) {
                'B' => 'BV001-',
                'F' => 'FV001-',
                default => 'NV001-',
            };
            $codComprobante = $prefix . $newValue;

            // Calculate totals
            $costoTotal = 0;
            foreach ($validated['detalles'] as $det) {
                $costoTotal += (float)$det['peso_kg'] * (float)$det['costo_kilo'];
            }

            $descuento = (float)($validated['descuento'] ?? 0);
            $totalFinal = max(0, $costoTotal - $descuento);
            $montoAbonado = min($totalFinal, (float)$validated['monto_abonado']);

            // Determine payment state: 1=DEBE, 2=ABONO, 4=CANCELADO
            if ($montoAbonado >= $totalFinal && $totalFinal > 0) {
                $estadoComprobanteId = 4; // CANCELADO
            } elseif ($montoAbonado > 0) {
                $estadoComprobanteId = 2; // ABONO
            } else {
                $estadoComprobanteId = 1; // DEBE
            }

            $defaultLocal = Local::first();

            $comprobante = Comprobante::create([
                'tipo_comprobante' => $tipo,
                'cliente_id' => $validated['cliente_id'],
                'user_id' => $request->user()->id,
                'fecha' => $fechaOperacion,
                'fecha_actualizacion' => now(),
                'metodo_pago_id' => $validated['metodo_pago_id'],
                'num_ruc' => $validated['num_ruc'] ?? null,
                'razon_social' => $validated['razon_social'] ?? null,
                'estado_comprobante_id' => $estadoComprobanteId,
                'estado_ropa_id' => 1, // RECIBIDO
                'local_id' => $defaultLocal ? $defaultLocal->id : 5,
                'observaciones' => $validated['observaciones'] ?? null,
                'monto_abonado' => $montoAbonado,
                'last_updated_by' => $request->user()->id,
                'cod_comprobante' => $codComprobante,
                'descuento' => $descuento,
                'costo_total' => $totalFinal,
                'activado' => 1,
                'fecha_actualizacion_estado_comprobante' => ($estadoComprobanteId === 4) ? $fechaOperacion : null,
                'fecha_actualizacion_estado_ropa' => null,
            ]);

            // Save details
            foreach ($validated['detalles'] as $det) {
                ComprobanteDetalle::create([
                    'comprobante_id' => $comprobante->id,
                    'servicio_id' => $det['servicio_id'],
                    'peso_kg' => $det['peso_kg'],
                    'costo_kilo' => $det['costo_kilo'],
                ]);
            }

            // Register deposit if initial payment > 0
            if ($montoAbonado > 0) {
                ReporteIngreso::create([
                    'cod_comprobante' => $codComprobante,
                    'cliente_id' => $validated['cliente_id'],
                    'metodo_pago_id' => $validated['metodo_pago_id'],
                    'fecha' => $fechaOperacion,
                    'monto_abonado' => $montoAbonado,
                    'descuento' => $descuento,
                    'costo_total' => $totalFinal,
                    'user_id' => $request->user()->id,
                ]);
            }

            return response()->json($comprobante->load([
                'cliente',
                'estadoComprobante',
                'estadoRopa',
                'metodoPago',
                'detalles.servicio',
                'ingresos.metodoPago'
            ]), 201);
        });
    }

    public function show($id)
    {
        $comprobante = Comprobante::with([
            'cliente',
            'estadoComprobante',
            'estadoRopa',
            'metodoPago',
            'usuario',
            'detalles.servicio',
            'ingresos.metodoPago'
        ])->findOrFail($id);

        return response()->json($comprobante);
    }

    public function abono(Request $request, $id)
    {
        $validated = $request->validate([
            'monto_abonado' => 'required|numeric|min:0.01',
            'metodo_pago_id' => 'required|exists:metodo_pago,id',
            'fecha_operacion' => 'nullable|date',
        ]);

        if (empty($validated['fecha_operacion'])) {
            $cajaAbierta = CajaAperturaCierre::whereNull('datetime_cierre')
                ->whereDate('datetime_apertura', now()->toDateString())
                ->first();
            if (!$cajaAbierta) {
                return response()->json([
                    'message' => 'No se ha aperturado la caja el día de hoy. Por favor ingrese el monto inicial antes de registrar abonos.',
                    'requiere_apertura' => true,
                ], 422);
            }
        }

        return DB::transaction(function () use ($request, $id, $validated) {
            $comprobante = Comprobante::findOrFail($id);
            $user = $request->user();
            $isAdmin = ($user->role_id === 1) || ($user->role && strcasecmp($user->role->nom_rol ?? $user->role->role_name ?? '', 'admin') === 0);
            $fechaOperacion = ($isAdmin && !empty($validated['fecha_operacion']))
                ? \Carbon\Carbon::parse($validated['fecha_operacion'])
                : now();

            $montoRestante = max(0, $comprobante->costo_total - $comprobante->monto_abonado);
            $nuevoAbono = min($montoRestante, (float)$validated['monto_abonado']);

            $comprobante->monto_abonado += $nuevoAbono;
            $comprobante->metodo_pago_id = $validated['metodo_pago_id'];
            $comprobante->last_updated_by = $request->user()->id;
            $comprobante->fecha_actualizacion = now();

            // Update payment state
            if ($comprobante->monto_abonado >= $comprobante->costo_total) {
                $comprobante->estado_comprobante_id = 4; // CANCELADO
                $comprobante->fecha_actualizacion_estado_comprobante = $fechaOperacion;
            } else {
                $comprobante->estado_comprobante_id = 2; // ABONO
            }
            $comprobante->save();

            ReporteIngreso::create([
                'cod_comprobante' => $comprobante->cod_comprobante,
                'cliente_id' => $comprobante->cliente_id,
                'metodo_pago_id' => $validated['metodo_pago_id'],
                'fecha' => $fechaOperacion,
                'monto_abonado' => $nuevoAbono,
                'descuento' => $comprobante->descuento ?? 0,
                'costo_total' => $comprobante->costo_total,
                'user_id' => $request->user()->id,
            ]);

            return response()->json($comprobante->load([
                'cliente',
                'estadoComprobante',
                'estadoRopa',
                'metodoPago',
                'detalles.servicio',
                'ingresos.metodoPago'
            ]));
        });
    }

    public function cambiarEstado(Request $request, $id)
    {
        $validated = $request->validate([
            'estado_comprobante_id' => 'nullable|exists:estado_comprobantes,id',
            'estado_ropa_id' => 'nullable|exists:estado_ropa,id',
            'fecha_operacion' => 'nullable|date',
        ]);

        $comprobante = Comprobante::findOrFail($id);
        $user = $request->user();
        $isAdmin = ($user->role_id === 1) || ($user->role && strcasecmp($user->role->nom_rol ?? $user->role->role_name ?? '', 'admin') === 0);
        $fechaOperacion = ($isAdmin && !empty($validated['fecha_operacion']))
            ? \Carbon\Carbon::parse($validated['fecha_operacion'])
            : now();

        if (!empty($validated['estado_comprobante_id'])) {
            $nuevoEstadoComp = (int)$validated['estado_comprobante_id'];
            if ($nuevoEstadoComp === 3) {
                if (!$user->hasPermission('comprobantes_anular')) {
                    return response()->json([
                        'message' => 'No tienes permiso para anular comprobantes.',
                    ], 403);
                }
                // Al anular el comprobante, eliminamos los ingresos reportados para no alterar la caja ni el reporte financiero
                ReporteIngreso::where('cod_comprobante', $comprobante->cod_comprobante)->delete();
                $comprobante->monto_abonado = 0;
            } elseif ($nuevoEstadoComp !== (int)$comprobante->estado_comprobante_id && $nuevoEstadoComp === 4) {
                $comprobante->fecha_actualizacion_estado_comprobante = $fechaOperacion;
            }
            $comprobante->estado_comprobante_id = $nuevoEstadoComp;
        }

        if (!empty($validated['estado_ropa_id'])) {
            $nuevoEstadoRopa = (int)$validated['estado_ropa_id'];
            if ($nuevoEstadoRopa === 4 && (float)$comprobante->monto_restante > 0.001) {
                return response()->json([
                    'message' => 'No se puede marcar como RECOGIDO porque el comprobante tiene un saldo pendiente de S/ ' . number_format($comprobante->monto_restante, 2) . '. Debe registrar el abono o cancelación total antes de entregar las prendas.'
                ], 422);
            }
            if ($nuevoEstadoRopa !== (int)$comprobante->estado_ropa_id && $nuevoEstadoRopa === 4) {
                $comprobante->fecha_actualizacion_estado_ropa = $fechaOperacion;
            }
            $comprobante->estado_ropa_id = $nuevoEstadoRopa;
        }

        $comprobante->last_updated_by = $request->user()->id;
        $comprobante->fecha_actualizacion = now();
        $comprobante->save();

        return response()->json($comprobante->load([
            'cliente',
            'estadoComprobante',
            'estadoRopa',
            'metodoPago',
            'detalles.servicio',
            'ingresos.metodoPago'
        ]));
    }

    public function catalogos()
    {
        $estadosPagoQuery = EstadoComprobante::query();
        if (Schema::hasColumn('estado_comprobantes', 'habilitado')) {
            $estadosPagoQuery->where('habilitado', 1);
        }

        $metodosPagoQuery = MetodoPago::query();
        if (Schema::hasColumn('metodo_pago', 'habilitado')) {
            $metodosPagoQuery->where('habilitado', 1);
        }

        $localesQuery = Local::query();
        if (Schema::hasColumn('locales', 'habilitado')) {
            $localesQuery->where('habilitado', 1);
        }

        $metodos = $metodosPagoQuery
            ->where('nom_metodo_pago', 'NOT LIKE', '%/%')
            ->orderByRaw("CASE 
                WHEN UPPER(nom_metodo_pago) LIKE '%EFECTIVO%' THEN 1
                WHEN UPPER(nom_metodo_pago) = 'YAPE' THEN 2
                WHEN UPPER(nom_metodo_pago) = 'PLIN' THEN 3
                WHEN UPPER(nom_metodo_pago) LIKE '%TARJETA%' THEN 4
                ELSE 5 END, id ASC")
            ->get()
            ->map(function ($mp) {
                $mp->nom_metodo_pago = mb_strtoupper((string)$mp->nom_metodo_pago, 'UTF-8');
                return $mp;
            });

        return response()->json([
            'estados_pago' => $estadosPagoQuery->get(),
            'estados_ropa' => EstadoRopa::all(),
            'metodos_pago' => $metodos,
            'locales' => $localesQuery->get(),
        ]);
    }

    /**
     * Genera y retorna la información/URL del PDF del comprobante.
     * Almacenamiento organizado por año/mes: storage/app/public/comprobantes/YYYY/MM/*.pdf
     * Soporta formatos: ticket (por defecto, 80mm/72mm) y a4 (hoja estándar A4).
     */
    public function generarPdf(Request $request, int $id)
    {
        $comprobante = Comprobante::with([
            'cliente',
            'estadoComprobante',
            'estadoRopa',
            'metodoPago',
            'usuario',
            'detalles.servicio'
        ])->findOrFail($id);

        $force = $request->boolean('force', false);
        $format = strtolower($request->query('format', $request->query('formato', 'a4')));
        if (!in_array($format, ['ticket', 'a4'], true)) {
            $format = 'a4';
        }

        $result = $this->createOrRetrievePdf($comprobante, $force, $format);

        return response()->json($result);
    }

    /**
     * Crea o recupera el archivo PDF físico en disco (formato a4 por defecto o ticket).
     */
    private function createOrRetrievePdf(Comprobante $comprobante, bool $force = false, string $format = 'a4'): array
    {
        $date = Carbon::parse($comprobante->fecha ?? now());
        $year = $date->format('Y');
        $month = $date->format('m');

        $safeCode = preg_replace('/[^A-Za-z0-9_\-]/', '_', $comprobante->cod_comprobante);
        $filename = $format === 'a4' ? "{$safeCode}_a4.pdf" : "{$safeCode}.pdf";
        $relativeDir = "comprobantes/{$year}/{$month}";
        $relativePath = "{$relativeDir}/{$filename}";

        $disk = Storage::disk('public');

        $logoPath = public_path('images/logo_sepriet.jpeg');
        if (!file_exists($logoPath)) {
            $logoPath = public_path('images/logo_sepreit.jpeg');
        }
        $logoTimestamp = file_exists($logoPath) ? filemtime($logoPath) : 0;
        $viewName = $format === 'a4' ? 'pdf.comprobante_a4' : 'pdf.comprobante_ticket';
        $viewPath = resource_path('views/' . str_replace('.', '/', $viewName) . '.blade.php');
        $viewTimestamp = file_exists($viewPath) ? filemtime($viewPath) : 0;
        $templateTimestamp = max($logoTimestamp, $viewTimestamp);

        $comprobanteTimestamp = 0;
        if (!empty($comprobante->fecha_actualizacion)) {
            $comprobanteTimestamp = max($comprobanteTimestamp, Carbon::parse($comprobante->fecha_actualizacion)->timestamp);
        }
        if (!empty($comprobante->fecha_actualizacion_estado_ropa)) {
            $comprobanteTimestamp = max($comprobanteTimestamp, Carbon::parse($comprobante->fecha_actualizacion_estado_ropa)->timestamp);
        }
        if (!empty($comprobante->fecha_actualizacion_estado_comprobante)) {
            $comprobanteTimestamp = max($comprobanteTimestamp, Carbon::parse($comprobante->fecha_actualizacion_estado_comprobante)->timestamp);
        }
        if (!empty($comprobante->updated_at)) {
            $comprobanteTimestamp = max($comprobanteTimestamp, Carbon::parse($comprobante->updated_at)->timestamp);
        }

        $pdfNeedsRegeneration = $force
            || !$disk->exists($relativePath)
            || ($templateTimestamp > 0 && $disk->lastModified($relativePath) < $templateTimestamp)
            || ($comprobanteTimestamp > 0 && $disk->lastModified($relativePath) < $comprobanteTimestamp);

        // Regenerar si no existe, si se solicita forzar, o si el logo/plantilla es más reciente que el PDF existente
        if ($pdfNeedsRegeneration) {
            $comprobante->loadMissing([
                'cliente',
                'estadoComprobante',
                'estadoRopa',
                'metodoPago',
                'usuario',
                'detalles.servicio',
            ]);

            $local = Local::where('habilitado', 1)->first();

            $empresaRuc = config('services.sunat.ruc') ?: (env('EMPRESA_RUC') ?: '15614550373');
            if ($local && !empty($local->ruc)) {
                $empresaRuc = preg_replace('/\D/', '', $local->ruc);
            }

            $tipoComprobanteNombre = match ($comprobante->tipo_comprobante) {
                'F' => 'FACTURA ELECTRONICA',
                'B' => 'BOLETA DE VENTA ELECTRONICA',
                default => 'NOTA DE VENTA',
            };

            // Formato de serie y número: ej. B001 N° 00078656 / NV001 N° 00005848
            $parts = explode('-', $comprobante->cod_comprobante ?? '');
            $serie = $parts[0] ?? ($comprobante->tipo_comprobante === 'F' ? 'F001' : ($comprobante->tipo_comprobante === 'B' ? 'B001' : 'NV001'));
            $numRaw = isset($parts[1]) ? $parts[1] : (string)$comprobante->id;
            $correlativoStr = str_pad($numRaw, 8, '0', STR_PAD_LEFT);
            $numeroComprobanteCompleto = "{$serie} N° {$correlativoStr}";

            $fechaObj = Carbon::parse($comprobante->fecha ?? now());
            $fechaEmision = $fechaObj->format('d/m/Y');
            $horaEmision = $fechaObj->format('h:i a');

            $cajeroNombre = strtoupper($comprobante->usuario->name ?? ($comprobante->usuario->username ?? 'CAJERO'));
            $condicionPago = strtoupper($comprobante->metodoPago->nom_metodo_pago ?? 'EFECTIVO');
            $estadoRopa = strtoupper($comprobante->estadoRopa->nom_estado_ropa ?? 'RECIBIDO');
            $estadoPago = strtoupper($comprobante->estadoComprobante->nom_estado ?? 'DEBE');

            $clienteNombre = strtoupper(!empty($comprobante->razon_social) ? $comprobante->razon_social : ($comprobante->cliente->nombres ?? 'CLIENTES VARIOS'));
            $clienteDocumento = !empty($comprobante->num_ruc) ? $comprobante->num_ruc : ($comprobante->cliente->dni ?? '-');
            $clienteTelefono = $comprobante->cliente->telefono ?? null;

            $badgeClass = match ($comprobante->estado_comprobante_id) {
                1 => 'badge-debe',
                2 => 'badge-abono',
                4 => 'badge-cancelado',
                default => 'badge-debe',
            };

            $logoBase64 = null;
            if (file_exists($logoPath)) {
                $logoBase64 = 'data:image/jpeg;base64,' . base64_encode(file_get_contents($logoPath));
            }

            // Generación de Código QR según normativa SUNAT (escala 2 para ancho compacto de ~25mm)
            $qrString = \App\Services\SunatQrService::buildSunatQrString($comprobante, $local);
            $qrBase64 = \App\Services\SunatQrService::generateQrBase64($qrString, 2);
            $codigoHash = \App\Services\SunatQrService::getCodigoHash($comprobante, $local);

            // Cálculos tributarios oficiales
            $costoTotal = (float)($comprobante->costo_total ?? 0);
            $montoAbonado = (float)($comprobante->monto_abonado ?? 0);
            $montoRestante = max(0, round($costoTotal - $montoAbonado, 2));

            $opGravadas = round($costoTotal / 1.18, 2);
            $igv = round($costoTotal - $opGravadas, 2);
            $opInafectas = 0.00;
            $opExoneradas = 0.00;

            $totalLetras = \App\Services\NumeroALetras::convertir($costoTotal, 'SOLES');

            $pdf = Pdf::loadView($viewName, compact(
                'comprobante',
                'local',
                'empresaRuc',
                'tipoComprobanteNombre',
                'numeroComprobanteCompleto',
                'fechaEmision',
                'horaEmision',
                'cajeroNombre',
                'condicionPago',
                'estadoRopa',
                'estadoPago',
                'clienteNombre',
                'clienteDocumento',
                'clienteTelefono',
                'badgeClass',
                'logoBase64',
                'qrBase64',
                'qrString',
                'codigoHash',
                'costoTotal',
                'montoAbonado',
                'montoRestante',
                'opGravadas',
                'opInafectas',
                'opExoneradas',
                'igv',
                'totalLetras'
            ));

            if ($format === 'a4') {
                $pdf->setPaper('a4', 'portrait');
            } else {
                // Dimensiones calibradas según especificación de cabezal térmico: ancho 72mm (204.09 pt)
                // Altura compacta optimizada para corte continuo en página única
                $itemCount = $comprobante->detalles ? $comprobante->detalles->count() : 1;
                $calculatedHeight = max(510.0, 470 + ($itemCount * 18));
                $pdf->setPaper([0, 0, 204.09, $calculatedHeight], 'portrait');
            }

            // Asegurar directorio y guardar
            $disk->makeDirectory($relativeDir);
            $disk->put($relativePath, $pdf->output());
        }

        $requestBase = request()->hasHeader('Host') ? request()->getSchemeAndHttpHost() : null;
        $configuredUrl = config('app.url');
        $isLocalhostConfig = empty($configuredUrl) || in_array(parse_url($configuredUrl, PHP_URL_HOST), ['localhost', '127.0.0.1'], true);

        if ($requestBase && ($isLocalhostConfig || empty($configuredUrl))) {
            $baseUrl = rtrim($requestBase, '/');
        } else {
            $baseUrl = rtrim($configuredUrl ?: $requestBase ?: url('/'), '/');
        }
        $publicUrl = "{$baseUrl}/storage/{$relativePath}";

        return [
            'success' => true,
            'comprobante_id' => $comprobante->id,
            'cod_comprobante' => $comprobante->cod_comprobante,
            'format' => $format,
            'filename' => $filename,
            'relative_path' => $relativePath,
            'url' => $publicUrl,
            'size' => $disk->exists($relativePath) ? $disk->size($relativePath) : null,
            'created_at' => $disk->exists($relativePath) ? Carbon::createFromTimestamp($disk->lastModified($relativePath))->toIso8601String() : now()->toIso8601String(),
        ];
    }

    /**
     * Envía el comprobante en PDF y notificación mediante el API de TextMeBot.
     */
    public function enviarWhatsAppTextMeBot(Request $request, int $id)
    {
        $validated = $request->validate([
            'phone' => 'required|string',
            'apikey' => 'nullable|string',
            'message' => 'nullable|string',
            'second_message' => 'nullable|string',
            'force_regenerate_pdf' => 'nullable|boolean',
            'format' => 'nullable|string',
            'only_text' => 'nullable|boolean',
        ]);

        $comprobante = Comprobante::with([
            'cliente',
            'estadoComprobante',
            'estadoRopa',
            'metodoPago',
            'usuario',
            'detalles.servicio'
        ])->findOrFail($id);

        $onlyText = $request->boolean('only_text', false);

        // 1. Generar o recuperar PDF (a4 por defecto o ticket) solo si se requiere adjuntar documento
        $pdfInfo = null;
        if (!$onlyText) {
            $force = !empty($validated['force_regenerate_pdf']);
            $format = !empty($validated['format']) && in_array(strtolower($validated['format']), ['ticket', 'a4'], true)
                ? strtolower($validated['format'])
                : 'a4';
            $pdfInfo = $this->createOrRetrievePdf($comprobante, $force, $format);
        }

        // 2. Obtener credenciales y parámetros de TextMeBot
        $apiKey = !empty($validated['apikey'])
            ? trim($validated['apikey'])
            : config('services.textmebot.api_key', env('TEXTMEBOT_API_KEY'));

        if (empty($apiKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Falta la API Key de TextMeBot. Configúrala en los ajustes o ingrésala en el modal.',
                'pdf' => $pdfInfo,
            ], 422);
        }

        // Limpiar número de teléfono: solo dígitos
        $cleanPhone = preg_replace('/\D/', '', $validated['phone']);
        if (strlen($cleanPhone) < 8) {
            return response()->json([
                'success' => false,
                'message' => 'Número de teléfono inválido para WhatsApp.',
            ], 422);
        }

        $captionMessage = !empty($validated['message']) ? $validated['message'] : "Comprobante {$comprobante->cod_comprobante}";

        // 3. Ejecutar petición a TextMeBot API (con documento o solo texto)
        try {
            $apiUrl = 'https://api.textmebot.com/send.php';
            $params = [
                'recipient' => '+' . ltrim($cleanPhone, '+'),
                'apikey' => $apiKey,
                'text' => $captionMessage,
                'json' => 'yes',
            ];

            if (!$onlyText && $pdfInfo) {
                $params['document'] = $pdfInfo['url'];
                $params['filename'] = $pdfInfo['filename'] ?? "{$comprobante->cod_comprobante}.pdf";
            }

            $response = Http::timeout(25)->get($apiUrl, $params);

            $body = $response->body();
            $status = $response->status();

            if ($response->successful()) {
                $decoded = json_decode($body, true);
                if (is_array($decoded) && isset($decoded['status']) && $decoded['status'] === 'error') {
                    $errorComment = $decoded['comment'] ?? 'Error devuelto por la API de TextMeBot';
                    return response()->json([
                        'success' => false,
                        'message' => "TextMeBot: {$errorComment}",
                        'textmebot_response' => $body,
                        'pdf' => $pdfInfo,
                    ], 400);
                }

                $secondMessage = !empty($validated['second_message']) ? trim($validated['second_message']) : null;
                $secondStatus = null;
                if ($secondMessage) {
                    usleep(700000); // 700ms pause to guarantee proper delivery order
                    try {
                        $secondResponse = Http::timeout(25)->get($apiUrl, [
                            'recipient' => '+' . ltrim($cleanPhone, '+'),
                            'apikey' => $apiKey,
                            'text' => $secondMessage,
                            'json' => 'yes',
                        ]);
                        $secondStatus = $secondResponse->body();
                    } catch (\Exception $e2) {
                        \Log::warning("Error sending second message via TextMeBot: " . $e2->getMessage());
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => $secondMessage
                        ? 'Comprobante y mensaje de agradecimiento enviados exitosamente por WhatsApp.'
                        : 'PDF enviado exitosamente al cliente por WhatsApp.',
                    'textmebot_response' => $body,
                    'second_response' => $secondStatus,
                    'pdf' => $pdfInfo,
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => "TextMeBot respondió con error (Código {$status}): {$body}",
                'textmebot_response' => $body,
                'pdf' => $pdfInfo,
            ], 400);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de conexión con el API de TextMeBot: ' . $e->getMessage(),
                'pdf' => $pdfInfo,
            ], 500);
        }
    }
}
