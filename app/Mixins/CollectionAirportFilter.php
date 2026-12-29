<?php

namespace App\Mixins;

use App\Helpers\AirportFilterHelper;
use App\Helpers\CalculationHelper;

class CollectionAirportFilter
{
    public function filterWithCriteria()
    {
        return function ($departureAirport, $codeletter, $requiredMetcon = null, $temperatureMin = null, $temperatureMax = null, $airportElevationMin = null, $airportElevationMax = null, $candidatesAreDepartures = false, $departureAt = null) {

            $departureAt ??= now();
            // Leaving soon, the current METAR is the weather truth and TAFs are ignored
            $metarOnlyWeather = $candidatesAreDepartures && CalculationHelper::departsSoon($departureAt);

            return $this
                ->transform(function ($arrivalAirport) use ($departureAirport, $codeletter, $candidatesAreDepartures, $departureAt, $metarOnlyWeather) {
                    // Insert the calculated distance and airtime into the collection
                    $distance = distance($departureAirport->latitude_deg, $departureAirport->longitude_deg, $arrivalAirport->latitude_deg, $arrivalAirport->longitude_deg);
                    $arrivalAirport->distance = round($distance);

                    $airtime = CalculationHelper::airtimeHours($distance, $codeletter);
                    $arrivalAirport->airtime = round($airtime, 1);

                    // Narrow down loaded sources to those who are applicable at the time of arrival.
                    if ($arrivalAirport->relationLoaded('scores')) {
                        $eta = $candidatesAreDepartures ? $departureAt : CalculationHelper::forecastEta($arrivalAirport->airtime, $departureAt);
                        [$scores, $hasTafAtEta] = $arrivalAirport->scoresAtEta($eta, $metarOnlyWeather);
                        $arrivalAirport->setRelation('scores', $scores);
                        $arrivalAirport->forecast_source = ! $metarOnlyWeather && $hasTafAtEta ? 'taf' : 'metar';
                    }

                    return $arrivalAirport;
                })
                ->filter(fn ($a) => AirportFilterHelper::hasCorrectMetcon($requiredMetcon, $a))
                ->filter(fn ($a) => AirportFilterHelper::hasRequiredTemperature($temperatureMin, $temperatureMax, $a))
                ->filter(fn ($a) => AirportFilterHelper::hasRequiredAirportElevation($airportElevationMin, $airportElevationMax, $a));

        };

    }
}
