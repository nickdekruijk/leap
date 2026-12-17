<?php

namespace NickDeKruijk\Leap\Livewire;

use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use NickDeKruijk\Leap\Classes\AiTask;
use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Classes\ImageGenerator;
use NickDeKruijk\Leap\Classes\RecordDraft;
use NickDeKruijk\Leap\Classes\Section;
use NickDeKruijk\Leap\Contracts\Previewable;
use NickDeKruijk\Leap\Leap;
use NickDeKruijk\Leap\Models\Media;
use NickDeKruijk\Leap\Models\Mediable;
use NickDeKruijk\Leap\Resource;
use NickDeKruijk\Leap\Traits\CanLog;
use NickDeKruijk\Leap\Traits\InteractsWithAiImages;
use NickDeKruijk\Leap\Traits\ToastsValidationErrors;

use function Illuminate\Support\enum_value;

class Editor extends Component
{
    /**
     * What a slug may look like.
     *
     * Lowercase letters, digits and single hyphens between them. Accented letters are
     * allowed — \p{Ll} covers ë and é — because a Dutch or German word reads better
     * with them and the sitemap encodes them anyway. Uppercase is not: a URL path is
     * case sensitive, so /Praktijk and /praktijk are two addresses, and a site that
     * mixes them collects redirects it did not mean to need.
     *
     * "/" is the homepage's own slug, which HasSlug leaves alone; a child page is
     * refused it separately, by not_in. Empty passes too: it means "derive one from the
     * title", and in a locale nobody has translated yet it means the page simply has no
     * address there. A field that must be filled says so with required.
     */
    public const SLUG_FORMAT = 'regex:/^$|^\/$|^[\p{Ll}\p{N}]+(?:-[\p{Ll}\p{N}]+)*$/u';

    use CanLog;
    use InteractsWithAiImages;
    use ToastsValidationErrors;
    use WithRateLimiting;

    const int CREATE_NEW = -1;

    protected function aiImagePermission(): string
    {
        return 'update';
    }

    protected function aiImageFolder(): string
    {
        return ImageGenerator::folderFor(Leap::context()->module());
    }

    protected function aiLangFile(): string
    {
        return 'leap::resource';
    }

    /**
     * The id of the row currently being edited, also toggles editor
     */
    #[Locked]
    public ?int $editing;

    /**
     * The model data which can be updated by the editor
     */
    public array $data;

    /**
     * The attribute placeholders will be overruled by these and will be the default value when the input is empty
     */
    public array $placeholder = [];

    /**
     * The active locale for editing translatable fields (multilingual editor).
     * Empty unless config('leap.locales') is set and the module has translatable attributes.
     */
    public string $activeLocale = '';

    /**
     * Pending "update the slug to match the changed title?" suggestions, keyed by
     * [slug target attribute][locale] (locale '' for a monolingual editor). Set when a
     * title changes but the slug is not eligible to follow silently; the editor offers it
     * inline for the bewerker to accept or dismiss.
     *
     * @var array<string, array<string, string>>
     */
    public array $slugSuggestion = [];

    /**
     * Whether a slug has been deliberately set by hand (differs from its title's slug),
     * keyed by [slug target attribute][locale]. A customized slug never follows a title
     * change silently — it only ever gets a suggestion.
     *
     * @var array<string, array<string, bool>>
     */
    public array $slugCustomized = [];

    /**
     * Whether the record being edited is still within the silent-follow window
     * (config leap.slug_follow_minutes after creation). While fresh, an unedited slug
     * follows its title automatically; afterwards a change only offers a suggestion.
     */
    public bool $slugFresh = false;

    /**
     * The name of the parent Livewire component
     *
     * The editor uses this to determine the model and attributes. This will be encrypted to prevent leaking sensitive class name
     */
    #[Locked]
    public string $parentModuleEncrypted;

    /**
     * Keep track of updated media attributes
     */
    public array $mediaUpdated = [];

    /**
     * A random number to append to some input elements to keep them unique after each sorting action
     *
     * Mainly used as a workaround for tinymce editor issues after section sorting and deleting but causes flashing of the sections, looking for a more solid solution
     */
    public int $randomSortSeed;

    /**
     * The form as openEditor() loaded it, so the panel can tell a touched editor from
     * an untouched one and warn before the changes are thrown away.
     *
     * A hash rather than a copy of $data: the copy would ride along on every request
     * the editor makes, and a page with sections is not a small array.
     */
    #[Locked]
    public string $dataFingerprint = '';

    /**
     * The section open in the modal, for an attribute that edits its sections there.
     *
     * Holds the section as it was when the modal opened, and the media that belongs to
     * it, so Cancel can put it back. Locked: the browser has no business pointing it at
     * another field, or handing it a section to restore.
     *
     * @var array{attribute: string, index: int|string, new: bool, section: array<string, mixed>, media: array<string, mixed>, flags: array<string, string>, sorts: array<int|string, mixed>}|null
     */
    #[Locked]
    public ?array $sectionModal = null;

    /**
     * Whether the form differs from what was loaded, for the browser to read.
     */
    #[Locked]
    public bool $dirty = false;

    /**
     * Cached parent module instance to avoid repeated decryption and instantiation
     */
    private ?Resource $parentModuleInstance = null;

    /**
     * Generate a new random sort seed number
     *
     * @return void
     */
    public function setRandomSortSeed()
    {
        $this->randomSortSeed = rand();
    }

    /**
     * Returns the parent resource, the module whose records this editor edits
     */
    private function parentModule(): Resource
    {
        return $this->parentModuleInstance ??= new (Leap::context()->module());
    }

    /**
     * The locales to show as tabs in the editor, or empty when the editor is
     * monolingual (no leap.locales configured, or the module has no translatable attributes).
     *
     * @return array<string, string>
     */
    public function editorLocales(): array
    {
        return $this->parentModule()->translatable() ? (config('leap.locales') ?: []) : [];
    }

    /**
     * The default (first) locale, used as the base for validation and slug generation.
     */
    public function defaultLocale(): string
    {
        return array_key_first(config('leap.locales') ?? []) ?? app()->getLocale();
    }

    /**
     * The keys of a section that say how the editor shows it, not what it holds.
     *
     * _closed and _folded are the open/closed state of a section and of a divider's
     * group; _title is the collapsed label, derived from the content in the language the
     * editor is showing. They are stored with the record so the list looks tomorrow the
     * way it was left, but none of them is a change to the record: folding a section
     * away must not raise "unsaved changes", and saving it must not touch updated_at.
     */
    private const SECTION_VIEW_KEYS = ['_closed', '_folded', '_title'];

