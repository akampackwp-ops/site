#Requires AutoHotkey v2.0
#SingleInstance Force
#MaxThreads 20
#MaxThreadsPerHotkey 1
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v12
; F8          Start / Stop
; F9          Immediate safe stop
; Ctrl+Alt+F8 Exit
; Required beside this script: Analyze.png (118x38)

global Running := false
global TimeoutSeconds := 1800
global AnalyzeImage := A_ScriptDir "\Analyze.png"

F8::{
    global Running, AnalyzeImage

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

    if !FileExist(AnalyzeImage) {
        MsgBox "فایل Analyze.png کنار اسکریپت پیدا نشد.", "Mercalli Batch", "Icon!"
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

F9::{
    global Running
    Running := false
    ToolTip "Mercalli: متوقف شد"
    SetTimer () => ToolTip(), -1200
}

^!F8::ExitApp

BatchAnalyze(hwnd, total) {
    global Running, TimeoutSeconds, AnalyzeImage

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

        ; Preserve the working v8 keyboard/navigation sequence.
        Send "+3"
        if !WaitRunning(250)
            break
        Send "d"
        if !WaitRunning(350)
            break
        Send "+5"
        if !WaitRunning(600)
            break

        ; Snapshot dialogs BEFORE clicking. The previous script did this
        ; after the click, so a fast-opening dialog could be marked as old.
        oldDialogs := Map()
        for dialogHwnd in WinGetList("ahk_class #32770") {
            if IsMercalliProgressWindow(dialogHwnd)
                oldDialogs[dialogHwnd] := true
        }

        if !Running
            break

        if !FindAndClickAnalyze(AnalyzeImage) {
            if !Running
                break
            Running := false
            MsgBox("دکمه Analyze پیدا نشد." Chr(10) Chr(10)
                "مطمئن شو Effect Controls باز است و دکمه Analyze دیده می‌شود.",
                "Mercalli Batch", "Icon!")
            return
        }

        if !Running
            break

        progressHwnd := WaitForMercalliProgress(oldDialogs, 15)
        if !Running
            break

        if !progressHwnd {
            Running := false
            MsgBox("پنجره پیشرفت Mercalli شناسایی نشد." Chr(10) Chr(10)
                "بررسی کن کلیک روی Analyze انجام شده باشد.",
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

        ToolTip "Mercalli: " A_Index " / " total " complete"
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

    Running := false
    ToolTip "Mercalli: finished"
    SetTimer () => ToolTip(), -1500
}

FindAndClickAnalyze(imagePath) {
    global Running

    if !FileExist(imagePath)
        return false

    ; Search monitors separately, including negative virtual-screen origins.
    ; Search the actual Analyze button, not the large header plus an offset.
    variations := [20, 40, 60, 80]
    monitorCount := MonitorGetCount()

    Loop monitorCount {
        if !Running
            return false

        try {
            MonitorGet(A_Index, &left, &top, &right, &bottom)
        } catch {
            continue
        }

        for variation in variations {
            if !Running
                return false

            try {
                found := ImageSearch(&foundX, &foundY, left, top,
                    right - 1, bottom - 1, "*" variation " " imagePath)
            } catch {
                found := false
            }

            if !Running
                return false

            if found {
                Click foundX + 59, foundY + 19
                return true
            }
        }
    }

    return false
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
