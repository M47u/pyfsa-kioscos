<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MovimientoCaja;
use App\Models\Pago;
use App\Models\User;
use App\Models\Venta;

/**
 * El "quién registró" de ventas/pagos/movimientos de caja se muestra en las
 * vistas. users es central: se resuelve en PHP (User::porIds), con
 * withTrashed() para que un vendedor dado de baja siga apareciendo.
 */
class VendedorVisibleTest extends TenantTestCase
{
    private function empleado(string $nombre): User
    {
        return User::factory()->create([
            'comercio_id' => $this->comercio->id,
            'rol' => User::ROL_EMPLEADO,
            'name' => $nombre,
        ]);
    }

    public function test_ventas_index_muestra_el_vendedor(): void
    {
        $vendedor = $this->empleado('Lucía Vendedora');
        Venta::create(['user_id' => $vendedor->id, 'medio_pago' => Venta::MEDIO_PAGO_EFECTIVO, 'total' => 100]);

        $this->actingAs($this->user)->get(route('ventas.index'))
            ->assertOk()
            ->assertSee('Vendedor')
            ->assertSee('Lucía Vendedora');
    }

    public function test_vendedor_dado_de_baja_sigue_apareciendo(): void
    {
        $vendedor = $this->empleado('Pedro Ex Empleado');
        Venta::create(['user_id' => $vendedor->id, 'medio_pago' => Venta::MEDIO_PAGO_EFECTIVO, 'total' => 100]);
        $vendedor->delete();

        $this->assertSoftDeleted($vendedor);

        $this->actingAs($this->user)->get(route('ventas.index'))
            ->assertOk()
            ->assertSee('Pedro Ex Empleado');
    }

    public function test_usuario_inexistente_cae_a_guion_sin_romper(): void
    {
        Venta::create(['user_id' => 987654, 'medio_pago' => Venta::MEDIO_PAGO_EFECTIVO, 'total' => 100]);

        $this->actingAs($this->user)->get(route('ventas.index'))->assertOk();
    }

    public function test_cuenta_corriente_muestra_quien_registro_venta_y_pago(): void
    {
        $cliente = Cliente::create(['nombre' => 'Juan Pérez', 'telefono' => null, 'limite_credito' => 5000]);
        $vendedor = $this->empleado('Lucía Vendedora');
        $cobrador = $this->empleado('Marcos Cobrador');
        Venta::create(['cliente_id' => $cliente->id, 'user_id' => $vendedor->id, 'medio_pago' => Venta::MEDIO_PAGO_FIADO, 'total' => 500]);
        Pago::create(['cliente_id' => $cliente->id, 'user_id' => $cobrador->id, 'monto' => 100]);
        $cobrador->delete();

        $this->actingAs($this->user)->get(route('clientes.show', $cliente))
            ->assertOk()
            ->assertSee('Lucía Vendedora')
            ->assertSee('Marcos Cobrador');
    }

    public function test_caja_muestra_quien_cargo_cada_movimiento(): void
    {
        $caja = $this->abrirCaja();
        $caja->movimientos()->create([
            'tipo' => MovimientoCaja::TIPO_INGRESO,
            'monto' => 50,
            'concepto' => 'Cambio',
            'user_id' => $this->user->id,
        ]);

        $this->actingAs($this->user)->get(route('caja.show'))
            ->assertOk()
            ->assertSee($this->user->name);
    }
}
