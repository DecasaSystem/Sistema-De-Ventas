<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\ConvierteImagenesPdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-10, tercer grupo:
 *
 * - H6: las fotos de los PDF solo se van a buscar a Cloudinary o S3, por
 *   https, sin seguir redirecciones. Antes un link como
 *   `res.cloudinary.com.atacante.tld` pasaba el filtro y el servidor iba a
 *   buscarlo a donde dijera, incluida su red interna.
 * - H19: diez claves malas seguidas frenan ese correo 15 minutos, aunque
 *   cada intento venga de una IP distinta.
 */
class TercerGrupoSeguridadTest extends TestCase
{
    /** Un objeto cualquiera con el trait, para probarlo sin controlador. */
    private function conversor(): object
    {
        return new class {
            use ConvierteImagenesPdf;

            public function convertir(?string $url): ?string { return $this->urlToBase64($url); }
            public function esDeFotos(string $host): bool    { return $this->esHostDeFotos($host); }
        };
    }

    public function test_las_fotos_del_pdf_solo_salen_de_cloudinary_o_s3(): void
    {
        $c = $this->conversor();

        $this->assertTrue($c->esDeFotos('res.cloudinary.com'));
        $this->assertTrue($c->esDeFotos('mi-bucket.s3.amazonaws.com'));
        $this->assertTrue($c->esDeFotos('RES.CLOUDINARY.COM.'));

        $this->assertFalse($c->esDeFotos('res.cloudinary.com.atacante.tld'));
        $this->assertFalse($c->esDeFotos('s3.10.0.0.5.nip.io'));
        $this->assertFalse($c->esDeFotos('cloudinary.com.evil.co'));
        $this->assertFalse($c->esDeFotos('notcloudinary.com'));
        $this->assertFalse($c->esDeFotos('169.254.169.254'));
    }

    public function test_los_links_raros_ni_se_intentan_descargar(): void
    {
        $c = $this->conversor();

        // Todos se rechazan antes de salir a la red.
        foreach ([
            'https://res.cloudinary.com.atacante.tld/x.png',
            'http://s3.10.0.0.5.nip.io/x.png',
            'file:///etc/passwd',
            'ftp://res.cloudinary.com/x.png',
            'php://filter/resource=/etc/passwd',
            'https://127.0.0.1/x.png',
            '',
            null,
        ] as $url) {
            $this->assertNull($c->convertir($url), (string) $url);
        }
    }

    public function test_diez_claves_malas_frenan_ese_correo_aunque_cambie_la_ip(): void
    {
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true);
            $t->boolean('no_usa_programa')->default(false); $t->timestamps();
        });
        Usuario::create([
            'nombre' => 'Marta', 'email' => 'marta@decasa.com',
            'password' => Hash::make('la-buena'), 'rol' => 'vendedor',
        ]);

        // Cada intento desde otra IP: el freno de la ruta (por IP) no salta.
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"])
                ->postJson('/api/auth/login', ['email' => 'marta@decasa.com', 'password' => "mala-$i"])
                ->assertStatus(422);
        }

        // Ni con la clave buena, ni escribiendo el correo en mayúsculas.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->postJson('/api/auth/login', ['email' => 'MARTA@decasa.com', 'password' => 'la-buena'])
            ->assertStatus(429);

        // A otro correo no le pasa nada.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.2'])
            ->postJson('/api/auth/login', ['email' => 'otra@decasa.com', 'password' => 'x'])
            ->assertStatus(422);
    }
}
