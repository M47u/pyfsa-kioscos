<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cliente;

/**
 * Los mensajes de validación y de auth tienen que salir en español
 * (APP_LOCALE=es + lang/es/), con nombres de campo legibles desde
 * validation.attributes — no "The nombre field is required." sobre una UI
 * en español. Reemplaza al IdiomaTest original, que no se pudo recrear con
 * ese nombre (ver CLAUDE.md / historial de la sesión).
 */
class MensajesEnEspanolTest extends TenantTestCase
{
    public function test_la_app_usa_el_locale_es(): void
    {
        $this->assertSame('es', app()->getLocale());
    }

    public function test_campo_obligatorio_sale_en_espanol(): void
    {
        $response = $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => '',
        ]);

        $response->assertSessionHasErrors([
            'nombre' => 'El campo nombre es obligatorio.',
        ]);
        $this->assertSame(0, Cliente::count());
    }

    public function test_atributo_compuesto_usa_su_nombre_legible(): void
    {
        $response = $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => 'Juan',
            'limite_credito' => -5,
        ]);

        $response->assertSessionHasErrors('limite_credito');

        $mensaje = session('errors')->first('limite_credito');

        $this->assertStringContainsString('límite de crédito', $mensaje);
        $this->assertStringNotContainsString('limite_credito', $mensaje);
        $this->assertStringNotContainsString('must be', $mensaje);
    }

    public function test_mensajes_de_auth_estan_traducidos(): void
    {
        $this->assertSame(
            'Estas credenciales no coinciden con nuestros registros.',
            __('auth.failed')
        );
        $this->assertStringNotContainsString('Too many', __('auth.throttle', ['seconds' => 30]));
    }
}
