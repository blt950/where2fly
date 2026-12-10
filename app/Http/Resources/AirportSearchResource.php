<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AirportSearchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'icao' => $this->icao,
            'iata' => $this->iata_code ?: null,
            'name' => $this->name,
            'country' => $this->iso_country,
            'lat' => $this->coordinates?->latitude,
            'lon' => $this->coordinates?->longitude,
            'type' => $this->type,
        ];
    }
}
