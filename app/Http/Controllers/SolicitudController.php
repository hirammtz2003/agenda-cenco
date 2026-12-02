<?php

namespace App\Http\Controllers;

use App\Models\Fecha;
use App\Models\Horario;
use App\Models\Laboratorio;
use App\Models\Materia;
use App\Models\Practica;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SolicitudController extends Controller
{
    public function index()
    {
        return view('usuarios.solicitud.solicitud');
    }

    // ============ AUTOCOMPLETES / SELECTS DINÁMICOS ============

    public function listarLaboratorios()
    {
        try {
            $laboratorios = Laboratorio::orderBy('nombre')->get();
            return response()->json(['success' => true, 'laboratorios' => $laboratorios]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function listarMateriasPorLaboratorio(Request $request)
    {
        try {
            $idLaboratorio = $request->get('id_laboratorio');
            $query = Materia::query();
            if ($idLaboratorio) {
                $query->where('id_laboratorio', $idLaboratorio);
            }
            $materias = $query->orderBy('nombre')->get(['id', 'nombre']);
            return response()->json(['success' => true, 'materias' => $materias]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Autocompletado de grupos.
     */
    public function buscarGrupos(Request $request)
    {
        try {
            $query = $request->get('q', '');
            if (strlen($query) < 1) {
                return response()->json([]);
            }

            $grupos = \App\Models\Grupo::where(function ($q) use ($query) {
                    $q->where('semestre', 'LIKE', "%{$query}%")
                    ->orWhere('grupo', 'LIKE', "%{$query}%")
                    ->orWhere('carrera', 'LIKE', "%{$query}%")
                    ->orWhere('ciclo_escolar', 'LIKE', "%{$query}%");
                })
                ->limit(10)
                ->get()
                ->map(function ($g) {
                    return [
                        'id' => $g->id,
                        'nombre' => "{$g->semestre} {$g->grupo} - {$g->carrera}" . 
                                    ($g->ciclo_escolar ? " ({$g->ciclo_escolar})" : '')
                    ];
                });

            return response()->json($grupos);
        } catch (\Exception $e) {
            return response()->json([]);
        }
    }

    // ============ FECHA POR DEFECTO ============

    /**
     * Calcula la fecha por defecto (próximo día hábil).
     * Salta sábados, domingos y días inhábiles.
     */
    public function calcularFechaInicioDefault()
    {
        try {
            // Obtener el inicio de semestre
            $inicioSemestre = Fecha::where('tipo', 'Inicio de semestre')->first();
            
            // Si no está configurado, usar mañana
            $fecha = $inicioSemestre 
                ? Carbon::parse($inicioSemestre->fecha)
                : Carbon::tomorrow();

            // Si el inicio de semestre es pasado o es hoy, partir de mañana
            $hoy = Carbon::today();
            if ($fecha->lte($hoy)) {
                $fecha = Carbon::tomorrow();
            }

            // Obtener días inhábiles
            $diasInhabiles = Fecha::where('tipo', 'Día inhábil')->pluck('fecha')->map(function ($f) {
                return $f instanceof \Carbon\Carbon ? $f->format('Y-m-d') : (string) $f;
            })->toArray();

            // Saltar fines de semana e inhábiles
            $intentos = 0;
            while ($intentos < 30) {
                $esFinDeSemana = $fecha->isWeekend();
                $esInhabil = in_array($fecha->format('Y-m-d'), $diasInhabiles);

                if (!$esFinDeSemana && !$esInhabil) {
                    break;
                }
                $fecha->addDay();
                $intentos++;
            }

            return response()->json([
                'success' => true,
                'fecha' => $fecha->format('Y-m-d'),
                'semestre_inicio' => $inicioSemestre ? $inicioSemestre->fecha->format('Y-m-d') : null,
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    // ============ BÚSQUEDA DE HORAS DISPONIBLES ============

    /**
     * Devuelve los horarios disponibles (registros en tabla horarios)
     * que coinciden con laboratorio, materia y son a partir de la fecha indicada.
     * Excluye días inhábiles y horarios ya reservados (a menos que hora_fija sea true).
     */
    public function buscarHorasDisponibles(Request $request)
    {
        try {
            $validator = validator($request->all(), [
                'id_laboratorio' => 'required|exists:laboratorios,id',
                'id_materia' => 'required|exists:materias,id',
                'id_grupo' => 'required|exists:grupos,id',
                'fecha_inicio' => 'required|date',
                'horas_requeridas' => 'required|integer|min:1|max:168',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => implode(', ', $validator->errors()->all())
                ], 422);
            }

            $fechaInicio = Carbon::parse($request->fecha_inicio);

            // 🔒 Obtener límites de semestre
            $inicioSemestre = Fecha::where('tipo', 'Inicio de semestre')->first();
            $finSemestre = Fecha::where('tipo', 'Fin de semestre')->first();

            // Validar que existan
            if (!$inicioSemestre || !$finSemestre) {
                return response()->json([
                    'success' => false,
                    'message' => '⚠️ Aún no se han configurado las fechas de inicio y fin de semestre.'
                ]);
            }

            $fechaMin = $inicioSemestre->fecha->startOfDay();
            $fechaMax = $finSemestre->fecha->endOfDay();

            // Validar que la fecha de inicio esté dentro del semestre
            if ($fechaInicio->lt($fechaMin)) {
                $fechaInicio = $fechaMin->copy();
            }
            if ($fechaInicio->gt($fechaMax)) {
                return response()->json([
                    'success' => false,
                    'message' => '⚠️ La fecha de inicio está después del fin del semestre.'
                ]);
            }

            // Días inhábiles (solo del tipo "Día inhábil")
            $diasInhabiles = Fecha::where('tipo', 'Día inhábil')
                ->pluck('fecha')
                ->map(function ($f) {
                    return $f instanceof \Carbon\Carbon ? $f->format('Y-m-d') : (string) $f;
                })
                ->toArray();

            // Obtener los horarios que coinciden con laboratorio, materia, grupo Y maestro actual
            $horarios = Horario::with(['grupo', 'maestro', 'materia', 'laboratorio'])
                ->where('id_laboratorio', $request->id_laboratorio)
                ->where('id_materia', $request->id_materia)
                ->where('id_grupo', $request->id_grupo)
                ->where('id_maestro', Auth::id())
                ->orderBy('dia')
                ->orderBy('hora')
                ->get();

            // Mapear días de la semana
            $diasMap = ['L' => 1, 'M' => 2, 'X' => 3, 'J' => 4, 'V' => 5];

            // Generar lista de fechas dentro del semestre, desde la fecha de inicio
            $fechaActual = $fechaInicio->copy();
            $fechasValidas = [];
            $iteraciones = 0;
            $maxIteraciones = 365; // límite de seguridad

            while ($fechaActual->lte($fechaMax) && $iteraciones < $maxIteraciones) {
                $fechaStr = $fechaActual->format('Y-m-d');
                $diaSemana = $fechaActual->dayOfWeek;

                // Excluir días inhábiles y fines de semana
                if (!in_array($fechaStr, $diasInhabiles) && $diaSemana >= 1 && $diaSemana <= 5) {
                    $fechasValidas[] = $fechaActual->copy();
                }
                $fechaActual->addDay();
                $iteraciones++;
            }

            // Construir la lista de horas disponibles
            $resultado = [];
            foreach ($fechasValidas as $fecha) {
                $diaSemana = $fecha->dayOfWeek;

                foreach ($horarios as $h) {
                    if (($diasMap[$h->dia] ?? null) !== $diaSemana) {
                        continue;
                    }

                    // Verificar que no esté ya reservada esa fecha + horario
                    $yaReservado = Practica::where('id_horario', $h->id)
                        ->where('fecha_reserva', $fecha->format('Y-m-d'))
                        ->whereIn('estatus', ['Reservada', 'Cumplida'])
                        ->exists();
                    if ($yaReservado) {
                        continue;
                    }

                    $resultado[] = [
                        'id_horario' => $h->id,
                        'fecha' => $fecha->format('Y-m-d'),
                        'fecha_legible' => $fecha->format('d/m/Y'),
                        'dia_semana' => $h->dia_legible,
                        'hora' => $h->hora,
                        'hora_legible' => $h->hora_legible,
                        'hora_fija' => (bool) $h->hora_fija,
                        'grupo_nombre' => $h->grupo ? "{$h->grupo->semestre} {$h->grupo->grupo} - {$h->grupo->carrera}" : null,
                        'maestro_nombre' => $h->maestro ? $h->maestro->nombre_completo : null,
                        'materia_nombre' => $h->materia ? $h->materia->nombre : null,
                        'laboratorio_nombre' => $h->laboratorio ? $h->laboratorio->nombre : null,
                    ];
                }
            }

            // Ordenar por fecha y hora
            usort($resultado, function ($a, $b) {
                if ($a['fecha'] === $b['fecha']) {
                    return $a['hora'] <=> $b['hora'];
                }
                return $a['fecha'] <=> $b['fecha'];
            });

            // Limitar a 2× las horas requeridas
            $limite = ((int) $request->horas_requeridas) * 2;
            $resultado = array_slice($resultado, 0, $limite);

            return response()->json([
                'success' => true,
                'horas' => $resultado,
                'total' => count($resultado),
                'semestre' => [
                    'inicio' => $inicioSemestre->fecha->format('Y-m-d'),
                    'fin' => $finSemestre->fecha->format('Y-m-d'),
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al buscar horas disponibles: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    // ============ GUARDAR SOLICITUD ============

    public function store(Request $request)
    {
        try {
            $validator = validator($request->all(), [
                'current_password' => 'required|current_password',
                'reservas' => 'required|array|min:1',
                'reservas.*.id_horario' => 'required|exists:horarios,id',
                'reservas.*.fecha' => 'required|date',
                'nombre' => 'nullable|string|max:50',
                'no_actividad' => 'nullable|integer',
                'competencia' => 'nullable|string|max:255',
                'atributo' => 'nullable|string|max:255',
                'materiales' => 'nullable|array',
                'herramientas' => 'nullable|array',
                'notas' => 'nullable|string|max:255',
                // Datos para saber si estamos editando
                'id_base' => 'nullable|exists:practicas,id',
                'horario_id_original' => 'nullable|exists:horarios,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => implode(', ', $validator->errors()->all())
                ], 422);
            }

            DB::beginTransaction();

            $datosPractica = [
                'nombre' => $request->nombre,
                'no_actividad' => $request->no_actividad,
                'competencia' => $request->competencia,
                'atributo' => $request->atributo,
                'materiales' => $request->materiales,
                'herramientas' => $request->herramientas,
                'notas' => $request->notas,
            ];

            // 1. Si estamos editando, actualizamos los registros viejos
            if ($request->filled('id_base') && $request->filled('horario_id_original')) {
                $base = Practica::find($request->id_base);
                $horarioOrig = \App\Models\Horario::find($request->horario_id_original);

                if ($base && $horarioOrig) {
                    // Buscar todos los registros de esta práctica base
                    $registrosViejos = Practica::where('nombre', $base->nombre)
                        ->where('no_actividad', $base->no_actividad)
                        ->where('competencia', $base->competencia)
                        ->where('atributo', $base->atributo)
                        ->where('notas', $base->notas)
                        ->whereHas('horario', function($q) use ($horarioOrig) {
                            $q->where('id_grupo', $horarioOrig->id_grupo)
                            ->where('id_maestro', $horarioOrig->id_maestro)
                            ->where('id_materia', $horarioOrig->id_materia)
                            ->where('id_laboratorio', $horarioOrig->id_laboratorio);
                        })
                        ->get();

                    // Actualizar SOLO los datos de la práctica (sin tocar fechas ni horarios)
                    foreach ($registrosViejos as $reg) {
                        $reg->update($datosPractica);
                    }
                }
            }

            // 2. Crear los NUEVOS registros (las horas seleccionadas)
            $creadas = 0;
            foreach ($request->reservas as $reserva) {
                $existe = Practica::where('id_horario', $reserva['id_horario'])
                    ->where('fecha_reserva', $reserva['fecha'])
                    ->whereIn('estatus', ['Reservada', 'Cumplida'])
                    ->exists();
                
                if ($existe) continue;

                Practica::create(array_merge($datosPractica, [
                    'estatus' => 'Reservada',
                    'fecha_solicitud' => now(), // Nueva fecha de solicitud
                    'id_horario' => $reserva['id_horario'],
                    'fecha_reserva' => $reserva['fecha'],
                ]));
                $creadas++;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $creadas > 0 
                    ? "✅ Se agregaron {$creadas} nueva(s) hora(s) y se actualizaron los datos." 
                    : "✅ Datos de la práctica actualizados correctamente.",
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al guardar solicitud: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function editar($id)
    {
        $user = Auth::user();
        
        // Obtener la práctica base
        $practica = Practica::with(['horario.grupo', 'horario.materia', 'horario.laboratorio', 'horario.maestro'])->findOrFail($id);

        // Validar permisos
        if (!$user->isAdmin() && $practica->horario->id_maestro !== $user->id) {
            abort(403, 'Sin permisos.');
        }

        // Obtener todos los registros de esta práctica base
        $registros = Practica::where('nombre', $practica->nombre)
            ->where('no_actividad', $practica->no_actividad)
            ->where('competencia', $practica->competencia)
            ->where('atributo', $practica->atributo)
            ->where('notas', $practica->notas)
            ->whereHas('horario', function($q) use ($practica) {
                $q->where('id_grupo', $practica->horario->id_grupo)
                ->where('id_maestro', $practica->horario->id_maestro)
                ->where('id_materia', $practica->horario->id_materia)
                ->where('id_laboratorio', $practica->horario->id_laboratorio);
            })
            ->get();

        $datosBase = [
            'id_base' => $practica->id,
            'horario_id_original' => $practica->id_horario,
            'nombre' => $practica->nombre,
            'no_actividad' => $practica->no_actividad,
            'competencia' => $practica->competencia,
            'atributo' => $practica->atributo,
            'materiales' => $practica->materiales ?? [],
            'herramientas' => $practica->herramientas ?? [],
            'notas' => $practica->notas,
            'horas_actuales' => $registros->count(),
            'laboratorio_id' => $practica->horario->id_laboratorio,
            'materia_id' => $practica->horario->id_materia,
            'grupo_id' => $practica->horario->id_grupo,
        ];

        return view('usuarios.solicitud.solicitud', compact('datosBase'));
    }

    public function obtenerGrupo($id)
    {
        $grupo = \App\Models\Grupo::find($id);
        if (!$grupo) return response()->json(['success' => false]);
        
        return response()->json([
            'success' => true,
            'grupo' => [
                'id' => $grupo->id,
                'nombre' => "{$grupo->semestre} {$grupo->grupo} - {$grupo->carrera}" . ($grupo->ciclo_escolar ? " ({$grupo->ciclo_escolar})" : '')
            ]
        ]);
    }
}