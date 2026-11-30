<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Backups\RespaldoDeBases;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Camino de recuperación ante desastres (ver CLAUDE.md, "Backups"):
 * restaura un backup en una base EXISTENTE y VACÍA. Sin --force a propósito:
 * nunca pisa datos. No reapunta el comercio solo; ese paso es manual.
 */
class RestaurarBackupCommand extends Command
{
    protected $signature = 'backups:restaurar {archivo : Ruta del backup dentro del disco (ej. comercios/{id}/2026-11-26_030000.sql.gz)} {--base= : Base de datos destino (tiene que existir y estar vacía)}';

    protected $description = 'Restaura un backup en una base existente y vacía (nunca pisa datos)';

    public function handle(RespaldoDeBases $respaldo): int
    {
        $base = (string) $this->option('base');

        if ($base === '') {
            $this->error('Falta --base: el nombre de la base destino (ya creada y vacía).');

            return self::FAILURE;
        }

        $archivo = (string) $this->argument('archivo');

        if ($this->input->isInteractive()
            && ! $this->confirm("Restaurar {$archivo} en la base {$base}?")) {
            $this->warn('Cancelado.');

            return self::FAILURE;
        }

        try {
            $respaldo->restaurar($archivo, $base);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Falló la restauración: '.$e->getMessage());
            $this->warn("La base {$base} pudo quedar a medio restaurar: vaciala antes de reintentar.");

            return self::FAILURE;
        }

        $this->info("Restaurado {$archivo} en {$base}.");

        return self::SUCCESS;
    }
}
