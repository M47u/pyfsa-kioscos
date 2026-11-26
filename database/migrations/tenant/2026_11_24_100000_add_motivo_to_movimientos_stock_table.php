<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Motivo del movimiento: hoy solo lo completan los ajustes manuales de
     * stock (rotura, vencimiento, robo/faltante, corrección de conteo — ver
     * MovimientoStock::MOTIVOS_AJUSTE). NULL para reposiciones/ventas/
     * anulaciones y para filas históricas.
     */
    public function up(): void
    {
        Schema::table('movimientos_stock', function (Blueprint $table) {
            $table->string('motivo')->nullable()->after('cantidad');
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_stock', function (Blueprint $table) {
            $table->dropColumn('motivo');
        });
    }
};
