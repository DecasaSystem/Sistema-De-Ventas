<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

/*
 * TLS con la base (auditoría de seguridad, 2026-12-24).
 *
 * Trampa: `SSL_VERIFY_SERVER_CERT => false` a secas NO cifra. PHP solo pide TLS
 * si además va un certificado o una lista de cifrados, así que los datos iban
 * en claro entre Render y Aiven (comprobado contra un servidor de prueba).
 *
 * - Con MYSQL_ATTR_SSL_CA (la ruta del certificado de Aiven; en Render, un
 *   Secret File: /etc/secrets/aiven-ca.pem): cifra y comprueba que quien
 *   contesta es de verdad la base. Antes de ponerla:
 *   `php artisan base:probar-certificado /etc/secrets/aiven-ca.pem`. Con un
 *   certificado que no es el de la base la aplicación no conecta (a propósito:
 *   es lo que frena a quien se haga pasar por ella).
 * - Si el archivo no está, no se puede leer o no es un certificado, se conecta
 *   cifrado sin comprobar y queda [base-tls] en el log. El 2026-12-28 la
 *   variable estaba puesta y la API entera quedó sin base unos minutos.
 * - Sin ella, y con la base en otro equipo: cifra sin comprobar quién es.
 * - DB_TLS=false vuelve a lo de antes (sin cifrar) sin tocar código, aunque
 *   haya certificado: es la salida de emergencia. Con la base en el mismo
 *   equipo no se pide.
 *
 * Las opciones llevan llaves numéricas: se juntan con `+`, nunca con `...`
 * (las volvería a numerar y PDO las ignoraría).
 */
$hostBase = (string) (env('DB_URL') ? parse_url((string) env('DB_URL'), PHP_URL_HOST) : env('DB_HOST', '127.0.0.1'));
$certificado = (string) env('MYSQL_ATTR_SSL_CA');
if ($certificado !== '' && ! (is_file($certificado) && is_readable($certificado)
    && str_contains((string) file_get_contents($certificado), 'BEGIN CERTIFICATE'))) {
    error_log("[base-tls] MYSQL_ATTR_SSL_CA apunta a {$certificado} y ahí no hay un certificado que se pueda leer: se conecta cifrado pero sin comprobar que sea la base.");
    $certificado = '';
}
$tlsMysql = match (true) {
    ! extension_loaded('pdo_mysql') => [],
    env('DB_TLS') === false => [PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false],
    $certificado !== '' => [
        PDO::MYSQL_ATTR_SSL_CA                 => $certificado,
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ],
    (bool) env('DB_TLS', ! in_array($hostBase, ['127.0.0.1', 'localhost', '::1', ''], true)) => [
        PDO::MYSQL_ATTR_SSL_CIPHER             => 'DEFAULT',
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
    ],
    default => [PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false],
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            // La base ya va en la dirección de conexión (dbname=…): repetirlo con
            // `use` era un viaje más a Aiven al abrir cada petición.
            'use_db_after_connecting' => false,
            // Menos viajes a la base (2026-12-23). Con la base lejos del servidor,
            // lo que cuesta de una consulta es el viaje, no la consulta:
            //
            // - EMULATE_PREPARES: Laravel, de fábrica, manda cada consulta en DOS
            //   viajes (preparar y ejecutar). Así va en uno solo. PHP arma el SQL
            //   escapando los valores con el juego de caracteres de la conexión
            //   (utf8mb4) y desde PHP 8.1 devuelve los mismos tipos (int, float,
            //   decimales como texto). DB_EMULAR_PREPARES=false vuelve a lo de antes.
            // - MULTI_STATEMENTS=false: que un texto nunca pueda traer pegada una
            //   segunda orden SQL (con las preparadas de antes tampoco se podía).
            // - PERSISTENT: reusar la conexión entre peticiones ahorra abrirla (TLS
            //   y clave: varios viajes). Apagada: cada proceso de Apache deja una
            //   abierta y hay que mirar antes el máximo del plan de Aiven
            //   (ver docs/PLAN.md §1). Se prende con DB_PERSISTENTE=true.
            'options' => $tlsMysql + (extension_loaded('pdo_mysql') ? [
                PDO::ATTR_EMULATE_PREPARES => (bool) env('DB_EMULAR_PREPARES', true),
                PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
                PDO::ATTR_PERSISTENT => (bool) env('DB_PERSISTENTE', false),
            ] : []),
        ],

        'mariadb' => [

            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => $tlsMysql,
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
