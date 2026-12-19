<?php

namespace NickDeKruijk\Leap;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Classes\RichtextSanitizer;
use NickDeKruijk\Leap\Livewire\Toasts;
use NickDeKruijk\Leap\Models\Role;
use NickDeKruijk\Leap\Traits\ToastsValidationErrors;
use ReflectionMethod;
use Spatie\Translatable\HasTranslations;

use function Illuminate\Support\enum_value;

/**
 * Each resource defines attributes() itself. $allowImport switches on the CSV import and
 * is declared only by a resource that wants it, so it is unset otherwise.
 *
 * @method array attributes()
 *
 * @property array{columns: array<int|string, mixed>, attributes: array<int|string, mixed>} $allowImport
 */
class Resource extends Module
{
    use ToastsValidationErrors;
    use WithFileUploads;

    /**
     * The model the module corresponds to, derived from the class name when unset.
     *
     * @var class-string<Model>|null
     */
    #[Locked]
    public $model;

    /**
     * Sort the index by this attribute
     *
     * @var string|null
     */
    /**
     * Whether the editor offers "save as copy".
     *
     * A copy is meaningful for most records and meaningless for some: a second row for
     * the same missing address is a duplicate a unique column would refuse anyway. The
     * button is otherwise gated on the create permission, which a superuser has for
     * every module through all_permissions, so narrowing $default_permissions does not
     * hide it and this says so directly.
     *
     * @var bool
     */
    #[Locked]
    public $allowClone = true;

    /**
     * Translation key for the save button, when "Save" is not what pressing it means.
     *
     * A screen where saving does something specific — turning a missing address into a
     * redirect, say, after which the row is gone — is better off saying so on the
     * button than leaving the reader to find out. Null keeps leap::resource.save.
     *
     * @var string|null
     */
    #[Locked]
    public $saveLabel = null;

    #[Locked]
    public $orderBy;

    #[Locked]
    public $orderByDefault;

    /**
     * Enable descending index order
     *
     * @var bool
     */
    #[Locked]
    public $orderDesc = false;

    #[Locked]
    public $orderDescDefault;

    /**
     * The attribute that defines if a row is active or not
     *
     * When the attribute returns false the row will be shown as inactive (strikethrough) in the index.
     *
     * @var string|null
     */
    #[Locked]
    public $active = null;

    /**
     * The currently selected index row
     */
    #[Url(as: 'id', history: false)]
    public ?int $selectedRow = null;

    /**
     * When set shows the file browser
     *
     * @var array
     */
    #[Locked]
    public array|false $browse = false;

    #[Locked]
    public array|false $translatable = false;

    /**
     * Eager load model with these relationships
     *
     * @var array|string|null
     */
    #[Locked]
    public $with = null;

    /**
     * Eager load model with counts for these relationships
     *
     * @var array|string|null
     */
    #[Locked]
    public $withCount = null;

    /**
     * Active filters
     */
    #[Locked]
    public array $filters = [];

    /**
     * Return all unique values for the attribute
     *
     * A foreign or pivot filter is keyed by the id of the related record, not by the
     * text the index renders for it: a row with two pivot values renders as one joined
     * string ("Update, Announcement"), which as a filter option can never be matched by
     * a single value. Only the ids actually in use are offered, so no option can return
     * an empty index.
     *
     * A select or radio is offered by its label from values(), the way the index cell
     * shows it, in the order values() lists them. A column cast to an enum holds enum
     * objects, which cannot be an array key, so every value is read as enum_value().
     */
    #[Computed()]
    public function filterData(Attribute $attribute): array
    {
        if ($attribute->type == 'checkbox') {
            return [
                0 => __('No'),
                1 => __('Yes'),
            ];
        }

        if (in_array($attribute->type, ['foreign', 'pivot'])) {
            $used = $attribute->type == 'pivot' ? $this->pivotFilterIds($attribute) : $this->foreignFilterIds($attribute);

            return array_filter($attribute->getValues(), fn ($id) => in_array($id, $used), ARRAY_FILTER_USE_KEY);
        }

        $used = $this->rows(index: true, filtered: false, wholeTree: true)
            ->map(fn (Model $row) => enum_value($row->{$attribute->name}))
            ->unique();
        $used = $used->combine($used)->toArray();

        if (in_array($attribute->input, ['select', 'radio'], true) && $attribute->values) {
            return array_intersect_key($attribute->values, $used) + $used;
        }

        return $used;
    }

    /**
     * Return the ids of the related records that are attached to at least one row
     *
     * The pivot table of a MorphToMany is shared with the other models using it, so
     * without the morph constraint the filter would offer values from other resources.
     * Whether the row itself is active or in the current treeview branch is not taken
     * into account, one query for the whole column is worth that.
     *
     * @return array<int, mixed>
     */
    private function pivotFilterIds(Attribute $attribute): array
    {
        $model = $this->getModel();
        $relation = $model->{$attribute->name}();

        $query = DB::table($relation->getTable())->distinct();

        if ($relation instanceof MorphToMany) {
            $query->where($relation->getMorphType(), $model->getMorphClass());
        }

        return $query->pluck($relation->getRelatedPivotKeyName())->all();
    }

