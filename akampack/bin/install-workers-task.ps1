param(
    [string]$PhpPath = "C:\xampp\php\php.exe",
    [string]$CmsPath = "C:\xampp\htdocs\akampack"
)

$ErrorActionPreference = "Stop"

if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) {
    throw "PHP executable was not found: $PhpPath"
}
if (-not (Test-Path -LiteralPath $CmsPath -PathType Container)) {
    throw "Kaveh CMS directory was not found: $CmsPath"
}

$workers = @(
    @{
        Name = "Kaveh-CMS-ChatGPT-Orders"
        File = Join-Path $CmsPath "bin\order-chatgpt-worker.php"
        Description = "Publish automatic Kaveh orders to GitHub and import ChatGPT deliveries."
    },
    @{
        Name = "Kaveh-CMS-Multilingual-Build"
        File = Join-Path $CmsPath "bin\multilingual-worker.php"
        Description = "Build multilingual HTML, archives, sitemap and language switchers."
    }
)

$principal = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 10) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

foreach ($worker in $workers) {
    if (-not (Test-Path -LiteralPath $worker.File -PathType Leaf)) {
        throw "Worker file was not found: $($worker.File)"
    }
    $action = New-ScheduledTaskAction -Execute $PhpPath -Argument ('-f "' + $worker.File + '"') -WorkingDirectory $CmsPath
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 2) -RepetitionDuration (New-TimeSpan -Days 3650)
    Register-ScheduledTask -TaskName $worker.Name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description $worker.Description -Force | Out-Null
    Write-Host "Registered: $($worker.Name)"
}

Write-Host "Both Kaveh workers are scheduled every 2 minutes while this Windows user is signed in."
Write-Host "Check Task Scheduler > Task Scheduler Library for the two Kaveh tasks."
