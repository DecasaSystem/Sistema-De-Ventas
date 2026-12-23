<?php

namespace App\Support\Db;

use Illuminate\Database\SQLiteConnection;

/** La de las pruebas y el arnés de rendimiento. Ver RecuerdaLecturas. */
class ConexionSqlite extends SQLiteConnection
{
    use RecuerdaLecturas;
}
