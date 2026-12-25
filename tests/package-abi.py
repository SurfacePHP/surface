#!/usr/bin/env python3
"""Run inside a child process. Check the fixed C ABI, including result ownership."""
import ctypes as c
import json
from pathlib import Path
import sys
import time


def check(path, name):
    library = c.CDLL(str(path.resolve()))
    library.surface_plugin_id.argtypes = []
    library.surface_plugin_id.restype = c.c_char_p
    library.surface_plugin_abi_version.argtypes = []
    library.surface_plugin_abi_version.restype = c.c_uint32
    if library.surface_plugin_id() != name.encode() or library.surface_plugin_abi_version() != 1:
        raise ValueError("Mismatched ABI or plugin identifier: " + name)
    call, free = library.surface_plugin_call, library.surface_plugin_free
    call.argtypes = [c.c_char_p, c.c_char_p]
    call.restype = c.c_void_p
    free.argtypes = [c.c_void_p]
    free.restype = None

    def invoke(operation, payload):
        ptr = call(operation, payload)
        if not ptr:
            raise ValueError("Missing ABI response: " + name)
        try:
            return json.loads(c.string_at(ptr))
        finally:
            free(ptr)

    def expect_error(envelope):
        if (set(envelope) != {"ok", "error"} or envelope["ok"] is not False
                or not isinstance(envelope["error"], str) or not envelope["error"].strip()
                or any(e in envelope["error"].lower() for e in ("panic", "busy", "timed out", "interrupted"))):
            raise ValueError("Expected a structured error from " + name)

    handles = set()
    for payload in (b"{}", b"{", b"{}", b"{}"):
        envelope = invoke(b"acceptanceUnknownOperation", payload)
        if payload == b"{}" and envelope.get("ok") is True:
            # Async plugins report errors through poll, just like NativeRequest::poll().
            handle = envelope["value"]["request"]
            if not isinstance(handle, str) or not handle or handle in handles:
                raise ValueError("Invalid or reused handle: " + name)
            handles.add(handle)
            expect_error(invoke(b"poll", b'{"request":"invalid-handle"}'))
            request = json.dumps({"request": handle}).encode()
            deadline = time.monotonic() + 5
            while (envelope := invoke(b"poll", request)) == {"ok": True, "value": {"done": False}}:
                if time.monotonic() >= deadline:
                    raise TimeoutError("Unresolved native request: " + name)
                time.sleep(0.01)
            repeated = invoke(b"poll", request)
            expect_error(repeated)
            if envelope == repeated:
                raise ValueError("Stale or unconsumed request: " + name)
        expect_error(envelope)
    print(name, "ABI 1, unknown operation, malformed JSON, repeated requests and frees passed")


if __name__ == "__main__":
    check(Path(sys.argv[1]), sys.argv[2])