    /**
     * Return the foreign key values that are in use by at least one row
     *
     * @return array<int, mixed>
     */
    private function foreignFilterIds(Attribute $attribute): array
    {
        return $this->getModel()->distinct()->whereNotNull($attribute->name)->pluck($attribute->name)->all();
    }

    /**
     * If enabled shows an extra row with a index letter based on the current index ordering, not all attribute types support it
     *
     * @var bool
     */
    #[Locked]
    public $showIndexGroups = true;

    /**
     * Memoised indexGroupable() answer, keyed by the column ordered on. Protected, so
     * Livewire neither persists nor restores it: the ordering can change between
     * requests, and the answer with it.
     *
     * @var array<string, bool>
     */
    protected array $indexGroupableCache = [];

    /**
     * Memoised treeview index rows, grouped by parent id with the root rows under ''.
     * The index renders every level by asking indexRows() for the children of each
     * row, which was one query per row; now the whole tree is one query. Protected,
     * so Livewire neither persists nor restores it and it lives for one request.
     *
     * @var Collection<array-key, Collection<int, mixed>>|null
     */
    protected ?Collection $indexRowsByParent = null;

    /**
     * Whether the current ordering groups into letters at all.
     *
     * A group header is the first character of the ordered value, which only says
     * something when that value is text: a date puts every row of this century under
     * "2", an id and a counter group by their leading digit, and a select shows a
     * label while grouping by the key behind it.
     */
    public function indexGroupable(): bool
    {
        if (! $this->orderBy || ! $this->model) {
            return false;
        }

        return $this->indexGroupableCache[$this->orderBy] ??= $this->columnGroupable($this->orderBy);
    }

    /**
     * The three things that have to agree before a column groups: what the attribute
     * says it is, what it shows, and what the model holds in it.
     */
    protected function columnGroupable(string $column): bool
    {
        $attribute = $this->getAttribute($column);

        if (! $attribute || ! in_array($attribute->type, ['text', 'email'], true)) {
            return false;
        }

        // The index renders a select's label ($attribute->values[...]), not the value
        // it would group by, so the headers would spell out the keys behind it.
        if (in_array($attribute->input, ['select', 'radio'], true)) {
            return false;
        }

        // 'text' is also the default of an attribute that never said what it holds --
        // an id, a foreign key, a counter -- so the model's casts have the last word.
        // getCasts() always carries the primary key, so an id is caught for being an
        // int rather than for being called "id".
        $cast = (new $this->model)->getCasts()[$column] ?? null;

        // A translatable column is json and casts to none of these or to array; the
        // json-shaped types that are not text (sections, meta) already left above.
        return $cast === null || in_array($cast, ['string', 'array', 'json', 'object', 'collection'], true);
    }

    /**
     * Return the first letter of a value to use as the index group
     *
     * @param  Attribute|null  $attribute  Unused; the ordered column is read from $this. Kept for backwards compatibility.
     */
    public function indexGroupChar(Model $row, ?Attribute $attribute = null): string
    {
        $orderByValue = $row[$this->orderBy];
        $value = $this->hasTranslation($this->getAttribute($this->orderBy)) ? ($orderByValue[app()->getLocale()] ?? (is_array($orderByValue) ? reset($orderByValue) : $orderByValue)) : ($orderByValue ?? '');
        $char = ucfirst(mb_substr($value, 0, 1));
        $char = iconv('UTF-8', 'ASCII//TRANSLIT', $char);

        return $char;
    }

    /**
     * The livewire editor component to use
     *
     * @var string
     */
    #[Locked]
    public $editor = 'leap.editor';

    /**
     * Close the file browser
     *
     * @return void
     */
    #[On('selectBrowsedFiles')]
    #[On('selectMediaFiles')]
    #[On('tinymceBrowser')]
    public function closeBrowser()
    {
        $this->browse = false;
        $this->dispatch('recalculate-columns');
    }

    /**
     * Open or close the file browser for the file(s) or media attribute
     *
     * @param  string|null  $attribute
     * @return void
     */
    public function fileBrowser($attribute = null, $files = null, $sectionName = '')
    {
        // Closing is always allowed. Opening shows the filemanager, which would answer
        // with a 404 halfway the render; the button is not there without this permission.
        if ($attribute && ! $files) {
            Leap::validateFileBrowsing();
        }

        if ($sectionName) {
            $attributeParts = explode('.', $attribute);

            $sections = collect($this->getAttribute($attributeParts[0])->sections);
            $section = $sections->where('name', $sectionName)->first();
            $sectionAttributes = collect($section->attributes);
            $sectionAttribute = $sectionAttributes->where('name', $attributeParts[2])->first();

            $this->browse = $attribute && ! $files ? array_merge(['attribute' => $attribute], $sectionAttribute->options) : false;
        } else {
            $this->browse = $attribute && ! $files ? array_merge(['attribute' => $attribute], $this->getAttribute($attribute)->options) : false;
        }

        $this->dispatch('recalculate-columns');
    }

