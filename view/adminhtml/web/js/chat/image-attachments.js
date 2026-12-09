define([], function () {
    'use strict';

    var MAX_ATTACHMENTS = 4;
    var MAX_BYTES = 5 * 1024 * 1024;
    var ALLOWED_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
    var VALID_DATA_URL = /^data:image\/(png|jpeg|webp|gif);base64,[A-Za-z0-9+\/=]+$/;

    /**
     * Manages pending image attachments for the chat composer: file picker, drag-and-drop,
     * clipboard paste, client-side validation, and thumbnail preview chips.
     *
     * @param {{
     *   button: ?HTMLElement,
     *   fileInput: ?HTMLInputElement,
     *   previewEl: ?HTMLElement,
     *   dropTargets: Array<?HTMLElement>,
     *   input: ?HTMLElement,
     *   t: Function,
     *   onChange: Function,
     *   onError: Function
     * }} options
     */
    return function createImageAttachments(options) {
        var button = options.button;
        var fileInput = options.fileInput;
        var previewEl = options.previewEl;
        var dropTargets = (options.dropTargets || []).filter(Boolean);
        var input = options.input;
        var t = options.t || function (s) { return s; };
        var onChange = options.onChange || function () {};
        var onError = options.onError || function () {};

        var items = [];
        var cleanups = [];
        var dragDepth = 0;
        var generation = 0;
        var destroyed = false;

        function listen(el, event, handler) {
            if (!el) return;
            el.addEventListener(event, handler);
            cleanups.push(function () { el.removeEventListener(event, handler); });
        }

        function setDragActive(active) {
            dropTargets.forEach(function (target) {
                target.classList.toggle('is-drag-over', active);
            });
        }

        function hasFiles(e) {
            var dt = e.dataTransfer;
            if (!dt) return false;
            if (dt.types) {
                for (var i = 0; i < dt.types.length; i++) {
                    if (dt.types[i] === 'Files') return true;
                }
            }
            return !!(dt.files && dt.files.length);
        }

        function formatSize(bytes) {
            if (!bytes || bytes < 1024) return (bytes || 0) + ' B';
            if (bytes < 1024 * 1024) return Math.round(bytes / 1024) + ' KB';
            return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
        }

        function renderPreview() {
            if (!previewEl) return;
            previewEl.innerHTML = '';
            if (!items.length) {
                previewEl.hidden = true;
                return;
            }

            previewEl.hidden = false;
            items.forEach(function (item, idx) {
                var chip = document.createElement('div');
                chip.className = 'mago-attachment-chip';
                chip.setAttribute('role', 'listitem');
                chip.title = item.name;

                var img = document.createElement('img');
                img.className = 'mago-attachment-thumb';
                img.src = item.data_url;
                img.alt = item.name;

                var meta = document.createElement('div');
                meta.className = 'mago-attachment-meta';
                var nameEl = document.createElement('span');
                nameEl.className = 'mago-attachment-name';
                nameEl.textContent = item.name;
                var sizeEl = document.createElement('span');
                sizeEl.className = 'mago-attachment-size';
                sizeEl.textContent = formatSize(item.size_bytes) + ' \u00b7 ' + (item.mime_type || 'image').replace('image/', '').toUpperCase();
                meta.appendChild(nameEl);
                meta.appendChild(sizeEl);

                var removeBtn = document.createElement('button');
                removeBtn.type = 'button';
                removeBtn.className = 'mago-attachment-remove';
                removeBtn.setAttribute('aria-label', t('Remove %1', item.name));
                removeBtn.title = t('Remove %1', item.name);
                removeBtn.textContent = '\u00d7';
                removeBtn.addEventListener('click', function () {
                    items.splice(idx, 1);
                    renderPreview();
                    onChange();
                    if (previewEl) {
                        var remaining = previewEl.querySelectorAll('.mago-attachment-remove');
                        if (remaining.length) {
                            remaining[Math.min(idx, remaining.length - 1)].focus();
                        } else if (button) {
                            button.focus();
                        } else if (input) {
                            input.focus();
                        }
                    }
                });

                chip.appendChild(img);
                chip.appendChild(meta);
                chip.appendChild(removeBtn);
                previewEl.appendChild(chip);
            });
        }

        function addFiles(fileList) {
            if (!fileList || !fileList.length) return;
            var files = Array.prototype.slice.call(fileList);

            files.forEach(function (file) {
                if (!file) return;

                if (items.length >= MAX_ATTACHMENTS) {
                    onError(t('You can attach up to %1 images per message.', MAX_ATTACHMENTS));
                    return;
                }

                var mime = (file.type || '').toLowerCase();
                if (ALLOWED_TYPES.indexOf(mime) === -1) {
                    onError(t('Unsupported image type. Please use PNG, JPEG, WebP or GIF.'));
                    return;
                }

                if (file.size > MAX_BYTES) {
                    onError(t('Image "%1" is too large (maximum 5 MB).', file.name || 'image'));
                    return;
                }

                var readGen = generation;
                var reader = new FileReader();
                reader.onload = function (ev) {
                    if (destroyed || readGen !== generation) return;
                    var dataUrl = ev.target && typeof ev.target.result === 'string' ? ev.target.result : '';
                    if (!dataUrl || !VALID_DATA_URL.test(dataUrl)) {
                        onError(t('Could not read image "%1".', file.name || 'image'));
                        return;
                    }
                    if (items.length >= MAX_ATTACHMENTS) {
                        onError(t('You can attach up to %1 images per message.', MAX_ATTACHMENTS));
                        return;
                    }
                    items.push({
                        name: file.name || ('image.' + (mime.split('/')[1] || 'png')),
                        mime_type: mime,
                        size_bytes: file.size || 0,
                        data_url: dataUrl
                    });
                    renderPreview();
                    onChange();
                };
                reader.onerror = function () {
                    if (destroyed || readGen !== generation) return;
                    onError(t('Could not read image "%1".', file.name || 'image'));
                };
                reader.readAsDataURL(file);
            });
        }

        listen(button, 'click', function () {
            if (fileInput) {
                fileInput.value = '';
                fileInput.click();
            }
        });

        listen(fileInput, 'change', function () {
            if (fileInput.files && fileInput.files.length) {
                addFiles(fileInput.files);
                fileInput.value = '';
            }
        });

        dropTargets.forEach(function (target) {
            listen(target, 'dragenter', function (e) {
                if (!hasFiles(e)) return;
                e.preventDefault();
                dragDepth++;
                setDragActive(true);
            });
            listen(target, 'dragover', function (e) {
                if (!hasFiles(e)) return;
                e.preventDefault();
                if (e.dataTransfer) {
                    e.dataTransfer.dropEffect = 'copy';
                }
            });
            listen(target, 'dragleave', function (e) {
                if (!hasFiles(e)) return;
                e.preventDefault();
                dragDepth = Math.max(0, dragDepth - 1);
                if (dragDepth === 0) {
                    setDragActive(false);
                }
            });
            listen(target, 'drop', function (e) {
                if (!hasFiles(e)) return;
                e.preventDefault();
                dragDepth = 0;
                setDragActive(false);
                if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                    addFiles(e.dataTransfer.files);
                    if (input) input.focus();
                }
            });
        });

        listen(window, 'dragend', function () {
            dragDepth = 0;
            setDragActive(false);
        });

        listen(input, 'paste', function (e) {
            var clip = e.clipboardData;
            if (!clip || !clip.items) return;
            var pastedImages = [];
            for (var i = 0; i < clip.items.length; i++) {
                var item = clip.items[i];
                if (item.kind === 'file' && item.type && item.type.indexOf('image/') === 0) {
                    var f = item.getAsFile();
                    if (f) pastedImages.push(f);
                }
            }
            if (pastedImages.length) {
                e.preventDefault();
                addFiles(pastedImages);
            }
        });

        return {
            getAll: function () {
                return items.slice();
            },
            hasAny: function () {
                return items.length > 0;
            },
            clear: function () {
                generation++;
                items = [];
                renderPreview();
                onChange();
            },
            destroy: function () {
                destroyed = true;
                generation++;
                cleanups.forEach(function (fn) { fn(); });
                cleanups = [];
            }
        };
    };
});
