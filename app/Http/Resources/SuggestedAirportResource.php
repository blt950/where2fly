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
            'scoreCount' => $this->score_count !== null ? (int) $this->score_count : null,
        ]);
    }
}