    /**
     * Open the browser as tinymc file picker
     *
     * @return void
     */
    public function tinymceBrowser()
    {
        Leap::validateFileBrowsing();

        $this->browse = [
            'attribute' => '_tinymce',
            'media' => false,
            'multiple' => false,
        ];
    }

    public function hasTranslation(Attribute $attribute): bool
    {
        $translatable = $this->translatable();

        return $translatable ? in_array($attribute->name, $translatable) : false;
    }

    /**
     * Whether the resolver already asked the model, so a genuinely
     * non-translatable model is not re-instantiated on every call.
     */
    private bool $translatableResolved = false;

    /**
     * The model's translatable attribute names, or false when the model is not
     * translatable. Resolved lazily from the model — callers no longer need to
     * call getModel() first to prime the $translatable property.
     */
    public function translatable(): array|false
    {
        if ($this->translatable === false && ! $this->translatableResolved) {
            $this->getModel();
            $this->translatableResolved = true;
        }

        return $this->translatable;
    }

    /**
     * What a record is called in the panel: its first index column. Written only in another
     * language than the panel's, it would be empty there, so it then comes from the first
     * of leap.locales that has it, along with that locale. The locale is null otherwise.
     *
     * @return array{0: mixed, 1: string|null}
     */
    public function recordName(Model $record): array
    {
        $attribute = $this->indexAttributes()->first();
        $name = $attribute ? $record->{$attribute->name} : null;

        if (! blank($name) || ! $attribute || ! $this->hasTranslation($attribute) || ! method_exists($record, 'getTranslations')) {
            return [$name, null];
        }

        $translations = $record->getTranslations($attribute->name);

        foreach (array_unique([...array_keys(config('leap.locales') ?? []), ...array_keys($translations)]) as $locale) {
            if (! blank($translations[$locale] ?? null)) {
                return [$translations[$locale], (string) $locale];
            }
        }

        return [$name, null];
    }

    private Attribute|false|null $sortableCache = null;

    private Attribute|false|null $treeviewCache = null;

    public function sortable(): Attribute|false
    {
        return $this->sortableCache ??= ($this->allAttributes()->where('type', 'sortable')->first() ?: false);
    }

    public function treeview(): Attribute|false
    {
        return $this->treeviewCache ??= ($this->allAttributes()->where('type', 'tree')->first() ?: false);
    }

    /**
     * Return the labels for each attribute for nice validation messages
     */
    public function validationAttributes(): array
    {
        $attributes = [];
        foreach ($this->allAttributes() as $attribute) {
            $attributes['data.'.$attribute->name] = $attribute->label;
        }

        return $attributes;
    }

    /**
     * When set to true shows the import view
     */
    #[Locked]
    public bool $importing = false;

    /**
     * CSV file to use for importing new data
     */
    public ?TemporaryUploadedFile $importCSV = null;

    /**
     * Data extracted from the CSV file for importing. Only the server reads the file, so
     * the browser has no business setting this, nor the options and counts below.
     */
    #[Locked]
    public array $importData = [];

    /**
     * Which rows to import, ticked in the browser
     */
    public array $importRows = [];

    /**
     * The attribute each column of the file goes into, chosen in the browser from
     * $importColumnOptions; importData() ignores anything else
     */
    public array $importColumns = [];

    #[Locked]
    public array $importColumnOptions = [];

    #[Locked]
    public array $importErrors = [];

    #[Locked]
    public int $importColumnCount = 0;

    /**
     * Handle the uploaded CSV file
     *
     * @return void
     */
    public function updatedImportCSV()
    {
        abort_unless($this->canImport(), 403);

        // Open the import view
        $this->importing = true;

        $this->handleImportCSV();

        // Close editor in case it was open
        $this->selectedRow = null;
        $this->dispatch('closeEditor');
    }

