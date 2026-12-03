<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\VideosCloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Videos cortos en bocetos y garantías (usuario, 2026-12-02): el celular los
 * sube directo a Cloudinary con un permiso firmado; la firma lleva el tramo
 * escogido y lo que Cloudinary le hace al guardarlo (máx. 30 s, 720p).
 */
class SubirVideoCortoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id(); $t->string('nombre'); $t->string('email')->nullable(); $t->string('password')->nullable();
            $t->string('rol')->nullable(); $t->boolean('activo')->default(true); $t->timestamp('created_at')->nullable();
        });

        config([
            'services.cloudinary.cloud_name' => 'decasa',
            'services.cloudinary.api_key'    => 'clave',
            'services.cloudinary.api_secret' => 'secreto',
        ]);
    }

    private function pedir(array $datos)
    {
        $u = Usuario::create(['nombre' => 'Paola', 'email' => 'p@d.com', 'password' => 'x', 'rol' => 'vendedor', 'created_at' => now()]);

        return $this->actingAs($u)->postJson('/api/upload/firma-video', $datos);
    }

    public function test_da_la_firma_con_el_tramo_y_la_reduccion(): void
    {
        $r = $this->pedir(['folder' => 'bocetos', 'inicio' => 4.5, 'fin' => 29.5])->assertOk();

        $r->assertJsonPath('url_subida', 'https://api.cloudinary.com/v1_1/decasa/video/upload');
        $campos = $r->json('campos');
        $this->assertSame('decasa/bocetos', $campos['folder']);
        $this->assertSame('mp4', $campos['format']);
        $this->assertSame('so_4.5,eo_29.5,w_1280,h_1280,c_limit,q_auto:eco,vc_h264,ac_aac', $campos['transformation']);

        // La firma es la de Cloudinary: parámetros en orden alfabético + el secreto.
        $esperada = sha1("folder=decasa/bocetos&format=mp4&timestamp={$campos['timestamp']}&transformation={$campos['transformation']}secreto");
        $this->assertSame($esperada, $campos['signature']);
        $this->assertSame('clave', $campos['api_key']);
    }

    public function test_no_deja_mas_de_30_segundos(): void
    {
        $this->pedir(['folder' => 'garantias', 'inicio' => 0, 'fin' => 45])->assertStatus(422);
        $this->pedir(['folder' => 'garantias', 'inicio' => 10, 'fin' => 40])->assertOk();
    }

    public function test_solo_en_las_carpetas_que_aceptan_video(): void
    {
        $this->pedir(['folder' => 'productos', 'inicio' => 0, 'fin' => 10])->assertStatus(422);
        $this->pedir(['folder' => 'firmas', 'inicio' => 0, 'fin' => 10])->assertStatus(422);

        // 2026-12-03: también entregas y comprobantes (el del anticipo va a "facturas").
        foreach (['entregas', 'comprobantes', 'facturas'] as $carpeta) {
            $this->pedir(['folder' => $carpeta, 'inicio' => 0, 'fin' => 10])->assertOk();
        }
    }

    public function test_el_pdf_y_la_ia_reciben_un_cuadro_del_video(): void
    {
        $video = 'https://res.cloudinary.com/decasa/video/upload/v1700000000/decasa/bocetos/abc123.mp4';

        $this->assertTrue(VideosCloudinary::esVideo($video));
        $this->assertSame(
            'https://res.cloudinary.com/decasa/video/upload/so_0,w_1200,c_limit,q_auto/v1700000000/decasa/bocetos/abc123.jpg',
            VideosCloudinary::comoFoto($video),
        );

        $foto = 'https://res.cloudinary.com/decasa/image/upload/v1/decasa/bocetos/x.jpg';
        $this->assertFalse(VideosCloudinary::esVideo($foto));
        $this->assertSame($foto, VideosCloudinary::comoFoto($foto));
    }
}
