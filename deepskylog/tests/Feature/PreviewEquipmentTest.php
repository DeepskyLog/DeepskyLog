<?php

use App\Livewire\Concerns\KeepsOwnPreviewEquipment;
use App\Livewire\NearbyObjectsTable;
use App\Livewire\SearchResultsTable;
use Database\Factories\InstrumentFactory;
use App\Models\User;
use Livewire\Attributes\Locked;

it('keeps only the observer\'s own preview equipment', function () {
    $me = User::factory()->create();
    $other = User::factory()->create();
    $mine = InstrumentFactory::new()->create(['user_id' => $me->id, 'observer' => $me->username]);
    $theirs = InstrumentFactory::new()->create(['user_id' => $other->id, 'observer' => $other->username]);

    $table = new class
    {
        use KeepsOwnPreviewEquipment;

        public ?int $previewInstrumentId = null;

        public ?int $previewEyepieceId = null;

        public ?int $previewLensId = null;

        public function keep(): void
        {
            $this->keepOwnPreviewEquipment();
        }
    };

    $this->actingAs($me);
    $table->previewInstrumentId = $mine->id;
    $table->keep();
    expect($table->previewInstrumentId)->toBe($mine->id);

    $table->previewInstrumentId = $theirs->id;
    $table->previewEyepieceId = 999999;
    $table->keep();
    expect($table->previewInstrumentId)->toBeNull()
        ->and($table->previewEyepieceId)->toBeNull();
});

it('does not let the browser set the preview equipment of the tables', function (string $class) {
    foreach (['previewInstrumentId', 'previewEyepieceId', 'previewLensId'] as $property) {
        expect((new ReflectionProperty($class, $property))->getAttributes(Locked::class))->not->toBeEmpty();
    }
})->with([[NearbyObjectsTable::class], [SearchResultsTable::class]]);
