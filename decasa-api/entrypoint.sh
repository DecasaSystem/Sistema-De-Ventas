#!/bin/bash
set -e

PORT=${PORT:-80}
sed -i "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# El certificado de la base se copia a donde lo pueda leer Apache. La
# configuración se arma aquí como root, pero quien conecta es www-data: si el
# Secret File solo lo lee root, aquí se ve bien y la API queda sin base. No es
# un secreto (es el certificado público de la autoridad). Si no está, la
# aplicación conecta cifrada sin comprobarlo (config/database.php).
if [ -n "${MYSQL_ATTR_SSL_CA:-}" ] && install -m 644 "$MYSQL_ATTR_SSL_CA" /usr/local/share/base-ca.pem; then
    export MYSQL_ATTR_SSL_CA=/usr/local/share/base-ca.pem
fi

php artisan storage:link --force 2>/dev/null || true
php artisan migrate --force || true
php artisan config:cache 2>/dev/null || true
php artisan route:cache 2>/dev/null || true
php artisan view:cache 2>/dev/null || true
php artisan event:cache 2>/dev/null || true

# Los comandos artisan corren como root y pueden crear archivos en storage con
# permisos de root. Re-chownear para que www-data (Apache) pueda escribir logs.
#
# El archivo de log se crea aquí, ya de www-data. Si no existía, el primero en
# escribir lo creaba: Reverb y los comandos de la Shell de Render corren como
# root, y un laravel.log de root deja a Apache sin poder escribir. Cada
# petición que anota algo (las lentas, cualquier error) tumbaba con un 500 a
# TODA la API (2026-12-02: /auth/me, notificaciones, comisiones… todo 500).
# Pasa solo si LOG_CHANNEL no es stderr, pero no depende de que alguien lo
# haya dejado bien en el panel.
mkdir -p /var/www/html/storage/logs
touch /var/www/html/storage/logs/laravel.log
chown -R www-data:www-data /var/www/html/storage 2>/dev/null || true

# Los tres procesos de fondo se relanzan si se caen. Antes se lanzaban una
# vez y, si alguno moría, se quedaba muerto hasta el siguiente despliegue —sin
# que nadie se enterara—:
#
#   queue:work  -> los traslados programados no se ejecutan a su hora y los
#                  correos y avisos encolados no salen nunca.
#   reverb      -> se cae el tiempo real: el chat de las órdenes, los avisos
#                  de despacho y las pantallas que se refrescan solas.
#
# El `|| true` de cada vuelta es para que `set -e` no mate el contenedor
# entero cuando uno de ellos termina con error.
relanzar() {
    local nombre="$1"; shift
    (
        while true; do
            "$@" || true
            echo "[decasa] ${nombre} se detuvo; relanzando en 2s" >&2
            sleep 2
        done
    ) &
}

# La cola y las tareas programadas corren como www-data, el mismo usuario de
# Apache. La caché vive en archivos (storage/framework/cache): si estos
# procesos corrieran como root crearían carpetas de root ahí dentro, y Apache
# ya no podría escribir en ellas —el límite de peticiones fallaría con un 500
# al azar—.
relanzar queue runuser -u www-data -- php artisan queue:work --tries=3 --timeout=60 --sleep=3
relanzar reverb php artisan reverb:start --host=0.0.0.0 --port=8080 --no-interaction

# Las tareas programadas (comisiones 6:30, respaldo 3:00, avisos…) corren en
# UN solo servidor. Mientras convivan dos —al mudar el servicio de región, ver
# MEMORY.md §4, rendimiento— el que no manda se arranca con
# PROGRAMADOR_ACTIVO=0; si no, cada tarea correría dos veces (avisos dobles,
# dos respaldos). `withoutOverlapping` no lo evita: su candado está en la caché
# de archivos de cada contenedor.
if [ "${PROGRAMADOR_ACTIVO:-1}" = "1" ]; then
    (while true; do runuser -u www-data -- php artisan schedule:run --no-interaction 2>/dev/null; sleep 60; done) &
else
    echo "[decasa] PROGRAMADOR_ACTIVO=0: las tareas programadas no corren en este servidor" >&2
fi

# Apache no abre hasta que Reverb esté escuchando.
#
# Apache le pasa /app a Reverb (ver el ProxyPass del Dockerfile), pero Reverb
# tarda un par de segundos en levantar. Quien entrara en ese hueco se topaba
# con un proxy sin nadie detrás: "WebSocket is closed before the connection is
# established" en la consola. Por eso salía a veces y no siempre — solo a
# quien abría la página justo mientras el servidor arrancaba.
#
# Se espera hasta 15s y se sigue de todas formas: si Reverb no levanta, el
# sitio tiene que funcionar igual (sin tiempo real, pero funcionando).
for _ in $(seq 1 15); do
    (echo > /dev/tcp/127.0.0.1/8080) 2>/dev/null && break
    sleep 1
done

exec apache2-foreground
