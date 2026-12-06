#Requires AutoHotkey v2.0
#SingleInstance Force
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v11
; F8          Start / Stop
; F9          Stop
; Ctrl+Alt+F8 Exit
;
; Required file beside this script:
; MercalliHeader.png
;
; The template image contains both the Mercalli effect
; and its Analyze button.
; Analyze button center in the template: approx. 632, 228.

global Running := false
global TimeoutSeconds := 1800

global AnalyzeOffsetX := 632
global AnalyzeOffsetY := 228

F8::{
    global Running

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

    imagePath := A_ScriptDir "\MercalliHeader.png"

    if !FileExist(imagePath) {
        MsgBox(
            "فایل MercalliHeader.png کنار اسکریپت پیدا نشد.",
            "Mercalli Batch",
            "Icon!"
        )
        return
    }

    result := InputBox(
        "چند کلیپ را آنالیز کنم؟",
        "Mercalli Batch",
        "w300 h130",
        "2"
    )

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
    SetTimer () => ToolTip(), -1500
}

^!F8::ExitApp

BatchAnalyze(hwnd, total) {
    global Running, TimeoutSeconds

    imagePath := A_ScriptDir "\MercalliHeader.png"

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

        ; Select clip at the playhead.
        Send "+3"
        Sleep 250
        Send "d"
        Sleep 350

        ; Open Effect Controls.
        Send "+5"
        Sleep 600

        ; Find the Mercalli effect image and click Analyze
        ; at its relative position inside the image.
        if !FindMercalliAndClickAnalyze(imagePath) {
            Running := false
            MsgBox(
                "تصویر Mercalli همراه دکمه Analyze پیدا نشد.`n`n"
                "مطمئن شو افکت کامل و دکمه Analyze روی صفحه دیده می‌شوند.",
                "Mercalli Batch",
                "Icon!"
            )
            return
        }

        ; Remember existing progress dialogs.
        oldDialogs := Map()

        for dialogHwnd in WinGetList("ahk_class #32770") {
            if IsMercalliProgressWindow(dialogHwnd)
                oldDialogs[dialogHwnd] := true
        }

        ; Wait for a new Mercalli progress dialog.
        progressHwnd := WaitForMercalliProgress(oldDialogs, 15)

        if !progressHwnd {
            Running := false
            MsgBox(
                "پنجره پیشرفت Mercalli شناسایی نشد.`n`n"
                "بررسی کن کلیک روی Analyze انجام شده باشد.",
                "Mercalli Batch",
                "Icon!"
            )
            return
        }

        started := A_TickCount

        while Running && WinExist("ahk_id " progressHwnd) {
            if A_TickCount - started > TimeoutSeconds * 1000 {
                Running := false
                MsgBox "Mercalli analysis exceeded the timeout; stopped.", "Mercalli Batch", "Icon!"
                return
            }

            Sleep 250
        }

        if !Running
            break

        ToolTip "Mercalli: " A_Index " / " total " complete"
        Sleep 450

        if A_Index < total {
            ; Move to next edit point.
            WinActivate "ahk_id " hwnd
            WinWaitActive "ahk_id " hwnd,, 5

            Send "+3"
            Sleep 200
            Send "{Down}"
            Sleep 300
        }
    }

    Running := false
    ToolTip "Mercalli: finished"
    SetTimer () => ToolTip(), -1800
}

FindMercalliAndClickAnalyze(imagePath) {
    global AnalyzeOffsetX, AnalyzeOffsetY

    if !FileExist(imagePath)
        return false

    monitorCount := MonitorGetCount()

    ; Try progressively higher image variation.
    variations := [40, 70, 100, 130, 160]

    Loop monitorCount {
        monitorIndex := A_Index

        try {
            MonitorGet(
                monitorIndex,
                &left,
                &top,
                &right,
                &bottom
            )
        } catch {
            continue
        }

        for variation in variations {
            try {
                if ImageSearch(
                    &foundX,
                    &foundY,
                    left,
                    top,
                    right,
                    bottom,
                    "*" variation " " imagePath
                ) {
                    ; Click Analyze at its position inside the template.
                    Click foundX + AnalyzeOffsetX, foundY + AnalyzeOffsetY
                    return true
                }
            }
        }
    }

    return false
}

WaitForMercalliProgress(oldDialogs, timeoutSeconds) {
    deadline := A_TickCount + timeoutSeconds * 1000

    while A_TickCount < deadline {
        for hwnd in WinGetList("ahk_class #32770") {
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

        controls := WinGetControls("ahk_id " hwnd)

        for control in controls {
            if InStr(control, "msctls_progress")
                return true
        }
    }

    return false
}