#!/usr/bin/env python3
"""Tests of fetch.py and clean.py: python3 setup/garmin_history/test_garmin_history.py

No network, no fitjson, invented data only.
"""
import email.message
import io
import json
import struct
import sys
import tempfile
import unittest
import urllib.error
import zipfile
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).parent))
import clean
import fetch
import fitdates
import tcx

START = 1346510000  # what the watch should have said
OFF = START - (fitdates.FIT_EPOCH + 485)


def fit(times, start, big_endian=False, compressed=()):
    """A small FIT file: file_id, records with a timestamp and a heart rate, a session."""
    order, arch = (">", 1) if big_endian else ("<", 0)

    def define(local, message, fields, header=0x40):
        out = bytes([header | local, 0, arch]) + struct.pack(order + "H", message) + bytes([len(fields)])
        return out + b"".join(bytes(f) for f in fields)

    body = define(0, 0, [(0, 1, 0), (4, 4, 0x86)]) + b"\x00\x04" + struct.pack(order + "I", start)
    body += define(1, 20, [(3, 1, 2), (253, 4, 0x86)])
    for t in times:
        body += b"\x01\x78" + struct.pack(order + "I", t)
    body += define(2, 20, [(3, 1, 2)])
    for t in compressed:
        body += bytes([0x80 | (2 << 5) | (t & 0x1F), 0x79])
    body += define(3, 18, [(253, 4, 0x86), (2, 4, 0x86), (7, 4, 0x86)])
    body += b"\x03" + struct.pack(order + "III", (list(times) + list(compressed))[-1], start, 1234)
    head = struct.pack("<BBHI4s", 14, 16, 2100, len(body), b".FIT")
    head += struct.pack("<H", fitdates.crc16(head))
    return head + body + struct.pack("<H", fitdates.crc16(head + body))


def activity(**changes):
    return {"activityId": 11, "startTimeGMT": "2012-09-01 14:33:20", "startTimeLocal": "2012-09-01 16:33:20",
            "activityType": {"typeKey": "running"}, "duration": 1800.9, "distance": 5000.126, "averageSpeed": 2.777,
            "maxSpeed": 4.0, "averageHR": 150.0, "calories": 400.6, "elevationGain": 0.0, "elevationLoss": 3.0,
            "ownerFullName": "Invented Person"} | changes


TCX = b"""<?xml version="1.0"?>
<TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Running">
<Lap StartTime="2012-09-01T14:33:20.000Z"><TotalTimeSeconds>1000.5</TotalTimeSeconds><DistanceMeters>3000</DistanceMeters>
<MaximumSpeed>63.7</MaximumSpeed><Calories>250</Calories><TriggerMethod>Distance</TriggerMethod><Track>
<Trackpoint><Time>2012-09-01T14:33:20Z</Time><Position><LatitudeDegrees>10.5</LatitudeDegrees><LongitudeDegrees>-20.25</LongitudeDegrees></Position>
<AltitudeMeters>-3.4</AltitudeMeters><DistanceMeters>0</DistanceMeters><HeartRateBpm><Value>120</Value></HeartRateBpm>
<Extensions><TPX xmlns="http://www.garmin.com/xmlschemas/ActivityExtension/v2"><Speed>2.5</Speed><RunCadence>81</RunCadence></TPX></Extensions></Trackpoint>
</Track></Lap><Lap StartTime="2012-09-01T15:00:00Z"><TotalTimeSeconds>800</TotalTimeSeconds><DistanceMeters>2000</DistanceMeters><Track>
<Trackpoint><Time>2012-09-01T15:13:20Z</Time><DistanceMeters>5000</DistanceMeters></Trackpoint></Track></Lap>
<Creator><Name>Generic ANT device</Name></Creator></Activity></Activities></TrainingCenterDatabase>"""


def zipped(name, data):
    out = io.BytesIO()
    with zipfile.ZipFile(out, "w") as archive:
        archive.writestr(name, data)
    return out.getvalue()


