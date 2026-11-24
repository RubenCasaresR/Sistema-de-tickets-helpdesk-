param(
    [string]$TestRoot = (Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'),
    [string]$BaseUrl = 'http://127.0.0.1:8099'
)

$ErrorActionPreference = 'Stop'
$app = Join-Path $TestRoot 'app'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$results = New-Object System.Collections.Generic.List[object]
$stamp = Get-Date -Format 'yyyyMMddHHmmss'
$marker = 'SECURITY_' + $stamp
$fixtureUsers = New-Object System.Collections.Generic.List[int]
$fixtureFiles = New-Object System.Collections.Generic.List[int]
$fixtureFilePaths = New-Object System.Collections.Generic.List[string]
$fixtureCommentMarkers = New-Object System.Collections.Generic.List[string]
$probeFile = $null

function Add-Result([string]$id, [string]$status, [string]$detail) {
    $script:results.Add([pscustomobject]@{ id = $id; status = $status; detail = $detail })
}

function Get-Csrf([string]$html) {
    $m = [regex]::Match($html, 'name="csrf_token"\s+value="([^"]+)"')
    if ($m.Success) { return $m.Groups[1].Value }
    $m = [regex]::Match($html, 'meta name="csrf-token" content="([^"]+)"')
    if ($m.Success) { return $m.Groups[1].Value }
    return ''
}

function New-TestSession {
    return New-Object Microsoft.PowerShell.Commands.WebRequestSession
}

function Try-Request {
    param(
        [string]$Uri,
        $Session,
        [string]$Method = 'GET',
        $Body = $null
    )
    $params = @{
        Uri = $Uri
        UseBasicParsing = $true
        TimeoutSec = 30
        MaximumRedirection = 10
    }
    if ($null -ne $Session) { $params.WebSession = $Session }
    if ($Method -ne 'GET') { $params.Method = $Method }
    if ($null -ne $Body) { $params.Body = $Body }

    try {
        $r = Invoke-WebRequest @params
        return [pscustomobject]@{
            ok = $true
            status = [int]$r.StatusCode
            content = $r.Content
            uri = $r.BaseResponse.ResponseUri.AbsoluteUri
            error = ''
        }
    } catch {
        $status = 0
        if ($null -ne $_.Exception.Response) {
            try { $status = [int]$_.Exception.Response.StatusCode } catch {}
        }
        return [pscustomobject]@{
            ok = $false
            status = $status
            content = ''
            uri = $Uri
            error = $_.Exception.Message
        }
    }
}

function Login([string]$email, [string]$password) {
    $session = New-TestSession
    $page = Try-Request ($BaseUrl + '/login.php') $session
    if ($page.status -ne 200) { throw 'No se pudo abrir el formulario de acceso.' }
    $token = Get-Csrf $page.content
    if (-not $token) { throw 'No se encontro token CSRF en el acceso.' }
    $response = Try-Request ($BaseUrl + '/login.php') $session 'POST' @{
        email = $email
        password = $password
        csrf_token = $token
    }
    if ($response.status -ne 200 -or $response.uri -notmatch '(panel_admin|mis_tickets)\.php$') {
        throw 'El acceso de prueba no llego a una pagina autenticada.'
    }
    return [pscustomobject]@{ Session = $session; Response = $response }
}

function Db([string]$sql) {
    $env:MYSQL_PWD = $script:dbPass
    $out = & $script:mysql --host=$script:dbHost --user=$script:dbUser --database=$script:dbName --batch --skip-column-names --execute=$sql 2>$null
    if ($LASTEXITCODE -ne 0) { throw 'Consulta de seguridad fallo.' }
    return (($out | Out-String).Trim())
}

function DbScalar([string]$sql) {
    $value = Db $sql
    if ($value -eq '') { return '' }
    return (($value -split "\r?\n")[0]).Trim()
}

function SqlValue([string]$value) {
    $bytes = [System.Text.Encoding]::UTF8.GetBytes($value)
    $hex = -join ($bytes | ForEach-Object { $_.ToString('X2') })
    return ('CONVERT(0x' + $hex + ' USING utf8mb4) COLLATE utf8mb4_unicode_ci')
}

function New-FixtureFile([string]$fileName, [int]$ticketId, [int]$ownerId, [string]$content) {
    $directory = Join-Path $script:uploadPath ('tickets\' + $ticketId)
    [System.IO.Directory]::CreateDirectory($directory) | Out-Null
    $path = Join-Path $directory $fileName
    [System.IO.File]::WriteAllText($path, $content, (New-Object System.Text.UTF8Encoding($false)))
    $size = [System.Text.Encoding]::UTF8.GetByteCount($content)
    $fileId = [int](DbScalar ("INSERT INTO archivos_ticket (ticket_id, usuario_id, nombre_original, nombre_archivo, tipo, tamano) VALUES ($ticketId, $ownerId, " + (SqlValue 'security.txt') + ", " + (SqlValue $fileName) + ", 'text/plain', $size); SELECT LAST_INSERT_ID();"))
    if ($fileId -le 0) { throw 'No se pudo crear el archivo sintetico.' }
    $script:fixtureFiles.Add($fileId)
    $script:fixtureFilePaths.Add($path)
    return $fileId
}

try {
    $appEnv = @{}
    Get-Content -LiteralPath (Join-Path $app '.env') | ForEach-Object {
        if ($_ -match '^([^#=]+)=(.*)$') { $appEnv[$matches[1]] = $matches[2] }
    }
    if ($appEnv['APP_ENV'] -ne 'testing' -or $appEnv['DB_NAME'] -ne 'helpdesk_v2_dev') {
        throw 'El entorno de seguridad debe apuntar a APP_ENV=testing y helpdesk_v2_dev.'
    }
    if ($BaseUrl -notmatch '^http://127\.0\.0\.1:\d+/?$') {
        throw 'La base URL de seguridad debe ser local.'
    }

    $script:dbHost = $appEnv['DB_HOST']
    $script:dbUser = $appEnv['DB_USER']
    $script:dbPass = $appEnv['DB_PASS']
    $script:dbName = $appEnv['DB_NAME']
    $script:uploadPath = $appEnv['UPLOAD_PATH']

    $users = @{}
    Get-Content -LiteralPath (Join-Path $TestRoot 'secrets\test-users.env') | ForEach-Object {
        if ($_ -match '^([^#=]+)=(.*)$') { $users[$matches[1]] = $matches[2] }
    }

    $admin = Login $users['ADMIN_EMAIL'] $users['ADMIN_PASSWORD']
    $support = Login $users['SUPPORT_EMAIL'] $users['SUPPORT_PASSWORD']
    $client = Login $users['CLIENT_EMAIL'] $users['CLIENT_PASSWORD']
    Add-Result 'sec_login_sesiones' 'PASS' 'Sesiones sinteticas de administrador, soporte y cliente iniciadas.'

    $adminId = [int](DbScalar ('SELECT id FROM usuarios WHERE email = ' + (SqlValue $users['ADMIN_EMAIL'])))
    $supportId = [int](DbScalar ('SELECT id FROM usuarios WHERE email = ' + (SqlValue $users['SUPPORT_EMAIL'])))
    $clientId = [int](DbScalar ('SELECT id FROM usuarios WHERE email = ' + (SqlValue $users['CLIENT_EMAIL'])))
    if ($adminId -le 0 -or $supportId -le 0 -or $clientId -le 0) {
        throw 'No se pudieron resolver los identificadores sinteticos.'
    }

    try {
        $protectedPaths = @(
            '/zmx',
            '/zmx-1.0.1-linux-x86_64.tar.gz',
            '/.ftpquota',
            '/menu_test.html',
            '/database.sql',
            '/migrate.php',
            '/.env',
            '/includes/config.php',
            '/helpers/mailer.php',
            '/docs/',
            '/tests/',
            '/scripts/',
            '/vendor/composer.json',
            '/storage/',
            '/uploads/',
            '/backups/'
        )
        $badPaths = @()
        foreach ($path in $protectedPaths) {
            $response = Try-Request ($BaseUrl + $path) $null
            if ($response.status -notin @(403, 404)) { $badPaths += $path }
        }
        if ($badPaths.Count -eq 0) {
            Add-Result 'sec_rutas_privadas' 'PASS' 'Artefactos, configuracion y directorios privados no se sirvieron por HTTP.'
        } else {
            Add-Result 'sec_rutas_privadas' 'FAIL' 'Una o mas rutas privadas no respondieron 403/404.'
        }
    } catch {
        Add-Result 'sec_rutas_privadas' 'FAIL' 'No se pudo completar la comprobacion de rutas privadas.'
    }

    try {
        $directoryPaths = @('/admin/', '/assets/', '/uploads/', '/storage/')
        $badDirectories = @()
        foreach ($path in $directoryPaths) {
            $response = Try-Request ($BaseUrl + $path) $null
            if ($response.status -eq 200 -or $response.content -match 'Index of') { $badDirectories += $path }
        }
        if ($badDirectories.Count -eq 0) {
            Add-Result 'sec_listados' 'PASS' 'Los directorios no expusieron listados.'
        } else {
            Add-Result 'sec_listados' 'FAIL' 'Uno o mas directorios expusieron un listado.'
        }
    } catch {
        Add-Result 'sec_listados' 'FAIL' 'No se pudo completar la comprobacion de listados.'
    }

    try {
        $css = Try-Request ($BaseUrl + '/assets/css/style.css') $null
        $login = Try-Request ($BaseUrl + '/login.php') $null
        if ($css.status -eq 200 -and $login.status -eq 200) {
            Add-Result 'sec_assets_publicos' 'PASS' 'Los recursos publicos necesarios siguen disponibles.'
        } else {
            Add-Result 'sec_assets_publicos' 'FAIL' 'Un recurso publico necesario dejo de estar disponible.'
        }
    } catch {
        Add-Result 'sec_assets_publicos' 'FAIL' 'No se pudo comprobar la disponibilidad de recursos publicos.'
    }

    try {
        $probeMarker = 'SECURITY_ERROR_PROBE_' + $stamp
        $probeFile = Join-Path $app ('sec_error_' + $stamp + '.php')
        $probeSource = "<?php`r`nrequire_once __DIR__ . '/includes/auth_check.php';`r`nerror_log('$probeMarker');`r`nthrow new RuntimeException('INTERNAL_$probeMarker');`r`n"
        [System.IO.File]::WriteAllText($probeFile, $probeSource, (New-Object System.Text.UTF8Encoding($false)))
        $response = Try-Request ($BaseUrl + '/sec_error_' + $stamp + '.php') $null
        $leak = $response.content -match [regex]::Escape($probeMarker) -or
            $response.content -match 'RuntimeException|Stack trace|\.php on line|SQLSTATE|C:\\xampp'
        $logFile = Join-Path $appEnv['TEST_LOG_PATH'] 'php-error.log'
        if (-not (Test-Path -LiteralPath $logFile)) {
            $logFile = Join-Path $TestRoot 'storage\logs\php-error.log'
        }
        $logged = (Test-Path -LiteralPath $logFile) -and (Select-String -LiteralPath $logFile -Pattern $probeMarker -Quiet)
        if ($response.status -eq 500 -and -not $leak -and $logged) {
            Add-Result 'sec_errores_internos' 'PASS' 'El error interno respondio 500 sin trazas y quedo registrado en el log aislado.'
        } else {
            Add-Result 'sec_errores_internos' 'FAIL' 'El error interno no cumplio ocultamiento, estatus o registro esperado.'
        }
    } catch {
        Add-Result 'sec_errores_internos' 'FAIL' 'No se pudo completar la prueba de errores internos.'
    }

    try {
        $payloads = @(
            ('<img src=x onerror=alert(' + $marker + ')>'),
            ('" autofocus onfocus="alert(' + $marker + ')"'),
            ("O'Brien & <script>alert('$marker')</script>")
        )
        foreach ($index in 0..($payloads.Count - 1)) {
            $email = 'sec.xss.' + $stamp + '.' + $index + '@example.invalid'
            $id = [int](DbScalar ('INSERT INTO usuarios (nombre, email, password, rol, activo) SELECT ' + (SqlValue $payloads[$index]) + ', ' + (SqlValue $email) + ', password, ''cliente'', 1 FROM usuarios WHERE id = ' + $clientId + ' LIMIT 1; SELECT LAST_INSERT_ID();'))
            if ($id -le 0) { throw 'No se pudo crear el usuario especial de prueba.' }
            $fixtureUsers.Add($id)
        }

        $page = Try-Request ($BaseUrl + '/admin/usuarios.php') $admin.Session
        $dataConfirmCount = ([regex]::Matches($page.content, 'data-confirm="')).Count
        $unsafeAttribute = @([regex]::Matches($page.content, 'data-confirm="([^"]*)"') | Where-Object {
            $_.Groups[1].Value -match '[<>]'
        })
        $rawPayload = $false
        foreach ($payload in $payloads) {
            if ($page.content.Contains($payload)) { $rawPayload = $true }
        }
        $inlineHandler = $page.content -match 'onsubmit\s*='
        $encodedQuotes = $page.content -match '&quot;' -and $page.content -match '&#039;'
        if ($page.status -eq 200 -and $dataConfirmCount -ge $payloads.Count -and -not $rawPayload -and -not $inlineHandler -and $unsafeAttribute.Count -eq 0 -and $encodedQuotes) {
            Add-Result 'sec_xss_almacenado' 'PASS' 'Los nombres sinteticos especiales se escaparon y la confirmacion usa data-confirm sin JavaScript inline.'
        } else {
            Add-Result 'sec_xss_almacenado' 'FAIL' 'La salida de usuarios no cumplio el escape y la confirmacion segura esperados.'
        }
    } catch {
        Add-Result 'sec_xss_almacenado' 'FAIL' 'No se pudo completar la prueba de XSS almacenado.'
    }

    try {
        $ownTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id = $clientId ORDER BY id DESC LIMIT 1"))
        $otherTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id <> $clientId ORDER BY id ASC LIMIT 1"))
        if ($ownTicket -le 0 -or $otherTicket -le 0) { throw 'No hay tickets sinteticos suficientes.' }

        $otherPoll = Try-Request ($BaseUrl + '/ajax_ticket_polling.php?id=' + $otherTicket) $client.Session
        $otherPresence = Try-Request ($BaseUrl + '/ajax_presencia.php?id=' + $otherTicket) $client.Session
        $otherPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $otherTicket) $client.Session
        if ($otherPoll.status -eq 403 -and $otherPresence.status -eq 403 -and $otherPage.uri -notmatch 'ver_ticket\.php') {
            Add-Result 'sec_ticket_ajeno' 'PASS' 'El cliente no pudo consultar ni abrir un ticket ajeno.'
        } else {
            Add-Result 'sec_ticket_ajeno' 'FAIL' 'El cliente obtuvo acceso a un ticket ajeno.'
        }

        $ownPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $ownTicket) $client.Session
        $csrf = Get-Csrf $ownPage.content
        $deniedMarker = $marker + '_DENIED'
        $before = [int](DbScalar ("SELECT COUNT(*) FROM comentarios_ticket WHERE mensaje LIKE '%$deniedMarker%'"))
        $post = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $otherTicket) $client.Session 'POST' @{
            accion = 'comentar'
            mensaje = '<p>' + $deniedMarker + '</p>'
            csrf_token = $csrf
        }
        $after = [int](DbScalar ("SELECT COUNT(*) FROM comentarios_ticket WHERE mensaje LIKE '%$deniedMarker%'"))
        if ($after -eq $before) {
            Add-Result 'sec_comentario_ajeno' 'PASS' 'El cliente no pudo escribir un comentario en un ticket ajeno.'
        } else {
            Add-Result 'sec_comentario_ajeno' 'FAIL' 'El cliente pudo escribir en un ticket ajeno.'
        }

        $internalMarker = $marker + '_INTERNAL'
        Db ("INSERT INTO comentarios_ticket (ticket_id, usuario_id, mensaje, es_interna) VALUES ($ownTicket, $supportId, " + (SqlValue ('<p>' + $internalMarker + '</p>')) + ", 1)") | Out-Null
        $fixtureCommentMarkers.Add($internalMarker)
        $clientPoll = Try-Request ($BaseUrl + '/ajax_ticket_polling.php?id=' + $ownTicket) $client.Session
        $supportPoll = Try-Request ($BaseUrl + '/ajax_ticket_polling.php?id=' + $ownTicket) $support.Session
        if ($clientPoll.status -eq 200 -and -not $clientPoll.content.Contains($internalMarker) -and
            $supportPoll.status -eq 200 -and $supportPoll.content.Contains($internalMarker)) {
            Add-Result 'sec_nota_interna' 'PASS' 'La nota interna quedo oculta al cliente y visible para soporte.'
        } else {
            Add-Result 'sec_nota_interna' 'FAIL' 'La nota interna no respeto la separacion por rol.'
        }

        $otherOwner = [int](DbScalar ("SELECT creador_id FROM tickets WHERE id = $otherTicket"))
        $otherFileName = 'sec_' + $stamp + '_other.txt'
        $ownFileName = 'sec_' + $stamp + '_own.txt'
        $otherFileId = New-FixtureFile $otherFileName $otherTicket $otherOwner ('SECURITY_FILE_' + $stamp)
        $ownFileId = New-FixtureFile $ownFileName $ownTicket $clientId ('SECURITY_FILE_OWN_' + $stamp)
        $otherDownload = Try-Request ($BaseUrl + '/descargar_archivo.php?id=' + $otherFileId) $client.Session
        $adminDownload = Try-Request ($BaseUrl + '/descargar_archivo.php?id=' + $otherFileId) $admin.Session
        $ownDownload = Try-Request ($BaseUrl + '/descargar_archivo.php?id=' + $ownFileId) $client.Session
        if ($otherDownload.status -eq 403 -and $adminDownload.status -eq 200 -and $ownDownload.status -eq 200) {
            Add-Result 'sec_archivo_ajeno' 'PASS' 'El archivo ajeno respondio 403 al cliente y 200 al staff; el archivo propio siguio accesible.'
        } else {
            Add-Result 'sec_archivo_ajeno' 'FAIL' 'La autorizacion de descarga de archivos no se comporto como se esperaba.'
        }

        $taskId = [int](DbScalar ('SELECT id FROM tareas ORDER BY id DESC LIMIT 1'))
        if ($taskId -le 0) { throw 'No hay tareas sinteticas.' }
        $clientTask = Try-Request ($BaseUrl + '/tarea_ver.php?id=' + $taskId) $client.Session
        $supportTask = Try-Request ($BaseUrl + '/tarea_ver.php?id=' + $taskId) $support.Session
        if ($clientTask.uri -notmatch 'tarea_ver\.php' -and $supportTask.status -eq 200) {
            Add-Result 'sec_tarea_ajena' 'PASS' 'El cliente no pudo abrir la tarea y soporte si pudo.'
        } else {
            Add-Result 'sec_tarea_ajena' 'FAIL' 'La tarea no respeto la autorizacion por rol.'
        }

        $clientAdmin = Try-Request ($BaseUrl + '/admin/usuarios.php') $client.Session
        if ($clientAdmin.uri -notmatch 'admin/usuarios\.php' -and $clientAdmin.content -notmatch 'Gestion de cuentas') {
            Add-Result 'sec_admin_cliente' 'PASS' 'El cliente fue redirigido fuera de la administracion de usuarios.'
        } else {
            Add-Result 'sec_admin_cliente' 'FAIL' 'El cliente pudo abrir la administracion de usuarios.'
        }
    } catch {
        foreach ($id in @('sec_ticket_ajeno', 'sec_comentario_ajeno', 'sec_nota_interna', 'sec_archivo_ajeno', 'sec_tarea_ajena', 'sec_admin_cliente')) {
            if (-not ($script:results | Where-Object { $_.id -eq $id })) {
                Add-Result $id 'FAIL' 'No se pudo completar la prueba de autorizacion.'
            }
        }
    }
} catch {
    Add-Result 'sec_setup' 'FAIL' ('No se pudo preparar el entorno de seguridad aislado: ' + $_.Exception.Message)
} finally {
    try {
        if ($null -ne $probeFile -and (Test-Path -LiteralPath $probeFile)) {
            Remove-Item -LiteralPath $probeFile -Force
        }
        foreach ($commentMarker in $fixtureCommentMarkers) {
            if ($commentMarker -match '^[A-Za-z0-9_]+$') {
                Db ("DELETE FROM comentarios_ticket WHERE mensaje LIKE '%$commentMarker%'") | Out-Null
            }
        }
        Db ("DELETE FROM comentarios_ticket WHERE mensaje LIKE '%" + $marker + "_DENIED%'") | Out-Null
        foreach ($fileId in $fixtureFiles) {
            Db ("DELETE FROM archivos_ticket WHERE id = $fileId") | Out-Null
        }
        foreach ($filePath in $fixtureFilePaths) {
            if (Test-Path -LiteralPath $filePath) { Remove-Item -LiteralPath $filePath -Force }
        }
        foreach ($userId in $fixtureUsers) {
            Db ("DELETE FROM usuarios WHERE id = $userId") | Out-Null
        }
        Db ("DELETE FROM usuarios WHERE email LIKE 'sec.xss." + $stamp + ".%@example.invalid'") | Out-Null
    } catch {}
}

