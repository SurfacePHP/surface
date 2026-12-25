#!/usr/bin/env python3
"""Compare matched Linux GUI samples. Report raw deltas, without a performance score."""
import argparse
import hashlib
import json
import math
from pathlib import Path
import statistics


FIELDS = ("windowMappedMs", "idleCpuPct", "rssKiB", "pssKiB", "privateKiB", "anonymousKiB", "threads", "editToPhpMs")
SIZES = ("bundleBytes", "webBundleBytes", "sdkRuntimeBytes")
CONDITIONS = ("host", "display", "limits", "env", "script", "displayScript", "template", "clockHz", "idleSeconds")


def metrics(path):
    raw = path.read_bytes()
    data = json.loads(raw)
    count = len(data["samples"])
    if count < 3 or count != len(data["editToPhpMs"]):
        raise ValueError(f"{path}: at least three launches and as many reloads required")
    for field in FIELDS:
        values = data[field] if field == "editToPhpMs" else [s[field] for s in data["samples"]]
        if any(type(x) not in (int, float) or not math.isfinite(x) or x < 0 for x in values):
            raise ValueError(f"{path}: invalid sample: {field}")
        if statistics.median(values) != data["median"][field]:
            raise ValueError(f"{path}: inconsistent median: {field}")
    for field in SIZES:
        if type(data[field]) is not int or data[field] <= 0:
            raise ValueError(f"{path}: invalid size: {field}")
    if sum(data["runtimeBytes"].values()) != data["sdkRuntimeBytes"]:
        raise ValueError(f"{path}: invalid runtime size total")
    data["sha256"] = hashlib.sha256(raw).hexdigest()
    return data


def compare(before, after):
    for field in CONDITIONS:
        if before[field] != after[field]:
            raise ValueError("Different benchmark conditions: " + field)
    if len(before["samples"]) != len(after["samples"]):
        raise ValueError("Different numbers of launches")
    result = dict(conditions={k: before[k] for k in CONDITIONS}, samples=len(before["samples"]),
                  inputs=[{k: source[k] for k in ("version", "sha256", "sdk", "standalone", "watcher", "watchHelper",
                                                  "webIncludesEmbed", "runtimeBytes")} for source in (before, after)],
                  metrics={})
    for field in FIELDS + SIZES:
        a, b = (source["median"][field] if field in FIELDS else source[field] for source in (before, after))
        # CPU is already a percentage. Its delta is in percentage points.
        delta = {"before": a, "after": b, "change": b - a}
        if field != "idleCpuPct" and a != 0:
            delta["changePercent"] = round(100 * (b - a) / a, 2)
        result["metrics"][field] = delta
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("before", type=Path, help="Baseline metrics.json")
    parser.add_argument("after", type=Path, help="Candidate metrics.json")
    parser.add_argument("--report", type=Path)
    args = parser.parse_args()
    result = compare(metrics(args.before), metrics(args.after))
    if args.report:
        with args.report.open("x") as output:
            json.dump(result, output, indent=2)
            output.write("\n")
    for field, delta in result["metrics"].items():
        percent = f' ({delta["changePercent"]:+.2f}%)' if "changePercent" in delta else ""
        print(f'{field}: {delta["before"]:.3f} -> {delta["after"]:.3f}{percent}')


if __name__ == "__main__":
    main()
