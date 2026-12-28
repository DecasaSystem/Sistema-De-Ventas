<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;

/**
 * Prueba el certificado de la base ANTES de prenderlo con MYSQL_ATTR_SSL_CA.
 *
 * Con un certificado equivocado la aplicación entera deja de conectar, así que
 * se comprueba aparte: abre una conexión nueva, comprobando quién contesta, y
 * no toca la que está usando el programa. No escribe nada en la base.
 */
class ProbarCertificadoBase extends Command
{
    protected $signature = 'base:probar-certificado {ruta? : El archivo .pem, ej. /etc/secrets/aiven-ca.pem. Sin ruta, dice si la conexión de hoy va cifrada}';

    protected $description = 'Dice si la conexión con la base va cifrada, o prueba un certificado sin cambiar nada';

    public function handle(): int
    {
        $ruta = (string) $this->argument('ruta');
        if ($ruta === '') {
            $cifrado = \DB::selectOne("SHOW STATUS LIKE 'Ssl_cipher'")->Value ?? '';
            $cifrado === ''
                ? $this->error('La conexión con la base va SIN cifrar.')
                : $this->info("La conexión con la base va cifrada ({$cifrado}).");

            return $cifrado === '' ? self::FAILURE : self::SUCCESS;
        }
        if (! is_readable($ruta) || ! str_contains((string) file_get_contents($ruta), 'BEGIN CERTIFICATE')) {
            $this->error("No hay un certificado legible en {$ruta}.");

            return self::FAILURE;
        }

        $c = config('database.connections.mysql');
        // DB_URL manda sobre lo demás, igual que en la aplicación.
        $c = (new \Illuminate\Support\ConfigurationUrlParser())->parseConfiguration($c);

        try {
            $pdo = new PDO(
                "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']}",
                $c['username'],
                $c['password'],
                [
                    PDO::MYSQL_ATTR_SSL_CA                 => $ruta,
                    PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                    PDO::ATTR_ERRMODE                      => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT                      => 15,
                ]
            );
            $cifrado = $pdo->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1] ?? '';
        } catch (\Throwable $e) {
            $this->error('No conectó con ese certificado: ' . $e->getMessage());
            $this->line('No cambies nada: el programa sigue conectando como antes.');

            return self::FAILURE;
        }

        if ($cifrado === '') {
            $this->error('Conectó, pero sin cifrar: revisa la base antes de seguir.');

            return self::FAILURE;
        }

        $this->info("Bien: la base se comprobó con ese certificado ({$cifrado}).");
        $this->line("Ya puedes poner MYSQL_ATTR_SSL_CA={$ruta} en Render.");

        return self::SUCCESS;
    }
}
