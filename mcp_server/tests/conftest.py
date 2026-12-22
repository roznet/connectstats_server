import json
import sys
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from connectstats_mcp.__main__ import demo_db  # noqa: E402
from connectstats_mcp.data import ActivityStore  # noqa: E402

# Invented FIT sessions. What `fitjson` writes: FIT units (m, m/s), enums as names, whole lists
FIT_SESSION = {
    "timestamp": 1557211712, "start_time": 1557209607,
    "start_position_lat": 10.5, "start_position_long": 20.25,
    "total_elapsed_time": 2105.4, "total_timer_time": 2100.0, "total_distance": 10190.0,
    "enhanced_avg_speed": 4.852, "message_index": "message_index_0", "message_index_value": 0,
    "event": "lap", "nec_lat": 11.0, "total_calories": 300, "total_ascent": 12,
    "sport": "cycling", "sub_sport": "generic", "sport_profile_name": "Bike", "avg_heart_rate": 140,
    "avg_power": 180, "normalized_power": 195, "training_stress_score": 41.2,
    "total_training_effect": 2.7, "training_load_peak": 58.7,
    "time_in_hr_zone": [60.0, 600.0, 1000.0, 400.0, 40.0],
}
# What ActivityMetrics::zones() stores: upper bounds, and one more time than bounds
HR_ZONES = {"calc": "percent_max_hr", "bounds": [100, 120, 140], "seconds": [60, 600.5, 1000, None],
            "max_heart_rate": 190}
SENSORS = [{"type": "heart_rate", "manufacturer": "garmin", "product": "hrm_pro"},
           {"type": "bike_power", "manufacturer": "favero_electronics"},
           {"type": "heart_rate", "manufacturer": "garmin", "product": "hrm_pro"}]
# What phpFITFileAnalysis wrote until 6 Dec 2026: km, km/h, enums as numbers
OLD_FIT_SESSION = {
    "timestamp": 1557211712, "start_time": 1557209607,
    "start_position_lat": 10.5, "start_position_long": 20.25,
    "total_elapsed_time": 2105.4, "total_timer_time": 2100.0, "total_distance": 10.19,
    "message_index": 0, "event": 9, "nec_lat": 11.0, "total_calories": 300,
    "total_ascent": 12, "sport": 2, "sub_sport": 0, "avg_heart_rate": 140,
    "avg_power": 180, "normalized_power": 195, "training_stress_score": 41.2,
    "total_training_effect": 2.7,
}


def stored(session):
    """As PHP's json_encode stores it: no space after the separators."""
    return json.dumps(session, separators=(",", ":"))


def add_activity(db, cs_user_id, summary, file_id=None, parent=None):
    return db.execute(
        "INSERT INTO activities (cs_user_id, file_id, json, startTimeInSeconds, summaryId, userId, userAccessToken, parent_activity_id) "
        "VALUES (%s, %s, %s, %s, %s, %s, %s, %s)",
        [cs_user_id, file_id, json.dumps(summary), summary["startTimeInSeconds"], summary["summaryId"],
         summary.get("userId"), summary.get("userAccessToken"), parent])


@pytest.fixture
def db():
    db = demo_db(cs_user_id=1)  # the server's 24 sample activities, user 1
    # The first sample activity (CYCLING, summaryId 3625596416) gets a FIT file and its session
    db.execute("UPDATE activities SET file_id = 501 WHERE summaryId = '3625596416'")
    db.execute("INSERT INTO fitsession (file_id, cs_user_id, json) VALUES (%s, %s, %s)", [501, 1, stored(FIT_SESSION)])
    # Another user's activity and FIT session: must never be visible to user 1
    other = add_activity(db, 2, {"summaryId": "9990001", "startTimeInSeconds": 1557209000, "activityType": "RUNNING",
                                 "durationInSeconds": 1800, "distanceInMeters": 5000.0, "userId": "other",
                                 "userAccessToken": "secret-other"}, file_id=777)
    db.execute("INSERT INTO fitsession (file_id, cs_user_id, json) VALUES (%s, %s, %s)", [777, 2, stored(FIT_SESSION)])
    for file_id, user in ((501, 1), (777, 2)):
        db.execute("INSERT INTO activity_metrics (file_id, session_index, cs_user_id, start_time, device, hr_source, sensors, "
                   "aerobic_te, anaerobic_te, training_load, hr_zones) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
                   [file_id, 0, user, 1557209607, "edge_1040", "strap", stored(SENSORS), 2.7, 0.0, 58.7, stored(HR_ZONES)])
    db.other_activity_id = other
    return db


@pytest.fixture
def store(db):
    return ActivityStore(db)
