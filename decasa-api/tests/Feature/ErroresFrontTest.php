<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Los errores de la app (PWA del celular) llegan al log con la etiqueta
 * "[front]" (2026-11-30). Sin sesión también: lo que falla al caerse la
 * sesión es justo lo que hay que ver.
 */
class ErroresFrontTest extends TestCase
{
    public function test_cada_error_queda_en_el_log_sin_la_query_de_la_ruta(): void
    {
        Log::spy();

        $this->postJson('/api/errores-front', ['errores' => [
            ['tipo' => 'peticion', 'mensaje' => 'Network Error', 'ruta' => '/ordenes/12?cliente=Juan', 'peticion' => 'PATCH /ordenes/12/fechas-entrega', 'codigo' => 'ERR_NETWORK', 'instalada' => true, 'veces' => 3],
            ['tipo' => 'js', 'mensaje' => "Cannot read\nproperties of null", 'pila' => str_repeat('x', 5000)],
            'basura',
        ]])->assertOk();

        Log::shouldHaveReceived('warning')->twice();
        Log::shouldHaveReceived('warning')->withArgs(function ($msg, $ctx) {
            return $msg === '[front] peticion: Network Error'
                && $ctx['ruta'] === '/ordenes/12'
                && $ctx['instalada'] === true
                && $ctx['veces'] === 3
                && $ctx['usuario_id'] === null;
        })->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) =>
            $msg === '[front] js: Cannot read properties of null' && mb_strlen($ctx['pila']) <= 1501
        )->once();
    }

    public function test_sin_lista_de_errores_responde_422(): void
    {
        $this->postJson('/api/errores-front', ['errores' => 'x'])->assertStatus(422);
    }
}
