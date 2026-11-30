<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Models\Comercio;
use Carbon\CarbonImmutable;
use Druidfi\Mysqldump\Mysqldump;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Volcado y restauración de bases en PHP puro (sin el binario mysqldump ni
 * exec(): el hosting compartido puede no tenerlos — ver CLAUDE.md, "Backups").
 *
 * Nada de esto inicializa tenancy ni toca la conexión default de Laravel: la
 * config de cada base se resuelve y se usa en un PDO propio, así que correrlo
 * en medio de un loop de comercios no deja estado global cambiado.
 *
 * Estructura en el disco (config('backups.disk')):
 *   central/{Y-m-d_His}.sql.gz
 *   comercios/{comercio_id}/{Y-m-d_His}.sql.gz
 */
class RespaldoDeBases
{
    public const CARPETA_CENTRAL = 'central';

    public const CARPETA_COMERCIOS = 'comercios';

    public const FORMATO_FECHA = 'Y-m-d_His';

    /** Con esto termina un volcado completo (lo escribe Mysqldump al final). */
    private const MARCA_FINAL = '-- Dump completed';

    /**
     * Respalda la base central. Devuelve la ruta dentro del disco.
     */
    public function respaldarCentral(): string
    {
        $conexion = config('database.connections.'.config('tenancy.database.central_connection'));

        return $this->respaldar($conexion, self::CARPETA_CENTRAL);
    }

    /**
     * Respalda la base de un comercio. La config sale de stancl SIN
     * inicializar tenancy (DatabaseConfig::connection() solo arma el array).
     */
    public function respaldarComercio(Comercio $comercio): string
    {
        return $this->respaldar(
            $comercio->database()->connection(),
            self::CARPETA_COMERCIOS.'/'.$comercio->getTenantKey()
        );
    }

    /**
     * Borra los backups más viejos que `retencion_dias` en cada carpeta,
     * pero NUNCA el más reciente de una carpeta, aunque esté vencido (si los
     * backups fallan hace semanas, el último bueno es todo lo que hay).
     * La fecha sale del NOMBRE del archivo, no del mtime (copiar/mover el
     * archivo entre discos cambia el mtime). Devuelve cuántos borró.
     */
    public function podar(): int
    {
        $disco = $this->disco();
        $limite = CarbonImmutable::now()->subDays((int) config('backups.retencion_dias'));

        $carpetas = array_merge(
            [self::CARPETA_CENTRAL],
            $disco->directories(self::CARPETA_COMERCIOS),
        );

        $borrados = 0;

        foreach ($carpetas as $carpeta) {
            $conFecha = [];

            foreach ($disco->files($carpeta) as $archivo) {
                $fecha = $this->fechaDelArchivo($archivo);

                // Cualquier archivo ajeno a este formato no se toca.
                if ($fecha !== null) {
                    $conFecha[$archivo] = $fecha;
                }
            }

            uasort($conFecha, fn ($a, $b) => $b <=> $a);

            // El primero es el más reciente: se salva siempre.
            foreach (array_slice($conFecha, 1, null, true) as $archivo => $fecha) {
                if ($fecha->lt($limite)) {
                    $disco->delete($archivo);
                    $borrados++;
                }
            }
        }

        return $borrados;
    }

    /**
     * Restaura un backup del disco en una base EXISTENTE y VACÍA (la app no
     * puede crear bases, ver CLAUDE.md "Sin CREATE DATABASE en la app").
     * Nunca pisa datos: si la base ya tiene tablas, se niega.
     *
     * @throws RuntimeException con un mensaje apto para mostrar tal cual.
     */
    public function restaurar(string $archivo, string $base): void
    {
        if (! preg_match('/^[A-Za-z0-9_$]+$/', $base)) {
            throw new RuntimeException("Nombre de base inválido: {$base}");
        }

        $disco = $this->disco();

        if (! $disco->exists($archivo)) {
            throw new RuntimeException("El archivo {$archivo} no existe en el disco de backups.");
        }

        $conexion = config('database.connections.'.config('tenancy.database.central_connection'));

        $servidor = $this->pdo($conexion, null);

        $existe = $servidor->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $existe->execute([$base]);

        if ((int) $existe->fetchColumn() === 0) {
            throw new RuntimeException("La base {$base} no existe: hay que crearla a mano en el panel del hosting antes de restaurar.");
        }

        $tablas = $servidor->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
        $tablas->execute([$base]);

        if ((int) $tablas->fetchColumn() > 0) {
            throw new RuntimeException("La base {$base} ya tiene tablas: se restaura solo sobre una base vacía (nunca se pisan datos).");
        }

        $temporal = $this->archivoTemporal();

        try {
            $this->bajarATemporal($archivo, $temporal);

            $this->ejecutarVolcado($this->pdo($conexion, $base), $temporal);
        } finally {
            @unlink($temporal);
        }
    }

    // ---------------------------------------------------------------------

    private function respaldar(array $conexion, string $carpeta): string
    {
        $temporal = $this->archivoTemporal();

        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s',
                $conexion['host'],
                $conexion['port'] ?? 3306,
                $conexion['database'],
            );