class FitDates(unittest.TestCase):
    def test_every_date_moves_and_nothing_else(self):
        for big_endian in (False, True):
            old = fit([485, 490, 500], 485, big_endian, compressed=(510, 530))
            new = fitdates.shift(old, OFF)
            self.assertEqual(new, fit([t + OFF for t in (485, 490, 500)], 485 + OFF, big_endian,
                                      compressed=(510 + OFF, 530 + OFF)))
            self.assertEqual(fitdates.crc16(new), 0)

    def test_shift_and_back_is_the_same_file(self):
        real = fit([START - fitdates.FIT_EPOCH], START - fitdates.FIT_EPOCH)
        self.assertEqual(fitdates.shift(fitdates.shift(real, 86400), -86400), real)

    def test_refusals(self):
        with self.assertRaisesRegex(fitdates.CannotShift, "clock was set"):
            fitdates.shift(fit([485, 700000000], 485), OFF)
        with self.assertRaisesRegex(fitdates.CannotShift, "out of range"):
            fitdates.shift(fit([485], 485), 10)
        with self.assertRaisesRegex(fitdates.CannotShift, "complete"):
            fitdates.shift(fit([485], 485)[:-3], OFF)


class Convert(unittest.TestCase):
    def test_health_api_names(self):
        summary, fixes = clean.convert(activity())
        self.assertEqual(fixes, [])
        self.assertEqual(summary, {
            "summaryId": "11", "durationInSeconds": 1800, "startTimeInSeconds": START,
            "startTimeOffsetInSeconds": 7200, "activityType": "RUNNING", "averageHeartRateInBeatsPerMinute": 150,
            "averageSpeedInMetersPerSecond": 2.777, "maxSpeedInMetersPerSecond": 4.0, "activeKilocalories": 401,
            "distanceInMeters": 5000.13, "totalElevationGainInMeters": 0.0, "totalElevationLossInMeters": 3.0,
            "averagePaceInMinutesPerKilometer": 6.00168, "maxPaceInMinutesPerKilometer": 4.166667})

    def test_not_measured_is_left_out(self):
        summary, _ = clean.convert(activity(distance=0.0, averageSpeed=0.0, maxSpeed=None, averageHR=None, elevationLoss=0.0))
        for key in ("distance", "Speed", "Pace", "HeartRate", "Elevation"):
            self.assertFalse([k for k in summary if key in k], key)

    def test_gps_jump_and_new_type(self):
        summary, fixes = clean.convert(activity(maxSpeed=63.7))
        self.assertNotIn("maxSpeedInMetersPerSecond", summary)
        self.assertNotIn("maxPaceInMinutesPerKilometer", summary)
        self.assertEqual(fixes, ["max speed 64 m/s"])
        summary, _ = clean.convert(activity(activityType={"typeKey": "tennis_v2"}))
        self.assertEqual(summary["activityType"], "TENNIS")

    def test_devices(self):
        names = {"fr610": "Forerunner 610", "edge820": "Edge 820", "fenix3": "fenix 3", "swim": "Garmin Swim",
                 "fenix6x": "fenix6x", "garmin_product_1620": None, None: None}
        self.assertEqual({k: clean.device_name(k) for k in names}, names)


    def test_heart_rate_of_nothing(self):
        summary, fixes = clean.convert(activity(averageHR=1.0, maxHR=1.0))
        self.assertFalse([k for k in summary if "HeartRate" in k])
        self.assertEqual(fixes, ["heart rate 1", "heart rate 1"])


