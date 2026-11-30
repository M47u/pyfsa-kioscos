<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Comercio;
use App\Models\MovimientoStock;
use App\Models\Producto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ProvisionaTenantConBaseReal;
use Tests\TestCase;

/**
 * Backups automáticos (ver CLAUDE.md, "Backups"). Usa bases MySQL reales
 * (volcado y restauración de verdad, nada mockeado) y un disco fake.
 * No hereda de TenantTestCase: no hay un comercio "activo", los comandos
 * trabajan sobre todos sin inicializar tenancy.
 */
class BackupTest extends TestCase
{
    use ProvisionaTenantConBaseReal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('backups');
        config(['backups.disk' => 'backups', 'backups.retencion_dias' => 14]);
    }

    protected function tearDown(): void
    {
        Comercio::all()->each->delete();
        $this->borrarComerciosConBaseReal();

        parent::tearDown();
    }

    public function test_ida_y_vuelta_respalda_un_comercio_y_lo_restaura_en_una_base_vacia(): void
    {
        $comercio = $this->crearComercioConBaseReal();

        $comercio->run(function () {
            $producto = Producto::create([
                'nombre' => 'Alfajor Ñandú; "especial" \\ \'doble\'',
                'precio_costo' => 100,
                'precio_venta' => 150,
                'stock_minimo' => 0,
            ]);

            MovimientoStock::create([
                'producto_id' => $producto->id,
                'tipo' => MovimientoStock::TIPO_REPOSICION,
                'cantidad' => 7,
                'user_id' => 1,
            ]);
        });

        $this->artisan('backups:ejecutar', ['--comercio' => $comercio->id])->assertSuccessful();

        $archivos = Storage::disk('backups')->files('comercios/'.$comercio->id);
        $this->assertCount(1, $archivos);
        $this->assertStringEndsWith('.sql.gz', $archivos[0]);

        $baseNueva = $this->crearBaseDeDatosSuelta();

        $this->artisan('backups:restaurar', ['archivo' => $archivos[0], '--base' => $baseNueva, '--no-interaction' => true])
            ->assertSuccessful();

        $conexion = $this->conexionABase($baseNueva);

        $producto = DB::connection($conexion)->table('productos')->first();
        $this->assertNotNull($producto);
        $this->assertSame('Alfajor Ñandú; "especial" \\ \'doble\'', $producto->nombre);
        $this->assertSame(7, (int) DB::connection($conexion)->table('movimientos_stock')->sum('cantidad'));
    }

    public function test_respalda_tambien_la_base_central(): void
    {
        $this->artisan('backups:ejecutar')->assertSuccessful();

        $this->assertCount(1, Storage::disk('backups')->files('central'));
    }

    public function test_un_comercio_con_la_base_inexistente_no_frena_a_los_demas_y_falla_el_comando(): void
    {
        $bueno = $this->crearComercioConBaseReal();
        $roto = $this->crearComercioConBaseReal();

        // Simula un comercio huérfano: la fila central sigue, la base ya no.
        DB::connection(config('tenancy.database.central_connection'))
            ->statement('DROP DATABASE `'.$roto->database()->getName().'`');

        config(['backups.incluir_central' => false]);

        $this->artisan('backups:ejecutar')->assertFailed();

        $this->assertCount(1, Storage::disk('backups')->files('comercios/'.$bueno->id));
        $this->assertSame([], Storage::disk('backups')->files('comercios/'.$roto->id));
    }

    public function test_poda_borra_los_viejos_pero_conserva_el_mas_reciente_de_cada_carpeta(): void
    {
        $disco = Storage::disk('backups');
        $hoy = CarbonImmutable::now()->format('Y-m-d_His');
        $hace5 = CarbonImmutable::now()->subDays(5)->format('Y-m-d_His');
        $hace20 = CarbonImmutable::now()->subDays(20)->format('Y-m-d_His');
        $hace30 = CarbonImmutable::now()->subDays(30)->format('Y-m-d_His');
        $hace60 = CarbonImmutable::now()->subDays(60)->format('Y-m-d_His');
        $hace90 = CarbonImmutable::now()->subDays(90)->format('Y-m-d_His');

        // Carpeta con uno reciente: los vencidos se van.
        foreach ([$hoy, $hace5, $hace20, $hace30] as $f) {
            $disco->put("central/{$f}.sql.gz", 'x');
        }

        // Carpeta donde TODO está vencido: el más nuevo se conserva igual.
        foreach ([$hace30, $hace60, $hace90] as $f) {
            $disco->put("comercios/abc/{$f}.sql.gz", 'x');
        }

        // Un archivo ajeno al formato no se toca.
        $disco->put('central/LEEME.txt', 'x');

        $borrados = app(\App\Services\Backups\RespaldoDeBases::class)->podar();

        $this->assertSame(4, $borrados);
        $this->assertEqualsCanonicalizing(
            ["central/{$hoy}.sql.gz", "central/{$hace5}.sql.gz", 'central/LEEME.txt'],
            $disco->files('central'),
        );
        $this->assertSame(["comercios/abc/{$hace30}.sql.gz"], $disco->files('comercios/abc'));
    }

    public function test_restaurar_se_niega_en_una_base_con_tablas(): void
    {
        $comercio = $this->crearComercioConBaseReal();
        $this->artisan('backups:ejecutar', ['--comercio' => $comercio->id])->assertSuccessful();
        $archivo = Storage::disk('backups')->files('comercios/'.$comercio->id)[0];

        // La base del propio comercio ya tiene tablas (migraciones de tenant).
        $this->artisan('backups:restaurar', [
            'archivo' => $archivo,
            '--base' => $comercio->database()->getName(),
            '--no-interaction' => true,
        ])->assertFailed();

        $this->assertSame(0, DB::connection($this->conexionABase($comercio->database()->getName()))
            ->table('productos')->count());
    }

    public function test_restaurar_se_niega_en_una_base_inexistente_y_con_archivo_inexistente(): void
    {
        $comercio = $this->crearComercioConBaseReal();
        $this->artisan('backups:ejecutar', ['--comercio' => $comercio->id])->assertSuccessful();
        $archivo = Storage::disk('backups')->files('comercios/'.$comercio->id)[0];

        $this->artisan('backups:restaurar', [
            'archivo' => $archivo,
            '--base' => 'base_que_no_existe_'.uniqid(),
            '--no-interaction' => true,
        ])->assertFailed();

        $vacia = $this->crearBaseDeDatosSuelta();

        $this->artisan('backups:restaurar', [
            'archivo' => 'comercios/nada/2020-01-01_000000.sql.gz',
            '--base' => $vacia,
            '--no-interaction' => true,
        ])->assertFailed();

        // Sin --base tampoco hace nada.
        $this->artisan('backups:restaurar', ['archivo' => $archivo, '--no-interaction' => true])->assertFailed();
    }

    /**
     * Registra al vuelo una conexión de Laravel contra una base puntual
     * (la config del trait ProvisionaTenantConBaseReal no trae helper para esto).
     */
    private function conexionABase(string $base): string
    {
        $central = config('database.connections.'.config('tenancy.database.central_connection'));
        $nombre = 'backup_test_'.$base;

        config(["database.connections.{$nombre}" => array_merge($central, ['database' => $base])]);
        DB::purge($nombre);

        return $nombre;
    }
}
