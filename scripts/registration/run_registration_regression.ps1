param(
    [string]$TestRoot = (Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'),
    [string]$BaseUrl = 'http://127.0.0.1:8099'
)

$ErrorActionPreference = 'Stop'
$app = Join-Path $TestRoot 'app'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$results = New-Object System.Collections.Generic.List[object]
$fixtureIds = New-Object System.Collections.Generic.List[int]
$fixtureEmails = New-Object System.Collections.Generic.List[string]
$cleanupErrors = New-Object System.Collections.Generic.List[string]
$stamp = (Get-Date -Format 'yyyyMMddHHmmss') + (Get-Random -Minimum 1000 -Maximum 9999)
$fixturePrefix = 'reg.' + $stamp + '.'
$triggerName = 'reg_force_db_error_' + $stamp
$triggerCreated = $false
$adminSession = $null
$dbUser = ''
$dbPass = ''
$migratorUser = ''
$migratorPass = ''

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
        $Session = $null,
        [string]$Method = 'GET',
        $Body = $null,
        [string]$ContentType = ''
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
        if ($ContentType -ne '') { $params.ContentType = $ContentType }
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

function Invoke-MySql([string]$user, [string]$password, [string]$sql) {
    $oldPassword = $env:MYSQL_PWD
    $env:MYSQL_PWD = $password
    try {
        $output = & $mysql -h localhost -u $user --database=helpdesk_v2_dev --batch --skip-column-names --execute=$sql 2>$null
        if ($LASTEXITCODE -ne 0) {
            throw 'La consulta de la base de pruebas fallo.'
        }
        return (($output | Out-String).Trim())
    } finally {
        $env:MYSQL_PWD = $oldPassword
    }
}

function Db([string]$sql) {
    return Invoke-MySql $script:dbUser $script:dbPass $sql
}

function Find-UserId([string]$email) {
    $value = Db ('SELECT id FROM usuarios WHERE email = ' + (SqlValue $email) + ' LIMIT 1')
    if ($value -match '^\d+$') {
        return [int]$value
    }
    return 0
}

function New-FixtureEmail([string]$case) {
    $email = $script:fixturePrefix + $case + '@example.invalid'
    $script:fixtureEmails.Add($email)
    return $email
}

function Register-Fixture {
    param(
        [string]$case,
        [string]$name,
        [string]$password,
        [string]$confirm,
        [hashtable]$extra = @{}
    )

    $session = New-TestSession
    $token = Get-Token '/register.php' $session
    $email = New-FixtureEmail $case
    $body = @{
        nombre = $name
        email = $email
        password = $password
        confirmar_password = $confirm
        csrf_token = $token
    }
    foreach ($key in $extra.Keys) {
        $body[$key] = $extra[$key]
    }
    $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' $body
    $id = Find-UserId $email
    if ($id -gt 0) {
        $script:fixtureIds.Add($id)
    }
    return [pscustomobject]@{
        session = $session
        email = $email
        id = $id
        response = $response
    }
}

function Login-Account {
    param([string]$email, [string]$password)

    $session = New-TestSession
    $page = Try-Request ($BaseUrl + '/login.php') $session
    if (-not $page.ok -or $page.status -ne 200) {
        return [pscustomobject]@{ ok = $false; session = $session; response = $page; detail = 'No se pudo abrir login.' }
    }
    $token = Get-Csrf $page.content
    if ($token -eq '') {
        return [pscustomobject]@{ ok = $false; session = $session; response = $page; detail = 'Login sin CSRF.' }
    }
    $response = Try-Request ($BaseUrl + '/login.php') $session 'POST' @{
        email = $email
        password = $password
        csrf_token = $token
    }
    $ok = $response.ok -and $response.status -eq 200 -and $response.uri -match '(panel_admin|mis_tickets)\.php$'
    return [pscustomobject]@{ ok = $ok; session = $session; response = $response; detail = '' }
}

function Approve-User([int]$userId) {
    if ($null -eq $script:adminSession) {
        return [pscustomobject]@{ ok = $false; response = $null; detail = 'No hay sesion administrativa.' }
    }
    $page = Try-Request ($BaseUrl + '/admin/usuarios.php') $script:adminSession
    if (-not $page.ok -or $page.status -ne 200) {
        return [pscustomobject]@{ ok = $false; response = $page; detail = 'No se pudo abrir usuarios.' }
    }
    $token = Get-Csrf $page.content
    if ($token -eq '') {
        return [pscustomobject]@{ ok = $false; response = $page; detail = 'Usuarios sin CSRF.' }
    }
    $response = Try-Request ($BaseUrl + '/admin/usuarios.php') $script:adminSession 'POST' @{
        csrf_token = $token
        aprobar_id = $userId
    }
    return [pscustomobject]@{ ok = ($response.ok -and $response.status -eq 200); response = $response; detail = '' }
}

function Create-ForcedTrigger {
    $sql = 'DROP TRIGGER IF EXISTS ' + $script:triggerName + '; CREATE TRIGGER ' + $script:triggerName + " BEFORE INSERT ON usuarios FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced registration db error';"
    Invoke-MySql $script:migratorUser $script:migratorPass $sql | Out-Null
    $script:triggerCreated = $true
}

function Drop-ForcedTrigger {
    $sql = 'DROP TRIGGER IF EXISTS ' + $script:triggerName + ';'
    Invoke-MySql $script:migratorUser $script:migratorPass $sql | Out-Null
    $script:triggerCreated = $false
}

try {
    if (-not (Test-Path -LiteralPath $app)) { throw 'No existe la aplicacion de pruebas.' }
    if (-not (Test-Path -LiteralPath $mysql)) { throw 'No existe el cliente MySQL.' }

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

    $migratorEnv = Read-EnvFile (Join-Path $TestRoot 'secrets\db-migrator.env')
    $script:migratorUser = $migratorEnv['DB_USER']
    $script:migratorPass = $migratorEnv['DB_PASS']

    $users = Read-EnvFile (Join-Path $TestRoot 'secrets\test-users.env')
    foreach ($key in @('ADMIN_EMAIL', 'ADMIN_PASSWORD', 'CLIENT_EMAIL', 'CLIENT_PASSWORD', 'REGISTER_PASSWORD')) {
        if (-not $users.ContainsKey($key) -or $users[$key] -eq '') {
            throw ('Falta la credencial sintetica ' + $key + '.')
        }
    }

    $health = Try-Request ($BaseUrl + '/login.php')
    if (-not $health.ok -or $health.status -ne 200) {
        throw 'El servidor de pruebas no responde.'
    }

    $adminLogin = Login-Account $users['ADMIN_EMAIL'] $users['ADMIN_PASSWORD']
    if ($adminLogin.ok) {
        $script:adminSession = $adminLogin.session
    }

    $validPassword = $users['REGISTER_PASSWORD']

    $reg001 = $null
    try {
        $reg001 = Register-Fixture 'valid' 'Registro Sintetico' $validPassword $validPassword
        $row = Db ('SELECT CONCAT(rol, ''|'', activo) FROM usuarios WHERE id = ' + $reg001.id)
        if ($reg001.response.ok -and $reg001.response.status -eq 200 -and $reg001.response.content -match 'Cuenta creada exitosamente' -and $reg001.id -gt 0 -and $row -eq 'cliente|0') {
            Add-Result 'REG-001' 'PASS' 'Registro valido creado como cliente pendiente.'
        } else {
            Add-Result 'REG-001' 'FAIL' 'El registro valido no creo la cuenta esperada.'
        }
    } catch {
        Add-Result 'REG-001' 'FAIL' 'No se pudo completar el registro valido.'
    }

    try {
        $email = New-FixtureEmail 'short-password'
        $session = New-TestSession
        $token = Get-Token '/register.php' $session
        $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' @{
            nombre = 'Password Corta'
            email = $email
            password = 'Corta1!'
            confirmar_password = 'Corta1!'
            csrf_token = $token
        }
        if ($response.ok -and $response.status -eq 200 -and $response.content -match '8 y 72 caracteres' -and (Find-UserId $email) -eq 0) {
            Add-Result 'REG-002' 'PASS' 'La contrasena de 7 caracteres fue rechazada.'
        } else {
            Add-Result 'REG-002' 'FAIL' 'La contrasena invalida no fue rechazada correctamente.'
        }
    } catch {
        Add-Result 'REG-002' 'FAIL' 'No se pudo comprobar la contrasena invalida.'
    }

    if ($null -ne $reg001 -and $reg001.id -gt 0) {
        try {
            $session = New-TestSession
            $token = Get-Token '/register.php' $session
            $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' @{
                nombre = 'Duplicado Sintetico'
                email = $reg001.email
                password = $validPassword
                confirmar_password = $validPassword
                csrf_token = $token
            }
            $count = [int](Db ('SELECT COUNT(*) FROM usuarios WHERE email = ' + (SqlValue $reg001.email)))
            if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Cuenta creada exitosamente' -and $response.content -notmatch 'ya esta registrado' -and $count -eq 1) {
                Add-Result 'REG-003' 'PASS' 'El correo duplicado no creo otra cuenta y recibio la respuesta generica.'
            } else {
                Add-Result 'REG-003' 'FAIL' 'El correo duplicado revelo su existencia, creo otra cuenta o no recibio la respuesta generica.'
            }
        } catch {
            Add-Result 'REG-003' 'FAIL' 'No se pudo comprobar el correo duplicado.'
        }
    } else {
        Add-Result 'REG-003' 'BLOCKED' 'No hay usuario valido para comprobar duplicados.'
    }

    try {
        $email = New-FixtureEmail 'required'
        $session = New-TestSession
        $token = Get-Token '/register.php' $session
        $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' @{
            nombre = ''
            email = $email
            password = ''
            confirmar_password = ''
            csrf_token = $token
        }
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Todos los campos son obligatorios' -and (Find-UserId $email) -eq 0) {
            Add-Result 'REG-004' 'PASS' 'Los campos obligatorios fueron validados.'
        } else {
            Add-Result 'REG-004' 'FAIL' 'La validacion de campos obligatorios no fue correcta.'
        }
    } catch {
        Add-Result 'REG-004' 'FAIL' 'No se pudo comprobar la validacion de campos.'
    }

    try {
        $email = New-FixtureEmail 'csrf'
        $session = New-TestSession
        $null = Get-Token '/register.php' $session
        $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' @{
            nombre = 'CSRF Invalido'
            email = $email
            password = $validPassword
            confirmar_password = $validPassword
            csrf_token = 'invalid-token'
        }
        if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Token de seguridad invalido' -and (Find-UserId $email) -eq 0) {
            Add-Result 'REG-005' 'PASS' 'El CSRF invalido fue rechazado.'
        } else {
            Add-Result 'REG-005' 'FAIL' 'El CSRF invalido no fue rechazado correctamente.'
        }
    } catch {
        Add-Result 'REG-005' 'FAIL' 'No se pudo comprobar el CSRF.'
    }

    if ($null -ne $reg001 -and $reg001.id -gt 0) {
        try {
            $state = Db ('SELECT activo FROM usuarios WHERE id = ' + $reg001.id)
            if ($state -eq '0') {
                Add-Result 'REG-006' 'PASS' 'El usuario nuevo quedo pendiente de aprobacion.'
            } else {
                Add-Result 'REG-006' 'FAIL' 'El usuario nuevo no quedo pendiente.'
            }
        } catch {
            Add-Result 'REG-006' 'FAIL' 'No se pudo verificar el estado pendiente.'
        }

        try {
            $pendingLogin = Login-Account $reg001.email $validPassword
            if (-not $pendingLogin.ok -and $pendingLogin.response.ok -and $pendingLogin.response.content -match 'pendiente de aprobacion') {
                Add-Result 'REG-009' 'PASS' 'El usuario pendiente no pudo iniciar sesion.'
            } else {
                Add-Result 'REG-009' 'FAIL' 'El usuario pendiente obtuvo acceso o no mostro el estado correcto.'
            }
        } catch {
            Add-Result 'REG-009' 'FAIL' 'No se pudo comprobar el login pendiente.'
        }
    } else {
        Add-Result 'REG-006' 'BLOCKED' 'No hay usuario valido para comprobar el estado pendiente.'
        Add-Result 'REG-009' 'BLOCKED' 'No hay usuario pendiente para comprobar el login.'
    }

    if ($null -ne $reg001 -and $reg001.id -gt 0) {
        try {
            $approval = Approve-User $reg001.id
            $state = Db ('SELECT activo FROM usuarios WHERE id = ' + $reg001.id)
            if ($approval.ok -and $state -eq '1') {
                Add-Result 'REG-007' 'PASS' 'Un administrador aprobo al usuario pendiente.'
            } else {
                Add-Result 'REG-007' 'FAIL' 'La aprobacion administrativa no se confirmo.'
            }
        } catch {
            Add-Result 'REG-007' 'FAIL' 'No se pudo completar la aprobacion.'
        }

        try {
            $approvedLogin = Login-Account $reg001.email $validPassword
            if ($approvedLogin.ok) {
                Add-Result 'REG-008' 'PASS' 'El usuario aprobado inicio sesion correctamente.'
            } else {
                Add-Result 'REG-008' 'FAIL' 'El usuario aprobado no pudo iniciar sesion.'
            }
        } catch {
            Add-Result 'REG-008' 'FAIL' 'No se pudo comprobar el login posterior a la aprobacion.'
        }
    } else {
        Add-Result 'REG-007' 'BLOCKED' 'No hay usuario pendiente para aprobar.'
        Add-Result 'REG-008' 'BLOCKED' 'No hay usuario aprobado para iniciar sesion.'
    }

    try {
        $roleAttempt = Register-Fixture 'role-admin' 'Intento Rol Admin' $validPassword $validPassword @{ rol = 'admin' }
        $role = ''
        if ($roleAttempt.id -gt 0) {
            $role = Db ('SELECT rol FROM usuarios WHERE id = ' + $roleAttempt.id)
        }
        if ($roleAttempt.response.ok -and $roleAttempt.response.status -eq 200 -and $roleAttempt.response.content -match 'Cuenta creada exitosamente' -and $role -eq 'cliente') {
            Add-Result 'REG-010' 'PASS' 'El rol enviado por el cliente se ignoro y se asigno cliente.'
        } else {
            Add-Result 'REG-010' 'FAIL' 'El registro no impidio la autoasignacion de rol.'
        }
    } catch {
        Add-Result 'REG-010' 'FAIL' 'No se pudo comprobar la autoasignacion de rol.'
    }

    try {
        $specialName = 'Ana "O''Neil" <b>&'
        $special = Register-Fixture 'special-name' $specialName $validPassword $validPassword
        $storedName = ''
        if ($special.id -gt 0) {
            $storedName = Db ('SELECT nombre FROM usuarios WHERE id = ' + $special.id)
        }
        if ($special.response.ok -and $special.response.status -eq 200 -and $special.response.content -match 'Cuenta creada exitosamente' -and $storedName -eq $specialName) {
            Add-Result 'REG-011' 'PASS' 'Los caracteres especiales se conservaron en el nombre.'
        } else {
            Add-Result 'REG-011' 'FAIL' 'El nombre con caracteres especiales no se conservo.'
        }
    } catch {
        Add-Result 'REG-011' 'FAIL' 'No se pudo comprobar el nombre con caracteres especiales.'
    }

    try {
        $xssName = '<script>alert(''reg-xss'')</script>'
        $xss = Register-Fixture 'xss-name' $xssName $validPassword $validPassword
        $approved = $false
        if ($xss.id -gt 0) {
            $approval = Approve-User $xss.id
            $approved = $approval.ok -and (Db ('SELECT activo FROM usuarios WHERE id = ' + $xss.id)) -eq '1'
        }
        $page = $null
        if ($approved -and $null -ne $script:adminSession) {
            $page = Try-Request ($BaseUrl + '/admin/usuarios.php') $script:adminSession
        }
        if ($xss.response.ok -and $xss.response.status -eq 200 -and $xss.response.content -match 'Cuenta creada exitosamente' -and $approved -and $page.ok -and $page.content -notmatch [regex]::Escape($xssName) -and $page.content -match '&lt;script&gt;') {
            Add-Result 'REG-012' 'PASS' 'El nombre XSS se almaceno y se escapo en administracion.'
        } else {
            Add-Result 'REG-012' 'FAIL' 'El nombre XSS no se escapo correctamente en administracion.'
        }
    } catch {
        Add-Result 'REG-012' 'FAIL' 'No se pudo comprobar la resistencia a XSS almacenado.'
    }

    if ($null -ne $reg001 -and $reg001.id -gt 0) {
        try {
            $hash = Db ('SELECT password FROM usuarios WHERE id = ' + $reg001.id)
            $hashLooksValid = $hash -match '^\$2[aby]\$' -and $hash.Length -ge 50
            if ($hashLooksValid -and $hash -ne $validPassword) {
                Add-Result 'REG-013' 'PASS' 'La contrasena se almaceno como hash no reversible.'
            } else {
                Add-Result 'REG-013' 'FAIL' 'La contrasena no se almaceno como hash valido.'
            }
        } catch {
            Add-Result 'REG-013' 'FAIL' 'No se pudo verificar el hash de la contrasena.'
        }
    } else {
        Add-Result 'REG-013' 'BLOCKED' 'No hay usuario valido para verificar el hash.'
    }

    try {
        $existingLogin = Login-Account $users['CLIENT_EMAIL'] $users['CLIENT_PASSWORD']
        if ($existingLogin.ok -and $existingLogin.response.uri -match 'mis_tickets\.php$') {
            Add-Result 'REG-014' 'PASS' 'Una cuenta sintetica existente sigue pudiendo iniciar sesion.'
        } else {
            Add-Result 'REG-014' 'FAIL' 'La cuenta sintetica existente no pudo iniciar sesion.'
        }
    } catch {
        Add-Result 'REG-014' 'FAIL' 'No se pudo comprobar la compatibilidad con cuentas existentes.'
    }

    try {
        if ($script:migratorUser -eq '' -or $script:migratorPass -eq '') {
            Add-Result 'REG-015' 'BLOCKED' 'No hay credenciales de migrador para forzar el error de BD.'
        } else {
            $dbErrorEmail = New-FixtureEmail 'db-error'
            Create-ForcedTrigger
            try {
                $session = New-TestSession
                $token = Get-Token '/register.php' $session
                $response = Try-Request ($BaseUrl + '/register.php') $session 'POST' @{
                    nombre = 'Error BD Sintetico'
                    email = $dbErrorEmail
                    password = $validPassword
                    confirmar_password = $validPassword
                    csrf_token = $token
                }
                $count = [int](Db ('SELECT COUNT(*) FROM usuarios WHERE email = ' + (SqlValue $dbErrorEmail)))
                if ($response.ok -and $response.status -eq 200 -and $response.content -match 'Error interno del servidor' -and $response.content -notmatch 'Cuenta creada exitosamente' -and $count -eq 0) {
                    Add-Result 'REG-015' 'PASS' 'Un error de BD devolvio un mensaje generico sin crear la cuenta.'
                } else {
                    Add-Result 'REG-015' 'FAIL' 'El error de BD no se manejo de forma segura.'
                }
            } finally {
                Drop-ForcedTrigger
            }
        }
    } catch {
        Add-Result 'REG-015' 'FAIL' 'No se pudo simular el error de BD.'
    }
} catch {
    Add-Result 'REG-SETUP' 'FAIL' ('No se pudo preparar la suite de registro: ' + $_.Exception.Message)
} finally {
    if ($triggerCreated) {
        try { Drop-ForcedTrigger } catch { $cleanupErrors.Add('No se pudo eliminar el trigger temporal.') }
    }
    foreach ($fixtureId in $fixtureIds) {
        try { Invoke-MySql $script:dbUser $script:dbPass ('DELETE FROM usuarios WHERE id = ' + $fixtureId) | Out-Null } catch { $cleanupErrors.Add('No se pudo eliminar un usuario fixture.') }
    }
    try {
        $likeValue = $fixturePrefix + '%@example.invalid'
        Invoke-MySql $script:dbUser $script:dbPass ('DELETE FROM usuarios WHERE email LIKE ' + (SqlValue $likeValue)) | Out-Null
    } catch {
        $cleanupErrors.Add('No se pudo limpiar el prefijo de fixtures.')
    }
}

