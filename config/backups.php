<?php

/*
|--------------------------------------------------------------------------
| Backups automáticos de las bases de datos (ver CLAUDE.md, "Backups")
|--------------------------------------------------------------------------
|
| `backups:ejecutar` (diario, ver routes/console.php) vuelca la base central
| y la base de CADA comercio, en PHP puro (sin el binario mysqldump, que en
| hosting compartido puede no estar disponible).
|
*/

return [

    // Disco de config/filesystems.php donde se guardan los .sql.gz. El
    // default es un disco local PRIVADO; en producción tendría que apuntar
    // a un disco FUERA del servidor (S3/SFTP: hace falta el adapter de
    // flysystem), porque un backup en la misma máquina no sobrevive a
    // perderla. Los archivos contienen datos personales (deudores): nunca
    // en un disco público.
    'disk' => env('BACKUP_DISK', 'backups'),

    // Días que se conservan los backups de cada carpeta. El más reciente de
    // una carpeta NUNCA se borra, aunque sea más viejo que esto (si los
    // backups vienen fallando hace semanas, no hay que quedarse sin nada).
    'retencion_dias' => (int) env('BACKUP_RETENCION_DIAS', 14),

    // Incluir la base central (usuarios, comercios, auditoría) además de las
    // bases de los comercios.
    'incluir_central' => true,

];
