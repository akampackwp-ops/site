#Requires AutoHotkey v2.0
#SingleInstance Force
#MaxThreads 20
#MaxThreadsPerHotkey 1
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v16
; F8          Start / toggle stop
; F9          Stop batch
; Ctrl+Alt+F8 Exit
; Required files beside this script:
;   MercalliTitle.png  (compact title template)
;   Analyze.png        (Analyze button template)

global Running := false
global TimeoutSeconds := 1800
global TitleImage := A_ScriptDir "\MercalliTitle.png"
global AnalyzeImage := A_ScriptDir "\Analyze.png"

$F8::{
    global Running, TitleImage, AnalyzeImage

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

    if !FileExist(TitleImage) || !FileExist(AnalyzeImage) {
        MsgBox("فایل‌های MercalliTitle.png و Analyze.png باید کنار اسکریپت باشند.",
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
    global Running, TimeoutSeconds, TitleImage, AnalyzeImage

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

        ; Find the button image and click its center.
        if !FindImageInPremiereAndClick(hwnd, AnalyzeImage, 59, 19) {
            if !Running
                break
            Running := false
            MsgBox("دکمه Analyze پیدا نشد. دکمه باید در Effect Controls کاملاً دیده شود.",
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
    global Running, AnalyzeImage

    if !Running || !FileExist(imagePath)
        return false

    WinGetPos &wx, &wy, &ww, &wh, "ahk_id " hwnd
    windowRight := wx + ww
    windowBottom := wy + wh

    ; Intersect Premiere's bounds with each monitor. This handles
    ; negative monitor origins and avoids scanning unrelated screens.
    ; Search with broader color tolerance and several template sizes.
    ; Analyze is searched across each complete monitor, not only Premiere's
    ; outer window bounds, because docked/plugin panels can extend beyond them.
    variations := [35, 60, 90, 125, 160]
    isAnalyzeImage := (imagePath = AnalyzeImage)
    templateSizes := isAnalyzeImage
        ? [[118, 38], [106, 34], [130, 42], [142, 46], [94, 30], [160, 52], [177, 57]]
        : [[0, 0]]
    monitorCount := MonitorGetCount()

    Loop monitorCount {
        if !Running
            return false

        try {
            MonitorGet(A_Index, &ml, &mt, &mr, &mb)
        } catch {
            continue
        }

        if isAnalyzeImage {
            ; The Analyze control may be hosted/rendered outside the main
            ; Premiere window rectangle. Search the full visible monitor.
            left := ml
            top := mt
            right := mr
            bottom := mb
        } else {
            left := Max(wx, ml)
            top := Max(wy, mt)
            right := Min(windowRight, mr)
            bottom := Min(windowBottom, mb)
        }

        if right <= left || bottom <= top
            continue

        for size in templateSizes {
            if !Running
                return false

            for variation in variations {
                if !Running
                    return false

                if (size[1] = 0) {
                    searchOptions := "*" variation " " imagePath
                } else {
                    searchOptions := "*" variation " *w" size[1] " *h" size[2] " " imagePath
                }

                try {
                    found := ImageSearch(&fx, &fy, left, top, right - 1, bottom - 1, searchOptions)
                } catch {
                    found := false
                }

                if !Running
                    return false

                if found {
                    if (size[1] = 0) {
                        Click fx + offsetX, fy + offsetY
                    } else {
                        ; Click the center of the matched Analyze template.
                        Click fx + Round(size[1] / 2), fy + Round(size[2] / 2)
                    }
                    return true
                }
                Sleep 15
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
