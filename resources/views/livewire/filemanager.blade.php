<main class="leap-main leap-filemanager" x-data="{
    uploadFiles: function(el) {
        // A few files at a time: every file costs method calls, and Livewire sends
        // all calls made in the same tick as one request, which it refuses past
        // payload.max_calls (50). Forty files at once was eighty calls.
        const queue = [...el.files];
        const uploadStart = new Date().getTime();
        let index = 0;
        const next = () => {
            if (! queue.length) {
                return;
            }
            const file = queue.shift();
            const id = uploadStart + index++;
            const started = $wire.uploadStart(id, file.name, file.size);
            if (file.size > @js($this->maxUploadSize())) {
                // Not sent, only reported: the next one waits for that answer, so
                // a pile of large files does not end up in one request after all.
                started.finally(next);
                return;
            }
            $wire.upload('uploads.' + id + '.file', file, () => {
                $wire.uploadDone(id);
                next();
            }, () => {
                $wire.uploadFailed(id);
                next();
            }, (event) => {
                $wire.set('uploads.' + id + '.progress', event.detail.progress);
            }, () => {
                next();
            });
        };
        for (let i = 0; i < 3; i++) {
            next();
        }
    }
}">
    <header class="leap-header">
        <h2>{{ $this->currentDirectory() }}</h2>
        @if ($browse)
            <x-leap::button svg-icon="fas-times" wire:click="$parent.fileBrowser" label="leap::resource.cancel" />
        @endif
    </header>
    @can('leap::create')
        @if ($this->aiImageEnabled())
            <x-leap::ai-image scope="filemanager" />
        @endif
    @endcan
    @can('leap::create')
        <form>
            <input type="file" tabindex="-1" multiple id="leap-filemanager-upload" x-on:change="uploadFiles($el);$el.parentNode.reset()">
        </form>
    @endcan
    <div class="leap-index"
        @can('leap::create')
            x-data="{ dropping: false }"
            x-bind:class="{ 'leap-index-dropzone': dropping }"
            x-on:dragover.prevent="dropping = true"
            x-on:dragleave.prevent="dropping = false"
            x-on:drop.prevent="dropping = false; uploadFiles($event.dataTransfer)"
        @endcan>
        @foreach ($this->columns as $depth => $directory)
            <table class="leap-index-table @if ($depth == count($openFolders) && $viewMode === 'grid') leap-index-gridview @endif">
                <tr class="leap-index-header">
                    <th colspan="2">
                        <div class="leap-buttons">
                            @if ($depth < count($openFolders))
                                {{ $this->currentDirectory($depth) }}
                            @else
                                @can('leap::create')
                                    <button x-on:click="$wire.createDirectory({{ $depth }},prompt({{ Js::from(__('leap::filemanager.new_folder')) }}))" class="leap-button">@svg('fas-folder-plus', 'svg-icon')<span> @lang('leap::filemanager.new_folder')</span></button>
                                    <button x-on:click="document.getElementById('leap-filemanager-upload').click()" @if ($this->uploading) disabled @endif class="leap-button">
                                        @svg('fas-upload', 'svg-icon')
                                        <span>@lang('Upload') <small>(max {{ $this->humanFileSize($this->maxUploadSize(), 0) }})</small></span>
                                    </button>
                                    {{-- Alongside new folder and upload: it is a third way to get a
                                         file into the folder that is open, not a screen-level action.
                                         Short label to sit next to those two; the full one is the
                                         tooltip and the dialog's own title. --}}
                                    @if ($this->aiImageEnabled())
                                        <button x-on:click="$dispatch('leap-generate-image', { scope: 'filemanager' })"
                                            title="@lang('leap::resource.generate_image')" class="leap-button">
                                            @svg('fas-wand-magic-sparkles', 'svg-icon')<span> @lang('leap::filemanager.new_ai_image')</span>
                                        </button>
                                    @endif
                                @endcan <button wire:click="toggleViewMode" class="leap-button">
                                    @svg($viewMode === 'grid' ? 'fas-list' : 'fas-th', 'svg-icon')
                                </button>
                            @endif
                            @if ($depth > 0)
                                @can('leap::delete')
                                    @if (count($directory['folders']) == 0 && count($directory['files']) == 0)
                                        <button
                                            wire:click="deleteDirectory({{ $depth }})"
                                            wire:confirm="@lang('leap::filemanager.delete_folder_confirm')"
                                            class="leap-button secondary">
                                            @svg('fas-trash-alt', 'svg-icon')<span> @lang('leap::filemanager.delete_folder')</span>
                                        </button>
                                    @endcan
                                @endif
                            @endif
                        </div>
                    </th>
                </tr>
                @foreach ($this->uploadRows() as $id => $upload)
                    @if ($upload['depth'] == $depth && $upload['currentDirectory'] == $this->currentDirectory($depth))
                        <tr wire:click="uploadClear({{ Js::from($id) }})" class="leap-index-row leap-filemanager-uploading @if ($upload['progress'] >= 100) leap-filemanager-uploading-done @endif @if ($upload['error']) leap-filemanager-uploading-error @endif">
                            <td>
                                @svg('fas-upload', 'svg-icon') {{ $upload['name'] }}
                                <progress value="{{ $upload['progress'] }}" max="100">Test</progress>
                            </td>
                            <td align="right">
                                {{ $this->humanFileSize($upload['size']) }}
                            </td>
                        </tr>
                    @endif
                @endforeach
                @if ($depth > 0)
                    <tr wire:click="closeDirectory({{ $depth - 1 }})" class="leap-index-row leap-filemanager-parent">
                        <td><button class="button-link">@svg('fas-arrow-left', 'svg-icon') <em>{{ $this->currentDirectory($depth - 2) }}</em></button></td>
                        <td></td>
                    </tr>
                @endif
                @if ($depth == count($openFolders) && $viewMode === 'grid')
                    <tr class="leap-index-grid-row">
                        <td colspan="2">
                            <div class="leap-index-grid">
                                @foreach ($directory['folders'] as $name => $size)
                                    <div wire:click="openDirectory('{{ urlencode($name) }}', {{ $depth + 1 }})" class="leap-index-grid-item leap-index-grid-folder @if (@$openFolders[$depth + 1] == $name) leap-index-row-selected @endif">
                                        <div class="leap-index-grid-thumbnail">@svg('fas-folder', 'svg-icon')</div>
                                        <span>{{ $name }}</span>
                                    </div>
                                @endforeach
                                @foreach ($directory['files'] as $name => $size)
                                    <div x-on:click="$wire.selectFile('{{ urlencode($name) }}', {{ $depth }}, window.event.altKey||window.event.metaKey, window.event.shiftKey)" @if ($browse) wire:dblclick="selectBrowsedFiles" @endif class="leap-index-grid-item @if (in_array($name, $selectedFiles)) leap-index-row-selected @endif">
                                        <div class="leap-index-grid-thumbnail">
                                            @if ($this->isImage($name))
                                                <img loading="lazy" src="{{ $this->downloadUrl($name) }}" alt="">
                                            @else
                                                @svg($this->fileIcon($name), 'svg-icon')
                                            @endif
                                        </div>
                                        <span>{{ $name }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </td>
                    </tr>
                @else
                    @foreach ($directory['folders'] as $name => $size)
                        <tr wire:click="openDirectory('{{ urlencode($name) }}',{{ $depth + 1 }})" class="leap-index-row @if (@$openFolders[$depth + 1] == $name) leap-index-row-selected @endif">
                            <td><button class="button-link">@svg('fas-folder' . ($openFolders[$depth] ?? false == $name ? '-open' : ''), 'svg-icon') {{ $name }}</button></td>
                            <td align="right">{{ $size }}</td>
                        </tr>
                    @endforeach
                    @foreach ($directory['files'] as $name => $size)
                        <tr x-on:click="$wire.selectFile('{{ urlencode($name) }}',{{ $depth }},window.event.altKey||window.event.metaKey,window.event.shiftKey)" @if ($browse) wire:dblclick="selectBrowsedFiles" @endif class="leap-index-row @if ($depth == count($openFolders) && in_array($name, $selectedFiles)) leap-index-row-selected @endif">
                            <td>
                                <button class="button-link">
                                    @svg($this->fileIcon($name), 'svg-icon')
                                    {{ $name }}
                                </button>
                            </td>
                            <td align="right">{{ $size }}</td>
                        </tr>
                    @endforeach
                @endif
            </table>
        @endforeach
        @if ($selectedFiles)
            <div class="leap-filemanager-selected" x-data="{
                settingFocus: false,
                croppingMode: false,
                cropStart: null,
                cropCurrent: null,
                cropConfirm: false,
                cropSaveAsNew: false,
                cropNewName: '',
                settingAlt: false,
                altTexts: {},
                generatingAlt: false,
                resetEditState() {
                    this.settingFocus = false;
                    this.settingAlt = false;
                    this.altTexts = {};
                    this.cancelCrop();
                },
                getCropRect() {
                    if (!this.cropStart || !this.cropCurrent) return { x: 0, y: 0, w: 0, h: 0 };
                    return {
                        x: Math.min(this.cropStart.x, this.cropCurrent.x),
                        y: Math.min(this.cropStart.y, this.cropCurrent.y),
                        w: Math.abs(this.cropCurrent.x - this.cropStart.x),
                        h: Math.abs(this.cropCurrent.y - this.cropStart.y),
                    };
                },
                cancelCrop() {
                    this.croppingMode = false;
                    this.cropStart = null;
                    this.cropCurrent = null;
                    this.cropConfirm = false;
                    this.cropSaveAsNew = false;
                    this.cropNewName = '';
                },
            }" x-on:file-selected.window="resetEditState()">
                @php
                    $singleFile = count($selectedFiles) === 1 ? reset($selectedFiles) : null;
                    if ($singleFile !== null && $this->isImage($singleFile)) {
                        $altTextsData = $this->altTexts($singleFile);
                        $altTooltip = implode(' / ', array_filter($altTextsData));
                    }
                @endphp
                <div class="leap-buttons" role="group" x-on:keydown.escape.window="$wire.selectFile">
                    @if ($browse && $selectedFiles)
                        <button
                            wire:click="selectBrowsedFiles"
                            class="leap-button primary">
                            @svg('far-check-circle', 'leap-svg-icon')<span> {{ __('leap::filemanager.select_file' . (count($selectedFiles) > 1 ? 's' : ''), ['count' => count($selectedFiles)]) }}</span>
                        </button>
                    @endif
                    <x-leap::button svg-icon="fas-xmark" x-on:click="$wire.selectFile" label="leap::filemanager.close" />
                    @can('leap::update')
                        @if ($singleFile !== null)
                            <x-leap::button svg-icon="fas-pen-to-square" wire:click="editFile" label="leap::filemanager.rename_file" />
                            @if ($this->isImage($singleFile))
                                <x-leap::button svg-icon="fas-font"
                                    x-on:click="settingAlt = !settingAlt; settingFocus = false; cancelCrop(); if (settingAlt) { altTexts = {{ Js::from((object) $altTextsData) }}; $nextTick(() => { const t = $root.querySelector('.leap-modal textarea'); if (t) { t.focus(); t.select(); } }); }"
                                    label="leap::filemanager.set_alt_text" />
                            @endif
                        @endif
                    @endcan
                    @can('leap::delete')
                        <button
                            wire:click="deleteFiles"
                            wire:confirm="@lang('leap::filemanager.delete_file' . (count($selectedFiles) > 1 ? 's' : '') . '_confirm')"
                            class="leap-button secondary">
                            @svg('fas-trash-alt', 'leap-svg-icon')<span> @lang('leap::filemanager.delete_file' . (count($selectedFiles) > 1 ? 's' : ''))</span>
                        </button>
                    @endcan
                </div>
                <div class="leap-filemanager-preview">
                    <div class="leap-filemanager-preview-items" style="grid-template-columns: repeat({{ ceil(sqrt(count($selectedFiles))) }}, 1fr)">
                        @foreach ($selectedFiles as $file)
                            <div class="leap-filemanager-preview-item">
                                @if ($this->isImage($file))
                                    @php
                                        $fp = $this->focusPoint($file);
                                        $cropBaseName = pathinfo($file, PATHINFO_FILENAME);
                                        $cropExt = pathinfo($file, PATHINFO_EXTENSION);
                                        if (preg_match('/^(.+-crop)(?:-([0-9]+))?$/', $cropBaseName, $cropMatch)) {
                                            $cropDefaultName = $cropMatch[1] . '-' . (isset($cropMatch[2]) ? (int) $cropMatch[2] + 1 : 2) . '.' . $cropExt;
                                        } else {
                                            $cropDefaultName = $cropBaseName . '-crop.' . $cropExt;
                                        }
                                        $altLocales = config('leap.locales') ?? [app()->getLocale() => ''];
                                        $aiAltEnabled = $this->aiAltEnabled() && $this->isBitmap($file);
                                    @endphp
                                    <div class="leap-image-edit-container">
                                        <div class="leap-focus-wrapper"
                                            :class="{ 'leap-focus-selecting': settingFocus, 'leap-crop-mode': croppingMode }"
                                            x-on:keydown.escape.window="cancelCrop()"
                                            @if (count($selectedFiles) === 1) x-on:click="if (settingFocus) {
                                                 const img = $el.querySelector('img');
                                                 const rect = img.getBoundingClientRect();
                                                 const x = +((event.clientX - rect.left) / rect.width * 100).toFixed(2);
                                                 const y = +((event.clientY - rect.top) / rect.height * 100).toFixed(2);
                                                 $wire.saveFocusPoint(x, y);
                                                 settingFocus = false;
                                             }"
                                            x-on:mousedown.prevent="if (croppingMode && !cropConfirm) {
                                                 const img = $el.querySelector('img');
                                                 const rect = img.getBoundingClientRect();
                                                 cropStart = {
                                                     x: +((event.clientX - rect.left) / rect.width * 100).toFixed(2),
                                                     y: +((event.clientY - rect.top) / rect.height * 100).toFixed(2),
                                                 };
                                                 cropCurrent = { ...cropStart };
                                             }"
                                            x-on:mousemove.window="if (croppingMode && cropStart && !cropConfirm) {
                                                 const img = $el.querySelector('img');
                                                 const rect = img.getBoundingClientRect();
                                                 cropCurrent = {
                                                     x: Math.min(100, Math.max(0, +((event.clientX - rect.left) / rect.width * 100).toFixed(2))),
                                                     y: Math.min(100, Math.max(0, +((event.clientY - rect.top) / rect.height * 100).toFixed(2))),
                                                 };
                                             }"
                                            x-on:mouseup.window="if (croppingMode && cropStart && !cropConfirm) {
                                                 const r = getCropRect();
                                                 if (r.w > 1 && r.h > 1) { cropConfirm = true; cropNewName = {{ Js::from($cropDefaultName) }}; $nextTick(() => { const i = $root.querySelector('.leap-crop-input'); if(i){ i.select(); i.focus(); } }); }
                                                 else { cropStart = null; cropCurrent = null; }
                                             }" @endif>
                                            <img src="{{ $this->downloadUrl($file) }}" alt="">
                                            @if ($fp)
                                                <div class="leap-focus-point"
                                                    style="left: {{ $fp['x'] }}%; top: {{ $fp['y'] }}%"> @svg('fas-crosshairs', 'svg-icon') </div>
                                            @endif
                                            <div class="leap-crop-rect"
                                                x-show="croppingMode && cropStart"
                                                :style="`left:${getCropRect().x}%;top:${getCropRect().y}%;width:${getCropRect().w}%;height:${getCropRect().h}%`">
                                            </div>
                                        </div>
                                        @can('leap::update')
                                            @if (count($selectedFiles) === 1)
                                                <div class="leap-focus-actions">
                                                    @if ($this->imageFocusEnabled($file))
                                                        <button
                                                            class="leap-focus-action-btn"
                                                            :class="{ 'active': settingFocus }"
                                                            x-on:click.stop="settingFocus = !settingFocus; cancelCrop(); settingAlt = false;"
                                                            title="@lang('leap::filemanager.set_focus_point')">
                                                            @svg('fas-crosshairs', 'svg-icon')
                                                        </button>
                                                        @if ($fp)
                                                            <button
                                                                class="leap-focus-action-btn leap-focus-clear-btn"
                                                                wire:click.stop="clearFocusPoint"
                                                                title="@lang('leap::filemanager.clear_focus_point')">
                                                                @svg('fas-crosshairs', 'svg-icon')
                                                            </button>
                                                        @endif
                                                    @endif
                                                    @if ($this->imageCropEnabled($file))
                                                        <button
                                                            class="leap-focus-action-btn"
                                                            :class="{ 'active': croppingMode }"
                                                            x-on:click.stop="croppingMode = !croppingMode; settingFocus = false; cropStart = null; cropCurrent = null; cropConfirm = false; settingAlt = false;"
                                                            title="@lang('leap::filemanager.crop')">
                                                            @svg('fas-crop-alt', 'svg-icon')
                                                        </button>
                                                    @endif
                                                </div>
                                            @endif
                                        @endcan
                                    </div>
                                    @can('leap::update')
                                        <x-leap::modal show="settingAlt" close="settingAlt = false" title="{{ __('leap::filemanager.set_alt_text') }}"
                                            x-data="{ resizeAlt() { this.$root.querySelectorAll('.leap-modal-field textarea').forEach(t => { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; }); } }"
                                            x-effect="Object.values(altTexts).join(''); if (settingAlt) $nextTick(() => resizeAlt())">
                                            @foreach ($altLocales as $localeKey => $localeName)
                                                <div class="leap-modal-field">
                                                    @if (count($altLocales) > 1)
                                                        <label>{{ $localeName ?: strtoupper($localeKey) }}</label>
                                                    @endif
                                                    <textarea rows="1" x-model="altTexts['{{ $localeKey }}']"
                                                        placeholder="@lang('leap::filemanager.alt_text_placeholder')"
                                                        x-on:input="resizeAlt()"
                                                        x-on:keydown.enter.prevent="$wire.saveAltTexts(altTexts); settingAlt = false;"></textarea>
                                                </div>
                                            @endforeach
                                            <div class="leap-modal-actions">
                                                <button type="button" class="leap-modal-btn leap-modal-save" x-on:click="$wire.saveAltTexts(altTexts); settingAlt = false;">@lang('leap::filemanager.save')</button>
                                                <button type="button" class="leap-modal-btn" x-on:click="settingAlt = false">@lang('leap::filemanager.crop_cancel')</button>
                                                <span class="leap-modal-spacer"></span>
                                                @if ($aiAltEnabled)
                                                    <button type="button" class="leap-modal-btn leap-alt-generate-btn" :class="{ 'leap-alt-generating': generatingAlt }" :disabled="generatingAlt"
                                                        x-on:click="generatingAlt = true; $wire.generateAltTexts({{ Js::from($file) }}).then(r => { if (r) altTexts = { ...altTexts, ...r }; }).finally(() => generatingAlt = false);">
                                                        @svg('fas-wand-magic-sparkles', 'svg-icon') @lang('leap::filemanager.generate_alt_text')
                                                    </button>
                                                @endif
                                            </div>
                                        </x-leap::modal>
                                        <x-leap::modal show="cropConfirm" close="cancelCrop()" title="{{ __('leap::filemanager.crop_save_as') }}">
                                            <div class="leap-modal-field">
                                                <input type="text" class="leap-crop-input" x-model="cropNewName" placeholder="@lang('leap::filemanager.crop_filename')"
                                                    x-on:keydown.enter="const r = getCropRect(); $wire.cropImage(r.x, r.y, r.x+r.w, r.y+r.h, true, cropNewName); cancelCrop();">
                                            </div>
                                            <div class="leap-modal-actions">
                                                <button type="button" class="leap-modal-btn leap-modal-save" x-on:click="const r = getCropRect(); $wire.cropImage(r.x, r.y, r.x+r.w, r.y+r.h, true, cropNewName); cancelCrop();">@lang('leap::filemanager.save')</button>
                                                <button type="button" class="leap-modal-btn" x-on:click="cancelCrop()">@lang('leap::filemanager.crop_cancel')</button>
                                            </div>
                                        </x-leap::modal>
                                    @endcan
                                @endif
                                @if ($this->isVideo($file))
                                    <video controls src="{{ $this->downloadUrl($file) }}"></video>
                                @endif
                                @if ($this->isAudio($file))
                                    <audio controls src="{{ $this->downloadUrl($file) }}"></audio>
                                @endif
                                <a href="{{ $this->downloadUrl($file) }}" target="_blank" rel="noopener" x-show="!settingFocus && !croppingMode && !settingAlt">
                                    <span>@svg('fas-external-link-alt', 'svg-icon') {{ $file }}</span>
                                </a>
                            </div>
                        @endforeach
                    </div>
                </div>
                @php
                    $ai = $this->selectedFileAi();
                @endphp
                <div class="leap-filemanager-stats" x-data="{ aiInfo: false }">
                    <h3>
                        @if (count($selectedFiles) > 1)
                            {{ count($selectedFiles) }} @lang('leap::filemanager.files')
                        @else
                            {{ reset($selectedFiles) }}
                            {{-- A badge rather than a block: which images a model made is
                                 worth seeing at a glance, the prompt behind it is worth
                                 looking up now and then. --}}
                            @if ($ai)
                                <button type="button" class="leap-ai-badge" :class="{ 'active': aiInfo }"
                                    x-on:click="aiInfo = !aiInfo" title="@lang('leap::filemanager.ai_generated')">A.I.</button>
                            @endif
                        @endif
                    </h3>
                    @if (count($selectedFiles) === 1)
                        @can('leap::update')
                            <x-leap::modal show="$wire.editingFile" close="$wire.editFile(true)" title="{{ __('leap::filemanager.rename_file') }}"
                                x-effect="$wire.editingFile && $nextTick(() => { const i = $root.querySelector('.leap-rename-input'); if (i) { i.focus(); i.setSelectionRange(0, i.value.lastIndexOf('.')); } })">
                                <div class="leap-modal-field">
                                    <input type="text" class="leap-rename-input" wire:model="newFileName" wire:keydown.enter="renameSelectedFile">
                                </div>
                                <div class="leap-modal-actions">
                                    <button type="button" class="leap-modal-btn leap-modal-save" wire:click="renameSelectedFile">@lang('leap::filemanager.save')</button>
                                    <button type="button" class="leap-modal-btn" x-on:click="$wire.editFile(true)">@lang('leap::filemanager.close')</button>
                                </div>
                            </x-leap::modal>
                        @endcan
                    @endif
                    <table>
                        @foreach ($this->selectedFilesStats() as $key => $value)
                            @if ($value)
                                <tr>
                                    <td>@lang('leap::filemanager.' . $key)</td>
                                    <td align="right">{{ $value }}</td>
                                </tr>
                            @endif
                        @endforeach
                    </table>
                    {{-- Where the image came from, for an image nobody photographed. Folded
                         away behind the badge: the prompt reads as a caption and would
                         otherwise outweigh the figures it sits under. --}}
                    @if ($ai)
                        <div class="leap-filemanager-ai" x-show="aiInfo" x-cloak>
                            @if (! empty($ai['prompt']))
                                <p class="leap-filemanager-ai-prompt">{{ $ai['prompt'] }}</p>
                            @endif
                            <table>
                                @if (! empty($ai['model']))
                                    <tr>
                                        <td>@lang('leap::filemanager.ai_model')</td>
                                        <td align="right">{{ $ai['model'] }}{{ empty($ai['quality']) ? '' : ' ('.$ai['quality'].')' }}</td>
                                    </tr>
                                @endif
                                @if (isset($ai['cost']) && config('leap.ai.show_costs'))
                                    <tr>
                                        <td>@lang('leap::filemanager.ai_cost')</td>
                                        <td align="right">${{ number_format($ai['cost'], 3) }}</td>
                                    </tr>
                                @endif
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
    @script
        <script>
            Livewire.hook('morphed', () => {
                let e = document.querySelector('.leap-filemanager .leap-index');
                if (e) {
                    e.scrollTo({
                        left: e.scrollWidth,
                        behavior: 'smooth'
                    });
                }
            });
        </script>
    @endscript
</main>