$expectedIds = @(
    'sec_login_sesiones',
    'sec_rutas_privadas',
    'sec_listados',
    'sec_assets_publicos',
    'sec_errores_internos',
    'sec_xss_almacenado',
    'sec_ticket_ajeno',
    'sec_comentario_ajeno',
    'sec_nota_interna',
    'sec_archivo_ajeno',
    'sec_tarea_ajena',
    'sec_admin_cliente'
)

$resultPath = Join-Path $TestRoot 'tests\security-results.json'
$results | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $resultPath -Encoding UTF8
$results | Format-Table -AutoSize

$actualIds = @($results | ForEach-Object { $_.id })
$missing = @($expectedIds | Where-Object { $actualIds -notcontains $_ })
$unexpected = @($actualIds | Where-Object { $expectedIds -notcontains $_ })
$failed = @($results | Where-Object { $_.status -ne 'PASS' })
if ($missing.Count -gt 0 -or $unexpected.Count -gt 0 -or $failed.Count -gt 0) {
    throw ('Seguridad fuera de la linea base: faltan=' + $missing.Count + ' inesperados=' + $unexpected.Count + ' no_pass=' + $failed.Count)
}

Write-Output ('SECURITY_REGRESSION_OK tests=' + $results.Count + ' results=' + $resultPath)
