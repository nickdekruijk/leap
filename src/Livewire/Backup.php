<?php

namespace NickDeKruijk\Leap\Livewire;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use NickDeKruijk\Leap\Classes\BackupArchive;
use NickDeKruijk\Leap\Classes\BackupQueue;
use NickDeKruijk\Leap\Jobs\CreateBackup;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Models\Backup as BackupModel;
use NickDeKruijk\Leap\Module;
use NickDeKruijk\Leap\Traits\ToastsValidationErrors;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Make an archive of the site and download it.
 *
 * Off unless leap.backup.enabled, and then only for roles with full access: an
 * archive holds every user, every form entry and every file of the site, which is
 * more than any narrower role is meant to see.
 */
class Backup extends Module
{
    use ToastsValidationErrors;

    public $icon = 'fas-box-archive';

    public $priority = 902;

    public $slug = 'backup';

    public $title = 'leap::backup.title';

    protected $full_access_only = true;

    protected $default_permissions = [
        'create' => false,
        'read' => false,
        'delete' => false,
    ];

    public string $kind = 'both';

    /**
     * Typed in, handed to the job through the cache and emptied again. Never stored.
     */
    public string $password = '';

    /**
     * Why the module or a kind can not be made, worked out when the page opens: it
     * runs mysqldump --version, which a poll every few seconds should not repeat.
     *
     * @var array<string, string|null>
     */
    #[Locked]
    public array $unavailable = [];

    #[Locked]
    public bool $supportsPassword = false;

    #[Locked]
    public bool $passwordRequired = true;

    /**
     * The password policy as a sentence, for under the field.
     */
    #[Locked]
    public string $passwordRequirements = '';

    public function mount(): void
    {
        $archive = BackupArchive::make();
        $archive->prune();

        $this->unavailable = ['module' => $archive->unavailable(), ...$archive->kinds()];
        $this->supportsPassword = $archive->supportsPassword();
        $this->passwordRequired = $archive->passwordRequired();
        $this->passwordRequirements = $archive->passwordRequirements();

        // Start on a kind that can be made.
        foreach (['both', 'database', 'files'] as $kind) {
            if ($this->unavailable[$kind] === null) {
                $this->kind = $kind;
                break;
            }
        }

        $this->log('read');
    }

    /**
     * The archives still on the server, newest first. Past their time they are gone
     * from here even before the cleanup has run.
     *
     * @return Collection<int, BackupModel>
     */
    public function backups(): Collection
    {
        return BackupModel::with('user')
            ->where('created_at', '>=', BackupModel::expiresBefore())
            ->latest('id')
            ->get();
    }