class Tcx(unittest.TestCase):
    def test_read(self):
        laps, points = tcx.read(TCX)
        self.assertEqual([lap["start"] for lap in laps], [START, START + 1600])
        self.assertEqual(points, [{"time": START, "lat": 10.5, "long": -20.25, "altitude": -3.4, "distance": 0, "hr": 120,
                                   "speed": 2.5, "cadence": 81}, {"time": START + 2400, "distance": 5000}])

    def test_differences(self):
        document = {"messages": {"session": [{"total_timer_time": 1800.5, "total_distance": 5000}], "lap": [{}, {}]},
                    "records": {"count": 2, "columns": {
                        "timestamp": [START, START + 2400], "position_lat": [10.5, None], "position_long": [-20.25, None],
                        "enhanced_altitude": [-3.4, None], "distance": [0, 5000], "heart_rate": [120, None],
                        "enhanced_speed": [2.5, None], "cadence": [81, None]}}}
        self.assertEqual(tcx.differences(TCX, document), [])
        document["records"]["columns"]["heart_rate"] = [120, 0]  # made up
        self.assertEqual(tcx.differences(TCX, document), ["hr: 1 points differ, first None and 0"])

    def test_to_fit(self):
        try:
            from garmin_fit_sdk import Decoder, Stream
        except ImportError:
            self.skipTest("garmin-fit-sdk isn't installed")
        summary, _ = clean.convert(activity(maxSpeed=63.7, steps=4001, averageRunningCadenceInStepsPerMinute=165.0,
                                            activityType={"typeKey": "hiking"}))
        data = tcx.to_fit(TCX, summary)
        self.assertEqual(fitdates.crc16(data), 0)
        messages, errors = Decoder(Stream.from_byte_array(bytearray(data))).read()
        self.assertEqual(errors, [])
        session = messages["session_mesgs"][0]
        self.assertEqual({k: session.get(k) for k in ("sport", "total_ascent", "total_descent", "total_cycles", "avg_cadence",
                                                      "avg_fractional_cadence", "avg_heart_rate", "total_elapsed_time",
                                                      "total_timer_time", "enhanced_max_speed")},
                         {"sport": "hiking", "total_ascent": 0, "total_descent": 3, "total_cycles": 2000, "avg_cadence": 82,
                          "avg_fractional_cadence": 0.5, "avg_heart_rate": 150, "total_elapsed_time": 2400.0,
                          "total_timer_time": 1800.5, "enhanced_max_speed": None})
        self.assertEqual([lap.get("enhanced_max_speed") for lap in messages["lap_mesgs"]], [None, None])
        self.assertNotIn("heart_rate", messages["record_mesgs"][1])

    def test_refusals(self):
        summary, _ = clean.convert(activity(activityType={"typeKey": "yoga"}))
        with self.assertRaises(tcx.CannotConvert):
            tcx.to_fit(TCX, summary)
        with self.assertRaises(tcx.CannotConvert):
            tcx.read(b"<TrainingCenterDatabase/>")


class Duplicates(unittest.TestCase):
    def test_same_recording(self):
        both = [activity(activityId=1, activityType={"typeKey": "other"}), activity(activityId=2), activity(activityId=3)]
        self.assertEqual(clean.duplicates(both, lambda i: True), {1: 2, 3: 2})
        self.assertEqual(clean.duplicates(both, lambda i: i == 3), {1: 3, 2: 3})

    def test_same_start_only(self):
        self.assertEqual(clean.duplicates([activity(), activity(activityId=2, duration=900.0)], lambda i: True), {})


class Files(unittest.TestCase):
    def clean_file(self, name, data, messages=None):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "11.zip"
            path.write_bytes(zipped(name, data))
            with mock.patch.object(clean, "parse", side_effect=messages):
                return clean.clean_file(path, clean.convert(activity())[0], "fitjson")

    def test_wrong_clock(self):
        old = fit([485, 500], 485)
        said = [{"session": [{"start_time": t, "total_timer_time": 1800.9}], "file_id": [{"garmin_product": "swim"}]}
                for t in (fitdates.FIT_EPOCH + 485, START)]
        out = self.clean_file("11.fit", old, said)
        self.assertEqual(out["data"], fitdates.shift(old, OFF))
        self.assertEqual((out["device"], out["fixes"], out["doubts"]),
                         ("Garmin Swim", ["file dates moved from 1989-12-31"], []))

    def test_wrong_clock_not_corrected_keeps_the_original(self):
        old = fit([485, 700000000], 485)
        out = self.clean_file("11.fit", old, [{"session": [{"start_time": fitdates.FIT_EPOCH + 485}]}])
        self.assertEqual(out["data"], old)
        self.assertIn("not corrected", out["doubts"][0])

    def test_tcx_and_rubbish(self):
        tcx = b"\xef\xbb\xbf<?xml version='1.0'?><TrainingCenterDatabase><Creator><Name>Generic ANT device</Name></Creator>"
        out = self.clean_file("11.tcx", tcx)
        self.assertEqual((out["kind"], out["data"][:5], out["device"]), ("tcx", b"<?xml", None))
        self.assertIsNone(self.clean_file("11.txt", b"hello, not an activity")["kind"])


