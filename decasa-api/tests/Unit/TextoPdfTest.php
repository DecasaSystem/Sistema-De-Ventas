<?php

namespace Tests\Unit;

use App\Support\TextoPdf;
use PHPUnit\Framework\TestCase;

/**
 * Helvetica (la letra de la orden, la cotización y los demás PDF) pinta "?"
 * en lo que no trae: el menos de los descuentos, la flecha del cambio de tela,
 * ✓, ≈ y los emojis. Visto el 2026-12-03 en el PDF y la imagen de la orden.
 */
class TextoPdfTest extends TestCase
{
    public function test_cambia_lo_que_helvetica_no_tiene(): void
    {
        $this->assertSame('Desc. - $ 20.000', TextoPdf::limpiar('Desc. − $ 20.000'));
        $this->assertSame('Azul > Rojo', TextoPdf::limpiar('Azul → Rojo'));
        $this->assertSame('Patas ~ 10 cm Sí', TextoPdf::limpiar('Patas ≈ 10 cm ✓'));
        $this->assertSame('Cojín ', TextoPdf::limpiar('Cojín 😀'));
    }

    public function test_deja_lo_que_si_se_ve(): void
    {
        $texto = 'Sofá ñ — “ok” • × · ½ € …';
        $this->assertSame('Sofá ñ — “ok” • × · 1/2 € …', TextoPdf::limpiar($texto));
    }
}
