<?php

namespace App\Http\Resources;

use App\View\ScoreIconData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AirportResource extends JsonResource
{
    protected string $bookingsLabel = 'Bookings';

    /** @var list<string> Reasons whose icon renders highlighted (the search's required scores) */
    protected array $highlightedReasons = [];

    public function withBookingsLabel(string $label): static
    {
        $this->bookingsLabel = $label;

        return $this;
    }

    public function withHighlighted(array $reasons): static
    {
        $this->highlightedReasons = $reasons;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $metar = $this->metar?->metar;
        if ($metar !== null && ! app()->isProduction()) {
            $metar = 'TEST-DATA ' . $metar;
        }

        $displayScores = $this->displayScores();

        return [
            'name' => $this->name,
            'icao' => $this->icao,
            'iata' => $this->iata_code ?: null,
            'continent' => $this->continent,
            'country' => $this->iso_country,
            'region' => $this->iso_region,
            'lat' => $this->coordinates?->latitude,
            'lon' => $this->coordinates?->longitude,
            'type' => $this->type,
            'elevationFt' => $this->elevation_ft,
            'metar' => $metar,
            'taf' => optional($this->taf)->raw_text,
            'longestRwyFt' => $this->longestRunway(),
            'rank' => $this->whenHas('rank'),
            'scores' => $displayScores->map(fn ($s) => [
                'reason' => $s->reason,
                'data' => $s->data,
                'source' => $s->source,
                'valid_from' => $s->valid_from,
                'valid_to' => $s->valid_to,
            ]),
            'scoreIcons' => $displayScores->map(fn ($s) => (new ScoreIconData(
                $s,
                $this->resource,
                in_array($s->reason, $this->highlightedReasons, true),
                $this->bookingsLabel,
            ))->toArray())->values(),
        ];
    }
}