class Fetch(unittest.TestCase):
    def garmin(self, answers):
        """answers: bytes, or an HTTP status (with Retry-After)"""
        self.asked, self.waited, answers = [], [], iter(answers)

        def opener(request, timeout):
            self.asked.append((request.get_method(), request.full_url, request.get_header("Authorization")))
            answer = next(answers)
            if isinstance(answer, bytes):
                return io.BytesIO(answer)
            headers = email.message.Message()
            if isinstance(answer, tuple):
                answer, headers["Retry-After"] = answer
            raise urllib.error.HTTPError(request.full_url, answer, "", headers, None)
        return fetch.Garmin("key", 0, opener, lambda s: self.waited.append(s) if s else None)

    def test_new_token_once(self):
        self.assertEqual(self.garmin([b"a.b.c", 401, b"d.e.f", b"[]"]).get("/x"), b"[]")
        self.assertEqual([a[2] for a in self.asked], ["ApiKey key", "Bearer a.b.c", "ApiKey key", "Bearer d.e.f"])
        with self.assertRaisesRegex(fetch.Stop, "401"):
            self.garmin([b"a.b.c", 401, b"d.e.f", 401]).get("/x")

    def test_rate_limit(self):
        self.assertEqual(self.garmin([b"a.b.c", (429, "120"), b"[]"]).get("/x"), b"[]")
        self.assertEqual(self.waited, [120])
        with self.assertRaisesRegex(fetch.Stop, "repeatedly"):
            self.garmin([b"a.b.c", 429, 429, 429, 429]).get("/x")
        with self.assertRaisesRegex(fetch.Stop, "asks to wait"):
            self.garmin([b"a.b.c", (429, "86400")]).get("/x")

    def test_list_then_resume_without_asking(self):
        page = json.dumps([activity(activityId=i) for i in (1, 2)]).encode()
        with tempfile.TemporaryDirectory() as folder:
            first = fetch.fetch_list(self.garmin([b"a.b.c", page, b"[]"]), Path(folder), "2012-01-01", "2012-12-31")
            again = fetch.fetch_list(self.garmin([]), Path(folder), "2012-01-01", "2012-12-31")
            self.assertEqual([a["activityId"] for a in first], [1, 2])
            self.assertEqual(first, again)
            self.assertEqual(clean.load(Path(folder)), first)

    def test_files(self):
        wanted = [activity(activityId=i) for i in (1, 2, 3)] + [activity(activityId=4, parentId=1)]
        with tempfile.TemporaryDirectory() as name:
            folder, good = Path(name), zipped("1.fit", b"data")
            count = fetch.fetch_files(self.garmin([b"a.b.c", good, 404, b"not a zip"]), folder, wanted, None)
            self.assertEqual(count, {"downloaded": 1, "no file": 1, "bad zip": 1, "failed": 0})
            self.assertEqual([p.name for p in (folder / "raw/files").iterdir()], ["1.zip"])
            # Only the bad one is asked for again
            count = fetch.fetch_files(self.garmin([b"a.b.c", good]), folder, wanted, None)
            self.assertEqual(count["downloaded"], 1)
            self.assertTrue(self.asked[-1][1].endswith("/3"))

    def test_a_file_that_always_fails_does_not_stop_the_rest(self):
        wanted = [activity(activityId=i) for i in range(1, 9)]
        with tempfile.TemporaryDirectory() as name:
            folder, good = Path(name), zipped("1.fit", b"data")
            count = fetch.fetch_files(self.garmin([b"a.b.c", 500, 500, good]), folder, wanted[:2], None)
            self.assertEqual((count["failed"], count["downloaded"]), (1, 1))
            self.assertEqual(json.loads((folder / "raw/failed.json").read_text()), [1])
            # Given at last
            fetch.fetch_files(self.garmin([b"a.b.c", good]), folder, wanted[:2], None)
            self.assertEqual(json.loads((folder / "raw/failed.json").read_text()), [])
            # An outage does stop
            with self.assertRaisesRegex(fetch.Stop, "500"):
                fetch.fetch_files(self.garmin([b"a.b.c"] + [500] * 10), folder, wanted, None)


if __name__ == "__main__":
    unittest.main()
