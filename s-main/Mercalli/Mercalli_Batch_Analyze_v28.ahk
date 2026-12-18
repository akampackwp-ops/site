#Requires AutoHotkey v2.0
#SingleInstance Force
#MaxThreads 20
#MaxThreadsPerHotkey 1
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v28
; F8          Start / toggle stop
; F9          Stop batch
; Ctrl+Alt+F8 Exit
; Required files beside this script:
;   Analyze.png  (Analyze button template)

global Running := false
global TimeoutSeconds := 1800
global AnalyzeImage := A_ScriptDir "\Analyze.png"

$F8::{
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
        MsgBox("فایل Analyze.png باید کنار اسکریپت باشد.",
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
    global Running, TimeoutSeconds, AnalyzeImage

    completed := 0
    analyzeClickX := 0
    analyzeClickY := 0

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

        ; Prepare Premiere panels for the first clip and keep the
        ; same panel layout for subsequent clips.
        Send "+3"
        if !WaitRunning(250)
            break
        Send "d"
        if !WaitRunning(350)
            break
        Send "+5"
        if !WaitRunning(650)
            break

        ; Find the Analyze button itself, independent of Motion/Opacity/Time Remapping.
        ; Save its screen position and reuse it for subsequent clips.
        if (analyzeClickX = 0) {
            analyzeMatch := FindAnalyzeButton(hwnd, AnalyzeImage)
            if !analyzeMatch {
                if !Running
                    break
                Running := false
                MsgBox("دکمه Analyze پیدا نشد. مطمئن شو افکت Mercalli باز است و دکمه Analyze دیده می‌شود.",
                    "Mercalli Batch", "Icon!")
                return
            }

            analyzeClickX := analyzeMatch.x
            analyzeClickY := analyzeMatch.y

            if !WaitRunning(100)
                break
        }

        ; Snapshot existing progress dialogs BEFORE clicking Analyze.
        oldDialogs := Map()
        for dialogHwnd in WinGetList("ahk_class #32770") {
            if IsMercalliProgressWindow(dialogHwnd)
                oldDialogs[dialogHwnd] := true
        }

        if !Running
            break
        Click analyzeClickX, analyzeClickY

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
        if !WaitRunning(250)
            break

        if A_Index < total {
            WinActivate "ahk_id " hwnd
            if !WinWaitActive("ahk_id " hwnd,, 5) {
                Running := false
                MsgBox "پنجره Premiere دوباره فعال نشد.", "Mercalli Batch", "Icon!"
                return
            }

            ; Select the next timeline clip; do not revisit the Mercalli title.
            Send "+3"
            if !WaitRunning(120)
                break
            Send "{Down}"
            if !WaitRunning(150)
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

FindAnalyzeButton(hwnd, imagePath) {
    global Running

    if !Running || !FileExist(imagePath)
        return false

    WinGetPos &wx, &wy, &ww, &wh, "ahk_id " hwnd
    windowRight := wx + ww
    windowBottom := wy + wh

    ; Search the full height of the Effect Controls column.
    ; No interaction with Motion, Opacity, or Time Remapping.
    searchLeft := wx
    searchRight := Min(windowRight, wx + Round(ww * 0.35))

    variations := [20, 35, 50, 70, 90, 120]
    monitorCount := MonitorGetCount()

    Loop 5 {
        if !Running
            return false

        Loop monitorCount {
            if !Running
                return false

            try {
                MonitorGet(A_Index, &ml, &mt, &mr, &mb)
            } catch {
                continue
            }

            left := Max(searchLeft, ml)
            top := Max(wy, mt)
            right := Min(searchRight, mr)
            bottom := Min(windowBottom, mb)

            if right <= left || bottom <= top
                continue

            for variation in variations {
                if !Running
                    return false

                try {
                    found := ImageSearch(&fx, &fy, left, top, right - 1, bottom - 1,
                        "*" variation " " imagePath)
                } catch {
                    found := false
                }

                if !Running
                    return false

                if found {
                    ; Analyze.png is 143x30; click its center.
                    clickX := fx + 71
                    clickY := fy + 15
                    return {x: clickX, y: clickY}
                }
            }
        }

        if !WaitRunning(200)
            return false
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
