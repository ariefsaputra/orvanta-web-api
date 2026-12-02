param(
    [Parameter(Mandatory = $true)][string] $Archive,
    [Parameter(Mandatory = $true)][string] $TemporaryRoot,
    [Parameter(Mandatory = $true)][string] $Php,
    [ValidateSet('Leave', 'Salary')][string] $Suite = 'Leave'
)

$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$archivePath = (Resolve-Path -LiteralPath $Archive).Path
$temporaryParent = (Resolve-Path -LiteralPath $TemporaryRoot).Path
$phpPath = (Resolve-Path -LiteralPath $Php).Path
if ((Get-FileHash -LiteralPath $archivePath -Algorithm SHA256).Hash -ne 'E401D0420486D91BD14EDA7B6B449498007863CA340991E529ADFF4787352E7E') {
    throw 'MySQL 8.4.3 archive checksum mismatch.'
}
if (Test-Path -LiteralPath (Join-Path $project 'bootstrap\cache\config.php')) {
    throw 'Cached Laravel configuration is unsafe for this integration test.'
}
if (Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue) {
    throw 'Port 3307 is already in use.'
}

$suffix = [guid]::NewGuid().ToString('N')
$directory = Join-Path $temporaryParent ("orvanta-phase-41-" + $suffix)
$server = $null
$test = $null
$failure = $null
$secret = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$guard = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
$database = 'orvanta_phase41_it_' + $suffix
$username = 'orv41_' + $suffix.Substring(0, 20)
$environmentNames = @('APP_ENV', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'ORVANTA_MYSQL_INTEGRATION', 'ORVANTA_MYSQL_TEST_GUARD')
$previousEnvironment = @{}
foreach ($name in $environmentNames) {
    $previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}

function Quote-Argument([string] $value) {
    return '"' + $value.Replace('"', '\"') + '"'
}

function Write-SafeLog([string] $path) {
    if (Test-Path -LiteralPath $path) {
        $text = [System.IO.File]::ReadAllText($path)
        $text = $text.Replace($secret, '[redacted]').Replace($guard, '[redacted]')
        if ($text.Trim()) {
            Write-Host $text
        }
    }
}

function Stop-OwnedProcessTree([int] $processId) {
    $children = @(Get-CimInstance Win32_Process -Filter "ParentProcessId = $processId")
    foreach ($child in $children) {
        Stop-OwnedProcessTree ([int] $child.ProcessId)
    }
    if (Get-Process -Id $processId -ErrorAction SilentlyContinue) {
        Stop-Process -Id $processId -Force -ErrorAction Stop
    }
}