    /**
     * A sections value without its view keys, in a form that compares strictly.
     *
     * Keys are sorted at every level so the order a section's fields happen to be in
     * says nothing, and the result is a string because == on arrays would call null
     * and false, or 0 and "", the same value.
     */
    private function sectionsContent(mixed $sections): string
    {
        if (is_string($sections)) {
            $sections = json_decode($sections, true);
        }
        if (! is_iterable($sections)) {
            return '[]';
        }

        $content = [];
        foreach ($sections as $index => $section) {
            // Through JSON, because a model may cast the column to a collection or to
            // objects, and what is compared here is what the column holds.
            $section = json_decode((string) json_encode($section, JSON_PARTIAL_OUTPUT_ON_ERROR), true);
            if (! is_array($section)) {
                $content[$index] = $section;

                continue;
            }
            // A missing key, '', null and a set of empty translations are the same
            // nothing. checkSectionValues() adds an empty rich-text field, once per locale,
            // that a stored section never had, and that is no change.
            $empty = function (mixed $value) use (&$empty): bool {
                return $value === null || $value === '' || (is_array($value) && array_filter($value, fn ($item): bool => ! $empty($item)) === []);
            };
            $content[$index] = array_filter(
                array_diff_key($section, array_flip(self::SECTION_VIEW_KEYS)),
                fn ($value): bool => ! $empty($value),
            );
        }

        $sort = function (array &$value) use (&$sort): void {
            ksort($value);
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $sort($item);
                }
            }
        };
        $sort($content);

        return (string) json_encode($content, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * The dirty sections columns of a model that differ from what is stored only in
     * how the editor shows them.
     *
     * Compared on the raw column values, so it does not matter what the model casts
     * the column to.
     *
     * @param  array<string, mixed>  $dirty  What Eloquent reports as changed
     * @return array<string, true> Keyed by column name
     */
    private function sectionViewChanges(Model $model, array $dirty): array
    {
        $viewOnly = [];

        foreach ($this->attributes()->where('type', 'sections') as $attribute) {
            if (! array_key_exists($attribute->name, $dirty)) {
                continue;
            }
            $stored = $this->sectionsContent($model->getRawOriginal($attribute->name));
            $current = $this->sectionsContent($model->getAttributes()[$attribute->name] ?? null);
            if ($stored === $current) {
                $viewOnly[$attribute->name] = true;
            }
        }

        return $viewOnly;
    }

    /**
     * A hash of the current form values, the view state of sections left out.
     */
    private function fingerprint(): string
    {
        $data = $this->data;
        foreach ($this->attributes()->where('type', 'sections') as $attribute) {
            if (isset($data[$attribute->name])) {
                $data[$attribute->name] = $this->sectionsContent($data[$attribute->name]);
            }
        }

        // The order of the keys says nothing about the values. Media of a section lives
        // in its own keys, and putting one back moves it to the end.
        ksort($data);

        return md5((string) json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Whether the form differs from what openEditor() loaded.
     *
     * Answered here rather than in the browser because most of what changes an
     * editor never reaches the DOM as an input event: picking or reordering media,
     * adding a section, toggling a pivot, letting the AI fill a translation. Those
     * all go through a Livewire action, so the server is the only place that sees
     * every one of them. The browser adds what the server cannot see yet, typing
     * that has not been sent, in editor.blade.php.
     */
    public function isDirty(): bool
    {
        // isset(), because $editing is typed and has no default: on the very first render
        // it has not been assigned at all, and reading it would be a fatal error.
        if (! isset($this->editing) || ! $this->editing) {
            return false;
        }

        return $this->dataFingerprint !== '' && $this->dataFingerprint !== $this->fingerprint();
    }

    /**
     * Whether the form still differs from what was loaded, as an answer to a question.
     *
     * The panel asks this before it warns about losing changes. It is a method rather
     * than the $dirty property because asking is what makes the answer true: wire:model
     * is deferred, so the typing only reaches the server with a request, and this is that
     * request. Typing that was undone again therefore comes back "no", and nobody is
     * asked a question about changes that no longer exist.
     */
    public function stillDirty(): bool
    {
        return $this->isDirty();
    }

    /**
     * The frontend preview URL for the record being edited, or null when there is
     * nothing to preview: a record that was never saved, or a module that does not say
     * how its records render.
     */
    public function previewUrl(): ?string
    {
        if (! $this->editing || $this->editing < 1) {
            return null;
        }

        $module = $this->parentModule();

        if (! $module instanceof Previewable || ! $module->getSlug()) {
            return null;
        }

        return route('leap.preview', array_filter([
            'module' => $module->getSlug(),
            'id' => $this->editing,
            // Preview what you are looking at: the tab the editor is on, which may
            // well be a language the frontend does not serve yet.
            'locale' => $this->editorLocales() ? $this->activeLocale : null,
        ]));
    }

    /**
     * Hand the current form to the preview tab.
     *
     * Every Livewire request carries the properties that changed, so calling this
     * flushes the deferred wire:model values along with it, which is why the editor
     * can stay deferred and still preview what you just typed.
     */
    public function stashPreview(): void
    {
        Leap::validatePermission('read');

        if ($this->previewUrl()) {
            RecordDraft::stash($this->parentModule()->getSlug(), $this->editing, $this->data);
        }
    }

    /**
     * Wrap a legacy monolingual value (null or a plain, non-JSON string left over
     * from before the field was translatable) into a per-locale array keyed by the
     * default locale, so it survives editing instead of being silently overwritten.
     *
     * @param  array<string, mixed>  $translations
     * @return array<string, mixed>
     */
    protected function normalizeTranslations(array $translations, mixed $raw): array
    {
        if (! empty($translations)) {
            return $translations;
        }
        if (is_string($raw) && trim($raw) !== '' && ! is_array(json_decode($raw, true))) {
            return [$this->defaultLocale() => $raw];
        }

        return $translations;
    }

    /**
     * Whether the AI translation feature is configured (provider + api key).
     */
    public function aiTranslateEnabled(): bool
    {
        return AiTask::for('translate')->enabled();
    }

    /**
     * Translate a single field into the active locale from $from and fill the
     * in-memory editor data for review (nothing is saved). $dataName is the
     * field's binding incl. the active locale, e.g. "data.title.nl" or
     * "data.blocks.2.heading.nl".
     */
    public function translateField(string $dataName, string $from): void
    {
        Leap::validatePermission('update');
        if (! $this->aiRateLimit()) {
            return;
        }

        $base = Str::beforeLast(Str::after($dataName, 'data.'), '.'.$this->activeLocale);
        $source = (string) data_get($this->data, "$base.$from");
        if (trim(strip_tags($source)) === '') {
            return;
        }

        try {
            $out = AiTask::for('translate')->translate([$base => $source], $this->activeLocale, $from);
            data_set($this->data, "$base.".$this->activeLocale, $this->slugifyValue($base, $out[$base] ?? $source));
            $this->dispatch('leap-fields-translated');
        } catch (\Throwable $e) {
            $this->dispatch('toast-error', __('leap::resource.translate_failed'))->to(Toasts::class);
        }
    }

    /**
     * Translate every translatable field (including section sub-fields) into the
     * active locale from $from, filling the in-memory editor data for review.
     * When $onlyEmpty, targets that already have content are left untouched.
     */
    public function translateAll(string $from, bool $onlyEmpty): void
    {
        Leap::validatePermission('update');
        if (! $this->aiRateLimit()) {
            return;
        }

        $values = [];
        foreach ($this->translatableDataPaths() as $base) {
            $target = (string) data_get($this->data, "$base.".$this->activeLocale);
            if ($onlyEmpty && trim(strip_tags($target)) !== '') {
                continue;
            }
            $source = (string) data_get($this->data, "$base.$from");
            if (trim(strip_tags($source)) !== '') {
                $values[$base] = $source;
            }
        }

        if ($values === []) {
            return;
        }

        try {
            foreach (AiTask::for('translate')->translate($values, $this->activeLocale, $from) as $base => $translated) {
                data_set($this->data, "$base.".$this->activeLocale, $this->slugifyValue($base, $translated));
            }

            $this->dispatch('leap-fields-translated');
        } catch (\Throwable $e) {
            $this->dispatch('toast-error', __('leap::resource.translate_failed'))->to(Toasts::class);
        }
    }

    /**
     * All translatable leaf paths relative to $this->data, without the locale
     * segment: top-level fields plus section/repeater sub-fields per index.
     *
     * @return list<string>
     */
    protected function translatableDataPaths(): array
    {
        $paths = [];
        foreach ($this->attributes() as $attribute) {
            if ($this->parentModule()->hasTranslation($attribute)) {
                $paths[] = $attribute->name;
            }

            if ($attribute->type === 'sections' && is_array($this->data[$attribute->name] ?? null)) {
                foreach ($this->data[$attribute->name] as $index => $section) {
                    if (! is_array($section) || empty($section['_name'])) {
                        continue;
                    }
                    $subs = collect($attribute->sections)->where('name', $section['_name'])->first()?->attributes;
                    foreach (collect($subs)->where('translatable', true) as $sub) {
                        $paths[] = "$attribute->name.$index.$sub->name";
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Slugify a translated value when its field is a slug field, so a
     * translated slug stays URL-safe (e.g. "Über uns" → "uber-uns") instead of
     * being stored as prose. $base is a data path without the locale segment.
     */
    protected function slugifyValue(string $base, string $value): string
    {
        $field = Str::afterLast($base, '.');
        try {
            $isSlug = $this->attributes()->contains(fn ($attribute) => (
                // The slug field declares its source with slugFrom('title')…
                ($attribute->name === $field && $attribute->slugFrom)
                // …or another field declares slugify('slug') targeting this field.
                || $attribute->slugify === $field
            ));
        } catch (\Throwable $e) {
            return $value;
        }

        return $isSlug ? Str::slug($value) : $value;
    }

    /**
     * Return the model attributes to show in the editor
     */
    public function attributes(): Collection
    {
        // Get the attributes from the parent module
        $parentAttributes = $this->parentModule()->allAttributes();

        // Filter out the indexOnly attributes
        $attributes = collect($parentAttributes)->where('indexOnly', false);

        // Multilingual: bind translatable fields to the active locale (data.{name}.{locale})
        if ($this->editorLocales()) {
            foreach ($attributes as $attribute) {
                if ($this->parentModule()->hasTranslation($attribute)) {
                    $attribute->dataName = 'data.'.$attribute->name.'.'.($this->activeLocale ?: $this->defaultLocale());
                    $attribute->translatable = true;
                    $attribute->currentLocale = $this->activeLocale ?: $this->defaultLocale();
                }
            }
        }

        // slugFrom() lives on the slug field; make its source field push live so
        // the slug placeholder updates as you type (slugify() sets this itself).
        foreach ($attributes as $attribute) {
            if ($attribute->slugFrom && ($source = $attributes->firstWhere('name', $attribute->slugFrom))) {
                $source->wire = 'live';
            }
        }

        // Mark the slug fields, so the input can shape what is typed into it. Both
        // declarations end up here: slugify() names its target from the source field,
        // which the field itself has no way of knowing.
        //
        // Worked out here rather than through slugMap(), which reads attributes() and
        // would call this method right back.
        $slugTargets = [];
        foreach ($attributes as $attribute) {
            if ($attribute->slugify) {
                $slugTargets[] = $attribute->slugify;
            }
            if ($attribute->slugFrom) {
                $slugTargets[] = $attribute->name;
            }
        }
        foreach ($attributes as $attribute) {
            $attribute->isSlug = in_array($attribute->name, $slugTargets, true);
        }

        return $attributes;
    }

    /**
     * Return a model instance
     *
     * @param  int|string|null  $id
     */
    private function getModel($id = null): Model
    {
        // Get the model instance
        $model = $this->parentModule()->getModel();

        if ($id > 0) {
            // id is passed, return the model with data
            $model = $model->findOrFail($id);

            return $model;
        } else {
            // New model, set default attribute values if provided
            foreach ($this->attributes()->where('default') as $default) {
                $model->{$default->name} = $default->default;
            }

            return $model;
        }
    }

    /**
     * Return the relationship pivot data for the given attribute
     */
    public function pivotData(Attribute $attribute): array
    {
        return $this->getModel($this->editing)->{$attribute->name}->pluck('id')->toArray();
    }

    public function pivotIsDirty(?Attribute $attribute = null): array
    {
        $dirty = [];
        if ($attribute) {
            $attributes = [$attribute];
        } else {
            $attributes = $this->attributes()->where('type', 'pivot');
        }
        foreach ($attributes as $attribute) {
            if ($this->data[$attribute->name] != $this->pivotData($attribute)) {
                $dirty[$attribute->name] = $attribute->name;
            }
        }

        return $dirty;
    }

    /**
     * Show the editor for the given id
     *
     * @param  int  $id  the id of the Model to update
     * @return void
     */
    #[On('openEditor')]
    public function openEditor(int $id)
    {
        // Check if the user has read permission to this module
        Leap::validatePermission('read');

        $this->log('read', ['id' => $id]);

        // Set the editing id and open the editor
        $this->editing = $id;

        // A section of the record that was open before has nothing to do with this one,
        // and after a save the form is reloaded from what was stored.
        $this->sectionModal = null;

        // We only want the attributes that are shown in the editor
        $attributes = $this->attributes()->pluck('name')->toArray();

        // Get the model data
        try {
            $model = $this->getModel($id);
        } catch (ModelNotFoundException) {
            // The address names a record that is not there any more: a bookmark, a link
            // someone shared, or a row that took itself away on save. Asking for it in a
            // Livewire request throws, and the panel can only show that as an error over
            // the screen. Close instead, and let the index drop its selection with it, so
            // the id leaves the address bar rather than doing this again on every load.
            $this->close();
            $this->dispatch('updateIndex');

            return;
        }
        // A column cast to an enum is edited by its backing value: the select's options
        // are keyed by it, and Livewire would carry the enum object around otherwise.
        $this->data = array_map(enum_value(...), $model->only($attributes));

        // Multilingual: initialise the active locale and load translatable fields as per-locale arrays
        if ($this->editorLocales()) {
            $this->activeLocale = $this->activeLocale ?: $this->defaultLocale();
            foreach ($this->attributes() as $attribute) {
                if ($this->parentModule()->hasTranslation($attribute) && method_exists($model, 'getTranslations')) {
                    $this->data[$attribute->name] = $this->normalizeTranslations(
                        $model->getTranslations($attribute->name),
                        $model->getRawOriginal($attribute->name),
                    );
                }
            }
        }

        // Get raw value from the model without any casting or mutators when editing
        foreach ($this->attributes()->where('raw') as $attribute) {
            $this->data[$attribute->name] = $model->getRawOriginal($attribute->name);
        }

        // Reformat date attributes
        foreach ($this->attributes()->where('type', 'date') as $attribute) {
            $this->data[$attribute->name] = $this->data[$attribute->name]?->isoFormat('YYYY-MM-DD');
        }
        // Reformat datetime attributes
        foreach ($this->attributes()->where('type', 'datetime-local') as $attribute) {
            $this->data[$attribute->name] = $this->data[$attribute->name]?->isoFormat('YYYY-MM-DD HH:mm:ss');
        }

        // Set the placeholders for slug attributes (use the active locale when translatable)
        $this->refreshSlugPlaceholders();

        // Initialise slug-follow state (which slugs are hand-edited, and whether the record
        // is fresh enough for a slug to follow its title silently)
        $this->initSlugState($model);

        // Obfuscate passwords
        foreach ($this->attributes()->where('type', 'password') as $attribute) {
            if ($this->data[$attribute->name]) {
                $this->data[$attribute->name] = null;
                if ($attribute->confirmed) {
                    $this->data[$attribute->confirmed] = null;
                }
            }
        }

        // Get the media attributes data
        $allMedia = $model
            ->morphToMany(Media::class, 'mediable', config('leap.table_prefix').'mediables')
            ->withPivot('sort', 'mediable_attribute')
            ->orderBy(config('leap.table_prefix').'mediables.sort');
        foreach ($allMedia->get() as $media) {
            $this->data[$media->pivot->mediable_attribute][] = $media->id;
        }

        // Get pivot data
        foreach ($this->attributes()->where('type', 'pivot') as $attribute) {
            $this->data[$attribute->name] = $model->{$attribute->name}->pluck('id')->toArray();
        }

        $this->checkSectionValues();
        $this->collapseUntouchedSections();

        // Clear existing validation errors
        $this->resetValidation();

        // Last, after checkSectionValues() has added its keys: anything taken earlier
        // would count the editor's own setup as a change the user made. save() calls
        // openEditor() again on success, so this reseeds itself once the changes are
        // safely stored.
        $this->dataFingerprint = $this->fingerprint();
    }

    /**
     * How many sections a record may have and still open with all of them unfolded.
     * A page that is one block of text should not cost a click to get at.
     */
    private const SECTIONS_OPEN_UP_TO = 2;

    /**
     * Close the sections nobody has opened or closed yet, so a long page opens as a
     * list to pick from rather than as every field of every section.
     *
     * Only a section without a _closed key: toggleSection() always writes one, so a
     * stored value, false included, is somebody's choice and stays. Called when a
     * record is opened and nowhere else, which keeps a section added a moment ago open.
     */
    private function collapseUntouchedSections(): void
    {
        if (! config('leap.sections.collapsed', true)) {
            return;
        }

        foreach ($this->attributes()->where('type', 'sections') as $attribute) {
            $sections = $this->data[$attribute->name] ?? null;
            if (! is_array($sections) || count($sections) <= self::SECTIONS_OPEN_UP_TO) {
                continue;
            }
            foreach ($sections as $index => $section) {
                if (is_array($section) && ! array_key_exists('_closed', $section)) {
                    $this->data[$attribute->name][$index]['_closed'] = true;
                }
            }
        }
    }

    /**
     * Make sure all section values exist to prevent livewire errors
     *
     * @return void
     */
    public function checkSectionValues()
    {
        foreach ($this->attributes()->where('type', 'sections') as $sectionAttribute) {
            // Initialize the :add key so wire:model.live resolves correctly on first interaction
            $this->data[$sectionAttribute->name.':add'] ??= null;

            if ($this->data[$sectionAttribute->name]) {
                foreach ($this->data[$sectionAttribute->name] as $index => $section) {
                    // Make sure _name is set
                    if (empty($section['_name'])) {
                        $section['_name'] = 'Invalid section';
                        $this->data[$sectionAttribute->name][$index]['_name'] = 'Invalid section';
                    }

                    // Get all section attributes
                    $sectionAttributes = collect($sectionAttribute->sections)
                        ->where('name', $section['_name'])
                        ->first()
                        ?->attributes;

                    // Make sure all section tinymce input values exist. A translatable one
                    // binds to data.sections.N.field.en, so it starts as one empty value
                    // per locale: a key cannot be written into an empty string, neither
                    // by Livewire nor in the browser, and the text typed into a new
                    // section was lost on save while its plain inputs were kept.
                    $tinymceAttributes = collect($sectionAttributes)->where('input', 'tinymce');
                    foreach ($tinymceAttributes as $input) {
                        $empty = $input->translatable && $this->editorLocales()
                            ? array_fill_keys(array_keys($this->editorLocales()), '')
                            : '';
                        $this->data[$sectionAttribute->name][$index][$input->name] ??= $empty;
                    }

                    // Wrap legacy monolingual values in translatable section sub-fields
                    // ([field] stored as a plain string before it became translatable)
                    // into a per-locale array, so they survive editing instead of being
                    // silently overwritten. An empty string, as an earlier version of the
                    // loop above stored, becomes one empty value per locale for the same
                    // reason. Idempotent: already-wrapped arrays are skipped.
                    if ($this->editorLocales()) {
                        foreach (collect($sectionAttributes)->where('translatable', true) as $sub) {
                            $value = $this->data[$sectionAttribute->name][$index][$sub->name] ?? null;
                            if (is_string($value) && trim($value) !== '') {
                                $this->data[$sectionAttribute->name][$index][$sub->name] = [$this->defaultLocale() => $value];
                            } elseif (is_string($value)) {
                                $this->data[$sectionAttribute->name][$index][$sub->name] = array_fill_keys(array_keys($this->editorLocales()), '');
                            }
                        }
                    } elseif (! config('leap.locales')) {
                        // And the other way round. A monolingual site stores a section field
                        // as a plain string, but a per-locale array can still be sitting there:
                        // seeders ship every language, and a site that dropped back to one
                        // locale keeps what it had. Without a locale in the field's dataName
                        // the input would bind to the array itself, which a browser renders as
                        // "[object Object]" and the first keystroke replaces wholesale.
                        //
                        // HasSections does exactly this on the frontend, which is why a page
                        // renders fine while its editor does not. Only translatable sub-fields:
                        // an Attribute::json() value is an associative array too, and collapsing
                        // that would destroy it.
                        //
                        // The condition is the site's locales, not editorLocales(): that one is
                        // also false for a module whose model has no translatable columns, and
                        // collapsing there would throw away languages the site still serves.
                        // Such a module keeps the old behaviour — wrong on screen, but nothing
                        // is lost.
                        foreach (collect($sectionAttributes)->where('translatable', true) as $sub) {
                            $value = $this->data[$sectionAttribute->name][$index][$sub->name] ?? null;
                            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                                $this->data[$sectionAttribute->name][$index][$sub->name] = Leap::localize($value) ?? '';
                            }
                        }
                    }

                    // Set section titles
                    $this->data[$sectionAttribute->name][$index]['_title'] = $this->sectionTitle($this->data[$sectionAttribute->name][$index], $sectionAttributes ?? []);
                }
            }
        }
    }

    /**
     * Hide the editor
     *
     * @return void
     */
    #[On('closeEditor')]
    #[On('openImport')]
    public function close()
    {
        $this->editing = null;
        $this->sectionModal = null;
    }

    /**
     * Point a unique rule at the language it is validating.
     *
     * A translatable attribute is validated once per locale, but the rule names the
     * column plainly: "unique:pages,slug" asks the database where slug = 'over-ons',
     * and slug holds {"nl": "over-ons", "en": "about-us"}. A json object never equals
     * a string, so the rule matched nothing and every duplicate passed. Worse than a
     * missing check: HasSlug then quietly appended a -2 on save, so the editor was
     * neither warned nor given the slug they typed.
     *
     * Only the column is rewritten; the table, the ignored id and the id column all
     * keep their place.
     */
    private function localeUniqueRule(mixed $rule, string $locale): mixed
    {
        if (! is_string($rule) || ! str_starts_with($rule, 'unique:')) {
            return $rule;
        }

        $parts = explode(',', substr($rule, strlen('unique:')));

        // unique:<table>,<column>,... -- leave a rule that never named a column, and
        // one already addressing a json key, alone.
        if (($parts[1] ?? '') === '' || str_contains($parts[1], '->')) {
            return $rule;
        }

        $parts[1] .= '->'.$locale;

        return 'unique:'.implode(',', $parts);
    }

    /**
     * Custom validation messages. Used by both live validation (validateOnly) and the
     * save-time validator in isValid(), so they read the same. required_without_all backs
     * "a required translatable field must be filled in at least one locale" (see rules());
     * its default message lists the other locale fields, so name the field instead.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = ['required_without_all' => __('leap::resource.required_in_one_locale')];

        // rules() forbids the reserved "/" slug on a page that has a parent. The default not_in
        // message ("the selected value is invalid") explains nothing, so say what the rule means
        // — per slug field, and with a wildcard for the per-locale keys (data.slug.en).
        foreach (array_values($this->slugMap()) as $target) {
            $messages['data.'.$target.'.not_in'] = __('leap::resource.slug_root_only');
            $messages['data.'.$target.'.*.not_in'] = __('leap::resource.slug_root_only');
            // Laravel's own regex message says only "format is invalid", which for a
            // slug leaves the reader guessing at which character was the problem.
            $messages['data.'.$target.'.regex'] = __('leap::resource.slug_format');
            $messages['data.'.$target.'.*.regex'] = __('leap::resource.slug_format');
        }

        return $messages;
    }

    /**
     * Human labels for the validated fields, so a message names the field rather than its
     * dotted data path. Translatable fields validate per locale (data.{name}.{locale}), so
     * each locale gets its own entry, suffixed with the locale name.
     *
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        $locales = $this->editorLocales();
        $attributes = [];

        foreach ($this->attributes() as $attribute) {
            if ($locales && $this->parentModule()->hasTranslation($attribute)) {
                foreach ($locales as $locale => $name) {
                    $attributes['data.'.$attribute->name.'.'.$locale] = $attribute->label.' ('.$name.')';
                }
            } else {
                $attributes['data.'.$attribute->name] = $attribute->label;
            }
        }

        return $attributes;
    }

    /**
     * The column that scopes slug uniqueness to siblings, straight from the model (HasSlug
     * auto-detects a "parent" column and models may override it), or null when the model
     * does not use HasSlug — then slugs stay globally unique.
     */
    protected function slugSiblingColumn(): ?string
    {
        $model = $this->getModel();

        return method_exists($model, 'slugSiblingColumn') ? $model->slugSiblingColumn() : null;
    }

    /**
     * Scope a unique rule to the record's siblings by appending an extra where pair, the same
     * form ->unique(ignoreSoftDeletes: true) already uses for ",deleted_at,NULL". The value
     * comes from the data being edited, so changing the parent re-scopes the rule; a root
     * record scopes on the literal "NULL", which Laravel validates as whereNull.
     */
    protected function siblingScopedRule(mixed $rule, string $siblingColumn): mixed
    {
        if (! is_string($rule) || ! str_starts_with($rule, 'unique:')) {
            return $rule;
        }

        $value = $this->slugSiblingValue($siblingColumn);

        return $rule.','.$siblingColumn.','.($value === null || $value === '' ? 'NULL' : $value);
    }

    /**
     * The parent a slug is checked against: the one the record will be saved under.
     *
     * When the sibling column is a field of the form, a select or a foreign key, that is
     * what the form holds, which is saved and checked. A treeview parent is not written
     * from the form (see RecordDraft): a stored record keeps the parent it has, which a
     * copy takes over, and a new one starts at the root. $data could only be stale there,
     * after a drag in the index while the editor was open, or set by hand.
     */
    protected function slugSiblingValue(string $siblingColumn): mixed
    {
        $attribute = $this->attributes()->firstWhere('name', $siblingColumn);
        if ($attribute && $attribute->type !== 'tree') {
            return $this->data[$siblingColumn] ?? null;
        }

        if (! isset($this->editing) || $this->editing < 1) {
            return null;
        }

        // rules() runs on every live update, so the record is read once per request
        $this->storedSiblingValues[$this->editing] ??= ['value' => $this->getModel($this->editing)->{$siblingColumn}];

        return $this->storedSiblingValues[$this->editing]['value'];
    }

    /**
     * slugSiblingValue() per record, for one request. Protected, so Livewire neither
     * persists nor restores it.
     *
     * @var array<int, array{value: mixed}>
     */
    protected array $storedSiblingValues = [];

    /**
     * Return the validation rules from the attributes
     *
     * @param  int|null  $id  the id of the model to update or null if creating, usedto replace {id} in rules (usualy the unique rule)
     */
    public function rules(?int $id = null): array
    {
        // The Attribute class sets some placeholders in the validation rules that needs to be replaced with actual values, this array defines those replacements
        $replace = [
            '{id}' => $id,
            '{table}' => $this->getModel()->getTable(),
        ];

        $rules = [];

        // A slug is only unique among its siblings (see HasSlug), so its unique rule has to
        // be scoped the same way — otherwise validation rejects a slug the model would allow
        // under another parent.
        $siblingColumn = $this->slugSiblingColumn();
        $slugTargets = array_values($this->slugMap());

        foreach ($this->attributes() as $attribute) {
            // A readonly field is not saved (see RecordDraft::apply()), and nobody can
            // correct it in the form, so it must not be able to block a save either.
            if ($attribute->disabled) {
                continue;
            }

            $isSlug = in_array($attribute->name, $slugTargets, true);

            // Walk thru the validation rules of each attribute. A slug is checked for
            // shape whether or not the project gave it rules of its own.
            if ($attribute->validate || $isSlug) {
                // Work on a copy: the attributes are shared for the whole request (see
                // Resource::allAttributes()). Filling in {id} on the attribute itself left
                // it empty for good after a first call without an id, so a record could no
                // longer be saved with its own unique value. Appending the sibling scope
                // below would likewise pile up on every call.
                $validate = $attribute->validate;

                // Replace placeholders
                foreach ($replace as $old => $new) {
                    foreach ($validate as $key => $value) {
                        if (! is_object($value)) {
                            $validate[$key] = str_replace($old, $new ?: '', $value);
                        }
                    }
                }

                // date() and datetime() add the date rule, which fails on null: an empty
                // date field that was never required could not be saved. Required still
                // refuses null, being an implicit rule that nullable does not skip.
                if (in_array($attribute->type, ['date', 'datetime-local'], true) && ! in_array('required', $validate, true) && ! in_array('nullable', $validate, true)) {
                    array_unshift($validate, 'nullable');
                }

                if ($isSlug) {
                    $validate[] = self::SLUG_FORMAT;
                }
                if ($siblingColumn && $isSlug) {
                    $validate = array_map(fn ($rule) => $this->siblingScopedRule($rule, $siblingColumn), $validate);

                    // "/" is the reserved homepage slug (see HasSlug) and only means anything at
                    // the root: deeper in the tree it collides with its parent's own URL and the
                    // page becomes unreachable, so refuse it there.
                    if (! empty($this->slugSiblingValue($siblingColumn))) {
                        $validate[] = 'not_in:/';
                    }
                }
                // Add the validation rule — per locale for translatable fields. A "required"
                // translatable field must be filled in at least one locale, not specifically
                // the default one: the default-locale rule becomes required_without_all across
                // the other locales, and the others stay optional. So a page written in only a
                // secondary language (e.g. Dutch on a site whose first locale is English) still
                // validates, with a single error when no locale is filled at all.
                if ($this->editorLocales() && $this->parentModule()->hasTranslation($attribute)) {
                    foreach (array_keys($this->editorLocales()) as $locale) {
                        $localeRules = array_map(fn ($rule) => $this->localeUniqueRule($rule, $locale), $validate);

                        if ($locale === $this->defaultLocale()) {
                            $others = array_values(array_map(
                                fn (string $other): string => 'data.'.$attribute->name.'.'.$other,
                                array_diff(array_keys($this->editorLocales()), [$locale]),
                            ));
                            $rules['data.'.$attribute->name.'.'.$locale] = array_map(
                                fn ($rule) => $rule === 'required' && $others
                                    ? 'required_without_all:'.implode(',', $others)
                                    : $rule,
                                $localeRules,
                            );
                        } else {
                            $rules['data.'.$attribute->name.'.'.$locale] = array_map(
                                fn ($rule) => $rule === 'required' ? 'nullable' : $rule,
                                $localeRules,
                            );
                        }
                    }
                } else {
                    $rules['data.'.$attribute->name] = $validate;
                }
            }
        }

        return $rules;
    }

    /**
     * Rules that keep a choice to the choices the field offers, checked when saving.
     *
     * A select, radio, foreign, pivot or media field gets its value from the browser, and
     * $data is a public property: without these the server stored whatever came back,
     * "test" in a select of views or a title in an integer parent column. The value the
     * record already holds stays allowed, so a record whose value has since dropped out of
     * values() keeps saving until someone picks another.
     *
     * Not part of rules(): that runs on every live update, and a foreign field would
     * query its model each time. Nobody picks a value outside the list in the form, so
     * there is nothing to show while typing.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function choiceRules(): array
    {
        $stored = $this->editing > 0 ? $this->getModel($this->editing) : null;
        $rules = [];

        foreach ($this->attributes() as $attribute) {
            if ($attribute->disabled || $attribute->isAccessor || ($this->editorLocales() && $this->parentModule()->hasTranslation($attribute))) {
                continue;
            }

            $key = 'data.'.$attribute->name;

            // Not 'nullable', which would also let null past the attribute's own rules,
            // nor 'array', which refuses null: a list is checked by its items, and
            // anything else that is not empty is refused here.
            $list = function (string $attr, mixed $value, \Closure $fail): void {
                if ($value !== null && $value !== '' && ! is_array($value)) {
                    $fail(__('validation.array', ['attribute' => $attr]));
                }
            };

            if ($attribute->type === 'media') {
                $rules[$key] = [$list];
                $rules[$key.'.*'] = [Rule::exists(Media::class, 'id')];
            } elseif ($attribute->type === 'pivot') {
                $allowed = array_keys($attribute->getValues());
                if ($stored) {
                    $allowed = array_merge($allowed, $this->pivotData($attribute));
                }
                $rules[$key] = [$list];
                $rules[$key.'.*'] = [Rule::in(array_map('strval', $allowed))];
            } elseif ($attribute->type === 'foreign' || in_array($attribute->input, ['select', 'radio'], true)) {
                $allowed = array_keys($attribute->getValues());
                if ($allowed === [] && $attribute->type !== 'foreign') {
                    // A select without values() offers nothing to check against.
                    continue;
                }
                $current = $stored?->getRawOriginal($attribute->name);
                if ($current !== null) {
                    $allowed[] = $current;
                }
                // Nothing chosen is not a choice outside the list; whether it is allowed
                // is up to required. "in" compares null as ''.
                $allowed[] = '';
                $rules[$key] = [Rule::in(array_map(fn ($value) => (string) enum_value($value), $allowed))];
            }
        }

        return $rules;
    }

    /**
     * The section definitions of a sections attribute, keyed by section name.
     *
     * @return Collection<string, Section>
     */
    private function sectionDefinitions(string $attribute): Collection
    {
        $definition = $this->attributes()->firstWhere('name', $attribute);

        return collect($definition && $definition->type === 'sections' ? $definition->sections : [])->keyBy('name');
    }

    /**
     * The keys of the sections of an attribute, in the order they are shown.
     *
     * @return list<int|string>
     */
    private function sectionOrder(string $attribute): array
    {
        return array_keys(collect($this->data[$attribute] ?? [])->sortBy('_sort')->all());
    }

    /**
     * Store the sections of an attribute in the given order, renumbering _sort.
     *
     * @param  list<int|string>  $order
     */
    private function applySectionOrder(string $attribute, array $order): void
    {
        $sorted = [];
        foreach ($order as $sort => $key) {
            $sorted[$key] = $this->data[$attribute][$key];
            $sorted[$key]['_sort'] = $sort;
        }

        $this->data[$attribute] = $sorted;
    }

    /**
     * How the list of sections is laid out: which rows are dividers, which group a
     * row belongs to, and which rows are folded away with their group.
     *
     * A divider (Section::divider()) starts a group that runs to the next divider.
     * Sections before the first divider belong to no group. In display order, so the
     * view can walk it and the sorting below can count the rows the browser sees.
     *
     * @return array<int|string, array{divider: bool, group: int|string|null, hidden: bool, members: int}>
     */
    public function sectionLayout(string $attribute): array
    {
        $definitions = $this->sectionDefinitions($attribute);
        $layout = [];
        $group = null;

        foreach ($this->sectionOrder($attribute) as $index) {
            $section = $this->data[$attribute][$index];

            if ($definitions->get($section['_name'] ?? '')?->divider) {
                $group = $index;
                $layout[$index] = ['divider' => true, 'group' => null, 'hidden' => false, 'members' => 0];

                continue;
            }

            $layout[$index] = [
                'divider' => false,
                'group' => $group,
                'hidden' => $group !== null && ! empty($this->data[$attribute][$group]['_folded']),
                'members' => 0,
            ];
            if ($group !== null) {
                $layout[$group]['members']++;
            }
        }

        return $layout;
    }

    /**
     * Unfold the group a section sits in, so a section that was just added to or
     * dropped into a folded group does not vanish from under the pointer.
     */
    private function revealSection(string $attribute, int|string $index): void
    {
        $group = $this->sectionLayout($attribute)[$index]['group'] ?? null;

        if ($group !== null && ! empty($this->data[$attribute][$group]['_folded'])) {
            $this->data[$attribute][$group]['_folded'] = false;
        }
    }

    /**
     * Write down how each section is shown right now, for the ones that have no
     * stored state yet.
     *
     * Called before the list grows. A record with one or two sections shows them open
     * without saying so anywhere; once a third is added it would count as a long list
     * the next time it is opened, and the two that were being worked on would close.
     */
    private function settleSectionState(string $attribute): void
    {
        foreach ($this->data[$attribute] ?? [] as $index => $section) {
            if (is_array($section)) {
                $this->data[$attribute][$index]['_closed'] ??= false;
            }
        }
    }

    /**
     * Move a section to a different position in the list
     *
     * The position is the one the browser reports: counted over the rows that are
     * shown, the moved row left out. A folded group is one row there and many
     * sections here, so the position is translated to the section the row was dropped
     * in front of. A folded divider takes its group along; an open one moves alone,
     * which is how a section is moved from one group to the next.
     *
     * @return void
     */
    public function sortSection(string $attribute, ?int $index, int $position)
    {
        // Make sure index is not null to prevent error when json content doesn't have index keys
        $index ??= 0;

        $layout = $this->sectionLayout($attribute);
        if (! isset($layout[$index])) {
            return;
        }

        // What moves: the section, and its group with it when that is folded away
        $block = [$index];
        $withGroup = $layout[$index]['divider'] && ! empty($this->data[$attribute][$index]['_folded']);
        if ($withGroup) {
            foreach ($layout as $key => $row) {
                if ($row['group'] === $index) {
                    $block[] = $key;
                }
            }
        }

        $rest = array_values(array_filter(array_keys($layout), fn ($key) => ! in_array($key, $block, true)));
        $visible = array_values(array_filter($rest, fn ($key) => ! $layout[$key]['hidden']));

        // The row it was dropped in front of, or the end of the list
        $before = $visible[$position] ?? null;
        $at = $before === null ? count($rest) : (int) array_search($before, $rest, true);
        array_splice($rest, $at, 0, $block);

        $this->applySectionOrder($attribute, $rest);

        if (! $layout[$index]['divider']) {
            $this->revealSection($attribute, $index);
        } elseif ($withGroup && $this->sectionLayout($attribute)[$index]['members'] > count($block) - 1) {
            // A folded group dropped among the sections of another group takes the ones
            // below it in: they are its own now, and would vanish from the list folded.
            $this->data[$attribute][$index]['_folded'] = false;
        }

        $this->setRandomSortSeed();
    }

    /**
     * Open or close a section
     *
     * @return void
     */
    public function toggleSection(string $field, string $index)
    {
        $this->data[$field][$index]['_closed'] = ! ($this->data[$field][$index]['_closed'] ?? false);
    }

    /**
     * Fold the group under a divider away, or bring it back.
     */
    public function toggleSectionGroup(string $field, int $index): void
    {
        if (isset($this->data[$field][$index])) {
            $this->data[$field][$index]['_folded'] = empty($this->data[$field][$index]['_folded']);
        }
    }

    /**
     * Open or close all sections
     *
     * @param  bool  $closed  true to close all sections, false to open all sections
     * @return void
     */
    public function toggleAllSections(string $field, bool $closed)
    {
        foreach ($this->data[$field] as $index => $section) {
            $this->data[$field][$index]['_closed'] = $closed;

            // "Open everything" means everything: a section in a folded group would
            // otherwise be open and still not on screen.
            if (! $closed && ! empty($section['_folded'])) {
                $this->data[$field][$index]['_folded'] = false;
            }
        }
    }

    /**
     * Determine if a field has open sections
     */
    public function hasOpenSection(string $field): bool
    {
        foreach ($this->data[$field] ?? [] as $index => $section) {
            if (empty($section['_closed'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if a field has closed sections
     */
    public function hasClosedSection(string $field): bool
    {
        foreach ($this->data[$field] ?? [] as $index => $section) {
            if (! empty($section['_closed'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove a section
     *
     * @return void
     */
    public function removeSection(string $field, string $index)
    {
        unset($this->data[$field][$index]);

        // Delete section media from data
        $prefix = $field.'.'.$index.'.';
        foreach ($this->data as $key => $value) {
            if (str_starts_with($key, $prefix)) {
                unset($this->data[$key]);
                $this->mediaUpdated[$key] = $key;
            }
        }

        $this->setRandomSortSeed();
    }

    /**
     * Add a new section from the select below the list
     *
     * @return void
     */
    public function addSection(string $field, string $name)
    {
        // data.{attribute}:add
        $attribute = substr($field, 5, -4);

        $this->insertSection($attribute, $name);

        // Reset the :add field, also when nothing was added: the select opens on an
        // empty placeholder option, and a section name the module no longer declares
        // arrives here just the same.
        $this->data[$attribute.':add'] = null;
    }

    /**
     * Put a section into the list at its place and return its key, or null when
     * the section was not added.
     *
     * @param  array<string, mixed>  $section  The section, without _sort
     * @param  int|null  $before  The key of the section it goes in front of, null for the end
     */
    private function placeSection(string $attribute, array $section, ?int $before): int|string|null
    {
        $this->settleSectionState($attribute);

        $order = $this->sectionOrder($attribute);

        $this->data[$attribute][] = $section;
        $new = array_key_last($this->data[$attribute]);

        $at = $before === null ? false : array_search($before, $order, true);
        array_splice($order, $at === false ? count($order) : $at, 0, [$new]);

        $this->applySectionOrder($attribute, $order);
        $this->revealSection($attribute, $new);

        return $new;
    }

    /**
     * Add a new section: at the end, or in front of or right after another one.
     *
     * In front of is what Insert on a row asks for: on the first row that is the top of
     * the list, and on a divider it is the end of the group above it. After is there
     * for a caller that has a section and wants the next place: after a divider is the
     * first section of its group, after the last section of a group is still inside it.
     *
     * @param  string  $attribute  The sections attribute, e.g. "sections"
     * @param  string  $name  The name of the section to add, as the module declares it
     * @param  int|null  $at  The key of the section it is placed beside, null for the end
     * @param  bool  $after  True to put it after that section, false to put it in front
     */
    public function insertSection(string $attribute, string $name, ?int $at = null, bool $after = false): void
    {
        $definition = $this->sectionDefinitions($attribute)->get($name);
        if (! $definition) {
            return;
        }

        // After a section is in front of the next one, hidden ones counted: after a
        // folded divider is the first place in its group, which unfolds to show it.
        $before = $at;
        if ($after && $at !== null) {
            $order = $this->sectionOrder($attribute);
            $position = array_search($at, $order, true);
            $before = $position === false ? null : ($order[$position + 1] ?? null);
        }

        // Open, and said so: this is the section about to be filled in
        $section = ['_name' => $name, '_closed' => false];

        // Add default values
        foreach (collect($definition->attributes)->where('default') as $default) {
            $section[$default->name] = $default->default;
        }

        // How the list was before, for Cancel to put back: placing the section numbers
        // every _sort again, and the form would count that as a change.
        $sorts = array_map(fn ($section) => is_array($section) ? ($section['_sort'] ?? null) : null, $this->data[$attribute] ?? []);
        $flags = $this->mediaUpdated;

        $new = $this->placeSection($attribute, $section, $before);

        $this->checkSectionValues();

        // A new section is there to be filled in. Cancel takes it away again.
        if ($new !== null && $this->sectionsInModal($attribute)) {
            $this->openSectionModal($attribute, $new, true, $sorts, $flags);
        }
    }

    /**
     * Add a copy of a section right below it, with the media it has.
     */
    public function duplicateSection(string $field, int $index): void
    {
        if (! isset($this->data[$field][$index]) || ! $this->sectionDefinitions($field)->has($this->data[$field][$index]['_name'] ?? '')) {
            return;
        }

        $order = $this->sectionOrder($field);
        $next = $order[array_search($index, $order, true) + 1] ?? null;

        // A divider is copied as a new, empty group after its own. Right below it the
        // copy would take over every section of the group, and leave the original empty.
        $layout = $this->sectionLayout($field);
        if ($layout[$index]['divider'] ?? false) {
            $next = null;
            foreach (array_slice($order, array_search($index, $order, true) + 1) as $key) {
                if ($layout[$key]['divider']) {
                    $next = $key;
                    break;
                }
            }
        }

        $copy = $this->data[$field][$index];
        $copy['_closed'] = false;
        unset($copy['_folded']);

        $new = $this->placeSection($field, $copy, $next);

        // Media of a section lives beside it in the form, as {field}.{index}.{name}
        $prefix = $field.'.'.$index.'.';
        foreach ($this->data as $key => $value) {
            if (is_string($key) && str_starts_with($key, $prefix)) {
                $target = $field.'.'.$new.'.'.substr($key, strlen($prefix));
                $this->data[$target] = $value;
                $this->mediaUpdated[$target] = $target;
            }
        }

        $this->checkSectionValues();
        $this->setRandomSortSeed();
    }

    /**
     * Whether the sections of an attribute are edited in a modal rather than in the list.
     */
    public function sectionsInModal(string $attribute): bool
    {
        $definition = $this->attributes()->firstWhere('name', $attribute);

        if (! $definition || $definition->type !== 'sections') {
            return false;
        }

        return $definition->sectionsModal ?? (bool) config('leap.sections.modal', false);
    }

    /**
     * Whether a field belongs to the section that is open in the modal.
     *
     * Rich text in the list waits for a click before it starts TinyMCE, because a page
     * of thirty sections would otherwise start dozens of editors. The modal shows one
     * section, so its rich text can open straight away.
     */
    public function inSectionModal(string $dataName): bool
    {
        if (! $this->sectionModal) {
            return false;
        }

        return str_starts_with($dataName, 'data.'.$this->sectionModal['attribute'].'.'.$this->sectionModal['index'].'.');
    }

    /**
     * Open a section in the modal: from a click on its row in modal mode, and from its
     * Edit button otherwise.
     */
    public function editSection(string $field, int $index): void
    {
        $this->openSectionModal($field, $index, false);
    }

    /**
     * Open a section in the modal, remembering how it was so Cancel can put it back.
     *
     * @param  bool  $new  Whether the section was added a moment ago: Cancel removes it
     * @param  array<int|string, mixed>  $sorts  For a new one, the _sort of the others from before it was placed
     * @param  array<string, string>|null  $flags  For a new one, the media flags from before it was placed
     */
    private function openSectionModal(string $field, int|string $index, bool $new, array $sorts = [], ?array $flags = null): void
    {
        // Any sections attribute: without modal mode the list has an Edit button for it.
        // What modal mode decides is what a click on the row does.
        if ($this->attributes()->firstWhere('name', $field)?->type !== 'sections' || ! is_array($this->data[$field][$index] ?? null)) {
            return;
        }

        $this->sectionModal = [
            'attribute' => $field,
            'index' => $index,
            'new' => $new,
            'section' => $this->data[$field][$index],
            'media' => $this->sectionMedia($field, $index),
            // What syncMedia() was going to write when the modal opened. The whole set:
            // the modal covers the form, so nothing else can change it meanwhile.
            'flags' => $flags ?? $this->mediaUpdated,
            'sorts' => $sorts,
        ];
    }

    /**
     * The media of one section, which lives beside it in the form as {field}.{index}.{name}.
     *
     * @return array<string, mixed>
     */
    private function sectionMedia(string $field, int|string $index): array
    {
        $prefix = $field.'.'.$index.'.';

        return array_filter($this->data, fn ($key): bool => is_string($key) && str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Close the modal and keep what was changed in it. It is in the form now, and is
     * stored with the record.
     */
    public function closeSection(): void
    {
        $this->sectionModal = null;
    }

    /**
     * Close the modal and put the section back the way it was when it opened, or take it
     * away again when it was added in the modal.
     */
    public function cancelSection(): void
    {
        $modal = $this->sectionModal;
        $this->sectionModal = null;

        if (! $modal || ! isset($this->data[$modal['attribute']][$modal['index']])) {
            return;
        }

        $field = $modal['attribute'];
        $index = $modal['index'];

        if ($modal['new']) {
            $this->removeSection($field, (string) $index);

            // The list as it was before the section was placed
            foreach ($modal['sorts'] as $key => $sort) {
                if (isset($this->data[$field][$key]) && is_array($this->data[$field][$key])) {
                    $this->data[$field][$key]['_sort'] = $sort;
                    if ($sort === null) {
                        unset($this->data[$field][$key]['_sort']);
                    }
                }
            }
            $this->mediaUpdated = $modal['flags'];

            return;
        }

        $this->data[$field][$index] = $modal['section'];
        foreach (array_keys($this->sectionMedia($field, $index)) as $key) {
            unset($this->data[$key]);
        }
        foreach ($modal['media'] as $key => $value) {
            $this->data[$key] = $value;
        }
        // And the flags for syncMedia() as they were: media picked and put back again is
        // no change to save, and would rewrite its rows and say it was updated.
        $this->mediaUpdated = $modal['flags'];

        // A rich-text field keeps its own copy of the value in the browser
        $this->setRandomSortSeed();
    }

    /**
     * Save the record from the modal, and close it.
     *
     * The whole record, as the Save button above the form does: a section on its own is
     * not something that can be stored. When validation fails the exception leaves the
     * modal open, with the errors beside the fields.
     */
    public function saveSection(): void
    {
        $this->save();

        $this->sectionModal = null;
    }

    /**
     * The fields marked sectionTitle() of a section, joined, in the language the editor
     * shows: what is stored as _title, and the first choice for its summary.
     *
     * @param  array<string, mixed>  $content  The section as it is in the form
     * @param  iterable<Attribute>  $attributes  The fields its definition declares
     */
    private function sectionTitle(array $content, iterable $attributes): string
    {
        return collect($attributes)
            ->where('sectionTitle', true)
            ->map(function (Attribute $title) use ($content): string {
                // Translatable section fields are stored per locale; use the active one for the label
                $value = Leap::localize($content[$title->name] ?? '', $this->activeLocale) ?? '';

                // A number is a title too: a seeder or an import may store 2024 as one
                return is_string($value) || is_int($value) || is_float($value) ? strip_tags((string) $value) : '';
            })
            ->filter()
            ->implode(' - ');
    }

    /**
     * One line that says what a collapsed section holds.
     *
     * The fields marked sectionTitle() when the module has any, and otherwise the first
     * text in it, so six sections of the same kind can be told apart without opening
     * them. Worked out when the list is drawn and kept out of the form: it follows from
     * the content, and storing it would make it one more thing to keep in step.
     *
     * @param  array<string, mixed>  $content  The section as it is stored
     */
    public function sectionSummary(array $content, ?Section $section): string
    {
        // From the fields themselves, not the stored _title: that one is only worked out
        // when the record opens, and would show the title from before it was changed.
        $summary = $section ? $this->sectionTitle($content, $section->attributes) : '';

        if (trim($summary) === '') {
            foreach ($section?->textAttributes() ?? [] as $attribute) {
                // A per-locale value is read in the language the editor is showing,
                // whether or not this field is edited per locale on this site.
                $value = Leap::localize($content[$attribute->name] ?? null, $this->activeLocale ?: null);
                if ((is_string($value) || is_int($value) || is_float($value)) && trim(strip_tags((string) $value)) !== '') {
                    $summary = (string) $value;
                    break;
                }
            }
        }

        // A space before every tag, or "<h2>Head</h2><p>Text</p>" reads as "HeadText"
        $summary = html_entity_decode(strip_tags(str_replace('<', ' <', $summary)), ENT_QUOTES | ENT_HTML5);

        // Longer than a row usually is: the list cuts it to the width it has
        return Str::limit(Str::squish(str_replace("\u{A0}", ' ', $summary)), 160);
    }

    /**
     * The first image of each section, to show beside a collapsed one.
     *
     * One query for the whole list: this runs on every render of the editor, and a
     * page of thirty sections is exactly where it matters.
     *
     * @return array<int|string, Media>
     */
    public function sectionThumbnails(string $attribute): array
    {
        $definitions = $this->sectionDefinitions($attribute);

        $first = [];
        foreach ($this->data[$attribute] ?? [] as $index => $section) {
            foreach ($definitions->get($section['_name'] ?? '')->attributes ?? [] as $sub) {
                $ids = $sub->type === 'media' ? ($this->data[$attribute.'.'.$index.'.'.$sub->name] ?? null) : null;
                if (is_array($ids) && $ids) {
                    $first[$index] = reset($ids);
                    break;
                }
            }
        }

        if (! $first) {
            return [];
        }

        $media = Media::find(array_values(array_unique($first)))->keyBy('id');

        $thumbnails = [];
        foreach ($first as $index => $id) {
            if ($media->get($id)?->isImage()) {
                $thumbnails[$index] = $media->get($id);
            }
        }

        return $thumbnails;
    }

    /**
     * The address of the thumbnail beside a collapsed section.
     *
     * The smallest width of leap.images when images are resized, rather than the file
     * itself: a page of thirty sections with a photo each would load every one in full
     * for a picture of 36 pixels. Without resizing, or for a file that cannot be
     * resized, the panel's own download address, which also serves a private disk.
     */
    public function sectionThumbnailUrl(Media $media): string
    {
        $widths = config('leap.images.widths') ?: [];

        if (config('leap.images.enabled') && $media->isBitmap() && $widths) {
            return $media->url(min($widths)) ?? $media->downloadUrl;
        }

        return $media->downloadUrl;
    }

    /**
     * @param  Section|null  $section  The section this field belongs to, needed to resolve
     *                                 a showIf() trigger to a sibling field
     */
    /**
     * The stored value of one section field, for the input to render.
     *
     * The counterpart of what editor.blade.php does for a top level field: a
     * translatable one is stored per locale and the input wants the one being edited.
     *
     * @param  array<string, mixed>  $sectionContent  The section block as it is stored
     */
    public function sectionValue(array $sectionContent, Attribute $sectionAttribute): mixed
    {
        $value = $sectionContent[$sectionAttribute->name] ?? null;

        if (is_array($value) && $sectionAttribute->translatable && $this->editorLocales()) {
            return $value[$this->activeLocale ?: $this->defaultLocale()] ?? null;
        }

        return $value;
    }

    public function sectionAttribute(Attribute $sectionAttribute, string $name, int $index, $sectionName, ?Section $section = null): Attribute
    {
        $newAttribute = clone $sectionAttribute;

        // Carried on the clone so the label can hide itself. The wrapper this replaces
        // sat between the fieldset and its fields, which is where the form's own layout
        // expects them — a hidden field left a gap where its row used to be.
        if ($section && $sectionAttribute->showIf) {
            $newAttribute->showIfExpression = $this->showIf($section, $sectionAttribute, $name, $index);
        }

        // Translatable section fields are edited per locale: data.{name}.{index}.{field}.{locale}
        $translatable = $sectionAttribute->translatable && $this->editorLocales();
        $locale = $this->activeLocale ?: $this->defaultLocale();
        $newAttribute->dataName = 'data.'.$name.'.'.$index.'.'.$sectionAttribute->name.($translatable ? '.'.$locale : '');
        $newAttribute->name = $name.'.'.$index.'.'.$sectionAttribute->name;
        $newAttribute->sectionName = $sectionName;
        $newAttribute->currentLocale = $translatable ? $locale : null;

        return $newAttribute;
    }

    /**
     * The x-show expression for a section attribute that only appears while another field
     * of the same section is filled (showIf).
     *
     * The trigger has to be read at the locale the editor is showing when it happens to
     * be translatable. Such a field is stored per locale — {"nl": "", "en": ""} — and in
     * JavaScript an object is always truthy, so pointing at the field itself made the
     * dependent one appear the moment the trigger was touched in any language and never
     * go away again, not even after clearing it.
     *
     * @param  Section  $section  The section the trigger lives in, to find it by name
     */
    public function showIf(Section $section, Attribute $sectionAttribute, string $name, int $index): string
    {
        $path = "\$wire.data['{$name}'][{$index}]['{$sectionAttribute->showIf}']";

        $trigger = collect($section->attributes)->firstWhere('name', $sectionAttribute->showIf);

        if (! ($trigger?->translatable) || ! $this->editorLocales()) {
            return $path;
        }

        // Optional chaining: the key is absent until the field is first written to.
        return $path."?.['".($this->activeLocale ?: $this->defaultLocale())."']";
    }

    public function updated($field, $value)
    {
        // Check if :add field is used, if so add section
        if (str_ends_with($field, ':add')) {
            $this->addSection($field, $value);

            return;
        }

        $name = substr($field, 5);
        $attribute = $this->attributes()->firstWhere('name', $name)
            // Translatable fields bind to data.{name}.{locale}; strip the locale to find the attribute
            ?? ($this->editorLocales() ? $this->attributes()->firstWhere('name', Str::beforeLast($name, '.')) : null);

        // Update slug placeholder if this field feeds a slug target. For a translatable
        // source Livewire may hand us the whole per-locale array rather than the active
        // locale's string, so narrow it down before slugifying (as refreshSlugPlaceholders
        // does) — otherwise Str::slug() throws "Array to string conversion".
        $slugMap = $this->slugMap();
        if ($attribute && isset($slugMap[$attribute->name])) {
            $slugValue = is_array($value) ? ($value[$this->activeLocale] ?? '') : $value;
            $this->placeholder[$slugMap[$attribute->name]] = Str::slug($slugValue);
        }

        // Let a slug follow its title (silently while fresh, or as an inline suggestion)
        // and track hand edits to the slug itself.
        $this->syncSlugOnUpdate($name);

        // Only validate if there are actual rules
        if ($this->rules()) {
            $this->validateOnly($field);
        }
    }

    /**
     * Map of slug relationships as [sourceAttribute => slugTargetAttribute].
     *
     * Gathered from both slugify() (declared on the source field, pointing to the
     * slug field) and slugFrom() (declared on the slug field, pointing back to the
     * source field), so both conventions drive the same placeholder logic.
     *
     * @return array<string, string>
     */
    protected function slugMap(): array
    {
        $map = [];
        foreach ($this->attributes() as $attribute) {
            if ($attribute->slugify) {
                $map[$attribute->name] = $attribute->slugify;
            }
            if ($attribute->slugFrom) {
                $map[$attribute->slugFrom] = $attribute->name;
            }
        }

        return $map;
    }

    /**
     * Recompute placeholders for all slug targets from their source values,
     * honouring the active locale for translatable source fields.
     */
    protected function refreshSlugPlaceholders(): void
    {
        foreach ($this->slugMap() as $source => $target) {
            $value = $this->data[$source] ?? '';
            if (is_array($value)) {
                $value = $value[$this->activeLocale] ?? '';
            }
            $this->placeholder[$target] = Str::slug($value);
        }
    }

    /**
     * The locales the editor edits, or [''] for a monolingual editor (a single, locale-less
     * slot). Lets the slug helpers treat both the same way.
     *
     * @return array<int, string>
     */
    protected function slugLocales(): array
    {
        return array_keys($this->editorLocales()) ?: [''];
    }

    /**
     * Read a (title or slug) field's value for a locale as a string. Locale '' is the
     * monolingual, non-nested slot.
     */
    protected function slugFieldValue(string $name, string $locale): string
    {
        $value = $locale === '' ? ($this->data[$name] ?? '') : ($this->data[$name][$locale] ?? '');

        return is_array($value) ? '' : (string) $value;
    }

    /**
     * Write a slug field's value for a locale, respecting the monolingual ('') slot.
     */
    protected function setSlugFieldValue(string $name, string $locale, string $value): void
    {
        if ($locale === '') {
            $this->data[$name] = $value;
        } else {
            $this->data[$name][$locale] = $value;
        }
    }

    /**
     * Initialise the slug-follow state for the record just loaded into the editor: whether
     * each slug is a deliberate hand edit (differs from its title's slug) and whether the
     * record is still within the silent-follow window (leap.slug_follow_minutes after
     * creation; a brand-new record with no created_at counts as fresh, 0 disables it).
     */
    protected function initSlugState(Model $model): void
    {
        $this->slugSuggestion = [];
        $this->slugCustomized = [];

        $minutes = (int) config('leap.slug_follow_minutes', 60);
        $this->slugFresh = $minutes > 0
            && (! ($createdAt = $model->getAttribute($model->getCreatedAtColumn())) || $createdAt->gt(now()->subMinutes($minutes)));

        foreach ($this->slugMap() as $source => $target) {
            foreach ($this->slugLocales() as $locale) {
                $slug = $this->slugFieldValue($target, $locale);
                $title = $this->slugFieldValue($source, $locale);
                $this->slugCustomized[$target][$locale] = $slug !== '' && $slug !== Str::slug($title);
            }
        }
    }

    /**
     * React to a field change: when a title (slug source) changes, either let the slug follow
     * silently (unedited and still fresh) or offer an inline suggestion; when the slug itself
     * changes, record whether it is now a deliberate hand edit.
     *
     * @param  string  $name  the data key that changed, e.g. "title" or "title.nl"
     */
    protected function syncSlugOnUpdate(string $name): void
    {
        $map = $this->slugMap();
        if (! $map) {
            return;
        }

        // Split "title.nl" into base + locale (monolingual stays "title" with locale '').
        $locale = '';
        $base = $name;
        if ($this->editorLocales() && str_contains($name, '.')) {
            $locale = Str::afterLast($name, '.');
            $base = Str::beforeLast($name, '.');
        }

        // The slug itself changed: is it still just the title's slug, or a hand edit?
        if ($source = array_search($base, $map, true)) {
            $slug = $this->slugFieldValue($base, $locale);
            $title = $this->slugFieldValue($source, $locale);
            $this->slugCustomized[$base][$locale] = $slug !== '' && $slug !== Str::slug($title);
            unset($this->slugSuggestion[$base][$locale]);

            return;
        }

        // A title (slug source) changed: reconcile its slug target.
        if (isset($map[$base])) {
            $target = $map[$base];
            $new = Str::slug($this->slugFieldValue($base, $locale));
            $current = $this->slugFieldValue($target, $locale);

            // Empty slug: leave it (new record / deliberately blank; placeholder previews it,
            // HasSlug derives on save).
            if ($current === '') {
                return;
            }

            if (empty($this->slugCustomized[$target][$locale]) && $this->slugFresh) {
                // Unedited and still fresh: follow the title silently.
                $this->setSlugFieldValue($target, $locale, $new);
                unset($this->slugSuggestion[$target][$locale]);
            } elseif ($new !== '' && $new !== $current) {
                // Edited by hand, or past the window: offer it, never overwrite.
                $this->slugSuggestion[$target][$locale] = $new;
            } else {
                unset($this->slugSuggestion[$target][$locale]);
            }
        }
    }

    /**
     * The pending slug suggestion for a target/locale, or null. The label component calls this
     * (guarded by method_exists) to render the inline prompt only when there is one.
     */
    public function slugSuggestionFor(string $target, string $locale = ''): ?string
    {
        return $this->slugSuggestion[$target][$locale] ?? null;
    }

    /**
     * Accept a pending slug suggestion: fill the slug with the title's slug and let it follow
     * silently again (it now matches the title, so it is no longer a hand edit).
     */
    public function applySlugSuggestion(string $target, string $locale = ''): void
    {
        $suggestion = $this->slugSuggestion[$target][$locale] ?? null;
        if ($suggestion === null) {
            return;
        }

        $this->setSlugFieldValue($target, $locale, $suggestion);
        unset($this->slugSuggestion[$target][$locale]);
        $this->slugCustomized[$target][$locale] = false;
    }

    /**
     * Dismiss a pending slug suggestion, keeping the deliberate slug as it is.
     */
    public function dismissSlugSuggestion(string $target, string $locale = ''): void
    {
        unset($this->slugSuggestion[$target][$locale]);
    }

    /**
     * When the active locale tab changes, refresh slug placeholders to that locale.
     */
    public function updatedActiveLocale()
    {
        // The browser sets this property, and it ends up in data paths (data.{name}.{locale})
        // and in the JavaScript of several inputs. Only a configured locale is accepted.
        if (! array_key_exists($this->activeLocale, $this->editorLocales())) {
            $this->activeLocale = $this->editorLocales() ? $this->defaultLocale() : '';
        }

        $this->refreshSlugPlaceholders();

        // Section titles (shown when a section is collapsed) are built from
        // sectionTitle fields, which follow the active locale too
        $this->checkSectionValues();
    }

    /**
     * Check if the data is valid, if not show validation error and toasts
     *
     * @param  int|null  $id  the id of the model to update or null if creating, passed to the rules method to replace {id} in rules (usualy the unique rule)
     */
    public function isValid(?int $id = null): bool
    {
        // Replace empty values with placeholders if present in temporary variable
        $data = $this->data;
        foreach ($this->placeholder as $name => $placeholder) {
            if (empty($data[$name])) {
                $data[$name] = $placeholder;
            }
        }

        $validator = Validator::make(['data' => $data], array_merge_recursive($this->rules($id), $this->choiceRules()), $this->messages(), $this->validationAttributes());
        if ($validator->fails()) {
            $this->toastValidationErrors($validator);
            // Show validation errors
            $validator->validate();

            return false;
        } else {
            // Validation passed so use data from temporary variable
            $this->data = $data;
            $this->resetValidation();

            return true;
        }
    }

    private function updateAttributes(Model &$model, ?Model $stored = null)
    {
        // Shared with the preview controller, which fills a model the same way without
        // saving it. One implementation, so a preview cannot show something saving
        // would not have produced.
        RecordDraft::apply($model, $this->attributes(), $this->data, stored: $stored);
    }

    public function syncMedia(Model $model)
    {
        $attributes = array_values(array_unique($this->mediaUpdated));
        if (! $attributes) {
            return;
        }

        // The ids come from $data, which the browser can set: only media that exist
        // are attached, in the order given. That covers the fields of sections too,
        // which choiceRules() does not reach ({field}.{index}.{name}).
        $ids = [];
        foreach ($attributes as $attribute) {
            $ids[] = is_array($this->data[$attribute] ?? null) ? array_values(array_filter($this->data[$attribute], 'is_numeric')) : [];
        }
        // One lookup for every field, not one per field: a copy flags them all
        $wanted = array_values(array_unique(array_map('intval', array_merge(...$ids))));
        $existing = $wanted ? array_flip(array_map('intval', Media::whereIn('id', $wanted)->pluck('id')->all())) : [];

        // The timestamps create() would set, once for every row of this save
        $mediable = new Mediable;
        $now = $mediable->freshTimestampString();

        $rows = [];
        foreach ($attributes as $index => $attribute) {
            $sort = 0;
            foreach ($ids[$index] as $media_id) {
                if (isset($existing[(int) $media_id])) {
                    $rows[] = [
                        'media_id' => (int) $media_id,
                        'mediable_type' => $model::class,
                        'mediable_id' => $model->getKey(),
                        'mediable_attribute' => $attribute,
                        'sort' => $sort++,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        // One delete and one insert for all fields, not a query per file: a gallery of 19
        // photos was 19 inserts. Mediable has no events, so skipping create() loses
        // nothing. Together, so a failure halfway does not leave a field without media.
        // In blocks, so a copy of a long page stays under the placeholder limit.
        $mediable->getConnection()->transaction(function () use ($model, $attributes, $rows) {
            Mediable::where('mediable_type', $model::class)->where('mediable_id', $model->getKey())->whereIn('mediable_attribute', $attributes)->delete();

            foreach (array_chunk($rows, 1000) as $chunk) {
                Mediable::insert($chunk);
            }
        });

        $this->mediaUpdated = [];
    }

    public function syncPivot(Model $model)
    {
        foreach ($this->attributes()->where('type', 'pivot') as $attribute) {
            $model->{$attribute->name}()->sync($this->data[$attribute->name]);
        }
    }

    /**
     * Save or create the edited model
     *
     * @return void
     */
    public function save()
    {
        Leap::validatePermission($this->editing == self::CREATE_NEW ? 'create' : 'update');

        if ($this->isValid($this->editing)) {
            // Get current model with data
            $model = $this->getModel($this->editing);

            // _title from what the sections hold now, not from when the record opened
            $this->checkSectionValues();

            $this->updateAttributes($model);

            // Collect the three dirty sets once: pivotIsDirty() queries the database,
            // so calling it per check would cost a round-trip each time.
            $dirty = $model->getDirty();
            $pivotDirty = $this->pivotIsDirty();

            // Sections that were only opened, closed or folded are not a change to the
            // record. They are kept apart here: stored along with a real change, or on
            // their own below, without the record saying it was updated.
            $viewOnly = $this->editing == self::CREATE_NEW ? [] : $this->sectionViewChanges($model, $dirty);
            $dirty = array_diff_key($dirty, $viewOnly);

            // Check if anything changed
            if ($dirty || $this->mediaUpdated || $pivotDirty) {
                if ($this->editing == self::CREATE_NEW) {
                    $model->save();
                    $this->syncMedia($model);
                    $this->syncPivot($model);

                    $this->log('create', ['id' => $model->getKey()]);
                    $this->dispatch('toast', $model[$this->parentModule()->indexAttributes()->first()->name].' ('.$model->getKey().') '.__('leap::resource.created'))->to(Toasts::class);
                    $this->dispatch('updateIndex', $model->exists ? $model->getKey() : null);
                    $this->editing = $model->getKey();
                } else {
                    $updated = count($dirty) + count($this->mediaUpdated) + count($pivotDirty);
                    if ($updated > 3) {
                        $this->dispatch('toast', $updated.' '.__('leap::resource.columns').' '.__('leap::resource.updated'))->to(Toasts::class);
                    } else {
                        foreach (array_merge($dirty, $this->mediaUpdated, $pivotDirty) as $attribute => $value) {
                            $this->dispatch('toast', ucfirst($this->parentModule()->validationAttributes()['data.'.explode('.', $attribute)[0]]).' '.__('leap::resource.updated'))->to(Toasts::class);
                        }
                    }
                    $model->save();
                    $this->syncMedia($model);
                    $this->syncPivot($model);

                    $this->log('update', ['id' => $this->editing]);
                    $this->dispatch('updateIndex', $model->exists ? $model->getKey() : null);
                }
                if ($model->exists) {
                    // Force reload of editor data
                    $this->openEditor($model->getKey());
                } else {
                    // Saving took the record away. A row that exists to be dealt with can
                    // do that — the missing address that becomes a redirect is one — and
                    // reopening it would ask the database for something that is gone, so
                    // the editor closes on a record that answered its own question.
                    //
                    // The index is told to select nothing, above. That matters beyond the
                    // highlight: selectedRow is the ?id in the address bar, and a stale
                    // one reopens the record that is gone on the next load of the page.
                    $this->close();
                }
            } else {
                if ($viewOnly) {
                    // Remember how the list was left, and nothing else: no updated_at,
                    // no model events, no log entry. An observer that clears a cache or
                    // pings a search index has nothing to react to.
                    $timestamps = $model->timestamps;
                    $model->timestamps = false;
                    // touch: false, or a parent in $touches gets a new updated_at
                    $model->saveQuietly(['touch' => false]);
                    $model->timestamps = $timestamps;
                }
                $this->dispatch('toast-alert', __('leap::resource.no_changes'))->to(Toasts::class);
            }

            // Let lazy rich-text fields drop back to their rendered-HTML preview,
            // whether or not there were changes to save
            $this->dispatch('leap-editor-saved');
        }
    }

    /**
     * Clone the edited model as a new model
     *
     * @return void
     */
    public function clone()
    {
        Leap::validatePermission('create');

        if ($this->isValid()) {
            // Create new model
            $model = $this->getModel();
            $original = $this->editing > 0 ? $this->getModel($this->editing) : null;

            $this->updateAttributes($model, $original);

            // The form does not write the parent of a treeview row (see RecordDraft), so
            // a copy is put next to the record it copies, the way it always landed.
            if ($original && $tree = $this->parentModule()->treeview()) {
                $model->{$tree->name} = $original->{$tree->name};
            }

            $model->save();

            // Set media updated to all possible media attributes to force syncing all media
            $this->mediaUpdated = $this->attributes()->where('type', 'media')->pluck('name')->toArray();
            // Do the same for all media attributes of sections
            foreach ($this->attributes()->where('type', 'sections') as $sectionAttribute) {
                if ($this->data[$sectionAttribute->name]) {
                    foreach ($this->data[$sectionAttribute->name] as $index => $section) {
                        if (isset($section['_name'])) {
                            // The code below needs some improvements for readability
                            foreach (collect(collect($sectionAttribute->sections)->where('name', $section['_name'])->first()?->attributes)->where('input', 'media') as $input) {
                                $this->mediaUpdated[] = $sectionAttribute->name.'.'.$index.'.'.$input->name;
                            }
                        }
                    }
                }
            }

            $this->syncMedia($model);
            $this->syncPivot($model);

            $this->log('create', ['clone' => $this->editing.' -> '.$model->getKey()]);
            // Force reload of editor data
            $this->openEditor($model->getKey());
            $this->dispatch('toast', $model[$this->parentModule()->indexAttributes()->first()->name].' ('.$model->getKey().') '.__('leap::resource.created'))->to(Toasts::class);
            $this->dispatch('updateIndex', $model->getKey());
        }
    }

    /**
     * Delete the model being edited
     *
     * @return void
     */
    public function delete()
    {
        Leap::validatePermission('delete');
        $model = $this->getModel($this->editing);
        $title = $model[$this->parentModule()->indexAttributes()->first()->name];
        $this->dispatch('toast', $title.' ('.$model->getKey().') '.__('leap::resource.deleted'))->to(Toasts::class);
        // The title goes along: once the record is gone, the id alone says nothing,
        // and a deleted user's own log entries no longer point at them either.
        $this->log('delete', ['id' => $this->editing, 'title' => $title]);
        $model->delete();
        $this->editing = null;
        $this->dispatch('updateIndex');
    }

    /**
     * Add the selected files from the file browser to the attribute value
     *
     * @param  array<int, mixed>  $files  From the browser, so not necessarily strings
     * @return void
     */
    #[On('selectBrowsedFiles')]
    public function selectBrowsedFiles(string $attribute, array $files)
    {
        if (! $this->editsAttribute($attribute) || ! is_string($this->data[$attribute] ?? '')) {
            return;
        }

        abort_unless(Leap::canBrowseFiles(), 403);

        $files = array_filter($files, 'is_string');
        $this->data[$attribute] = trim(($this->data[$attribute] ?? '').PHP_EOL.implode(PHP_EOL, $files));
    }

    /**
     * A prompt suggestion for a media attribute, built from what the editor is
     * looking at: the record's title plus the text of the section the field belongs
     * to. Fills the generate dialog, where it can be edited before anything is sent.
     */
    public function imagePrompt(string $attribute): string
    {
        $content = array_filter([$this->recordTitle(), ...$this->sectionText($attribute)]);

        if ($content === []) {
            return '';
        }

        return __('leap::resource.image_prompt_prefix').' '.Str::limit(implode('. ', $content), 600);
    }

    /**
     * The record's own title, as the first index attribute holds it.
     */
    private function recordTitle(): string
    {
        $title = $this->parentModule()->indexAttributes()->first()?->name;

        return $title ? trim(strip_tags($this->localizedValue($this->data[$title] ?? null))) : '';
    }

    /**
     * The readable text of the section a section attribute belongs to. A section field
     * is named {field}.{index}.{name} and its data lives under the flat {field} key, so
     * the index points straight at the section's own values. Structural keys (_name,
     * _sort, …) and non-text values (media id lists, switches) drop out.
     *
     * @return list<string>
     */
    private function sectionText(string $attribute): array
    {
        $parts = explode('.', $attribute);

        if (count($parts) < 3) {
            return [];
        }

        $text = [];
        foreach ($this->data[$parts[0]][$parts[1]] ?? [] as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            if ($value = trim(strip_tags($this->localizedValue($value)))) {
                $text[] = $value;
            }
        }

        return $text;
    }

    /**
     * A field value as plain text, resolving a translatable field to the locale the
     * editor is showing. Anything that is not text (a media id list, a switch) yields
     * an empty string.
     */
    private function localizedValue(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value[$this->activeLocale] ?? $value[$this->defaultLocale()] ?? null;
        }

        return is_string($value) ? $value : '';
    }

    /**
     * Accept a generated image: store it in the module's folder, describe it, and
     * attach it to the attribute the same way picking a file from the browser does.
     * Saving stays the editor's own Save button.
     */
    public function useGeneratedImage(string $attribute, string $token): void
    {
        if (! $media = $this->acceptGeneratedImage($token)) {
            return;
        }

        $this->mediaUpdated[$attribute] = $attribute;
        $this->data[$attribute] = [...(array) ($this->data[$attribute] ?? []), $media->id];
    }

    /**
     * Add the selected media files from the file browser to the mediable attribute
     *
     * @param  array<int, mixed>  $files  File names, resolved to Media below. From the browser, so not necessarily strings
     * @return void
     */
    #[On('selectMediaFiles')]
    public function selectMediaFiles(string $attribute, array $files)
    {
        if (! $this->editsAttribute($attribute)) {
            return;
        }

        // Callable without the file browser ever being open. This registers the file as
        // media, and registered media may be fetched by every role: without the check any
        // file on a private disk could be had by naming it here first.
        abort_unless(Leap::canBrowseFiles(), 403);

        $this->mediaUpdated[$attribute] = $attribute;
        foreach ($files as $file) {
            // The file browser sends paths it listed itself; anything else is skipped
            // before it reaches the disk, which refuses a path that leaves it by throwing.
            if (! is_string($file) || $file === '' || preg_match('#(^|/)\.#', $file)) {
                continue;
            }
            if ($media = Media::forFile($file)) {
                $this->data[$attribute][] = $media->id;
            }
        }
    }

    /**
     * Whether $attribute names a field of this form: one of its attributes, or a field of
     * one of its sections, which lives in $data under {field}.{index}.{name}. The media
     * and file helpers are called from the browser with the name of the field they work
     * on, and a name the form does not have would be read from $data as a key that is
     * not there.
     */
    private function editsAttribute(mixed $attribute): bool
    {
        if (! is_string($attribute)) {
            return false;
        }

        if ($this->attributes()->contains('name', $attribute)) {
            return true;
        }

        return substr_count($attribute, '.') === 2
            && $this->attributes()->where('type', 'sections')->contains('name', Str::before($attribute, '.'));
    }

    public function unselectMedia($attribute, $id)
    {
        if (! $this->editsAttribute($attribute) || ! is_array($this->data[$attribute] ?? null)) {
            return;
        }

        $this->mediaUpdated[$attribute] = $attribute;
        unset($this->data[$attribute][$id]);
        $this->data[$attribute] = array_values($this->data[$attribute]);
    }

    public function unselectFile($attribute, $id)
    {
        if (! $this->editsAttribute($attribute) || ! is_string($this->data[$attribute] ?? null)) {
            return;
        }

        $data = explode(PHP_EOL, $this->data[$attribute]);
        unset($data[$id]);
        $this->data[$attribute] = implode(PHP_EOL, $data);
    }

    public function sortData($attribute, $old, $new)
    {
        if (! $this->editsAttribute($attribute) || ! is_int($old) || ! is_int($new) || ! isset($this->data[$attribute])) {
            return;
        }

        if (is_array($this->data[$attribute])) {
            $out = array_splice($this->data[$attribute], $old, 1);
            array_splice($this->data[$attribute], $new, 0, $out);
            $this->mediaUpdated[$attribute] = $attribute;
        } else {
            $data = explode(PHP_EOL, $this->data[$attribute]);
            $out = array_splice($data, $old, 1);
            array_splice($data, $new, 0, $out);
            $this->data[$attribute] = implode(PHP_EOL, $data);
        }
    }

    public function media(string $attribute): array
    {
        $media = Media::find($this->data[$attribute])->keyBy('id');

        $return = [];
        foreach ($this->data[$attribute] as $id) {
            if ($media->has($id)) {
                $return[] = $media->get($id);
            }
        }

        return $return;
    }

    public function hydrate()
    {
        // Add the parentModule to the context so we can use it during each request
        Leap::context()->setModule(Crypt::decryptString($this->parentModuleEncrypted));
    }

    public function mount()
    {
        // Encrypt the parent module class name
        $this->parentModuleEncrypted = Crypt::encryptString(Leap::context()->module());

        // Default the active locale for the multilingual editor
        if ($this->editorLocales()) {
            $this->activeLocale = $this->activeLocale ?: $this->defaultLocale();
        }

        $this->setRandomSortSeed();
    }

    public function dehydrate()
    {
        // Published as a property rather than called from the view so Alpine can watch
        // it: $wire.dirty updates on every round trip, a method call would not.
        $this->dirty = $this->isDirty();
    }

    public function render()
    {
        return view('leap::livewire.editor');
    }
}
