<?php

namespace App\Support;

/**
 * Los cachés que viven lo que dura una petición, en un solo sitio.
 *
 * Varias clases guardan en variables estáticas lo que ya le preguntaron a la
 * base —equipos de comisión, reemplazos, tiendas cerradas, si existe tal
 * columna— para no repetir la consulta en cada mes de un cálculo. En una
 * petición web eso está bien: cada una empieza con PHP limpio.
 *
 * Donde NO empiezan limpias es en el trabajador de la cola (`queue:work`, un
 * proceso que vive horas y atiende un trabajo tras otro) y en las pruebas
 * (todas en el mismo proceso). Ahí lo guardado por un trabajo seguiría vivo
 * en el siguiente. Por eso se olvida todo antes de cada trabajo de la cola
 * (AppServiceProvider) y antes de cada prueba (TestCase).
 *
 * Quien agregue un caché estático nuevo lo suma aquí.
 */
class CachesDePeticion
{
    public static function olvidarTodo(): void
    {
        \App\Models\TipoProceso::olvidarCache();
        \App\Models\TiendaAsesor::olvidarCache();
        \App\Http\Controllers\FichaTecnicaController::olvidarEsquema();
        \App\Models\TiendaReemplazo::olvidarCache();
        \App\Http\Controllers\ComisionController::olvidarQuienComparte();
        \App\Http\Controllers\ComisionController::olvidarAyudantes();
        \App\Http\Controllers\ComisionController::olvidarPeriodicidades();
        \App\Http\Controllers\ComisionController::olvidarEsquema();
        \App\Http\Controllers\ComisionController::olvidarRestauracionesCompartidas();
        \App\Models\Orden::olvidarEsquema();
        \App\Services\AnticiposComision::olvidarEsquema();
        \App\Models\Orden::olvidarSedes();
        \App\Services\ConsumoTelas::olvidarCache();
        \App\Services\Materiales\ConsumoMateriales::olvidarCache();
        \App\Models\Tienda::olvidarCerradas();
        \App\Support\ReglasFacturacion::olvidar();
        \App\Services\ComisionIndependientes::olvidarCache();
        \App\Support\ReglasComision::olvidarCache();
        \App\Services\GarantiaService::olvidarCache();
        \App\Http\Controllers\OrdenMensajeController::olvidarCache();
        \App\Models\OrdenMensaje::olvidarCache();
        \App\Services\CostoEmpleador::olvidarCache();
        \App\Services\Prestaciones::olvidarCache();
        \App\Services\Finanzas\ConfigFinanzas::olvidarCache();
        \App\Services\Finanzas\FuenteVentas::olvidarCache();
        \App\Services\Finanzas\FuenteNomina::olvidarCache();
        \App\Services\Finanzas\FuenteComisiones::olvidarCache();
        \App\Services\Finanzas\CostoProduccion::olvidarCache();
        \App\Services\Finanzas\Proyeccion::olvidarCache();
        \App\Services\Finanzas\Cierres::olvidarCache();
        \App\Services\Finanzas\Periodo::olvidarRecordado();
        \App\Support\Esquema::olvidar();
        \App\Services\SeccionesReserva::olvidarCache();
        \App\Support\RangoDeUsuarios::olvidar();
        \App\Support\Configuracion::olvidar();
        \App\Models\Modulo::olvidar();
        \App\Support\CalendarioNegocio::olvidar();
        \App\Support\EmpresaActual::olvidar();
        \App\Support\PlantillasDocumento::olvidarCache();
        \App\Support\TiposNotificacion::olvidarCache();
        // Si una transacción se deshizo, su foto quedó esperando para siempre.
        \App\Services\BonificacionCobradaDeMas::olvidarPendientes();
        // Lo mismo con lo que esperaba entrar a la bitácora de auditoría.
        \App\Support\RegistroAuditoria::olvidar();
        \App\Support\RegistroKardex::olvidar();
    }
}
