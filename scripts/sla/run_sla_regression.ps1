param(
    [string]$TestRoot = (Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env')
)

$ErrorActionPreference = 'Stop'
$app = Join-Path $TestRoot 'app'
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$php = 'C:\xampp\php\php.exe'
$base = 'http://127.0.0.1:8099'
$results = New-Object System.Collections.Generic.List[object]
$fixtureIds = New-Object System.Collections.Generic.List[int]
$marker = 'SLA_' + (Get-Date -Format 'yyyyMMddHHmmss') + '_' + (Get-Random -Minimum 1000 -Maximum 9999)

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

function Db([string]$sql) {
    $env:MYSQL_PWD = $script:dbPass
    $out = & $mysql --host=localhost --user=$script:dbUser --database=$script:dbName --batch --skip-column-names --execute=$sql 2>$null
    if ($LASTEXITCODE -ne 0) { throw 'Consulta de regresion SLA fallida.' }
    return (($out | Out-String).Trim())
}

function Login([string]$email, [string]$password) {
    $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $loginPage = Invoke-WebRequest -Uri ($base + '/login.php') -WebSession $session -UseBasicParsing -TimeoutSec 30
    $token = Get-Csrf $loginPage.Content
    if (-not $token) { throw 'No se obtuvo token CSRF de login.' }
    $response = Invoke-WebRequest -Uri ($base + '/login.php') -Method Post -Body @{
        email = $email
        password = $password
        csrf_token = $token
    } -WebSession $session -UseBasicParsing -TimeoutSec 30
    if ($response.BaseResponse.ResponseUri.AbsolutePath -notmatch '(panel_admin|mis_tickets)\.php$') {
        throw 'Login de soporte no redirigio a una pagina autenticada.'
    }
    return $session
}

function New-FixtureTicket([string]$name, [int]$createdAgoMinutes) {
    $title = $marker + '_' + $name
    $null = Db ("INSERT INTO tickets (titulo, descripcion, prioridad, creador_id, fecha_creacion, estado) VALUES ('$title','Fixture sintetico SLA','urgente',$script:clientId,UTC_TIMESTAMP() - INTERVAL $createdAgoMinutes MINUTE,'abierto')")
    $id = [int](Db ("SELECT id FROM tickets WHERE titulo='$title' ORDER BY id DESC LIMIT 1"))
    if ($id -le 0) { throw 'No se creo el ticket SLA de prueba.' }
    $script:fixtureIds.Add($id)
    return $id
}

function Add-FixtureComment([int]$ticketId, [string]$message, [int]$isInternal, [int]$ageMinutes) {
    $null = Db ("INSERT INTO comentarios_ticket (ticket_id, usuario_id, mensaje, es_interna, fecha) VALUES ($ticketId,$script:staffId,'$message',$isInternal,UTC_TIMESTAMP() - INTERVAL $ageMinutes MINUTE)")
}

function Get-TicketField([int]$ticketId, [string]$field) {
    return (Db ("SELECT COALESCE(CAST($field AS CHAR),'') FROM tickets WHERE id=$ticketId"))
}

function Invoke-Cron {
    $outFile = Join-Path $TestRoot ('runtime\sla-cron-' + $marker + '.out.log')
    $errFile = Join-Path $TestRoot ('runtime\sla-cron-' + $marker + '.err.log')
    $process = Start-Process -FilePath $php -ArgumentList (Join-Path $app 'cron_evaluar_sla.php') -NoNewWindow -Wait -PassThru -RedirectStandardOutput $outFile -RedirectStandardError $errFile
    $text = [string](Get-Content -LiteralPath $outFile -Raw -ErrorAction SilentlyContinue) + [string](Get-Content -LiteralPath $errFile -Raw -ErrorAction SilentlyContinue)
    Remove-Item -LiteralPath $outFile,$errFile -Force -ErrorAction SilentlyContinue
    if ($process.ExitCode -ne 0) { throw ('El cron SLA termino con codigo ' + $process.ExitCode + ': ' + $text) }
    return $text
}

function Remove-Fixtures {
    if ($script:fixtureIds.Count -eq 0) { return }
    $list = (@($script:fixtureIds) | ForEach-Object { [int]$_ }) -join ','
    try {
        $null = Db ("DELETE FROM comentarios_ticket WHERE ticket_id IN ($list)")
        $null = Db ("DELETE FROM ticket_historial WHERE ticket_id IN ($list)")
        $null = Db ("DELETE FROM archivos_ticket WHERE ticket_id IN ($list)")
        $null = Db ("DELETE FROM tareas WHERE ticket_id IN ($list)")
        $null = Db ("DELETE FROM tickets WHERE id IN ($list)")
    } catch {
        Write-Warning 'No se pudieron eliminar todos los fixtures SLA.'
    }
}

$appEnv = @{}
Get-Content -LiteralPath (Join-Path $app '.env') | ForEach-Object {
    if ($_ -match '^([^#=]+)=(.*)$') { $appEnv[$matches[1]] = $matches[2] }
}
$script:dbUser = $appEnv['DB_USER']
$script:dbPass = $appEnv['DB_PASS']
$script:dbName = $appEnv['DB_NAME']

try {
    if ($appEnv['APP_ENV'] -ne 'testing' -or $appEnv['DB_NAME'] -ne 'helpdesk_v2_dev') {
        throw 'La regresion SLA debe ejecutarse contra APP_ENV=testing y helpdesk_v2_dev.'
    }

    $script:clientId = [int](Db "SELECT id FROM usuarios WHERE rol='cliente' AND activo=1 ORDER BY id LIMIT 1")
    $script:staffId = [int](Db "SELECT id FROM usuarios WHERE rol='soporte' AND activo=1 ORDER BY id LIMIT 1")
    if ($script:clientId -le 0 -or $script:staffId -le 0) {
        throw 'No hay usuarios sinteticos de cliente y soporte.'
    }

    $users = @{}
    Get-Content -LiteralPath (Join-Path $TestRoot 'secrets\test-users.env') | ForEach-Object {
        if ($_ -match '^([^=]+)=(.*)$') { $users[$matches[1]] = $matches[2] }
    }
    $supportSession = Login $users['SUPPORT_EMAIL'] $users['SUPPORT_PASSWORD']

    $lateId = New-FixtureTicket 'late' 60
    Add-FixtureComment $lateId 'Respuesta publica tardia sintetica' 0 10
    Invoke-WebRequest -Uri ($base + '/ver_ticket.php?id=' + $lateId) -WebSession $supportSession -UseBasicParsing -TimeoutSec 30 | Out-Null
    $lateBefore = Get-TicketField $lateId 'primera_respuesta_at'
    Invoke-Cron | Out-Null
    $lateAfter = Get-TicketField $lateId 'primera_respuesta_at'
    $lateFlag = Get-TicketField $lateId 'sla_vencio_respuesta'
    if ($lateBefore -ne '' -and $lateAfter -ne '' -and $lateFlag -eq '1') {
        Add-Result 'SLA-001_respuesta_tardia_marca_vencimiento' 'PASS' 'La respuesta publica tardia quedo registrada y marco el SLA.'
    } else {
        Add-Result 'SLA-001_respuesta_tardia_marca_vencimiento' 'FAIL' ('Antes=' + $lateBefore + ' despues=' + $lateAfter + ' flag=' + $lateFlag)
    }

    $internalId = New-FixtureTicket 'internal' 60
    Add-FixtureComment $internalId 'Nota interna sintetica' 1 10
    Invoke-WebRequest -Uri ($base + '/ver_ticket.php?id=' + $internalId) -WebSession $supportSession -UseBasicParsing -TimeoutSec 30 | Out-Null
    $internalBefore = Get-TicketField $internalId 'primera_respuesta_at'
    Invoke-Cron | Out-Null
    $internalAfter = Get-TicketField $internalId 'primera_respuesta_at'
    $internalFlag = Get-TicketField $internalId 'sla_vencio_respuesta'
    if ($internalBefore -eq '' -and $internalAfter -eq '' -and $internalFlag -eq '1') {
        Add-Result 'SLA-002_nota_interna_no_responde' 'PASS' 'La nota interna no conto como primera respuesta y el SLA siguio vencido.'
    } else {
        Add-Result 'SLA-002_nota_interna_no_responde' 'FAIL' ('Antes=' + $internalBefore + ' despues=' + $internalAfter + ' flag=' + $internalFlag)
    }

    $onTimeId = New-FixtureTicket 'ontime' 20
    Add-FixtureComment $onTimeId 'Respuesta publica a tiempo sintetica' 0 10
    Invoke-WebRequest -Uri ($base + '/ver_ticket.php?id=' + $onTimeId) -WebSession $supportSession -UseBasicParsing -TimeoutSec 30 | Out-Null
    Invoke-Cron | Out-Null
    $onTimeFirst = Get-TicketField $onTimeId 'primera_respuesta_at'
    $onTimeFlag = Get-TicketField $onTimeId 'sla_vencio_respuesta'
    if ($onTimeFirst -ne '' -and $onTimeFlag -eq '0') {
        Add-Result 'SLA-003_respuesta_a_tiempo_sin_vencimiento' 'PASS' 'La respuesta dentro del plazo no marco vencimiento.'
    } else {
        Add-Result 'SLA-003_respuesta_a_tiempo_sin_vencimiento' 'FAIL' ('primera=' + $onTimeFirst + ' flag=' + $onTimeFlag)
    }

    $resetId = New-FixtureTicket 'reset' 20
    Add-FixtureComment $resetId 'Respuesta publica para normalizar sintetica' 0 10
    $null = Db ("UPDATE tickets SET sla_vencio_respuesta=1 WHERE id=$resetId")
    Invoke-WebRequest -Uri ($base + '/ver_ticket.php?id=' + $resetId) -WebSession $supportSession -UseBasicParsing -TimeoutSec 30 | Out-Null
    Invoke-Cron | Out-Null
    $resetFlag = Get-TicketField $resetId 'sla_vencio_respuesta'
    if ($resetFlag -eq '0') {
        Add-Result 'SLA-004_vencimiento_falso_se_normaliza' 'PASS' 'Un vencimiento previo sin respaldo temporal se normalizo a cero.'
    } else {
        Add-Result 'SLA-004_vencimiento_falso_se_normaliza' 'FAIL' ('flag=' + $resetFlag)
    }

    $mixedId = New-FixtureTicket 'mixed' 60
    Add-FixtureComment $mixedId 'Nota interna anterior sintetica' 1 50
    Add-FixtureComment $mixedId 'Respuesta publica posterior sintetica' 0 10
    Invoke-WebRequest -Uri ($base + '/ver_ticket.php?id=' + $mixedId) -WebSession $supportSession -UseBasicParsing -TimeoutSec 30 | Out-Null
    $mixedMatchesPublic = Get-TicketField $mixedId "CASE WHEN primera_respuesta_at = (SELECT MIN(fecha) FROM comentarios_ticket WHERE ticket_id=$mixedId AND es_interna=0) THEN 1 ELSE 0 END"
    $mixedMatchesInternal = Get-TicketField $mixedId "CASE WHEN primera_respuesta_at = (SELECT MIN(fecha) FROM comentarios_ticket WHERE ticket_id=$mixedId AND es_interna=1) THEN 1 ELSE 0 END"
    if ($mixedMatchesPublic -eq '1' -and $mixedMatchesInternal -eq '0') {
        Add-Result 'SLA-005_backfill_primera_publica' 'PASS' 'El backfill eligio la primera respuesta publica y no la nota interna.'
    } else {
        Add-Result 'SLA-005_backfill_primera_publica' 'FAIL' ('publica=' + $mixedMatchesPublic + ' interna=' + $mixedMatchesInternal)
    }
} catch {
    Add-Result 'sla_setup' 'FAIL' ('No se pudo preparar la regresion SLA: ' + $_.Exception.Message)
} finally {
    Remove-Fixtures
}

$resultPath = Join-Path $TestRoot 'tests\sla-results.json'
$json = $results | ConvertTo-Json -Depth 4
if ([string]::IsNullOrWhiteSpace($json)) { $json = '[]' }
Set-Content -LiteralPath $resultPath -Value $json -Encoding UTF8
foreach ($result in $results) {
    Write-Output ('{0,-48} {1,-5} {2}' -f $result.id, $result.status, $result.detail)
}

$failed = @($results | Where-Object { $_.status -ne 'PASS' })
if ($failed.Count -gt 0) {
    throw ('SLA_REGRESSION_FAILED tests=' + $results.Count + ' failed=' + $failed.Count)
}
Write-Output ('SLA_REGRESSION_OK tests=' + $results.Count + ' results=' + $resultPath)
