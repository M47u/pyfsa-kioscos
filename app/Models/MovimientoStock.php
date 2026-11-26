<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cada fila es un movimiento de stock (reposición o venta) de un producto.
 * El stock actual de un producto NUNCA se guarda ni se edita directamente:
 * se calcula sumando la columna `cantidad` de todos sus movimientos
 * (ver Producto::stockActual()).
 */
class MovimientoStock extends Model
{
    public const TIPO_REPOSICION = 'reposicion';

    // Usado por VentaController::store con cantidad negativa.
    public const TIPO_VENTA = 'venta';

    // Usado por VentaController::anular con cantidad POSITIVA (reversa
    // exacta de TIPO_VENTA): repone el stock de una venta anulada sin
    // borrar ni editar el movimiento original, mismo principio que el
    // resto del sistema.
    public const TIPO_ANULACION_VENTA = 'anulacion_venta';

    // Ajuste manual (rotura, vencimiento, robo, conteo) — cantidad con signo,
    // calculada por ProductoController::ajustarStock() como diferencia entre
    // el stock real contado y stockActual(). Cuenta como stock real en
    // cualquier suma de movimientos (ningún reporte filtra por tipo).
    public const TIPO_AJUSTE = 'ajuste';

    /** Motivos admitidos en un ajuste (valor guardado => etiqueta). */
    public const MOTIVOS_AJUSTE = [
        'rotura' => 'Rotura',
        'vencimiento' => 'Vencimiento',
        'robo_faltante' => 'Robo o faltante',
        'correccion_conteo' => 'Corrección de conteo',
        'otro' => 'Otro',
    ];

    protected $table = 'movimientos_stock';

    protected $fillable = [
        'producto_id',
        'tipo',
        'cantidad',
        'motivo',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