    public function handleImportCSV()
    {
        abort_unless($this->canImport(), 403);

        // Prepare import columns
        $this->importColumns = [];
        $this->importColumnOptions = [];
        $this->importColumnCount = 0;
        $labels = [];
        foreach ($this->allowImport['columns'] as $key => $value) {
            if (! is_string($key) && ! is_array($value)) {
                $key = $value;
            }
            $this->importColumnOptions[] = $key;
            $labels[Str::slug($this->getAttribute($key)->label)] = $key;
        }

        // Initialize attribute data
        $attributes = $this->importAttributes()->pluck('name')->toArray();
        $this->data = $this->getModel()->only($attributes);
        // Pivot attributes need to be initialized as empty arrays
        foreach ($this->importAttributes()->where('type', 'pivot') as $attribute) {
            $this->data[$attribute->name] = [];
        }
        // Set default values for attributes that have them
        foreach ($this->importAttributes()->where('default') as $attribute) {
            $this->data[$attribute->name] = $attribute->default;
        }

        // Handle CSV file
        if ($this->importCSV) {
            $handle = fopen($this->importCSV->getRealPath(), 'r');

            // Determine the delimiter by checking the first line for ; or ,
            $firstLine = fgets($handle);
            $delimiter = Str::contains($firstLine, ';') ? ';' : ',';
            rewind($handle);

            $this->importData = [];
            $this->importRows = [];
            while (($row = fgetcsv($handle, null, $delimiter)) !== false) {
                $this->importData[] = $row;
                $this->importRows[] = true;
                $this->importColumnCount = max($this->importColumnCount, count($row));
            }

            fclose($handle);

            // Reset the file input
            $this->importCSV = null;
        }

        // Determine if the first line is a header row by checking if any of the values match the allowed columns
        foreach ($this->importData[0] ?? [] as $key => $value) {
            if (isset($labels[Str::slug($value)])) {
                $this->importColumns[$key] = $labels[Str::slug($value)];
            }
            if (in_array($value, $this->importColumnOptions)) {
                $this->importColumns[$key] = $value;
            }
        }
        if (count($this->importColumns)) {
            $this->importRows[0] = false;
        }
    }

    /**
     * Keep the column choices to what the dropdown offers. The browser sets them, and the
     * import view reads them as array keys.
     */
    public function updatedImportColumns(): void
    {
        $this->importColumns = array_map(
            fn ($attribute) => is_string($attribute) && in_array($attribute, $this->importColumnOptions, true) ? $attribute : '',
            $this->importColumns,
        );
    }

    /**
     * Keep the ticked rows to true or false, for the same reason.
     */
    public function updatedImportRows(): void
    {
        $this->importRows = array_map(fn ($ticked) => (bool) $ticked, $this->importRows);
    }

    /**
     * Return the import data selected rows mapped to the selected columns
     *
     * $importRows and $importColumns are set in the browser, so a column only counts when
     * it is one of the $importColumnOptions the dropdown offers: anything else would be
     * written to the model as it is, past the validation that only knows those columns.
     */
    public function importData(): array
    {
        $data = [];
        foreach ($this->importData as $index => $row) {
            if (! ($this->importRows[$index] ?? false)) {
                continue;
            }
            $line = [];
            foreach ($this->importColumns as $key => $attribute) {
                if (is_string($attribute) && in_array($attribute, $this->importColumnOptions, true)) {
                    $line[$attribute] = $row[$key] ?? null;
                }
            }
            $data[$index] = $line;
        }

        return $data;
    }

    /**
     * The model data which can be updated by the editor
     */
    public array $data;

    public function importAttributes()
    {
        $attributes = [];
        foreach ($this->allowImport['attributes'] as $key => $value) {
            if (! is_string($key) && ! is_array($value)) {
                $key = $value;
            }
            $attributes[] = $this->getAttribute($key);
        }

        return collect($attributes);
    }

    public function import(bool $save = true)
    {
        // The import button only shows to those allowed to use it, the method has to
        // check for itself: it is called from the browser.
        abort_unless($this->canImport(), 403);

        // Reset import errors
        $this->importErrors = [];

        // Validate import attributes
        $rules = [];
        foreach ($this->importAttributes()->whereNotNull('validate') as $attribute) {
            $rules['data.'.$attribute->name] = $attribute->validate;
        }
        $validator = Validator::make(['data' => $this->data], $rules, [], $this->validationAttributes());
        if ($validator->fails()) {
            $this->toastValidationErrors($validator);
            $validator->validate();

            return false;
        }
        $this->resetValidation();

        // Determine import data validation rules
        $rules = [];
        foreach ($this->allowImport['columns'] as $key => $value) {
            if (! is_string($key) && ! is_array($value)) {
                $key = $value;
            }
            $attr = $this->getAttribute($key);
            if ($attr->validate) {
                $rules[$key] = $attr->validate;
            }
        }

        $replace = [
            '{id}' => null,
            '{table}' => $this->getModel()->getTable(),
        ];

        // Validate import data
        foreach ($this->importData() as $index => $row) {
            $rulesWithReplacements = $rules;
            foreach ($rulesWithReplacements as $attribute => $attributeRules) {
                foreach ($attributeRules as $key => $rule) {
                    foreach ($replace as $search => $replaceValue) {
                        $rulesWithReplacements[$attribute][$key] = str_replace($search, $replaceValue ?: '', $rulesWithReplacements[$attribute][$key]);
                    }
                }
            }

            $validator = Validator::make($row, $rulesWithReplacements, [], $this->validationAttributes());
            if ($validator->fails()) {
                foreach ($this->importColumns as $key => $attribute) {
                    if ($attribute && $validator->errors()->has($attribute)) {
                        $this->importErrors[$index][$attribute] = $validator->errors()->first($attribute);
                    }
                }
                foreach ($validator->errors()->all() as $messages) {
                    if (empty($this->importErrors[$index])) {
                        $this->importErrors[$index] = true;
                    }
                    $this->dispatch('toast-error', $messages)->to(Toasts::class);
                }
            }
        }

        if (count($this->importErrors) == 0) {
            $sanitizer = null;

            // Import each row
            foreach ($this->importData() as $index => $row) {
                // Create new model instance
                $model = $this->getModel();
                foreach ($row as $key => $value) {
                    // An import writes to the model itself, past RecordDraft, so rich
                    // text is filtered here the way the editor filters it there.
                    if (RichtextSanitizer::enabled() && $this->getAttribute($key)?->input === 'tinymce') {
                        $value = ($sanitizer ??= app(RichtextSanitizer::class))->filterValue($value);
                    }
                    $model->{$key} = $value;
                }
                if ($save) {
                    $model->save();
                    // Handle pivot attributes
                    foreach ($this->importAttributes()->where('type', 'pivot') as $attribute) {
                        // Ticked in the browser: only the ids the field offers
                        $offered = array_map('strval', array_keys($attribute->getValues()));
                        $ids = array_filter((array) ($this->data[$attribute->name] ?? []), fn ($id) => is_scalar($id) && in_array((string) $id, $offered, true));
                        $model->{$attribute->name}()->sync(array_values($ids));
                    }
                }
            }
            $this->dispatch('toast', __('leap::resource.imported', ['count' => count($this->importData())]))->to(Toasts::class);
        }
    }