    public function create(): void
    {
        Leap::validatePermission('create');

        $password = $this->password;
        $this->password = '';

        if (! in_array($this->kind, BackupModel::KINDS, true)) {
            $this->refuse(__('leap::backup.unknown_kind'));

            return;
        }

        $archive = BackupArchive::make();

        if ($reason = $archive->unavailable() ?? $archive->kinds()[$this->kind]) {
            $this->refuse($reason);

            return;
        }

        if ($password !== '' && ! $archive->supportsPassword()) {
            $this->refuse(__('leap::backup.unavailable_password'));

            return;
        }

        // Always when one is entered, also where a password is optional: a weak one
        // only looks safe.
        $validator = Validator::make(
            ['password' => $password],
            ['password' => [$archive->passwordRequired() ? 'required' : 'nullable', 'string', $archive->passwordRule()]],
            [
                'required' => __('leap::backup.password_missing'),
                'min' => __('leap::backup.password_too_short'),
                'password.letters' => __('leap::backup.password_no_letter'),
                'password.mixed' => __('leap::backup.password_no_mixed_case'),
                'password.numbers' => __('leap::backup.password_no_number'),
                'password.symbols' => __('leap::backup.password_no_symbol'),
            ],
        );

        if ($validator->fails()) {
            $this->toastValidationErrors($validator);
            foreach ($validator->errors()->get('password') as $message) {
                $this->addError('password', $message);
            }

            return;
        }

        if ($reason = BackupQueue::refusal()) {
            $this->refuse($reason);

            return;
        }

        if ($this->busy()) {
            $this->refuse(__('leap::backup.busy_refused'));

            return;
        }

        // The archive this one replaces gives its room back.
        $reclaim = $this->previous()->sum(fn (BackupModel $backup) => $backup->path && BackupArchive::disk()->exists($backup->path)
            ? BackupArchive::disk()->size($backup->path) : 0);

        if (! $archive->hasRoom($this->kind, (int) $reclaim)) {
            $this->refuse(__('leap::backup.no_room', ['free' => Number::fileSize((int) config('leap.backup.min_free_mb', 1024) * 1024 * 1024)]));

            return;
        }

        // One at a time, and one on the server. The lock covers the check, the removal
        // of the previous archive and the insert, so a double click can not start two.
        $backup = Cache::lock('leap.backup.create', 10)->get(function () use ($password, $archive): ?BackupModel {
            if ($this->busy()) {
                return null;
            }

            foreach ($this->previous() as $previous) {
                $archive->cleanUp($previous);
                $previous->delete();
                $this->log('delete', ['id' => $previous->id, 'file' => $previous->fileName(), 'replaced' => true]);
            }

            $backup = BackupModel::create([
                'kind' => $this->kind,
                'status' => BackupModel::PENDING,
                'trigger' => 'manual',
                'encrypted' => $password !== '',
                'user_id' => auth()->id(),
            ]);

            if ($password !== '') {
                CreateBackup::rememberPassword($backup->id, $password);
            }

            return $backup;
        });

        if (! $backup) {
            $this->refuse(__('leap::backup.busy_refused'));

            return;
        }

        $this->log('create', ['id' => $backup->id, 'kind' => $backup->kind, 'encrypted' => $backup->encrypted]);

        CreateBackup::dispatch($backup->id, app()->getLocale());

        $this->dispatch('toast', __('leap::backup.started'))->to(Toasts::class);
    }

    /**
     * Whether an archive is being made.
     */
    protected function busy(): bool
    {
        return BackupModel::whereIn('status', [BackupModel::PENDING, BackupModel::RUNNING])->get()
            ->contains(fn (BackupModel $backup) => $backup->isBusy());
    }

    /**
     * Everything a new archive replaces: the previous archive, and any failed or
     * interrupted attempt.
     *
     * @return Collection<int, BackupModel>
     */
    protected function previous(): Collection
    {
        return BackupModel::all()->reject(fn (BackupModel $backup) => $backup->isBusy())->values();
    }

    public function delete(int $id): void
    {
        Leap::validatePermission('delete');

        $backup = BackupModel::find($id);

        if (! $backup) {
            return;
        }

        // A running job would go on writing the file the row no longer owns.
        if ($backup->isBusy()) {
            $this->refuse(__('leap::backup.busy_delete'));

            return;
        }

        BackupArchive::make()->cleanUp($backup);
        $backup->delete();

        $this->log('delete', ['id' => $backup->id, 'file' => $backup->fileName()]);

        $this->dispatch('toast', __('leap::backup.deleted'))->to(Toasts::class);
    }

    /**
     * The download route. Streamed from the disk, so an archive of any size never
     * sits in memory. A 404 for anything that is not a finished archive within its
     * time, also when the cleanup has not run yet.
     */
    public function download(int $backup): StreamedResponse
    {
        // Used as a route of its own, so the module context and the permission check
        // that Livewire would run have to happen here.
        parent::boot();

        $row = BackupModel::find($backup);

        abort_unless($row && $row->isDownloadable(), 404);

        $this->log('download', ['id' => $row->id, 'file' => $row->fileName()]);

        return BackupArchive::disk()->download((string) $row->path, $row->fileName());
    }

    protected function refuse(string $message): void
    {
        $this->dispatch('toast-error', $message)->to(Toasts::class);
    }

    public function render()
    {
        $backups = $this->backups();

        /** @disregard P1013 Undefined method intelephense error */
        return view('leap::livewire.backup', [
            'backups' => $backups,
            'busy' => $backups->contains(fn (BackupModel $backup) => $backup->isBusy()),
            'replaces' => $backups->contains(fn (BackupModel $backup) => $backup->isDownloadable()),
        ])->layout('leap::layouts.app');
    }
}
