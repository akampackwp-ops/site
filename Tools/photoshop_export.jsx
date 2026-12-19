
#target photoshop

(function () {
    if (app.documents.length === 0) {
        alert("ابتدا فایل PSD را باز کنید.");
        return;
    }

    var doc = app.activeDocument;
    var output = Folder.selectDialog("پوشه ذخیره تصاویر JPG را انتخاب کنید");

    if (!output) return;

    var layers = [];
    var states = [];

    function collect(container, parents) {
        for (var i = 0; i < container.layers.length; i++) {
            var layer = container.layers[i];

            if (layer.typename === "ArtLayer") {
                if (layer.isBackgroundLayer) continue;

                layers.push({
                    layer: layer,
                    parents: parents.slice()
                });

            } else if (layer.typename === "LayerSet") {
                var nextParents = parents.slice();
                nextParents.push(layer);
                collect(layer, nextParents);
            }
        }
    }

    function saveStates(container) {
        for (var i = 0; i < container.layers.length; i++) {
            var layer = container.layers[i];

            states.push({
                layer: layer,
                visible: layer.visible
            });

            if (layer.typename === "LayerSet") {
                saveStates(layer);
            }
        }
    }

    function hideAll(container) {
        for (var i = 0; i < container.layers.length; i++) {
            var layer = container.layers[i];

            layer.visible = false;

            if (layer.typename === "LayerSet") {
                hideAll(layer);
            }
        }
    }

    function cleanName(name) {
        return name.replace(/[\\\/:*?"<>|]/g, "_");
    }

    collect(doc, []);
    saveStates(doc);

    var options = new JPEGSaveOptions();
    options.quality = 12;
    options.embedColorProfile = true;
    options.formatOptions = FormatOptions.STANDARDBASELINE;

    var exported = 0;
    var errors = [];

    try {
        for (var i = 0; i < layers.length; i++) {
            try {
                hideAll(doc);

                var item = layers[i];

                for (var p = 0; p < item.parents.length; p++) {
                    item.parents[p].visible = true;
                }

                item.layer.visible = true;

                var bounds = item.layer.bounds;

                var left = bounds[0].as("px");
                var top = bounds[1].as("px");
                var right = bounds[2].as("px");
                var bottom = bounds[3].as("px");

                if (right <= left || bottom <= top) {
                    continue;
                }

                var temp = doc.duplicate();

                temp.crop([
                    UnitValue(left, "px"),
                    UnitValue(top, "px"),
                    UnitValue(right, "px"),
                    UnitValue(bottom, "px")
                ]);

                temp.flatten();

                var fileName = ("0000" + (i + 1)).slice(-4)
                    + "_" + cleanName(item.layer.name) + ".jpg";

                var file = new File(output.fsName + "/" + fileName);

                temp.saveAs(
                    file,
                    options,
                    true,
                    Extension.LOWERCASE
                );

                temp.close(SaveOptions.DONOTSAVECHANGES);

                exported++;

            } catch (e) {
                errors.push(item.layer.name + ": " + e.message);

                try {
                    if (app.documents.length > 1 &&
                        app.activeDocument !== doc) {
                        app.activeDocument.close(
                            SaveOptions.DONOTSAVECHANGES
                        );
                    }
                } catch (closeError) {}
            }
        }

    } finally {
        app.activeDocument = doc;

        for (var j = 0; j < states.length; j++) {
            try {
                states[j].layer.visible = states[j].visible;
            } catch (e) {}
        }
    }

    var message = exported + " تصویر JPG ذخیره شد.";

    if (errors.length > 0) {
        message += "\n\nتعداد خطاها: " + errors.length;
    }

    alert(message);

})();
