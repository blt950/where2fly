<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class SuggestedAirportResource extends AirportResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'airtime' => $this->airtime,
            'distanceNm' => $this->distance,
            'isAirforcebase' => $this->w2f_airforcebase,
            'hasAirlineService' => $this->w2f_scheduled_service,
            'forecastSource' => $this->forecast_source,
            'scoreCount' => $this->score_count !== null ? round((float) $this->score_count, 2) : null,
        ]);
    }
}
