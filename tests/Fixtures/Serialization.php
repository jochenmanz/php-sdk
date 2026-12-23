<?php

namespace Dapr\Tests\Fixtures;

use Dapr\Deserialization\Attributes\ArrayOf;
use Dapr\Deserialization\Attributes\AsClass;
use DateTime;

function get_example_json(): string
{
    return <<<JSON
{
    "Date": "2019-08-01T00:00:00-07:00",
    "TemperatureCelsius": 25,
    "Summary": "Hot",
    "DatesAvailable": [
        "2019-08-01T00:00:00-07:00",
        "2019-08-02T00:00:00-07:00"
    ],
    "TemperatureRanges": {
        "Cold": {
            "High": 20,
            "Low": -10
        },
        "Hot": {
            "High": 60,
            "Low": 20
        }
    },
    "SummaryWords": [
        "Cool",
        "Windy",
        "Humid"
    ]
}
JSON;
}

function get_example_object(): WeatherForecastWithPOPOs
{
    $otherSdk                                  = new WeatherForecastWithPOPOs();
    $otherSdk->Date                            = new DateTime('2019-08-01T00:00:00-07:00');
    $otherSdk->DatesAvailable                  = [
        new DateTime('2019-08-01T00:00:00-07:00'),
        new DateTime('2019-08-02T00:00:00-07:00'),
    ];
    $otherSdk->Summary                         = 'Hot';
    $otherSdk->TemperatureCelsius              = 25;
    $otherSdk->TemperatureRanges               = [
        'Cold' => new HighLowTemps(),
        'Hot'  => new HighLowTemps(),
    ];
    $otherSdk->TemperatureRanges['Cold']->High = 20;
    $otherSdk->TemperatureRanges['Cold']->Low  = -10;
    $otherSdk->TemperatureRanges['Hot']->High  = 60;
    $otherSdk->TemperatureRanges['Hot']->Low   = 20;
    $otherSdk->SummaryWords                    = [
        "Cool",
        "Windy",
        "Humid",
    ];

    return $otherSdk;
}

class WeatherForecastWithPOPOs
{
    #[AsClass(DateTime::class)]
    public DateTime $Date;
    public int $TemperatureCelsius;
    public string $Summary;
    #[ArrayOf(DateTime::class)]
    public array $DatesAvailable;
    #[ArrayOf(HighLowTemps::class)]
    public array $TemperatureRanges;
    public array $SummaryWords;
}

class HighLowTemps
{
    public int $High;
    public int $Low;
}
