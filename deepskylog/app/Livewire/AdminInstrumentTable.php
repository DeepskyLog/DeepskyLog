<?php

namespace App\Livewire;

use App\Models\InstrumentMake;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use PowerComponents\LivewirePowerGrid\Button;
use PowerComponents\LivewirePowerGrid\Column;
use PowerComponents\LivewirePowerGrid\Facades\PowerGrid;
use PowerComponents\LivewirePowerGrid\PowerGridComponent;
use PowerComponents\LivewirePowerGrid\PowerGridFields;

final class AdminInstrumentTable extends PowerGridComponent
{
    public string $tableName = 'admin-instrument-table-y9kk9a-table';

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
        return InstrumentMake::query()->withCount('instruments');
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
            ->add('number_of_instruments', function ($instrument_make) {
                return $instrument_make->instruments_count;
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
            Column::make(__('Number of instruments'), 'number_of_instruments')
                ->sortable()
                ->sortUsing(fn ($query, string $direction) => $query->orderBy('instruments_count', $direction)),
            Column::make(__('Created at'), 'created_at')
                ->sortable()
                ->searchable(),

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
        $this->redirect('/admin/instrument_make/'.$rowId.'/edit');
    }

    public function actions(InstrumentMake $row): array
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