            (new Mysqldump($dsn, $conexion['username'], $conexion['password'], [
                'compress' => 'Gzip',
                // Foto consistente de las tablas InnoDB sin bloquearlas.
                'single-transaction' => true,
                // LOCK TABLES puede no estar permitido en hosting compartido
                // (y no hace falta con single-transaction), ni al volcar ni
                // al restaurar.
                'lock-tables' => false,
                'add-locks' => false,
                // Las bases de PyFsa no tienen triggers/rutinas/eventos;
                // los DEFINER de un volcado de esos objetos se rompen al
                // restaurar con otro usuario.
                'skip-triggers' => true,
                'routines' => false,
                'events' => false,
            ]))->start($temporal);

            $this->verificar($temporal);

            $ruta = $carpeta.'/'.CarbonImmutable::now()->format(self::FORMATO_FECHA).'.sql.gz';

            $flujo = fopen($temporal, 'rb');

            try {
                // Chequeo explícito: el disco puede tener 'throw' => false y
                // un fallo de escritura pasaría como éxito.
                if (! $this->disco()->writeStream($ruta, $flujo)) {
                    throw new RuntimeException("No se pudo escribir el backup en el disco ({$ruta}).");
                }
            } finally {
                if (is_resource($flujo)) {
                    fclose($flujo);
                }
            }

            return $ruta;
        } finally {
            @unlink($temporal);
        }
    }

    /**
     * Sanity-check antes de subir: no vacío y con el cierre del volcado (un
     * corte a mitad de camino deja un gzip truncado sin esa marca).
     */
    private function verificar(string $temporal): void
    {
        if (! is_file($temporal) || filesize($temporal) === 0) {
            throw new RuntimeException('El volcado quedó vacío.');
        }

        $gz = gzopen($temporal, 'rb');

        if ($gz === false) {
            throw new RuntimeException('El volcado no es un gzip válido.');
        }

        $cola = '';

        try {
            while (! gzeof($gz)) {
                $trozo = gzread($gz, 65536);

                if ($trozo === false) {
                    throw new RuntimeException('El volcado está corrupto (gzip truncado).');
                }

                // Solo hace falta el final: se descarta lo anterior.
                $cola = substr($cola.$trozo, -512);
            }
        } finally {
            gzclose($gz);
        }

        if (! str_contains($cola, self::MARCA_FINAL)) {
            throw new RuntimeException('El volcado está incompleto (falta el cierre).');
        }
    }

    /**
     * Ejecuta el .sql.gz sentencia por sentencia. Mysqldump escribe cada
     * INSERT en UNA línea (los saltos de línea dentro de valores salen
     * escapados) y cada CREATE TABLE en varias, todas terminando en ';' — se
     * acumula hasta una línea que termina en ';' con comillas balanceadas.
     */
    private function ejecutarVolcado(PDO $pdo, string $temporal): void
    {
        $gz = gzopen($temporal, 'rb');

        if ($gz === false) {
            throw new RuntimeException('El archivo no es un gzip válido.');
        }

        $sentencia = '';

        try {
            while (($linea = gzgets($gz)) !== false) {
                if ($sentencia === '' && (str_starts_with($linea, '--') || trim($linea) === '')) {
                    // "--" es comentario; "/*!40101 ... */;" NO lo es (son los
                    // SET de sesión que Mysqldump escribe y MySQL sí ejecuta).
                    continue;
                }

                $sentencia .= $linea;

                if (str_ends_with(rtrim($linea), ';') && $this->comillasBalanceadas($sentencia)) {
                    $pdo->exec($sentencia);
                    $sentencia = '';
                }
            }
        } finally {
            gzclose($gz);
        }

        if (trim($sentencia) !== '') {
            throw new RuntimeException('El archivo termina con una sentencia incompleta.');
        }
    }

    private function comillasBalanceadas(string $sql): bool
    {
        // Se descartan los pares "\x" (incluido "\'" y "\\") y se cuentan las
        // comillas simples que quedan; un '' doble no altera la paridad.
        $sinEscapes = preg_replace('/\\\\./s', '', $sql);

        return substr_count($sinEscapes, "'") % 2 === 0;
    }

    private function bajarATemporal(string $archivo, string $temporal): void
    {
        $origen = $this->disco()->readStream($archivo);

        if (! is_resource($origen)) {
            throw new RuntimeException("No se pudo leer {$archivo} del disco de backups.");
        }

        $destino = fopen($temporal, 'wb');

        try {
            stream_copy_to_stream($origen, $destino);
        } finally {
            fclose($origen);
            fclose($destino);
        }
    }

    private function pdo(array $conexion, ?string $base): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%s', $conexion['host'], $conexion['port'] ?? 3306);

        if ($base !== null) {
            $dsn .= ';dbname='.$base;
        }

        return new PDO($dsn, $conexion['username'], $conexion['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
        ]);
    }

    private function fechaDelArchivo(string $ruta): ?CarbonImmutable
    {
        if (! preg_match('/(\d{4}-\d{2}-\d{2}_\d{6})\.sql\.gz$/', $ruta, $m)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat(self::FORMATO_FECHA, $m[1]) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function archivoTemporal(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'pyfsa_backup_');

        if ($ruta === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal.');
        }

        return $ruta;
    }

    private function disco(): Filesystem
    {
        return Storage::disk(config('backups.disk'));
    }
}
