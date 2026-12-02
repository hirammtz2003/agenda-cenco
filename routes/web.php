<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\MiPerfilController;
use App\Http\Controllers\Admin\UsuarioController;
use App\Http\Controllers\Admin\GrupoController;
use App\Http\Controllers\Admin\MateriaLaboratorioController;
use App\Http\Controllers\Admin\HorarioController;
use App\Http\Controllers\SolicitudController;
use App\Http\Controllers\Admin\HistorialController;
use App\Http\Controllers\Admin\HorarioGeneralController;

// ============ RUTAS PÚBLICAS ============
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Recuperación de contraseña
Route::post('/recuperacion/validar', [App\Http\Controllers\Auth\RecuperacionController::class, 'validar'])
    ->name('recuperacion.validar');

// ============ RUTAS PROTEGIDAS ============
Route::middleware(['auth', 'verificar.password.temporal'])->group(function () {
    
    // Página de inicio
    Route::get('/', function () {
        return view('welcome');
    })->name('welcome');
    
    // Perfil de usuario
    Route::get('/perfil', [MiPerfilController::class, 'show'])->name('mi-perfil');
    Route::put('/perfil', [MiPerfilController::class, 'update'])->name('profile.update');
    
    // ============ SOLICITUD DE RESERVA ============
    Route::prefix('solicitud')->name('solicitud.')->group(function () {
        Route::get('/', [SolicitudController::class, 'index'])->name('index');
        Route::post('/store', [SolicitudController::class, 'store'])->name('store');
        
        // Nuevos endpoints
        Route::get('/laboratorios/listar', [SolicitudController::class, 'listarLaboratorios'])->name('laboratorios.listar');
        Route::get('/materias-por-laboratorio', [SolicitudController::class, 'listarMateriasPorLaboratorio'])->name('materias.por.laboratorio');
        Route::get('/buscar-grupos', [SolicitudController::class, 'buscarGrupos'])->name('buscar.grupos');  // ← NUEVA
        Route::get('/buscar-horas-disponibles', [SolicitudController::class, 'buscarHorasDisponibles'])->name('buscar.horas');
        Route::get('/fecha-inicio-default', [SolicitudController::class, 'calcularFechaInicioDefault'])->name('fecha.default');

        Route::get('/editar/{id}', [SolicitudController::class, 'editar'])->name('editar');
        Route::get('/grupo/{id}', [SolicitudController::class, 'obtenerGrupo'])->name('grupo.obtener');
    });

    Route::prefix('historial')->name('historial.')->group(function () {
        Route::get('/', [HistorialController::class, 'index'])->name('index');
        Route::get('/listar', [HistorialController::class, 'listar'])->name('listar');
        Route::get('/detalles/{id}', [HistorialController::class, 'detalles'])->name('detalles');
        Route::post('/actualizar-estatus', [HistorialController::class, 'actualizarEstatusHora'])->name('actualizar.estatus');
        Route::delete('/{id}', [HistorialController::class, 'eliminar'])->name('eliminar');
        
        Route::get('/laboratorios/listar', [HistorialController::class, 'listarLaboratorios'])->name('laboratorios.listar');
        Route::get('/materias-por-laboratorio', [HistorialController::class, 'listarMateriasPorLaboratorio'])->name('materias.por.laboratorio');
    });

    // Horario General (visible para todos los usuarios autenticados)
    Route::prefix('horario-general')->name('admin.horario-general.')->group(function () {
        Route::get('/', [App\Http\Controllers\Admin\HorarioGeneralController::class, 'index'])->name('index');
        Route::get('/datos', [App\Http\Controllers\Admin\HorarioGeneralController::class, 'datos'])->name('datos');
    });

    Route::get('/welcome-datos', [App\Http\Controllers\Admin\HorarioGeneralController::class, 'welcomeDatos'])
    ->name('admin.horario-general.welcome-datos');
    
    // ============ MÓDULOS DE ADMINISTRACIÓN (SOLO ADMIN) ============
    Route::prefix('admin')->name('admin.')->middleware(['admin'])->group(function () {
        
        Route::get('/', function () {
            return redirect()->route('admin.usuarios.index');
        });
        
        // Administración de Usuarios
        Route::prefix('usuarios')->name('usuarios.')->group(function () {
            Route::get('/', [UsuarioController::class, 'index'])->name('index');
            Route::get('/registro', [UsuarioController::class, 'create'])->name('registro');
            Route::post('/', [UsuarioController::class, 'store'])->name('store');
            Route::get('/consulta', [UsuarioController::class, 'consulta'])->name('consulta');
            Route::get('/seguridad', [UsuarioController::class, 'seguridad'])->name('seguridad');
            
            // AJAX endpoints
            Route::post('/update-bulk', [UsuarioController::class, 'updateBulk'])->name('update-bulk');
            Route::delete('/{id}', [UsuarioController::class, 'destroy'])->name('destroy');
            Route::post('/buscar-seguridad', [UsuarioController::class, 'buscarParaSeguridad'])->name('buscar-seguridad');
            Route::get('/{id}/obtener-seguridad', [UsuarioController::class, 'obtenerUsuarioSeguridad'])->name('obtener-seguridad');
            Route::post('/guardar-seguridad', [UsuarioController::class, 'guardarSeguridad'])->name('guardar-seguridad');
        });
        
        // Administración de Grupos
        Route::prefix('grupos')->name('grupos.')->group(function () {
            Route::get('/', [GrupoController::class, 'index'])->name('index');
            Route::get('/listar', [GrupoController::class, 'listar'])->name('listar');
            Route::post('/guardar', [GrupoController::class, 'guardar'])->name('guardar');
            Route::get('/{id}', [GrupoController::class, 'obtener'])->name('obtener');
            Route::delete('/{id}', [GrupoController::class, 'eliminar'])->name('eliminar');
        });

        // Configuración de Materias y Laboratorios
        Route::prefix('materias-lab')->name('materias.')->group(function () {
            Route::get('/', [MateriaLaboratorioController::class, 'index'])->name('index');
            
            // Materias
            Route::get('/materias/listar', [MateriaLaboratorioController::class, 'listarMaterias'])->name('listar');
            Route::post('/materias/guardar', [MateriaLaboratorioController::class, 'guardarMateria'])->name('guardar');
            Route::get('/materias/{id}', [MateriaLaboratorioController::class, 'obtenerMateria'])->name('obtener');
            Route::delete('/materias/{id}', [MateriaLaboratorioController::class, 'eliminarMateria'])->name('eliminar');
            
            // Laboratorios
            Route::get('/laboratorios/listar', [MateriaLaboratorioController::class, 'listarLaboratorios'])->name('lab.listar');
            Route::post('/laboratorios/guardar', [MateriaLaboratorioController::class, 'guardarLaboratorio'])->name('lab.guardar');
            Route::get('/laboratorios/{id}', [MateriaLaboratorioController::class, 'obtenerLaboratorio'])->name('lab.obtener');
            Route::delete('/laboratorios/{id}', [MateriaLaboratorioController::class, 'eliminarLaboratorio'])->name('lab.eliminar');
            
            // Listado completo de laboratorios para el select de materias
            Route::get('/laboratorios-para-select', [MateriaLaboratorioController::class, 'listarLaboratorios'])->name('lab.select');
        });

        // Carga de Horarios
        Route::prefix('horarios')->name('horarios.')->group(function () {
            Route::get('/', [HorarioController::class, 'index'])->name('index');
            
            // Autocompletes
            Route::get('/buscar/grupos', [HorarioController::class, 'buscarGrupos'])->name('buscar.grupos');
            Route::get('/buscar/maestros', [HorarioController::class, 'buscarMaestros'])->name('buscar.maestros');
            Route::get('/buscar/materias', [HorarioController::class, 'buscarMaterias'])->name('buscar.materias');
            
            // ⚠️ RUTAS ESPECÍFICAS PRIMERO (antes de /{id})
            Route::get('/listar', [HorarioController::class, 'listarHorarios'])->name('listar');
            Route::post('/guardar', [HorarioController::class, 'guardarHorario'])->name('guardar');
            Route::get('/laboratorios/listar', [HorarioController::class, 'listarLaboratorios'])->name('laboratorios.listar');
            Route::get('/materias-por-laboratorio', [HorarioController::class, 'listarMateriasPorLaboratorio'])->name('materias.por.laboratorio');
            
            // Días inhábiles (rutas específicas)
            Route::get('/dias/listar', [HorarioController::class, 'listarDias'])->name('dias.listar');
            Route::post('/dias/guardar', [HorarioController::class, 'guardarDia'])->name('dias.guardar');
            Route::get('/dias/{id}', [HorarioController::class, 'obtenerDia'])->name('dias.obtener');
            Route::delete('/dias/{id}', [HorarioController::class, 'eliminarDia'])->name('dias.eliminar');
            
            // ⚠️ RUTAS CON PARÁMETRO AL FINAL (con restricción numérica)
            Route::get('/{id}', [HorarioController::class, 'obtenerHorario'])
                ->where('id', '[0-9]+')
                ->name('obtener');
            Route::delete('/{id}', [HorarioController::class, 'eliminarHorario'])
                ->where('id', '[0-9]+')
                ->name('eliminar');
        });
    });    
});