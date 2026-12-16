<main class="leap-main leap-backup" @if ($busy) wire:poll.3s @endif>
    <header class="leap-header">
        <h2>{{ $this->getTitle() }}</h2>
    </header>
    <div class="leap-editor">
        {{-- The key changes with $replaces, so the form is built anew when the poll
             finds an archive and the confirmation is set up for it. --}}
        <form class="leap-form" wire:key="backup-form-{{ $replaces ? 'replace' : 'new' }}" wire:submit="create" @if ($replaces) wire:confirm="{{ __('leap::backup.replace_confirm') }}" @endif>
            <fieldset class="leap-fieldset">
                <h3>@lang('leap::backup.make')</h3>
                @if ($unavailable['module'])
                    <div class="leap-notice-danger">{{ $unavailable['module'] }}</div>
                @else
                    <fieldset class="leap-fieldset" role="group">
                        @foreach (\NickDeKruijk\Leap\Models\Backup::KINDS as $option)
                            <label class="leap-label">
                                <span class="leap-label">{{ __('leap::backup.kind_' . $option) }}</span>
                                <input class="leap-input" type="radio" name="kind" wire:model="kind" value="{{ $option }}" @disabled($unavailable[$option])>
                            </label>
                        @endforeach
                    </fieldset>
                    @foreach (array_unique(array_filter([$unavailable['database'], $unavailable['files']])) as $reason)
                        <p class="leap-backup-note">{{ $reason }}</p>
                    @endforeach
                    @if ($supportsPassword)
                        <x-leap::input id="leap-backup-password" wire:model="password" name="password" type="password" label="{{ __($passwordRequired ? 'leap::backup.password_required_label' : 'leap::backup.password') }}" autocomplete="new-password" />
                        <p class="leap-backup-note">{{ $passwordRequirements }}</p>
                        <p class="leap-backup-note">{{ __($passwordRequired ? 'leap::backup.password_warning_required' : 'leap::backup.password_warning') }}</p>
                    @endif
                    <div class="leap-fieldset-buttons">
                        <x-leap::button type="submit" svg-icon="fas-box-archive" label="leap::backup.create" class="primary"
                            wire:loading.attr="disabled" wire:target="create" :disabled="$unavailable['database'] && $unavailable['files']" />
                    </div>
                @endif
            </fieldset>
        </form>
        <div class="leap-form">
            <fieldset class="leap-fieldset">
                <h3>@lang('leap::backup.recent')</h3>
                <p class="leap-backup-note">{{ __('leap::backup.retention', ['hours' => (int) config('leap.backup.retention_hours', 24)]) }}</p>
                @if ($backups->isEmpty())
                    <p class="leap-backup-note">@lang('leap::backup.none')</p>
                @else
                    <div class="leap-backup-scroll">
                    <table class="leap-backup-table">
                        <thead>
                            <tr>
                                <th>@lang('leap::backup.date')</th>
                                <th>@lang('leap::backup.contents')</th>
                                <th>@lang('leap::backup.size')</th>
                                <th>@lang('leap::backup.encrypted')</th>
                                <th>@lang('leap::backup.made_by')</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($backups as $backup)
                                <tr wire:key="backup-{{ $backup->id }}">
                                    <td>{{ $backup->created_at?->format('d-m-Y H:i') }}</td>
                                    <td>{{ __('leap::backup.kind_' . $backup->kind) }}</td>
                                    <td>{{ $backup->size !== null && $backup->status === \NickDeKruijk\Leap\Models\Backup::DONE ? \Illuminate\Support\Number::fileSize($backup->size, 1) : '' }}</td>
                                    <td>{{ __($backup->encrypted ? 'leap::backup.yes' : 'leap::backup.no') }}</td>
                                    <td>{{ $backup->user?->{config('leap.name_column', 'name')} ?? __('leap::backup.unknown_user') }}</td>
                                    <td>
                                        <div class="leap-backup-actions">
                                            @if ($backup->isBusy())
                                                <span class="leap-backup-busy">
                                                    @if ($backup->progress !== null)
                                                        {{ __('leap::backup.busy_progress', ['percent' => $backup->progress]) }}
                                                        <progress class="leap-backup-progress" max="100" value="{{ $backup->progress }}"></progress>
                                                    @elseif ($backup->status === \NickDeKruijk\Leap\Models\Backup::RUNNING && $backup->kind !== 'files')
                                                        {{ __('leap::backup.busy_database') }} @if ($backup->size) {{ \Illuminate\Support\Number::fileSize($backup->size, 1) }} @endif
                                                    @else
                                                        @lang('leap::backup.busy')
                                                    @endif
                                                </span>
                                            @elseif ($backup->status === \NickDeKruijk\Leap\Models\Backup::FAILED || $backup->isStale())
                                                <span class="leap-error">@lang('leap::backup.failed')</span>
                                                @if ($backup->error)
                                                    <span class="leap-backup-note">{{ $backup->error }}</span>
                                                @endif
                                            @elseif ($backup->isDownloadable())
                                                <x-leap::button svg-icon="fas-download" label="leap::backup.download" :navigate="false"
                                                    href="{{ route('leap.module.' . $this->getSlug() . '.download', ['backup' => $backup->id]) }}" />
                                            @endif
                                            @unless ($backup->isBusy())
                                                <x-leap::button type="button" svg-icon="fas-trash-can" label="leap::backup.delete" class="secondary"
                                                    wire:click="delete({{ Js::from($backup->id) }})" wire:confirm="{{ __('leap::backup.delete_confirm') }}" />
                                            @endunless
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    </div>
                @endif
            </fieldset>
        </div>
    </div>
</main>
