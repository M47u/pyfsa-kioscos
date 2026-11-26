<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\MovimientoStock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Ajuste manual de stock: el usuario carga el stock REAL CONTADO (no un
 * delta); el controller calcula la diferencia contra stockActual().
 */
class AjustarStockRequest extends FormRequest
{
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
            'stock_contado' => ['required', 'integer', 'min:0', 'max:1000000'],
            'motivo' => ['nullable', 'string', Rule::in(array_keys(MovimientoStock::MOTIVOS_AJUSTE))],
        ];
    }
}
