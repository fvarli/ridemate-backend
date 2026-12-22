#!/usr/bin/env python3
"""End-to-end smoke of a RideMate STAGING backend, over HTTP, with synthetic members.

    tool/staging-smoke.py --release <full-sha> --artisan '<command prefix>' [--base-url URL]

`--artisan` is the private operator shell: whatever runs Artisan on the staging
host as the runtime user. For the shared staging host in docs/pilot-deployment.md:

    --artisan 'ssh <host> cd /var/www/ridemate-staging && sudo -u ridemate_stage /usr/bin/php8.4 artisan'

Use a double-quoted remote command when the prefix needs its own shell syntax.
The prefix is split like a shell would and the Artisan arguments are appended.

It WRITES members, routes, trips and reviews. It refuses to run unless /health
reports `staging` and exactly the release named, so it cannot be aimed at the
pilot by mistake. Passcodes and tokens are never printed. Each run uses fresh
random numbers, uses a handful of the per-IP hourly OTP budget, and takes about a minute, because a trip cannot start before its
departure time and the server is the clock.
"""

import argparse
import json
import random
import shlex
import subprocess
import sys
import time
import urllib.error
import urllib.request
import uuid
from datetime import datetime, timedelta, timezone

ISTANBUL = timezone(timedelta(hours=3))  # Türkiye has had no DST since 2016.
failures = 0


def check(name, passed, detail=""):
    global failures
    failures += not passed
    print(("PASS  " if passed else "FAIL  ") + name + ("" if passed else f"  [{detail}]"), flush=True)
    return passed


def need(name, passed, detail=""):
    """A check the following steps depend on."""
    if not check(name, passed, detail):
        sys.exit("Stopped: later steps depend on this one.")


class Api:
    def __init__(self, base):
        self.base = base.rstrip("/")

    def __call__(self, method, path, body=None, token=None):
        headers = {"Accept": "application/json"}
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        if token:
            headers["Authorization"] = f"Bearer {token}"
        request = urllib.request.Request(self.base + path, data=data, headers=headers, method=method)
        try:
            with urllib.request.urlopen(request, timeout=20) as response:
                status, raw = response.status, response.read()
        except urllib.error.HTTPError as error:
            status, raw = error.code, error.read()
        except OSError as error:
            sys.exit(f"Cannot reach {self.base}: {error}")
        try:
            return status, json.loads(raw) if raw else {}
        except ValueError:
            return status, {}


