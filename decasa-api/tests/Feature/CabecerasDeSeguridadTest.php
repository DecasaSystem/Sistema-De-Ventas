<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Cabeceras del navegador (auditoría de seguridad, S15). */
class CabecerasDeSeguridadTest extends TestCase
{
    private function politica(): string
    {
        $v = json_decode(file_get_contents(base_path('../decasa-app/vercel.json')), true);
        $todas = collect($v['headers'])->flatMap(fn ($h) => $h['headers'])->pluck('value', 'key');

        return $todas['Content-Security-Policy'] ?? $todas['Content-Security-Policy-Report-Only'] ?? '';
    }

    public function test_la_api_pide_https_siempre_detras_de_render(): void
    {
        // Render le habla por http y dice en la cabecera cómo llegó la persona.
        $this->get('/up', ['X-Forwarded-Proto' => 'https'])->assertHeader('Strict-Transport-Security');
        $this->get('/up')->assertHeaderMissing('Strict-Transport-Security');
    }

    /** Lo que hace que la política sirva: si alguien la afloja, que se note. */
    public function test_la_politica_de_la_app_no_deja_correr_lo_ajeno(): void
    {
        $reglas = [];
        foreach (explode(';', $this->politica()) as $r) {
            [$nombre, $valor] = array_pad(explode(' ', trim($r), 2), 2, '');
            $reglas[$nombre] = $valor;
        }

        foreach (["'unsafe-inline'", "'unsafe-eval'", 'data:', 'blob:', '*', 'https: '] as $flojo) {
            $this->assertStringNotContainsString($flojo, $reglas['script-src'] . ' ');
        }
        $this->assertSame("'self'", $reglas['default-src']);
        $this->assertSame("'none'", $reglas['object-src']);
        $this->assertSame("'self'", $reglas['base-uri']);
        $this->assertSame("'self'", $reglas['form-action']);
        $this->assertDoesNotMatchRegularExpression('#(^| )(\*|https:|wss:)( |$)#', $reglas['connect-src'] . ' ' . $reglas['img-src']);
    }
}