$resultPath = Join-Path $TestRoot 'tests\registration-results.json'
$results | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $resultPath -Encoding UTF8
$results | Format-Table -AutoSize

$expectedIds = @(
    'REG-001', 'REG-002', 'REG-003', 'REG-004', 'REG-005',
    'REG-006', 'REG-007', 'REG-008', 'REG-009', 'REG-010',
    'REG-011', 'REG-012', 'REG-013', 'REG-014', 'REG-015'
)
$actualIds = @($results | ForEach-Object { $_.id })
$missing = @($expectedIds | Where-Object { $actualIds -notcontains $_ })
$unexpected = @($actualIds | Where-Object { $expectedIds -notcontains $_ })
$failed = @($results | Where-Object { $_.status -ne 'PASS' })

if ($cleanupErrors.Count -gt 0) {
    Write-Output ('REGISTRATION_CLEANUP_WARNINGS=' + $cleanupErrors.Count)
}
if ($missing.Count -gt 0 -or $unexpected.Count -gt 0 -or $failed.Count -gt 0) {
    throw ('Registro fuera de la linea base: faltan=' + $missing.Count + ' inesperados=' + $unexpected.Count + ' no_pass=' + $failed.Count)
}

Write-Output ('REGISTRATION_REGRESSION_OK tests=' + $results.Count + ' results=' + $resultPath)
