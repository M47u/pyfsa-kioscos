<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comercio;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Carbon;

/**
 * Promos por WhatsApp: link del canal + QR imprimible, consentimiento en
 * Cliente y export CSV en Reportes (dueño-only salvo el alta con checkbox).
 */
class PromosWhatsappTest extends TenantTestCase
{
    private const CANAL = 'https://whatsapp.com/channel/0029VaAbCdEf';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function empleado(): User
    {
        return User::factory()->create(['comercio_id' => $this->comercio->id, 'rol' => User::ROL_EMPLEADO]);
    }

    private function cliente(string $nombre, ?string $telefono, bool $acepta = true): Cliente
    {
        return Cliente::create([
            'nombre' => $nombre,
            'telefono' => $telefono,
            'limite_credito' => 0,
            'acepta_promociones_whatsapp' => $acepta,
        ]);
    }

    private function venta(Cliente $cliente, string $cuando, float $total = 100, bool $anulada = false, string $medio = Venta::MEDIO_PAGO_EFECTIVO): Venta
    {
        $venta = Venta::create([
            'cliente_id' => $cliente->id,
            'user_id' => $this->user->id,
            'medio_pago' => $medio,
            'total' => $total,
        ]);
        $venta->forceFill([
            'created_at' => Carbon::parse($cuando),
            'anulada_en' => $anulada ? Carbon::parse($cuando) : null,
        ])->save();

        return $venta;
    }