    #[On('openImport')]
    public function openImport()
    {
        $this->importing = true;
        $this->selectedRow = null;
    }

    #[On('closeImport')]
    public function closeImport()
    {
        $this->importing = false;
    }

    public function canImport(): bool
    {
        return isset($this->allowImport) && Auth::user()->can(['leap::create', 'leap::update']);
    }

    /**
     * Move a row to a new position, and in a treeview under a new parent, after it was
     * dragged in the index.
     *
     * Called from the browser, so it checks for itself what the drag handle only shows to
     * those allowed to use it: the update permission, and a parent that is not the row
     * itself or one of its own children, which would cut that branch off from the root.
     */
    public function sortableDone(int $parent_id, int $item_id, int $position): void
    {
        Leap::validatePermission('update');

        // Check if item is valid
        $item = $this->getModel()->find($item_id);
        if (! $item) {
            $this->dispatch('toast-error', 'Item not found')->to(Toasts::class);

            return;
        }

        if ($this->treeview()) {
            if ($parent_id == 0) {
                $parent_id = null;
                $position--; // Since leap-index-header is at position 0 we need to decrease the position by 1
            } else {
                // Check if parent exists
                $parent = $this->getModel()->find($parent_id);
                if (! $parent) {
                    $this->dispatch('toast-error', 'Parent item not found')->to(Toasts::class);

                    return;
                }

                if ($this->isWithinBranch($parent, $item)) {
                    $this->dispatch('toast-error', __('leap::resource.move_into_itself'))->to(Toasts::class);

                    return;
                }
            }

            // Move item to different parent if required
            if ($parent_id != $item->{$this->treeview()->name}) {
                $item->{$this->treeview()->name} = $parent_id;
                $item->save();
            }

            $orderItems = $this->getModel()->where($this->treeview()->name, $parent_id);
        } else {
            $position--; // Since leap-index-header is at position 0 we need to decrease the position by 1
            $orderItems = $this->getModel();
        }

        // Move item to new position within parent
        foreach ($orderItems->where('id', '!=', $item_id)->orderBy($this->sortable()->name)->get(['id', $this->sortable()->name]) as $index => $row) {
            $row->{$this->sortable()->name} = $index >= $position ? $index + 1 : $index;
            $row->save();
        }
        $item->{$this->sortable()->name} = $position;
        $item->save();

        $this->dispatch('toast', __('leap::resource.moved', ['title' => $item->{$this->allAttributes()->first()->name}]))->to(Toasts::class);

        $this->dispatch('recalculate-columns');
    }

    /**
     * Whether $row is $branch itself or lies somewhere below it in the treeview.
     *
     * Walks up from $row to the root. The walk stops at a row it has already seen, so a
     * tree that is already broken somewhere above cannot keep it going.
     */
    protected function isWithinBranch(Model $row, Model $branch): bool
    {
        $column = $this->treeview()->name;
        $seen = [];

        while ($row) {
            if ($row->getKey() == $branch->getKey()) {
                return true;
            }
            if (isset($seen[$row->getKey()]) || $row->{$column} === null) {
                return false;
            }
            $seen[$row->getKey()] = true;
            $row = $this->getModel()->find($row->{$column});
        }

        return false;
    }

    /**
     * The model class: $model, or the one named after the resource.
     */
    private function modelClass(): string
    {
        return $this->model ?: 'App\\'.(is_dir(app_path('Models')) ? 'Models\\' : '').class_basename(static::class);
    }

