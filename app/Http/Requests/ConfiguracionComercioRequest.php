<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Configuración del comercio (dueño-only, ver routes/tenant.php). Hoy solo
 * el link opcional del canal de WhatsApp para las promos.
 */
class ConfiguracionComercioRequest extends FormRequest
{
    /**
     * Link de un CANAL de WhatsApp (no un link wa.me ni de grupo): tiene que
     * empezar con https://whatsapp.com/channel/ (con o sin www.). Se exige
     * el id del canal y se tolera barra final y query string, que es como
     * lo copia la app al "compartir canal". Como el valor termina en un QR
     * impreso en el mostrador, no se acepta cualquier URL.
     */
    public const PATRON_CANAL = '#^https://(www\.)?whatsapp\.com/channel/[A-Za-z0-9_-]+/?(\?[A-Za-z0-9_.~=&%-]*)?$#iD';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'whatsapp_canal_url' => ['nullable', 'string', 'max:255', 'regex:'.self::PATRON_CANAL],
        ];
    }

    public function messages(): array
    {
        return [
            'whatsapp_canal_url.regex' => 'El link tiene que ser de un canal de WhatsApp y empezar con https://whatsapp.com/channel/',
        ];
    }
}
