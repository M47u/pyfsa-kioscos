<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Consentimiento explícito del cliente para recibir promociones por
     * WhatsApp (Ley 25.326 AR / Ley 6534 PY). Default false: los clientes
     * ya cargados NO quedan aceptando nada hasta que lo digan en el mostrador.
     */
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            $table->boolean('acepta_promociones_whatsapp')->default(false)->after('limite_credito');
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            $table->dropColumn('acepta_promociones_whatsapp');
        });
    }
};