    /** @return list<list<string>> filas del CSV sin el encabezado */
    private function filasCsv(string $contenido): array
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenido, 'falta el BOM UTF-8');
        $lineas = array_values(array_filter(explode("\n", trim(substr($contenido, 3)))));
        $this->assertSame(
            'nombre;telefono;ultima_compra;compras_ultimos_30_dias;total_ultimos_30_dias',
            trim($lineas[0])
        );

        return array_map(fn (string $linea) => str_getcsv(trim($linea), ';', '"', ''), array_slice($lineas, 1));
    }

    private function descargar(array $query = []): string
    {
        $respuesta = $this->actingAs($this->user)->get(route('reportes.promos-whatsapp', $query));
        $respuesta->assertOk();
        $this->assertStringContainsString('text/csv', $respuesta->headers->get('Content-Type'));

        return $respuesta->streamedContent();
    }

    // ---- Configuración + QR ----

    public function test_dueno_guarda_el_link_del_canal(): void
    {
        $this->actingAs($this->user)
            ->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => self::CANAL])
            ->assertRedirect(route('comercio.configuracion.edit'));

        $this->assertSame(self::CANAL, Comercio::find($this->comercio->id)->whatsapp_canal_url);
        $this->actingAs($this->user)->get(route('comercio.configuracion.edit'))->assertOk()->assertSee(self::CANAL);
    }

    public function test_acepta_www_y_campo_vacio_lo_borra(): void
    {
        $this->actingAs($this->user)
            ->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => 'https://www.whatsapp.com/channel/abc123'])
            ->assertSessionHasNoErrors();
        $this->assertSame('https://www.whatsapp.com/channel/abc123', Comercio::find($this->comercio->id)->whatsapp_canal_url);

        $this->actingAs($this->user)
            ->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull(Comercio::find($this->comercio->id)->whatsapp_canal_url);
    }

    public function test_rechaza_links_que_no_son_de_un_canal_de_whatsapp(): void
    {
        $invalidos = [
            'https://example.com/channel/abc',
            'http://whatsapp.com/channel/abc',
            'https://wa.me/549111',
            'https://whatsapp.com/channel/',
            'https://whatsapp.com.evil.com/channel/abc',
            'javascript:alert(1)',
            'https://whatsapp.com/channel/abc?"><script>alert(1)</script>',
        ];

        foreach ($invalidos as $url) {
            $this->actingAs($this->user)
                ->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => $url])
                ->assertSessionHasErrors('whatsapp_canal_url');
        }

        $this->assertNull(Comercio::find($this->comercio->id)->whatsapp_canal_url);
    }

    public function test_empleado_recibe_403_en_configuracion_y_qr(): void
    {
        $empleado = $this->empleado();

        $this->actingAs($empleado)->get(route('comercio.configuracion.edit'))->assertForbidden();
        $this->actingAs($empleado)->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => self::CANAL])->assertForbidden();
        $this->actingAs($empleado)->get(route('comercio.whatsapp-qr'))->assertForbidden();

        $this->assertNull(Comercio::find($this->comercio->id)->whatsapp_canal_url);
    }

    public function test_la_pagina_del_qr_renderiza_un_svg_con_el_nombre_y_el_texto(): void
    {
        $this->actingAs($this->user)->put(route('comercio.configuracion.update'), ['whatsapp_canal_url' => self::CANAL]);

        $this->actingAs($this->user)->get(route('comercio.whatsapp-qr'))
            ->assertOk()
            ->assertSee('<svg', false)
            ->assertSee('Seguinos en WhatsApp y enterate de las promos');
    }

    public function test_qr_sin_link_redirige_a_la_configuracion(): void
    {
        $this->actingAs($this->user)->get(route('comercio.whatsapp-qr'))
            ->assertRedirect(route('comercio.configuracion.edit'))
            ->assertSessionHasErrors('whatsapp_canal_url');
    }

    // ---- Consentimiento ----

    public function test_el_checkbox_de_consentimiento_se_guarda_y_ausente_es_false(): void
    {
        $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => 'Con consentimiento', 'telefono' => '111', 'acepta_promociones_whatsapp' => '1',
        ])->assertRedirect();
        $this->actingAs($this->user)->post(route('clientes.store'), [
            'nombre' => 'Sin tildar', 'telefono' => '222',
        ])->assertRedirect();

        $this->assertTrue(Cliente::where('nombre', 'Con consentimiento')->first()->acepta_promociones_whatsapp);
        $this->assertFalse(Cliente::where('nombre', 'Sin tildar')->first()->acepta_promociones_whatsapp);
    }

    public function test_un_empleado_puede_marcar_el_consentimiento_al_crear(): void
    {
        $this->actingAs($this->empleado())->post(route('clientes.store'), [
            'nombre' => 'Desde el mostrador', 'telefono' => '333', 'acepta_promociones_whatsapp' => '1',
        ])->assertRedirect();

        $this->assertTrue(Cliente::where('nombre', 'Desde el mostrador')->first()->acepta_promociones_whatsapp);
    }

    public function test_editar_cliente_muestra_y_destilda_el_consentimiento(): void
    {
        $cliente = $this->cliente('Ana', '111', acepta: true);

        $this->actingAs($this->user)->get(route('clientes.edit', $cliente))
            ->assertOk()->assertSee('Acepta recibir promociones por WhatsApp');

        $this->actingAs($this->user)
            ->put(route('clientes.update', $cliente), ['nombre' => 'Ana', 'telefono' => '111', 'limite_credito' => 0])
            ->assertRedirect();

        $this->assertFalse($cliente->fresh()->acepta_promociones_whatsapp);
    }

    // ---- Export CSV ----

    public function test_el_csv_incluye_solo_clientes_con_consentimiento_y_telefono(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $this->cliente('Con todo', '1111');
        $this->cliente('Sin consentimiento', '2222', acepta: false);
        $this->cliente('Sin telefono', null);
        $this->cliente('Telefono en blanco', '   ');

        $filas = $this->filasCsv($this->descargar());

        $this->assertCount(1, $filas);
        $this->assertSame(['Con todo', '1111', '', '0', '0,00'], $filas[0]);
    }

    public function test_el_csv_calcula_ultima_compra_y_totales_de_30_dias_sin_contar_anuladas(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $ana = $this->cliente('Ana', '1111');
        $this->venta($ana, '2026-11-25 10:00:00', 100);                                   // dentro de 30 días
        $this->venta($ana, '2026-11-28 10:00:00', 50.5, medio: Venta::MEDIO_PAGO_FIADO);  // fiado también cuenta
        $this->venta($ana, '2026-11-30 10:00:00', 999, anulada: true);                    // anulada: no cuenta
        $this->venta($ana, '2026-09-01 10:00:00', 70);                                    // vieja: fuera de 30 días

        $filas = $this->filasCsv($this->descargar());

        $this->assertSame(['Ana', '1111', '2026-11-28', '2', '150,50'], $filas[0]);
    }

    public function test_si_solo_tiene_ventas_anuladas_figura_sin_compras(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $this->venta($this->cliente('Solo anuladas', '1111'), '2026-11-30 10:00:00', 500, anulada: true);

        $filas = $this->filasCsv($this->descargar());

        $this->assertSame(['Solo anuladas', '1111', '', '0', '0,00'], $filas[0]);
    }

    public function test_el_filtro_inactivos_deja_solo_los_que_no_compran_hace_30_dias(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');

        $activo = $this->cliente('Activo', '1');
        $this->venta($activo, '2026-11-20 10:00:00');

        $inactivo = $this->cliente('Inactivo', '2');
        $this->venta($inactivo, '2026-09-01 10:00:00');

        $this->cliente('Nunca compro', '3');

        $soloAnulada = $this->cliente('Solo anulada reciente', '4');
        $this->venta($soloAnulada, '2026-11-29 10:00:00', anulada: true);

        $nombres = array_column($this->filasCsv($this->descargar(['inactivos' => 1])), 0);
        sort($nombres);

        $this->assertSame(['Inactivo', 'Nunca compro', 'Solo anulada reciente'], $nombres);

        $todos = array_column($this->filasCsv($this->descargar()), 0);
        $this->assertCount(4, $todos);
    }

    public function test_el_csv_neutraliza_formulas(): void
    {
        $this->cliente('=SUMA(1;2)', '+5491111');

        $filas = $this->filasCsv($this->descargar());

        $this->assertSame("'=SUMA(1;2)", $filas[0][0]);
        $this->assertSame("'+5491111", $filas[0][1]);
    }

    public function test_el_csv_no_queda_en_la_cache_del_navegador(): void
    {
        $this->actingAs($this->user)->get(route('reportes.promos-whatsapp'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_empleado_recibe_403_en_la_exportacion(): void
    {
        $empleado = $this->empleado();

        $this->actingAs($empleado)->get(route('reportes.promos-whatsapp'))->assertForbidden();
        $this->actingAs($empleado)->get(route('reportes.promos-whatsapp', ['inactivos' => 1]))->assertForbidden();
    }

    public function test_reportes_muestra_el_contador_y_los_dos_links(): void
    {
        $this->cliente('Uno', '1');
        $this->cliente('Dos', '2');
        $this->cliente('Sin consentimiento', '3', acepta: false);

        $this->actingAs($this->user)->get(route('reportes.index'))
            ->assertOk()
            ->assertSee('Promos por WhatsApp')
            ->assertViewHas('clientesConPromosWhatsapp', 2)
            ->assertSee('clientes aceptaron recibir promos')
            ->assertSee(route('reportes.promos-whatsapp'), false)
            ->assertSee('inactivos=1', false);
    }
}
