<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConfiguracionComercioRequest;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Configuración del comercio (dueño-only): link del canal de WhatsApp para
 * promos + afiche imprimible con su QR. `whatsapp_canal_url` NO es columna de
 * `tenants`: VirtualColumn lo guarda en el JSON `data` (no está en
 * Comercio::getCustomColumns(), a propósito — ver el gotcha en CLAUDE.md).
 */
class ConfiguracionComercioController extends Controller
{
    public function edit(): View
    {
        return view('comercio.configuracion', [
            'canalUrl' => tenant('whatsapp_canal_url'),
        ]);
    }

    public function update(ConfiguracionComercioRequest $request): RedirectResponse
    {
        $url = trim((string) $request->validated('whatsapp_canal_url'));

        $comercio = tenant();
        $comercio->whatsapp_canal_url = $url !== '' ? $url : null;
        $comercio->save();

        return redirect()->route('comercio.configuracion.edit')
            ->with('status', 'Configuración guardada correctamente.');
    }

    /**
     * Afiche imprimible. El QR se genera en el servidor como SVG inline
     * (librería PHP pura, sin JS ni servicios externos: funciona igual sin
     * conexión una vez cargada la página y el link no sale a un tercero).
     */
    public function qr(): View|RedirectResponse
    {
        $url = tenant('whatsapp_canal_url');

        if (blank($url)) {
            return redirect()->route('comercio.configuracion.edit')
                ->withErrors(['whatsapp_canal_url' => 'Cargá primero el link de tu canal de WhatsApp para generar el QR.']);
        }

        $opciones = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'addQuietzone' => true,
        ]);

        return view('comercio.whatsapp-qr', [
            'svg' => (new QRCode($opciones))->render($url),
            'comercioNombre' => tenant('nombre') ?? tenant('id'),
            'canalUrl' => $url,
        ]);
    }
}
