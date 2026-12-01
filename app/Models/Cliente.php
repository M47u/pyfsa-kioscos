<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cliente extends Model
{
    protected $fillable = [
        'nombre',
        'telefono',
        'limite_credito',
        'acepta_promociones_whatsapp',
    ];

    protected function casts(): array
    {
        return [
            'limite_credito' => 'decimal:2',
            'acepta_promociones_whatsapp' => 'boolean',
        ];
    }

    /**
     * Clientes a los que se les puede mandar una promo por WhatsApp: dieron
     * su consentimiento Y hay un teléfono cargado (sin teléfono no hay a
     * dónde escribirles). Usado por el export de Reportes y su contador.
     */
    public function scopeParaPromosWhatsapp(Builder $query): Builder
    {
        return $query
            ->where('acepta_promociones_whatsapp', true)
            ->whereNotNull('telefono')
            ->whereRaw("TRIM(telefono) <> ''");
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }

    /**
     * El saldo de fiado NO se guarda en columna propia: se calcula, igual
     * que Producto::stockActual(). Es la suma de las ventas fiadas del
     * cliente MENOS la suma de sus pagos. Un resultado negativo (pagó más
     * de lo que debía) es información válida y no se clampea a 0: no hay
     * ninguna regla de negocio que lo impida.
     *
     * whereNull('anulada_en')/whereNull('anulado_en'): una venta o un pago
     * anulado (ver Venta::anulada_en / Pago::anulado_en) no debe seguir
     * afectando el saldo — sigue existiendo en la base para auditoría, pero
     * es como si nunca hubiera pasado a efectos de este cálculo.
     */
    public function saldo(): float
    {
        $totalFiado = (float) $this->ventas()
            ->where('medio_pago', Venta::MEDIO_PAGO_FIADO)
            ->whereNull('anulada_en')
            ->sum('total');

        $totalPagado = (float) $this->pagos()
            ->whereNull('anulado_en')
            ->sum('monto');

        return $totalFiado - $totalPagado;
    }

    /**
     * Mismo patrón que Producto::bajoMinimo(): solo alerta, no bloquea (ver
     * VentaController::store y la decisión confirmada en CLAUDE.md/documento
     * de alcance — a diferencia del stock, el límite de crédito es una
     * cuestión de confianza que el kiosquero puede decidir pasar por alto).
     *
     * Acepta un $saldo ya calculado opcionalmente para que un call site que
     * ya lo necesitó (por ejemplo para mostrarlo) se lo pase acá en vez de
     * hacer que este método lo recalcule de cero — mismo patrón que el bug
     * de doble stockActual() ya arreglado en productos/index. Si no se
     * pasa nada, se comporta igual que antes.
     */
    public function superaLimite(?float $saldo = null): bool
    {
        return ($saldo ?? $this->saldo()) > (float) $this->limite_credito;
    }
}
