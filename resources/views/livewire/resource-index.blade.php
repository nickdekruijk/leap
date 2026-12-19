<ul
    class="leap-index-table @if ($this->treeview()) leap-index-treeview @endif"
    x-on:click="if ($wire.importing) $dispatch('closeImport')"
    @if ($this->sortable() && $this->treeview()) x-sort:config="{ 
        group: {name:'treeview', pull: function(a,b,c,d,e) { return sortGroup } }, 
        fallbackOnBody: true, 
        swapThreshold: .1}" 
        x-sort:group="treeview"
        x-sort.ghost="$wire.sortableDone({{ $parent ?? 0 }}, $item, $position)" @endif
    @if ($this->sortable() && !$this->treeview() && $this->orderBy === 'sort') x-sort:config="{ 
            fallbackOnBody: true, 
            swapThreshold: .1}" 
            x-sort.ghost="$wire.sortableDone(0, $item, $position)" @endif>
    @if ($depth == 0)
        <div class="leap-index-header">
            @foreach ($this->indexAttributes() as $attribute)
                <span class="leap-index-column {{ $this->orderBy === $attribute->name ? ($this->orderDesc ? 'order-desc' : 'order-asc') : '' }}">
                    <button class="button-link" wire:click="order('{{ $attribute->name }}')">{{ $attribute->labelIndex }}</button>
                    @if ($attribute->filterable)
                        <select class="leap-index-filter" wire:change="filterBy('{{ $attribute->name }}', $event.target.value)">
                            <option value="NULL">&bullet;&bullet;&bullet;</option>
                            @foreach ($this->filterData($attribute) as $value => $display)
                                <option value="{{ $value }}" @selected(isset($filters[$attribute->name]) && (string) $filters[$attribute->name] === (string) $value)>{{ $display }}</option>
                            @endforeach
                        </select>
                    @endif
                </span>
            @endforeach
        </div>
    @endif
    @foreach ($indexRows ?? $this->indexRows() as $row)
        @if ($this->showIndexGroups && !$this->treeview() && $this->indexGroupable() && ($char = $this->indexGroupChar($row)) && (empty($last) || $last !== $char))
            <div class="leap-index-row leap-index-group">
                @foreach ($this->indexAttributes() as $attribute)
                    <span class="leap-index-column">{{ $attribute->name == $this->orderBy ? ($last = $char) : '' }}</span>
                @endforeach
            </div>
        @endif
        <li @if ($this->sortable()) x-on:mouseover="sortGroup = false" x-sort:item="{{ $row['id'] }}" @endif wire:key="row-{{ $row['id'] }}">
            <div x-on:click="selectedRow == {{ $row['id'] }} ? true : $store.leapEditor.confirmLeave({{ Js::from(__('leap::resource.unsaved_warning')) }}).then(ok => { if (ok) $dispatch('openEditor',{id:(selectedRow={{ $row['id'] }})}) })" x-bind:class="selectedRow == {{ $row['id'] }} ? 'leap-index-row-selected' : ''" class="leap-index-row{{ $this->active && !$row[$this->active] ? ' leap-index-row-inactive' : '' }}" data-depth="{{ $depth }}">
                @foreach ($this->indexAttributes() as $attribute)
                    <span class="leap-index-column">
                        @if ($loop->first)
                            @if ($this->treeview())
                                <span class="leap-index-sort-handle" :class="sortGroup ? 'leap-index-sort-handle-group' : ''" x-on:mouseover.stop="sortGroup = true">@svg('fas-arrows-alt', 'svg-icon')</span>
                            @endif
                            <button class="button-link">
                        @endif
                        @if ($attribute->type == 'checkbox')
                            <span class="leap-row-checkbox leap-row-checkbox-{{ $row[$attribute->name] ? 'checked' : 'unchecked' }}"></span>
                        @elseif ($attribute->input == 'select' || $attribute->input == 'radio')
                            {{ $attribute->valueLabel($row->{$attribute->name}) }}
                        @elseif (count($parts = explode('->', $attribute->name)) == 2)
                            {{ $row->{$parts[0]}[$parts[1]] }}
                        @elseif ($loop->first)
                            @php([$recordName, $recordLocale] = $this->recordName($row))
                            {{ $attribute->indexValue($recordName) }}
                            @if ($recordLocale)
                                <span class="leap-index-locale" title="{{ config('leap.locales')[$recordLocale] ?? $recordLocale }}">{{ strtoupper($recordLocale) }}</span>
                            @endif
                        @else
                            {{ $attribute->indexValue($row->{$attribute->name}) }}
                        @endif
                        @if ($loop->first)
                            </button>
                        @endif
                    </span>
                @endforeach
            </div>
            @if ($this->treeview())
                @include('leap::livewire.resource-index', ['indexRows' => $this->indexRows($row['id']), 'parent' => $row['id'], 'depth' => $depth + 1])
            @endif
        </li>
    @endforeach
</ul>
