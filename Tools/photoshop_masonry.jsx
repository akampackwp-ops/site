#target photoshop
app.bringToFront();

(function () {
    var oldUnits = app.preferences.rulerUnits;
    var oldDialogs = app.displayDialogs;
    app.preferences.rulerUnits = Units.PIXELS;
    app.displayDialogs = DialogModes.NO;

    try {
        var folder = Folder.selectDialog("پوشه تصاویر خروجی را انتخاب کنید");
        if (!folder) return;

        var columnsInput = prompt("تعداد ستون‌ها؟", "5");
        if (columnsInput === null) return;
        var columns = parseInt(columnsInput, 10);
        if (isNaN(columns) || columns < 1) {
            alert("تعداد ستون‌ها معتبر نیست.");
            return;
        }

        var gapInput = prompt("فاصله بین تصاویر (پیکسل)؟", "20");
        if (gapInput === null) return;
        var gap = parseInt(gapInput, 10);
        if (isNaN(gap) || gap < 0) {
            alert("فاصله واردشده معتبر نیست.");
            return;
        }

        var files = folder.getFiles(function (f) {
            if (!(f instanceof File)) return false;
            return /\.(jpg|jpeg|png|tif|tiff|bmp|psd)$/i.test(f.name);
        });

        if (!files || files.length === 0) {
            alert("در این پوشه تصویر قابل پشتیبانی پیدا نشد.\nفرمت‌های پشتیبانی‌شده: JPG, PNG, TIFF, BMP, PSD");
            return;
        }

        // Sort filenames naturally: 1, 2, 10 rather than 1, 10, 2.
        files.sort(function (a, b) {
            var ax = a.name.toLowerCase().match(/\d+|\D+/g) || [];
            var bx = b.name.toLowerCase().match(/\d+|\D+/g) || [];
            var n = Math.min(ax.length, bx.length);
            for (var i = 0; i < n; i++) {
                if (ax[i] === bx[i]) continue;
                var an = /^\d+$/.test(ax[i]);
                var bn = /^\d+$/.test(bx[i]);
                if (an && bn) return parseInt(ax[i], 10) - parseInt(bx[i], 10);
                return ax[i] < bx[i] ? -1 : 1;
            }
            return ax.length - bx.length;
        });

        var widths = [];
        var heights = [];
        var commonWidth = null;
        var skipped = [];

        // Read actual pixel dimensions of every image.
        for (var i = 0; i < files.length; i++) {
            var probe = null;
            try {
                probe = app.open(files[i]);
                var w = Math.round(probe.width.as("px"));
                var h = Math.round(probe.height.as("px"));
                if (commonWidth === null) commonWidth = w;
                if (w !== commonWidth) {
                    skipped.push(files[i].name + " (عرض " + w + " پیکسل)");
                    probe.close(SaveOptions.DONOTSAVECHANGES);
                    continue;
                }
                widths.push(w);
                heights.push(h);
                probe.close(SaveOptions.DONOTSAVECHANGES);
            } catch (e1) {
                if (probe) {
                    try { probe.close(SaveOptions.DONOTSAVECHANGES); } catch (e2) {}
                }
                skipped.push(files[i].name + " (قابل بازشدن نبود)");
            }
        }

        if (widths.length === 0) {
            alert("هیچ تصویر قابل استفاده‌ای پیدا نشد.");
            return;
        }

        // Greedy masonry placement: each next image goes into the currently shortest column.
        var colHeights = [];
        var placements = [];
        for (var c = 0; c < columns; c++) colHeights[c] = 0;

        for (var j = 0; j < widths.length; j++) {
            var bestCol = 0;
            for (var k = 1; k < columns; k++) {
                if (colHeights[k] < colHeights[bestCol]) bestCol = k;
            }
            placements.push({
                file: files[j],
                x: bestCol * (commonWidth + gap),
                y: colHeights[bestCol],
                h: heights[j]
            });
            colHeights[bestCol] += heights[j] + gap;
        }

        var canvasWidth = columns * commonWidth + (columns - 1) * gap;
        var canvasHeight = 1;
        for (var q = 0; q < colHeights.length; q++) {
            if (colHeights[q] > canvasHeight) canvasHeight = colHeights[q];
        }
        canvasHeight = Math.max(1, canvasHeight - gap);

        var target = app.documents.add(
            UnitValue(canvasWidth, "px"),
            UnitValue(canvasHeight, "px"),
            72,
            "Masonry - " + placements.length + " images",
            NewDocumentMode.RGB,
            DocumentFill.WHITE,
            1,
            BitsPerChannelType.EIGHT
        );

        // Import each flattened image as its own layer at its exact pixel size.
        for (var p = 0; p < placements.length; p++) {
            var item = placements[p];
            var src = null;
            try {
                src = app.open(item.file);
                src.flatten();
                var imported = src.activeLayer.duplicate(target, ElementPlacement.PLACEATBEGINNING);
                app.activeDocument = target;
                imported.translate(
                    UnitValue(item.x, "px"),
                    UnitValue(item.y, "px")
                );
                src.close(SaveOptions.DONOTSAVECHANGES);
            } catch (e3) {
                if (src) {
                    try { src.close(SaveOptions.DONOTSAVECHANGES); } catch (e4) {}
                }
                throw new Error("خطا هنگام واردکردن " + item.file.name + ":\n" + e3.message);
            }
        }

        app.activeDocument = target;
        alert(
            "چیدمان آجری ساخته شد.\n\n" +
            "تعداد تصاویر: " + placements.length + "\n" +
            "ابعاد صفحه: " + canvasWidth + " × " + canvasHeight + " px\n" +
            "تعداد ستون: " + columns + "\n" +
            "فاصله: " + gap + " px\n\n" +
            "هر تصویر در یک لایه جداگانه و با ابعاد اصلی قرار گرفته است." +
            (skipped.length ? "\n\nموارد ردشده:\n" + skipped.join("\n") : "")
        );

        var save = confirm("می‌خواهی فایل PSD همین حالا ذخیره شود؟");
        if (save) {
            var saveFile = File.saveDialog("ذخیره فایل چیدمان", "Photoshop PSD:*.psd");
            if (saveFile) {
                if (!/\.psd$/i.test(saveFile.name)) saveFile = new File(saveFile.fsName + ".psd");
                var opts = new PhotoshopSaveOptions();
                opts.layers = true;
                target.saveAs(saveFile, opts, true, Extension.LOWERCASE);
            }
        }

    } catch (err) {
        alert("اسکریپت با خطا متوقف شد:\n" + err.message);
    } finally {
        app.preferences.rulerUnits = oldUnits;
        app.displayDialogs = oldDialogs;
    }
})();
