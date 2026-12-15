<?php

namespace App\Livewire\Concerns;

use App\Models\Eyepiece;
use App\Models\Instrument;
use App\Models\Lens;
use Illuminate\Support\Facades\Auth;

/**
 * The preview equipment of a table of objects ($previewInstrumentId,
 * $previewEyepieceId, $previewLensId) comes from the browser: only the
 * logged-in observer's own equipment is kept, so nobody queues contrast
 * reserve work for the instruments of others.
 */
trait KeepsOwnPreviewEquipment
{
    protected function keepOwnPreviewEquipment(): void
    {
        $userId = Auth::id();
        $own = fn (string $model, ?int $id): ?int => $id !== null && $userId !== null
            && $model::whereKey($id)->where('user_id', $userId)->exists() ? $id : null;

        $this->previewInstrumentId = $own(Instrument::class, $this->previewInstrumentId);
        $this->previewEyepieceId = $own(Eyepiece::class, $this->previewEyepieceId);
        $this->previewLensId = $own(Lens::class, $this->previewLensId);
    }
}
