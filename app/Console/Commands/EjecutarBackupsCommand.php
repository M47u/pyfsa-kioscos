<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Comercio;
use App\Services\Backups\RespaldoDeBases;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Backup diario de la base central + la de cada comercio (ver CLAUDE.md,
 * "Backups"). Cada base va en su propio try/catch: una que falla (un
 * comercio cuya base ya no existe, por ejemplo) no frena a las demás.
 */
class EjecutarBackupsCommand extends Command
{
    protected $signature = 'backups:ejecutar {--comercio= : Respalda solo este comercio (id), sin la base central}';

    protected $description = 'Respalda la base central y la base de cada comercio (.sql.gz en el disco de backups)';

    public function handle(RespaldoDeBases $respaldo): int
    {
        $ok = 0;
        $fallidos = 0;

        $comercioId = $this->option('comercio');

        if ($comercioId !== null && $comercioId !== '') {
            $comercio = Comercio::find($comercioId);

            if (! $comercio) {
                $this->error("No existe el comercio {$comercioId}.");

                return self::FAILURE;
            }

            $comercios = [$comercio];
        } else {
            $comercios = Comercio::cursor();

            if (config('backups.incluir_central')) {
                $this->intentar('central', fn () => $respaldo->respaldarCentral(), null, $ok, $fallidos);
            }
        }

        foreach ($comercios as $comercio) {
            $this->intentar(
                "comercio {$comercio->getTenantKey()}",
                fn () => $respaldo->respaldarComercio($comercio),
                $comercio->getTenantKey(),
                $ok,
                $fallidos,
            );
        }

        $borrados = 0;

        try {
            $borrados = $respaldo->podar();
        } catch (Throwable $e) {
            // La poda es secundaria: que falle no invalida los backups ya hechos.
            Log::error('Backups: falló la poda de backups viejos', ['error' => $e->getMessage()]);
            $this->warn('No se pudo podar los backups viejos: '.$e->getMessage());
        }

        $this->info("Backups: {$ok} ok, {$fallidos} con error, {$borrados} viejos borrados.");

        return $fallidos > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function intentar(string $nombre, callable $accion, ?string $comercioId, int &$ok, int &$fallidos): void
    {
        try {
            $ruta = $accion();

            $ok++;
            $this->line("  ok: {$nombre} -> {$ruta}");
        } catch (Throwable $e) {
            $fallidos++;

            Log::error('Backups: falló el respaldo', [
                'comercio_id' => $comercioId,
                'base' => $nombre,
                'error' => $e->getMessage(),
            ]);

            $this->error("  ERROR: {$nombre}: {$e->getMessage()}");
        }
    }
}
