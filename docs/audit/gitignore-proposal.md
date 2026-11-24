# Corrección de `.gitignore` aplicada al repositorio de desarrollo

## Estado

- El archivo original era UTF-8 en su mayoría, pero terminaba con una sección UTF-16LE sin BOM que contenía `helpdesk.zip`.
- La codificación mixta fue confirmada a nivel de bytes y Git lo trataba como archivo binario.
- `composer.lock` está rastreado y aparecía en `.gitignore`.
- La versión corregida se aplicó únicamente en `%LOCALAPPDATA%\HelpDesk\dev-repo` durante Fase 1F.
- La fuente aislada y el repositorio activo no se modificaron. No se alteró el índice ni se eliminaron archivos rastreados. En Fase 1F no se creó ningún commit; el checkpoint posterior se registra por separado.

## Objetivo

- Evitar que archivos privados, respaldos, logs, adjuntos y temporales entren al repositorio.
- Mantener `composer.lock` bajo control de versiones.
- Mantener `database.sql` y `sql/migrations/` como fuentes históricas rastreadas.
- Reescribir el archivo completo como UTF-8 sin BOM en una tarea autorizada.

## Contenido aplicado

El archivo `dev-repo/.gitignore` es UTF-8 sin BOM y conserva las reglas necesarias para dependencias, entorno, respaldos, logs, caché, temporales, uploads, runtime y configuración de máquina. No ignora `composer.lock`, `database.sql` ni `sql/migrations/`.

Reglas destacadas:

```gitignore
/vendor/
.env
.env.*
!.env.example
/backups/
/backup/
*.dump
*.sql.gz
*.zip
*.tar
*.tar.gz
*.tgz
*.7z
*.rar
*.log
/logs/*
!/logs/.htaccess
/uploads/tickets/*
!/uploads/tickets/.gitkeep
!/uploads/tickets/.htaccess
/runtime/
*.tmp
*.temp
*.part
```

## Decisiones

- `composer.lock` se mantiene rastreado y ya no se ignora.
- No se usa `*.sql` de forma global porque `database.sql` y las migraciones son fuentes rastreadas; los respaldos SQL se excluyen por directorio y extensión.
- Se conservan `.gitkeep` y `.htaccess` de uploads, storage y logs como archivos rastreados.
- `vendor/` sigue ignorado; no se actualizaron dependencias ni se eliminaron archivos rastreados.
- `zmx`, su tarball, `menu_test.html`, `_tables.php` y `.ftpquota` siguen rastreados por historia previa; las reglas de cuarentena evitan nuevas copias accidentales. Su eliminación requiere autorización específica.
- No se reescribe historia ni se eliminan archivos rastreados en Fase 1F.

## Verificación

- Archivo sin NUL y sin BOM; 835 bytes.
- `composer.lock` sigue rastreado y `git check-ignore composer.lock` no devuelve coincidencia.
- `.env`, respaldos, logs, caché, uploads privados, runtime, temporales y archivos comprimidos quedan cubiertos por reglas de ignorado.
- `.env.example`, `database.sql`, migraciones, scripts y documentación no quedan ignorados.
- La modificación de `.gitignore` aparece en el árbol de desarrollo y no se ha añadido al índice.