try {
    [System.IO.Directory]::CreateDirectory($directory) | Out-Null
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $acl.SetOwner($identity)
    $acl.SetAccessRuleProtection($true, $false)
    $rule = New-Object System.Security.AccessControl.FileSystemAccessRule(
        $identity, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow'
    )
    $acl.AddAccessRule($rule)
    Set-Acl -LiteralPath $directory -AclObject $acl
    if (-not (Get-Acl -LiteralPath $directory).AreAccessRulesProtected) {
        throw 'Temporary directory ACL is not protected.'
    }

    Expand-Archive -LiteralPath $archivePath -DestinationPath $directory
    $mysqlRoot = Join-Path $directory 'mysql-8.4.3-winx64'
    $mysqld = Join-Path $mysqlRoot 'bin\mysqld.exe'
    $data = Join-Path $directory 'data'
    $init = Join-Path $directory 'bootstrap.sql'
    $initOut = Join-Path $directory 'initialize.stdout.log'
    $initErr = Join-Path $directory 'initialize.stderr.log'
    $serverOut = Join-Path $directory 'server.stdout.log'
    $serverErr = Join-Path $directory 'server.stderr.log'
    $testOut = Join-Path $directory 'test.stdout.log'
    $testErr = Join-Path $directory 'test.stderr.log'
    $testReport = Join-Path $directory 'test-results.xml'
    [System.IO.Directory]::CreateDirectory($data) | Out-Null

    $initializer = Start-Process -FilePath $mysqld -ArgumentList @(
        '--no-defaults', '--initialize-insecure', ('--basedir=' + (Quote-Argument $mysqlRoot)),
        ('--datadir=' + (Quote-Argument $data))
    ) -RedirectStandardOutput $initOut -RedirectStandardError $initErr -PassThru
    $initializer.Handle | Out-Null
    if (-not $initializer.WaitForExit(120000)) {
        Stop-OwnedProcessTree $initializer.Id
        throw 'MySQL initialization timed out.'
    }
    if ($initializer.ExitCode -ne 0) {
        throw "MySQL initialization failed with exit code $($initializer.ExitCode)."
    }

    $sql = @"
ALTER USER 'root'@'localhost' IDENTIFIED BY '$secret';
CREATE DATABASE ``$database`` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER '$username'@'127.0.0.1' IDENTIFIED BY '$secret';
GRANT ALL PRIVILEGES ON ``$database``.* TO '$username'@'127.0.0.1';
CREATE TABLE ``$database``.orvanta_mysql_test_guard (guard_value CHAR(64) PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO ``$database``.orvanta_mysql_test_guard VALUES ('$guard');
"@
    [System.IO.File]::WriteAllText($init, $sql, [System.Text.UTF8Encoding]::new($false))
    $server = Start-Process -FilePath $mysqld -ArgumentList @(
        '--no-defaults', ('--basedir=' + (Quote-Argument $mysqlRoot)), ('--datadir=' + (Quote-Argument $data)),
        '--bind-address=127.0.0.1', '--port=3307', '--mysqlx=0', '--skip-log-bin', '--skip-name-resolve',
        ('--init-file=' + (Quote-Argument $init)), '--console'
    ) -RedirectStandardOutput $serverOut -RedirectStandardError $serverErr -PassThru
    $server.Handle | Out-Null
    $deadline = [DateTime]::UtcNow.AddSeconds(90)
    $ready = $false
    while ([DateTime]::UtcNow -lt $deadline) {
        $listener = Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue
        if ($listener) {
            $ownedProcesses = @(Get-CimInstance Win32_Process -Filter "Name = 'mysqld.exe'" |
                Where-Object { $_.ExecutablePath -eq $mysqld })
            $ownedIds = @($ownedProcesses | ForEach-Object { [int] $_.ProcessId })
            if (@($listener | Where-Object { $ownedIds -notcontains [int] $_.OwningProcess }).Count -gt 0) {
                throw 'Port 3307 is not exclusively owned by the disposable server.'
            }
            $ready = $true
            break
        }
        Start-Sleep -Milliseconds 500
    }
    if (-not $ready) {
        throw 'Disposable MySQL readiness timed out.'
    }
    Remove-Item -LiteralPath $init -Force

    $values = @{
        APP_ENV = 'testing'; DB_CONNECTION = 'mysql'; DB_HOST = '127.0.0.1'; DB_PORT = '3307'
        DB_DATABASE = $database; DB_USERNAME = $username; DB_PASSWORD = $secret; DB_URL = ''
        ORVANTA_MYSQL_INTEGRATION = '1'; ORVANTA_MYSQL_TEST_GUARD = $guard
    }
    foreach ($name in $values.Keys) {
        [Environment]::SetEnvironmentVariable($name, $values[$name], 'Process')
    }
    $testName = if ($Suite -eq 'Salary') { 'EmployeeSalaryMySqlIntegrationTest' } else { 'LeaveReassignmentMySqlIntegrationTest' }
    $test = Start-Process -FilePath $phpPath -WorkingDirectory $project -ArgumentList @(
        'vendor\bin\phpunit', '--no-coverage', '--log-junit', (Quote-Argument $testReport),
        ("tests\Integration\" + $testName + '.php')
    ) -RedirectStandardOutput $testOut -RedirectStandardError $testErr -PassThru
    $test.Handle | Out-Null
    if (-not $test.WaitForExit(300000)) {
        Stop-OwnedProcessTree $test.Id
        throw 'PHPUnit timed out.'
    }
    Write-SafeLog $testOut
    Write-SafeLog $testErr
    if ($test.ExitCode -ne 0) {
        throw "PHPUnit failed with exit code $($test.ExitCode)."
    }
    if (-not (Test-Path -LiteralPath $testReport)) {
        throw 'PHPUnit did not produce its test report.'
    }
    [xml] $report = [System.IO.File]::ReadAllText($testReport)
    $suites = @($report.testsuites.testsuite)
    if ($suites.Count -ne 1 -or
        $suites[0].name -ne ('Tests\Integration\' + $testName) -or
        [int] $suites[0].tests -le 0 -or [int] $suites[0].assertions -le 0 -or
        [int] $suites[0].failures -ne 0 -or [int] $suites[0].errors -ne 0 -or
        [int] $suites[0].skipped -ne 0) {
        throw 'PHPUnit did not complete the guarded MySQL suite successfully.'
    }
    Write-Host "Disposable MySQL 8.4.3 schema: $database"
} catch {
    $failure = $_
} finally {
    if ($test -and -not $test.HasExited) {
        Stop-OwnedProcessTree $test.Id
        $test.WaitForExit()
    }
    if ($mysqld) {
        $ownedProcesses = @(Get-CimInstance Win32_Process -Filter "Name = 'mysqld.exe'" |
            Where-Object { $_.ExecutablePath -eq $mysqld })
        foreach ($ownedProcess in $ownedProcesses) {
            if (Get-Process -Id $ownedProcess.ProcessId -ErrorAction SilentlyContinue) {
                Stop-Process -Id $ownedProcess.ProcessId -Force
            }
        }
        foreach ($ownedProcess in $ownedProcesses) {
            Wait-Process -Id $ownedProcess.ProcessId -Timeout 30 -ErrorAction SilentlyContinue
        }
    }
    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], 'Process')
    }
    if ($failure) {
        $diagnostics = New-Object System.Text.StringBuilder
        $message = $failure.Exception.Message.Replace($secret, '[redacted]').Replace($guard, '[redacted]')
        [void] $diagnostics.AppendLine('Provisioning error: ' + $message)
        Write-Host ('Provisioning error: ' + $message)
        foreach ($path in @($initOut, $initErr, $serverOut, $serverErr, $testOut, $testErr)) {
            if ($path -and (Test-Path -LiteralPath $path)) {
                try {
                    $text = [System.IO.File]::ReadAllText($path).Replace($secret, '[redacted]').Replace($guard, '[redacted]')
                    [void] $diagnostics.AppendLine("`n--- $([System.IO.Path]::GetFileName($path)) ---")
                    [void] $diagnostics.AppendLine($text)
                    if ($text.Trim()) {
                        Write-Host $text
                    }
                } catch {
                    Write-Warning "Unable to read diagnostic log: $path"
                }
            }
        }
        $diagnosticCreated = $false
        try {
            $diagnosticPath = Join-Path $temporaryParent ("orvanta-phase-41-diagnostic-" + $suffix + '.log')
            $file = [System.IO.File]::Open($diagnosticPath, [System.IO.FileMode]::CreateNew, [System.IO.FileAccess]::Write, [System.IO.FileShare]::None)
            $diagnosticCreated = $true
            $file.Dispose()
            $fileAcl = New-Object System.Security.AccessControl.FileSecurity
            $fileAcl.SetOwner($identity)
            $fileAcl.SetAccessRuleProtection($true, $false)
            $fileAcl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', 'Allow')))
            Set-Acl -LiteralPath $diagnosticPath -AclObject $fileAcl
            [System.IO.File]::WriteAllText($diagnosticPath, $diagnostics.ToString())
            Write-Host "Sanitized diagnostic log: $diagnosticPath"
        } catch {
            Write-Warning "Unable to save the sanitized diagnostic log: $($_.Exception.Message)"
            if ($diagnosticCreated) {
                Remove-Item -LiteralPath $diagnosticPath -Force -ErrorAction Continue
            }
        }
    }
    $cleanupDeadline = [DateTime]::UtcNow.AddSeconds(30)
    while ((Test-Path -LiteralPath $directory) -and [DateTime]::UtcNow -lt $cleanupDeadline) {
        try {
            Remove-Item -LiteralPath $directory -Recurse -Force -ErrorAction Stop
        } catch {
            if ([DateTime]::UtcNow -ge $cleanupDeadline) {
                throw
            }
            Start-Sleep -Milliseconds 500
        }
    }
    if (Test-Path -LiteralPath $directory) {
        throw 'Temporary directory cleanup failed.'
    }
    Write-Host 'Disposable MySQL resources removed.'
}
if ($failure) {
    throw $failure
}
