<?php

namespace App\View\Components;

use App\Models\Airport;
use App\Models\AirportScore;
use App\View\ScoreIconData;
use Illuminate\Support\Collection;
use Illuminate\View\Component;
use Illuminate\View\View;

class ScoreIcon extends Component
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
        public bool $highlighted = false,
        public string $bookingsLabel = 'Bookings',
    ) {
        $data = new ScoreIconData($score, $airport, $highlighted, $bookingsLabel);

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

    public function render(): View
    {
        return view('components.score-icon');
    }
}
