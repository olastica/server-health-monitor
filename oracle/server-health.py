#!/usr/bin/env python3
"""server-health: report patching and time-sync health to an external heartbeat endpoint.

Checks:
  * package_lists  - age of the last *successful* `apt update`
  * upgrades       - age of the last unattended-upgrades run (if the stamp exists)
  * stuck_apt      - apt/dpkg/unattended-upgrade processes running far too long
  * clock          - chrony sync state and offset
  * reboot         - whether a reboot is pending

Each check returns ok / warn / fail. The overall status is the worst of them.
The result is POSTed as JSON to HEARTBEAT_URL with the token in X-Heartbeat-Token.

Usage:
  server-health.py            run checks and send the heartbeat
  server-health.py --dry-run  run checks and print the JSON, send nothing
"""

import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request

HEARTBEAT_URL = os.environ.get("HEARTBEAT_URL", "")
SERVER_LABEL = os.environ.get("SERVER_LABEL", "server")
CRED_DIR = os.environ.get("CREDENTIALS_DIRECTORY", "/etc/server-health")
TOKEN_FILE = os.path.join(CRED_DIR, "token")

MAX_UPDATE_AGE_H = float(os.environ.get("MAX_UPDATE_AGE_HOURS", "72"))
MAX_UPGRADE_AGE_H = float(os.environ.get("MAX_UPGRADE_AGE_HOURS", "168"))
MAX_OFFSET_S = float(os.environ.get("MAX_CLOCK_OFFSET_SECONDS", "1.0"))
MAX_APT_RUNTIME_S = int(os.environ.get("MAX_APT_RUNTIME_SECONDS", "7200"))

UPDATE_STAMP = "/var/lib/apt/periodic/update-success-stamp"
UPGRADE_STAMPS = [
    "/var/lib/apt/periodic/unattended-upgrades-stamp",
    "/var/lib/apt/periodic/upgrade-stamp",
]
APT_PROCESS_NAMES = {"apt", "apt-get", "dpkg", "unattended-upgr", "unattended-upgrade"}
SEVERITY = {"ok": 0, "warn": 1, "fail": 2}


def result(name, status, detail):
    return {"name": name, "status": status, "detail": detail}


def hours_since(path):
    return (time.time() - os.stat(path).st_mtime) / 3600


def check_package_lists():
    try:
        age = hours_since(UPDATE_STAMP)
    except FileNotFoundError:
        return result("package_lists", "fail", f"{UPDATE_STAMP} not found")
    status = "ok" if age <= MAX_UPDATE_AGE_H else "fail"
    return result("package_lists", status, f"last successful apt update {age:.1f}h ago (limit {MAX_UPDATE_AGE_H:.0f}h)")


def check_upgrades():
    for path in UPGRADE_STAMPS:
        if os.path.exists(path):
            age = hours_since(path)
            status = "ok" if age <= MAX_UPGRADE_AGE_H else "warn"
            return result("upgrades", status, f"last unattended-upgrades run {age:.1f}h ago (limit {MAX_UPGRADE_AGE_H:.0f}h)")
    return result("upgrades", "warn", "no unattended-upgrades stamp file found")


def check_stuck_apt():
    try:
        out = subprocess.run(
            ["ps", "-eo", "pid=,etimes=,comm=,args="],
            capture_output=True, text=True, timeout=10, check=True,
        ).stdout
    except (OSError, subprocess.SubprocessError) as exc:
        return result("stuck_apt", "warn", f"could not list processes: {exc}")
    stuck = []
    for line in out.splitlines():
        parts = line.split(None, 3)
        if len(parts) < 3:
            continue
        pid, elapsed, comm = parts[:3]
        args = parts[3] if len(parts) > 3 else ""
        if "unattended-upgrade-shutdown" in args:
            continue  # long-running by design: waits to finish upgrades at shutdown
        if comm in APT_PROCESS_NAMES and int(elapsed) > MAX_APT_RUNTIME_S:
            stuck.append(f"{comm} (pid {pid}, running {int(elapsed) / 3600:.1f}h)")
    if stuck:
        return result("stuck_apt", "fail", "; ".join(stuck))
    return result("stuck_apt", "ok", "no long-running apt/dpkg processes")


def check_clock():
    try:
        out = subprocess.run(
            ["chronyc", "-n", "tracking"],
            capture_output=True, text=True, timeout=10, check=True,
        ).stdout
    except (OSError, subprocess.SubprocessError) as exc:
        return result("clock", "fail", f"chronyc tracking failed: {exc}")
    leap = re.search(r"^Leap status\s*:\s*(.+)$", out, re.M)
    offset = re.search(r"^System time\s*:\s*([\d.]+) seconds (slow|fast)", out, re.M)
    if not leap or not offset:
        return result("clock", "fail", "could not parse chronyc output")
    if leap.group(1).strip() != "Normal":
        return result("clock", "fail", f"chrony leap status: {leap.group(1).strip()}")
    seconds = float(offset.group(1))
    status = "ok" if seconds <= MAX_OFFSET_S else "fail"
    return result("clock", status, f"offset {seconds * 1000:.3f} ms {offset.group(2)} (limit {MAX_OFFSET_S}s)")


def check_reboot():
    path = "/run/reboot-required"
    if not os.path.exists(path):
        return result("reboot", "ok", "no reboot pending")
    days = hours_since(path) / 24
    return result("reboot", "warn", f"reboot pending for {days:.1f} days")


def run_checks():
    checks = [
        check_package_lists(),
        check_upgrades(),
        check_stuck_apt(),
        check_clock(),
        check_reboot(),
    ]
    overall = max((c["status"] for c in checks), key=SEVERITY.get)
    return {"host": SERVER_LABEL, "status": overall, "checks": checks, "sent_at": int(time.time())}


def send(payload):
    if not HEARTBEAT_URL.startswith("https://"):
        raise SystemExit("HEARTBEAT_URL must be set and must use https://")
    with open(TOKEN_FILE, encoding="utf-8") as fh:
        token = fh.read().strip()
    body = json.dumps(payload).encode("utf-8")
    last_error = None
    for attempt in range(3):
        req = urllib.request.Request(
            HEARTBEAT_URL,
            data=body,
            method="POST",
            headers={
                "Content-Type": "application/json",
                "X-Heartbeat-Token": token,
                "User-Agent": "server-health/1.0",
            },
        )
        try:
            with urllib.request.urlopen(req, timeout=20) as resp:
                if resp.status == 200:
                    return
                last_error = f"HTTP {resp.status}"
        except urllib.error.HTTPError as exc:
            last_error = f"HTTP {exc.code}"
            if exc.code in (400, 403, 405):
                break  # retrying won't help
        except (urllib.error.URLError, TimeoutError, OSError) as exc:
            last_error = str(exc)
        time.sleep(5 * (attempt + 1))
    raise SystemExit(f"heartbeat not delivered: {last_error}")


def main():
    payload = run_checks()
    for c in payload["checks"]:
        print(f"[{c['status'].upper():4}] {c['name']}: {c['detail']}")
    print(f"overall: {payload['status']}")
    if "--dry-run" in sys.argv:
        print(json.dumps(payload, indent=2))
        return
    send(payload)
    print("heartbeat sent")


if __name__ == "__main__":
    main()
