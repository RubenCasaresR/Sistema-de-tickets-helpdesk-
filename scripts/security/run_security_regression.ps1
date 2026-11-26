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
$fixtureTickets = New-Object System.Collections.Generic.List[int]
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
        $Body = $null,
        $Headers = $null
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
    if ($null -ne $Headers) { $params.Headers = $Headers }

    try {
        $r = Invoke-WebRequest @params
        return [pscustomobject]@{
            ok = $true
            status = [int]$r.StatusCode
            content = $r.Content
            headers = $r.Headers
            uri = $r.BaseResponse.ResponseUri.AbsoluteUri
            error = ''
        }
    } catch {
        $status = 0
        $errorContent = ''
        $errorHeaders = @{}
        if ($null -ne $_.Exception.Response) {
            try { $status = [int]$_.Exception.Response.StatusCode } catch {}
            try { $errorHeaders = $_.Exception.Response.Headers } catch {}
            try {
                $stream = $_.Exception.Response.GetResponseStream()
                if ($null -ne $stream) {
                    $reader = New-Object System.IO.StreamReader($stream)
                    $errorContent = $reader.ReadToEnd()
                    $reader.Dispose()
                    $stream.Dispose()
                }
            } catch {}
        }
        return [pscustomobject]@{
            ok = $false
            status = $status
            content = $errorContent
            headers = $errorHeaders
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

function New-FixtureUser([string]$tag) {
    $email = 'sec.session.' + $script:stamp + '.' + $tag + '@example.invalid'
    $name = 'Fixture Sesion ' + $tag
    $id = [int](DbScalar ('INSERT INTO usuarios (nombre, email, password, rol, activo) SELECT ' + (SqlValue $name) + ', ' + (SqlValue $email) + ', password, ''cliente'', 1 FROM usuarios WHERE id = ' + $script:clientId + ' LIMIT 1; SELECT LAST_INSERT_ID();'))
    if ($id -le 0) { throw 'No se pudo crear el usuario de sesion.' }
    $script:fixtureUsers.Add($id)
    return [pscustomobject]@{ id = $id; email = $email; nombre = $name }
}

function New-FixtureTicket([string]$tag, [int]$creatorId, [string]$estado = 'abierto') {
    $title = 'Fixture ' + $tag + ' ' + $script:stamp
    $id = [int](DbScalar ('INSERT INTO tickets (titulo, descripcion, estado, prioridad, creador_id) VALUES (' +
        (SqlValue $title) + ', ' + (SqlValue ('Ticket sintetico ' + $tag)) + ', ' + (SqlValue $estado) + ", 'media', $creatorId); SELECT LAST_INSERT_ID();"))
    if ($id -le 0) { throw 'No se pudo crear el ticket sintetico.' }
    $script:fixtureTickets.Add($id)
    return $id
}

function New-FixtureComment([int]$ticketId, [int]$authorId, [string]$text, [int]$interna = 0) {
    $id = [int](DbScalar ('INSERT INTO comentarios_ticket (ticket_id, usuario_id, mensaje, es_interna) VALUES (' +
        $ticketId + ', ' + $authorId + ', ' + (SqlValue ('<p>' + $text + '</p>')) + ', ' + $interna + '); SELECT LAST_INSERT_ID();'))
    if ($id -le 0) { throw 'No se pudo crear el comentario sintetico.' }
    return $id
}

function New-TestZip([string]$path, [hashtable]$entries) {
    $stream = [System.IO.File]::Open($path, [System.IO.FileMode]::Create)
    $archive = New-Object System.IO.Compression.ZipArchive($stream, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($name in $entries.Keys) {
            $entry = $archive.CreateEntry([string]$name)
            $writer = New-Object System.IO.StreamWriter($entry.Open(), (New-Object System.Text.UTF8Encoding($false)))
            try { $writer.Write([string]$entries[$name]) } finally { $writer.Dispose() }
        }
    } finally {
        $archive.Dispose()
        $stream.Dispose()
    }
}

function Get-CookieHeader($Session) {
    $cookies = $Session.Cookies.GetCookies([uri]$BaseUrl)
    return (($cookies | ForEach-Object { $_.Name + '=' + $_.Value }) -join '; ')
}

function Get-HeaderValue($Headers, [string]$Name) {
    if ($null -eq $Headers) { return '' }
    $value = $null
    try { $value = $Headers[$Name] } catch { return '' }
    if ($null -eq $value) { return '' }
    return (($value | ForEach-Object { [string]$_ }) -join '; ')
}

function Remove-UploadedFixture([int]$TicketId, [string]$OriginalName) {
    $row = DbScalar ('SELECT CONCAT_WS(''|'', id, nombre_archivo) FROM archivos_ticket WHERE ticket_id = ' + $TicketId + ' AND nombre_original = ' + (SqlValue $OriginalName) + ' ORDER BY id DESC LIMIT 1')
    if ($row -eq '') { return }
    $parts = $row -split '\|', 2
    if ($parts.Count -eq 2) {
        $path = Join-Path $script:uploadPath ('tickets\' + $TicketId + '\' + $parts[1])
        if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force }
        Db ('DELETE FROM archivos_ticket WHERE id = ' + [int]$parts[0]) | Out-Null
    }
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
    $script:stamp = $stamp
    $script:clientId = $clientId
    $script:supportId = $supportId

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

    try {
        $anon = Try-Request ($BaseUrl + '/login.php') $null
        $auth = Try-Request ($BaseUrl + '/mis_tickets.php') $client.Session
        $csp = Get-HeaderValue $anon.headers 'Content-Security-Policy'
        $authCsp = Get-HeaderValue $auth.headers 'Content-Security-Policy'
        $contentType = Get-HeaderValue $anon.headers 'X-Content-Type-Options'
        $frame = Get-HeaderValue $anon.headers 'X-Frame-Options'
        $referrer = Get-HeaderValue $anon.headers 'Referrer-Policy'
        $permissions = Get-HeaderValue $anon.headers 'Permissions-Policy'
        $cache = Get-HeaderValue $anon.headers 'Cache-Control'
        $ok = $anon.status -eq 200 -and $auth.status -eq 200 -and
            $contentType -match 'nosniff' -and $frame -match 'DENY' -and
            $referrer -match 'no-referrer' -and $permissions -match 'camera=\(\)' -and
            $cache -match 'no-store' -and $csp -match "frame-ancestors 'none'" -and
            $csp -match "base-uri 'self'" -and $csp -match "object-src 'none'" -and
            $authCsp -match "frame-ancestors 'none'"
        if ($ok) {
            Add-Result 'sec_cabeceras' 'PASS' 'Las respuestas publicas y autenticadas aplicaron cabeceras y CSP restrictivas.'
        } else {
            Add-Result 'sec_cabeceras' 'FAIL' 'Faltaron cabeceras de seguridad o directivas CSP esperadas.'
        }
    } catch {
        Add-Result 'sec_cabeceras' 'FAIL' 'No se pudieron comprobar las cabeceras de seguridad.'
    }

    try {
        $loginPage = Try-Request ($BaseUrl + '/login.php') (New-TestSession)
        $cookie = Get-HeaderValue $loginPage.headers 'Set-Cookie'
        $ok = $loginPage.status -eq 200 -and $cookie -match 'HELPDESK_TEST_SESSID=' -and
            $cookie -match '(?i)HttpOnly' -and $cookie -match '(?i)SameSite=Strict' -and
            $cookie -match '(?i)Path=/' -and $cookie -notmatch '(?i);\s*Secure'
        if ($ok) {
            Add-Result 'sec_cookie' 'PASS' 'La cookie de sesion se emitio HttpOnly, SameSite=Strict y sin Secure en HTTP local.'
        } else {
            Add-Result 'sec_cookie' 'FAIL' 'La cookie de sesion no tuvo los atributos esperados.'
        }
    } catch {
        Add-Result 'sec_cookie' 'FAIL' 'No se pudo comprobar la cookie de sesion.'
    }

    try {
        $fixture = New-FixtureUser 'password'
        $target = Login $fixture.email $users['CLIENT_PASSWORD']
        $edit = Try-Request ($BaseUrl + '/admin/usuario_editar.php?id=' + $fixture.id) $admin.Session
        $csrf = Get-Csrf $edit.content
        if ($edit.status -ne 200 -or $csrf -eq '') { throw 'No se pudo abrir la edicion del usuario fixture.' }
        $newPassword = 'Sesion0D!' + $stamp + 'Aa'
        $post = Try-Request ($BaseUrl + '/admin/usuario_editar.php?id=' + $fixture.id) $admin.Session 'POST' @{
            csrf_token = $csrf
            nombre = $fixture.nombre
            email = $fixture.email
            rol = 'cliente'
            password = $newPassword
        }
        $after = Try-Request ($BaseUrl + '/mis_tickets.php') $target.Session
        $token = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixture.id)
        if ($post.ok -and $post.status -eq 200 -and $after.uri -match 'login\.php' -and $token -eq 'NULL') {
            Add-Result 'sec_sesion_password' 'PASS' 'El cambio administrativo de contrasena invalido la sesion vigente del usuario.'
        } else {
            Add-Result 'sec_sesion_password' 'FAIL' 'La sesion del usuario sobrevivio al cambio administrativo de contrasena.'
        }
    } catch {
        Add-Result 'sec_sesion_password' 'FAIL' 'No se pudo comprobar la invalidacion por cambio de contrasena.'
    }

    try {
        $fixture = New-FixtureUser 'role'
        $target = Login $fixture.email $users['CLIENT_PASSWORD']
        $edit = Try-Request ($BaseUrl + '/admin/usuario_editar.php?id=' + $fixture.id) $admin.Session
        $csrf = Get-Csrf $edit.content
        if ($edit.status -ne 200 -or $csrf -eq '') { throw 'No se pudo abrir la edicion del usuario fixture.' }
        $post = Try-Request ($BaseUrl + '/admin/usuario_editar.php?id=' + $fixture.id) $admin.Session 'POST' @{
            csrf_token = $csrf
            nombre = $fixture.nombre
            email = $fixture.email
            rol = 'soporte'
            password = ''
        }
        $after = Try-Request ($BaseUrl + '/mis_tickets.php') $target.Session
        $token = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixture.id)
        if ($post.ok -and $post.status -eq 200 -and $after.uri -match 'login\.php' -and $token -eq 'NULL') {
            Add-Result 'sec_sesion_rol' 'PASS' 'El cambio administrativo de rol invalido la sesion vigente del usuario.'
        } else {
            Add-Result 'sec_sesion_rol' 'FAIL' 'La sesion del usuario sobrevivio al cambio administrativo de rol.'
        }
    } catch {
        Add-Result 'sec_sesion_rol' 'FAIL' 'No se pudo comprobar la invalidacion por cambio de rol.'
    }

    try {
        $fixture = New-FixtureUser 'state'
        $target = Login $fixture.email $users['CLIENT_PASSWORD']
        $page = Try-Request ($BaseUrl + '/admin/usuarios.php') $admin.Session
        $csrf = Get-Csrf $page.content
        if ($page.status -ne 200 -or $csrf -eq '') { throw 'No se pudo abrir la gestion de usuarios.' }
        $post = Try-Request ($BaseUrl + '/admin/usuarios.php') $admin.Session 'POST' @{
            csrf_token = $csrf
            desactivar_id = $fixture.id
        }
        $after = Try-Request ($BaseUrl + '/mis_tickets.php') $target.Session
        $token = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixture.id)
        $activo = DbScalar ('SELECT activo FROM usuarios WHERE id = ' + $fixture.id)
        if ($post.ok -and $post.status -eq 200 -and $after.uri -match 'login\.php' -and $token -eq 'NULL' -and $activo -eq '0') {
            Add-Result 'sec_sesion_estado' 'PASS' 'La desactivacion invalido la sesion y el estado de la cuenta.'
        } else {
            Add-Result 'sec_sesion_estado' 'FAIL' 'La sesion o el estado no se invalidaron al desactivar la cuenta.'
        }
    } catch {
        Add-Result 'sec_sesion_estado' 'FAIL' 'No se pudo comprobar la invalidacion por desactivacion.'
    }

    try {
        $fixture = New-FixtureUser 'logout'
        $target = Login $fixture.email $users['CLIENT_PASSWORD']
        $before = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixture.id)
        $logout = Try-Request ($BaseUrl + '/logout.php') $target.Session
        $after = Try-Request ($BaseUrl + '/mis_tickets.php') $target.Session
        $token = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixture.id)
        if ($logout.ok -and $before -ne 'NULL' -and $after.uri -match 'login\.php' -and $token -eq 'NULL') {
            Add-Result 'sec_logout' 'PASS' 'El cierre de sesion limpio el token y la sesion dejo de acceder a paginas protegidas.'
        } else {
            Add-Result 'sec_logout' 'FAIL' 'El cierre de sesion no invalido completamente el acceso.'
        }
    } catch {
        Add-Result 'sec_logout' 'FAIL' 'No se pudo comprobar el cierre de sesion.'
    }

    try {
        $sso = Try-Request ($BaseUrl + '/login.php?sso=' + ('A' * 800)) $null
        $ok = $sso.status -eq 200 -and $sso.content -match 'name="password"' -and $sso.content -notmatch 'Cerrar Sesion|Cerrar sesi'
        if ($ok) {
            Add-Result 'sec_sso_invalido' 'PASS' 'Un token SSO invalido no autentico y mantuvo el formulario local.'
        } else {
            Add-Result 'sec_sso_invalido' 'FAIL' 'Un token SSO invalido produjo una autenticacion o redireccion inesperada.'
        }
    } catch {
        Add-Result 'sec_sso_invalido' 'FAIL' 'No se pudo comprobar el rechazo de SSO invalido.'
    }

    $uploadTmp = New-Object System.Collections.Generic.List[string]
    try {
        $ownTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id = $clientId ORDER BY id DESC LIMIT 1"))
        $otherTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id <> $clientId ORDER BY id ASC LIMIT 1"))
        if ($ownTicket -le 0 -or $otherTicket -le 0) { throw 'No hay tickets sinteticos para subidas.' }
        $page = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $ownTicket) $client.Session
        $csrf = Get-Csrf $page.content
        if ($page.status -ne 200 -or $csrf -eq '') { throw 'No se pudo preparar la subida de prueba.' }
        $cookie = Get-CookieHeader $client.Session
        $curl = (Get-Command curl.exe -ErrorAction SilentlyContinue).Source
        if (-not $curl) { throw 'No se encontro curl.exe.' }
        $tmpDir = Join-Path $TestRoot 'tests\tmp'
        [System.IO.Directory]::CreateDirectory($tmpDir) | Out-Null
        $phpName = 'sec_upload_' + $stamp + '.php'
        $jpgName = 'sec_upload_' + $stamp + '.jpg'
        $txtName = 'sec_upload_' + $stamp + '.txt'
        $phpPath = Join-Path $tmpDir $phpName
        $jpgPath = Join-Path $tmpDir $jpgName
        $txtPath = Join-Path $tmpDir $txtName
        [System.IO.File]::WriteAllText($phpPath, '<?php echo 1;', (New-Object System.Text.UTF8Encoding($false)))
        [System.IO.File]::WriteAllText($jpgPath, '<?php echo "SEC"; ?>', (New-Object System.Text.UTF8Encoding($false)))
        [System.IO.File]::WriteAllText($txtPath, 'SECURITY_UPLOAD_' + $stamp, (New-Object System.Text.UTF8Encoding($false)))
        $uploadTmp.Add($phpPath); $uploadTmp.Add($jpgPath); $uploadTmp.Add($txtPath)
        $outPhp = Join-Path $tmpDir ('out_' + $stamp + '_php.txt')
        $outJpg = Join-Path $tmpDir ('out_' + $stamp + '_jpg.txt')
        $outTxt = Join-Path $tmpDir ('out_' + $stamp + '_txt.txt')
        $uploadTmp.Add($outPhp); $uploadTmp.Add($outJpg); $uploadTmp.Add($outTxt)
        $urlUpload = $BaseUrl + '/subir_archivo.php'
        $statusPhp = (& $curl -s -o $outPhp -w '%{http_code}' -b $cookie -F "csrf_token=$csrf" -F "ticket_id=$ownTicket" -F "archivo=@$($phpPath -replace '\\','/');type=text/plain" $urlUpload).Trim()
        $statusJpg = (& $curl -s -o $outJpg -w '%{http_code}' -b $cookie -F "csrf_token=$csrf" -F "ticket_id=$ownTicket" -F "archivo=@$($jpgPath -replace '\\','/');type=image/jpeg" $urlUpload).Trim()
        $statusTxt = (& $curl -s -o $outTxt -w '%{http_code}' -b $cookie -F "csrf_token=$csrf" -F "ticket_id=$otherTicket" -F "archivo=@$($txtPath -replace '\\','/');type=text/plain" $urlUpload).Trim()
        $countPhp = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $ownTicket + ' AND nombre_original = ' + (SqlValue $phpName)))
        $countJpg = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $ownTicket + ' AND nombre_original = ' + (SqlValue $jpgName)))
        $countTxt = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $otherTicket + ' AND nombre_original = ' + (SqlValue $txtName)))
        Remove-UploadedFixture $ownTicket $phpName
        Remove-UploadedFixture $ownTicket $jpgName
        Remove-UploadedFixture $otherTicket $txtName
        if ($statusPhp -eq '400' -and $statusJpg -eq '400' -and $statusTxt -eq '403' -and $countPhp -eq 0 -and $countJpg -eq 0 -and $countTxt -eq 0) {
            Add-Result 'sec_upload_invalido' 'PASS' 'Se rechazaron extensiones ejecutables, contenido PHP disfrazado y subidas a tickets ajenos.'
        } else {
            Add-Result 'sec_upload_invalido' 'FAIL' 'La validacion de subida o el alcance del ticket no se aplicaron.'
        }
    } catch {
        Add-Result 'sec_upload_invalido' 'FAIL' 'No se pudo completar la prueba de subida de archivos.'
    } finally {
        foreach ($path in $uploadTmp) {
            if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue }
        }
    }

    try {
        $closedTicket = New-FixtureTicket 'closed' $clientId 'cerrado'
        $closedPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $closedTicket) $client.Session
        $closedCsrf = Get-Csrf $closedPage.content
        if ($closedPage.status -ne 200 -or $closedCsrf -eq '') { throw 'No se pudo abrir el ticket cerrado.' }

        $commentMarker = 'SECURITY_CLOSED_COMMENT_' + $stamp
        $beforeComments = [int](DbScalar ("SELECT COUNT(*) FROM comentarios_ticket WHERE mensaje LIKE '%$commentMarker%'"))
        $nonAjax = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $closedTicket) $client.Session 'POST' @{
            accion = 'comentar'
            mensaje = '<p>' + $commentMarker + '</p>'
            csrf_token = $closedCsrf
        }
        $ajax = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $closedTicket) $client.Session 'POST' @{
            accion = 'comentar'
            mensaje = '<p>' + $commentMarker + '</p>'
            csrf_token = $closedCsrf
        } @{ 'X-Requested-With' = 'XMLHttpRequest' }
        $afterComments = [int](DbScalar ("SELECT COUNT(*) FROM comentarios_ticket WHERE mensaje LIKE '%$commentMarker%'"))

        $closedTmp = Join-Path $TestRoot 'tests\tmp'
        [System.IO.Directory]::CreateDirectory($closedTmp) | Out-Null
        $closedFileName = 'sec_closed_' + $stamp + '.txt'
        $closedFilePath = Join-Path $closedTmp $closedFileName
        $closedOut = Join-Path $closedTmp ('out_closed_' + $stamp + '.txt')
        [System.IO.File]::WriteAllText($closedFilePath, 'SECURITY_CLOSED_' + $stamp, (New-Object System.Text.UTF8Encoding($false)))
        $curl = (Get-Command curl.exe -ErrorAction SilentlyContinue).Source
        if (-not $curl) { throw 'No se encontro curl.exe.' }
        $closedCookie = Get-CookieHeader $client.Session
        $uploadStatus = (& $curl -s -o $closedOut -w '%{http_code}' -b $closedCookie -F "csrf_token=$closedCsrf" -F "ticket_id=$closedTicket" -F "archivo=@$($closedFilePath -replace '\\','/');type=text/plain" ($BaseUrl + '/subir_archivo.php')).Trim()
        $uploadedRows = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $closedTicket + ' AND nombre_original = ' + (SqlValue $closedFileName)))

        $closedFileId = New-FixtureFile ('sec_closed_delete_' + $stamp + '.txt') $closedTicket $clientId ('SECURITY_CLOSED_DELETE_' + $stamp)
        $deleteBody = @{ id = $closedFileId; csrf_token = $closedCsrf } | ConvertTo-Json -Compress
        $deleteResponse = Try-Request ($BaseUrl + '/eliminar_archivo.php') $client.Session 'POST' $deleteBody
        $deleteRemaining = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE id = ' + $closedFileId))

        $closedCommentId = New-FixtureComment $closedTicket $clientId ('SECURITY_CLOSED_SPLIT_' + $stamp)
        $supportPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $closedTicket) $support.Session
        $supportCsrf = Get-Csrf $supportPage.content
        $splitResponse = Try-Request ($BaseUrl + '/ajax_split_ticket.php') $support.Session 'POST' @{
            comentario_id = $closedCommentId
            ticket_id = $closedTicket
            csrf_token = $supportCsrf
        }
        $splitRows = [int](DbScalar ('SELECT COUNT(*) FROM ticket_split WHERE comentario_id = ' + $closedCommentId))

        foreach ($path in @($closedFilePath, $closedOut)) {
            if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force -ErrorAction SilentlyContinue }
        }

        $uiBlocked = $closedPage.content -match 'no admite nuevos comentarios' -and
            $closedPage.content -match 'no admite nuevos archivos' -and
            $closedPage.content -notmatch 'id="formComentario"' -and
            $closedPage.content -notmatch 'class="drop-zone"' -and
            $closedPage.content -notmatch 'class="btn btn-outline btn-sm split-ticket-btn"'
        $ok = $uiBlocked -and
            $nonAjax.status -eq 409 -and $nonAjax.content -match 'No se pueden agregar comentarios a un ticket cerrado' -and
            $ajax.status -eq 409 -and $ajax.content -match 'No se pueden agregar comentarios a un ticket cerrado' -and
            $afterComments -eq $beforeComments -and
            $uploadStatus -eq '409' -and $uploadedRows -eq 0 -and
            $deleteResponse.status -eq 409 -and $deleteResponse.content -match 'El ticket esta cerrado y no admite cambios en sus archivos' -and $deleteRemaining -eq 1 -and
            $splitResponse.status -eq 409 -and $splitResponse.content -match 'No se puede dividir un ticket cerrado' -and $splitRows -eq 0
        if ($ok) {
            Add-Result 'sec_ticket_cerrado' 'PASS' 'Un ticket cerrado bloqueo comentarios, archivos, borrado y split en servidor y UI.'
        } else {
            Add-Result 'sec_ticket_cerrado' 'FAIL' 'Un ticket cerrado admitio alguna modificacion o dejo visible una accion.'
        }
    } catch {
        Add-Result 'sec_ticket_cerrado' 'FAIL' 'No se pudo comprobar la inmutabilidad de tickets cerrados.'
    }

    try {
        $closedTaskTicket = New-FixtureTicket 'closed-task' $clientId 'cerrado'
        $taskForm = Try-Request ($BaseUrl + '/tarea_form.php') $support.Session
        $taskCsrf = Get-Csrf $taskForm.content
        $taskTitle = 'SECURITY_CLOSED_TASK_' + $stamp
        $taskPost = Try-Request ($BaseUrl + '/tarea_form.php') $support.Session 'POST' @{
            titulo = $taskTitle
            descripcion = 'Tarea sintetica para ticket cerrado.'
            prioridad = 'media'
            estado = 'pendiente'
            asignado_id = [string]$supportId
            ticket_id = [string]$closedTaskTicket
            fecha_limite = ''
            csrf_token = $taskCsrf
        }
        $taskRows = [int](DbScalar ('SELECT COUNT(*) FROM tareas WHERE titulo = ' + (SqlValue $taskTitle)))
        if ($taskForm.status -eq 200 -and $taskCsrf -ne '' -and $taskPost.status -eq 200 -and
            $taskPost.content -match 'No se puede vincular una tarea a un ticket cerrado' -and $taskRows -eq 0) {
            Add-Result 'sec_tarea_ticket_cerrado' 'PASS' 'La vinculacion de una tarea nueva a un ticket cerrado fue rechazada sin crear registros.'
        } else {
            Add-Result 'sec_tarea_ticket_cerrado' 'FAIL' 'Se pudo vincular una tarea nueva a un ticket cerrado o no se mostro el rechazo.'
        }
    } catch {
        Add-Result 'sec_tarea_ticket_cerrado' 'FAIL' 'No se pudo comprobar la vinculacion de tareas a tickets cerrados.'
    }

    try {
        $splitSource = New-FixtureTicket 'split-source' $clientId 'abierto'
        $splitPublicId = New-FixtureComment $splitSource $supportId ('SECURITY_SPLIT_PUBLIC_' + $stamp)
        $splitInternalId = New-FixtureComment $splitSource $supportId ('SECURITY_SPLIT_INTERNAL_' + $stamp) 1
        $splitPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $splitSource) $support.Session
        $splitCsrf = Get-Csrf $splitPage.content
        if ($splitPage.status -ne 200 -or $splitCsrf -eq '') { throw 'No se pudo preparar el split.' }

        $firstSplit = Try-Request ($BaseUrl + '/ajax_split_ticket.php') $support.Session 'POST' @{
            comentario_id = $splitPublicId
            ticket_id = $splitSource
            csrf_token = $splitCsrf
        }
        $firstJson = $firstSplit.content | ConvertFrom-Json
        $newSplitTicket = [int]($firstJson.nuevo_ticket_id)
        if ($newSplitTicket -gt 0) { $fixtureTickets.Add($newSplitTicket) }
        $newCreator = [int](DbScalar ('SELECT creador_id FROM tickets WHERE id = ' + $newSplitTicket))
        $newTitleLength = [int](DbScalar ('SELECT CHAR_LENGTH(titulo) FROM tickets WHERE id = ' + $newSplitTicket))
        $secondSplit = Try-Request ($BaseUrl + '/ajax_split_ticket.php') $support.Session 'POST' @{
            comentario_id = $splitPublicId
            ticket_id = $splitSource
            csrf_token = $splitCsrf
        }
        $secondJson = $secondSplit.content | ConvertFrom-Json
        $splitRowCount = [int](DbScalar ('SELECT COUNT(*) FROM ticket_split WHERE comentario_id = ' + $splitPublicId))
        $internalSplit = Try-Request ($BaseUrl + '/ajax_split_ticket.php') $support.Session 'POST' @{
            comentario_id = $splitInternalId
            ticket_id = $splitSource
            csrf_token = $splitCsrf
        }
        $internalRows = [int](DbScalar ('SELECT COUNT(*) FROM ticket_split WHERE comentario_id = ' + $splitInternalId))

        $ok = $firstSplit.status -eq 200 -and $firstJson.success -eq $true -and $newSplitTicket -gt 0 -and
            $newCreator -eq $clientId -and $newTitleLength -le 255 -and
            $secondSplit.status -eq 200 -and [int]($secondJson.nuevo_ticket_id) -eq $newSplitTicket -and
            $splitRowCount -eq 1 -and
            $internalSplit.status -eq 409 -and $internalSplit.content -match 'No se puede dividir una nota interna' -and $internalRows -eq 0
        if ($ok) {
            Add-Result 'sec_split_reglas' 'PASS' 'El split conservo el creador del ticket, fue idempotente y rechazo notas internas.'
        } else {
            Add-Result 'sec_split_reglas' 'FAIL' 'El split no conservo el creador, no fue idempotente o admitio una nota interna.'
        }
    } catch {
        Add-Result 'sec_split_reglas' 'FAIL' 'No se pudieron comprobar las reglas de split.'
    }

    try {
        Add-Type -AssemblyName System.IO.Compression
        $ooxmlRoot = Join-Path (Join-Path $TestRoot 'tests\tmp') ('ooxml_' + $stamp)
        New-Item -ItemType Directory -Path $ooxmlRoot -Force | Out-Null
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>'
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>'
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>'
        $validEntries = @{ '[Content_Types].xml' = $contentTypes; '_rels/.rels' = $rels; 'word/document.xml' = $document }
        $validDocx = Join-Path $ooxmlRoot 'valid.docx'
        New-TestZip $validDocx $validEntries

        $macroEntries = @{ '[Content_Types].xml' = $contentTypes; '_rels/.rels' = $rels; 'word/document.xml' = $document; 'word/vbaProject.bin' = 'MACRO' }
        $macroDocx = Join-Path $ooxmlRoot 'macro.docx'
        New-TestZip $macroDocx $macroEntries

        $fakeEntries = @{ '[Content_Types].xml' = $contentTypes; '_rels/.rels' = $rels; 'xl/workbook.xml' = '<workbook/>' }
        $fakeDocx = Join-Path $ooxmlRoot 'fake.docx'
        New-TestZip $fakeDocx $fakeEntries

        $ooxmlTicket = New-FixtureTicket 'ooxml' $clientId 'abierto'
        $ooxmlPage = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $ooxmlTicket) $client.Session
        $ooxmlCsrf = Get-Csrf $ooxmlPage.content
        $curl = (Get-Command curl.exe -ErrorAction SilentlyContinue).Source
        if (-not $curl) { throw 'No se encontro curl.exe.' }
        $cookie = Get-CookieHeader $client.Session
        $validName = 'sec_valid_' + $stamp + '.docx'
        $macroName = 'sec_macro_' + $stamp + '.docx'
        $fakeName = 'sec_fake_' + $stamp + '.docx'
        $validOut = Join-Path $ooxmlRoot 'valid.out'
        $macroOut = Join-Path $ooxmlRoot 'macro.out'
        $fakeOut = Join-Path $ooxmlRoot 'fake.out'
        $validStatus = (& $curl -s -o $validOut -w '%{http_code}' -b $cookie -F "csrf_token=$ooxmlCsrf" -F "ticket_id=$ooxmlTicket" -F "archivo=@$($validDocx -replace '\\','/');filename=$validName;type=application/vnd.openxmlformats-officedocument.wordprocessingml.document" ($BaseUrl + '/subir_archivo.php')).Trim()
        $macroStatus = (& $curl -s -o $macroOut -w '%{http_code}' -b $cookie -F "csrf_token=$ooxmlCsrf" -F "ticket_id=$ooxmlTicket" -F "archivo=@$($macroDocx -replace '\\','/');filename=$macroName;type=application/vnd.openxmlformats-officedocument.wordprocessingml.document" ($BaseUrl + '/subir_archivo.php')).Trim()
        $fakeStatus = (& $curl -s -o $fakeOut -w '%{http_code}' -b $cookie -F "csrf_token=$ooxmlCsrf" -F "ticket_id=$ooxmlTicket" -F "archivo=@$($fakeDocx -replace '\\','/');filename=$fakeName;type=application/vnd.openxmlformats-officedocument.wordprocessingml.document" ($BaseUrl + '/subir_archivo.php')).Trim()
        $validRows = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $ooxmlTicket + ' AND nombre_original = ' + (SqlValue $validName)))
        $macroRows = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $ooxmlTicket + ' AND nombre_original = ' + (SqlValue $macroName)))
        $fakeRows = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE ticket_id = ' + $ooxmlTicket + ' AND nombre_original = ' + (SqlValue $fakeName)))
        $validMime = DbScalar ('SELECT tipo FROM archivos_ticket WHERE ticket_id = ' + $ooxmlTicket + ' AND nombre_original = ' + (SqlValue $validName) + ' LIMIT 1')
        Remove-UploadedFixture $ooxmlTicket $validName

        if ($validStatus -eq '200' -and $validRows -eq 1 -and $validMime -eq 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' -and
            $macroStatus -eq '400' -and $macroRows -eq 0 -and $fakeStatus -eq '400' -and $fakeRows -eq 0) {
            Add-Result 'sec_upload_ooxml' 'PASS' 'Se acepto un DOCX valido y se rechazaron macros y paquetes OOXML incoherentes.'
        } else {
            Add-Result 'sec_upload_ooxml' 'FAIL' ('La validacion OOXML acepto un archivo inseguro o rechazo uno valido: valid=' + $validStatus + '/' + $validRows + '/' + $validMime + ' macro=' + $macroStatus + '/' + $macroRows + ' fake=' + $fakeStatus + '/' + $fakeRows)
        }
    } catch {
        Add-Result 'sec_upload_ooxml' 'FAIL' 'No se pudo completar la validacion OOXML.'
    } finally {
        $ooxmlCleanup = Join-Path (Join-Path $TestRoot 'tests\tmp') ('ooxml_' + $stamp)
        if (Test-Path -LiteralPath $ooxmlCleanup) { Remove-Item -LiteralPath $ooxmlCleanup -Recurse -Force -ErrorAction SilentlyContinue }
    }

    try {
        $repoMailer = Join-Path $PSScriptRoot '..\..\helpers\mailer.php'
        $appMailer = Join-Path $app 'helpers\mailer.php'
        $envExample = Join-Path $PSScriptRoot '..\..\.env.example'
        $repoSource = Get-Content -LiteralPath $repoMailer -Raw -ErrorAction Stop
        $appSource = Get-Content -LiteralPath $appMailer -Raw -ErrorAction Stop
        $envSource = Get-Content -LiteralPath $envExample -Raw -ErrorAction Stop
        $hasEmptyDefault = $repoSource -match "define\('MAIL_BASE_URL',\s*getenv\('MAIL_BASE_URL'\)\s*\?:\s*''\)" -and
            $appSource -match "define\('MAIL_BASE_URL',\s*getenv\('MAIL_BASE_URL'\)\s*\?:\s*''\)"
        $hasGuard = $repoSource -match "function enlaceTicketCorreo" -and
            $repoSource.Contains("if (`$base === '')") -and
            ([regex]::Matches($repoSource, 'enlaceTicketCorreo\(')).Count -ge 4
        $hasPlaceholder = $envSource -match '(?m)^MAIL_BASE_URL=https://helpdesk\.example\.com' -and $envSource -notmatch '(?m)^MAIL_BASE_URL=http://localhost'
        if ($hasEmptyDefault -and $hasGuard -and $hasPlaceholder) {
            Add-Result 'sec_mailer_enlaces' 'PASS' 'El mailer omite enlaces sin base configurada y el ejemplo no apunta a localhost.'
        } else {
            Add-Result 'sec_mailer_enlaces' 'FAIL' 'El mailer o el ejemplo conservan una base insegura o enlaces sin guarda.'
        }
    } catch {
        Add-Result 'sec_mailer_enlaces' 'FAIL' 'No se pudo comprobar la configuracion de enlaces del mailer.'
    }

    try {
        $ownTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id = $clientId ORDER BY id DESC LIMIT 1"))
        $page = Try-Request ($BaseUrl + '/ver_ticket.php?id=' + $ownTicket) $client.Session
        $csrf = Get-Csrf $page.content
        if ($page.status -ne 200 -or $csrf -eq '') { throw 'No se pudo preparar el borrado de prueba.' }
        $fileId = New-FixtureFile ('sec_remove_' + $stamp + '.txt') $ownTicket $supportId ('SECURITY_REMOVE_' + $stamp)
        $body = @{ id = $fileId; csrf_token = $csrf } | ConvertTo-Json -Compress
        $response = Try-Request ($BaseUrl + '/eliminar_archivo.php') $client.Session 'POST' $body
        $stillExists = [int](DbScalar ('SELECT COUNT(*) FROM archivos_ticket WHERE id = ' + $fileId))
        if ($response.status -eq 403 -and $stillExists -eq 1) {
            Add-Result 'sec_eliminar_ajeno' 'PASS' 'El creador del ticket no pudo eliminar un archivo subido por soporte.'
        } else {
            Add-Result 'sec_eliminar_ajeno' 'FAIL' 'La eliminacion de archivos no respeto la propiedad del archivo.'
        }
    } catch {
        Add-Result 'sec_eliminar_ajeno' 'FAIL' 'No se pudo comprobar la eliminacion de archivos ajenos.'
    }

    try {
        $ownTicket = [int](DbScalar ("SELECT id FROM tickets WHERE creador_id = $clientId ORDER BY id DESC LIMIT 1"))
        $fileId = New-FixtureFile ('sec_download_' + $stamp + '.txt') $ownTicket $clientId ('SECURITY_DOWNLOAD_' + $stamp)
        $response = Try-Request ($BaseUrl + '/descargar_archivo.php?id=' + $fileId) $client.Session
        $disposition = Get-HeaderValue $response.headers 'Content-Disposition'
        $downloadCsp = Get-HeaderValue $response.headers 'Content-Security-Policy'
        $downloadCache = Get-HeaderValue $response.headers 'Cache-Control'
        $downloadNosniff = Get-HeaderValue $response.headers 'X-Content-Type-Options'
        $ok = $response.status -eq 200 -and $disposition -match 'attachment' -and
            $disposition -match "filename\*=UTF-8''" -and $downloadCsp -match 'sandbox' -and
            $downloadCache -match 'no-store' -and $downloadNosniff -match 'nosniff'
        if ($ok) {
            Add-Result 'sec_descarga_cabeceras' 'PASS' 'La descarga no imagen se sirvio como adjunto con CSP sandbox y cabeceras seguras.'
        } else {
            Add-Result 'sec_descarga_cabeceras' 'FAIL' 'La descarga no aplico las cabeceras y el modo adjunto esperados.'
        }
    } catch {
        Add-Result 'sec_descarga_cabeceras' 'FAIL' 'No se pudieron comprobar las cabeceras de descarga.'
    }

    try {
        $repoMailer = Join-Path $PSScriptRoot '..\..\helpers\mailer.php'
        $appMailer = Join-Path $app 'helpers\mailer.php'
        $repoSource = Get-Content -LiteralPath $repoMailer -Raw -ErrorAction Stop
        $appSource = Get-Content -LiteralPath $appMailer -Raw -ErrorAction Stop
        $piiPatterns = @(
            'mail\.log',
            'Error SMTP a\s*''\s*\.\s*\$destinatario',
            'No se pudo entregar correo a\s*''\s*\.\s*\$destinatario'
        )
        $hasPii = $false
        foreach ($source in @($repoSource, $appSource)) {
            foreach ($pattern in $piiPatterns) {
                if ($source -match $pattern) {
                    $hasPii = $true
                    break
                }
            }
        }
        $hasTestingCapture = $appSource -match "getenv\('APP_ENV'\)\s*===\s*'testing'" -and $appSource -match 'mail-captured\.log'
        if (-not $hasPii -and $hasTestingCapture) {
            Add-Result 'sec_mailer_sin_pii' 'PASS' 'El mailer no registra destinatarios ni cuerpos en produccion y conserva la captura aislada de pruebas.'
        } else {
            Add-Result 'sec_mailer_sin_pii' 'FAIL' 'El mailer conserva logging PII o perdio la captura aislada de pruebas.'
        }
    } catch {
        Add-Result 'sec_mailer_sin_pii' 'FAIL' 'No se pudo inspeccionar el mailer.'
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
        foreach ($ticketId in $fixtureTickets) {
            Db ("DELETE FROM ticket_split WHERE ticket_origen_id = $ticketId OR ticket_nuevo_id = $ticketId") | Out-Null
            Db ("DELETE FROM comentarios_ticket WHERE ticket_id = $ticketId") | Out-Null
            Db ("DELETE FROM archivos_ticket WHERE ticket_id = $ticketId") | Out-Null
            Db ("DELETE FROM ticket_historial WHERE ticket_id = $ticketId") | Out-Null
            Db ("DELETE FROM tareas WHERE ticket_id = $ticketId") | Out-Null
            Db ("DELETE FROM tickets WHERE id = $ticketId") | Out-Null
        }
        foreach ($userId in $fixtureUsers) {
            Db ("DELETE FROM usuarios WHERE id = $userId") | Out-Null
        }
        Db ("DELETE FROM usuarios WHERE email LIKE 'sec.xss." + $stamp + ".%@example.invalid'") | Out-Null
        Db ("DELETE FROM usuarios WHERE email LIKE 'sec.session." + $stamp + ".%@example.invalid'") | Out-Null
        Db ("DELETE FROM login_attempts WHERE email LIKE 'sec.session." + $stamp + ".%@example.invalid'") | Out-Null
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
    'sec_admin_cliente',
    'sec_cabeceras',
    'sec_cookie',
    'sec_sesion_password',
    'sec_sesion_rol',
    'sec_sesion_estado',
    'sec_logout',
    'sec_sso_invalido',
    'sec_upload_invalido',
    'sec_ticket_cerrado',
    'sec_tarea_ticket_cerrado',
    'sec_split_reglas',
    'sec_upload_ooxml',
    'sec_mailer_enlaces',
    'sec_eliminar_ajeno',
    'sec_descarga_cabeceras',
    'sec_mailer_sin_pii'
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
