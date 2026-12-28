<?php

namespace Tests\Feature;

use App\Console\Commands\RespaldarBaseDatos;
use Tests\TestCase;

/**
 * La copia de seguridad que llega al correo.
 *
 * Brevo, por donde salen los correos, rechaza los adjuntos .gz ("Unsupported
 * file format: gz") y la copia diaria dejó de llegar (octubre 2026). Va en
 * .zip, que está en su lista de permitidos, y el .sql de adentro tiene que ser
 * exactamente el que se volcó.
 *
 * El volcado en sí (SHOW FULL TABLES, SHOW CREATE TABLE) es de MySQL y no corre
 * en SQLite: aquí se prueba el empaque, que es lo que se rompió.
 */
class RespaldoPorCorreoTest extends TestCase
{
    public function test_el_respaldo_va_en_un_zip_que_trae_el_sql_entero(): void
    {
        $sql = "-- Copia de seguridad de Decasa\nINSERT INTO `ordenes` VALUES ('ñandú', 'ü');\n"
             . str_repeat("INSERT INTO `pagos` VALUES (1, 150000.00);\n", 5000);

        $enZip = (new \ReflectionMethod(RespaldarBaseDatos::class, 'enZip'))->getClosure(new RespaldarBaseDatos());
        [$bytes, $nombre] = $enZip($sql, 'clave-de-prueba');

        $this->assertStringEndsWith('.zip', $nombre);
        $this->assertStringStartsWith("PK\x03\x04", $bytes, 'es un zip de verdad, no un .gz renombrado');
        $this->assertLessThan(strlen($sql) / 5, strlen($bytes), 'va comprimido');

        $tmp = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp));
        $this->assertSame(1, $zip->numFiles);
        $this->assertSame(substr($nombre, 0, -4) . '.sql', $zip->getNameIndex(0));
        $zip->setPassword('clave-de-prueba');
        $this->assertSame($sql, $zip->getFromIndex(0), 'el .sql de adentro es idéntico al volcado');
        $zip->close();
        @unlink($tmp);
    }

    /**
     * Con RESPALDO_CLAVE el .sql va cifrado (auditoría ERP 2026-12-21): sin la
     * clave no se lee, con la clave sale idéntico.
     */
    public function test_con_clave_el_sql_va_cifrado_y_solo_se_lee_con_ella(): void
    {
        $sql = "-- Copia de seguridad de Decasa\nINSERT INTO `clientes` VALUES ('1094000000', 'Ana');\n";

        $enZip = (new \ReflectionMethod(RespaldarBaseDatos::class, 'enZip'))->getClosure(new RespaldarBaseDatos());
        [$bytes] = $enZip($sql, 'clave-de-prueba');

        $this->assertStringNotContainsString('1094000000', $bytes, 'la cédula no se ve en el archivo');

        $tmp = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($tmp, $bytes);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp));
        $this->assertSame(\ZipArchive::EM_AES_256, $zip->statIndex(0)['encryption_method']);
        $this->assertFalse($zip->getFromIndex(0), 'sin clave no se puede leer');
        $zip->setPassword('clave-de-prueba');
        $this->assertSame($sql, $zip->getFromIndex(0), 'con la clave sale idéntico');
        $zip->close();
        @unlink($tmp);
    }

    /**
     * Sin clave no viaja la base en claro (auditoría de seguridad, 2026-12-24):
     * llega el aviso de que falló, sin adjunto.
     */
    public function test_sin_clave_no_se_manda_y_avisa(): void
    {
        config(['app.respaldo_clave' => null, 'mail.default' => 'array', 'mail.from.address' => 'empresa@x.co']);

        $this->artisan('respaldo:base')->assertFailed();

        $enviados = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $enviados);
        $correo = $enviados[0]->getOriginalMessage();
        $this->assertStringContainsString('FALLÓ', $correo->getSubject());
        $this->assertStringContainsString('RESPALDO_CLAVE', $correo->getTextBody());
        $this->assertCount(0, $correo->getAttachments());
    }

    /**
     * El remitente del dominio propio puede no tener buzón (2026-12-28): el
     * respaldo y las respuestas van al que alguien lee.
     */
    public function test_el_respaldo_y_las_respuestas_no_van_al_remitente(): void
    {
        $antes = $_SERVER;
        $con   = function (array $v) use ($antes) {
            $_SERVER = $v + array_diff_key($antes, array_flip(['MAIL_FROM_ADDRESS', 'MAIL_REPLY_TO', 'RESPALDO_CORREO']));

            return require config_path('mail.php');
        };
        try {
            $de = ['MAIL_FROM_ADDRESS' => 'ventas@dominio.co'];
            // Sin nada puesto, como siempre: al mismo remitente y sin "responder a".
            $this->assertSame(['ventas@dominio.co', null], [($c = $con($de))['respaldo_a'], $c['reply_to']['address']]);
            $nuevo = $con($de + ['MAIL_REPLY_TO' => 'buzon@x.co']);
            $this->assertSame(['buzon@x.co', 'buzon@x.co'], [$nuevo['respaldo_a'], $nuevo['reply_to']['address']]);
            $this->assertSame('jefe@x.co', $con($de + ['MAIL_REPLY_TO' => 'buzon@x.co', 'RESPALDO_CORREO' => 'jefe@x.co'])['respaldo_a']);
        } finally {
            $_SERVER = $antes;
        }

        config(['app.respaldo_clave' => null, 'mail.default' => 'array', 'mail.from' => $nuevo['from'],
                'mail.reply_to' => $nuevo['reply_to'], 'mail.respaldo_a' => $nuevo['respaldo_a']]);
        $this->artisan('respaldo:base')->assertFailed();
        $correo = app('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $this->assertSame(['ventas@dominio.co', 'buzon@x.co', 'buzon@x.co'],
            [$correo->getFrom()[0]->getAddress(), $correo->getTo()[0]->getAddress(), $correo->getReplyTo()[0]->getAddress()]);
    }
}
