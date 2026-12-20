<?php

namespace App\Support;

use App\Models\VAPNonConformity;

/** Non-conformities opened from another record, recognised by its reference in their text. */
class RelatedNonConformities
{
    /** @return list<array<string, mixed>> */
    public function mentioning(int $labId, ?string $reference): array
    {
        if (blank($reference)) {
            return [];
        }

        return VAPNonConformity::query()->where('lab_id', $labId)
            ->where('description', 'like', '%'.addcslashes($reference, '\\%_').'%')
            ->latest('id')->limit(10)->get(['id', 'nc_number', 'title', 'status', 'verified_at'])
            ->map(fn (VAPNonConformity $record): array => [...$record->only(['id', 'nc_number', 'title', 'status']), 'is_verified' => $record->verified_at !== null])->all();
    }
}
