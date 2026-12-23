<?php

namespace App\Support\Db;

use Illuminate\Database\MySqlConnection;

/** Ver RecuerdaLecturas. Se registra en AppServiceProvider::register. */
class ConexionMysql extends MySqlConnection
{
    use RecuerdaLecturas;
}