def uuid7():
    """Client-made ids are UUIDv7 by contract; Python 3.12 cannot make one."""
    value = (time.time_ns() // 10**6) << 80 | random.getrandbits(80)
    value = value & ~(0xF << 76) | 0x7 << 76
    return str(uuid.UUID(int=value & ~(0x3 << 62) | 0x2 << 62))


def error_of(body):
    error = body.get("error", {}) if isinstance(body, dict) else {}
    return error.get("code"), error.get("request_id")


def main():
    parser = argparse.ArgumentParser(description="Smoke a RideMate staging backend.")
    parser.add_argument("--base-url", default="http://127.0.0.1:18083")
    parser.add_argument("--release", required=True, help="full SHA the server must report")
    parser.add_argument("--artisan", required=True, help="command prefix that runs Artisan on staging")
    args = parser.parse_args()
    api = Api(args.base_url)

    def artisan(*arguments):
        done = subprocess.run(shlex.split(args.artisan) + list(arguments), capture_output=True, text=True, timeout=60)
        return done.returncode, done.stdout

    status, health = api("GET", "/health")
    if (status, health.get("environment"), health.get("release")) != (200, "staging", args.release):
        sys.exit("Refusing to run: the target is not staging at the named release.")
    check("health: staging, exact release", True)
    status, ready = api("GET", "/ready")
    need("ready: database and PostGIS", status == 200 and ready["checks"] == {"database": "ok", "postgis": "ok"}, status)

    run = random.randrange(10**6)

    def sign_in(role, offset, name):
        phone = f"+90532{(run * 10 + offset) % 10**7:07d}"
        status, _ = api("POST", "/api/v1/auth/otp", {"phone": phone})
        need(f"{role}: passcode requested", status == 202, status)
        _, listing = artisan("ridemate:otp:relay")
        code = next((line.split("|")[2].strip() for line in listing.splitlines() if phone in line), None)
        need(f"{role}: operator relay lists the passcode", code is not None, "not listed")
        status, session = api("POST", "/api/v1/auth/otp/verify", {"phone": phone, "code": code, "device_name": "staging-smoke"})
        need(f"{role}: verified, account and session created", status == 200, status)
        status, _ = api("PUT", "/api/v1/me/profile", {"display_name": name}, session["access_token"])
        need(f"{role}: profile saved", status == 201, status)
        return phone, session

    driver_phone, driver = sign_in("driver", 1, "Deneme Sürücü")
    passenger_phone, passenger = sign_in("passenger", 2, "Deneme Yolcu")
    _, stranger = sign_in("unrelated", 3, "Deneme Yabancı")
    d, p, x = driver["access_token"], passenger["access_token"], stranger["access_token"]

    # Session lifecycle, and the shape of every error a client maps.
    status, _ = api("GET", "/api/v1/me", token=p)
    check("session: authenticated read", status == 200, status)
    old = passenger["refresh_token"]
    status, passenger = api("POST", "/api/v1/auth/refresh", {"refresh_token": old})
    need("session: refresh rotates the credential", status == 200 and passenger["refresh_token"] != old, status)
    p = passenger["access_token"]
    status, body = api("GET", "/api/v1/me")
    check("401: code and request id", status == 401 and error_of(body)[0] == "unauthenticated" and error_of(body)[1], status)
    status, body = api("GET", "/api/v1/none")
    check("404: code and request id", status == 404 and error_of(body)[0] == "not_found" and error_of(body)[1], status)
    status, body = api("POST", "/api/v1/auth/otp", {"phone": "12"})
    check("422: code and request id", status == 422 and error_of(body)[0] == "validation_failed" and error_of(body)[1], status)
    status, body = api("POST", "/api/v1/auth/otp", {"phone": passenger_phone})
    # The first request may be over a minute old on a slow tunnel, so ask twice.
    if status == 202:
        status, body = api("POST", "/api/v1/auth/otp", {"phone": passenger_phone})
    check("429: resend cooldown", status == 429 and error_of(body)[0] == "rate_limited", status)

    # Publish something departing soon enough to be started in this run.
    _, places = api("GET", "/api/v1/places", token=d)
    origin, destination = (place["id"] for place in places["places"][:2])
    # The next minute, unless too little of this one is left to publish, ask and accept.
    departure = (datetime.now(ISTANBUL) + timedelta(seconds=75)).replace(second=0, microsecond=0)
    if departure.date() != datetime.now(ISTANBUL).date() or (departure + timedelta(minutes=5)).date() != departure.date():
        sys.exit("Too close to midnight in İstanbul to start a trip today. Run again after it.")
    route = uuid7()
    payload = {
        "id": route,
        "origin_place_id": origin,
        "destination_place_id": destination,
        "recurrence": "once",
        "departure_date": departure.strftime("%Y-%m-%d"),
        "departure_time": departure.strftime("%H:%M"),
        "seats_offered": 2,
        "rules": {"no_smoking": True, "music_ok": True, "no_pets": False, "quiet": False},
    }
    status, body = api("POST", "/api/v1/routes", payload, d)
    need("route: published", status == 201, f"{status} {body.get('error', {}).get('details')}")
    status, _ = api("POST", "/api/v1/routes", payload, d)
    check("route: identical retry replays", status == 200, status)

    search = f"/api/v1/routes/discover?origin_place_id={origin}&destination_place_id={destination}"

    def discoverable():
        _, found = api("GET", search, token=p)
        return any(item["id"] == route for item in found.get("routes", []))

    check("discover: passenger finds the route", discoverable())

    seat = uuid7()
    status, _ = api("POST", f"/api/v1/routes/{route}/seat-requests", {"id": seat, "service_date": payload["departure_date"]}, p)
    need("seat: requested", status == 201, status)
    denied = {
        "accept": api("POST", f"/api/v1/seat-requests/{seat}/accept", token=x)[0],
        "withdraw": api("POST", f"/api/v1/seat-requests/{seat}/withdraw", token=x)[0],
        "list": api("GET", f"/api/v1/routes/{route}/seat-requests", token=x)[0],
        "cancel": api("POST", f"/api/v1/routes/{route}/cancel", token=x)[0],
        "passenger accepts own": api("POST", f"/api/v1/seat-requests/{seat}/accept", token=p)[0],
    }
    check("ownership: unrelated member and self-accept denied", set(denied.values()) == {404}, denied)
    status, _ = api("POST", f"/api/v1/seat-requests/{seat}/accept", token=d)
    need("seat: driver accepts", status == 200, status)

    trip = f"/api/v1/routes/{route}/trip"
    status, body = api("POST", f"{trip}/start", token=d)
    if datetime.now(ISTANBUL) < departure:
        check("trip: cannot start before departure", status == 409, status)
    while datetime.now(ISTANBUL) < departure + timedelta(seconds=3):
        time.sleep(1)
    status, _ = api("POST", f"{trip}/start", token=x)
    check("ownership: unrelated member cannot start", status == 404, status)
    status, body = api("POST", f"{trip}/start", token=d)
    need("trip: started", status in (200, 201) and body["trip"]["state"] == "in_progress", status)
    status, _ = api("POST", f"/api/v1/seat-requests/{seat}/review", {"id": uuid7(), "rating": 5}, p)
    check("review: refused before completion", status == 409, status)
    status, body = api("POST", f"{trip}/complete", token=d)
    need("trip: completed", status == 200 and body["trip"]["state"] == "completed", status)

    status, _ = api("POST", f"/api/v1/seat-requests/{seat}/review", {"id": uuid7(), "rating": 5}, p)
    check("review: passenger rates", status == 201, status)
    _, body = api("GET", "/api/v1/me/reviews", token=d)
    check("review: hidden until both have rated", body.get("reviews") == [], "visible")
    status, _ = api("POST", f"/api/v1/seat-requests/{seat}/review", {"id": uuid7(), "rating": 4}, d)
    check("review: driver rates", status == 201, status)
    _, body = api("GET", "/api/v1/me/reviews", token=d)
    check("review: released to both", len(body.get("reviews", [])) == 1, "not released")

    # A plan stays discoverable, so it shows what suspension hides.
    route = uuid7()
    plan = {key: value for key, value in payload.items() if key != "departure_date"}
    status, _ = api("POST", "/api/v1/routes", plan | {"id": route, "recurrence": "weekdays"}, d)
    need("plan: weekday route published", status == 201, status)
    check("plan: discoverable", discoverable())
    code, _ = artisan("ridemate:account:suspend", driver_phone)
    need("suspend: operator command", code == 0, code)
    check("suspend: live session revoked", api("GET", "/api/v1/me", token=d)[0] == 401)
    status, _ = api("POST", "/api/v1/auth/refresh", {"refresh_token": driver["refresh_token"]})
    check("suspend: refresh refused", status == 401, status)
    check("suspend: hidden from discovery", not discoverable())
    code, _ = artisan("ridemate:account:restore", driver_phone)
    check("restore: operator command", code == 0, code)
    check("restore: discoverable again", discoverable())
    check("restore: old session stays revoked", api("GET", "/api/v1/me", token=d)[0] == 401)

    code, _ = artisan("ridemate:session:revoke", stranger["session_id"])
    check("revoke: one session by id", code == 0 and api("GET", "/api/v1/me", token=x)[0] == 401, code)
    status, _ = api("POST", "/api/v1/auth/logout", token=p)
    check("logout: session ended", status == 204 and api("GET", "/api/v1/me", token=p)[0] == 401, status)

    print(f"\n{'FAILED: ' + str(failures) if failures else 'All checks passed.'}")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
