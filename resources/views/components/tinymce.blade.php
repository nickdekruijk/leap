@props(['attribute', 'placeholder', 'name'])

@php
    // Section rich-text is lazy (click to edit) by default; standalone top-level
    // rich-text keeps the immediate editor by default. Both are configurable.
    $lazy = $attribute->sectionName
        ? config('leap.tinymce.lazy_sections', true)
        : config('leap.tinymce.lazy', false);

    // A section open in the modal is the one being edited: no click in between. Other
    // Livewire components use this view too, and have no modal.
    if ($lazy && method_exists($this, 'inSectionModal') && $this->inSectionModal($attribute->dataName ?? '')) {
        $lazy = false;
    }

    // A stable, unique id per field so re-initializing (a second section, or
    // reopening after save) never collides with a stale editor.
    $fieldId = 'leap-rt-'.str_replace('.', '-', $attribute->dataName);

    // Cache-bust a local content_css stylesheet with its filemtime, the same way
    // Leap busts its own compiled admin CSS, so editors pick up style changes.
    $options = $attribute->options;
    if (isset($options['content_css']) && is_string($options['content_css'])) {
        $options['content_css'] = \NickDeKruijk\Leap\Controllers\AssetController::cacheBust($options['content_css']);
    }
@endphp

<x-leap::label>
    {{-- data-leap-richtext: whether TinyMCE starts right away, for a modal that waits
         until it has (see leap-richtext-ready below) before it shows itself. --}}
    <div
        wire:key="{{ $attribute->dataName . ($this->randomSortSeed ?? '') }}"
        wire:ignore
        data-leap-richtext="{{ $lazy ? 'lazy' : 'eager' }}"
        x-on:leap-richtext-sync.window="sync()"
        x-data="{
            value: $wire.entangle('{{ $attribute->dataName }}'),
            lazy: {{ $lazy ? 'true' : 'false' }},
            editing: false,
            editor: null,
            // What Livewire.on() hands back to stop listening, called in destroy(): a
            // field that is gone must not go on reacting to the events of the editor.
            off: [],
            pickerOff: null,
            destroyed: false,
            init() {
                // A rich-text field sits in wire:ignore and is only read into TinyMCE
                // when the editor opens, so a value written on the server — the AI
                // translation — reaches neither the editor nor the click-to-edit
                // preview until the field is rebuilt. Pull it back explicitly.
                this.off.push(Livewire.on('leap-fields-translated', () => {
                    const fresh = this.$wire.get('{{ $attribute->dataName }}');
                    if (fresh != null && fresh !== this.value) {
                        this.value = fresh;
                        if (this.editor) {
                            this.editor.resetContent(fresh);
                        }
                    }
                }));

                if (!this.lazy) {
                    this.activate();
                    return;
                }
                // Lazy fields drop back to the rendered-HTML preview after a save
                this.off.push(Livewire.on('leap-editor-saved', () => {
                    if (this.lazy) this.deactivate();
                }));
            },
            // Load TinyMCE on demand. The admin is a wire:navigate SPA, so relying
            // on Livewire's asset directive is unreliable when a field is first
            // edited after a Livewire update/navigation (window.tinymce can be
            // missing). One shared promise dedupes the script across all fields.
            ensureTinymce() {
                if (window.tinymce) {
                    return Promise.resolve();
                }
                if (!window.leapTinymceLoader) {
                    window.leapTinymceLoader = new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = {{ Js::from(\NickDeKruijk\Leap\Controllers\AssetController::tinymceCdn()) }};
                        script.onload = resolve;
                        script.onerror = reject;
                        document.head.appendChild(script);
                    });
                }
                return window.leapTinymceLoader;
            },
            // DOMPurify, for the preview below. Loaded the same way as TinyMCE and
            // for the same reason, and only by a lazy field: renderPreview() does
            // not ask for it otherwise.
            ensurePurify() {
                if (window.DOMPurify) {
                    return Promise.resolve();
                }
                if (!window.leapPurifyLoader) {
                    window.leapPurifyLoader = new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = {{ Js::from(\NickDeKruijk\Leap\Controllers\AssetController::dompurifyCdn()) }};
                        script.onload = resolve;
                        script.onerror = reject;
                        document.head.appendChild(script);
                    });
                }
                return window.leapPurifyLoader;
            },
            // The click-to-edit preview shows what is stored, and what is stored is
            // whatever was sent to the server, not what TinyMCE would have let
            // through. Put in the page as it is, an img with an onerror in a saved
            // record ran for everyone who opened it. So the HTML goes through
            // DOMPurify first, and until that has loaded, or when it never does,
            // the preview is the text without the markup: never the raw HTML.
            renderPreview(preview) {
                // A field that is not lazy opens in the editor and never shows its
                // preview, so it gets no content and DOMPurify is not fetched for it.
                if (!this.lazy) {
                    preview.textContent = '';
                    return;
                }
                const html = this.value || '';
                const clean = () => DOMPurify.sanitize(html, { USE_PROFILES: { html: true }, FORBID_TAGS: ['style'] });
                if (window.DOMPurify) {
                    preview.innerHTML = clean();
                    return;
                }
                // Parsed in a document of its own, where nothing loads and nothing runs.
                // Minus script and style, whose text is code and not something to read.
                const inert = new DOMParser().parseFromString(html, 'text/html');
                inert.querySelectorAll('script, style').forEach((el) => el.remove());
                // A field that holds a picture or an embed and not a word has no text
                // to show, and an empty preview reads as an empty field. Say what it is.
                preview.textContent = inert.body.textContent.trim()
                    || (inert.body.querySelector('img, picture, iframe, video, audio, table, hr') ? preview.dataset.noTextHint : '');
                this.ensurePurify().then(() => {
                    // Unless the value changed while the script was on its way
                    if ((this.value || '') === html) {
                        preview.innerHTML = clean();
                    }
                }).catch(() => {});
            },
            // Whether two pieces of HTML say the same, however they are written. With
            // rich text filtered on the server, what comes back after a save is the
            // filter's notation of what TinyMCE holds: other entities, <br /> for
            // <br>. Both are read in a document of their own, where nothing loads and
            // nothing runs, and written out the one way a browser writes HTML.
            sameContent(a, b) {
                if ((a || '') === (b || '')) {
                    return true;
                }
                const read = (html) => new DOMParser().parseFromString(html || '', 'text/html').body.innerHTML;
                return read(a) === read(b);
            },
            activate() {
                if (this.editor) {
                    this.editing = true;
                    return;
                }
                this.editing = true;
                this.ensureTinymce().then(() => this.$nextTick(() => {
                    // Wait for layout/paint so the (now visible) textarea has a real
                    // height before TinyMCE's autoresize measures it — otherwise a
                    // field activated while TinyMCE is already loaded inits at height 0.
                    requestAnimationFrame(() => {
                        // Taken off the page while TinyMCE was still loading (a modal
                        // closed straight away): there is nothing left to start it on
                        if (this.destroyed || !this.$refs.textarea?.isConnected) return;
                        // Drop any stale editor bound to this id before re-initializing
                        if (tinymce.get(this.$refs.textarea.id)) {
                            tinymce.remove('#' + this.$refs.textarea.id);
                        }
                        tinymce.init(Object.assign({{ json_encode($options) }}, {
                            target: this.$refs.textarea,
                            // Without it TinyMCE leaves the browse button out of its dialogs.
                            ...({{ \NickDeKruijk\Leap\Leap::canBrowseFiles() ? 'true' : 'false' }} ? {
                                file_picker_callback: (callback, value, meta) => {
                                    this.$wire.$parent.tinymceBrowser();
                                    // One pick at a time, across every field on the page: a
                                    // browser closed without a choice left its listener behind,
                                    // and the next pick, in this field or another, handed the
                                    // file to that stale dialog as well.
                                    if (window.leapPickerOff) window.leapPickerOff();
                                    const off = Livewire.on('tinymceBrowser', (e) => {
                                        off();
                                        if (window.leapPickerOff === off) window.leapPickerOff = null;
                                        callback(e[0]);
                                    });
                                    window.leapPickerOff = this.pickerOff = off;
                                },
                            } : {}),
                            setup: (editor) => {
                                this.editor = editor;
                                // Only once it was really typed in. TinyMCE rewrites the HTML
                                // it is given -- tags closed, whitespace normalised -- so
                                // syncing regardless would hand the form a different value
                                // than it loaded, for a page nobody edited.
                                editor.on('blur', (e) => {
                                    if (editor.isDirty()) {
                                        this.value = editor.getContent();
                                    }
                                });
                                // Rich text lives in its own iframe and only syncs on blur,
                                // so nothing else notices it was typed in. Say so, or the
                                // editor thinks a rewritten page is untouched. Guarded by the
                                // same flag: setting the content fires 'change' too, and
                                // opening a page is not changing it.
                                editor.on('input change', () => {
                                    if (editor.isDirty()) {
                                        window.dispatchEvent(new CustomEvent('leap-editor-touched'));
                                    }
                                });
                                editor.on('init', (e) => {
                                    // Gone while it started: take it out again
                                    if (this.destroyed) {
                                        this.removeEditor();
                                        return;
                                    }
                                    if (this.value != null) {
                                        editor.setContent(this.value);
                                    }
                                    editor.setDirty(false);
                                    // Loaded and sized to its content, on the next frame. A
                                    // modal around it waits for this before it shows itself,
                                    // so it does not grow and jump while you look at it.
                                    requestAnimationFrame(() => this.$el.dispatchEvent(new CustomEvent('leap-richtext-ready', { bubbles: true })));
                                });
                                this.$watch('value', (newValue) => {
                                    const content = editor.getContent();
                                    if (newValue === content) {
                                        return;
                                    }
                                    // The same text written another way is what a save
                                    // returns once the server filters it. Loading that
                                    // would move the cursor and empty the undo history
                                    // after every save, for a text that did not change.
                                    if (this.sameContent(newValue, content)) {
                                        editor.setDirty(false);
                                        return;
                                    }
                                    editor.resetContent(newValue || '');
                                    // Put cursor at the end
                                    editor.selection.select(editor.getBody(), true);
                                    editor.selection.collapse(false);
                                    // The value came from the form, not from typing here
                                    editor.setDirty(false);
                                });
                            },
                        }));
                    });
                }));
            },
            // Taken out of the page (the modal closed, the list was redrawn): close the
            // editor with it, or TinyMCE keeps an instance for an element that is gone.
            // Nothing to hand to the form here: that happened on blur, or on sync()
            // when a section modal closed. Doing it now would undo a Cancel.
            destroy() {
                this.destroyed = true;
                this.off.forEach((stop) => stop());
                // Only if the pick waiting is still this field's own
                if (this.pickerOff && window.leapPickerOff === this.pickerOff) {
                    this.pickerOff();
                    window.leapPickerOff = null;
                }
                this.removeEditor();
            },
            // Alpine.raw(): this.editor is Alpine's reactive proxy of the editor, and
            // TinyMCE looks the editor up in its own list by identity. Handed the proxy
            // it takes the editor off the page and leaves it in that list for good.
            removeEditor() {
                if (this.editor) {
                    tinymce.remove(Alpine.raw(this.editor));
                    this.editor = null;
                }
            },
            // Hand what was typed to the form now rather than on blur: the section modal
            // asks for it before it closes, since a close does not always blur the editor
            // first (Escape from a TinyMCE dialog, say). Cancel does not ask.
            sync() {
                if (this.editor) {
                    const content = this.editor.getContent();
                    if (!this.sameContent(this.value, content)) {
                        this.value = content;
                    }
                }
            },
            deactivate() {
                if (this.editor) {
                    // Only what was really changed: TinyMCE writing the same text its
                    // own way is not a change to hand to the form.
                    const content = this.editor.getContent();
                    if (!this.sameContent(this.value, content)) {
                        this.value = content;
                    }
                    this.removeEditor();
                }
                this.editing = false;
            },
        }">
        <div
            x-show="!editing"
            x-effect="renderPreview($el)"
            @click.prevent="activate()"
            @keydown.enter.prevent="activate()"
            @keydown.space.prevent="activate()"
            class="leap-richtext-preview tinymce"
            data-empty-hint="{{ __('leap::resource.click_to_edit') }}"
            data-no-text-hint="{{ __('leap::resource.preview_no_text') }}"
            role="button"
            tabindex="0"></div>
        <textarea
            x-ref="textarea"
            x-show="editing"
            id="{{ $fieldId }}"
            class="leap-textarea"
            @error($attribute->dataName ?? $name)
                aria-errormessage="{{ $message }}"
                aria-invalid="true"
            @enderror
            placeholder="{{ $placeholder[$attribute->name] ?? $attribute->placeholder }}"
            @if ($attribute->disabled ?? false) disabled @endif
            {{ $attribute->inputAttributes() }}
            {{ $attributes }}></textarea>
    </div>
</x-leap::label>
