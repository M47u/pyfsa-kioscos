<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\User;

/**
 * Ajuste manual de stock (rotura, vencimiento, robo, conteo): se carga el
 * stock REAL CONTADO y el sistema crea UN movimiento con la diferencia.
 * Ver ProductoController::ajustarStock().
 */
class AjusteStockTest extends TenantTestCase
{
    private function crearProducto(int $stock, bool $controlaStock = true): Producto
    {
        $producto = Producto::create([
            'nombre' => 'Yerba 1kg',
            'codigo_barras' => null,
            'precio_costo' => 1000,
            'precio_venta' => 1500,
            'stock_minimo' => 3,
            'controla_stock' => $controlaStock,
        ]);

        if ($stock !== 0) {
            $producto->movimientos()->create([
                'tipo' => MovimientoStock::TIPO_REPOSICION,
                'cantidad' => $stock,
                'user_id' => $this->user->id,
            ]);
        }

        return $producto;
    }

    public function test_ajuste_hacia_abajo_deja_el_stock_igual_al_contado(): void
    {
        $producto = $this->crearProducto(10);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 7, 'motivo' => 'rotura'])
            ->assertRedirect(route('productos.index'))
            ->assertSessionHas('status');

        $this->assertSame(7, $producto->fresh()->stockActual());
        $this->assertDatabaseHas('movimientos_stock', [
            'producto_id' => $producto->id,
            'tipo' => MovimientoStock::TIPO_AJUSTE,
            'cantidad' => -3,
            'motivo' => 'rotura',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_ajuste_hacia_arriba_deja_el_stock_igual_al_contado(): void
    {
        $producto = $this->crearProducto(2);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 9])
            ->assertRedirect(route('productos.index'));

        $this->assertSame(9, $producto->fresh()->stockActual());
        $this->assertDatabaseHas('movimientos_stock', [
            'producto_id' => $producto->id,
            'tipo' => MovimientoStock::TIPO_AJUSTE,
            'cantidad' => 7,
            'motivo' => null,
        ]);
    }

    public function test_diferencia_cero_no_crea_movimiento_y_avisa(): void
    {
        $producto = $this->crearProducto(5);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 5])
            ->assertRedirect(route('productos.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('movimientos_stock', ['tipo' => MovimientoStock::TIPO_AJUSTE]);
        $this->assertSame(5, $producto->fresh()->stockActual());
    }

    public function test_ajuste_a_cero_es_valido(): void
    {
        $producto = $this->crearProducto(4);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 0, 'motivo' => 'vencimiento']);

        $this->assertSame(0, $producto->fresh()->stockActual());
    }

    public function test_empleado_recibe_403(): void
    {
        $producto = $this->crearProducto(5);
        $empleado = User::factory()->create([
            'comercio_id' => $this->comercio->id,
            'rol' => User::ROL_EMPLEADO,
        ]);

        $this->actingAs($empleado)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 1])
            ->assertForbidden();

        $this->assertSame(5, $producto->fresh()->stockActual());
    }

    public function test_producto_sin_control_de_stock_se_rechaza(): void
    {
        $producto = $this->crearProducto(0, controlaStock: false);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 5])
            ->assertSessionHasErrors('stock_contado');

        $this->assertDatabaseCount('movimientos_stock', 0);
    }

    public function test_valida_negativo_no_entero_y_motivo_invalido(): void
    {
        $producto = $this->crearProducto(5);

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => -1])
            ->assertSessionHasErrors('stock_contado');

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => '2.5'])
            ->assertSessionHasErrors('stock_contado');

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => '', 'motivo' => 'inventado'])
            ->assertSessionHasErrors(['stock_contado', 'motivo']);

        $this->assertSame(5, $producto->fresh()->stockActual());
    }

    public function test_el_listado_ofrece_ajustar_a_productos_con_control_de_stock(): void
    {
        $this->crearProducto(5);

        $this->actingAs($this->user)->get(route('productos.index'))
            ->assertOk()
            ->assertSee('class="ajustar-form', false);
    }

    /**
     * Regresión del gotcha de binding: {producto} debe resolver contra la
     * base del TENANT aun sin la tenancy pre-inicializada.
     */
    public function test_ajustar_resuelve_binding_de_tenant_sin_tenancy_pre_inicializada(): void
    {
        $producto = $this->crearProducto(5);

        tenancy()->end();

        $this->actingAs($this->user)
            ->post(route('productos.ajustar', $producto), ['stock_contado' => 3])
            ->assertRedirect(route('productos.index'));

        tenancy()->initialize($this->comercio);

        $this->assertSame(3, $producto->fresh()->stockActual());
    }

    /**
     * Reponer stock no puede colarse mientras otra transacción (ej. un
     * ajuste manual) sostiene el lock del producto. Una SEGUNDA conexión
     * sostiene el lock y la reposición tiene que quedar esperando hasta el
     * timeout (misma técnica que VentaTest). Hoy pasa tanto por el
     * lockForUpdate explícito como por el lock de la FK de
     * movimientos_stock — el test fija el COMPORTAMIENTO, no el mecanismo.
     */
    public function test_reponer_stock_espera_el_lock_del_producto_de_otra_conexion(): void
    {
        $producto = $this->crearProducto(10);

        $config = config('database.connections.tenant');

        $segundaConexion = new \PDO(
            "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4",
            $config['username'],
            $config['password']
        );
        $segundaConexion->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $segundaConexion->beginTransaction();
        $segundaConexion->query("SELECT id FROM productos WHERE id = {$producto->id} FOR UPDATE");

        \Illuminate\Support\Facades\DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->withoutExceptionHandling();

        try {
            $this->expectExceptionMessageMatches('/Lock wait timeout/i');

            $this->actingAs($this->user)->post(route('productos.reponer', $producto), [
                'cantidad' => 5,
            ]);
        } finally {
            $segundaConexion->rollBack();
        }
    }
}