    /**
     * A resource on the users of the panel or on its roles is for full access only, also
     * when a project wrote its own instead of extending Leap's: whoever edits those can
     * give themselves any right. A project that wants it otherwise overrides this.
     */
    public function requiresFullAccess(): bool
    {
        if (parent::requiresFullAccess()) {
            return true;
        }

        // A resource may work out its model in getModel(), as Leap's own User does. Only
        // then is it asked: the class name is enough for any other, without making a model.
        $model = (new ReflectionMethod($this, 'getModel'))->class === self::class
            ? $this->modelClass()
            : $this->getModel()::class;

        return is_a($model, Role::class, true) || is_a($model, Leap::userModel()::class, true);
    }

    /**
     * Return a model instance
     */
    public function getModel(): Model
    {
        $model = $this->modelClass();
        $model = new $model;
        $this->translatable = in_array(HasTranslations::class, class_uses($model)) ? $model->getTranslatableAttributes() : false;

        return $model;
    }

    /**
     * Return the model attributes to show in the index
     */
    public function indexAttributes(): Collection
    {
        return $this->allAttributes(true);
    }

    /**
     * The attributes() of this request, built once. A render asks for them dozens of
     * times, and a resource that fills a select from the database in attributes()
     * would run that query every time. Private, so Livewire does not keep it between
     * requests: every request starts from a fresh attributes().
     */
    private ?Collection $attributesCache = null;

    /**
     * Return all editable model attributes
     *
     * @param  bool  $index  Only return index attributes
     */
    public function allAttributes(bool $index = false): Collection
    {
        $attributes = $this->attributesCache ??= collect($this->attributes());

        return $index ? $attributes->where('index')->sortBy('index') : $attributes;
    }

    /**
     * Return the attribute details as defined by the Leap module
     *
     * @param  string  $attribute  The attribute name
     */
    public function getAttribute(string $attribute): ?Attribute
    {
        return $this->allAttributes()->where('name', $attribute)->first();
    }

    /**
     * Sort the index by this attribute
     *
     * @param  string  $attribute  The attribute name
     * @return void
     */
    public function order(string $attribute)
    {
        // Set default orderBy attribute
        $this->orderByDefault ??= $this->orderBy;
        $this->orderDescDefault ??= $this->orderDesc;

        // Only a column the index shows, the ones it offers a header for. The name comes
        // from the browser.
        $indexAttribute = $this->indexAttributes()->firstWhere('name', $attribute);
        if (! $indexAttribute) {
            return;
        }

        if ($indexAttribute->isAccessor) {
            // If attribute is an accessor restore default orderBy
            $this->orderBy = $this->orderByDefault;
            $this->orderDesc = $this->orderDescDefault;
        } elseif ($this->orderBy == $attribute && ! $this->orderDesc) {
            // If currently ascending sorted by this attribute, change to descending
            $this->orderDesc = true;
        } elseif ($this->orderBy == $attribute && $this->orderDesc) {
            // If currently descending sorted by this attribute set orderBy to null for default sorting
            $this->orderBy = null;
        } else {
            // Set new orderBy attribute
            $this->orderBy = $attribute;
            $this->orderDesc = false;
        }

        $this->dispatch('recalculate-columns');
    }

    /**
     * How a query has to address an attribute's column.
     *
     * A translatable attribute is stored as json ({"nl": "Aap", "en": "Ape"}), so a
     * query naming the column plainly gets the whole object rather than the text in
     * it: ordering compares json objects (every row sorts equal, and descending reads
     * the same as ascending) and a LIKE matches the raw json, keys included -- which
     * is why searching an index for "nl" returned every row.
     *
     * The json path is what the query builder turns into the driver's own accessor --
     * json_unquote(json_extract(..)) on MySQL, json_extract(..) on SQLite -- so this
     * stays out of writing SQL by hand.
     *
     * @param  string|null  $locale  Which language to address; the active one by default
     */
    protected function localeColumn(string $column, ?string $locale = null): string
    {
        // Already addresses a json key of its own (an attribute named "meta->author")
        if (str_contains($column, '->')) {
            return $column;
        }

        $attribute = $this->getAttribute($column);

        return $attribute && $this->hasTranslation($attribute)
            ? $column.'->'.($locale ?: app()->getLocale())
            : $column;
    }

    /**
     * Every language a translatable attribute has to be searched in, and the one
     * language a plain column has.
     *
     * The panel is one place where the site's languages sit side by side, so a title
     * is worth finding by whatever language it is written in -- being in the Dutch
     * panel is no reason to be unable to find a page by its English title.
     *
     * @return array<int, string>
     */
    protected function searchColumns(string $column): array
    {
        $attribute = $this->getAttribute($column);

        if (! $attribute || ! $this->hasTranslation($attribute) || str_contains($column, '->')) {
            return [$column];
        }

        $locales = array_keys(config('leap.locales') ?: []) ?: [app()->getLocale()];

        return array_map(fn (string $locale): string => $this->localeColumn($column, $locale), $locales);
    }

