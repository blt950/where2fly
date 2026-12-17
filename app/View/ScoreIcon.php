<?php

namespace App\View;

use App\Models\Airport;
use App\Models\AirportScore;
use Illuminate\Support\Collection;

/**
 * A score icon's data (tooltip lines, uncertainty, facility dots), decided once in PHP;
 * React renders it through ui/ScoreIcon.jsx and decides nothing itself.
 */
class ScoreIcon
{
    public array $scoreType;

    /** Pre-escaped tooltip lines — section headers carry markup */
    public array $tooltipLines;

    public bool $probabilityBadge;

    /** Uncertain forecast (TEMPO/PROB) — the whole icon renders faded */
    public bool $uncertain;

    public Collection $facilityDots;

    public function __construct(
        public AirportScore $score,
        public ?Airport $airport = null,
        public string $bookingsLabel = 'Bookings',
    ) {
        $data = new ScoreIconData($score, $airport, bookingsLabel: $bookingsLabel);

        $this->scoreType = $data->scoreType;
        $this->probabilityBadge = $data->hasProbabilityBadge();
        $this->uncertain = $data->uncertain();
        $this->facilityDots = $data->facilities;
        $this->tooltipLines = self::tooltipHtml($data->sections);
    }

    /**
     * Flattens the structured sections into the tooltip's HTML lines, a
     * titled section opening with a bold header.
     */
    private static function tooltipHtml(array $sections): array
    {
        $lines = [];
        foreach ($sections as $section) {
            if ($section['title'] !== null) {
                $lines[] = '<b>' . e($section['title']) . '</b>';
            }
            foreach ($section['lines'] as $line) {
                $lines[] = e($line);
            }
        }

        return $lines;
    }

    public function toArray(): array
    {
        return [
            'reason' => $this->score->reason,
            'icon' => $this->scoreType['icon'],
            'tooltipLines' => $this->tooltipLines,
            'probabilityBadge' => $this->probabilityBadge,
            'uncertain' => $this->uncertain,
            'facilityDotCount' => $this->facilityDots->count(),
        ];
    }
}
