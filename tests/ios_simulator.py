"""Choose an iOS runtime for the active Xcode and launch only the simulator fixtures."""
import re
import subprocess as sp
import sys
import time


SDK_COMMAND = ["xcrun", "--sdk", "iphonesimulator", "--show-sdk-version"]
UDID = r"[A-Fa-f0-9]{8}(?:-[A-Fa-f0-9]{4}){3}-[A-Fa-f0-9]{12}"
DENIED = "The request was denied by service delegate (SBMainWorkspace)"
RETRY_DELAYS = (2, 4, 8, 16)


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
    if not re.fullmatch(UDID, device) or bundle not in {
            "dev.surfacephp.probes", "dev.surfacephp.go", "dev.surfacephp.smoke", "dev.surfacephp.webprobe"}:
        raise ValueError("Expected a specific simulator and test bundle")
    cmd = ["xcrun", "simctl", "launch", device, bundle, *args]
    for i in range(len(RETRY_DELAYS) + 1):
        result = sp.run(cmd, text=True, capture_output=True, timeout=90)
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
        print(launch(*sys.argv[2:]))
    else:
        sys.exit("Use runtime IDENTIFIER ... or launch DEVICE BUNDLE")