    /**
     * Return an array of all rows with the id and the index attributes
     *
     * @param  int|null  $parent_id  The parent id for the treeview
     */
    public function indexRows(?int $parent_id = null): Collection
    {
        if (! $this->treeview()) {
            return $this->rows($parent_id, true);
        }

        $this->indexRowsByParent ??= $this->rows(index: true, wholeTree: true)->groupBy($this->treeview()->name);

        return $this->indexRowsByParent->get($parent_id ?? '', new Collection);
    }

    /**
     * Return an array of all rows with the id and all attributes
     *
     * @param  int|null  $parent_id  The parent id for the treeview
     * @param  bool  $index  Only return index attributes
     * @param  bool  $filtered  Apply filters if true
     * @param  bool  $wholeTree  Return the rows of every parent in a treeview, ignoring $parent_id
     */
    public function rows(?int $parent_id = null, bool $index = false, bool $filtered = true, bool $wholeTree = false): Collection
    {
        // A query from the start. With no treeview, relations, filter, ordering or search
        // nothing below turned the model into one, and the get() further down landed on
        // the model itself: a model with a static get() of its own, like the Setting of
        // nickdekruijk/settings, then received the list of columns as its key.
        $data = $this->getModel()->newQuery();

        if ($this->treeview() && ! $wholeTree) {
            $data = $data->where($this->treeview()->name, $parent_id);
        }

        // Eager load relationships. Every pivot attribute is added on its own account:
        // the loop further down reads $row->{$attribute->name} for each row, so leaving
        // them to $with would be one query per row on every index that lists a pivot —
        // silent until a project turns on Model::preventLazyLoading(), which then throws
        // instead. The resource's own $with comes last so a constrained relation it
        // names wins over the plain one added here.
        $with = array_merge(
            $this->allAttributes($index)->where('type', 'pivot')->pluck('name')->all(),
            (array) ($this->with ?: []),
        );

        if ($with) {
            $data = $data->with($with);
        }
        // Eager load relationship counts
        if ($this->withCount) {
            $data = $data->withCount($this->withCount);
        }

        // Apply the filters that are keyed by an id on the query, the rest is applied on
        // the rendered values after they are fetched below
        $postFilters = [];
        if ($filtered) {
            foreach ($this->filters as $key => $value) {
                if (! $this->filterIsActive($value)) {
                    continue;
                }
                $attribute = $this->allAttributes($index)->where('name', $key)->first();
                if ($attribute?->type == 'pivot') {
                    $data = $data->whereHas($key, function ($query) use ($attribute, $value) {
                        $query->where($query->getModel()->getTable().'.'.$attribute->options['id_column'], $value);
                    });
                } elseif ($attribute?->type == 'foreign') {
                    $data = $data->where($key, $value);
                } else {
                    $postFilters[$key] = $value;
                }
            }
        }

        // Check if data needs to be sorted by a foreign or pivot attribute, in that case we can't use orderBy on the model but manually sort the array later
        $sortForeign = $this->orderBy && in_array($this->allAttributes($index)->where('name', $this->orderBy)->first()?->type, ['foreign', 'pivot']);

        if ($this->orderBy && ! $sortForeign) {
            if (is_array($this->orderBy)) {
                foreach ($this->orderBy as $orderBy => $desc) {
                    $data = $data->orderBy($this->localeColumn($orderBy ?: $desc), $desc == 'desc' ? 'desc' : ($this->orderDesc ? 'desc' : 'asc'));
                }
            } else {
                $data = $data->orderBy($this->localeColumn($this->orderBy), $this->orderDesc ? 'desc' : 'asc');
            }
        }

        // Apply search in the resource index
        if ($this->search && $this->canSearch() && $index) {
            $data = $data->where(function ($query) use ($index) {
                foreach ($this->allAttributes($index)->where('searchable') as $attribute) {
                    // A translatable attribute is searched per language: naming the json
                    // column plainly matches its keys, so "nl" found every row.
                    foreach ($this->searchColumns($attribute->name) as $column) {
                        $query->orWhere($column, 'like', '%'.$this->search.'%');
                    }
                }
            });
        }

        $merge = ['id'];
        if ($this->active) {
            $merge[] = $this->active;
        }
        if ($this->treeview()) {
            $merge[] = $this->treeview()->name;
        }

        // Get all index columns without accessors but including required accessor columns, the id and the treeview parent id if required
        $accessorColumns = $this->allAttributes($index)->where('isAccessor')->pluck('accessorColumns')->flatten()->unique()->toArray();
        $data = $data->get(array_merge($merge, $accessorColumns, $this->allAttributes($index)->where('isAccessor', false)->where('type', '!=', 'pivot')->pluck('name')->toArray()));

        // Replace all foreign keys with their value
        foreach ($this->allAttributes($index)->where('type', 'foreign') as $foreignAttribute) {
            $values = $foreignAttribute->getValues();
            foreach ($data as $id => $row) {
                $data[$id][$foreignAttribute->name] = $values[$row[$foreignAttribute->name]] ?? null;
            }
        }

        // Replace all attributes with -> in name with their value from the json column json_unquote(json_extract(`json`, '$."key"'))
        foreach ($this->allAttributes($index) as $attribute) {
            if (str_contains($attribute->name, '->')) {
                [$column, $key] = explode('->', $attribute->name);
                foreach ($data as $id => $row) {
                    $data[$id][$attribute->name] = $data[$id]['json_unquote(json_extract(`'.$column.'`, \'$."'.$key.'"\'))'];
                }
            }
        }

        // Replace all pivot keys with their value
        foreach ($this->allAttributes($index)->where('type', 'pivot') as $foreignAttribute) {
            $values = $foreignAttribute->getValues();
            foreach ($data as $id => $row) {
                $array_values = [];
                foreach ($row->{$foreignAttribute->name}->pluck('id')->toArray() as $value_id) {
                    $array_values[] = $values[$value_id] ?? null;
                }
                $data[$id][$foreignAttribute->name] = implode(', ', $array_values);
            }
        }

        if ($sortForeign) {
            $data = $data->sortBy($this->orderBy, SORT_NATURAL, $this->orderDesc);
        }

        foreach ($postFilters as $key => $value) {
            $data = $data->where($key, $value);
        }

        return $data;
    }

