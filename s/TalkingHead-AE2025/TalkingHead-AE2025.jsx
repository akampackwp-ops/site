/* TalkingHead AE2025
   Organic handheld camera drift + pronounced push-in / pull-back moves.
   The source layer is preserved when the corresponding option is enabled.
*/
(function TalkingHeadAE2025(thisObj) {
    var SCRIPT_NAME = "TalkingHead AE2025";

    function buildUI(thisObj) {
        var win = (thisObj instanceof Panel) ? thisObj :
            new Window("palette", SCRIPT_NAME, undefined, { resizeable: true });
        if (!win) return win;

        win.orientation = "column";
        win.alignChildren = ["fill", "top"];
        win.spacing = 8;
        win.margins = 12;

        var intro = win.add("statictext", undefined, "Organic handheld camera + cinematic reframing");
        intro.graphics.font = ScriptUI.newFont(intro.graphics.font.name, "BOLD", 13);

        var settings = win.add("panel", undefined, "Camera movement");
        settings.orientation = "column";
        settings.alignChildren = ["fill", "top"];
        settings.margins = 10;
        settings.spacing = 7;

        function addSlider(label, initial, min, max, suffix) {
            var row = settings.add("group");
            row.add("statictext", undefined, label);
            var slider = row.add("slider", undefined, initial, min, max);
            slider.preferredSize.width = 145;
            var value = row.add("statictext", undefined, initial + suffix);
            slider.onChanging = function () { value.text = Math.round(slider.value) + suffix; };
            return slider;
        }

        var moveSlider = addSlider("Push / pull strength", 18, 8, 30, "%");
        var handheldSlider = addSlider("Handheld movement", 45, 0, 100, "%");

        var durationRow = settings.add("group");
        durationRow.add("statictext", undefined, "Movement rhythm (sec)");
        var rhythm = durationRow.add("edittext", undefined, "1.8");
        rhythm.characters = 6;

        var styleRow = settings.add("group");
        styleRow.add("statictext", undefined, "Movement profile");
        var profile = styleRow.add("dropdownlist", undefined, [
            "Natural / Ronin",
            "Cinematic / restrained",
            "Dynamic / social"
        ]);
        profile.selection = 0;

        var impactRow = settings.add("group");
        var impactEnabled = impactRow.add("checkbox", undefined, "Add short impact shake on reframes");
        impactEnabled.value = true;

        var impactAmountRow = settings.add("group");
        impactAmountRow.add("statictext", undefined, "Impact strength");
        var impactAmount = impactAmountRow.add("slider", undefined, 28, 0, 100);
        impactAmount.preferredSize.width = 145;
        var impactValue = impactAmountRow.add("statictext", undefined, "28%");
        impactAmount.onChanging = function () {
            impactValue.text = Math.round(impactAmount.value) + "%";
        };

        var blurRow = settings.add("group");
        var motionBlurEnabled = blurRow.add("checkbox", undefined, "Enable cinematic motion blur");
        motionBlurEnabled.value = false;

        var duplicateRow = settings.add("group");
        var preserveOriginal = duplicateRow.add("checkbox", undefined, "Preserve original layer");
        preserveOriginal.value = true;

        var hint = win.add("statictext", undefined,
            "Continuous subtle handheld drift, with three clear push / pull camera moves.");
        hint.characters = 58;
        var applyBtn = win.add("button", undefined, "Create Camera Movement");

        function getCompAndLayer() {
            var comp = app.project.activeItem;
            if (!(comp instanceof CompItem)) {
                alert("Please activate a composition first.");
                return null;
            }
            if (comp.selectedLayers.length !== 1) {
                alert("Select exactly one image, video or precomposition layer.");
                return null;
            }
            var layer = comp.selectedLayers[0];
            if (!(layer instanceof AVLayer) || !layer.source) {
                alert("Select an image, video or precomposition layer.");
                return null;
            }
            if (layer.threeDLayer) {
                alert("Switch the selected layer to 2D before applying this camera move.");
                return null;
            }
            if (layer.transform.position.dimensionsSeparated) {
                alert("Disable Separate Dimensions on Position before applying the movement.");
                return null;
            }
            return { comp: comp, layer: layer };
        }

        function clearKeys(prop) {
            while (prop.numKeys > 0) prop.removeKey(1);
        }

        function clamp(v, lo, hi) {
            return Math.max(lo, Math.min(hi, v));
        }

        function smoothStep(v) {
            v = clamp(v, 0, 1);
            return v * v * (3 - 2 * v);
        }

        function easeProperty(prop) {
            var dims = (prop.value instanceof Array) ? prop.value.length : 1;
            var inEase = [], outEase = [];
            for (var d = 0; d < dims; d++) {
                inEase.push(new KeyframeEase(0, 70));
                outEase.push(new KeyframeEase(0, 70));
            }
            for (var k = 1; k <= prop.numKeys; k++) {
                try {
                    prop.setTemporalEaseAtKey(k, inEase, outEase);
                    prop.setInterpolationTypeAtKey(k,
                        KeyframeInterpolationType.BEZIER,
                        KeyframeInterpolationType.BEZIER);
                } catch (e) {}
                if (prop.propertyValueType === PropertyValueType.TwoD_SPATIAL ||
                    prop.propertyValueType === PropertyValueType.ThreeD_SPATIAL) {
                    try {
                        prop.setSpatialAutoBezierAtKey(k, true);
                        prop.setSpatialContinuousAtKey(k, true);
                    } catch (e2) {}
                }
            }
        }

        function organicNoise(seconds, seed) {
            return Math.sin(seconds * 1.73 + seed) * 0.48 +
                Math.sin(seconds * 2.91 + seed * 1.7) * 0.27 +
                Math.sin(seconds * 0.67 + seed * 0.63) * 0.25;
        }

        function addSample(list, time, start, end) {
            if (time >= start && time <= end) list.push(time);
        }

        function buildMotion(comp, sourceLayer) {
            var fd = comp.frameDuration;
            var start = Math.max(comp.workAreaStart, sourceLayer.inPoint);
            var end = Math.min(comp.workAreaStart + comp.workAreaDuration, sourceLayer.outPoint);
            if (end <= start + fd * 2) {
                start = sourceLayer.inPoint;
                end = sourceLayer.outPoint;
            }
            if (end <= start + fd * 2) throw new Error("The selected layer is too short.");

            var referenceTime = clamp(comp.time, sourceLayer.inPoint, sourceLayer.outPoint);
            var originalScale = sourceLayer.transform.scale.valueAtTime(referenceTime, false);
            var originalPosition = sourceLayer.transform.position.valueAtTime(referenceTime, false);
            var originalRotation = sourceLayer.transform.rotation.valueAtTime(referenceTime, false);
            var originalAnchor = sourceLayer.transform.anchorPoint.valueAtTime(referenceTime, false);

            var animated = preserveOriginal.value ? sourceLayer.duplicate() : sourceLayer;
            if (preserveOriginal.value) animated.name = sourceLayer.name + " - Camera Move";

            var scaleProp = animated.transform.scale;
            var positionProp = animated.transform.position;
            var rotationProp = animated.transform.rotation;
            scaleProp.expression = "";
            positionProp.expression = "";
            rotationProp.expression = "";
            clearKeys(scaleProp);
            clearKeys(positionProp);
            clearKeys(rotationProp);
            scaleProp.setValue(originalScale);
            positionProp.setValue(originalPosition);
            rotationProp.setValue(originalRotation);

            var span = end - start;
            var mode = profile.selection ? profile.selection.index : 0;
            var rhythmSeconds = parseFloat(rhythm.text);
            if (isNaN(rhythmSeconds) || rhythmSeconds < 0.4) {
                throw new Error("Movement rhythm must be at least 0.4 seconds.");
            }

            // Work out the minimum scale needed to keep the composition fully covered.
            // This prevents the pull-back move from exposing transparent edges.
            var sourceW = sourceLayer.source.width;
            var sourceH = sourceLayer.source.height;
            var coverX = (comp.width / sourceW) * 100 / Math.abs(originalScale[0]);
            var coverY = (comp.height / sourceH) * 100 / Math.abs(originalScale[1]);
            var coverFactor = Math.max(coverX, coverY, 1.0);
            var baseFactor = Math.max(1.045, coverFactor * 1.035);
            var intensity = moveSlider.value / 100;
            var pushFactor = baseFactor * (1 + intensity);
            var pullFactor = Math.max(coverFactor * 1.012, baseFactor * (1 - intensity * 0.48));
            if (pullFactor > baseFactor * 0.995) pullFactor = baseFactor * 0.995;

            var handheld = handheldSlider.value / 100;
            var profileDrift = mode === 1 ? 0.72 : (mode === 2 ? 1.28 : 1.0);
            var profileMove = mode === 1 ? 0.88 : (mode === 2 ? 1.18 : 1.0);
            var driftX = comp.width * 0.0048 * handheld * profileDrift;
            var driftY = comp.height * 0.0035 * handheld * profileDrift;
            var rotationAmount = 0.24 * handheld * profileDrift;
            var impactStrength = impactAmount.value / 100;

            // Three editorial reframes: push in, pull back, then push in again.
            var events = [
                { at: 0.235, target: pushFactor },
                { at: 0.535, target: pullFactor },
                { at: 0.805, target: pushFactor * (mode === 2 ? 1.035 : 1.0) }
            ];
            var rise = mode === 2 ? 0.15 : 0.20;
            var hold = 0.10;
            var fall = mode === 1 ? 0.38 : 0.32;

            var sampleTimes = [];
            var interval = Math.max(fd, Math.min(0.12, rhythmSeconds / 8));
            var count = Math.min(320, Math.max(2, Math.ceil(span / interval)));
            for (var i = 0; i <= count; i++) sampleTimes.push(start + span * i / count);

            // Include the exact transition boundaries so the quick camera moves remain crisp.
            for (var e = 0; e < events.length; e++) {
                var center = start + events[e].at * span;
                addSample(sampleTimes, center - rise, start, end);
                addSample(sampleTimes, center, start, end);
                addSample(sampleTimes, center + hold, start, end);
                addSample(sampleTimes, center + hold + fall, start, end);
            }
            sampleTimes.sort(function (a, b) { return a - b; });

            var unique = [];
            for (i = 0; i < sampleTimes.length; i++) {
                var rounded = Math.round(sampleTimes[i] / fd) * fd;
                rounded = clamp(rounded, start, end);
                if (!unique.length || Math.abs(rounded - unique[unique.length - 1]) > fd * 0.25) {
                    unique.push(rounded);
                }
            }

            for (var n = 0; n < unique.length; n++) {
                var time = unique[n];
                var elapsed = time - start;
                var factor = baseFactor;

                for (e = 0; e < events.length; e++) {
                    var eventCenter = start + events[e].at * span;
                    var age = time - (eventCenter - rise);
                    var amount = 0;
                    if (age >= 0 && age < rise) {
                        amount = smoothStep(age / rise);
                    } else if (age >= rise && age <= rise + hold) {
                        amount = 1;
                    } else if (age > rise + hold && age < rise + hold + fall) {
                        amount = 1 - smoothStep((age - rise - hold) / fall);
                    }
                    if (amount > 0) {
                        factor += (events[e].target - baseFactor) * amount;
                    }
                }

                // Organic, low-amplitude handheld drift; not a repetitive sine shake.
                var nx = organicNoise(elapsed, 0.7);
                var ny = organicNoise(elapsed, 2.4);
                var nr = organicNoise(elapsed, 4.1);
                var x = originalPosition[0] + nx * driftX;
                var y = originalPosition[1] + ny * driftY;
                var rot = originalRotation + nr * rotationAmount;

                // Short damped impact follows the start of each sudden reframe.
                if (impactEnabled.value && impactStrength > 0) {
                    for (e = 0; e < events.length; e++) {
                        var impactAge = time - (start + events[e].at * span - rise);
                        if (impactAge >= 0 && impactAge <= 0.34) {
                            var env = Math.exp(-impactAge * 11.5) * impactStrength;
                            x += Math.sin(impactAge * 34 + e * 1.8) * comp.width * 0.0022 * env;
                            y += Math.cos(impactAge * 29 + e * 1.3) * comp.height * 0.0016 * env;
                            rot += Math.sin(impactAge * 31 + e) * 0.10 * env;
                        }
                    }
                }

                scaleProp.setValueAtTime(time, [
                    originalScale[0] * factor,
                    originalScale[1] * factor
                ]);
                positionProp.setValueAtTime(time, [x, y]);
                rotationProp.setValueAtTime(time, rot);
            }

            easeProperty(scaleProp);
            easeProperty(positionProp);
            easeProperty(rotationProp);

            if (motionBlurEnabled.value) {
                try {
                    animated.motionBlur = true;
                    comp.motionBlur = true;
                    comp.shutterAngle = 240;
                    comp.motionBlurSamplesPerFrame = 8;
                    comp.adaptiveSampleLimit = 64;
                } catch (blurError) {}
            }

            if (preserveOriginal.value) {
                sourceLayer.enabled = false;
                animated.enabled = true;
                animated.selected = true;
                sourceLayer.selected = false;
            }
        }

        applyBtn.onClick = function () {
            var target = getCompAndLayer();
            if (!target) return;
            var sourceLayer = target.layer;
            var comp = target.comp;
            var originalEnabled = sourceLayer.enabled;
            app.beginUndoGroup("TalkingHead AE2025 - Handheld Push Pull");
            var operationError = null;
            try {
                buildMotion(comp, sourceLayer);
            } catch (err) {
                operationError = err;
                try {
                    if (preserveOriginal.value && comp.selectedLayers.length > 0) {
                        var copy = comp.selectedLayers[0];
                        if (copy !== sourceLayer &&
                            copy.name.indexOf(sourceLayer.name + " - Camera Move") === 0) {
                            copy.remove();
                        }
                    }
                    sourceLayer.enabled = originalEnabled;
                } catch (cleanupError) {}
            } finally {
                app.endUndoGroup();
            }
            if (operationError) {
                alert("Could not create camera movement:\n" + operationError.toString());
            } else {
                alert("Camera movement created. Preview the composition and adjust the two movement sliders if needed.");
            }
        };

        win.onResizing = win.onResize = function () { this.layout.resize(); };
        return win;
    }

    var panel = buildUI(thisObj);
    if (panel instanceof Window) {
        panel.center();
        panel.show();
    } else if (panel) {
        panel.layout.layout(true);
    }
})(this);
