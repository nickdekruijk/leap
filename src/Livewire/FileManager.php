<?php

namespace NickDeKruijk\Leap\Livewire;

use Carbon\Carbon;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use enshrined\svgSanitize\Sanitizer;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use NickDeKruijk\Leap\Classes\AiTask;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Classes\ImageGenerator;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Module;
use NickDeKruijk\Leap\Traits\InteractsWithAiImages;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @property-read array<int, array<string, mixed>> $columns The #[Computed] columns(), with folders and files
 */
class FileManager extends Module
{
    use InteractsWithAiImages;
    use WithFileUploads;
    use WithRateLimiting;

    public array $uploads = [];

    public $chunkSize = 1024 * 1024;

    public $component = 'leap.file-manager';

    public $icon = 'fas-folder-tree'; // fas-file-alt far-copy fas-folder-tree

    public $priority = 50;

    protected $default_permissions = [
        'create' => false,
        'read' => true,
        'update' => false,
        'delete' => false,
    ];

    public $slug = 'filemanager';

    /**
     * The open folders and the selected files. Only the server changes them, through
     * openDirectory() and selectFile(), which check what the browser asks for against
     * the listing. Locked, because every path the filemanager reads or writes is built
     * from them.
     */
    #[Locked]
    public array $openFolders = [];

    #[Locked]
    public array $selectedFiles = [];

    public bool $editingFile = false;

    public ?string $newFileName = null;

    public string $viewMode = 'list';

    #[Locked]
    public array|false $browse = false;

    public function __construct()
    {
        $this->title = __('leap::filemanager.title');
    }

    public function toggleViewMode(): void
    {
        $this->viewMode = $this->viewMode === 'grid' ? 'list' : 'grid';
    }

