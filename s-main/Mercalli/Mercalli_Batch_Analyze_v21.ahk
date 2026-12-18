#Requires AutoHotkey v2.0
#SingleInstance Force
#MaxThreads 50
#MaxThreadsPerHotkey 2
#UseHook
SetTitleMatchMode 2
CoordMode "Mouse", "Screen"
CoordMode "Pixel", "Screen"

; Mercalli Batch Analyze v21 - direct Analyze click using MercalliLogo.png
; F8          Start / toggle stop
; F9          Stop batch
; Ctrl+Alt+F8 Exit
; Required files beside this script:
;   MercalliLogo.png (Mercalli header + logo + Analyze button template)

global Running := false
global TimeoutSeconds := 1800
global LogoImage := A_ScriptDir "\MercalliLogo.png"

$F8::{
    global Running, LogoImage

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

    if !FileExist(LogoImage) {
        MsgBox("فایل MercalliLogo.png باید کنار اسکریپت باشد.",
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
    global Running, TimeoutSeconds, LogoImage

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

        ; Snapshot progress dialogs before clicking Analyze.
        oldDialogs := Map()
        for dialogHwnd in WinGetList("ahk_class #32770") {
            if IsMercalliProgressWindow(dialogHwnd)
                oldDialogs[dialogHwnd] := true
        }

        if !Running
            break

        ; Find the complete MercalliLogo template and click Analyze directly.
        if !FindLogoAndClickAnalyze(hwnd, LogoImage) {
            if !Running
                break
            Running := false
            MsgBox("تصویر MercalliLogo.png پیدا نشد. لوگو و دکمه Analyze باید کامل دیده شوند.",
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

FindLogoAndClickAnalyze(hwnd, imagePath) {
    global Running

    if !Running || !FileExist(imagePath)
        return false

    WinGetPos &wx, &wy, &ww, &wh, "ahk_id " hwnd
    if (ww < 1 || wh < 1)
        return false

    ; Effect Controls is docked on the right. Limit the search to its
    ; right-side area instead of scanning the entire 4K Premiere window.
    left := Max(wx, wx + Floor(ww * 0.45))
    right := wx + ww
    top := wy
    bottom := wy + wh

    ; Search short vertical bands so F9 can interrupt between searches.
    bandHeight := 520
    overlap := 260
    variations := [55, 85]

    y := top
    while Running && y < bottom {
        bandBottom := Min(bottom, y + bandHeight)
        for variation in variations {
            if !Running
                return false
            try {
                found := ImageSearch(&fx, &fy, left, y, right - 1, bandBottom - 1,
                    "*" . variation . " " . imagePath)
            } catch {
                found := false
            }
            if !Running
                return false
            if found {
                ; Analyze button center in the supplied 549x252 template.
                Click fx + 443, fy + 234
                return true
            }
        }
        if (bandBottom >= bottom)
            break
        y := bandBottom - overlap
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
