<?php

namespace App\Http\Resources;

use App\Helpers\MapHelper;
use Illuminate\Http\Request;

class AirportDetailResource extends AirportResource
{
    public function toArray(Request $request): array
    {
        $notableAirport = $this->notableAirport;
        $notableTags = $this->notableAirportTags;

        return array_merge(parent::toArray($request), [
            'runways' => $this->runways()->usable()->orderByDesc('length_ft')->get()->map(fn ($runway) => [
                'leIdent' => $runway->le_ident,
                'heIdent' => $runway->he_ident,
                'lengthFt' => $runway->length_ft,
                'widthFt' => $runway->width_ft,
                'surface' => $runway->surface,
                'lighted' => $runway->lighted,
            ])->values(),
            'notable' => $notableAirport && $notableTags->count() > 0 ? [
                'description' => $notableAirport->description,
                'source' => $notableAirport->source_url,
                'tags' => MapHelper::getNotableCategories($notableTags->pluck('category')),
            ] : null,
        ]);
    }
}