    #[Computed]
    public function uploading()
    {
        foreach ($this->uploadRows() as $upload) {
            if ($upload['progress'] < 100 && ! $upload['error']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The uploads uploadStart() began, complete, for the view and uploading() to read.
     *
     * $uploads is public and the browser writes to it: each progress event sets
     * uploads.{id}.progress on its own. One that arrives after uploadClear() took a failed
     * upload away brings the row back with nothing but its progress, and an upload can
     * just as well arrive without any of it. Rows without a name are left out, the rest
     * get a value for every key.
     *
     * @return array<int|string, array{name: string, size: int, progress: int|float, depth: int, currentDirectory: string, error: bool}>
     */
    public function uploadRows(): array
    {
        $rows = [];

        foreach ($this->uploads as $id => $upload) {
            if (! is_array($upload) || ! is_string($upload['name'] ?? null)) {
                continue;
            }

            $rows[$id] = [
                'name' => $upload['name'],
                'size' => is_numeric($upload['size'] ?? null) ? (int) $upload['size'] : 0,
                'progress' => is_numeric($upload['progress'] ?? null) ? $upload['progress'] + 0 : 0,
                'depth' => is_int($upload['depth'] ?? null) ? $upload['depth'] : -1,
                'currentDirectory' => is_string($upload['currentDirectory'] ?? null) ? $upload['currentDirectory'] : '',
                'error' => (bool) ($upload['error'] ?? false),
            ];
        }

        return $rows;
    }

    public function uploadStart($id, $name, $size)
    {
        Leap::validatePermission('create');

        // Called from the browser: an array as id or name would throw further on.
        if (! $this->isUploadKey($id) || ! is_string($name)) {
            return;
        }

        $this->uploads[$id] = [
            'name' => $name,
            'size' => $size,
            'progress' => 0,
            'depth' => count($this->openFolders),
            'currentDirectory' => $this->currentDirectory(),
            'path' => $this->storagePrefix().implode('/', $this->openFolders),
            'error' => false,
        ];
        if (! $this->hasExtension($name, config('leap.filemanager.allowed_extensions'))) {
            $this->uploads[$id]['error'] = true;
            $this->dispatch('toast-error', __('leap::filemanager.upload_not_allowed', ['attribute' => $name]))->to(Toasts::class);
        }
        if ($size > $this->maxUploadSize()) {
            $this->uploads[$id]['error'] = true;
            $this->dispatch('toast-error', __('leap::filemanager.upload_too_large', ['attribute' => $name]))->to(Toasts::class);
        }
    }

    public function uploadDone($id)
    {
        Leap::validatePermission('create');

        if (! $this->isUploadKey($id)) {
            return;
        }

        $uploaded = $this->uploads[$id]['file'] ?? null;
        if (! $uploaded) {
            $this->failUpload($id);

            return;
        }

        // Livewire hands the upload back as a TemporaryUploadedFile, but when the
        // client resends uploads[$id] as a whole (its JS diff does that as soon as
        // the key order differs, which progress updates racing the upload can
        // cause) the synth meta is lost and the file arrives as the bare string
        // "livewire-file:<name>". That string is client input, so only accept a
        // plain filename that actually exists in the temporary upload directory.
        if (is_string($uploaded)) {
            $uploaded = $this->temporaryUploadFromReference($uploaded);
            if (! $uploaded) {
                $this->failUpload($id);

                return;
            }
        }

        // Anything else in its place came from the browser as well.
        if (! $uploaded instanceof UploadedFile) {
            $this->failUpload($id);

            return;
        }

        // $this->uploads is a public (client-controllable) Livewire property, so the
        // name/path/size/error set in uploadStart cannot be trusted here — the upload
        // gate must be re-enforced server-side. Take the name as a bare basename (no
        // path segments), rebuild the target directory from the open folders, and
        // re-check the extension and size against the actual uploaded file.
        $name = $this->uploadName($id);
        if (! $this->validatePath()) {
            return;
        }
        $path = $this->storagePrefix().implode('/', $this->openFolders);

        if ($name === '' || ! $this->hasExtension($name, config('leap.filemanager.allowed_extensions'))) {
            $this->dispatch('toast-error', __('leap::filemanager.upload_not_allowed', ['attribute' => $name]))->to(Toasts::class);

            return;
        }
        if ($uploaded->getSize() > $this->maxUploadSize()) {
            $this->dispatch('toast-error', __('leap::filemanager.upload_too_large', ['attribute' => $name]))->to(Toasts::class);

            return;
        }

        // After the checks above, so a rejected upload is still named back to the
        // uploader the way they know it, and before the exists check below, so the
        // -1 suffix counts copies of the name the file is actually stored under.
        $name = $this->slugFileName($name);

        // Check if uploaded file already exists
        $replacing = false;
        if ($this->getStorage()->exists($path.'/'.$name)) {
            // Compare sha256 hash of both files
            $hash_existing = hash('sha256', $this->getStorage()->get($path.'/'.$name));
            $hash_uploaded = hash_file('sha256', $uploaded->path());
            if ($hash_existing === $hash_uploaded) {
                $this->dispatch('toast-error', __('leap::filemanager.already_exist', ['attribute' => $name]))->to(Toasts::class);

                return;
            }

            // Writing over it is a different act than adding a file, so it takes
            // the permission that matches: someone who may only add gets the
            // numbered copy instead of quietly changing a picture that pages are
            // already showing.
            if ($this->replacesUploadsIn(implode('/', $this->openFolders)) && Gate::allows('leap::update')) {
                $replacing = true;
                $this->dispatch('toast-alert', __('leap::filemanager.upload_replaced', ['attribute' => $name]))->to(Toasts::class);
            } else {
                $n = 1;
                $fileParts = pathinfo($name);
                while ($this->getStorage()->exists($path.'/'.$fileParts['filename'].'-'.$n.'.'.$fileParts['extension'])) {
                    $n++;
                }
                $this->dispatch('toast-alert', __('leap::filemanager.already_exist', ['attribute' => $name]))->to(Toasts::class);
                $name = $fileParts['filename'].'-'.$n.'.'.$fileParts['extension'];
            }
        }

        // SVG is XML that can carry scripts, and the filemanager disk is typically
        // public and same-origin — an unsanitized SVG would run in the session of
        // anyone opening its URL. Strip active content before storing.
        if ($this->hasExtension($name, 'svg') && config('leap.filemanager.sanitize_svg', true)) {
            $stored = $this->getStorage()->put($path.'/'.$name, self::sanitizeSvg((string) file_get_contents($uploaded->path())));
        } else {
            $stored = (bool) $uploaded->storeAs($path, $name, config('leap.filemanager.disk'));
        }

        if ($stored) {
            $media = Media::forFile($path.'/'.$name);

            // The row already existed and still holds what the old file was, down
            // to the hash every resized copy is addressed by. Everything pointing
            // at this media keeps pointing at it, and now shows the new picture.
            if ($replacing && $media) {
                $media->syncFromDisk('Replaced by upload');
            }

            $this->dispatch('toast', __('leap::filemanager.upload_done', ['attribute' => $name]))->to(Toasts::class);
            $this->log($replacing ? 'update' : 'upload', $path.'/'.$name);
            unset($this->columns);
        } else {
            $this->dispatch('toast-error', __('leap::filemanager.upload_failed', ['attribute' => $name]))->to(Toasts::class);
        }
    }

    /**
     * Turn a "livewire-file:<name>" reference back into the temporary upload it
     * points at, or null when it is not a plain existing temporary file.
     */
    protected function temporaryUploadFromReference(string $reference): ?TemporaryUploadedFile
    {
        if (! str_starts_with($reference, 'livewire-file:')) {
            return null;
        }

        $filename = substr($reference, strlen('livewire-file:'));

        // Livewire 4.4 and later sign the reference as "<token>:<name>", older
        // versions send the bare name. A signed reference that fails the check is
        // a forgery, not an old-style name, so it is refused outright.
        if (method_exists(TemporaryUploadedFile::class, 'extractPathFromSignedPath') && str_contains($filename, ':')) {
            $filename = TemporaryUploadedFile::extractPathFromSignedPath($filename);
        }

        if ($filename === false || $filename === '' || basename($filename) !== $filename) {
            return null;
        }

        if (! FileUploadConfiguration::storage()->exists(FileUploadConfiguration::path($filename, false))) {
            return null;
        }

        return TemporaryUploadedFile::createFromLivewire($filename);
    }

    public function uploadFailed($id)
    {
        if (! $this->isUploadKey($id)) {
            return;
        }

        $this->failUpload($id);
    }

    /**
     * Mark an upload that uploadDone() can not use as failed. Left as it was, the row
     * stays at its last progress without an error, uploading() keeps saying true, and
     * the panel waits for a file that will not come.
     */
    private function failUpload(int|string $id): void
    {
        if (! is_array($this->uploads[$id] ?? null)) {
            return;
        }

        $this->uploads[$id]['error'] = true;
        $this->dispatch('toast-error', __('leap::filemanager.upload_failed', ['attribute' => $this->uploadName($id)]))->to(Toasts::class);
    }

    public function uploadClear($id)
    {
        if ($this->isUploadKey($id) && ($this->uploads[$id]['error'] ?? false)) {
            unset($this->uploads[$id]);
        }
    }

    /**
     * The upload methods are called from the browser with an id it picked, so it
     * is outside input: only an int or a string can be a key of $uploads.
     */
    private function isUploadKey($id): bool
    {
        return is_int($id) || is_string($id);
    }

    /**
     * The name uploadStart() stored, as a bare file name. $uploads is public, so
     * the browser can resend it with anything in place of the name.
     */
    private function uploadName($id): string
    {
        $name = $this->uploads[$id]['name'] ?? '';

        return is_string($name) ? basename($name) : '';
    }

    /**
     * Convert a size string to bytes
     *
     * @param  string  $value  a size string e.g. '1K', '2M', '3G'
     * @return int e.g. 1024, 2097152, 3221225472
     */
    public function bytes(string $value): int
    {
        $value = trim($value);
        $num = (int) $value;
        $last = strtoupper(substr($value, -1));

        $factor = [
            'K' => 1,
            'M' => 2,
            'G' => 3,
        ];

        return $num * 1024 ** ($factor[$last] ?? 0);
    }

    /**
     * Return the maximum upload filesize in bytes, the smallest of every limit that applies
     *
     * A numeric string, as the native return type has said since 1.0; humanFileSize()
     * makes it readable.
     */
    public function maxUploadSize(): string
    {
        foreach (FileUploadConfiguration::rules() as $rule) {
            $rule = explode(':', $rule);
            if ($rule[0] == 'max') {
                $livewireMax = (int) $rule[1] * 1024;
            }
        }

        return (string) min($livewireMax ?? $this->bytes('12M'), $this->bytes(config('leap.filemanager.upload_max_filesize')), $this->bytes(ini_get('upload_max_filesize')), $this->bytes(ini_get('post_max_size')));
    }

    /**
     * Convert a number into human readable format
     */
    public function humanFileSize(int $bytes, int $decimals = 1): string
    {
        $size = ['B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
        $factor = (int) floor((strlen((string) $bytes) - 1) / 3);
        if ($factor == 0) {
            $decimals = 0;
        }

        return sprintf("%.{$decimals}f %s", $bytes / (1024 ** $factor), $size[$factor]);
    }

    /**
     * Get the disk storage from Laravel filesystems configuration
     */
    private function getStorage(): Filesystem
    {
        return Storage::disk(config('leap.filemanager.disk'));
    }

    /**
     * Get the storage prefix
     */
    public function storagePrefix(): string
    {
        return '';
    }

    /**
     * Whether an upload into this folder writes over a file of the same name, going by
     * leap.filemanager.upload_replace: true or false for every folder alike, or a list
     * of folders (relative to the disk, e.g. ['static']) in which it does, subfolders
     * included, while everywhere else a numbered copy is made. That suits a folder of
     * fixed files a site points at by name, like its logos, without letting every
     * other upload change what pages already show.
     *
     * The update permission is checked by the caller, and needed either way.
     */
    protected function replacesUploadsIn(string $folder): bool
    {
        $setting = config('leap.filemanager.upload_replace');

        if (! is_array($setting)) {
            return (bool) $setting;
        }

        $folder = trim($folder, '/');

        foreach ($setting as $allowed) {
            $allowed = trim((string) $allowed, '/');

            if ($folder === $allowed || ($allowed !== '' && str_starts_with($folder.'/', $allowed.'/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return all filemanager columns with folders and files
     */
    #[Computed(persist: true)]
    public function columns(): array
    {
        $columns = [$this->getFiles()];
        $path = '';
        foreach ($this->openFolders as $folder) {
            $path .= $folder;
            $columns[] = $this->getFiles($path);
            $path .= '/';
        }

        return $columns;
    }

    /**
     * Get all the folders and files for the directory
     *
     * @param  string|null  $directory  The directory to look in, null for filesystem root
     * @return array An array of folders and files
     */
    private function getFiles(?string $directory = null): array
    {
        $folders = [];
        $entries = $this->getStorage()->directories($this->storagePrefix().$directory);
        Leap::basenamesort($entries);
        foreach ($entries as $folder) {
            $size = 0;
            $files = $this->getStorage()->allFiles($folder);
            foreach ($files as $file) {
                $size += $this->getStorage()->size($file);
            }
            if (! str_starts_with(basename($folder), '.')) {
                $folders[basename($folder)] = $this->humanFileSize($size);
            }
        }
        $files = [];
        $entries = $this->getStorage()->files($this->storagePrefix().$directory);
        Leap::basenamesort($entries);
        foreach ($entries as $file) {
            if (! str_starts_with(basename($file), '.')) {
                $files[basename($file)] = $this->humanFileSize($this->getStorage()->size($file));
            }
        }

        return ['files' => $files, 'folders' => $folders];
    }

    public function fileIcon($name)
    {
        if ($this->isPdf($name)) {
            return 'far-file-pdf';
        }
        if ($this->isImage($name)) {
            return 'far-file-image';
        }

        return 'far-file';
    }

    public function openDirectory(string $encodedName, int $depth)
    {
        $name = urldecode($encodedName);

        // Only a folder the listing shows, in a column that is open. Called from the
        // browser, and the name ends up in every path built from $openFolders.
        if ($depth < 1 || $depth > count($this->openFolders) + 1 || ! array_key_exists($name, $this->columns[$depth - 1]['folders'] ?? [])) {
            return;
        }

        $this->selectedFiles = [];

        if (isset($this->openFolders[$depth]) && $this->openFolders[$depth] == $name) {
            $this->closeDirectory($depth - 1);
        } else {
            $this->openFolders[$depth] = $name;
            $this->closeDirectory($depth);
        }
    }

    public function closeDirectory($depth)
    {
        foreach ($this->openFolders as $d => $folder) {
            if ($d > $depth) {
                unset($this->openFolders[$d]);
                $this->selectedFiles = [];
            }
        }

        // Bust the columns cache
        unset($this->columns);
    }

    public function currentDirectory(?int $depth = null): string
    {
        if ($depth === null) {
            $depth = count($this->openFolders);
        }

        return ($this->openFolders[$depth] ?? null) ?: $this->getTitle();
    }

    public function createDirectory($depth, ?string $folder)
    {
        Leap::validatePermission('create');
        if ($folder) {
            $this->closeDirectory($depth);
            $full = $this->full($folder);
            // Check if folder contains invalid characters
            if (str_starts_with($folder, '.') || preg_match('/[\/\\\]/', $folder)) {
                $this->dispatch('toast-error', __('leap::filemanager.invalid_characters', ['attribute' => $folder]))->to(Toasts::class);

                return false;
            }
            // Check if the directory already exists, toast error if it doesn't
            if ($this->getStorage()->exists($full)) {
                $this->dispatch('toast-error', __('leap::filemanager.already_exist', ['attribute' => $full]))->to(Toasts::class);

                return false;
            }
            if ($this->getStorage()->makeDirectory($full)) {
                $this->dispatch('toast', __('leap::filemanager.created_folder', ['attribute' => $folder]))->to(Toasts::class);
                $this->log('create', 'Folder '.$full);
            } else {
                $this->dispatch('toast-error', __('leap::filemanager.create_folder_failed', ['attribute' => $folder]))->to(Toasts::class);
            }
        }
    }

    /**
     * Delete all selected files
     *
     * @return void
     */
    public function deleteFiles()
    {
        Leap::validatePermission('delete');
        foreach ($this->selectedFiles as $id => $file) {
            if (! $this->validatePath($file)) {
                continue;
            }
            $full = $this->full($file);
            $media = Media::findFile($full);
            if ($media) {
                if ($media->mediables->count()) {
                    $this->dispatch('toast-error', __('leap::filemanager.media_in_use', ['attribute' => $file]))->to(Toasts::class);

                    continue;
                } else {
                    $media->delete();
                }
            }
            $delete = $this->getStorage()->delete($full);
            if ($delete) {
                $this->dispatch('toast', __('leap::filemanager.deleted_file', ['attribute' => $file]))->to(Toasts::class);
                $this->log('delete', 'File '.$full);
                unset($this->selectedFiles[$id]);
            } else {
                $this->dispatch('toast-error', __('leap::filemanager.deleted_file_error', ['attribute' => $file]))->to(Toasts::class);
            }
        }
        unset($this->columns);
    }

    /**
     * Delete the directory at the given depth
     *
     * @return bool true if the directory was deleted, false if not
     */
    public function deleteDirectory(int $depth): bool
    {
        Leap::validatePermission('delete');

        $this->closeDirectory($depth);
        if (! $this->validatePath()) {
            return false;
        }
        $full = $this->storagePrefix().implode('/', $this->openFolders);

        // Check if the directory exists and is in the columns array, toast error if it doesn't
        if (! $this->getStorage()->exists($full)) {
            $this->dispatch('toast-error', __('leap::filemanager.does_not_exist', ['attribute' => $full]))->to(Toasts::class);

            return false;
        }

        // Check if the directory is empty, toast error if it doesn't
        if ($this->getStorage()->allFiles($full) || $this->getStorage()->allDirectories($full)) {
            $this->dispatch('toast-error', __('leap::filemanager.is_not_empty', ['attribute' => $full]))->to(Toasts::class);

            return false;
        }

        // Delete the directory and toast on success or error
        $delete = $this->getStorage()->deleteDirectory($full);
        if ($delete) {
            $this->dispatch('toast', __('leap::filemanager.deleted_folder', ['attribute' => $this->currentDirectory()]))->to(Toasts::class);
            $this->log('delete', 'Folder '.$full);
            $this->closeDirectory($depth - 1);
        } else {
            $this->dispatch('toast-error', __('leap::filemanager.deleted_folder_error', ['attribute' => $this->currentDirectory()]))->to(Toasts::class);
        }

        return $delete;
    }

    public function selectBrowsedFiles()
    {
        $full = [];
        foreach ($this->selectedFiles as $id => $file) {
            $full[] = $this->full($file);
        }
        if ($this->browse['attribute'] === '_tinymce') {
            // Get full url of first file
            $file = $this->getStorage()->url($full[0]);
            // Strip current domain from url
            $file = str_replace(url('/'), '', $file);
            $this->dispatch('tinymceBrowser', $file);
        } elseif (isset($this->browse['media'])) {
            $this->dispatch('selectMediaFiles', $this->browse['attribute'], $full);
        } else {
            $this->dispatch('selectBrowsedFiles', $this->browse['attribute'], $full);
        }
    }

    public function selectFile($encodedFileName = null, $depth = null, $multiple = false, $shiftKey = false)
    {
        // Reset edit mode
        $this->editFile(true);

        // Don't select multiple files if only one is allowed while browsing
        if ($this->browse && ! $this->browse['multiple'] && ($multiple || $shiftKey)) {
            return;
        }

        // Url decode the name as it's encoded by the blade template
        $fileName = is_string($encodedFileName) ? urldecode($encodedFileName) : '';

        // Only a file the listing shows: the name comes from the browser, and every path
        // the filemanager reads or writes for the selection is built from it.
        if ($fileName !== '' && (! is_int($depth) || $depth < 0 || $depth > count($this->openFolders) || ! array_key_exists($fileName, $this->columns[$depth]['files'] ?? []))) {
            return;
        }

        // Close folders if new selected file is in different folder
        if ($fileName && ($depth !== count($this->openFolders) || ! $this->selectedFiles)) {
            $this->closeDirectory($depth);
            $this->selectedFiles = [];
        }

        if ($shiftKey && $this->selectedFiles) {
            // If shift key is pressed, select files between the first currently selected file and the clicked file
            $selecting = false;
            // Start with the first currently selected file
            $this->selectedFiles = [reset($this->selectedFiles)];
            // Add the clicked file if it's different from first
            if (! in_array($fileName, $this->selectedFiles)) {
                $this->selectedFiles[] = $fileName;
            }
            // Loop through all the files and select the files between the first currently selected file and the clicked file
            foreach ($this->columns[$depth]['files'] as $name => $size) {
                if ($selecting && ! in_array($name, $this->selectedFiles)) {
                    $this->selectedFiles[] = $name;
                }
                if ($fileName == $name) {
                    $selecting = ! $selecting;
                }
                if ($name == reset($this->selectedFiles)) {
                    $selecting = ! $selecting;
                }
            }
        } elseif ($multiple) {
            // When alt and/or fn/cmd is pressed, unselect or select the clicked file
            if (in_array($fileName, $this->selectedFiles)) {
                $this->selectedFiles = array_diff($this->selectedFiles, [$fileName]);
            } else {
                $this->selectedFiles[] = $fileName;
            }
        } else {
            // Default behavior, select only the clicked file if any
            $this->selectedFiles = $fileName ? [$fileName] : [];
        }
        Leap::sort($this->selectedFiles);
        $this->dispatch('file-selected');
    }

    /**
     * Add the full path in front of a file or folder name
     *
     * @param  string  $name  the file or foldername
     * @param  bool  $urlencode  specify if the full path should be urlencoded
     */
    public function full(string $name, bool $urlencode = false): string
    {
        // Add open folders to the full path if any
        if ($this->openFolders) {
            $full = implode('/', $this->openFolders).'/'.$name;
        } else {
            $full = $name;
        }

        // rawurlencode the full path but not forward slashes
        if ($urlencode) {
            $full = rawurlencode($full);
            $full = str_replace('%2F', '/', $full);
        }

        return $this->storagePrefix().$full;
    }

    /**
     * A file name that cannot break a URL: the name slugged, the extension kept.
     *
     * "Zomer 2024, strand.JPG" becomes "zomer-2024-strand.JPG". Nothing here is
     * about tidiness: a space or a comma in a filename is what quietly turns a
     * srcset into candidates that do not exist. Encoding on the way out repairs
     * what is already on the disk, this keeps the next one from arriving.
     *
     * Anything with a path in front of it is left to the caller: only the part
     * after the last slash is touched, so a folder someone typed keeps its own
     * name. And a name that slugs away to nothing, one written entirely in a
     * script Str::slug drops, is kept as it is, because a file with an awkward
     * name beats a file called "-.jpg".
     *
     * @param  string  $name  a file name, optionally with folders in front of it
     */
    protected function slugFileName(string $name): string
    {
        if (! config('leap.filemanager.slug_uploads', true)) {
            return $name;
        }

        $directory = str_contains($name, '/') ? substr($name, 0, strrpos($name, '/') + 1) : '';
        $file = substr($name, strlen($directory));

        $extension = pathinfo($file, PATHINFO_EXTENSION);
        $slug = Str::slug(pathinfo($file, PATHINFO_FILENAME));

        if ($slug === '') {
            return $name;
        }

        return $directory.$slug.($extension ? '.'.$extension : '');
    }

    /**
     * Validate the client-supplied path segments a destructive operation is about
     * to act on. $selectedFiles and $openFolders are public Livewire properties,
     * so they cannot be trusted: reject anything that starts with a slash or dot
     * or contains a dot-segment, the same rules renameSelectedFile applies (minus
     * its deliberate single "../" allowance for moving a file up one level).
     *
     * @param  string|null  $name  file or folder name relative to the open folders
     */
    protected function validatePath(?string $name = null): bool
    {
        if (! $this->isSafePath($name, $segment)) {
            $this->dispatch('toast-error', __('leap::filemanager.rename_invalid_path', ['attribute' => $segment]))->to(Toasts::class);

            return false;
        }

        return true;
    }

    /**
     * validatePath() without the toast, for the places that refuse quietly.
     *
     * @param  string|null  $name  file or folder name relative to the open folders
     * @param  string|null  $failed  set to the segment that failed, if one did
     */
    protected function isSafePath(?string $name = null, ?string &$failed = null): bool
    {
        $segments = $name === null ? $this->openFolders : [...$this->openFolders, $name];

        foreach ($segments as $segment) {
            if (! is_string($segment) || $segment === '' || str_starts_with($segment, '/') || str_starts_with($segment, '.') || str_contains($segment, '/.')) {
                $failed = is_scalar($segment) ? (string) $segment : '';

                return false;
            }
        }

        return true;
    }

    /**
     * Add the full path in front of a file or folder name and urlencode it
     *
     * @param  string  $name  the file or foldername
     */
    public function encode(string $name): string
    {
        return $this->full($name, true);
    }

    /**
     * Generate an url to download a file
     *
     * @param  string  $file  the file including full path
     * @return string the full url
     */
    public function downloadUrl(string $file): string
    {
        return static::downloadRoute($this->getSlug(), $this->encode($file));
    }

    /**
     * The download route of a file manager module for a percent-encoded path
     *
     * Since Laravel 12.69.2 and 13.x route() escapes the % in a parameter as well,
     * which turned every space into %2520 and every file in a folder with a space in
     * its name into a 404. Laravel 13 has EncodedParameter to say a value is encoded
     * already, 12 does not, so the route is built around a placeholder that no
     * version encodes and the path goes in afterwards. Media::getDownloadUrlAttribute
     * uses this too, so every download url is built the same way.
     *
     * @param  string  $slug  the slug of the file manager module
     * @param  string  $encodedPath  the full path, percent-encoded except for slashes
     * @return string the full url
     */
    public static function downloadRoute(string $slug, string $encodedPath): string
    {
        $placeholder = 'leap-download-name';

        return str_replace(
            $placeholder,
            $encodedPath,
            route('leap.module.'.$slug.'.download', ['name' => $placeholder]),
        );
    }

    /**
     * Return the file from storage as a response
     *
     * @param  string  $file  the file including full path
     */
    public function download(string $file): StreamedResponse
    {
        // A direct route, so Module::boot() does not run. Login, a role and two factor are
        // enforced by the route's middleware; what may be fetched is decided below.
        Leap::context()->setModule(static::class);

        // A path with a dot-segment or a hidden name is not one the listing offers. 404,
        // like a file that is not there: the disk refused one that leaves it by throwing.
        abort_if(preg_match('#(^|/)\.#', $file) === 1, 404);

        abort_unless($this->mayDownload($file), 404);

        // Check if the file exists
        abort_if(! $this->getStorage()->exists($file), 404);

        // Return the file as a response to not force downloads in browser
        return $this->getStorage()->response($file);
    }

    /**
     * Whether the current user may fetch this file.
     *
     * This route also serves the previews and thumbnails of media and file fields, which
     * a role without rights on the filemanager has to see. On a public disk that gives
     * nothing away, the files have a public address already. On any other disk such a role
     * only gets what is registered as media: a file name is too easy to guess.
     */
    private function mayDownload(string $file): bool
    {
        $disk = config('leap.filemanager.disk');

        // An archive holds the whole database and is for full access only, through the
        // backup module, also when it happens to be written to the disk shown here.
        // Compared without case: on some file systems Backups/ is the same folder.
        if ((config('leap.backup.disk') ?: 'local') === $disk
            && str_starts_with(strtolower(ltrim($file, '/')), strtolower(BackupArchive::directory()).'/')) {
            return false;
        }

        return Leap::canBrowseFiles()
            || config('filesystems.disks.'.$disk.'.visibility') === 'public'
            || Media::findFile($file) !== null;
    }

    public function editFile($close = false)
    {
        if ($close) {
            $this->editingFile = false;
            $this->newFileName = null;
        } else {
            $this->editingFile = true;
            $this->newFileName = reset($this->selectedFiles);
        }
    }

    public function renameSelectedFile()
    {
        Leap::validatePermission('update');

        // The rename input, bound to the browser: null until editFile() ran, and null
        // again after it closed.
        $this->newFileName = trim((string) $this->newFileName);
        $file = reset($this->selectedFiles);
        if ($this->newFileName === '' || count($this->selectedFiles) !== 1 || ! is_string($file) || ! $this->validatePath($file) || ! $this->getStorage()->fileExists($this->full($file))) {
            $this->dispatch('toast-error', __('leap::filemanager.rename_invalid_path', ['attribute' => $this->newFileName]))->to(Toasts::class);

            return;
        }

        // Don't allow multiple slashes, starting with a slash, containing /. or starting with a dot except for ../ if inside folder
        if (
            substr_count($this->newFileName, '/') > 1
            || str_starts_with($this->newFileName, '/')
            || str_contains($this->newFileName, '/.')
            || (str_starts_with($this->newFileName, '.') && ! str_starts_with($this->newFileName, '../'))
            || (str_starts_with($this->newFileName, '../') && count($this->openFolders) == 0)
        ) {
            $this->dispatch('toast-error', __('leap::filemanager.rename_invalid_path', ['attribute' => $this->newFileName]))->to(Toasts::class);

            return;
        }

        // The same allowlist as uploads. Without it a valid upload could be
        // renamed to .php and, on a disk inside the web root, executed.
        if (! $this->hasExtension($this->newFileName, config('leap.filemanager.allowed_extensions'))) {
            $this->dispatch('toast-error', __('leap::filemanager.rename_invalid_extension', ['attribute' => $this->newFileName]))->to(Toasts::class);

            return;
        }

        // Slugged after the path checks above, so "../" and the one folder deep
        // form both survive: only the part after the last slash is touched. From
        // here on $newFileName is the name the file really gets, which is what the
        // rest of this method reports and selects.
        $this->newFileName = $this->slugFileName($this->newFileName);

        // Get from and to file with full path
        $from = $this->full(reset($this->selectedFiles));
        $to = $this->full($this->newFileName);

        // Check if new file exists
        if ($this->getStorage()->exists($to)) {
            $this->dispatch('toast-error', __('leap::filemanager.already_exist', ['attribute' => $this->newFileName]))->to(Toasts::class);

            return;
        }

        // Only rename if the file names are different
        if ($from != $to) {
            // Move or rename the file inside storage
            $this->getStorage()->move($from, $to);

            if (str_starts_with($this->newFileName, '../')) {
                // Moving to parent folder, strip ../ from the beginning and close directory
                $this->newFileName = substr($this->newFileName, 3);
                $this->closeDirectory(count($this->openFolders) - 1);
            } elseif (str_contains($this->newFileName, '/')) {
                // Moving into a folder: open it, and select the file by the part after
                // the slash. The folder name is read before the name is cut, and the
                // listing is read again first: openDirectory() only opens a folder it
                // shows, and the move may just have made this one.
                $folder = Str::before($this->newFileName, '/');
                $this->newFileName = Str::after($this->newFileName, '/');
                unset($this->columns);
                $this->openDirectory(urlencode($folder), count($this->openFolders) + 1);
            }

            // Set new selected file
            $this->selectedFiles = [$this->newFileName];

            // Update media entry and history if present
            if ($media = Media::findFile($from)) {
                $media->file_name = $to;
                $history = $media->history;
                $history[] = now().' Renamed from '.$from.' to '.$to.' by '.Auth::user()?->name.' #'.Auth::user()?->id;
                $media->history = $history;
                $media->save();
            }

            // Show success message
            $this->dispatch('toast', __('leap::filemanager.rename_success', ['attribute' => $this->newFileName]))->to(Toasts::class);

            // Force refresh
            unset($this->columns);
        }

        // Close file rename input
        $this->editFile(true);
    }

    /**
     * What generated the selected file, when AI did: the prompt it was asked for, the
     * model that answered and what it cost. Null for anything else, and for a multiple
     * selection — this is a property of one file, not of a set.
     *
     * Read straight from the media row's meta['ai'], written when the image was stored,
     * so an image keeps saying where it came from long after the session that made it.
     *
     * @return array{prompt?: string, model?: string, quality?: string, cost?: float, generated_at?: string}|null
     */
    public function selectedFileAi(): ?array
    {
        if (count($this->selectedFiles) !== 1) {
            return null;
        }

        $media = Media::forFile($this->full(reset($this->selectedFiles)));

        return $media?->meta['ai'] ?? null;
    }

    public function selectedFilesStats()
    {
        $size = 0;
        $timeMin = null;
        $timeMax = null;
        $dimensions = null;

        // Calculate total size of all selected files and get the first and last modified date
        foreach ($this->selectedFiles as $file) {
            $full = $this->full($file);
            // Deleted in another tab, or by someone else, while it was selected here
            if (! $this->getStorage()->fileExists($full)) {
                continue;
            }
            $size += $this->getStorage()->size($full);
            $time = $this->getStorage()->lastModified($full);
            if (count($this->selectedFiles) == 1 && $this->isBitmap($full)) {
                // When only one file is selected and it's a bitmap, show its pixel
                // dimensions (computed once and cached in Media.meta via dimensions()).
                $media = Media::forFile($full);
                if ($media && $dim = $media->dimensions()) {
                    $dimensions = $dim['width'].' x '.$dim['height'];
                }
            }
            if ($timeMin === null || $time < $timeMin) {
                $timeMin = $time;
            }
            if ($timeMax === null || $time > $timeMax) {
                $timeMax = $time;
            }
        }

        // Format the dates for display
        if ($timeMin === null) {
            $dates = null;
        } elseif (count($this->selectedFiles) == 1) {
            $dates = Carbon::createFromTimestamp($timeMin)->isoFormat(__('leap::filemanager.datetime_format_long'));
        } else {
            $timeMin = Carbon::createFromTimestamp($timeMin)->isoFormat(__('leap::filemanager.date_format_short'));
            $timeMax = Carbon::createFromTimestamp($timeMax)->isoFormat(__('leap::filemanager.date_format_short'));
            if ($timeMin == $timeMax) {
                $dates = $timeMin;
            } else {
                $dates = $timeMin.' - '.$timeMax;
            }
        }

        return [
            'size' => $this->humanFileSize($size),
            'date_modified' => $dates,
            'dimensions' => $dimensions,
        ];
    }

    /**
     * Strip active content from an uploaded SVG. A real XML-aware sanitiser
     * (enshrined/svg-sanitize): the regex this replaced missed SMIL attribute
     * injection (<set attributeName="onload">, <animate attributeName="href"
     * values="javascript:...">), and a false negative costs an admin session.
     * Unparseable input comes back empty rather than passed through.
     */
    public static function sanitizeSvg(string $svg): string
    {
        $sanitizer = new Sanitizer;
        $sanitizer->removeRemoteReferences(true);

        return (string) $sanitizer->sanitize($svg);
    }

    public function hasExtension(string $file, array|string $extensions): bool
    {
        $extension = strtolower(pathinfo($file)['extension'] ?? null);
        if (! is_array($extensions)) {
            $extensions = explode(',', $extensions);
        }

        return in_array($extension, $extensions);
    }

    public function isAudio(string $file): bool
    {
        return $this->hasExtension($file, Media::TYPES['audio']['extensions']);
    }

    public function isVideo(string $file): bool
    {
        return $this->hasExtension($file, Media::TYPES['video']['extensions']);
    }

    public function isImage(string $file): bool
    {
        return $this->hasExtension($file, Media::TYPES['image']['extensions']);
    }

    public function isBitmap(string $file): bool
    {
        return $this->hasExtension($file, Media::TYPES['bitmap']['extensions']);
    }

    public function isPdf(string $file): bool
    {
        return $this->hasExtension($file, 'pdf');
    }

    public function imageFocusEnabled(string $file): bool
    {
        $extensions = config('leap.filemanager.image_focus_enabled');

        if ($extensions === true) {
            return $this->isBitmap($file);
        }

        return $extensions && $this->hasExtension($file, $extensions);
    }

    public function saveFocusPoint(float $x, float $y): void
    {
        Leap::validatePermission('update');
        if (count($this->selectedFiles) !== 1 || ! $this->imageFocusEnabled(reset($this->selectedFiles))) {
            return;
        }

        $x = round(max(0, min(100, $x)), 2);
        $y = round(max(0, min(100, $y)), 2);

        if (! $this->validatePath(reset($this->selectedFiles))) {
            return;
        }

        $media = Media::forFile($this->full(reset($this->selectedFiles)));
        if ($media) {
            $meta = $media->meta ?? [];
            $meta['image_focus'] = ['x' => $x, 'y' => $y];
            $media->meta = $meta;
            $media->save();
        }
    }

    public function clearFocusPoint(): void
    {
        Leap::validatePermission('update');
        if (count($this->selectedFiles) !== 1) {
            return;
        }

        $media = Media::findFile($this->full(reset($this->selectedFiles)));
        if ($media) {
            $meta = $media->meta ?? [];
            unset($meta['image_focus']);
            $media->meta = $meta ?: null;
            $media->save();
        }
    }

    public function focusPoint(string $file): ?array
    {
        $meta = Media::findFile($this->full($file))->meta ?? [];

        return $meta['image_focus'] ?? null;
    }

    public function altTexts(string $file): array
    {
        $value = Media::findFile($this->full($file))?->meta['alt'] ?? null;

        if ($value === null) {
            return [];
        }

        // Gracefully handle legacy flat string
        if (is_string($value)) {
            return [app()->getLocale() => $value];
        }

        return (array) $value;
    }

    public function saveAltTexts(array $texts): void
    {
        Leap::validatePermission('update');

        if (count($this->selectedFiles) !== 1) {
            return;
        }

        $texts = array_filter(array_map('trim', $texts));

        if (! $this->validatePath(reset($this->selectedFiles))) {
            return;
        }

        $media = Media::forFile($this->full(reset($this->selectedFiles)));
        if ($media) {
            $meta = $media->meta ?? [];
            if (empty($texts)) {
                unset($meta['alt']);
            } else {
                $meta['alt'] = $texts;
            }
            $media->meta = $meta ?: null;
            $media->save();
        }
    }

    /**
     * Whether the AI alt-text feature is configured (provider + api key).
     */
    public function aiAltEnabled(): bool
    {
        return AiTask::for('alt_text')->enabled();
    }

    /**
     * Generate an alt text suggestion per configured locale for the given
     * image via the configured AI provider. Returns a [locale => text] map for
     * the frontend to fill the inputs with (review-then-save; nothing is saved
     * here). Returns an empty array on non-images or provider errors.
     *
     * @return array<string, string>
     */
    public function generateAltTexts(string $file): array
    {
        Leap::validatePermission('update');

        // Each call hits a paid third-party API — cap per user.
        if (! $this->aiRateLimit()) {
            return [];
        }

        // The name comes from the browser, unlike the selection it normally holds
        if (! $this->isSafePath($file)) {
            return [];
        }

        try {
            return ImageGenerator::describe(Media::forFile($this->full($file)));
        } catch (\Throwable $e) {
            // A failed suggestion must not cost the upload, so it stays a toast. But it
            // used to leave no trace at all, and "it failed" is not something anyone can
            // act on: a provider rejecting an image for being too large looked exactly
            // like a missing API key. report() puts it wherever the project already sends
            // its exceptions.
            report($e);

            $this->dispatch('toast-error', __('leap::filemanager.alt_text_ai_failed'))->to(Toasts::class);

            return [];
        }
    }

    protected function aiImagePermission(): string
    {
        return 'create';
    }

    protected function aiImageFolder(): string
    {
        return $this->storagePrefix().implode('/', $this->openFolders);
    }

    protected function aiLangFile(): string
    {
        return 'leap::filemanager';
    }

    /**
     * Accept a generated image: store it in the folder currently open in the browser
     * and select it, so it can be used straight away.
     */
    public function useGeneratedImage(string $token): void
    {
        if (! $media = $this->acceptGeneratedImage($token)) {
            return;
        }

        $this->selectedFiles = [basename($media->file_name)];
        unset($this->columns);

        $this->log('create', 'Generated '.$media->file_name);
    }

    public function imageCropEnabled(string $file): bool
    {
        $extensions = config('leap.filemanager.image_crop_enabled');

        if ($extensions === true) {
            return $this->isBitmap($file);
        }

        return $extensions && $this->hasExtension($file, $extensions);
    }

    public function cropImage(float $x1, float $y1, float $x2, float $y2, bool $saveAsNew, ?string $newFileName): void
    {
        Leap::validatePermission('update');

        $file = reset($this->selectedFiles);
        if (count($this->selectedFiles) !== 1 || ! $this->imageCropEnabled($file) || ! $this->validatePath($file)) {
            return;
        }

        $full = $this->full($file);
        $fileContents = $this->getStorage()->get($full);
        if (! $fileContents) {
            $this->dispatch('toast-error', __('leap::filemanager.crop_failed'))->to(Toasts::class);

            return;
        }

        $image = Media::imageManager()->decodeBinary($fileContents);
        $imgW = $image->width();
        $imgH = $image->height();

        // Convert percentages to pixels, normalise so x1<x2 and y1<y2
        $px1 = (int) round(min($x1, $x2) / 100 * $imgW);
        $py1 = (int) round(min($y1, $y2) / 100 * $imgH);
        $px2 = (int) round(max($x1, $x2) / 100 * $imgW);
        $py2 = (int) round(max($y1, $y2) / 100 * $imgH);
        $cropW = max(1, $px2 - $px1);
        $cropH = max(1, $py2 - $py1);

        $cropped = $image->crop($cropW, $cropH, $px1, $py1);
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $encoded = (string) $cropped->encodeUsingFileExtension($extension);

        if ($saveAsNew) {
            // Validate the new filename
            $newFileName = trim($newFileName ?? '');
            if (! $newFileName) {
                $this->dispatch('toast-error', __('leap::filemanager.crop_failed'))->to(Toasts::class);

                return;
            }
            // Auto-append extension if missing
            if (strtolower(pathinfo($newFileName, PATHINFO_EXTENSION)) !== $extension) {
                $newFileName = $newFileName.'.'.$extension;
            }
            // Reject path traversal
            if (str_contains($newFileName, '/') || str_contains($newFileName, '\\') || str_starts_with($newFileName, '.')) {
                $this->dispatch('toast-error', __('leap::filemanager.rename_invalid_path', ['attribute' => $newFileName]))->to(Toasts::class);

                return;
            }
            $newFileName = $this->slugFileName($newFileName);
            $newFull = $this->full($newFileName);
            if ($this->getStorage()->exists($newFull)) {
                $base = pathinfo($newFileName, PATHINFO_FILENAME);
                // Strip existing trailing -N suffix added by previous auto-increment
                $base = preg_replace('/-\d+$/', '', $base);
                $counter = 2;
                do {
                    $newFileName = $base.'-'.$counter.'.'.$extension;
                    $newFull = $this->full($newFileName);
                    $counter++;
                } while ($this->getStorage()->exists($newFull));
            }
            $this->getStorage()->put($newFull, $encoded);
            Media::forFile($newFull);
            $this->selectedFiles = [$newFileName];
            $this->dispatch('toast', __('leap::filemanager.crop_done', ['attribute' => $newFileName]))->to(Toasts::class);
            $this->log('create', 'Cropped '.$full.' to '.$newFull);
        } else {
            // Overwrite original
            $this->getStorage()->put($full, $encoded);
            $media = Media::findFile($full) ?? Media::forFile($full);
            // Re-read rather than patch the row by hand: the cached dimensions
            // have to go too, or the frontend keeps reserving the aspect ratio
            // of the picture as it was before the crop.
            $media && $media->syncFromDisk('Cropped from '.$imgW.'x'.$imgH.' to '.$cropW.'x'.$cropH);
            $this->dispatch('toast', __('leap::filemanager.crop_done', ['attribute' => $file]))->to(Toasts::class);
            $this->log('update', 'Cropped '.$full.' from '.$imgW.'x'.$imgH.' to '.$cropW.'x'.$cropH);
        }

        unset($this->columns);
    }

    public function render()
    {
        $this->log('read');

        /** @disregard P1013 Undefined method intelephense error */
        return view('leap::livewire.filemanager')->layout('leap::layouts.app');
    }
}
