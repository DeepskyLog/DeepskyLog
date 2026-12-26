<?php

// PowerGrid 7.5 added texts it only has in English.
it('translates the new texts of PowerGrid next to those of the package', function (string $locale) {
    app()->setLocale($locale);

    foreach (['selection.select_all', 'selection.clear', 'buttons_macros.confirm.cancel'] as $key) {
        expect(__("livewire-powergrid::datatable.$key"))->not->toBe(__("livewire-powergrid::datatable.$key", [], 'en'));
    }

    expect(__('livewire-powergrid::datatable.buttons_macros.confirm.message'))->not->toStartWith('livewire-powergrid::');
})->with(['nl', 'fr', 'de', 'es', 'sv']);
