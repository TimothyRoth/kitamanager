document.addEventListener('DOMContentLoaded', () => {
    // Per-image limit stored on the server (TVs cannot handle larger files).
    // Images above this are NOT rejected: the server downscales them to fit.
    const MAX_IMAGE_BYTES = 3 * 1000 * 1000;

    // Hard cap for the original file; anything above this is rejected
    // (matches the server-side "25M" constraint, 10^6 bytes per "M").
    const MAX_ORIGINAL_BYTES = 25 * 1000 * 1000;

    // The server turns the first page of these into a picture, if the file
    // field offers them. Told by the name: not every device reports a type
    // for a Word file.
    const DOCUMENT_NAME = /\.(pdf|docx?|odt|rtf)$/i;

    const tooLargeMessage = (file) => DOCUMENT_NAME.test(file.name)
        ? 'Die Datei ist zu groß (max. 25 MB).'
        : 'Das Foto ist zu groß (max. 25 MB).';

    // A message that lies over the page for a moment. One that reports a
    // failure stays until it is closed, unless it is given its seconds.
    const SECONDS_A_SUCCESS_STAYS = 6;
    const showToast = (text, kind, seconds = kind === 'success' ? SECONDS_A_SUCCESS_STAYS : null) => {
        let region = document.querySelector('.toasts');
        if (!region) {
            region = document.createElement('div');
            region.className = 'toasts';
            document.body.append(region);
        }

        const toast = document.createElement('div');
        toast.className = `toast toast-${kind}`;
        toast.setAttribute('role', kind === 'success' ? 'status' : 'alert');
        const message = document.createElement('span');
        message.textContent = text;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-close';
        close.setAttribute('aria-label', 'Meldung schließen');
        close.textContent = '×';
        close.addEventListener('click', () => toast.remove());
        toast.append(message, close);
        region.append(toast);
        if (seconds !== null) setTimeout(() => toast.remove(), seconds * 1000);

        return toast;
    };

    // The messages a page comes with are boxes in its markup; with this
    // script they become toasts.
    const initFlashToasts = () => {
        document.querySelectorAll('[data-flash]').forEach(flash => {
            showToast(flash.textContent.replace(/\s+/g, ' ').trim(), flash.dataset.flash);
            flash.remove();
        });
    };

    // What the server says to a document before it is uploaded: the picture
    // it makes of the first page, or why it cannot make one of this file.
    // Asked once per file and one file after the other, because a conversion
    // is heavy work for the server. Both are null without such an answer;
    // the upload itself then says what is wrong.
    const NO_PREVIEW = {picture: null, rejection: null};
    const documentPreviews = new Map();
    const documentKey = (file) => `${file.name}/${file.size}/${file.lastModified}`;
    let lastDocumentPreview = Promise.resolve();
    const previewOfDocument = (url, file) => {
        if (file.size > MAX_ORIGINAL_BYTES) return Promise.resolve(NO_PREVIEW);

        const key = documentKey(file);
        if (!documentPreviews.has(key)) {
            const body = new FormData();
            body.append('file', file);
            lastDocumentPreview = lastDocumentPreview
                .then(() => fetch(url, {method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}}))
                .then(async response => ({
                    picture: response.status === 200 ? await response.blob() : null,
                    rejection: response.status === 422 ? await response.text() : null,
                }))
                .catch(() => NO_PREVIEW);
            documentPreviews.set(key, lastDocumentPreview);
        }

        return documentPreviews.get(key);
    };

    const pictureOfDocument = (url, file) => previewOfDocument(url, file).then(preview => preview.picture);

    // The preview a selected file was given, if it was asked for one.
    const previewShownFor = async (file) => await documentPreviews.get(documentKey(file)) || NO_PREVIEW;

    // Why the server makes no picture of a selected document. Told once: the
    // file is not uploaded only to hear the same again. Who tries again with
    // the file still selected sends it, because a conversion can also fail
    // for a passing reason.
    const takeRejectionOf = async (file) => {
        const {rejection} = await previewShownFor(file);
        if (rejection) {
            documentPreviews.set(documentKey(file), Promise.resolve(NO_PREVIEW));
        }

        return rejection;
    };

    // What is uploaded for a selected file. Of a document that was shown as
    // a picture it is that picture, so that the server does not convert the
    // document a second time; it keeps the document's name, which names the
    // stored picture. Without that picture the file itself is sent.
    const uploadOf = async (file) => {
        const {picture} = await previewShownFor(file);

        return picture ? new File([picture], file.name, {type: picture.type}) : file;
    };

    // A file that is chosen again after this is asked about anew.
    const forgetPreviewOf = (file) => documentPreviews.delete(documentKey(file));

    // The first selected document of the form that the server makes no
    // picture of, with its field and the reason; null when there is none.
    const takeRejectedFile = async (form) => {
        for (const input of form.querySelectorAll('input[type="file"]:enabled')) {
            for (const file of input.files) {
                const rejection = await takeRejectionOf(file);
                if (rejection) return {input, file, rejection};
            }
        }

        return null;
    };

    // The form as it is sent, with uploadOf() for every selected file.
    const uploadBodyOf = async (form) => {
        const body = new FormData(form);

        for (const input of form.querySelectorAll('input[type="file"]:enabled')) {
            if (0 === input.files.length) continue;

            body.delete(input.name);
            for (const file of input.files) {
                body.append(input.name, await uploadOf(file));
            }
        }

        return body;
    };

    const initThemeToggle = () => {
        const toggle = document.querySelector('[data-theme-toggle]');
        if (!toggle) return;

        toggle.addEventListener('click', () => {
            const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
            document.documentElement.dataset.theme = theme;
            try {
                localStorage.setItem('km-theme', theme);
            } catch {
                // Private mode: the choice then lasts for this page only.
            }
        });
    };

    // Reorder "Mein Slider": drag a row by its handle (mouse, touch, pen) or
    // move it with the arrow keys while the handle has focus.
    const initSortableList = () => {
        const list = document.querySelector('[data-sortable-list]');
        if (!list) return;

        const EDGE_SCROLL_ZONE = 72;
        const EDGE_SCROLL_MAX_STEP = 32;

        const rows = () => Array.from(list.children);
        const currentOrder = () => rows().map(row => row.dataset.itemId);
        const middleOf = (row) => {
            const box = row.getBoundingClientRect();
            return box.top + box.height / 2;
        };

        const renumber = () => {
            rows().forEach((row, index) => {
                row.querySelector('[data-slide-position]').textContent = index + 1;
            });
        };

        const saveOrder = async () => {
            const body = new FormData();
            body.append('_token', list.dataset.reorderToken);
            currentOrder().forEach(id => body.append('ids[]', id));

            try {
                const response = await fetch(list.dataset.reorderUrl, {method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}});
                // Saved is answered with 204, and so is a redirect (to the login page, once the session has ended).
                if (!response.ok || response.headers.has('X-Redirect-To')) throw new Error(String(response.status));
            } catch {
                alert('Die Reihenfolge konnte nicht gespeichert werden. Die Seite wird neu geladen.');
                window.location.reload();
            }
        };

        // A long list scrolls inside its panel, a short one with the page.
        // The closer the pointer is to the edge, the faster it scrolls.
        const scrollNearEdge = (pointerY) => {
            const listScrolls = list.scrollHeight > list.clientHeight;
            const box = list.getBoundingClientRect();
            const top = listScrolls ? Math.max(box.top, 0) : 0;
            const bottom = listScrolls ? Math.min(box.bottom, window.innerHeight) : window.innerHeight;
            const overTop = top + EDGE_SCROLL_ZONE - pointerY;
            const overBottom = pointerY - (bottom - EDGE_SCROLL_ZONE);
            const depth = Math.min(1, Math.max(overTop, overBottom) / EDGE_SCROLL_ZONE);
            if (depth <= 0) return;

            const distance = Math.ceil(depth * EDGE_SCROLL_MAX_STEP) * (overTop > overBottom ? -1 : 1);
            if (listScrolls) {
                list.scrollTop += distance;
            } else {
                window.scrollBy(0, distance);
            }
        };

        // The dragged row itself never leaves the DOM (its neighbours are moved
        // around it), otherwise the browser would end the drag.
        const moveTowards = (row, pointerY) => {
            const previous = row.previousElementSibling;
            const next = row.nextElementSibling;

            if (previous && pointerY < middleOf(previous)) {
                list.insertBefore(previous, row.nextElementSibling);
            } else if (next && pointerY > middleOf(next)) {
                list.insertBefore(next, row);
            }
        };

        list.addEventListener('pointerdown', (event) => {
            const handle = event.target.closest('[data-drag-handle]');
            if (!handle || event.button !== 0) return;

            const row = handle.closest('[data-item-id]');
            const orderBefore = currentOrder().join();
            let pointerY = event.clientY;
            let frame = null;

            const step = () => {
                scrollNearEdge(pointerY);
                moveTowards(row, pointerY);
                frame = requestAnimationFrame(step);
            };

            const onMove = (moveEvent) => {
                pointerY = moveEvent.clientY;
            };

            const onEnd = () => {
                cancelAnimationFrame(frame);
                document.removeEventListener('pointermove', onMove);
                document.removeEventListener('pointerup', onEnd);
                document.removeEventListener('pointercancel', onEnd);
                row.classList.remove('is-dragging');
                list.classList.remove('is-sorting');
                renumber();

                if (currentOrder().join() !== orderBefore) {
                    saveOrder();
                }
            };

            event.preventDefault();
            row.classList.add('is-dragging');
            list.classList.add('is-sorting');
            document.addEventListener('pointermove', onMove);
            document.addEventListener('pointerup', onEnd);
            document.addEventListener('pointercancel', onEnd);
            frame = requestAnimationFrame(step);
        });

        // A finger mostly rests a moment before it drags. That is a long
        // press, and the menu it opens would take the finger away.
        list.addEventListener('contextmenu', (event) => {
            if (event.target.closest('[data-drag-handle]')) event.preventDefault();
        });

        list.addEventListener('keydown', (event) => {
            const handle = event.target.closest('[data-drag-handle]');
            if (!handle || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;

            const row = handle.closest('[data-item-id]');
            const neighbour = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
            if (!neighbour) return;

            event.preventDefault();
            list.insertBefore(row, event.key === 'ArrowUp' ? neighbour : neighbour.nextElementSibling);
            handle.focus();
            row.scrollIntoView({block: 'nearest'});
            renumber();
            saveOrder();
        });
    };

    // Search field above a long list: hides the rows that do not match.
    const initListFilters = () => {
        document.querySelectorAll('[data-list-filter]').forEach(input => {
            const rows = Array.from(document.querySelectorAll(`${input.dataset.listFilter} > [data-filter-text]`));
            const count = input.parentNode.querySelector('[data-list-filter-count]');

            const apply = () => {
                const query = input.value.trim().toLowerCase();
                let visible = 0;
                rows.forEach(row => {
                    const matches = row.dataset.filterText.toLowerCase().includes(query);
                    row.hidden = !matches;
                    if (matches) visible++;
                });
                count.textContent = query ? `${visible} von ${rows.length}` : `${rows.length}`;
            };

            input.addEventListener('input', apply);
            apply();
        });
    };

    // Lists that scroll inside their panel get a fade at the bottom while
    // there is more than fits (see .is-scrollable).
    const initScrollCues = () => {
        const lists = document.querySelectorAll('.slide-list, .content-grid, .user-list');
        const mark = () => lists.forEach(list => {
            list.classList.toggle('is-scrollable', list.scrollHeight > list.clientHeight + 1);
        });

        mark();
        window.addEventListener('resize', mark);
        document.querySelectorAll('[data-list-filter]').forEach(input => input.addEventListener('input', mark));
    };

    // The question sits on the form or, when a form has several actions, on
    // the button that was pressed.
    const initConfirmForms = () => {
        document.querySelectorAll('form[data-confirm], form:has(button[data-confirm])').forEach(form => {
            form.addEventListener('submit', (e) => {
                const question = (e.submitter && e.submitter.dataset.confirm) || form.dataset.confirm;
                if (question && !confirm(question)) {
                    e.preventDefault();
                }
            });
        });
    };

    const ALIGNABLE_BLOCKS = 'p, div, h2, h3';

    // The editor may stand in another document than the page: the article
    // with a layout is written in the frame of its slide.
    const blocksInSelection = (editor) => {
        const selection = editor.ownerDocument.getSelection();
        if (selection.rangeCount === 0) return [];

        const range = selection.getRangeAt(0);
        return Array.from(editor.querySelectorAll(ALIGNABLE_BLOCKS)).filter(block => range.intersectsNode(block));
    };

    // Alignment is kept in the "align" attribute: it is the only attribute
    // the server leaves on article text, and browsers disagree on what
    // execCommand('justifyCenter') writes.
    const alignSelection = (editor, alignment) => {
        if (blocksInSelection(editor).length === 0) {
            editor.ownerDocument.execCommand('formatBlock', false, 'p');
        }

        blocksInSelection(editor).forEach(block => {
            if (alignment) {
                block.setAttribute('align', alignment);
            } else {
                block.removeAttribute('align');
            }
        });
    };

    const clearFormatting = (editor) => {
        editor.ownerDocument.execCommand('removeFormat');
        editor.ownerDocument.execCommand('formatBlock', false, 'p');
        alignSelection(editor, '');
    };

    const runEditorButton = (editor, button) => {
        if ('editorCommand' in button.dataset) {
            editor.ownerDocument.execCommand(button.dataset.editorCommand);
        } else if ('editorBlock' in button.dataset) {
            editor.ownerDocument.execCommand('formatBlock', false, button.dataset.editorBlock);
        } else if ('editorAlign' in button.dataset) {
            alignSelection(editor, button.dataset.editorAlign);
        } else {
            clearFormatting(editor);
        }
    };

    const isEditorButtonActive = (editor, button) => {
        if ('editorCommand' in button.dataset) {
            return editor.ownerDocument.queryCommandState(button.dataset.editorCommand);
        }
        if ('editorBlock' in button.dataset) {
            return editor.ownerDocument.queryCommandValue('formatBlock').toLowerCase() === button.dataset.editorBlock;
        }
        if ('editorAlign' in button.dataset) {
            const blocks = blocksInSelection(editor);
            return blocks.length > 0
                && blocks.every(block => (block.getAttribute('align') || '') === button.dataset.editorAlign);
        }

        return false;
    };

    // Text copied from Word, a mail or a website brings fonts, colours and
    // sizes along. The server reduces it to what an article may contain, so
    // the editor shows what the TV will show. Without an answer the plain
    // text is inserted.
    const pasteCleaned = async (cleanUrl, event) => {
        const html = event.clipboardData.getData('text/html');
        const text = event.clipboardData.getData('text/plain');
        const page = event.target.ownerDocument;
        event.preventDefault();

        if (!html) {
            page.execCommand('insertText', false, text);
            return;
        }

        const body = new FormData();
        body.append('html', new DOMParser().parseFromString(html, 'text/html').body.innerHTML);

        try {
            const response = await fetch(cleanUrl, {method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}});
            if (response.status !== 200) throw new Error(String(response.status));
            page.execCommand('insertHTML', false, await response.text());
        } catch {
            page.execCommand('insertText', false, text);
        }
    };

    // The buttons of form/_editor_toolbar.html.twig act on the editor that is
    // being written in, if there is one. Answers with the function that
    // marks the formats at the cursor.
    const bindEditorToolbar = (toolbar, editorInUse) => {
        const FORMAT_BUTTON = '[data-editor-command], [data-editor-block], [data-editor-align], [data-editor-clear]';
        const buttons = Array.from(toolbar.querySelectorAll(FORMAT_BUTTON));

        const refreshToolbar = () => {
            const editor = editorInUse();
            buttons.forEach(button => {
                const active = editor !== null && isEditorButtonActive(editor, button);
                button.classList.toggle('is-active', active);
                button.setAttribute('aria-pressed', String(active));
            });
        };

        // A pressed button must not take the selection out of the editor.
        toolbar.addEventListener('mousedown', (event) => event.preventDefault());
        toolbar.addEventListener('click', (event) => {
            const button = event.target.closest(FORMAT_BUTTON);
            const editor = editorInUse();
            if (!button || !editor) return;

            editor.focus();
            runEditorButton(editor, button);
            editor.dispatchEvent(new Event('input', {bubbles: true}));
            refreshToolbar();
        });
        toolbar.hidden = false;

        return refreshToolbar;
    };

    // The article editor: an editable copy of the textarea under the toolbar
    // of form/_editor_toolbar.html.twig.
    const initWysiwyg = () => {
        document.querySelectorAll('.wysiwyg').forEach(textarea => {
            const toolbar = textarea.form.querySelector('[data-editor-toolbar]');

            const editor = document.createElement('div');
            editor.className = 'wysiwyg-editor form-control';
            editor.contentEditable = true;
            editor.innerHTML = textarea.value;
            textarea.parentNode.insertBefore(editor, textarea);
            textarea.style.display = 'none';
            document.execCommand('defaultParagraphSeparator', false, 'p');

            const updateTextarea = () => {
                textarea.value = editor.innerHTML;
            };
            const refreshToolbar = bindEditorToolbar(toolbar, () => editor);

            editor.addEventListener('paste', (event) => pasteCleaned(toolbar.dataset.cleanUrl, event));
            editor.addEventListener('input', updateTextarea);
            editor.addEventListener('blur', updateTextarea);
            editor.addEventListener('keyup', updateTextarea);
            document.addEventListener('selectionchange', () => {
                if (editor.contains(window.getSelection().anchorNode)) {
                    refreshToolbar();
                }
            });
        });
    };

    // Article form: an article has an image or a background colour. Only the
    // fields of the chosen one are shown.
    const initBackgroundChoice = () => {
        const choice = document.querySelector('[data-background-choice]');
        if (!choice) return;

        const form = choice.closest('form');
        const fileInput = form.querySelector('input[type="file"]');
        const hasStoredImage = form.querySelector('[data-slide-preview]').dataset.currentImage !== '';

        const apply = () => {
            const chosen = choice.querySelector('input:checked').value;
            form.querySelectorAll('[data-background-panel]').forEach(panel => {
                panel.hidden = panel.dataset.backgroundPanel !== chosen;
            });
            fileInput.disabled = chosen !== 'image';
            fileInput.required = !hasStoredImage;
        };

        choice.addEventListener('change', apply);
        apply();
    };

    // The colours suggested beside a colour field.
    const initColorSuggestions = () => {
        document.querySelectorAll('[data-color-suggestion]').forEach(button => {
            const colorInput = button.closest('.color-choice').querySelector('input[type="color"]');

            button.addEventListener('click', () => {
                colorInput.value = button.dataset.colorSuggestion;
                colorInput.dispatchEvent(new Event('input', {bubbles: true}));
            });
        });
    };

    // The frame has the size of a TV picture (see .slide-preview-screen) and
    // is scaled down to the box around it.
    const fitFrameToItsScreen = (frame) => {
        new ResizeObserver(() => {
            frame.style.transform = `scale(${frame.parentNode.clientWidth / frame.offsetWidth})`;
        }).observe(frame.parentNode);
    };

    // Article form: the slide as the TV will show it. The frame holds the TV
    // page; the server renders the slide from the form as it is filled in
    // right now, so layout, text colour and cleaning of the text have one home.
    const initSlidePreview = () => {
        const preview = document.querySelector('[data-slide-preview]');
        if (!preview) return;

        const form = preview.closest('form');
        const frame = preview.querySelector('iframe');
        const overflowWarning = preview.querySelector('[data-slide-preview-overflow]');
        const fileInput = form.querySelector('input[type="file"]');
        const documentNote = preview.querySelector('[data-slide-preview-document]');
        let selectedImage = null;
        let latestRequest = 0;
        let renderTimer = null;

        fitFrameToItsScreen(frame);

        const showImage = (viewport) => {
            const media = viewport.querySelector('.tv-article-media');
            const address = fileInput.files[0] ? selectedImage : preview.dataset.currentImage;
            if (!media || !address) return;

            const image = document.createElement('img');
            image.src = address;
            media.appendChild(image);
        };

        const render = async () => {
            const viewport = frame.contentDocument && frame.contentDocument.getElementById('tv-slider');
            if (!viewport) return;

            syncWysiwygFields(form);
            const body = new FormData(form);
            body.delete(fileInput.name);

            const request = ++latestRequest;
            const response = await fetch(preview.dataset.previewUrl, {method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}});
            const slide = await response.text();
            if (response.status !== 200 || request !== latestRequest) return;

            viewport.innerHTML = slide;
            showImage(viewport);

            const text = viewport.querySelector('.tv-article-content');
            overflowWarning.hidden = text.scrollHeight <= text.clientHeight;
        };

        const renderSoon = () => {
            clearTimeout(renderTimer);
            renderTimer = setTimeout(render, 250);
        };

        fileInput.addEventListener('change', async () => {
            if (selectedImage) URL.revokeObjectURL(selectedImage);
            selectedImage = null;
            documentNote.hidden = true;

            const file = fileInput.files[0];
            if (!file) return;

            if (file.type.startsWith('image/')) {
                selectedImage = URL.createObjectURL(file);
                return;
            }

            const previewUrl = fileInput.dataset.uploadPreviewUrl;
            if (!previewUrl || !DOCUMENT_NAME.test(file.name)) return;

            // A document only becomes a picture on the server.
            documentNote.hidden = false;
            const picture = await pictureOfDocument(previewUrl, file);
            if (fileInput.files[0] !== file) return;

            documentNote.hidden = true;
            if (picture) {
                selectedImage = URL.createObjectURL(picture);
                render();
            }
        });
        form.addEventListener('input', renderSoon);
        form.addEventListener('change', renderSoon);
        frame.addEventListener('load', render);
        render();
    };

    // NOTE: The TV slider and PIN entry logic lives in tv.js (strictly ES5 for
    // embedded TV browsers); the /slider/... pages load tv.js instead of this file.
    // ---- Article with a layout -------------------------------------------
    // The form of such an article keeps the arrangement of its slide in a
    // hidden field: texts, images and a title left from slides arranged before
    // texts took its place are boxes counted in cells of the slide's raster.
    // What is allowed is decided on the server (SlideLayout); the page only
    // arranges, and asks the server for the slide after every change. Boxes
    // are placed in steps of SNAP cells, large enough for a finger.
    const SNAP = {x: 4, y: 3};
    // Below this width a cell is too small for a finger: boxes are arranged with the buttons only.
    const NARROWEST_WINDOW_FOR_DRAGGING = 640;
    const UPLOAD_FAILED = 'Die Datei konnte nicht hochgeladen werden. Bitte versuchen Sie es erneut.';

    // Texts and images are lists of the layout; their boxes are keyed by kind and place in the list.
    const LIST_OF = {text: 'texts', image: 'images'};

    // Every box keeps its own distance on each side.
    const SIDE_NAMES = {top: 'oben', right: 'rechts', bottom: 'unten', left: 'links'};
    const onEverySide = (distance) => ({top: distance, right: distance, bottom: distance, left: distance});
    // A button of the distance menu sets one side, or every side when it names none.
    const sidesOf = (button) => (button.dataset.slideDistanceSide ? [button.dataset.slideDistanceSide] : Object.keys(SIDE_NAMES));

    const boxEntries = (layout) => {
        const entries = [];
        if (layout.title) entries.push({key: 'title', kind: 'title', box: layout.title});
        layout.texts.forEach((box, index) => entries.push({key: `text-${index}`, kind: 'text', box}));
        layout.images.forEach((box, index) => entries.push({key: `image-${index}`, kind: 'image', box}));

        return entries;
    };

    const boxWithKey = (layout, key) => {
        const entry = boxEntries(layout).find(candidate => candidate.key === key);

        return entry ? entry.box : null;
    };

    const kindOf = (key) => key.split('-')[0];
    const placeOf = (key) => Number(key.split('-')[1]);

    const boxLabel = (key) => {
        if (key === 'title') return 'Titel';

        return `${kindOf(key) === 'text' ? 'Text' : 'Bild'} ${placeOf(key) + 1}`;
    };

    // The same layout with one box replaced, or removed when no box is given.
    const layoutWithBox = (layout, key, box) => {
        if (key === 'title') return {...layout, title: box};

        const list = LIST_OF[kindOf(key)];
        const boxes = layout[list].slice();
        if (box) {
            boxes[placeOf(key)] = box;
        } else {
            boxes.splice(placeOf(key), 1);
        }

        return {...layout, [list]: boxes};
    };

    const boxesOverlap = (one, other) => one.x < other.x + other.w && other.x < one.x + one.w
        && one.y < other.y + other.h && other.y < one.y + one.h;

    const sameArea = (one, other) => Boolean(one) === Boolean(other)
        && (!one || (one.x === other.x && one.y === other.y && one.w === other.w && one.h === other.h));

    const sameAreas = (some, others) => some.length === others.length && some.every((box, index) => sameArea(box, others[index]));

    const sameArrangement = (one, other) => sameArea(one.title, other.title)
        && sameAreas(one.texts, other.texts) && sameAreas(one.images, other.images);

    // Every rectangle of whole snap steps on the slide.
    const snapPlaces = (raster) => {
        const places = [];
        for (let x = 0; x < raster.columns; x += SNAP.x) {
            for (let y = 0; y < raster.rows; y += SNAP.y) {
                for (let w = SNAP.x; x + w <= raster.columns; w += SNAP.x) {
                    for (let h = SNAP.y; y + h <= raster.rows; h += SNAP.y) {
                        places.push({x, y, w, h});
                    }
                }
            }
        }

        return places;
    };

    const largestFreePlace = (layout, raster, [smallestWidth, smallestHeight]) => {
        const taken = boxEntries(layout).map(entry => entry.box);

        return snapPlaces(raster)
            .filter(place => place.w >= smallestWidth && place.h >= smallestHeight)
            .filter(place => !taken.some(box => boxesOverlap(place, box)))
            .reduce((largest, place) => (!largest || place.w * place.h > largest.w * largest.h ? place : largest), null);
    };

    const areaOf = (box) => ({x: box.x, y: box.y, w: box.w, h: box.h});

    const inReadingOrder = (boxes) => boxes.slice().sort((one, other) => one.y - other.y || one.x - other.x);

    // A ready-made arrangement filled with what the slide has, every box
    // keeping its look: the images from the top left on. The first text place
    // of a preset is where a title stood, so a slide that still has its title
    // keeps it there; the texts take the last places, so that a single text
    // gets the large one below the heading.
    const arrangedLike = (preset, layout) => {
        const images = inReadingOrder(layout.images.filter(image => image.id !== null));
        const texts = inReadingOrder(layout.texts);
        const titlePlace = layout.title ? preset.texts[0] : null;
        const textPlaces = preset.texts.slice(titlePlace ? 1 : 0);
        const firstWithText = Math.max(0, textPlaces.length - texts.length);

        return {
            ...preset,
            title: titlePlace && {...layout.title, ...areaOf(titlePlace)},
            texts: textPlaces.map((place, index) => (index >= firstWithText ? {...texts[index - firstWithText], ...areaOf(place)} : place)),
            images: preset.images.map((place, index) => (images[index] ? {...images[index], ...areaOf(place)} : place)),
        };
    };

    const savableLayout = (layout) => JSON.stringify({...layout, images: layout.images.filter(image => image.id !== null)});

    const SESSION_ENDED = 'Sie sind nicht mehr angemeldet. Bitte melden Sie sich in einem neuen Tab an und versuchen Sie es dann erneut.';

    // Answers with the id of the stored image, or fails with the text to show.
    // An XMLHttpRequest, because fetch does not tell how much of the file is sent.
    const postForImageId = (url, body, onProgress = () => {}) => new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.responseType = 'json';
        xhr.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable) onProgress(event.loaded / event.total);
        });
        xhr.addEventListener('load', () => {
            // Anything but JSON is no answer the page can read.
            const answer = xhr.getResponseHeader('X-Redirect-To') ? {ok: false, error: SESSION_ENDED} : xhr.response;
            if (!answer || !answer.ok) {
                reject(new Error((answer && answer.error) || UPLOAD_FAILED));
                return;
            }

            resolve(answer.id);
        });
        xhr.addEventListener('error', () => reject(new Error(UPLOAD_FAILED)));
        xhr.send(body);
    });

    // What an image place says while its file travels and the server takes it.
    const uploadStateOf = (file, fraction) => {
        const percent = Math.min(100, Math.round(fraction * 100));
        if (percent < 100) return `Wird hochgeladen… ${percent}%`;
        if (DOCUMENT_NAME.test(file.name)) return 'Das Dokument wird in ein Bild umgewandelt…';

        return file.size > MAX_IMAGE_BYTES ? 'Wird verkleinert…' : 'Wird gespeichert…';
    };

    const positionOf = (box) => `Spalte ${box.x / SNAP.x + 1} bis ${(box.x + box.w) / SNAP.x}, Zeile ${box.y / SNAP.y + 1} bis ${(box.y + box.h) / SNAP.y}`;

    const fitsOnSlide = (area, raster, [smallestWidth, smallestHeight]) => area.x >= 0 && area.y >= 0
        && area.x + area.w <= raster.columns && area.y + area.h <= raster.rows
        && area.w >= smallestWidth && area.h >= smallestHeight;

    const liesMostlyOn = (area, box) => {
        const shared = Math.max(0, Math.min(area.x + area.w, box.x + box.w) - Math.max(area.x, box.x))
            * Math.max(0, Math.min(area.y + area.h, box.y + box.h) - Math.max(area.y, box.y));

        return shared > area.w * area.h / 2;
    };

    // The layout with a box at another area, or null where the box may not be.
    // A box moved with its middle and more than half of itself onto another
    // changes places with it, so one step too far changes nothing. This is
    // what decides for the keys and for a finger that is on no other box.
    const layoutWithBoxAt = (layout, key, area, raster, smallest) => {
        const box = boxWithKey(layout, key);
        if (!fitsOnSlide(area, raster, smallest[kindOf(key)])) return null;

        const inTheWay = boxEntries(layout).filter(entry => entry.key !== key && boxesOverlap(area, entry.box));
        if (inTheWay.length === 0) return layoutWithBox(layout, key, {...box, ...area});

        const isMoved = area.w === box.w && area.h === box.h;
        const middle = {x: area.x + area.w / 2, y: area.y + area.h / 2};
        const other = inTheWay.find(entry => middle.x >= entry.box.x && middle.x < entry.box.x + entry.box.w
            && middle.y >= entry.box.y && middle.y < entry.box.y + entry.box.h);
        if (!isMoved || !other || !liesMostlyOn(area, other.box)) return null;

        return whyTheyCannotChangePlaces(layout, key, other.key, smallest) ? null : layoutWithPlacesChanged(layout, key, other.key);
    };

    // Two boxes change places by taking each other's area, size included.
    const layoutWithPlacesChanged = (layout, key, otherKey) => {
        const box = boxWithKey(layout, key);
        const other = boxWithKey(layout, otherKey);

        return layoutWithBox(layoutWithBox(layout, key, {...box, ...areaOf(other)}), otherKey, {...other, ...areaOf(box)});
    };

    // Why two boxes cannot change places, or null when they can: a text needs
    // a wider and an image a higher place than the other may have.
    const whyTheyCannotChangePlaces = (layout, key, otherKey, smallest) => {
        const fitsInPlaceOf = (one, other) => {
            const [smallestWidth, smallestHeight] = smallest[kindOf(one)];
            const place = boxWithKey(layout, other);

            return place.w >= smallestWidth && place.h >= smallestHeight;
        };
        if (!fitsInPlaceOf(key, otherKey)) return `${boxLabel(key)} passt nicht an den Platz von ${boxLabel(otherKey)}: Der Platz ist dafür zu klein.`;
        if (!fitsInPlaceOf(otherKey, key)) return `${boxLabel(otherKey)} passt nicht an den Platz von ${boxLabel(key)}: Der Platz ist dafür zu klein.`;

        return null;
    };

    // The box under the finger, except the one being dragged.
    const boxUnderThePointer = (layout, key, event, overlay, raster) => {
        const place = overlay.getBoundingClientRect();
        const column = (event.clientX - place.left) / place.width * raster.columns;
        const row = (event.clientY - place.top) / place.height * raster.rows;

        return boxEntries(layout).find(entry => entry.key !== key
            && column >= entry.box.x && column < entry.box.x + entry.box.w
            && row >= entry.box.y && row < entry.box.y + entry.box.h) || null;
    };

    const between = (lowest, value, highest) => Math.min(Math.max(value, lowest), highest);

    // The area of a box moved, or made larger or smaller at its lower right
    // ('se') or upper left ('nw') corner, by so many cells: it stays on the
    // slide and above its smallest size.
    const movedArea = (area, columns, rows, raster) => ({
        ...area,
        x: between(0, area.x + columns, raster.columns - area.w),
        y: between(0, area.y + rows, raster.rows - area.h),
    });

    const resizedArea = (area, columns, rows, raster, [smallestWidth, smallestHeight], corner = 'se') => {
        if (corner === 'se') {
            return {
                ...area,
                w: between(smallestWidth, area.w + columns, raster.columns - area.x),
                h: between(smallestHeight, area.h + rows, raster.rows - area.y),
            };
        }

        const right = area.x + area.w;
        const bottom = area.y + area.h;
        const x = between(0, area.x + columns, right - smallestWidth);
        const y = between(0, area.y + rows, bottom - smallestHeight);

        return {...area, x, y, w: right - x, h: bottom - y};
    };

    const placeOnSlide = (element, area, raster) => {
        element.style.left = `${area.x / raster.columns * 100}%`;
        element.style.top = `${area.y / raster.rows * 100}%`;
        element.style.width = `${area.w / raster.columns * 100}%`;
        element.style.height = `${area.h / raster.rows * 100}%`;
    };

    const drawSlideBoxes = (overlay, layout, raster, selectedKey, chooseImageLabel) => {
        overlay.replaceChildren(...boxEntries(layout).map(({key, kind, box}) => {
            const element = document.createElement('button');
            element.type = 'button';
            element.className = 'slide-box';
            element.dataset.box = key;
            placeOnSlide(element, box, raster);
            element.classList.toggle('is-selected', key === selectedKey);
            element.setAttribute('aria-pressed', String(key === selectedKey));
            element.setAttribute('aria-label', `${boxLabel(key)}, ${positionOf(box)}`);
            if (kind === 'image' && box.id === null) {
                element.classList.add('is-empty');
                element.textContent = chooseImageLabel;
            }
            if (key === selectedKey) {
                element.append(...['se', 'nw'].map(corner => {
                    const grip = document.createElement('span');
                    grip.className = `slide-box-grip slide-box-grip-${corner}`;
                    grip.dataset.slideGrip = corner;

                    return grip;
                }));
            }

            return element;
        }));
    };

    // Moving the selected box with a finger, the mouse or a pen: the box
    // itself moves it, the grip at its corner changes its size, and while the
    // crop of an image is being chosen the image is pushed inside its box.
    // The element is only placed anew while it is dragged: drawing the overlay
    // again would end the drag.
    const bindBoxDragging = (overlay, raster, smallest, slide) => {
        let drag = null;

        const cellsDragged = (event) => ({
            columns: Math.round((event.clientX - drag.x) / overlay.clientWidth * raster.columns / SNAP.x) * SNAP.x,
            rows: Math.round((event.clientY - drag.y) / overlay.clientHeight * raster.rows / SNAP.y) * SNAP.y,
        });

        // Pushed only along the side on which the image is cut: the other
        // way nothing would be seen now and the crop would shift later.
        const cropDragged = (event, box) => layoutWithBox(slide.layout(), drag.key, {
            ...box,
            focusX: drag.isCut.sideways ? Math.round(between(0, box.focusX - (event.clientX - drag.x) / drag.element.clientWidth * 100, 100)) : box.focusX,
            focusY: drag.isCut.upright ? Math.round(between(0, box.focusY - (event.clientY - drag.y) / drag.element.clientHeight * 100, 100)) : box.focusY,
        });

        // The other boxes stand where letting go now would put them, so a
        // change of places is seen before it happens.
        const showWhereTheOthersWouldBe = (layout) => {
            overlay.querySelectorAll('.slide-box').forEach(element => {
                if (element === drag.element) return;

                const now = boxWithKey(slide.layout(), element.dataset.box);
                const then = boxWithKey(layout || slide.layout(), element.dataset.box);
                placeOnSlide(element, then, raster);
                element.classList.toggle('is-changing-places', !sameArea(then, now));
            });
        };

        const giveUp = () => {
            if (!drag) return;

            drag = null;
            slide.cancelDrag();
        };

        overlay.addEventListener('pointerdown', (event) => {
            const element = event.target.closest('.slide-box.is-selected');
            if (!element || !event.isPrimary || window.innerWidth < NARROWEST_WINDOW_FOR_DRAGGING) return;

            const grip = event.target.closest('[data-slide-grip]');
            drag = {element, key: element.dataset.box, x: event.clientX, y: event.clientY, layout: null, refusal: null, hasMoved: false};
            drag.action = slide.isCropping() ? 'crop' : grip ? 'resize' : 'move';
            drag.corner = grip && grip.dataset.slideGrip;
            drag.isCut = drag.action === 'crop' ? slide.whereTheImageIsCut(drag.key) : null;
            element.setPointerCapture(event.pointerId);
        });

        overlay.addEventListener('pointermove', (event) => {
            if (!drag) return;

            const box = boxWithKey(slide.layout(), drag.key);
            if (drag.action === 'crop') {
                drag.layout = cropDragged(event, box);
                drag.hasMoved = true;
                slide.previewDrag(drag.layout);
                return;
            }

            const {columns, rows} = cellsDragged(event);
            const area = drag.action === 'resize' ? resizedArea(areaOf(box), columns, rows, raster, smallest[kindOf(drag.key)], drag.corner) : movedArea(areaOf(box), columns, rows, raster);
            // Dropped where the finger is on another box, the two change
            // places whatever their sizes; elsewhere the area decides.
            const target = drag.action === 'move' ? boxUnderThePointer(slide.layout(), drag.key, event, overlay, raster) : null;
            drag.hasMoved = drag.hasMoved || !sameArea(area, box) || Boolean(target);
            drag.refusal = target ? whyTheyCannotChangePlaces(slide.layout(), drag.key, target.key, smallest) : null;
            if (target) {
                drag.layout = drag.refusal ? null : layoutWithPlacesChanged(slide.layout(), drag.key, target.key);
            } else {
                drag.layout = sameArea(area, box) ? null : layoutWithBoxAt(slide.layout(), drag.key, area, raster, smallest);
            }
            placeOnSlide(drag.element, area, raster);
            drag.element.classList.toggle('is-refused', drag.layout === null && (Boolean(target) || !sameArea(area, box)));
            showWhereTheOthersWouldBe(drag.layout);
        });

        overlay.addEventListener('pointerup', () => {
            if (!drag) return;

            const {layout, hasMoved, refusal} = drag;
            drag = null;
            if (hasMoved) slide.endDrag(layout, refusal);
        });

        // The system takes the finger away, for a scroll or a gesture of its own.
        overlay.addEventListener('pointercancel', giveUp);
        // A finger mostly rests a moment before it drags. That is a long
        // press, and the menu it opens would take the finger away.
        overlay.addEventListener('contextmenu', (event) => {
            if (event.target.closest('.slide-box.is-selected')) event.preventDefault();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') giveUp();
        });
    };

    const initSlideEditor = () => {
        const editor = document.querySelector('[data-slide-editor]');
        if (!editor) return;

        const form = editor.closest('form');
        const frame = editor.querySelector('iframe');
        const overlay = editor.querySelector('[data-slide-overlay]');
        const layoutField = form.querySelector('input[name$="[layout]"]');
        const imageInput = editor.querySelector('[data-slide-image-input]');
        const announcement = editor.querySelector('[data-slide-announcement]');
        const presets = JSON.parse(editor.dataset.presets);
        const smallest = JSON.parse(editor.dataset.smallest);
        const raster = {columns: Number(editor.dataset.columns), rows: Number(editor.dataset.rows)};

        const colorInput = editor.querySelector('[data-slide-color]');
        const titleField = form.querySelector('input[name$="[title]"]');
        const backgroundInput = form.querySelector('input[name$="[backgroundColor]"]');
        // Everything the arrows of the bar take back and bring again.
        let state = {layout: JSON.parse(editor.dataset.layout), background: backgroundInput.value, title: titleField.value};
        let selectedKey = null;
        let writingKey = null;
        // What the text being written says, until it becomes a step: {key, html}.
        let writtenText = null;
        let keyAwaitingImage = null;
        let isUploading = false;
        let isCropping = false;
        let hasJustDragged = false;
        let hasUnsavedChanges = false;
        let isAskingForTheTitle = false;
        let latestRequest = 0;
        let renderTimer = null;
        const earlier = [];
        const later = [];

        const say = (text) => {
            announcement.textContent = text;
        };

        let problemToast = null;
        const showProblem = (text) => {
            if (problemToast) problemToast.remove();
            problemToast = text === '' ? null : showToast(text, 'danger');
        };

        // Told once when text stops fitting; a closed note comes back only
        // after the text has fitted in between.
        let overflowToast = null;
        const tellAboutOverflow = (isOverflowing) => {
            if (isOverflowing === (overflowToast !== null)) return;

            if (overflowToast) overflowToast.remove();
            overflowToast = isOverflowing
                ? showToast('Der Text passt nicht vollständig in sein Element. Kürzen Sie ihn, wählen Sie eine kleinere Schrift oder geben Sie ihm mehr Platz.', 'warning')
                : null;
        };

        // The slide shows the title first, then the texts in the order of the layout.
        const writtenElements = () => {
            const elements = {};
            const title = frame.contentDocument.querySelector('.tv-box .tv-article-title');
            if (title) elements.title = title;
            frame.contentDocument.querySelectorAll('.tv-box .tv-article-body').forEach((text, index) => {
                elements[`text-${index}`] = text;
            });

            return elements;
        };

        const writtenElement = (key) => writtenElements()[key] || null;

        const markOverflow = () => {
            let isAnyOverflowing = false;
            Object.entries(writtenElements()).forEach(([key, written]) => {
                const box = written.parentNode;
                const isOverflowing = box.scrollHeight > box.clientHeight + 1;
                isAnyOverflowing = isAnyOverflowing || isOverflowing;
                const element = overlay.querySelector(`[data-box="${key}"]`);
                if (element) element.classList.toggle('is-overflowing', isOverflowing);
            });
            tellAboutOverflow(isAnyOverflowing);
        };

        const render = async () => {
            const viewport = frame.contentDocument && frame.contentDocument.getElementById('tv-slider');
            if (!viewport) return;

            const request = ++latestRequest;
            const response = await fetch(editor.dataset.previewUrl, {method: 'POST', body: new FormData(form), headers: {'X-Requested-With': 'XMLHttpRequest'}});
            const slide = await response.text();
            if (response.headers.has('X-Redirect-To')) showProblem(SESSION_ENDED);
            if (response.status !== 200 || request !== latestRequest) return;

            viewport.innerHTML = slide;
            keepWhatWasWrittenMeanwhile();
            markOverflow();
            letWrite();
        };

        const renderSoon = () => {
            clearTimeout(renderTimer);
            renderTimer = setTimeout(render, 250);
        };

        // Texts are written on the slide itself: the element in the frame
        // becomes editable, the box of the overlay above it lets the finger
        // through, and every key is copied into the layout's field (a title
        // into the form's title field). The
        // slide is not fetched anew for a typed key, that would take the
        // cursor away; when it is fetched for another reason, writing goes on
        // at the end of the text.
        const letWrite = () => {
            editor.classList.toggle('is-writing', writingKey !== null);
            overlay.querySelectorAll('.slide-box').forEach(box => {
                box.classList.toggle('is-written', box.dataset.box === writingKey);
            });
            const written = writingKey && writtenElement(writingKey);
            // An element just added is on the slide only with the next answer.
            if (!written) return;

            written.contentEditable = 'true';
            written.style.minHeight = '100%';
            written.style.outline = 'none';
            written.focus();

            const end = frame.contentDocument.createRange();
            end.selectNodeContents(written);
            end.collapse(false);
            frame.contentDocument.getSelection().removeAllRanges();
            frame.contentDocument.getSelection().addRange(end);
        };

        // The layout with the text being written in it.
        const layoutAsWritten = () => {
            if (!writtenText) return state.layout;

            return layoutWithBox(state.layout, writtenText.key, {...boxWithKey(state.layout, writtenText.key), html: writtenText.html});
        };

        // The slide that arrives was asked for some keys ago: the fields
        // know what has been written since.
        const keepWhatWasWrittenMeanwhile = () => {
            const written = writingKey && writtenElement(writingKey);
            if (!written) return;

            if (writingKey === 'title') {
                written.textContent = titleField.value;
            } else if (writtenText) {
                written.innerHTML = writtenText.html;
            }
        };

        const isWritingText = () => writingKey !== null && kindOf(writingKey) === 'text';

        const copyWhatIsWritten = () => {
            hasUnsavedChanges = true;
            const written = writtenElement(writingKey);
            if (writingKey === 'title') {
                titleField.value = written.textContent.trim();
                titleField.dispatchEvent(new Event('input'));
                return;
            }

            const isEmpty = written.textContent.trim() === '' && !written.querySelector('li');
            writtenText = {key: writingKey, html: isEmpty ? '' : written.innerHTML};
            layoutField.value = savableLayout(layoutAsWritten());
        };

        // A box without anything written says what it is for.
        const labelBlankBoxes = () => {
            const layout = layoutAsWritten();
            boxEntries(layout).filter(entry => entry.kind !== 'image').forEach(({key, kind, box}) => {
                const written = kind === 'title' ? titleField.value : box.html;
                overlay.querySelector(`[data-box="${key}"]`).dataset.blank = written.trim() === '' ? (kind === 'title' ? 'Titel' : 'Text') : '';
            });
        };

        const bindWritingOnTheSlide = () => {
            const page = frame.contentDocument;
            const refreshFormats = bindEditorToolbar(editor.querySelector('[data-editor-toolbar]'), () => (isWritingText() ? writtenElement(writingKey) : null));

            page.execCommand('defaultParagraphSeparator', false, 'p');
            page.addEventListener('input', () => {
                if (!writingKey) return;

                copyWhatIsWritten();
                labelBlankBoxes();
                markOverflow();
            });
            page.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') stopWriting();
                if (event.key === 'Enter' && writingKey === 'title') event.preventDefault();
            });
            page.addEventListener('paste', (event) => {
                if (isWritingText()) {
                    pasteCleaned(editor.querySelector('[data-editor-toolbar]').dataset.cleanUrl, event);
                } else if (writingKey === 'title') {
                    event.preventDefault();
                    page.execCommand('insertText', false, event.clipboardData.getData('text/plain').replace(/\s+/g, ' '));
                }
            });
            page.addEventListener('selectionchange', refreshFormats);
            // A tap into the frame is not seen by this page, so its popovers are not closed by it.
            page.addEventListener('pointerdown', () => editor.querySelectorAll(':popover-open').forEach(popover => popover.hidePopover()));
        };

        // The colour the server gave a title or text that has none of its own,
        // read from the slide as "#rrggbb" for the colour field.
        const colorShownFor = (key) => {
            const written = writtenElement(key);
            if (!written) return '#ffffff';

            const parts = getComputedStyle(written).color.match(/\d+/g).slice(0, 3);

            return '#' + parts.map(part => Number(part).toString(16).padStart(2, '0')).join('');
        };

        // A button of a menu that stands for the selected element's present choice.
        const markChosen = (selector, isChosen) => {
            editor.querySelectorAll(selector).forEach(button => {
                const chosen = Boolean(isChosen(button));
                button.classList.toggle('is-active', chosen);
                button.setAttribute('aria-pressed', String(chosen));
            });
        };

        const showTools = () => {
            const kind = selectedKey ? kindOf(selectedKey) : 'none';
            const box = selectedKey ? boxWithKey(state.layout, selectedKey) : null;
            const shown = {none: ['none'], title: ['text', 'title'], text: ['text'], image: ['image', 'any']}[kind];
            if (kind === 'title' || kind === 'text') {
                shown.push(...(writingKey ? ['writing'] : ['write', 'any']));
            }
            if (isWritingText()) shown.push('text-formats');

            if (isCropping) shown.push('cropping');

            editor.querySelectorAll('[data-slide-tools]').forEach(tools => {
                tools.hidden = !shown.includes(tools.dataset.slideTools);
            });
            if (kind === 'title' || kind === 'text') {
                colorInput.value = box.color || colorShownFor(selectedKey);
                markChosen('[data-slide-color-automatic]', () => box.color === null);
            }
            markChosen('[data-slide-size]', button => box && button.dataset.slideSize === box.size);
            markChosen('[data-slide-distance]', button => box && sidesOf(button).every(side => box.distance[side] === button.dataset.slideDistance));
            markChosen('[data-slide-title-align]', button => kind === 'title' && button.dataset.slideTitleAlign === box.align);
            editor.querySelectorAll('[data-slide-title-align-shown]').forEach(icon => {
                icon.hidden = !(kind === 'title' && icon.dataset.slideTitleAlignShown === box.align);
            });
            markChosen('[data-slide-fill]', button => kind === 'image' && (button.dataset.slideFill === '1') === box.fill);

            editor.querySelector('[data-slide-crop]').hidden = !(kind === 'image' && box.fill && box.id !== null);
            overlay.classList.toggle('is-cropping', isCropping);
        };

        // Why an element cannot be added now, or null when it can.
        const refusalToAdd = (kind) => {
            const maxImages = Number(editor.dataset.maxImages);
            const maxTexts = Number(editor.dataset.maxTexts);
            if (kind === 'image' && state.layout.images.length >= maxImages) return `Eine Seite hat höchstens ${maxImages} Bilder.`;
            if (kind === 'text' && state.layout.texts.length >= maxTexts) return `Eine Seite hat höchstens ${maxTexts} Texte.`;
            if (largestFreePlace(state.layout, raster, smallest[kind]) === null) {
                return `Auf der Seite ist kein Platz frei für ${{image: 'ein Bild', text: 'einen Text'}[kind]}. Machen Sie ein anderes Element kleiner.`;
            }

            return null;
        };

        // The buttons stay in sight; one that cannot add says why when it is tapped.
        const showWhatCanBeAdded = () => {
            editor.querySelectorAll('[data-slide-add]').forEach(button => {
                button.setAttribute('aria-disabled', String(refusalToAdd(button.dataset.slideAdd) !== null));
            });
            // The title names the article in lists as well: a slide without one still asks for it.
            editor.querySelector('[data-slide-name]').hidden = Boolean(state.layout.title);
            editor.querySelectorAll('[data-slide-preset]').forEach(button => {
                button.setAttribute('aria-pressed', String(sameArrangement(presets[button.dataset.slidePreset].layout, state.layout)));
            });
        };

        const showControls = () => {
            if (writingKey !== selectedKey) writingKey = null;

            layoutField.value = savableLayout(layoutAsWritten());
            drawSlideBoxes(overlay, state.layout, raster, selectedKey, editor.dataset.chooseImageLabel);
            labelBlankBoxes();
            showTools();
            showWhatCanBeAdded();
            editor.querySelector('[data-slide-undo]').disabled = earlier.length === 0;
            editor.querySelector('[data-slide-redo]').disabled = later.length === 0;
        };

        const show = () => {
            showControls();
            render();
        };

        // The cursor is set at once, without waiting for the server: a
        // touch keyboard only comes up for a focus that follows the finger.
        const startWriting = (key) => {
            selectedKey = key;
            writingKey = key;
            isCropping = false;
            showControls();
            letWrite();
            say(`${boxLabel(key)} schreiben`);
        };

        const stopWriting = () => {
            if (!writingKey) return;

            writingKey = null;
            takeWhatWasWritten();
            show();
            say('Fertig geschrieben');
        };

        const BARELY_READABLE = 1.6;
        const brightnessOf = (color) => {
            const [red, green, blue] = [1, 3, 5].map(at => parseInt(color.slice(at, at + 2), 16) / 255)
                .map(part => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));

            return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
        };
        const contrastBetween = (one, other) => {
            const [darker, lighter] = [brightnessOf(one), brightnessOf(other)].sort((a, b) => a - b);

            return (lighter + 0.05) / (darker + 0.05);
        };

        // A colour chosen for a title or text is the user's; said once when
        // it nearly disappears on the background.
        let unreadableToast = null;
        const warnAboutTextThatCannotBeRead = () => {
            const isUnreadable = boxEntries(state.layout).filter(entry => entry.kind !== 'image')
                .some(({box}) => box.color && contrastBetween(box.color, state.background) < BARELY_READABLE);
            if (isUnreadable === (unreadableToast !== null)) return;

            if (unreadableToast) unreadableToast.remove();
            unreadableToast = isUnreadable ? showToast('Die Schrift ist auf diesem Hintergrund kaum zu lesen. Wählen Sie eine andere Schriftfarbe oder „Auto“.', 'warning') : null;
        };

        // Before anything else happens, what was written becomes a step of its own.
        const takeWhatWasWritten = () => {
            const layout = layoutAsWritten();
            writtenText = null;
            if (titleField.value === state.title && layout === state.layout) return;

            earlier.push(state);
            later.length = 0;
            state = {...state, title: titleField.value, layout};
        };

        const change = (changed, said) => {
            takeWhatWasWritten();
            hasUnsavedChanges = true;
            earlier.push(state);
            later.length = 0;
            state = {...state, ...changed};
            showProblem('');
            show();
            say(said);
            warnAboutTextThatCannotBeRead();
        };

        const stepThroughHistory = (from, to, said) => {
            takeWhatWasWritten();
            if (from.length === 0) return;

            to.push(state);
            state = from.pop();
            titleField.value = state.title;
            backgroundInput.value = state.background;
            showBackground();
            hasUnsavedChanges = true;
            selectedKey = null;
            show();
            say(said);
        };

        const select = (key) => {
            takeWhatWasWritten();
            isCropping = isCropping && key === selectedKey;
            selectedKey = key;
            show();
            const selected = key && overlay.querySelector(`[data-box="${key}"]`);
            if (selected) selected.focus({preventScroll: true});
            say(key ? `${boxLabel(key)} ausgewählt` : '');
        };

        const changeSelectedBox = (changes, said) => {
            const box = {...boxWithKey(state.layout, selectedKey), ...changes};
            change({layout: layoutWithBox(state.layout, selectedKey, box)}, said);
        };

        const add = (kind) => {
            const place = largestFreePlace(state.layout, raster, smallest[kind]);
            // Images meet their neighbours; letters keep off the edge and the images.
            const box = kind === 'image'
                ? {...place, distance: onEverySide('none'), id: null, fill: true, focusX: 50, focusY: 50}
                : {...place, distance: onEverySide('narrow'), size: 'm', align: 'left', color: null, html: ''};
            const key = `${kind}-${state.layout[LIST_OF[kind]].length}`;
            isCropping = false;
            selectedKey = key;
            change({layout: layoutWithBox(state.layout, key, box)}, `${boxLabel(key)} hinzugefügt`);
        };

        const removeSelected = () => {
            const key = selectedKey;
            selectedKey = null;
            change({layout: layoutWithBox(state.layout, key, null)}, `${boxLabel(key)} entfernt`);
        };

        const chooseImageFor = (key) => {
            if (isUploading) return;

            keyAwaitingImage = key;
            imageInput.click();
        };

        // Until the image is in its place nothing else may change the slide
        // or save it: the article would be stored without that image.
        const holdTheSlide = (isHeld) => {
            isUploading = isHeld;
            editor.classList.toggle('is-uploading', isHeld);
            editor.querySelectorAll('.slide-editor-head, .slide-editor-bar').forEach(part => { part.inert = isHeld; });
        };

        // Resolves when the image is in its place or the failure is shown.
        // The upload is given a function that puts a text into the place.
        const waitForImage = async (key, isDocument, upload) => {
            const element = overlay.querySelector(`[data-box="${key}"]`);
            holdTheSlide(true);
            element.classList.add('is-empty');
            element.textContent = 'Wird hochgeladen…';
            showProblem('');

            try {
                // The place is looked up anew: the slide may be drawn again meanwhile.
                const id = await upload((text) => { overlay.querySelector(`[data-box="${key}"]`).textContent = text; });
                selectedKey = key;
                const box = boxWithKey(state.layout, key);
                // A page cut to fill its place would lose its text.
                change({layout: layoutWithBox(state.layout, key, {...box, id, fill: isDocument ? false : box.fill})}, `${boxLabel(key)} eingefügt`);
            } catch (failure) {
                showProblem(failure.message);
                show();
            } finally {
                holdTheSlide(false);
            }
        };

        const uploadChosenImage = () => {
            const file = imageInput.files[0];
            imageInput.value = '';
            if (!file) return;

            const body = new FormData();
            body.append('_token', editor.dataset.imageUploadToken);
            body.append('image', file);
            if (editor.dataset.articleId) body.append('article', editor.dataset.articleId);

            waitForImage(keyAwaitingImage, DOCUMENT_NAME.test(file.name), (say) => postForImageId(editor.dataset.imageUploadUrl, body, (fraction) => say(uploadStateOf(file, fraction))));
        };

        // An article shown beside its image so far brings that image along.
        const takeOverTheArticlesImage = () => {
            if (!editor.dataset.adoptUrl || state.layout.images.length === 0) return;

            const body = new FormData();
            body.append('_token', editor.dataset.imageUploadToken);
            waitForImage('image-0', false, () => postForImageId(editor.dataset.adoptUrl, body)).then(() => {
                // The article comes with its image: that is no step to take back
                // and nothing to save yet.
                hasUnsavedChanges = false;
                earlier.length = 0;
                selectedKey = null;
                show();
            });
        };

        const SECONDS_A_REFUSAL_STAYS = 6;

        // A drag ends with a click on the box as well; that click must not
        // select anew or ask for an image.
        const ignoreTheClickOfTheDrag = () => {
            hasJustDragged = true;
            setTimeout(() => {
                hasJustDragged = false;
            }, 0);
        };

        const cancelDrag = () => {
            ignoreTheClickOfTheDrag();
            show();
        };

        const endDrag = (layout, refusal) => {
            ignoreTheClickOfTheDrag();
            if (!layout) {
                show();
                showToast(refusal || 'Dort ist kein Platz. Verkleinern Sie zuerst ein Element, oder lassen Sie es auf einem anderen los, um die Plätze zu tauschen.', 'danger', SECONDS_A_REFUSAL_STAYS);
                return;
            }

            const key = selectedKey;
            change({layout}, `${boxLabel(key)}: ${positionOf(boxWithKey(layout, key))}`);
        };

        const moveWithTheKeyboard = (event) => {
            const step = {ArrowLeft: [-SNAP.x, 0], ArrowRight: [SNAP.x, 0], ArrowUp: [0, -SNAP.y], ArrowDown: [0, SNAP.y]}[event.key];
            if (!step || !selectedKey || event.target.dataset.box !== selectedKey) return;

            event.preventDefault();
            const box = boxWithKey(state.layout, selectedKey);
            const area = event.shiftKey ? resizedArea(areaOf(box), ...step, raster, smallest[kindOf(selectedKey)]) : movedArea(areaOf(box), ...step, raster);
            // A key has no way to say "onto the neighbour": where a step is
            // in the way, a whole length of the box is tried.
            const onTheNeighbour = movedArea(areaOf(box), Math.sign(step[0]) * box.w, Math.sign(step[1]) * box.h, raster);
            const layout = sameArea(area, box) ? null
                : layoutWithBoxAt(state.layout, selectedKey, area, raster, smallest)
                    || (event.shiftKey ? null : layoutWithBoxAt(state.layout, selectedKey, onTheNeighbour, raster, smallest));
            if (!layout) {
                showToast('Dort ist kein Platz.', 'danger', SECONDS_A_REFUSAL_STAYS);
                return;
            }

            change({layout}, `${boxLabel(selectedKey)}: ${positionOf(boxWithKey(layout, selectedKey))}`);
            overlay.querySelector(`[data-box="${selectedKey}"]`).focus();
        };

        bindBoxDragging(overlay, raster, smallest, {
            layout: () => state.layout,
            isCropping: () => isCropping,
            previewDrag: (layout) => {
                layoutField.value = savableLayout(layout);
                renderSoon();
            },
            endDrag,
            cancelDrag,
            whereTheImageIsCut: (key) => {
                // The slide shows only the places that have an image.
                const shownBefore = state.layout.images.slice(0, Number(key.split('-')[1])).filter(place => place.id !== null).length;
                const image = frame.contentDocument.querySelectorAll('.tv-box img')[shownBefore];
                // The slide with this image has not arrived yet.
                if (!image) return {sideways: true, upright: true};

                const picture = image.getBoundingClientRect();
                const place = image.parentNode.getBoundingClientRect();

                return {sideways: picture.width > place.width + 1, upright: picture.height > place.height + 1};
            },
        });
        overlay.addEventListener('keydown', moveWithTheKeyboard);
        const toggleCropping = () => {
            isCropping = !isCropping;
            show();
            say(isCropping ? 'Ziehen Sie das Bild in seinem Feld, bis der Ausschnitt passt.' : 'Ausschnitt gewählt');
        };
        editor.querySelector('[data-slide-crop]').addEventListener('click', toggleCropping);
        editor.querySelector('[data-slide-crop-done]').addEventListener('click', toggleCropping);

        // The boxes mostly fill the slide, so there is nothing free on it to
        // tap: a tap beside bar and slide lets go of the selected element.
        // The path is asked, not the target's parents: a tapped box is
        // drawn anew by its own handler and has left the page by now.
        const bar = editor.querySelector('.slide-editor-bar');
        const screen = editor.querySelector('.slide-editor-screen');
        document.addEventListener('click', (event) => {
            const isTheChoosersOwnClick = event.target === imageInput;
            const path = event.composedPath();
            const isOnBarOrSlide = path.includes(bar) || path.includes(screen);
            if (selectedKey && !isUploading && !isTheChoosersOwnClick && !isOnBarOrSlide) select(null);
        });

        overlay.addEventListener('click', (event) => {
            const element = event.target.closest('[data-box]');
            if (isUploading || hasJustDragged) return;
            if (!element) {
                select(null);
                return;
            }

            const key = element.dataset.box;
            if (key === selectedKey && kindOf(key) !== 'image') {
                startWriting(key);
                return;
            }

            select(key);
            if (boxWithKey(state.layout, key).id === null) {
                chooseImageFor(key);
            }
        });
        imageInput.addEventListener('change', uploadChosenImage);

        editor.querySelector('[data-slide-undo]').addEventListener('click', () => stepThroughHistory(earlier, later, 'Rückgängig gemacht'));
        editor.querySelector('[data-slide-redo]').addEventListener('click', () => stepThroughHistory(later, earlier, 'Wiederholt'));
        editor.querySelector('[data-slide-remove]').addEventListener('click', removeSelected);
        const showBackground = () => {
            editor.querySelector('[data-slide-background-dot]').style.backgroundColor = backgroundInput.value;
        };
        editor.querySelectorAll('[data-slide-open]').forEach(button => {
            button.addEventListener('click', () => editor.querySelector(`[data-slide-dialog="${button.dataset.slideOpen}"]`).showModal());
        });
        // A dialog closes with a choice, with its button and with a tap beside it.
        editor.querySelectorAll('[data-slide-dialog]').forEach(dialog => {
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog || event.target.closest('[data-slide-dialog-close], [data-slide-preset], [data-color-suggestion]')) {
                    dialog.close();
                }
            });
        });
        backgroundInput.addEventListener('change', () => editor.querySelector('[data-slide-dialog="background"]').close());
        // A colour field reports every colour its picker passes: the one it
        // rests on is the step.
        let backgroundTimer = null;
        backgroundInput.addEventListener('input', () => {
            showBackground();
            clearTimeout(backgroundTimer);
            backgroundTimer = setTimeout(() => {
                if (backgroundInput.value !== state.background) change({background: backgroundInput.value}, 'Hintergrund geändert');
            }, 400);
        });
        showBackground();
        editor.querySelector('[data-slide-write]').addEventListener('click', () => startWriting(selectedKey));
        editor.querySelector('[data-slide-write-done]').addEventListener('click', stopWriting);
        const LEAVE_QUESTION = 'Der Artikel ist noch nicht gespeichert. Möchten Sie die Seite wirklich verlassen?';
        ['input', 'change'].forEach(type => form.addEventListener(type, () => {
            hasUnsavedChanges = true;
        }));
        const stopAskingForTheTitle = () => {
            if (!isAskingForTheTitle || titleField.value.trim() === '') return;

            isAskingForTheTitle = false;
            showProblem('');
        };
        titleField.addEventListener('input', stopAskingForTheTitle);
        window.addEventListener('beforeunload', (event) => {
            if (hasUnsavedChanges) event.preventDefault();
        });
        // iPadOS asks nothing when a page is left, so the links ask themselves.
        document.addEventListener('click', (event) => {
            const link = event.target.closest('a[href]');
            if (!link || !hasUnsavedChanges || link.target === '_blank' || link.hasAttribute('download')) return;

            if (confirm(LEAVE_QUESTION)) {
                hasUnsavedChanges = false;
            } else {
                event.preventDefault();
            }
        });
        form.addEventListener('submit', (event) => {
            if (!isUploading && titleField.value.trim() !== '') {
                hasUnsavedChanges = false;
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            if (isUploading) {
                showProblem('Bitte warten Sie, bis das Bild eingefügt ist, und speichern Sie dann.');
                return;
            }

            showProblem('Bitte geben Sie einen Titel an.');
            isAskingForTheTitle = true;
            if (state.layout.title) {
                startWriting('title');
            } else {
                titleField.focus();
            }
        });
        editor.querySelector('[data-slide-replace]').addEventListener('click', () => chooseImageFor(selectedKey));
        editor.querySelectorAll('[data-slide-size]').forEach(button => {
            button.addEventListener('click', () => changeSelectedBox({size: button.dataset.slideSize}, `Schriftgröße: ${button.textContent}`));
        });
        editor.querySelectorAll('[data-slide-distance]').forEach(button => {
            button.addEventListener('click', () => {
                const distance = {...boxWithKey(state.layout, selectedKey).distance};
                sidesOf(button).forEach(side => {
                    distance[side] = button.dataset.slideDistance;
                });
                const side = button.dataset.slideDistanceSide;
                changeSelectedBox({distance}, `Abstand${side ? ' ' + SIDE_NAMES[side] : ''}: ${button.textContent}`);
            });
        });
        editor.querySelectorAll('[data-slide-title-align]').forEach(button => {
            button.addEventListener('click', () => changeSelectedBox({align: button.dataset.slideTitleAlign}, button.title));
        });
        // "change" comes once when the colour is chosen, "input" for every colour passed on the way.
        colorInput.addEventListener('change', () => changeSelectedBox({color: colorInput.value}, `Schriftfarbe ${colorInput.value}`));
        editor.querySelector('[data-slide-color-automatic]').addEventListener('click', () => changeSelectedBox({color: null}, 'Schriftfarbe automatisch'));
        editor.querySelectorAll('[data-slide-fill]').forEach(button => {
            button.addEventListener('click', () => changeSelectedBox({fill: button.dataset.slideFill === '1'}, button.title));
        });
        editor.querySelectorAll('[data-slide-add]').forEach(button => {
            button.addEventListener('click', () => {
                const refusal = refusalToAdd(button.dataset.slideAdd);
                if (refusal) {
                    showToast(refusal, 'danger', SECONDS_A_REFUSAL_STAYS);
                    return;
                }
                add(button.dataset.slideAdd);
            });
        });
        editor.querySelectorAll('[data-slide-preset]').forEach(button => {
            button.addEventListener('click', () => {
                selectedKey = null;
                change({layout: arrangedLike(presets[button.dataset.slidePreset].layout, state.layout)}, `Aufteilung: ${button.textContent.trim()}`);
            });
        });

        // The colour of a text is shown by its own change at once.
        form.addEventListener('input', (event) => {
            if (event.target !== colorInput) renderSoon();
        });
        frame.addEventListener('load', () => {
            bindWritingOnTheSlide();
            render();
        });
        // A frame that comes from the cache can have loaded before this
        // script runs; its load event is then over.
        if (frame.contentDocument.readyState === 'complete' && frame.contentDocument.getElementById('tv-slider')) {
            bindWritingOnTheSlide();
        }
        fitFrameToItsScreen(frame);
        show();
        takeOverTheArticlesImage();
    };

    // A short tour of the slide editor: it comes by itself until it has been
    // closed once in this browser, and again from its button.
    const SLIDE_TOUR_SEEN = 'km-slide-tour';
    const hasSeenTheSlideTour = () => {
        try {
            return localStorage.getItem(SLIDE_TOUR_SEEN) !== null;
        } catch {
            return false;
        }
    };
    const rememberTheSlideTour = () => {
        try {
            localStorage.setItem(SLIDE_TOUR_SEEN, 'seen');
        } catch {
            // Private mode: the tour then comes again with the next page.
        }
    };

    // A popover of the slide editor's bar opens below its button and inside
    // the window. Scrolling closes it: it would stay where the button was.
    const keepBelowItsButton = (popover, button) => {
        const SPACE = 8;
        const close = () => popover.hidePopover();
        popover.addEventListener('beforetoggle', (event) => {
            if (event.newState !== 'open') return;
            const place = button.getBoundingClientRect();
            popover.style.top = `${place.bottom + SPACE}px`;
            popover.style.left = `${place.left}px`;
        });
        popover.addEventListener('toggle', (event) => {
            if (event.newState === 'open') {
                const widest = window.innerWidth - popover.offsetWidth - SPACE;
                popover.style.left = `${Math.max(SPACE, Math.min(parseFloat(popover.style.left), widest))}px`;
                window.addEventListener('scroll', close, {capture: true, once: true});
                return;
            }
            window.removeEventListener('scroll', close, {capture: true});
        });
    };

    // The hint of the slide editor's bar opens under its button: on a tap,
    // and with a mouse while the pointer rests on the button.
    const initSlideEditorHint = () => {
        const hint = document.querySelector('[data-slide-hint]');
        if (!hint) return;

        const button = document.querySelector('[data-slide-hint-open]');
        let isOpenedByHover = false;
        const close = () => hint.hidePopover();
        keepBelowItsButton(hint, button);
        hint.addEventListener('toggle', (event) => {
            if (event.newState !== 'open') isOpenedByHover = false;
        });
        button.addEventListener('pointerenter', (event) => {
            if (event.pointerType !== 'mouse' || hint.matches(':popover-open')) return;
            isOpenedByHover = true;
            hint.showPopover();
        });
        button.addEventListener('pointerleave', () => {
            if (isOpenedByHover) close();
        });
        // A click on the button would otherwise close the hint the mouse opened.
        button.addEventListener('click', (event) => {
            if (isOpenedByHover) event.preventDefault();
        });
        // It lies over the slide, so a tap on it lets go of it.
        hint.addEventListener('click', close);
    };

    // What belongs together in the bar opens as a menu. A choice in it closes
    // it; the colour field leaves it open while its picker is, and a menu of
    // several choices in a row, the distance of each side, stays open.
    const initSlideEditorMenus = () => {
        document.querySelectorAll('[data-slide-menu]').forEach(menu => {
            keepBelowItsButton(menu, document.querySelector(`[popovertarget="${menu.id}"]`));
            menu.addEventListener('click', (event) => {
                if (event.target.closest('button') && !menu.hasAttribute('data-slide-menu-stays-open')) menu.hidePopover();
            });
        });
    };

    const initSlideEditorTour = () => {
        const editor = document.querySelector('[data-slide-editor]');
        if (!editor) return;

        const tour = editor.querySelector('[data-slide-tour]');
        const spotlight = tour.querySelector('[data-tour-spotlight]');
        const bubble = tour.querySelector('[data-tour-bubble]');
        const counter = tour.querySelector('[data-tour-count]');
        const back = tour.querySelector('[data-tour-back]');
        const next = tour.querySelector('[data-tour-next]');
        const skip = tour.querySelector('[data-tour-skip]');
        const steps = Array.from(tour.querySelectorAll('[data-tour-step]'));
        const SPACE = 12;
        let shownSteps = [];
        let current = 0;

        const targetOf = (step) => editor.querySelector(step.dataset.tourStep);
        const isOffered = (step) => targetOf(step).getClientRects().length > 0
            && (!step.hasAttribute('data-tour-needs-dragging') || window.innerWidth >= NARROWEST_WINDOW_FOR_DRAGGING);

        // The bubble stands below its target, else above it, else over the
        // lower edge of the window when the target fills the window.
        const place = () => {
            const target = targetOf(shownSteps[current]).getBoundingClientRect();
            spotlight.style.left = `${target.left - SPACE / 2}px`;
            spotlight.style.top = `${target.top - SPACE / 2}px`;
            spotlight.style.width = `${target.width + SPACE}px`;
            spotlight.style.height = `${target.height + SPACE}px`;

            const height = bubble.offsetHeight;
            const width = bubble.offsetWidth;
            const below = target.bottom + SPACE;
            const above = target.top - SPACE - height;
            const lowest = window.innerHeight - SPACE - height;
            const top = below <= lowest ? below : above >= SPACE ? above : lowest;
            const left = Math.min(Math.max(target.left + target.width / 2 - width / 2, SPACE), window.innerWidth - SPACE - width);
            bubble.style.top = `${top}px`;
            bubble.style.left = `${left}px`;
        };

        const showStep = (index) => {
            current = index;
            steps.forEach(step => { step.hidden = step !== shownSteps[index]; });
            counter.textContent = `Schritt ${index + 1} von ${shownSteps.length}`;
            const isLast = index === shownSteps.length - 1;
            back.disabled = index === 0;
            skip.hidden = isLast;
            next.textContent = isLast ? 'Fertig' : 'Weiter';
            targetOf(shownSteps[index]).scrollIntoView({block: 'nearest'});
            place();
            next.focus();
        };

        const start = () => {
            shownSteps = steps.filter(isOffered);
            tour.showModal();
            window.addEventListener('resize', place);
            window.addEventListener('scroll', place, true);
            showStep(0);
        };

        tour.addEventListener('close', () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
            rememberTheSlideTour();
        });
        back.addEventListener('click', () => showStep(current - 1));
        next.addEventListener('click', () => {
            if (current === shownSteps.length - 1) {
                tour.close();
                return;
            }
            showStep(current + 1);
        });
        skip.addEventListener('click', () => tour.close());
        editor.querySelector('[data-slide-tour-open]').addEventListener('click', start);

        if (!hasSeenTheSlideTour()) start();
    };

    // Article form: sent after the session has ended, it would arrive at the
    // login page and the article would be lost. The form asks first and
    // stays open with a note until the user has logged in again. Bound before
    // initUploadProgress, whose upload must not start before the answer.
    const initSessionCheck = () => {
        const articleFields = document.querySelector('[data-session-url]');
        // Safari before 16 cannot send a form again from a script; there the form is sent unasked.
        if (!articleFields || !HTMLFormElement.prototype.requestSubmit) return;

        const form = articleFields.closest('form');
        const sessionEndedNote = articleFields.querySelector('[data-session-ended]');
        let isAsking = false;
        let isSessionConfirmed = false;

        // Only the redirect to the login page counts. With any other answer,
        // or none, the form is sent and fails or succeeds as it did unasked.
        const hasSessionEnded = () => fetch(articleFields.dataset.sessionUrl, {headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(response => response.headers.has('X-Redirect-To'), () => false);

        form.addEventListener('submit', async (event) => {
            if (isSessionConfirmed) return;

            event.preventDefault();
            event.stopImmediatePropagation();
            if (isAsking) return;

            isAsking = true;
            sessionEndedNote.hidden = !await hasSessionEnded();
            isAsking = false;
            if (!sessionEndedNote.hidden) return;

            let isSent = false;
            const noteWhetherSent = (submitEvent) => { isSent = !submitEvent.defaultPrevented; };
            form.addEventListener('submit', noteWhetherSent);
            isSessionConfirmed = true;
            form.requestSubmit(event.submitter || undefined);
            isSessionConfirmed = false;
            form.removeEventListener('submit', noteWhetherSent);
            if (isSent) showSaving(event.submitter || form.querySelector('[type="submit"]'));
        });
    };

    // A second tap while the article is saved would send it again, and the
    // answer to that would replace the page the first one leads to.
    const showSaving = (button) => {
        const label = button.textContent;
        button.disabled = true;
        button.textContent = 'Wird gespeichert…';
        // Safari brings the page back from its cache when the user goes back.
        window.addEventListener('pageshow', (event) => {
            if (!event.persisted) return;

            button.disabled = false;
            button.textContent = label;
        }, {once: true});
    };

    // Bulk actions (delete contents, reset PINs, delete Kitas): the entries'
    // checkboxes belong to the bulk form through their "form" attribute; the
    // form's buttons wake up once something is ticked. Entries hidden by a
    // list filter are never part of the selection.
    const initBulkActions = () => {
        document.querySelectorAll('.bulk-bar form').forEach(form => {
            const actions = Array.from(form.querySelectorAll('[data-bulk-submit]'));
            const checkboxes = Array.from(document.querySelectorAll(`.bulk-checkbox[form="${form.id}"]`));
            const selectAll = form.closest('.bulk-bar').querySelector('[data-bulk-select-all]');
            const visibleCheckboxes = () => checkboxes.filter(cb => !cb.closest('[hidden]'));

            const refresh = () => {
                const visible = visibleCheckboxes();
                const anyChecked = visible.some(cb => cb.checked);
                const allChecked = visible.length > 0 && visible.every(cb => cb.checked);
                actions.forEach(action => {
                    action.disabled = !anyChecked;
                });
                selectAll.checked = allChecked;
                selectAll.indeterminate = anyChecked && !allChecked;
            };

            selectAll.addEventListener('change', () => {
                visibleCheckboxes().forEach(cb => {
                    cb.checked = selectAll.checked;
                });
                refresh();
            });
            checkboxes.forEach(cb => cb.addEventListener('change', refresh));
            document.querySelectorAll('[data-list-filter]').forEach(input => input.addEventListener('input', () => {
                checkboxes.filter(cb => cb.closest('[hidden]')).forEach(cb => {
                    cb.checked = false;
                });
                refresh();
            }));
            refresh();
        });
    };

    // Hide the per-user selection list while an "all users" checkbox is active,
    // both for the admin's user-assignment form and the content audience form.
    const initAllToggles = () => {
        const pairs = [
            {checkbox: 'input[type="checkbox"][name$="[publishToAll]"]', list: '[data-publish-targets]'},
            {checkbox: '[data-audience-all]', list: '[data-audience-list]'},
        ];

        pairs.forEach(({checkbox, list}) => {
            document.querySelectorAll(checkbox).forEach(input => {
                const form = input.closest('form') || document;
                const target = form.querySelector(list);
                if (!target) return;

                // Hide the whole field (label, help text, list), not just the list.
                const field = target.closest('.form-row') || target;
                const apply = () => {
                    field.style.display = input.checked ? 'none' : '';
                };

                input.addEventListener('change', apply);
                apply();
            });
        });
    };

    // Choice picker for long Kita/audience lists: search, counts, bulk select.
    const initChoiceFilter = () => {
        document.querySelectorAll('.choice-list').forEach(list => {
            const items = Array.from(list.querySelectorAll('.form-check'));

            if (items.length < 6) return;

            const shell = document.createElement('div');
            shell.className = 'choice-picker';
            list.parentNode.insertBefore(shell, list);

            const toolbar = document.createElement('div');
            toolbar.className = 'choice-picker-toolbar';

            const filter = document.createElement('input');
            filter.type = 'search';
            filter.className = 'choice-filter';
            filter.placeholder = 'Kita suchen…';
            filter.setAttribute('aria-label', 'Kita suchen');
            filter.autocomplete = 'off';

            const meta = document.createElement('p');
            meta.className = 'choice-picker-meta';

            const actions = document.createElement('div');
            actions.className = 'choice-picker-actions';

            const selectVisible = document.createElement('button');
            selectVisible.type = 'button';
            selectVisible.className = 'btn-link';
            selectVisible.textContent = 'Sichtbare auswählen';

            const clearSelection = document.createElement('button');
            clearSelection.type = 'button';
            clearSelection.className = 'btn-link';
            clearSelection.textContent = 'Auswahl leeren';

            actions.append(selectVisible, clearSelection);
            toolbar.append(filter, actions, meta);
            shell.append(toolbar, list);

            const visibleItems = () => items.filter(item => item.style.display !== 'none');

            const refreshMeta = () => {
                const visible = visibleItems();
                const selected = items.filter(item => {
                    const input = item.querySelector('input[type="checkbox"], input[type="radio"]');
                    return input && input.checked;
                }).length;
                const query = filter.value.trim();
                meta.textContent = query
                    ? `${visible.length} von ${items.length} angezeigt · ${selected} ausgewählt`
                    : `${items.length} Kitas · ${selected} ausgewählt`;
            };

            filter.addEventListener('input', () => {
                const query = filter.value.trim().toLowerCase();
                items.forEach(item => {
                    const matches = !query || item.textContent.trim().toLowerCase().includes(query);
                    item.style.display = matches ? '' : 'none';
                });
                refreshMeta();
            });

            const setChecked = (affectedItems, checked) => {
                affectedItems.forEach(item => {
                    const input = item.querySelector('input[type="checkbox"]');
                    if (input && !input.disabled) {
                        input.checked = checked;
                        input.dispatchEvent(new Event('change', {bubbles: true}));
                    }
                });
                refreshMeta();
            };

            selectVisible.addEventListener('click', () => setChecked(visibleItems(), true));
            clearSelection.addEventListener('click', () => setChecked(items, false));

            list.addEventListener('change', refreshMeta);
            refreshMeta();
        });
    };

    // A sheet lies over the page and opens from its button. One that holds a
    // form that came back with errors opens again, so that the errors are seen.
    const initSheets = () => {
        document.querySelectorAll('[data-sheet]').forEach(sheet => {
            document.querySelectorAll(`[data-sheet-open="${sheet.dataset.sheet}"]`).forEach(button => {
                button.addEventListener('click', () => sheet.showModal());
            });
            sheet.addEventListener('click', (event) => {
                if (event.target === sheet || event.target.closest('[data-sheet-close]')) sheet.close();
            });
            if (sheet.querySelector('.form-errors')) sheet.showModal();
        });
    };

    // The button of an audience says where the content will appear.
    const audienceSummaryOf = (form, hasOwnSlider) => {
        const count = form.querySelectorAll('[data-audience-list] input:checked').length;
        const kitas = count === 1 ? 'Kita' : 'Kitas';
        if (form.querySelector('[data-audience-all]').checked) return hasOwnSlider ? 'An alle zugewiesenen Kitas' : 'An alle Kitas';
        if (count === 0) return hasOwnSlider ? 'Nur im eigenen Slider' : 'An keine Kita';

        return hasOwnSlider ? `An ${count} weitere ${kitas}` : `An ${count} ${kitas}`;
    };

    const initAudienceSummaries = () => {
        document.querySelectorAll('[data-audience-summary]').forEach(summary => {
            const form = summary.closest('form');
            const show = () => {
                summary.textContent = audienceSummaryOf(form, summary.dataset.creatorHasSlider === '1');
            };
            form.addEventListener('change', show);
            show();
        });
    };

    // Inline management actions (slide switch) submit a real form and reload
    // the page, which otherwise jumps back to the top. Remember the affected row
    // and bring it back into view after the reload so the list "stays put".
    const initScrollPreservation = () => {
        const targetId = sessionStorage.getItem('km-scroll-target');
        if (targetId) {
            sessionStorage.removeItem('km-scroll-target');
            const restore = () => {
                const el = document.getElementById(targetId);
                if (el) {
                    el.scrollIntoView({block: 'center', behavior: 'instant'});
                }
            };
            // Run after layout, and again after images finish loading (they can
            // shift the layout and move the anchor).
            requestAnimationFrame(restore);
            window.addEventListener('load', restore, {once: true});
        }

        document.querySelectorAll('form[data-preserve-scroll]').forEach(form => {
            form.addEventListener('submit', () => {
                const row = form.closest('[id]');
                if (row && row.id) {
                    sessionStorage.setItem('km-scroll-target', row.id);
                }
            });
        });
    };

    // Initialize multi-image upload preview. Every selected image gets a
    // removable tile; images above the stored limit get a neutral hint that
    // they will be downscaled on the server, originals above the hard cap
    // are flagged as rejected.
    const initImagePreview = () => {
        const inputs = document.querySelectorAll('.image-multi-upload');

        inputs.forEach(input => {
            const acceptsDocuments = input.accept.includes('.pdf');
            const preview = document.createElement('div');
            preview.className = 'image-preview-grid';
            input.parentNode.insertBefore(preview, input.nextSibling);

            // File inputs are read-only per file, so removing a single file
            // means rebuilding the FileList without it.
            const removeFileAt = (index) => {
                const transfer = new DataTransfer();
                Array.from(input.files).forEach((file, i) => {
                    if (i !== index) transfer.items.add(file);
                });
                input.files = transfer.files;
                renderPreview();
            };

            const addBadge = (media, text, extraClass = '') => {
                const badge = document.createElement('span');
                badge.className = `image-preview-badge ${extraClass}`.trim();
                badge.textContent = text;
                media.appendChild(badge);

                return badge;
            };

            // A document's tile shows its name until the picture of its first page is there.
            const showDocumentPicture = async (file, media) => {
                const badge = addBadge(media, 'Vorschau wird erstellt …');
                const picture = await pictureOfDocument(input.dataset.uploadPreviewUrl, file);
                badge.remove();
                if (!picture || !media.isConnected) return;

                const img = document.createElement('img');
                img.className = 'thumbnail thumbnail-page';
                img.src = URL.createObjectURL(picture);
                media.querySelector('.image-preview-document').replaceWith(img);
            };

            const renderPreview = () => {
                // Release any previously created object URLs to avoid leaks.
                preview.querySelectorAll('img').forEach(img => URL.revokeObjectURL(img.src));
                preview.innerHTML = '';

                // Every file gets a tile, also one that is no image: the upload
                // loop reports its result on the tile with the same index.
                Array.from(input.files).forEach((file, index) => {
                    const isImage = file.type.startsWith('image/');
                    const isDocument = acceptsDocuments && DOCUMENT_NAME.test(file.name);
                    const tile = document.createElement('div');
                    tile.className = 'image-preview-tile';

                    // Image + overlay badge share one box so the badge never
                    // sits on top of the status line below the thumbnail.
                    const media = document.createElement('div');
                    media.className = 'image-preview-media';

                    if (isImage) {
                        const img = document.createElement('img');
                        img.className = 'thumbnail';
                        img.loading = 'lazy';
                        img.decoding = 'async';
                        img.src = URL.createObjectURL(file);
                        media.appendChild(img);
                    } else if (isDocument) {
                        const name = document.createElement('span');
                        name.className = 'image-preview-document';
                        name.textContent = file.name;
                        media.appendChild(name);
                    }

                    const removeButton = document.createElement('button');
                    removeButton.type = 'button';
                    removeButton.className = 'image-preview-remove';
                    removeButton.innerHTML = '&times;';
                    removeButton.title = `${file.name} entfernen`;
                    removeButton.setAttribute('aria-label', `${file.name} entfernen`);
                    removeButton.addEventListener('click', () => removeFileAt(index));
                    media.appendChild(removeButton);

                    if (!isImage && !isDocument) {
                        tile.classList.add('is-rejected');
                        tile.title = acceptsDocuments
                            ? `${file.name} ist weder ein Foto noch ein PDF- oder Word-Dokument`
                            : `${file.name} ist kein Foto`;
                        addBadge(media, acceptsDocuments ? 'kein Foto oder Dokument' : 'kein Foto', 'is-error');
                    } else if (file.size > MAX_ORIGINAL_BYTES) {
                        tile.classList.add('is-rejected');
                        tile.title = `${file.name} ist größer als 25 MB und kann nicht hochgeladen werden`;
                        addBadge(media, 'zu groß (max. 25 MB)', 'is-error');
                    } else if (isDocument) {
                        showDocumentPicture(file, media);
                    } else if (file.size > MAX_IMAGE_BYTES) {
                        tile.title = `${file.name} wird beim Hochladen automatisch verkleinert`;
                        addBadge(media, 'wird verkleinert');
                    }

                    tile.appendChild(media);
                    preview.appendChild(tile);
                });
            };

            input.addEventListener('change', renderPreview);
        });
    };

    const syncWysiwygFields = (form) => {
        form.querySelectorAll('.wysiwyg').forEach(textarea => {
            const editor = textarea.closest('.wysiwyg-wrapper')?.querySelector('.wysiwyg-editor');
            if (editor) {
                textarea.value = editor.innerHTML;
            }
        });
    };

    const formHasSelectedFiles = (form) => {
        return Array.from(form.querySelectorAll('input[type="file"]'))
            .some(input => input.files && input.files.length > 0);
    };

    const createUploadProgressUi = (form) => {
        const root = document.createElement('div');
        root.className = 'upload-progress is-hidden';
        root.setAttribute('role', 'status');
        root.setAttribute('aria-live', 'polite');
        root.innerHTML = `
            <p class="upload-progress-label">Wird hochgeladen…</p>
            <div class="upload-progress-track">
                <div class="upload-progress-bar"></div>
            </div>
            <p class="upload-progress-percent">0%</p>
        `;
        form.querySelector('[type="submit"]').insertAdjacentElement('afterend', root);

        return {
            root,
            bar: root.querySelector('.upload-progress-bar'),
            label: root.querySelector('.upload-progress-label'),
            percent: root.querySelector('.upload-progress-percent'),
        };
    };

    const showProgress = (ui, percent) => {
        ui.bar.style.width = `${percent}%`;
        ui.percent.textContent = `${percent}%`;
    };

    const showUploadProgressError = (form, message) => {
        form.querySelector('.upload-progress-error')?.remove();

        const alert = document.createElement('div');
        alert.className = 'alert alert-danger upload-progress-error';
        alert.textContent = message;

        const progress = form.querySelector('.upload-progress');
        if (progress) {
            progress.insertAdjacentElement('afterend', alert);
        } else {
            form.appendChild(alert);
        }
    };

    // Per-tile status during the sequential bulk upload.
    // Success is visual only (green border) — no "Fertig" label that would
    // sit under / over the "wird verkleinert" badge. Errors keep a text line.
    const setTileStatus = (tile, text, state) => {
        tile.classList.remove('is-uploading', 'is-done', 'is-failed');
        if (state) {
            tile.classList.add(state);
        }

        let status = tile.querySelector('.image-preview-status');

        // Done: drop any status text — the green frame is enough.
        if (state === 'is-done' || !text) {
            status?.remove();
            return;
        }

        if (!status) {
            status = document.createElement('span');
            status.className = 'image-preview-status';
            tile.appendChild(status);
        }
        status.textContent = text;
    };

    // Audience selection of the bulk form, read from the (unmapped) form
    // fields so the AJAX endpoint can apply the same visibility rules.
    const collectAudience = (form) => {
        const allInput = form.querySelector('[data-audience-all]');
        const ids = Array.from(form.querySelectorAll('[data-audience-list] input[type="checkbox"]:checked'))
            .map(checkbox => checkbox.value);

        return {all: !!(allInput && allInput.checked), ids};
    };

    // Upload ONE image to the JSON endpoint. Always resolves (never rejects)
    // with {ok, downscaled} or {ok: false, error}.
    const uploadSingleImage = (form, file, audience, onProgress) => new Promise(resolve => {
        const formData = new FormData();
        formData.append('_token', form.dataset.uploadToken);
        formData.append('image', file);
        if (audience.all) {
            formData.append('audienceAll', '1');
        }
        audience.ids.forEach(id => formData.append('audience[]', id));

        const xhr = new XMLHttpRequest();
        xhr.open('POST', form.dataset.uploadEndpoint);
        xhr.responseType = 'json';

        xhr.upload.addEventListener('progress', (e) => {
            if (e.lengthComputable) {
                onProgress(e.loaded / e.total);
            }
        });

        xhr.addEventListener('load', () => {
            const data = xhr.response || {};
            if (xhr.status === 200 && data.ok) {
                resolve({ok: true, downscaled: !!data.downscaled});
            } else if (xhr.status === 413) {
                resolve({ok: false, error: tooLargeMessage(file)});
            } else {
                resolve({ok: false, error: data.error || 'Unerwarteter Fehler beim Hochladen.'});
            }
        });

        xhr.addEventListener('error', () => {
            resolve({ok: false, error: 'Verbindung unterbrochen. Bitte erneut versuchen.'});
        });

        xhr.send(formData);
    });

    const failTile = (tile, file, error) => {
        setTileStatus(tile, error, 'is-failed');
        tile.title = `${file.name}: ${error}`;

        return error;
    };

    // Uploads one file of the batch and shows its state on its tile.
    // Resolves with the error message, or with null when the file was stored.
    const uploadWithTileStatus = async (send, file, tile, onProgress) => {
        if (file.size > MAX_ORIGINAL_BYTES) {
            setTileStatus(tile, 'Zu groß (max. 25 MB)', 'is-failed');
            return tooLargeMessage(file);
        }

        const willDownscale = file.size > MAX_IMAGE_BYTES;
        // Only a document whose picture is still being made is waited for.
        setTileStatus(tile, 'Wird umgewandelt…', 'is-uploading');
        const rejection = await takeRejectionOf(file);
        if (rejection) {
            return failTile(tile, file, rejection);
        }

        const upload = await uploadOf(file);
        setTileStatus(tile, 'Wird hochgeladen… 0%', 'is-uploading');

        const result = await send(upload, (fraction) => {
            const percent = Math.min(100, Math.round(fraction * 100));
            setTileStatus(
                tile,
                percent >= 100
                    ? (willDownscale ? 'Wird verkleinert…' : 'Wird gespeichert…')
                    : `Wird hochgeladen… ${percent}%`,
                'is-uploading'
            );
            onProgress(fraction);
        });

        if (!result.ok) {
            return failTile(tile, file, result.error);
        }

        tile.title = result.downscaled
            ? `${file.name}: hochgeladen und verkleinert`
            : `${file.name}: hochgeladen`;
        setTileStatus(tile, '', 'is-done');
        return null;
    };

    // Keeps only the failed files selected, so a resubmit retries just them.
    // The preview rebuilds its tiles for them; each gets its error back.
    const selectFailedForRetry = (input, grid, failures) => {
        const transfer = new DataTransfer();
        failures.forEach(({file}) => transfer.items.add(file));
        input.disabled = false;
        input.files = transfer.files;
        input.dispatchEvent(new Event('change'));

        const retryTiles = Array.from(grid.querySelectorAll('.image-preview-tile'));
        failures.forEach(({file, error}, index) => failTile(retryTiles[index], file, error));
    };

    // Bulk upload: send the images ONE BY ONE to the JSON endpoint so the
    // server only ever processes a single image per request (OOM protection)
    // and each image can be downscaled with visible per-image feedback.
    const runSequentialUpload = async (form, input, ui) => {
        const files = Array.from(input.files);
        const audience = collectAudience(form);
        const send = (file, onProgress) => uploadSingleImage(form, file, audience, onProgress);
        const grid = form.querySelector('.image-preview-grid');
        const tiles = Array.from(grid.querySelectorAll('.image-preview-tile'));
        const submitButton = form.querySelector('[type="submit"]');

        // Lock the selection while uploading.
        submitButton.disabled = true;
        input.disabled = true;
        tiles.forEach(tile => {
            tile.querySelector('.image-preview-remove')?.remove();
            setTileStatus(tile, 'Wartet…');
        });

        form.querySelector('.upload-progress-error')?.remove();
        ui.root.classList.remove('is-hidden');
        ui.bar.classList.remove('is-indeterminate');
        showProgress(ui, 0);

        const failures = [];
        for (let i = 0; i < files.length; i++) {
            ui.label.textContent = `Datei ${i + 1} von ${files.length}: ${files[i].name}`;

            const error = await uploadWithTileStatus(send, files[i], tiles[i], (fraction) => {
                showProgress(ui, Math.min(100, Math.round(((i + fraction) / files.length) * 100)));
            });
            if (error) {
                failures.push({file: files[i], error});
            }
        }
        showProgress(ui, 100);

        if (failures.length === 0) {
            ui.label.textContent = 'Fertig – Sie werden weitergeleitet…';
            window.location.href = form.dataset.uploadSuccessUrl;
            return;
        }

        selectFailedForRetry(input, grid, failures);
        ui.root.classList.add('is-hidden');
        submitButton.disabled = false;

        const storedCount = files.length - failures.length;
        const outcome = storedCount > 0
            ? `${storedCount} Datei(en) hochgeladen, ${failures.length} fehlgeschlagen.`
            : `${failures.length} Datei(en) konnten nicht hochgeladen werden.`;
        // Not every failure passes on a second attempt (a damaged document
        // does not), so the retry is offered beside the reason and the removal.
        showUploadProgressError(form, `${outcome} Der Grund steht jeweils unter der Datei. Die fehlgeschlagenen Dateien bleiben ausgewählt: Sie können sie entfernen oder mit „${submitButton.textContent.trim()}“ erneut versuchen.`);
    };

    const anySelectedFileLargerThan = (form, bytes) => {
        return Array.from(form.querySelectorAll('input[type="file"]'))
            .some(input => Array.from(input.files || []).some(file => file.size > bytes));
    };

    const anySelectedFileIsDocument = (form) => {
        return Array.from(form.querySelectorAll('input[type="file"]'))
            .some(input => Array.from(input.files || []).some(file => DOCUMENT_NAME.test(file.name)));
    };

    // Single-image forms: send the whole form in one request and show its progress.
    const submitFormWithProgress = async (form, ui) => {
        // Originals above the hard cap cannot be stored at all; the
        // server would reject them, so fail fast before uploading.
        if (anySelectedFileLargerThan(form, MAX_ORIGINAL_BYTES)) {
            showUploadProgressError(
                form,
                anySelectedFileIsDocument(form)
                    ? 'Die ausgewählte Datei ist größer als 25 MB und kann nicht hochgeladen werden. Bitte verkleinern Sie sie.'
                    : 'Das ausgewählte Foto ist größer als 25 MB und kann nicht hochgeladen werden. Bitte verkleinern Sie es.'
            );
            return;
        }

        const willDownscale = anySelectedFileLargerThan(form, MAX_IMAGE_BYTES);
        const submitButton = form.querySelector('[type="submit"]');

        const stop = () => {
            ui.root.classList.add('is-hidden');
            ui.bar.classList.remove('is-indeterminate');
            showProgress(ui, 0);
            ui.label.textContent = 'Wird hochgeladen…';
            form.querySelector('.upload-progress-error')?.remove();
            submitButton.disabled = false;
        };

        syncWysiwygFields(form);
        submitButton.disabled = true;
        ui.root.classList.remove('is-hidden');
        form.querySelector('.upload-progress-error')?.remove();
        // Only a document whose picture is still being made is waited for.
        ui.label.textContent = 'Das Dokument wird in ein Bild umgewandelt…';
        ui.bar.classList.add('is-indeterminate');
        ui.percent.textContent = '';

        const xhr = new XMLHttpRequest();
        xhr.open(form.method || 'POST', form.action);
        // Makes the server name the target of a redirect in a header: this
        // request would follow a real one unseen and lose its #fragment.
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.addEventListener('progress', (e) => {
            if (!e.lengthComputable) {
                ui.bar.classList.add('is-indeterminate');
                ui.percent.textContent = 'Upload läuft…';
                return;
            }

            ui.bar.classList.remove('is-indeterminate');
            const percent = Math.min(100, Math.round((e.loaded / e.total) * 100));
            showProgress(ui, percent);

            if (percent >= 100) {
                ui.label.textContent = willDownscale
                    ? 'Wird verkleinert…'
                    : 'Wird auf dem Server verarbeitet…';
            }
        });

        xhr.addEventListener('load', () => {
            stop();

            if (xhr.status === 413) {
                showUploadProgressError(
                    form,
                    anySelectedFileIsDocument(form)
                        ? 'Der Upload war zu groß. Bitte eine kleinere Datei wählen (max. 25 MB).'
                        : 'Der Upload war zu groß. Bitte ein kleineres Foto wählen (max. 25 MB).'
                );
                return;
            }

            if (xhr.status === 0) {
                showUploadProgressError(
                    form,
                    'Verbindung unterbrochen. Bitte erneut versuchen.'
                );
                return;
            }

            if (xhr.status >= 500) {
                showUploadProgressError(
                    form,
                    'Serverfehler beim Hochladen. Bitte später erneut versuchen.'
                );
                return;
            }

            const redirectTarget = xhr.getResponseHeader('X-Redirect-To');
            if (redirectTarget) {
                window.location.href = redirectTarget;
                return;
            }

            // The form came back with its error messages: show that answer.
            document.open();
            document.write(xhr.responseText);
            document.close();
        });

        xhr.addEventListener('error', () => {
            stop();
            showUploadProgressError(
                form,
                'Upload fehlgeschlagen. Bitte prüfen Sie Ihre Verbindung und versuchen Sie es erneut.'
            );
        });

        xhr.addEventListener('abort', stop);

        const rejected = await takeRejectedFile(form);
        if (rejected) {
            stop();
            showUploadProgressError(form, rejected.rejection);
            // As in the form the server sends back after such an upload: the field is empty.
            forgetPreviewOf(rejected.file);
            rejected.input.value = '';
            rejected.input.dispatchEvent(new Event('change', {bubbles: true}));
            return;
        }

        const body = await uploadBodyOf(form);
        ui.label.textContent = 'Dateien werden hochgeladen…';
        ui.bar.classList.remove('is-indeterminate');
        showProgress(ui, 0);
        xhr.send(body);
    };

    const initUploadProgress = () => {
        document.querySelectorAll('form[data-upload-with-progress]').forEach(form => {
            const ui = createUploadProgressUi(form);

            form.addEventListener('submit', (event) => {
                if (!formHasSelectedFiles(form)) {
                    return;
                }

                event.preventDefault();

                // Bulk image form: hand over to the sequential per-image
                // AJAX loop (one request per image, server-side downscaling).
                const multiInput = form.querySelector('input[type="file"].image-multi-upload');
                if (multiInput && form.dataset.uploadEndpoint) {
                    runSequentialUpload(form, multiInput, ui);
                    return;
                }

                submitFormWithProgress(form, ui);
            });
        });
    };

    initThemeToggle();
    initFlashToasts();
    initSortableList();
    initListFilters();
    initScrollCues();
    initConfirmForms();
    initWysiwyg();
    initBackgroundChoice();
    initColorSuggestions();
    initSlidePreview();
    initSlideEditor();
    initSlideEditorHint();
    initSlideEditorMenus();
    initSlideEditorTour();
    initSessionCheck();
    initBulkActions();
    initImagePreview();
    initUploadProgress();
    initChoiceFilter();
    initAllToggles();
    initScrollPreservation();
    initSheets();
    initAudienceSummaries();
});
