param(
    [string]$TestRoot = (Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'),
    [string]$BaseUrl = 'http://127.0.0.1:8099'
)

$ErrorActionPreference = 'Stop'
$app = Join-Path $TestRoot 'app'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$php = 'C:\xampp\php\php.exe'
$results = New-Object System.Collections.Generic.List[object]
$cleanupErrors = New-Object System.Collections.Generic.List[string]
$stamp = (Get-Date -Format 'yyyyMMddHHmmss') + (Get-Random -Minimum 1000 -Maximum 9999)
$fixturePrefix = 'pw.' + $stamp + '.'
$fixtureId = 0
$fixtureEmail = $fixturePrefix + 'flow@example.invalid'
$dbUser = ''
$dbPass = ''
$tokenA = ''
$initialPassword = ''
$resetPassword = ''
$profilePassword = ''
$errorPassword = ''

function Read-EnvFile([string]$path) {
    $map = @{}
    foreach ($line in Get-Content -LiteralPath $path) {
        if ($line -match '^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$') {
            $value = $Matches[2].Trim()
            if (($value.StartsWith('"') -and $value.EndsWith('"')) -or ($value.StartsWith("'") -and $value.EndsWith("'"))) {
                $value = $value.Substring(1, $value.Length - 2)
            }
            $map[$Matches[1]] = $value
        }
    }
    return $map
}

function Add-Result([string]$id, [string]$status, [string]$detail) {
    $script:results.Add([pscustomobject]@{ id = $id; status = $status; detail = $detail })
}

function Get-Csrf([string]$html) {
    $m = [regex]::Match($html, 'name="csrf_token"\s+value="([^"]+)"')
    if ($m.Success) { return $m.Groups[1].Value }
    return ''
}

function New-TestSession {
    return New-Object Microsoft.PowerShell.Commands.WebRequestSession
}

function Try-Request {
    param(
        [string]$Uri,
        $Session = $null,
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
    if ($Method -ne 'GET') {
        $params.Method = $Method
        if ($null -ne $Body) { $params.Body = $Body }
    }

    try {
        $response = Invoke-WebRequest @params
        return [pscustomobject]@{
            ok = $true
            status = [int]$response.StatusCode
            content = [string]$response.Content
            uri = $response.BaseResponse.ResponseUri.AbsoluteUri
            error = ''
        }
    } catch {
        $status = 0
        $content = ''
        if ($_.Exception.Response) {
            $status = [int]$_.Exception.Response.StatusCode
            try {
                $stream = $_.Exception.Response.GetResponseStream()
                if ($stream) {
                    $reader = New-Object IO.StreamReader($stream)
                    $content = $reader.ReadToEnd()
                }
            } catch {}
        }
        return [pscustomobject]@{
            ok = $false
            status = $status
            content = $content
            uri = ''
            error = $_.Exception.Message
        }
    }
}

function Get-Token([string]$path, $Session) {
    $page = Try-Request ($BaseUrl + $path) $Session
    if (-not $page.ok -or $page.status -ne 200) {
        throw ('No se pudo abrir ' + $path + '.')
    }
    $token = Get-Csrf $page.content
    if ($token -eq '') {
        throw ('No se encontro CSRF en ' + $path + '.')
    }
    return $token
}

function SqlValue([string]$value) {
    return "'" + $value.Replace('\', '\\').Replace("'", "''") + "'"
}

function Invoke-MySql([string]$sql) {
    $oldPassword = $env:MYSQL_PWD
    $oldErrorAction = $ErrorActionPreference
    $env:MYSQL_PWD = $script:dbPass
    $ErrorActionPreference = 'Continue'
    try {
        $output = & $mysql -h localhost -u $script:dbUser --database=helpdesk_v2_dev --batch --skip-column-names --execute=$sql 2>$null
        if ($LASTEXITCODE -ne 0) {
            throw 'La consulta de la base de pruebas fallo.'
        }
        return (($output | Out-String).Trim())
    } finally {
        $env:MYSQL_PWD = $oldPassword
        $ErrorActionPreference = $oldErrorAction
    }
}

function DbScalar([string]$sql) {
    return Invoke-MySql $sql
}

function Find-UserId([string]$email) {
    $value = DbScalar ('SELECT id FROM usuarios WHERE email = ' + (SqlValue $email) + ' LIMIT 1')
    if ($value -match '^\d+$') {
        return [int]$value
    }
    return 0
}

function New-PasswordHash([string]$password) {
    $old = $env:HD_PASSWORD_FIXTURE
    $oldErrorAction = $ErrorActionPreference
    $env:HD_PASSWORD_FIXTURE = $password
    $ErrorActionPreference = 'Continue'
    try {
        $hash = (& $php -r "echo password_hash(getenv('HD_PASSWORD_FIXTURE'), PASSWORD_DEFAULT);" 2>$null) -join ''
        if ($LASTEXITCODE -ne 0 -or $hash -notmatch '^\$2[aby]\$') {
            throw 'No se pudo generar el hash de prueba.'
        }
        return $hash.Trim()
    } finally {
        $env:HD_PASSWORD_FIXTURE = $old
        $ErrorActionPreference = $oldErrorAction
    }
}

function New-FixturePassword([string]$label) {
    return $label + [guid]::NewGuid().ToString('N').Substring(0, 12) + '!A1'
}

function Sha256Hex([string]$value) {
    $bytes = [System.Text.Encoding]::UTF8.GetBytes($value)
    $sha = [System.Security.Cryptography.SHA256]::Create()
    try {
        $computed = $sha.ComputeHash($bytes)
    } finally {
        $sha.Dispose()
    }
    return (-join ($computed | ForEach-Object { $_.ToString('x2') }))
}

function Get-CapturedResetToken([string]$email) {
    if (-not $script:captureLog -or -not (Test-Path -LiteralPath $script:captureLog)) {
        return ''
    }
    $lines = @(Get-Content -LiteralPath $script:captureLog -ErrorAction SilentlyContinue)
    for ($i = $lines.Count - 1; $i -ge 0; $i--) {
        try {
            $entry = $lines[$i] | ConvertFrom-Json
        } catch {
            continue
        }
        if ([string]$entry.para -ne $email) {
            continue
        }
        $m = [regex]::Match([string]$entry.cuerpo, 'restablecer\.php\?token=([a-f0-9]{64})')
        if ($m.Success) {
            return $m.Groups[1].Value
        }
    }
    return ''
}

function Get-LatestReset([int]$userId) {
    $row = DbScalar ('SELECT CONCAT_WS(''|'', id, token, usado, expira_en) FROM password_resets WHERE usuario_id = ' + $userId + ' ORDER BY id DESC LIMIT 1')
    if ($row -eq '') {
        return $null
    }
    $parts = $row -split '\|'
    if ($parts.Count -lt 4) {
        return $null
    }
    return [pscustomobject]@{ id = [int]$parts[0]; token = $parts[1]; usado = [int]$parts[2]; expira_en = $parts[3] }
}

function Get-ResetById([int]$id) {
    $row = DbScalar ('SELECT CONCAT_WS(''|'', token, usado) FROM password_resets WHERE id = ' + $id + ' LIMIT 1')
    if ($row -eq '') {
        return $null
    }
    $parts = $row -split '\|'
    return [pscustomobject]@{ token = $parts[0]; usado = [int]$parts[1] }
}

function Request-Reset([string]$email) {
    $session = New-TestSession
    $token = Get-Token '/recuperar.php' $session
    $response = Try-Request ($BaseUrl + '/recuperar.php') $session 'POST' @{
        email = $email
        csrf_token = $token
    }
    return [pscustomobject]@{
        session = $session
        response = $response
    }
}

function Login-Account([string]$email, [string]$password) {
    $session = New-TestSession
    $page = Try-Request ($BaseUrl + '/login.php') $session
    if (-not $page.ok -or $page.status -ne 200) {
        return [pscustomobject]@{ ok = $false; session = $session; response = $page }
    }
    $token = Get-Csrf $page.content
    if ($token -eq '') {
        return [pscustomobject]@{ ok = $false; session = $session; response = $page }
    }
    $response = Try-Request ($BaseUrl + '/login.php') $session 'POST' @{
        email = $email
        password = $password
        csrf_token = $token
    }
    $ok = $response.ok -and $response.status -eq 200 -and $response.uri -match 'mis_tickets\.php$'
    return [pscustomobject]@{ ok = $ok; session = $session; response = $response }
}

function Get-ProfilePage($Session) {
    $page = Try-Request ($BaseUrl + '/perfil.php') $Session
    if (-not $page.ok -or $page.status -ne 200) {
        throw 'No se pudo abrir el perfil.'
    }
    $token = Get-Csrf $page.content
    if ($token -eq '') {
        throw 'No se encontro CSRF en el perfil.'
    }
    return [pscustomobject]@{ page = $page; token = $token }
}

try {
    if (-not (Test-Path -LiteralPath $app)) { throw 'No existe la aplicacion de pruebas.' }
    if (-not (Test-Path -LiteralPath $mysql)) { throw 'No existe el cliente MySQL.' }
    if (-not (Test-Path -LiteralPath $php)) { throw 'No existe PHP.' }

    $uri = [uri]$BaseUrl
    if ($uri.Host -notin @('127.0.0.1', 'localhost') -or $uri.Port -ne 8099) {
        throw 'La URL de pruebas no es local o no usa el puerto autorizado.'
    }

    $appEnv = Read-EnvFile (Join-Path $app '.env')
    if ($appEnv['APP_ENV'] -ne 'testing' -or $appEnv['DB_NAME'] -ne 'helpdesk_v2_dev') {
        throw 'El entorno de pruebas no esta autorizado.'
    }
    if ($appEnv['DB_HOST'] -notmatch '^(localhost|127\.0\.0\.1|::1)$') {
        throw 'La base de pruebas no es local.'
    }
    $script:dbUser = $appEnv['DB_USER']
    $script:dbPass = $appEnv['DB_PASS']
    $script:captureLog = Join-Path $appEnv['TEST_LOG_PATH'] 'mail-captured.log'

    $health = Try-Request ($BaseUrl + '/login.php')
    if (-not $health.ok -or $health.status -ne 200) {
        throw 'El servidor de pruebas no responde.'
    }

    $initialPassword = New-FixturePassword 'Init'
    $resetPassword = New-FixturePassword 'Reset'
    $profilePassword = New-FixturePassword 'Profile'
    $errorPassword = New-FixturePassword 'Error'
    $initialHash = New-PasswordHash $initialPassword

    $insert = 'INSERT INTO usuarios (nombre, email, password, rol, activo, session_token) VALUES (' +
        (SqlValue 'Fixture Password') + ', ' +
        (SqlValue $fixtureEmail) + ', ' +
        (SqlValue $initialHash) + ', ' +
        (SqlValue 'cliente') + ', 1, ' +
        (SqlValue 'fixture-session-token') + ')'
    Invoke-MySql $insert | Out-Null
    $fixtureId = Find-UserId $fixtureEmail
    if ($fixtureId -le 0) {
        throw 'No se pudo crear el usuario fixture.'
    }

    try {
        $requestA = Request-Reset $fixtureEmail
        $resetA = Get-LatestReset $fixtureId
        $rawTokenA = Get-CapturedResetToken $fixtureEmail
        $validExpiry = 0
        if ($null -ne $resetA) {
            $validExpiry = [int](DbScalar ('SELECT COUNT(*) FROM password_resets WHERE usuario_id = ' + $fixtureId + ' AND usado = 0 AND expira_en > NOW()'))
        }
        $tokenHashed = $false
        $script:tokenA = ''
        if ($rawTokenA -ne '' -and $null -ne $resetA) {
            $tokenHashed = ($resetA.token -ne $rawTokenA -and $resetA.token -eq (Sha256Hex $rawTokenA) -and $resetA.token -match '^[a-f0-9]{64}$')
        }
        if ($requestA.response.ok -and $requestA.response.status -eq 200 -and $requestA.response.content -match 'Si la cuenta existe' -and $null -ne $resetA -and $validExpiry -eq 1 -and $tokenHashed) {
            $script:tokenA = $rawTokenA
            Add-Result 'PW-001' 'PASS' 'La solicitud creo un token valido con respuesta generica y almaceno solo su hash.'
        } else {
            Add-Result 'PW-001' 'FAIL' 'La solicitud no creo el token hasheado esperado.'
        }
    } catch {
        Add-Result 'PW-001' 'FAIL' 'No se pudo solicitar el restablecimiento.'
    }

    try {
        $before = [int](DbScalar 'SELECT COALESCE(MAX(id), 0) FROM password_resets')
        $unknownEmail = $fixturePrefix + 'unknown@example.invalid'
        $requestUnknown = Request-Reset $unknownEmail
        $after = [int](DbScalar 'SELECT COALESCE(MAX(id), 0) FROM password_resets')
        if ($requestUnknown.response.ok -and $requestUnknown.response.status -eq 200 -and $requestUnknown.response.content -match 'Si la cuenta existe' -and $after -eq $before) {
            Add-Result 'PW-002' 'PASS' 'Un correo inexistente recibio la misma respuesta generica y no creo token.'
        } else {
            Add-Result 'PW-002' 'FAIL' 'La solicitud de correo inexistente no fue generica o creo token.'
        }
    } catch {
        Add-Result 'PW-002' 'FAIL' 'No se pudo comprobar la respuesta para correo inexistente.'
    }

    try {
        $before = [int](DbScalar 'SELECT COALESCE(MAX(id), 0) FROM password_resets')
        $session = New-TestSession
        $null = Get-Token '/recuperar.php' $session
        $response = Try-Request ($BaseUrl + '/recuperar.php') $session 'POST' @{
            email = $fixtureEmail
            csrf_token = 'invalid-reset-csrf'
        }
        $after = [int](DbScalar 'SELECT COALESCE(MAX(id), 0) FROM password_resets')
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Token de seguridad invalido' -and $after -eq $before) {
            Add-Result 'PW-003' 'PASS' 'El CSRF invalido de recuperacion fue rechazado sin crear token.'
        } else {
            Add-Result 'PW-003' 'FAIL' 'El CSRF invalido de recuperacion no fue rechazado correctamente.'
        }
    } catch {
        Add-Result 'PW-003' 'FAIL' 'No se pudo comprobar el CSRF de recuperacion.'
    }

    try {
        $invalidToken = [guid]::NewGuid().ToString('N')
        $response = Try-Request ($BaseUrl + '/restablecer.php?token=' + $invalidToken)
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'invalido o ha expirado' -and $response.content -notmatch 'name="password"') {
            Add-Result 'PW-004' 'PASS' 'Un token inexistente fue rechazado y no mostro el formulario.'
        } else {
            Add-Result 'PW-004' 'FAIL' 'Un token inexistente no fue rechazado correctamente.'
        }
    } catch {
        Add-Result 'PW-004' 'FAIL' 'No se pudo comprobar el token inexistente.'
    }

    $expiredToken = ''
    try {
        $requestExpired = Request-Reset $fixtureEmail
        $expiredRow = Get-LatestReset $fixtureId
        if ($null -eq $expiredRow) {
            throw 'No se creo el token vencido.'
        }
        $expiredToken = Get-CapturedResetToken $fixtureEmail
        if ($expiredToken -eq '' -or $expiredRow.token -ne (Sha256Hex $expiredToken)) {
            throw 'No se pudo recuperar el token vencido desde la captura de correo.'
        }
        Invoke-MySql ('UPDATE password_resets SET expira_en = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ' + $expiredRow.id) | Out-Null
        $response = Try-Request ($BaseUrl + '/restablecer.php?token=' + $expiredToken)
        $stillExists = [int](DbScalar ('SELECT COUNT(*) FROM password_resets WHERE id = ' + $expiredRow.id))
        if ($requestExpired.response.ok -and $response.ok -and $response.status -eq 200 -and $response.content -match 'invalido o ha expirado' -and $response.content -notmatch 'name="password"' -and $stillExists -eq 0) {
            Add-Result 'PW-005' 'PASS' 'Un token vencido fue rechazado y eliminado sin mostrar formulario.'
        } else {
            Add-Result 'PW-005' 'FAIL' 'El token vencido no fue rechazado o no fue eliminado.'
        }
    } catch {
        Add-Result 'PW-005' 'FAIL' 'No se pudo comprobar el token vencido.'
    }

    try {
        $refresh = Request-Reset $fixtureEmail
        $refreshed = Get-LatestReset $fixtureId
        $rawRefreshed = Get-CapturedResetToken $fixtureEmail
        if (-not $refresh.response.ok -or $null -eq $refreshed -or $rawRefreshed -eq '' -or $refreshed.token -ne (Sha256Hex $rawRefreshed)) {
            throw 'No se pudo emitir un token vigente para las pruebas de restablecimiento.'
        }
        $script:tokenA = $rawRefreshed
    } catch {
        $script:tokenA = ''
    }

    try {
        if ($script:tokenA -eq '') { throw 'No hay token valido para aplicar la politica.' }
        $session = New-TestSession
        $page = Try-Request ($BaseUrl + '/restablecer.php?token=' + $script:tokenA) $session
        $csrf = Get-Csrf $page.content
        if (-not $page.ok -or $page.status -ne 200 -or $csrf -eq '') { throw 'No se pudo abrir el formulario con token valido.' }
        $response = Try-Request ($BaseUrl + '/restablecer.php?token=' + $script:tokenA) $session 'POST' @{
            csrf_token = $csrf
            password = 'Abc1234'
            password_confirmar = 'Abc1234'
        }
        $state = DbScalar ('SELECT CONCAT(usado, ''|'', password) FROM password_resets r JOIN usuarios u ON u.id = r.usuario_id WHERE r.id = (SELECT MAX(id) FROM password_resets WHERE usuario_id = ' + $fixtureId + ' AND usado = 0)')
        $parts = $state -split '\|', 2
        $sameHash = $false
        if ($parts.Count -eq 2) {
            $sameHash = ($parts[1] -eq $initialHash)
        }
        if ($response.ok -and $response.status -eq 200 -and $response.content -match '8 y 72 caracteres' -and $parts.Count -eq 2 -and $parts[0] -eq '0' -and $sameHash) {
            Add-Result 'PW-006' 'PASS' 'La politica centralizada rechazo 7 caracteres y conservo el token y la contrasena.'
        } else {
            Add-Result 'PW-006' 'FAIL' 'La politica centralizada no rechazo 7 caracteres o altero el token.'
        }
    } catch {
        Add-Result 'PW-006' 'FAIL' 'No se pudo comprobar la politica en el restablecimiento.'
    }

    try {
        if ($script:tokenA -eq '') { throw 'No hay token valido para restablecer.' }
        $session = New-TestSession
        $page = Try-Request ($BaseUrl + '/restablecer.php?token=' + $script:tokenA) $session
        $csrf = Get-Csrf $page.content
        if (-not $page.ok -or $page.status -ne 200 -or $csrf -eq '') { throw 'No se pudo abrir el formulario de restablecimiento.' }
        $response = Try-Request ($BaseUrl + '/restablecer.php?token=' + $script:tokenA) $session 'POST' @{
            csrf_token = $csrf
            password = $script:resetPassword
            password_confirmar = $script:resetPassword
        }
        $state = DbScalar ('SELECT CONCAT(usado, ''|'', password) FROM password_resets r JOIN usuarios u ON u.id = r.usuario_id WHERE r.id = (SELECT MAX(id) FROM password_resets WHERE usuario_id = ' + $fixtureId + ' AND usado = 0)')
        $resetState = DbScalar ('SELECT usado FROM password_resets WHERE token = ' + (SqlValue (Sha256Hex $script:tokenA)) + ' LIMIT 1')
        $newHash = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
        $sessionToken = DbScalar ('SELECT IFNULL(session_token, ''NULL'') FROM usuarios WHERE id = ' + $fixtureId)
        $stateParts = $state -split '\|', 2
        $hashChanged = ($newHash -ne $initialHash)
        $tokenUsed = ($resetState -eq '1')
        $sessionCleared = ($sessionToken -eq 'NULL')
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Contrasena actualizada correctamente' -and $tokenUsed -and $hashChanged -and $sessionCleared) {
            Add-Result 'PW-007' 'PASS' 'El token valido cambio la contrasena, marco el token como usado y limpio la sesion.'
        } else {
            $detail = 'ok=' + [bool]$response.ok + ' status=' + $response.status + ' mensaje=' + [bool]($response.content -match 'Contrasena actualizada correctamente') + ' usado=' + $tokenUsed + ' hash=' + $hashChanged + ' sesion=' + $sessionCleared
            Add-Result 'PW-007' 'FAIL' ('El token valido no completo el restablecimiento esperado [' + $detail + '].')
        }
    } catch {
        Add-Result 'PW-007' 'FAIL' ('No se pudo completar el restablecimiento con token valido [' + $_.Exception.GetType().Name + '].')
    }

    try {
        if ($script:tokenA -eq '') { throw 'No hay token para comprobar reutilizacion.' }
        $hashBefore = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
        $response = Try-Request ($BaseUrl + '/restablecer.php?token=' + $script:tokenA)
        $hashAfter = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
        $used = DbScalar ('SELECT usado FROM password_resets WHERE token = ' + (SqlValue (Sha256Hex $script:tokenA)) + ' LIMIT 1')
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'invalido o ha expirado' -and $response.content -notmatch 'name="password"' -and $hashAfter -eq $hashBefore -and $used -eq '1') {
            Add-Result 'PW-008' 'PASS' 'El token reutilizado fue rechazado y no modifico la contrasena.'
        } else {
            Add-Result 'PW-008' 'FAIL' 'El token reutilizado no fue rechazado correctamente.'
        }
    } catch {
        Add-Result 'PW-008' 'FAIL' 'No se pudo comprobar la reutilizacion del token.'
    }

    $newLogin = $null
    try {
        $oldLogin = Login-Account $fixtureEmail $initialPassword
        $newLogin = Login-Account $fixtureEmail $resetPassword
        if (-not $oldLogin.ok -and $oldLogin.response.ok -and $oldLogin.response.content -match 'Credenciales invalidas' -and $newLogin.ok) {
            Add-Result 'PW-009' 'PASS' 'La contrasena anterior fue rechazada y la nueva inicio sesion.'
        } else {
            Add-Result 'PW-009' 'FAIL' 'La rotacion de contrasena no se reflejo en el login.'
        }
    } catch {
        Add-Result 'PW-009' 'FAIL' 'No se pudo comprobar el login con la nueva contrasena.'
    }

    if ($null -eq $newLogin -or -not $newLogin.ok) {
        Add-Result 'PW-010' 'BLOCKED' 'No hay sesion valida para probar el perfil.'
        Add-Result 'PW-011' 'BLOCKED' 'No hay sesion valida para cambiar la contrasena del perfil.'
        Add-Result 'PW-012' 'BLOCKED' 'No hay sesion valida para probar errores del perfil.'
    } else {
        try {
            $profile = Get-ProfilePage $newLogin.session
            $hashBefore = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
            $response = Try-Request ($BaseUrl + '/perfil.php') $newLogin.session 'POST' @{
                csrf_token = $profile.token
                nombre = 'Fixture Password'
                email = $fixtureEmail
                password_actual = $resetPassword
                password_nueva = 'Abc1234'
                password_confirmar = 'Abc1234'
            }
            $hashAfter = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
            if ($response.ok -and $response.status -eq 200 -and $response.content -match '8 y 72 caracteres' -and $hashAfter -eq $hashBefore) {
                Add-Result 'PW-010' 'PASS' 'El perfil rechazo 7 caracteres y conservo la contrasena.'
            } else {
                Add-Result 'PW-010' 'FAIL' 'El perfil no rechazo la politica de 7 caracteres.'
            }
        } catch {
            Add-Result 'PW-010' 'FAIL' 'No se pudo comprobar la politica en el perfil.'
        }

        try {
            $profile = Get-ProfilePage $newLogin.session
            $response = Try-Request ($BaseUrl + '/perfil.php') $newLogin.session 'POST' @{
                csrf_token = $profile.token
                nombre = 'Fixture Password'
                email = $fixtureEmail
                password_actual = $resetPassword
                password_nueva = $profilePassword
                password_confirmar = $profilePassword
            }
            $hashAfter = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
            $oldAfterProfile = Login-Account $fixtureEmail $resetPassword
            $newAfterProfile = Login-Account $fixtureEmail $profilePassword
            if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Perfil actualizado correctamente' -and $hashAfter -ne $initialHash -and -not $oldAfterProfile.ok -and $newAfterProfile.ok) {
                Add-Result 'PW-011' 'PASS' 'El perfil cambio la contrasena y invalido la anterior.'
            } else {
                Add-Result 'PW-011' 'FAIL' 'El cambio de contrasena desde perfil no fue consistente.'
            }
        } catch {
            Add-Result 'PW-011' 'FAIL' 'No se pudo completar el cambio de contrasena desde perfil.'
        }

        try {
            $loginFinal = Login-Account $fixtureEmail $profilePassword
            if (-not $loginFinal.ok) { throw 'No se pudo iniciar sesion para probar CSRF del perfil.' }
            $profile = Get-ProfilePage $loginFinal.session
            $hashBefore = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
            $response = Try-Request ($BaseUrl + '/perfil.php') $loginFinal.session 'POST' @{
                csrf_token = 'invalid-profile-csrf'
                nombre = 'Fixture Password'
                email = $fixtureEmail
                password_actual = $profilePassword
                password_nueva = $errorPassword
                password_confirmar = $errorPassword
            }
            $hashAfter = DbScalar ('SELECT password FROM usuarios WHERE id = ' + $fixtureId)
            if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Token de seguridad invalido' -and $hashAfter -eq $hashBefore) {
                Add-Result 'PW-012' 'PASS' 'El CSRF invalido del perfil fue rechazado sin cambiar la contrasena.'
            } else {
                Add-Result 'PW-012' 'FAIL' 'El CSRF invalido del perfil no fue rechazado correctamente.'
            }
        } catch {
            Add-Result 'PW-012' 'FAIL' 'No se pudo comprobar el CSRF del perfil.'
        }
    }
} catch {
    Add-Result 'PW-SETUP' 'FAIL' ('No se pudo preparar la suite de contrasenas: ' + $_.Exception.Message)
} finally {
    if ($fixtureId -gt 0) {
        try { Invoke-MySql ('DELETE FROM password_resets WHERE usuario_id = ' + $fixtureId) | Out-Null } catch { $cleanupErrors.Add('No se pudieron eliminar los tokens fixture.') }
        try { Invoke-MySql ('DELETE FROM login_attempts WHERE email LIKE ' + (SqlValue ($fixturePrefix + '%@example.invalid'))) | Out-Null } catch { $cleanupErrors.Add('No se pudieron eliminar los intentos fixture.') }
        try { Invoke-MySql ('DELETE FROM usuarios WHERE id = ' + $fixtureId) | Out-Null } catch { $cleanupErrors.Add('No se pudo eliminar el usuario fixture.') }
    } else {
        try { Invoke-MySql ('DELETE FROM password_resets WHERE usuario_id IN (SELECT id FROM usuarios WHERE email LIKE ' + (SqlValue ($fixturePrefix + '%@example.invalid')) + ')') | Out-Null } catch {}
        try { Invoke-MySql ('DELETE FROM login_attempts WHERE email LIKE ' + (SqlValue ($fixturePrefix + '%@example.invalid'))) | Out-Null } catch {}
        try { Invoke-MySql ('DELETE FROM usuarios WHERE email LIKE ' + (SqlValue ($fixturePrefix + '%@example.invalid'))) | Out-Null } catch {}
    }
}

$resultPath = Join-Path $TestRoot 'tests\password-reset-results.json'
$results | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $resultPath -Encoding UTF8
$results | Format-Table -AutoSize

$expectedIds = @('PW-001', 'PW-002', 'PW-003', 'PW-004', 'PW-005', 'PW-006', 'PW-007', 'PW-008', 'PW-009', 'PW-010', 'PW-011', 'PW-012')
$actualIds = @($results | ForEach-Object { $_.id })
$missing = @($expectedIds | Where-Object { $actualIds -notcontains $_ })
$unexpected = @($actualIds | Where-Object { $expectedIds -notcontains $_ })
$failed = @($results | Where-Object { $_.status -ne 'PASS' })

if ($cleanupErrors.Count -gt 0) {
    Write-Output ('PASSWORD_CLEANUP_WARNINGS=' + $cleanupErrors.Count)
}
if ($missing.Count -gt 0 -or $unexpected.Count -gt 0 -or $failed.Count -gt 0) {
    throw ('Contrasenas fuera de la linea base: faltan=' + $missing.Count + ' inesperados=' + $unexpected.Count + ' no_pass=' + $failed.Count)
}

Write-Output ('PASSWORD_REGRESSION_OK tests=' + $results.Count + ' results=' + $resultPath)
