"""Choose an iOS runtime for the active Xcode and launch only the simulator fixtures."""
import re
import subprocess as sp
import sys
import time


SDK_COMMAND = ["xcrun", "--sdk", "iphonesimulator", "--show-sdk-version"]
UDID = r"[A-Fa-f0-9]{8}(?:-[A-Fa-f0-9]{4}){3}-[A-Fa-f0-9]{12}"
DENIED = "The request was denied by service delegate (SBMainWorkspace)"
RETRY_DELAYS = (2, 4, 8, 16)
# A freshly booted hosted simulator can still spend over 90 seconds
# launching its first process. A timeout is ambiguous: never launch twice.
LAUNCH_TIMEOUT = 300
FIXTURES = {"dev.surfacephp.probes", "dev.surfacephp.go", "dev.surfacephp.smoke", "dev.surfacephp.webprobe"}


def diagnose(device, bundle):
    """Collect only a few known launch error categories, never a simulator log or child environment."""
    if not re.fullmatch(UDID, device) or bundle not in FIXTURES:
        raise ValueError("Expected a specific simulator and test bundle")
    predicate = ('(process == "SpringBoard" OR process == "runningboardd" OR process == "CoreSimulatorBridge" '
                 'OR process == "launchd_sim") AND eventMessage CONTAINS "' + bundle + '"')
    try:
        result = sp.run(["xcrun", "simctl", "spawn", device, "log", "show", "--last", "2m", "--info",
                         "--style", "compact", "--predicate", predicate], capture_output=True, text=True,
                        timeout=40, errors="replace")
    except (sp.SubprocessError, OSError):
        return {"available": False}
    markers = ("denied", "not found", "not registered", "invalid code signature", "entitlement", "security",
               "launch failed", "launch-failed", "job spawn failed", "unavailable", "wrong architecture",
               "exited", "watchdog", "timed out", "locked", "not booted", "not ready")
    log = result.stdout.lower()
    return dict(available=result.returncode == 0, categories=[m for m in markers if m in log],
                errors=sorted(set(re.findall(r"\b[A-Za-z]{2,40}(?:ErrorDomain|ProcessExit)[: ,=]+\d{1,5}\b",
                                             result.stdout)))[:16])


def runtime(identifiers, sdk):
    """Prefer Xcode's bundled OS version. simctl can also list runtimes from other Xcodes."""
    if not re.fullmatch(r"\d+\.\d+(?:\.\d+)?", sdk):
        raise ValueError("Expected an iOS simulator SDK version")
    major, minor = map(int, sdk.split(".")[:2])
    choices = {}
    for name in identifiers:
        match = re.fullmatch(r"com\.apple\.CoreSimulator\.SimRuntime\.iOS-(\d+)-(\d+)(?:-(\d+))?", name)
        if not match:
            continue
        a, b, c = map(int, match.groups("0"))
        if 17 <= a <= major:
            choices[name] = (a, -abs(minor - b) if a == major else b, b, c)
    if not choices:
        raise FileNotFoundError(f"Install an iOS 17+ simulator compatible with SDK {sdk}")
    return max(choices, key=choices.get)


def launch(device, bundle, *args, attempts=None):
    """SpringBoard can deny launch just after installation. Never retry a started app."""
    if not re.fullmatch(UDID, device) or bundle not in FIXTURES:
        raise ValueError("Expected a specific simulator and test bundle")
    cmd = ["xcrun", "simctl", "launch", device, bundle, *args]
    for i in range(len(RETRY_DELAYS) + 1):
        result = sp.run(cmd, text=True, capture_output=True, timeout=LAUNCH_TIMEOUT)
        if result.returncode == 0:
            match = re.fullmatch(re.escape(bundle) + r": ([1-9]\d*)", result.stdout.strip())
            if not match:
                raise RuntimeError("Missing or different process in simulator launch result")
            pid = int(match.group(1))
            if attempts is not None:
                attempts.append({"exit": 0, "pid": pid})
            return pid
        denied = (result.returncode == 1 and not result.stdout.strip() and DENIED in result.stderr
                  and "(domain=FBSOpenApplicationServiceErrorDomain, code=1)" in result.stderr)
        if attempts is not None:
            attempts.append({"exit": result.returncode, "denied": denied})
        if not denied or i == len(RETRY_DELAYS):
            print(result.stderr[:2000], file=sys.stderr)
            result.check_returncode()
        print(f"Simulator denied launch of {bundle}; retry in {RETRY_DELAYS[i]}s", file=sys.stderr)
        time.sleep(RETRY_DELAYS[i])


if __name__ == "__main__":
    if sys.argv[1:2] == ["runtime"]:
        sdk = sp.check_output(SDK_COMMAND, text=True, timeout=45).strip()
        print(runtime(sys.argv[2:], sdk))
    elif sys.argv[1:2] == ["launch"] and len(sys.argv) == 4:
        try:
            print(launch(*sys.argv[2:]))
        except (sp.SubprocessError, RuntimeError):
            print("Simulator launch diagnostics:", diagnose(*sys.argv[2:]), file=sys.stderr)
            raise
    else:
        sys.exit("Use runtime IDENTIFIER ... or launch DEVICE BUNDLE")