    /**
     * Whether the filter value stands for an actual filter, 'NULL' is the empty option
     */
    private function filterIsActive(mixed $value): bool
    {
        return $value != 'NULL' && ($value || $value === '0' || $value === '');
    }

    /**
     * Rerender the component when updateIndex event is triggered
     *
     * This is mostly used after updating a model.
     *
     * @return void
     */
    #[On('updateIndex')]
    public function updateIndex(?int $id = null)
    {
        $this->dispatch('recalculate-columns');
        $this->selectedRow = $id;
    }

    public function downloadCSVfile()
    {
        $data = [];
        $keys = [];
        foreach ($this->rows(wholeTree: true)->toArray() as $row) {
            $line = [];
            foreach ($this->allAttributes() as $attribute) {
                if (is_array($row[$attribute->name] ?? null)) {
                    foreach ($row[$attribute->name] as $key => $value) {
                        if (isset($line[$key])) {
                            $keys[$attribute->name.'.'.$key] = 'value';
                            $line[$attribute->name.'.'.$key] = $value;
                        } else {
                            $keys[$key] = 'value';
                            $line[$key] = $value;
                        }
                    }
                } elseif (! $attribute->isAccessor) {
                    $keys[$attribute->name] = $attribute->type;
                    $line[$attribute->name] = $row[$attribute->name] ?? null;
                }
            }
            $data[] = $line;
        }

        // Reorder keys and values
        foreach ($data as $id => $row) {
            $data[$id] = [];
            foreach ($keys as $key => $type) {
                if (is_array($row[$key] ?? null)) {
                    $data[$id][$key] = implode(', ', $row[$key]);
                } else {
                    $data[$id][$key] = $row[$key] ?? null;
                }
            }
        }

        $filename = Str::slug($this->title).'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($data, $keys) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, array_keys($keys), escape: '');
            foreach ($data as $line) {
                // A cell starting with = + - @ or a tab/CR is a formula to Excel, and
                // self-registered users write these cells; a leading quote keeps it text.
                fputcsv($handle, array_map(fn ($cell) => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell, $line), escape: '');
            }
            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Search the resource index
     */
    public ?string $search = null;

    /**
     * Determine if there are searchable attributes
     */
    public function canSearch(): bool
    {
        return $this->allAttributes()->where('searchable')->count() > 0;
    }

    /**
     * When search input is updated update index
     *
     * @return void
     */
    public function updatedSearch(string $search)
    {
        if ($search == '') {
            $this->search = null;
        }
        $this->dispatch('recalculate-columns');
    }

    /**
     * Filter the index on a column. Only a column the index shows as filterable, with a
     * single value: both come from the browser.
     */
    public function filterBy($attribute, $value)
    {
        if (! is_string($attribute) || ! $this->indexAttributes()->where('filterable')->contains('name', $attribute)) {
            return;
        }
        if ($value !== null && ! is_scalar($value)) {
            return;
        }

        $this->filters[$attribute] = $value;
    }

    /**
     * Extra buttons to add to editor toolbar just before the cancel/close button.
     * Override in a resource and return entries shaped like:
     * ['label' => 'Opslaan', 'icon' => 'fas-save', 'livewire' => 'ComponentName', 'action' => 'method']
     *
     * @return array<int, array{label: string, icon: string, livewire: string, action: string}>
     */
    public function editorButtons()
    {
        return [];
    }

    public function render()
    {
        $this->log('read');

        /** @disregard P1013 Undefined method intelephense error */
        return view('leap::livewire.resource')->layout('leap::layouts.app');
    }
}
