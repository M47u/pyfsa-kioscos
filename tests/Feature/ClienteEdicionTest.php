<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\User;
use App\Models\Venta;

/**
 * Editar cliente: dueño-only (el límite de crédito es una decisión del
 * dueño). El saldo es calculado, nunca editable.
 */
class ClienteEdicionTest extends TenantTestCase
{
    private function crearCliente(): Cliente
    {
        return Cliente::create(['nombre' => 'Juan Pérez', 'telefono' => '111', 'limite_credito' => 1000]);
    }

    public function test_dueno_edita_cliente(): void
    {
        $cliente = $this->crearCliente();

        $this->actingAs($this->user)->get(route('clientes.edit', $cliente))
            ->assertOk()
            ->assertSee('Juan Pérez');

        $this->actingAs($this->user)
            ->put(route('clientes.update', $cliente), ['nombre' => 'Juan P.', 'telefono' => '222', 'limite_credito' => 2500])
            ->assertRedirect(route('clientes.show', $cliente));

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'nombre' => 'Juan P.', 'telefono' => '222', 'limite_credito' => 2500]);
    }

    public function test_editar_no_toca_el_saldo_calculado(): void
    {
        $cliente = $this->crearCliente();
        Venta::create(['cliente_id' => $cliente->id, 'user_id' => $this->user->id, 'medio_pago' => Venta::MEDIO_PAGO_FIADO, 'total' => 300]);

        $this->actingAs($this->user)
            ->put(route('clientes.update', $cliente), ['nombre' => 'Juan', 'limite_credito' => 50, 'saldo' => 0]);

        $this->assertEqualsWithDelta(300.0, $cliente->fresh()->saldo(), 0.001);
    }

    public function test_empleado_recibe_403_al_editar(): void
    {
        $cliente = $this->crearCliente();
        $empleado = User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);

        $this->actingAs($empleado)->get(route('clientes.edit', $cliente))->assertForbidden();
        $this->actingAs($empleado)
            ->put(route('clientes.update', $cliente), ['nombre' => 'Hack', 'limite_credito' => 999999])
            ->assertForbidden();

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'nombre' => 'Juan Pérez', 'limite_credito' => 1000]);
    }

    public function test_el_link_editar_solo_lo_ve_el_dueno(): void
    {
        $cliente = $this->crearCliente();
        $empleado = User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);

        $this->actingAs($this->user)->get(route('clientes.show', $cliente))
            ->assertSee(route('clientes.edit', $cliente), false);
        $this->actingAs($empleado)->get(route('clientes.show', $cliente))
            ->assertDontSee(route('clientes.edit', $cliente), false);
    }

    public function test_valida_nombre_y_limite_negativo(): void
    {
        $cliente = $this->crearCliente();

        $this->actingAs($this->user)
            ->put(route('clientes.update', $cliente), ['nombre' => '', 'limite_credito' => -5])
            ->assertSessionHasErrors(['nombre', 'limite_credito']);

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'nombre' => 'Juan Pérez']);
    }

    public function test_editar_resuelve_binding_de_tenant_sin_tenancy_pre_inicializada(): void
    {
        $cliente = $this->crearCliente();

        tenancy()->end();

        $this->actingAs($this->user)
            ->put(route('clientes.update', $cliente), ['nombre' => 'Sin tenancy', 'limite_credito' => 10])
            ->assertRedirect(route('clientes.show', $cliente));

        tenancy()->initialize($this->comercio);

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'nombre' => 'Sin tenancy']);
    }
}
