# Weather Integration

> The weather at the start of an activity: where it comes from, what is stored, and what the app relies on.

Code: `api/lib/Weather.php`, called by `GarminProcess::fit_extract()`. Table: `weather`
([database-schema](database-schema.md)). Endpoint: `json?table=weather` ([api-endpoints](api-endpoints.md)).

## When it is asked

`runfitextract.php` asks once per FIT file, inline, before it saves the session. Not when:

- the first session has no start position (indoor)
- the activity is older than `ignore_fitextract_hours_threshold` (5 days): a backfill would send one query per
  activity of years of history
- `sandbox` is on
- a file is reprocessed (`$with_weather` false)
- no source is configured

There is no retry: when every source fails, or the database refuses the row (logged as an error), the activity
stays without weather. The extract waits at most 10 s per
source, far below `queue_task_timeout`, and always saves the session.

## Sources

`Weather::query()` asks in a fixed order and stops at the first that has data.

| | Visual Crossing Timeline | Open-Meteo forecast |
|---|---|---|
| `source` | `visualCrossing` | `openMeteo` |
| Needs | `visualCrossingKey` | no key |
| Asked for | the start time, `include=current` (the nearest report, often on the hour) | the hour of the start, `start_hour` = `end_hour`, in GMT |
| Answer read | `currentConditions`, with `datetimeEpoch` asked for by name in `elements`: it can be missing otherwise | `hourly.*[0]` |
| Cost | 1 record | 1 call |
| Limit | the account's plan (429 when over it) | 10,000 calls a day, non-commercial use, attribution required |

The next source is asked on: an HTTP status other than 200, a timeout, an answer that isn't JSON, no temperature, no
conditions, or values more than an hour away from the start.

Open-Meteo's forecast endpoint also serves past hours, about three months back: far more than the 5 days above.

`weather_sources` in `config.php` sets the sources and their order. Unset, it is both when there is a
`visualCrossingKey` and none otherwise, so that a server set up without weather doesn't start sending positions out.
`array( 'visualCrossing' )` turns Open-Meteo off; the reverse order saves Visual Crossing records.

## Stored format

One row per file, under `visualCrossing` **whatever the source**:

```json
{"visualCrossing": {
  "source": "openMeteo",
  "location": {
    "latitude": 51.24, "longitude": -0.35, "tz": "Europe/London",
    "values": [{"datetime": 1765537200000, "temp": 9.7, "wspd": 21.3, "wdir": 240, "humidity": 83,
                "conditions": "Light Rain"}]
  }
}}
```

`datetime` is in ms, `temp` in °C, `wspd` in km/h, `wdir` in degrees, `humidity` in %. `tz` is only there for Visual
Crossing. A value the source doesn't have is left out, never zero.

This is the format of Visual Crossing's old `weatherdata/history` endpoint, reduced to what is read. Every app build
in use parses it (`GCWeather.m`, `parseVisualCrossing`):

- it only knows the names `darkSky`, `visualCrossing` and `openWeatherMap`, so another name would show nothing
- it reads `values[0]` only
- it shows no weather at all without `conditions`, which is why an answer without them counts as a miss

Old rows have more fields, more hours, no `source`, and can hold `darkSky` or `openWeatherMap`.
`cleanup_weather.php` removes the ones without data.

## Choices

- **Timeline instead of `weatherdata/history`** (December 2026): the old endpoint had no data for most activities
  that had just ended (29% with weather when extracted within an hour of the end), when many are extracted.
- **One hour, the one the activity started in.** The old query gave every hour of the activity, but nothing read past the
  first, and each is a paid record. Without `include=current` a query costs 24.
- **A fixed order, not alternating**, so that a change in the values has one explanation.
- **Position to 3 decimals** (about 100 m), in the request and the row: enough for weather, also in the mountains,
  without telling a third party where someone lives.
- **WMO codes in Visual Crossing's words** (`Weather::WMO_CONDITIONS`), so the app shows the same vocabulary.

## Log

One line per source asked, in the task's log. Never the URL, which holds the key, nor the position:

```
WEATHER:0.412: source=visualCrossing result=miss http=429 file_id=123 seconds=0.2
WEATHER:0.655: source=openMeteo result=hit http=200 file_id=123 seconds=0.2
```

`http=0` comes with curl's error (a timeout, for instance). A `miss` with `http=200` is an answer without usable data.

## Testing

`setup/test_weather_db.php` (part of `test.py full`) runs `fit_extract()` against `setup/mock/weather.php`, which
answers for both services: the stored format, every way to fall back, both failing, the log without the key. The
fixtures are invented. The dev stack has `sandbox` on, so nothing else in it asks for weather.

## To measure: did it help?

Not done yet (noted 2026-12-29). For the Mac, on production data, once a full week has run on the new sources: the table of issue
#80 again, the share of recent GPS activities with weather by time between the end of the activity and the FIT extract.

| Delay | Before (8-23 December 2026) |
|---|---|
| under 1 h | 29% |
| 1-3 h | 86% |
| 3-12 h | 91% |
| 12-120 h | 96-98% |

The goal of #80 is that most activities extracted within an hour get weather. Also count the `WEATHER:` lines of the task logs by
`source`, `result` and `http`: many `http=429` mean that a limit is too low. Write the result here, in place of this section.
