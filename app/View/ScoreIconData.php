<?php

namespace App\View;

use App\Helpers\ScoreHelper;
use App\Models\Airport;
use App\Models\AirportScore;
use Illuminate\Support\Collection;

/**
 * One score icon as data: the pages (through ScoreIcon) and the API both render from
 * this, so the site's tooltip and the API's `scoreIcons` can't diverge.
 */
class ScoreIconData
{
    public readonly array $scoreType;

    /** @var list<array{title: ?string, lines: list<string>}> Unescaped text */
    public readonly array $sections;

    public readonly Collection $facilities;

    public function __construct(
        public readonly AirportScore $score,
        public readonly ?Airport $airport = null,
        public readonly bool $highlighted = false,
        public readonly string $bookingsLabel = 'Bookings',
    ) {
        $this->scoreType = ScoreHelper::TYPES[$score->reason];
        $this->facilities = $score->reason === 'VATSIM_ATC' && $airport ? $airport->atcFacilities() : collect();
        $this->sections = $this->buildSections();
    }

    public function uncertain(): bool
    {
        return $this->score->isUncertain();
    }

    public function probability(): ?int
    {
        return isset($this->score->data['probability']) ? (int) $this->score->data['probability'] : null;
    }

    public function tempo(): bool
    {
        return ! empty($this->score->data['tempo']);
    }

    public function hasProbabilityBadge(): bool
    {
        return isset($this->score->data['probability']) || $this->tempo();
    }

    public function toArray(): array
    {
        return [
            'reason' => $this->score->reason,
            'icon' => $this->scoreType['icon'],
            'label' => $this->scoreType['desc'],
            'uncertain' => $this->uncertain(),
            'probability' => $this->probability(),
            'tempo' => $this->tempo(),
            'facilities' => $this->facilities->all(),
            'sections' => $this->sections,
            'highlighted' => $this->highlighted,
        ];
    }

    /**
     * Description and forecast uncertainty first, then the per-source detail:
     * for VATSIM_ATC the online stations and booked positions, otherwise the row's own text.
     */
    private function buildSections(): array
    {
        $lines = [$this->scoreType['desc']];

        if (isset($this->score->data['probability'])) {
            $lines[] = $this->score->data['probability'] . '% probability';
        } elseif ($this->tempo()) {
            $lines[] = 'Temporary condition';
        }

        $sections = [];
        if ($this->score->reason === 'VATSIM_ATC' && $this->airport) {
            $sections = $this->atcSections();
        }

        // Non-ATC rows, or nothing renderable above (e.g. only a CTR station) — the row's own text
        if (! $sections && ($text = $this->score->tooltipText())) {
            $lines[] = $text;
        }

        return [['title' => null, 'lines' => $lines], ...$sections];
    }

    private function atcSections(): array
    {
        $sections = [];
        $onlineStations = $this->airport->atcOnlineStations();
        $bookingScores = $this->airport->atcBookingScores();

        if ($onlineStations->count()) {
            $sections[] = [
                'title' => 'Online',
                'lines' => $onlineStations->map(fn ($station) => AirportScore::onlineForText($station['facility'], $station['logon_time']))->all(),
            ];
        }

        if ($bookingScores->count()) {
            $sections[] = [
                'title' => $this->bookingsLabel,
                'lines' => $bookingScores->map(fn ($bookingScore) => $bookingScore->tooltipText())->all(),
            ];
        }

        return $sections;
    }
}
