<?php

namespace App\Livewire;

use App\Models\FilterMake;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

final class AdminFilterTable extends PowerGridComponent
{
    public string $tableName = 'admin-filter-table';

    public function setUp(): array
    {
        $this->withoutPersist();

        $this->showCheckBox();

        return [
            PowerGrid::header()
                ->showSearchInput(),
            PowerGrid::footer()
                ->showPerPage()
                ->showRecordCount(),
        ];
    }

    public function datasource(): Builder
    {
        return FilterMake::query()->withCount('filters');
    }

    public function relationSearch(): array
    {
        return [];
    }

    public function fields(): PowerGridFields
    {
        return PowerGrid::fields()
            ->add('id')
            ->add('name')
            ->add('created_at')
            ->add('number_of_filters', function ($filter_make) {
                return $filter_make->filters_count;
            });
    }

    public function columns(): array
    {
        return [
            Column::make('Id', 'id')
                ->sortable(),
            Column::make(__('Name'), 'name')
                ->sortable()
                ->searchable(),

            Column::make(__('Created at'), 'created_at')
                ->sortable()
                ->searchable(),

            Column::make(__('Number of filters'), 'number_of_filters')
                ->sortable()
                ->sortUsing(fn ($query, string $direction) => $query->orderBy('filters_count', $direction)),

            Column::action(__('Action')),
        ];
    }

    public function filters(): array
    {
        return [
        ];
    }

    #[On('edit')]
    public function edit($rowId): void
    {
        $this->redirect('/admin/filter_make/'.$rowId.'/edit');
    }

    public function actions(FilterMake $row): array
    {
        return [
            Button::add('edit')
                ->slot(__('Edit'))
                ->id()
                ->class('pg-btn-white dark:ring-pg-primary-600 dark:border-pg-primary-600 dark:hover:bg-pg-primary-700 dark:ring-offset-pg-primary-800 dark:text-pg-primary-300 dark:bg-pg-primary-700')
                ->dispatch('edit', ['rowId' => $row->id]),
        ];
    }
}
