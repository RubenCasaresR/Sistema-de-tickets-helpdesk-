param(
    [string]$TestRoot = (Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env')
)

$ErrorActionPreference = 'Stop'
$smoke = Join-Path $TestRoot 'tests\smoke.ps1'
$resultPath = Join-Path $TestRoot 'tests\smoke-results.json'
$baselinePath = Join-Path $PSScriptRoot 'regression-baseline.json'

function Read-JsonArray([string]$path) {
    $parsed = Get-Content -LiteralPath $path -Raw | ConvertFrom-Json
    $items = New-Object System.Collections.Generic.List[object]
    foreach ($item in $parsed) {
        $items.Add($item)
    }
    return $items.ToArray()
}

if (-not (Test-Path -LiteralPath $smoke)) {
    throw 'No existe el smoke del entorno aislado.'
}
if (-not (Test-Path -LiteralPath $baselinePath)) {
    throw 'No existe la linea base de regresion por identificador.'
}

& $smoke
if (-not (Test-Path -LiteralPath $resultPath)) {
    throw 'El smoke no genero resultados.'
}

$baseline = @(Read-JsonArray $baselinePath)
$results = @(Read-JsonArray $resultPath)
$ranks = @{
    'BLOCKED' = 1
    'KNOWN BUG' = 2
    'PASS' = 3
}

$baselineIds = @($baseline | ForEach-Object { $_.id })
$resultIds = @($results | ForEach-Object { $_.id })
$duplicateBaseline = @($baselineIds | Group-Object | Where-Object { $_.Count -gt 1 })
$duplicateResults = @($resultIds | Group-Object | Where-Object { $_.Count -gt 1 })
$missing = @($baselineIds | Where-Object { $resultIds -notcontains $_ })
$unexpected = @($resultIds | Where-Object { $baselineIds -notcontains $_ })
if ($duplicateBaseline.Count -gt 0 -or $duplicateResults.Count -gt 0) {
    throw 'La regresion contiene identificadores duplicados.'
}
if ($missing.Count -gt 0 -or $unexpected.Count -gt 0) {
    throw ('La regresion no conserva el conjunto de identificadores: faltan=' + $missing.Count + ' inesperados=' + $unexpected.Count)
}

$regressions = New-Object System.Collections.Generic.List[string]
$improvements = New-Object System.Collections.Generic.List[string]
foreach ($expected in $baseline) {
    if (-not $ranks.ContainsKey($expected.status)) {
        throw ('Estado no reconocido en la linea base para ' + $expected.id + '.')
    }
    $actual = @($results | Where-Object { $_.id -eq $expected.id })
    if ($actual.Count -ne 1) {
        throw ('No hay un unico resultado para ' + $expected.id + '.')
    }
    $actualStatus = [string]$actual[0].status
    if (-not $ranks.ContainsKey($actualStatus)) {
        $regressions.Add($expected.id + ': ' + $actualStatus)
        continue
    }
    if ($ranks[$actualStatus] -lt $ranks[$expected.status]) {
        $regressions.Add($expected.id + ': ' + $expected.status + ' -> ' + $actualStatus)
    } elseif ($ranks[$actualStatus] -gt $ranks[$expected.status]) {
        $improvements.Add($expected.id + ': ' + $expected.status + ' -> ' + $actualStatus)
    }
}

if ($regressions.Count -gt 0) {
    throw ('Regresiones detectadas por identificador: ' + ($regressions -join '; '))
}

Write-Output ('REGRESSION_OK ids=' + $baseline.Count + ' improvements=' + $improvements.Count)
if ($improvements.Count -gt 0) {
    Write-Output ('IMPROVEMENTS ' + ($improvements -join '; '))
}
