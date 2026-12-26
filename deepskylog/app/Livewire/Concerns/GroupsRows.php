<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Lets the observer group the rows of a PowerGrid table under collapsible
 * headers, one per value of a column (the type of an instrument, the country
 * of a location), with the "Group by" select above the table
 * (partials.group-rows). The choice is kept per table in
 * user_preferences. The table gives its columns in groupColumns() and adds
 * ->includeViewOnTop('partials.group-rows') to its header.
 */
trait GroupsRows
{
    /** A table with fewer rows does not offer it. */
    public static int $minRowsToGroup = 5;

    /** @return array<string, string> the title per field of the columns to group on */
    abstract public function groupColumns(): array;

    public function mountGroupsRows(): void
    {
        $value = DB::table('user_preferences')
            ->where('user_id', Auth::id())
            ->where('key', $this->groupPreference())
            ->value('value');

        $this->groupBy = $this->offersGrouping() && array_key_exists((string) $value, $this->groupColumns()) ? $value : '';
    }

    /**
     * The choice of the select: a field of groupColumns(), else no groups.
     * Loads the page again, as PowerGrid makes the groups collapsible only
     * when the page loads: after an update they did not collapse, and rows
     * that were collapsed stayed hidden.
     */
    public function groupRows(string $field): void
    {
        DB::table('user_preferences')->upsert(
            [['user_id' => Auth::id(), 'key' => $this->groupPreference(), 'value' => array_key_exists($field, $this->groupColumns()) ? $field : '', 'created_at' => now(), 'updated_at' => now()]],
            ['user_id', 'key'],
            ['value', 'updated_at']
        );

        $this->skipRender();
        $this->js('window.location.reload()');
    }

    public function offersGrouping(): bool
    {
        // All the observer's rows, not only those FiltersActive shows, so the groups stay when few are active
        return $this->datasource()->getModel()->newQuery()->where('user_id', Auth::id())->count() >= self::$minRowsToGroup;
    }

    /** The fields are escaped for the cells; the group header escapes its label itself. */
    public function groupLabel(object $row): string
    {
        return html_entity_decode(parent::groupLabel($row), ENT_QUOTES | ENT_HTML5);
    }

    private function groupPreference(): string
    {
        return 'group_rows:'.$this->tableName;
    }
}
