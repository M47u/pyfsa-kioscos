<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\User;
use App\Models\Venta;

class ClienteTest extends TenantTestCase
{
    public function test_alta_de_cliente(): void
    {
        $response = $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => 'Juan Pérez',
            'telefono' => '3705000000',
            'limite_credito' => 5000,
        ]);

        $response->assertRedirect(route('clientes.index'));

        $this->assertDatabaseHas('clientes', [
            'nombre' => 'Juan Pérez',
        ]);
    }

    /**
     * Regresión: `limite_credito` es NOT NULL en la DB (default 0), pero la
     * regla de validación es 'nullable'. Si el campo llega vacío,
     * ConvertEmptyStringsToNull lo vuelve null, y sin prepareForValidation()
     * normalizándolo a 0 el insert explota con un error de DB en vez de
     * guardar el default de negocio.
     */
    public function test_alta_de_cliente_con_limite_credito_vacio_usa_default_cero(): void
    {
        $response = $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => 'María Gómez',
            'telefono' => null,
            'limite_credito' => '',
        ]);

        $response->assertRedirect(route('clientes.index'));

        $this->assertDatabaseHas('clientes', [
            'nombre' => 'María Gómez',
            'limite_credito' => 0,
        ]);
    }

    /**
     * Cubre la vista de cuenta corriente: historial mezclado de ventas
     * fiadas y pagos (ver ClienteController::show), y el aviso visual de
     * límite superado.
     */
    public function test_show_de_cliente_muestra_saldo_y_alerta_de_limite_superado(): void
    {
        $cliente = Cliente::create(['nombre' => 'Juan Pérez', 'telefono' => null, 'limite_credito' => 1000]);
        Venta::create(['cliente_id' => $cliente->id, 'user_id' => $this->user->id, 'medio_pago' => Venta::MEDIO_PAGO_FIADO, 'total' => 1500]);

        $response = $this->actingAs($this->user)->get(route('clientes.show', $cliente));

        $response->assertOk();
        $response->assertSee('Juan Pérez');
        $response->assertSee('superó su límite de crédito');
    }

    /**
     * Alta rápida de cliente desde ventas/create.blade.php (cobro a cuenta
     * corriente sin salir de la pantalla de venta): Accept: application/json
     * devuelve el cliente recién creado en vez del redirect pensado para el
     * <form> de clientes/create.blade.php — mismo criterio que
     * ProductoController::index()/buscar().
     */
    public function test_alta_de_cliente_con_accept_json_devuelve_el_cliente_creado(): void
    {
        $response = $this->actingAs($this->user)->postJson(route('clientes.store'), [
            'nombre' => 'Cliente Rápido',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('nombre', 'Cliente Rápido');
        $this->assertDatabaseHas('clientes', ['nombre' => 'Cliente Rápido']);
    }

    public function test_json_devuelve_el_limite_de_credito_del_cliente_creado(): void
    {
        $this->actingAs($this->user)->postJson(route('clientes.store'), ['nombre' => 'Con Límite', 'limite_credito' => 5000])
            ->assertCreated()
            ->assertJsonPath('limite_credito', 5000);
    }

    public function test_dueno_conserva_el_limite_de_credito_al_crear_cliente(): void
    {
        $this->actingAs($this->user)->post(route('clientes.store'), ['nombre' => 'Del Dueño', 'limite_credito' => 5000]);

        $this->assertDatabaseHas('clientes', ['nombre' => 'Del Dueño', 'limite_credito' => 5000]);
    }

    public function test_empleado_no_puede_fijar_limite_de_credito_por_html(): void
    {
        $empleado = User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);

        $this->actingAs($empleado)
            ->post(route('clientes.store'), ['nombre' => 'Del Empleado', 'limite_credito' => 5000])
            ->assertRedirect(route('clientes.index'));

        $this->assertDatabaseHas('clientes', ['nombre' => 'Del Empleado', 'limite_credito' => 0]);
    }

    public function test_empleado_no_puede_fijar_limite_de_credito_por_json(): void
    {
        $empleado = User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);

        $this->actingAs($empleado)
            ->postJson(route('clientes.store'), ['nombre' => 'Rápido Empleado', 'limite_credito' => 5000])
            ->assertCreated()
            ->assertJsonPath('limite_credito', 0);

        $this->assertDatabaseHas('clientes', ['nombre' => 'Rápido Empleado', 'limite_credito' => 0]);
    }

    public function test_empleado_no_ve_el_campo_limite_de_credito_en_alta_ni_en_pos(): void
    {
        $empleado = User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);

        $this->actingAs($empleado)->get(route('clientes.create'))
            ->assertOk()
            ->assertDontSee('name="limite_credito"', false);

        $this->actingAs($empleado)->get(route('ventas.create'))
            ->assertOk()
            ->assertDontSee('id="nuevo-cliente-limite"', false);

        // El dueño sí lo ve en los dos lugares.
        $this->actingAs($this->user)->get(route('clientes.create'))->assertSee('name="limite_credito"', false);
        $this->actingAs($this->user)->get(route('ventas.create'))->assertSee('id="nuevo-cliente-limite"', false);
    }

    public function test_limite_de_credito_enorme_es_error_de_validacion_no_500(): void
    {
        $this->actingAs($this->user)
            ->post(route('clientes.store'), ['nombre' => 'Enorme', 'limite_credito' => 999999999999])
            ->assertSessionHasErrors('limite_credito');

        $this->assertDatabaseMissing('clientes', ['nombre' => 'Enorme']);
    }

    /**
     * Regresión de markup: el botón de "Registrar pago" no debe volver a
     * ser type="submit" directo, y el modal de confirmación (con sus
     * botones de confirmar/cancelar) tiene que estar en la página — es lo
     * único que impide mandar un pago sin confirmar (ver
     * resources/views/components/confirm-dialog.blade.php).
     */
    public function test_show_de_cliente_incluye_modal_de_confirmacion_de_pago(): void
    {
        $cliente = Cliente::create(['nombre' => 'Juan Pérez', 'telefono' => null, 'limite_credito' => 1000]);

        $response = $this->actingAs($this->user)->get(route('clientes.show', $cliente));

        $response->assertOk();
        $response->assertSee('id="abrir-confirmar-pago"', false);
        $response->assertSee('id="confirmar-pago-dialog"', false);
        $response->assertSee('id="confirmar-pago-dialog-confirmar"', false);
    }
}
