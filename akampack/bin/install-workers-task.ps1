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
        IntervalMinutes = 2
    },
    @{
        Name = "Kaveh-CMS-Multilingual-Build"
        File = Join-Path $CmsPath "bin\multilingual-worker.php"
        Description = "Build multilingual HTML, archives, sitemap and language switchers."
        IntervalMinutes = 2
    },
    @{
        Name = "Kaveh-CMS-Content-Studio"
        File = Join-Path $CmsPath "modules\content_studio\worker.php"
        Description = "Run scheduled website publishing jobs for Content Studio; social publishing runs in the independent core worker."
        IntervalMinutes = 1
    },
    @{
        Name = "Kaveh-CMS-Social-Publishing"
        File = Join-Path $CmsPath "bin\\social-worker.php"
        Description = "Publish destination-owned social queue items using the CMS core connections."
        IntervalMinutes = 1
    },
    @{
        Name = "Kaveh-CMS-Google-Reports"
        File = Join-Path $CmsPath "modules\google_reports\worker.php"
        Description = "Process queued manual and scheduled Google Analytics and Search Console reports and submit analysis packages."
        IntervalMinutes = 5
    }
)

$principal = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 10) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$googleReportsSettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 60) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

foreach ($worker in $workers) {
    if (-not (Test-Path -LiteralPath $worker.File -PathType Leaf)) {
        throw "Worker file was not found: $($worker.File)"
    }
    $action = New-ScheduledTaskAction -Execute $PhpPath -Argument ('-f "' + $worker.File + '"') -WorkingDirectory $CmsPath
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes $worker.IntervalMinutes) -RepetitionDuration (New-TimeSpan -Days 3650)
    $taskSettings = if ($worker.Name -eq "Kaveh-CMS-Google-Reports") { $googleReportsSettings } else { $settings }
    Register-ScheduledTask -TaskName $worker.Name -Action $action -Trigger $trigger -Settings $taskSettings -Principal $principal -Description $worker.Description -Force | Out-Null
    $lastRunBefore = (Get-ScheduledTaskInfo -TaskName $worker.Name).LastRunTime
    try {
        Start-ScheduledTask -TaskName $worker.Name
    } catch {
        throw "Task was registered but could not be started now: $($worker.Name). Check Task Scheduler service and the current Windows user session. $($_.Exception.Message)"
    }
    $started = $false
    for ($attempt = 0; $attempt -lt 20; $attempt++) {
        Start-Sleep -Seconds 1
        $taskInfo = Get-ScheduledTaskInfo -TaskName $worker.Name
        if ($taskInfo.LastRunTime -gt $lastRunBefore) {
            $started = $true
            break
        }
    }
    if (-not $started) {
        $taskState = (Get-ScheduledTask -TaskName $worker.Name).State
        throw "Task was registered but Windows did not confirm a new execution: $($worker.Name) (state: $taskState). Check Task Scheduler > History and the task's Last Run Result."
    }
    Write-Host "Registered and started: $($worker.Name) (last result: $($taskInfo.LastTaskResult))"
}

Write-Host "Kaveh background workers are scheduled while this Windows user is signed in and each task has been started once for an immediate execution check. Order and multilingual workers run every 2 minutes; Content Studio and Social Publishing each run every minute; Google Reports processes queued jobs and checks its schedule every 5 minutes (60-minute execution limit)."
Write-Host "Check Task Scheduler > Task Scheduler Library for the five Kaveh tasks."
