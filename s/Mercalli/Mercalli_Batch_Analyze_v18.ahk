#Requires AutoHotkey v2.0
#SingleInstance Force
#MaxThreads 20
#MaxThreadsPerHotkey 1
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v18 - UI Automation Analyze text detection
; F8          Start / toggle stop
; F9          Stop batch
; Ctrl+Alt+F8 Exit
; Required files beside this script:
;   MercalliTitle.png  (compact title template)

global Running := false
global TimeoutSeconds := 1800
global TitleImage := A_ScriptDir "\MercalliTitle.png"

$F8::{
    global Running, TitleImage

    if Running {
        Running := false
        ToolTip "Mercalli: stopping..."
        SetTimer () => ToolTip(), -1200
        return
    }

    hwnd := WinExist("Adobe Premiere Pro")
    if !hwnd {
        MsgBox "اول Premiere Pro را باز کن.", "Mercalli Batch", "Icon!"
        return
    }

    if !FileExist(TitleImage) {
        MsgBox("فایل MercalliTitle.png باید کنار اسکریپت باشد.",
            "Mercalli Batch", "Icon!")
        return
    }

    result := InputBox("چند کلیپ را آنالیز کنم؟", "Mercalli Batch", "w300 h130", "2")
    if result.Result != "OK"
        return

    if !RegExMatch(result.Value, "^\d+$") || Integer(result.Value) < 1 {
        MsgBox "تعداد کلیپ باید عدد مثبت باشد.", "Mercalli Batch", "Icon!"
        return
    }

    Running := true
    SetTimer () => BatchAnalyze(hwnd, Integer(result.Value)), -100
}

$F9::{
    global Running
    Running := false
    ToolTip "Mercalli: توقف درخواست شد"
    SetTimer () => ToolTip(), -1200
}

^!F8::ExitApp

BatchAnalyze(hwnd, total) {
    global Running, TimeoutSeconds, TitleImage

    completed := 0

    Loop total {
        if !Running
            break

        if !WinExist("ahk_id " hwnd) {
            Running := false
            MsgBox "پنجره Premiere بسته شده.", "Mercalli Batch", "Icon!"
            return
        }

        WinActivate "ahk_id " hwnd
        if !WinWaitActive("ahk_id " hwnd,, 5) {
            Running := false
            MsgBox "پنجره Premiere فعال نشد.", "Mercalli Batch", "Icon!"
            return
        }

        ; Preserve the working v8 timeline navigation sequence.
        Send "+3"
        if !WaitRunning(250)
            break
        Send "d"
        if !WaitRunning(350)
            break
        Send "+5"
        if !WaitRunning(650)
            break

        ; Find and click the Mercalli effect title to select the effect.
        if !FindImageInPremiereAndClick(hwnd, TitleImage, 145, 27) {
            if !Running
                break
            Running := false
            MsgBox("هدر Mercalli پیدا نشد. Effect Controls را باز و عنوان Mercalli 4.0 را قابل مشاهده کن.",
                "Mercalli Batch", "Icon!")
            return
        }

        if !WaitRunning(350)
            break

        ; Snapshot progress dialogs before clicking Analyze.
        oldDialogs := Map()
        for dialogHwnd in WinGetList("ahk_class #32770") {
            if IsMercalliProgressWindow(dialogHwnd)
                oldDialogs[dialogHwnd] := true
        }

        if !Running
            break

        ; Search the visible accessibility tree for the actual Analyze text/button.
        if !FindAndClickAnalyzeUIA(hwnd) {
            if !Running
                break
            Running := false
            MsgBox("متن یا دکمه Analyze در UI Automation پیدا نشد. اگر دکمه دیده می‌شود ولی پیدا نمی‌شود، احتمالاً Premiere آن را به ویندوز ارائه نمی‌کند.",
                "Mercalli Batch", "Icon!")
            return
        }

        progressHwnd := WaitForMercalliProgress(oldDialogs, 15)
        if !Running
            break

        if !progressHwnd {
            Running := false
            MsgBox("پنجره پیشرفت Mercalli شناسایی نشد؛ بررسی کن Analyze اجرا شده باشد.",
                "Mercalli Batch", "Icon!")
            return
        }

        started := A_TickCount
        while Running && WinExist("ahk_id " progressHwnd) {
            if A_TickCount - started > TimeoutSeconds * 1000 {
                Running := false
                MsgBox "زمان تحلیل از حد مجاز گذشت؛ اسکریپت متوقف شد.", "Mercalli Batch", "Icon!"
                return
            }
            Sleep 200
        }

        if !Running
            break

        completed := A_Index
        ToolTip "Mercalli: " completed " / " total " complete"
        if !WaitRunning(450)
            break

        if A_Index < total {
            WinActivate "ahk_id " hwnd
            if !WinWaitActive("ahk_id " hwnd,, 5) {
                Running := false
                MsgBox "پنجره Premiere دوباره فعال نشد.", "Mercalli Batch", "Icon!"
                return
            }

            Send "+3"
            if !WaitRunning(200)
                break
            Send "{Down}"
            if !WaitRunning(300)
                break
        }
    }

    wasStopped := !Running
    Running := false
    if wasStopped {
        ToolTip "Mercalli: stopped (" completed " complete)"
    } else {
        ToolTip "Mercalli: finished"
    }
    SetTimer () => ToolTip(), -1800
}

