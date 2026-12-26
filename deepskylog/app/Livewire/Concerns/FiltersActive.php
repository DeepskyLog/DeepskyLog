<?php

namespace App\Livewire\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Lets the observer show only the active or only the inactive rows of a table
 * of equipment or locations, with the "Show" select above the table
 * (partials.table-choices). The choice is kept per table in user_preferences.
 * The table passes the query of its datasource() through whereActive().
 * Not a filter of PowerGrid: its filter row is part of the table, where it
 * collapses with the Active column on a narrow screen.
 */
trait FiltersActive
{
    /** 'active', 'inactive' or '' for all rows */
    public string $activeFilter = '';

    public function mountFiltersActive(): void
    {
        $value = DB::table('user_preferences')
            ->where('user_id', Auth::id())
            ->where('key', $this->activePreference())
            ->value('value');

        $this->activeFilter = $this->validActiveFilter((string) $value);
    }

    /** The choice of the select. Loads the page again, for the groups (see GroupsRows::groupRows()). */
    public function filterActive(string $value): void
    {
        DB::table('user_preferences')->upsert(
            [['user_id' => Auth::id(), 'key' => $this->activePreference(), 'value' => $this->validActiveFilter($value), 'created_at' => now(), 'updated_at' => now()]],
            ['user_id', 'key'],
            ['value', 'updated_at']
        );

        $this->skipRender();
        $this->js('window.location.reload()');
    }

    protected function whereActive(Builder $query): Builder
    {
        return match ($this->activeFilter) {
            'active' => $query->where($query->qualifyColumn('active'), true),
            'inactive' => $query->where($query->qualifyColumn('active'), false),
            default => $query,
        };
    }

    private function validActiveFilter(string $value): string
    {
        return in_array($value, ['active', 'inactive'], true) ? $value : '';
    }

    private function activePreference(): string
    {
        return 'active_filter:'.$this->tableName;
    }
}