FindImageInPremiereAndClick(hwnd, imagePath, offsetX, offsetY) {
    global Running

    if !Running || !FileExist(imagePath)
        return false

    WinGetPos &wx, &wy, &ww, &wh, "ahk_id " hwnd
    windowRight := wx + ww
    windowBottom := wy + wh

    ; Intersect Premiere's bounds with each monitor. This handles
    ; negative monitor origins and avoids scanning unrelated screens.
    variations := [30, 55, 80, 110]
    monitorCount := MonitorGetCount()

    Loop monitorCount {
        if !Running
            return false

        try {
            MonitorGet(A_Index, &ml, &mt, &mr, &mb)
        } catch {
            continue
        }

        left := Max(wx, ml)
        top := Max(wy, mt)
        right := Min(windowRight, mr)
        bottom := Min(windowBottom, mb)

        if right <= left || bottom <= top
            continue

        for variation in variations {
            if !Running
                return false

            try {
                found := ImageSearch(&fx, &fy, left, top, right - 1, bottom - 1,
                    "*" . variation . " " . imagePath)
            } catch {
                found := false
            }

            if !Running
                return false

            if found {
                Click fx + offsetX, fy + offsetY
                return true
            }
            Sleep 20
        }
    }

    return false
}


FindAndClickAnalyzeUIA(hwnd) {
    global Running

    if !Running
        return false

    psPath := A_Temp "\Mercalli_FindAnalyze_v18.ps1"
    resultPath := A_Temp "\Mercalli_FindAnalyze_v18_result.txt"

    psLines := [
        "(",
        "param([long]$Hwnd, [string]$OutFile)",
        "try {",
        "    Add-Type -AssemblyName UIAutomationClient",
        "    Add-Type -AssemblyName UIAutomationTypes",
        "    $root = [System.Windows.Automation.AutomationElement]::FromHandle([IntPtr]$Hwnd)",
        "    if ($null -eq $root) { throw 'Premiere UIA root unavailable' }",
        "",
        "    $all = $root.FindAll(",
        "        [System.Windows.Automation.TreeScope]::Descendants,",
        "        [System.Windows.Automation.Condition]::TrueCondition",
        "    )",
        "",
        "    foreach ($item in $all) {",
        "        $name = ''",
        "        try { $name = $item.Current.Name } catch {}",
        "        if ($name -and $name.Trim() -ieq 'Analyze') {",
        "            $candidate = $item",
        "            for ($level = 0; $level -lt 4 -and $null -ne $candidate; $level++) {",
        "                $pattern = $null",
        "                try {",
        "                    if ($candidate.TryGetCurrentPattern(",
        "                        [System.Windows.Automation.InvokePattern]::Pattern,",
        "                        [ref]$pattern",
        "                    )) {",
        "                        $pattern.Invoke()",
        "                        Set-Content -LiteralPath $OutFile -Value 'OK' -Encoding ASCII",
        "                        exit 0",
        "                    }",
        "                } catch {}",
        "",
        "                try {",
        "                    $rect = $candidate.Current.BoundingRectangle",
        "                    if (-not $rect.IsEmpty -and $rect.Width -gt 1 -and $rect.Height -gt 1) {",
        "                        $x = [int]($rect.Left + $rect.Width / 2)",
        "                        $y = [int]($rect.Top + $rect.Height / 2)",
        "                        Set-Content -LiteralPath $OutFile -Value ('CLICK|' + $x + '|' + $y) -Encoding ASCII",
        "                        exit 0",
        "                    }",
        "                } catch {}",
        "",
        "                try {",
        "                    $candidate = [System.Windows.Automation.TreeWalker]::ControlViewWalker.GetParent($candidate)",
        "                } catch { $candidate = $null }",
        "            }",
        "        }",
        "    }",
        "    Set-Content -LiteralPath $OutFile -Value 'NOT_FOUND' -Encoding ASCII",
        "    exit 2",
        "} catch {",
        "    Set-Content -LiteralPath $OutFile -Value ('ERROR|' + $_.Exception.Message) -Encoding UTF8",
        "    exit 3",
        "}"
    ]
    psCode := ""
    for psLine in psLines
        psCode .= psLine "`n"

    try {
        if FileExist(resultPath)
            FileDelete resultPath
        if FileExist(psPath)
            FileDelete psPath
        FileAppend psCode, psPath, "UTF-8"

        psCommand := 'powershell.exe -NoProfile -STA -ExecutionPolicy Bypass -File "' psPath '" ' hwnd ' "' resultPath '"'
        RunWait psCommand, , "Hide"

        if !Running
            return false
        if !FileExist(resultPath)
            return false

        result := Trim(FileRead(resultPath, "UTF-8"))
        if (result = "OK")
            return true

        if RegExMatch(result, "^CLICK\|(-?\d+)\|(-?\d+)$", &m) {
            Click Integer(m[1]), Integer(m[2])
            return true
        }

        return false
    } catch {
        return false
    } finally {
        try FileDelete psPath
        try FileDelete resultPath
    }
}

WaitForMercalliProgress(oldDialogs, timeoutSeconds) {
    global Running
    deadline := A_TickCount + timeoutSeconds * 1000

    while Running && A_TickCount < deadline {
        for hwnd in WinGetList("ahk_class #32770") {
            if !Running
                return 0
            if oldDialogs.Has(hwnd)
                continue
            if IsMercalliProgressWindow(hwnd)
                return hwnd
        }
        Sleep 100
    }
    return 0
}

IsMercalliProgressWindow(hwnd) {
    try {
        if WinGetClass("ahk_id " hwnd) != "#32770"
            return false
        WinGetPos &x, &y, &w, &h, "ahk_id " hwnd
        if (w < 450 || w > 900 || h < 140 || h > 420)
            return false
        for control in WinGetControls("ahk_id " hwnd) {
            if InStr(control, "msctls_progress")
                return true
        }
    }
    return false
}

WaitRunning(milliseconds) {
    global Running
    endAt := A_TickCount + milliseconds
    while Running && A_TickCount < endAt
        Sleep 25
    return Running
}
